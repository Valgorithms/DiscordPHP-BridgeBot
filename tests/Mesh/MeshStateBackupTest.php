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

use BridgeBot\Mesh\MeshStateBackup;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class MeshStateBackupTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bridgebot-backup-test-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0o700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    public function testBackupStrictlyAllowlistsFilesAndExcludesSecrets(): void
    {
        $srcDir = $this->tmpDir . DIRECTORY_SEPARATOR . 'src';
        $backupDir = $this->tmpDir . DIRECTORY_SEPARATOR . 'backups';
        mkdir($srcDir, 0o700, true);

        $bridges = $srcDir . DIRECTORY_SEPARATOR . 'bridges.json';
        $twitchLive = $srcDir . DIRECTORY_SEPARATOR . 'twitch-live.json';
        $audit = $srcDir . DIRECTORY_SEPARATOR . 'rigmesh-audit.jsonl';
        $feed = $srcDir . DIRECTORY_SEPARATOR . 'custom-feed-path.json';
        $env = $srcDir . DIRECTORY_SEPARATOR . '.env';
        $config = $srcDir . DIRECTORY_SEPARATOR . 'config.json';
        $identity = $srcDir . DIRECTORY_SEPARATOR . 'rigmesh-identity.json';
        $random = $srcDir . DIRECTORY_SEPARATOR . 'other.txt';

        file_put_contents($bridges, '{"bridges":[]}');
        file_put_contents($twitchLive, '{"live":false}');
        file_put_contents($audit, "{\"seq\":1}\n");
        file_put_contents($feed, '{"messages":[]}');
        file_put_contents($env, 'DISCORD_TOKEN=super-secret');
        file_put_contents($config, '{"secret":"no"}');
        file_put_contents($identity, '{"secret_key_b64":"no"}');
        file_put_contents($random, 'ignore me');

        $backup = new MeshStateBackup($backupDir, 'bridgebot-test', 4_194_304);
        $result = $backup->backup([
            'bridges.json' => $bridges,
            'twitch-live.json' => $twitchLive,
            'newsletter-feed.json' => $feed,
            'rigmesh-audit.jsonl' => $audit,
            '.env' => $env,
            'config.json' => $config,
            'rigmesh-identity.json' => $identity,
            'other.txt' => $random,
        ], 'chk-unit-1');

        self::assertTrue($result['ok']);
        self::assertTrue($result['committed']);
        self::assertSame(['bridges.json', 'newsletter-feed.json', 'rigmesh-audit.jsonl', 'twitch-live.json'], $result['files_included']);
        self::assertContains('.env', $result['files_skipped']);
        self::assertContains('config.json', $result['files_skipped']);
        self::assertContains('rigmesh-identity.json', $result['files_skipped']);
        self::assertContains('other.txt', $result['files_skipped']);
        self::assertSame(['chk-unit-1'], $backup->listCheckpoints());

        $chkDir = $backupDir . DIRECTORY_SEPARATOR . 'checkpoints' . DIRECTORY_SEPARATOR . 'chk-unit-1';
        self::assertFileExists($chkDir . DIRECTORY_SEPARATOR . 'bridges.json');
        self::assertFileExists($chkDir . DIRECTORY_SEPARATOR . 'newsletter-feed.json');
        self::assertFileDoesNotExist($chkDir . DIRECTORY_SEPARATOR . '.env');
        self::assertFileDoesNotExist($chkDir . DIRECTORY_SEPARATOR . 'config.json');
        self::assertFileDoesNotExist($chkDir . DIRECTORY_SEPARATOR . 'rigmesh-identity.json');
        self::assertFileDoesNotExist($chkDir . DIRECTORY_SEPARATOR . 'other.txt');
    }

    public function testSelfTestPassesAndRejectsBadCheckpointId(): void
    {
        $backup = new MeshStateBackup($this->tmpDir . DIRECTORY_SEPARATOR . 'backups', 'bridgebot-test', 4_194_304);

        $invalid = $backup->backup([], '../escape');
        self::assertFalse($invalid['ok']);

        $selfTest = $backup->selfTest();
        self::assertTrue($selfTest['ok']);
        self::assertTrue($selfTest['secrets_excluded']);
        self::assertTrue($selfTest['state_backed_up']);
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
