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

namespace BridgeBot\Tests\Mesh;

use Bridge\Bot;
use Bridge\Command\Access;
use Bridge\Command\ActionRegistry;
use Bridge\Command\Arguments;
use Bridge\Command\Context;
use Bridge\Command\Surface;
use Bridge\Config;
use Bridge\Environment;
use Bridge\Store;
use Bridge\Support\Filesystem;
use BridgeBot\Mesh\MeshActions;
use BridgeBot\Mesh\MeshConfig;
use BridgeBot\Mesh\MeshRuntime;
use BridgeBot\Mesh\RigmeshBridge;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use React\EventLoop\StreamSelectLoop;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class MeshActionsTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bridgebot-actions-test-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0o700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    public function testRegistersDiscordOnlyMeshActionsAndRespectsOwnerGate(): void
    {
        $loop = new StreamSelectLoop();
        $mockBridge = new RigmeshBridge('', transport: static fn (string $op): array => [
            'ok' => true,
            'peer_id' => 'mesh-node',
            'token' => 'must-not-appear',
        ]);
        $runtime = MeshRuntime::create(
            new MeshConfig(enabled: true, ramCache: true, ramMb: 16),
            $this->tmpDir,
            ownerId: 'owner-1',
            loop: $loop,
            bridgeOverride: $mockBridge,
        );

        $flushed = false;
        $actions = new MeshActions($runtime, static function () use (&$flushed): void {
            $flushed = true;
        });

        $registry = new ActionRegistry();
        $registry->addAll($actions);

        self::assertTrue($registry->has('mesh status'));
        self::assertTrue($registry->has('mesh backup'));
        self::assertTrue($registry->has('mesh selftest'));
        self::assertSame(Access::Operator, $registry->get('mesh backup')?->access);
        self::assertSame(Access::Operator, $registry->get('mesh restart')?->access);
        self::assertSame(Access::Administrator, $registry->get('mesh status')?->access);

        foreach ($registry->forQualifier('mesh') as $action) {
            self::assertSame(Surface::DISCORD, $action->only);
        }

        $env = Environment::fromArray([
            'DISCORD_TOKEN' => 'test.token.value',
            'DISCORD_OWNER_ID' => 'owner-1',
        ], $this->tmpDir . '/.env');
        $config = Config::fromEnvironment($env, $this->tmpDir . '/storage/bridges.json');
        $bot = new Bot($config, new Store($config->storePath, Filesystem::blocking()), [
            'logger' => new NullLogger(),
            'loop' => $loop,
            'cache' => $runtime->cacheConfig(),
        ]);

        // Non-owner must be rejected by AuthorizationGate even if somehow invoked with Operator access.
        $nonOwnerCtx = new Context($bot, Surface::discord(), Access::Operator, 'Other', 'other-99');
        $this->expectException(\Bridge\Command\ActionError::class);
        try {
            $registry->get('mesh backup')?->run($nonOwnerCtx, Arguments::fromParts([], []));
        } finally {
            self::assertFalse($flushed);
            $runtime->shutdown();
        }
    }

    public function testFormatSelfTestReportSanitizesAndSummarizes(): void
    {
        $text = MeshActions::formatSelfTestReport([
            'overall' => 'pass_offline_ipc',
            'checks' => [
                'ram_cache' => ['status' => 'pass', 'provenance' => 'measured'],
                'signed_audit' => ['status' => 'pass', 'provenance' => 'measured', 'entries_verified' => 3],
                'storage_checkpoint' => ['status' => 'pass', 'provenance' => 'measured', 'secrets_excluded' => true],
                'local_node_ipc' => ['status' => 'offline', 'provenance' => 'untested', 'error' => 'offline'],
            ],
        ]);

        self::assertStringContainsString('PASS_OFFLINE_IPC', $text);
        self::assertStringContainsString('entries=3', $text);
        self::assertStringContainsString('secrets_excluded=yes', $text);
    }

    private function removeDir(string $dir): void
    {
        if (is_link($dir) || ! is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var SplFileInfo $item */
        foreach ($it as $item) {
            if ($item->isLink() || $item->isFile()) {
                @unlink($item->getPathname());
            } elseif ($item->isDir()) {
                @rmdir($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
