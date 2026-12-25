<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-BridgeBot project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

use Bridge\Bot;
use Bridge\Config;
use Bridge\Environment;
use Bridge\Store;
use Bridge\Support\Filesystem;
use Bridge\Support\GatewayDiagnostics;
use Bridge\Support\JsonFile;
use Bridge\Telegram\TelegramConfig;
use Bridge\Telegram\TelegramConnector;
use Bridge\Twitch\TwitchConfig;
use Bridge\Twitch\TwitchConnector;
use Bridge\YouTube\YouTubeConfig;
use Bridge\YouTube\YouTubeConnector;
use BridgeBot\Integration\NewsletterFeed;
use BridgeBot\Mesh\MeshActions;
use BridgeBot\Mesh\MeshConfig;
use BridgeBot\Mesh\MeshModule;
use BridgeBot\Mesh\MeshRuntime;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;

// Walk up for the autoloader so a PHPacker binary, which runs from a different
// directory than the sources, still finds it.
$baseDir = __DIR__;
while (! is_file($baseDir . '/vendor/autoload.php')) {
    $parent = \dirname($baseDir);

    if ($parent === $baseDir) {
        fwrite(STDERR, "Could not find vendor/autoload.php — run `composer install`.\n");

        exit(1);
    }

    $baseDir = $parent;
}

require $baseDir . '/vendor/autoload.php';
require_once $baseDir . '/integration/NewsletterFeed.php';

// One environment for the whole process. Every connector reads its own settings
// out of it, so the file is parsed once and nothing disagrees about precedence.
$environment = Environment::load($baseDir . '/.env');

try {
    $config = Config::fromEnvironment($environment, $baseDir . '/storage/bridges.json');
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");

    exit(1);
}

$logger = new Logger('bridge');
try {
    $level = Level::fromName($config->logLevel);
} catch (Throwable) {
    fwrite(STDERR, sprintf("Invalid LOG_LEVEL '%s' — falling back to 'info'.\n", $config->logLevel));
    $level = Level::Info;
}
$handler = new StreamHandler('php://stdout', $level);

// `%context%` matters more than it looks. DiscordPHP reports a fatal gateway
// close as the message "not reconnecting - critical op code" with the code
// itself in the context — so a format without it prints a line that says the
// bot stopped and nothing about why.
$handler->setFormatter(new LineFormatter("[%datetime%] %level_name%: %message% %context%\n", 'H:i:s', true, true));
$logger->pushHandler($handler);

// Rigmesh runtime: RAM cache (with double-compression disabled), Ed25519 signed
// audit log, allowlisted chunked backups, shard coordinator, and loopback IPC.
$newsletterFeedEnv = $environment->get('NEWSLETTER_BRIDGE_FEED');
$meshConfig = MeshConfig::fromEnvironment($environment);
$meshRuntime = MeshRuntime::create(
    config: $meshConfig,
    baseDir: $baseDir,
    ownerId: $config->discordOwnerId,
    bridgesPath: $config->storePath,
    twitchLivePath: $baseDir . '/storage/twitch-live.json',
    newsletterFeedPath: $newsletterFeedEnv,
    logger: $logger,
);
register_shutdown_function(static fn () => $meshRuntime->shutdown());

// One filesystem for the process: asynchronous where the host has ext-uv or
// ext-eio, durable and blocking where it does not. Either way a save never
// makes the loop wait on the caller's side.
$filesystem = Filesystem::create();
$store = new Store($config->storePath, $filesystem);

// One Discord connection, and therefore one Discord\Http — which is where the
// rate-limit buckets live. Nothing else in the process may hold one.
$botOptions = [
    'logger' => $logger,
    'disableVoiceClient' => true,
];
$cacheConfig = $meshRuntime->cacheConfig();
if ($cacheConfig !== null) {
    $botOptions['cache'] = $cacheConfig;
}
$bot = new Bot($config, $store, $botOptions);

// Watch for that close and explain it. There is no event to listen for; the
// library only ever reports the code by logging it, so this reads it back off
// the record and prints the fix.
//
// Then leave. DiscordPHP does not reconnect after one of these — a bad token,
// a missing intent — so the process would otherwise sit there with nothing
// connected, looking alive to whatever supervises it. Exiting non-zero is what
// lets a supervisor, or the person watching, see that it is not.
//
// The close code it saw, if any: an object, so the processor and the exit
// below share it.
$fatal = new ArrayObject();

$logger->pushProcessor(static function (LogRecord $record) use ($bot, $fatal, $meshRuntime): LogRecord {
    $op = GatewayDiagnostics::fromLogContext($record->message, $record->context);

    if ($op !== null && $fatal->count() === 0) {
        $fatal->append($op);
        $meshRuntime->auditTrail()->record('system', 'bridge.fatal_close', 'observe', 'error', ['op' => $op]);

        // Straight to stderr rather than through the logger, which would
        // re-enter this processor, and so that it is visible at any log level.
        fwrite(STDERR, GatewayDiagnostics::report($op, (string) ($record->context['reason'] ?? '')));

        // Not from inside a log call: shutting down logs too.
        $bot->getLoop()->futureTick(static fn () => $bot->shutdown());
    }

    return $record;
});

// A connector is installed only when the environment carries its credentials,
// so a bot with only a Telegram token does not try to start a Twitch client and
// then report that it failed.
if (TwitchConfig::isConfigured($environment)) {
    $bot->addConnector(new TwitchConnector(TwitchConfig::fromEnvironment($environment)));
} else {
    $logger->info('[bridge] no Twitch credentials — skipping that connector');
}

if (TelegramConfig::isConfigured($environment)) {
    $bot->addConnector(new TelegramConnector(TelegramConfig::fromEnvironment($environment)));
} else {
    $logger->info('[bridge] no Telegram token — skipping that connector');
}

if (YouTubeConfig::isConfigured($environment)) {
    $bot->addConnector(new YouTubeConnector(YouTubeConfig::fromEnvironment($environment)));
} else {
    $logger->info('[bridge] no YouTube client — skipping that connector');
}

// Disabled unless the operator explicitly names both their accounts and public rooms.
$flushNewsletterFeed = null;
if ($newsletterFeedEnv !== null) {
    try {
        clearstatcache(true, $newsletterFeedEnv);
        if (str_contains($newsletterFeedEnv, "\0") || is_link($newsletterFeedEnv) || is_link($newsletterFeedEnv . JsonFile::BACKUP_SUFFIX)) {
            throw new RuntimeException('Newsletter feed target must not be a symlink.');
        }

        $authors = NewsletterFeed::policy($environment->require('NEWSLETTER_BRIDGE_AUTHOR_IDS'));
        $rooms = NewsletterFeed::policy($environment->require('NEWSLETTER_BRIDGE_PUBLIC_ROOMS'));
        $feedFile = new JsonFile($newsletterFeedEnv, $filesystem);
        $saved = $feedFile->load();
        if ($feedFile->warnings() !== []) {
            $bot->addStartupWarnings('newsletter feed', $feedFile->warnings());
        }

        $messages = is_array($saved['messages'] ?? null) ? $saved['messages'] : [];
        $feed = new NewsletterFeed(
            $authors,
            $rooms,
            static function (array $data) use ($feedFile, $logger): void {
                $feedFile->save($data);
                $feedFile->saved()->then(
                    static function (bool $ok) use ($logger): void {
                        if (! $ok) {
                            $logger->warning('[newsletter] could not save the Bridge feed; coverage may be incomplete');
                        }
                    },
                    static function () use ($logger): void {
                        $logger->warning('[newsletter] could not save the Bridge feed; coverage may be incomplete');
                    },
                );
            },
            $messages,
        );
        $bot->addModule($feed);
        $flushNewsletterFeed = static fn (): bool => $feedFile->flush();
        register_shutdown_function($flushNewsletterFeed);
        $meshRuntime->auditTrail()->record('system', 'newsletter.enabled', 'observe', 'ok');
        $logger->info('[newsletter] public-room owner feed enabled; no historical chat backfill');
    } catch (Throwable $e) {
        $meshRuntime->auditTrail()->record('system', 'newsletter.disabled', 'observe', 'error', ['error_type' => $e::class]);
        $logger->warning(sprintf(
            '[newsletter] feed disabled (%s): check its path and explicit account/public-room policy',
            $e::class,
        ));
    }
}

// Register `/mesh` in Bridge's ActionRegistry before `run()` so SlashAdapter,
// DiscordAdapter, and CommandSync pruning all include it cleanly.
$bot->getActions()->addAll(new MeshActions($meshRuntime, $flushNewsletterFeed));
$bot->addModule(new MeshModule($meshRuntime));

if ($bot->connectors() === []) {
    fwrite(STDERR, "No connectors are configured — there is nothing to bridge. See .env.example.\n");

    exit(1);
}

if (! $config->hasOwner()) {
    $logger->warning(
        'no DISCORD_OWNER_ID set — operator-gated commands are unreachable and nothing will be '
        . 'DM\'d when a bridge breaks. That is the safe default; set one to change it.',
    );
}

$meshRuntime->auditTrail()->record('system', 'bridge.startup', 'observe', 'ok', [
    'connectors' => array_keys($bot->connectors()),
    'ram_cache' => $cacheConfig !== null,
]);

$logger->info(sprintf(
    '[bridge] starting with %d connector(s): %s',
    count($bot->connectors()),
    implode(', ', array_keys($bot->connectors())),
));

// Ctrl-C has to put a queued write on the disk and hang up on every network:
// once the loop stops, a queued write would never run and the change somebody
// just made would be the one lost.
foreach ([\defined('SIGINT') ? SIGINT : null, \defined('SIGTERM') ? SIGTERM : null] as $signal) {
    if ($signal !== null && function_exists('pcntl_signal')) {
        $bot->getLoop()->addSignal($signal, static function () use ($bot): void {
            $bot->shutdown();
        });
    }
}

// Windows has no signals, and no pcntl to catch them with; Ctrl-C and
// Ctrl-Break arrive as console events instead. A second press while the first
// is still shutting down leaves at once, so a hung network cannot hold the
// console hostage.
if (PHP_OS_FAMILY === 'Windows' && function_exists('sapi_windows_set_ctrl_handler')) {
    $stopping = false;

    // Only succeeds with a console attached; under a service manager there is
    // nobody to press Ctrl-C, and the host's own stop is a kill regardless.
    $handled = @sapi_windows_set_ctrl_handler(static function (int $event) use ($bot, &$stopping): void {
        if ($stopping) {
            exit(130);
        }

        $stopping = true;
        $bot->shutdown();
    });

    if ($handled) {
        // PHP runs the handler between operations, not inside a blocking
        // select — so the loop is woken at least once a second to let it.
        $bot->getLoop()->addPeriodicTimer(1.0, static function (): void {
        });
    }
}

$bot->run();

if ($flushNewsletterFeed !== null) {
    $flushNewsletterFeed();
}
$meshRuntime->auditTrail()->record('system', 'bridge.shutdown', 'observe', 'ok', [
    'fatal_close' => $fatal->count() > 0,
]);
$meshRuntime->shutdown();

// Only reached once the loop has stopped: a normal shutdown, or a close Discord
// will not come back from (see the log processor above).
exit($fatal->count() === 0 ? 0 : 1);
