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

use BridgeBot\Mesh\MeshConfig;
use BridgeBot\Mesh\MeshRuntime;
use BridgeBot\Mesh\RigmeshBridge;
use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;

final class MeshRuntimeTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bridgebot-runtime-test-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0o700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    public function testSelfTestPassesOfflineIpcAndWithMockOnlineIpc(): void
    {
        $loop = new StreamSelectLoop();
        $config = new MeshConfig(
            enabled: true,
            stateDir: $this->tmpDir . DIRECTORY_SEPARATOR . 'missing-ipc',
            ramCache: true,
            ramMb: 16,
            peerId: 'bridgebot-unit',
        );

        $runtime = MeshRuntime::create($config, $this->tmpDir, ownerId: '42', loop: $loop);

        try {
            self::assertTrue($runtime->isOwnerAuthorized('42', CapabilityScope::StorageWrite));
            self::assertFalse($runtime->isOwnerAuthorized('999', CapabilityScope::Observe));
            self::assertNotNull($runtime->cacheConfig());
            self::assertFalse($runtime->cacheConfig()->compress);

            $report = null;
            $runtime->runSelfTest()->then(static function (array $res) use (&$report): void {
                $report = $res;
            });
            $loop->run();

            self::assertIsArray($report);
            self::assertTrue($report['ok']);
            self::assertSame('pass_offline_ipc', $report['overall']);
            self::assertSame('pass', $report['checks']['ram_cache']['status']);
            self::assertSame('pass', $report['checks']['signed_audit']['status']);
            self::assertSame('pass', $report['checks']['shard_coordinator']['status']);
            self::assertSame('pass', $report['checks']['storage_checkpoint']['status']);
            self::assertSame('offline', $report['checks']['local_node_ipc']['status']);
        } finally {
            $runtime->shutdown();
        }

        // Now verify full online pass with injected IPC transport.
        $mockBridge = new RigmeshBridge('', transport: static fn (string $op): array => [
            'ok' => true,
            'peer_id' => 'mock-daemon',
            'os_env' => 'test',
            'network_exposed' => false,
        ]);
        $onlineRuntime = MeshRuntime::create($config, $this->tmpDir, ownerId: '42', loop: $loop, bridgeOverride: $mockBridge);

        try {
            $onlineRuntime->registerLocalShard(3, 42.5, 'ready');
            $hb = $onlineRuntime->heartbeatLocalShard(4, 38.0, 'ready');
            self::assertIsArray($hb);

            $onlineReport = null;
            $onlineRuntime->runSelfTest()->then(static function (array $res) use (&$onlineReport): void {
                $onlineReport = $res;
            });
            $loop->run();

            self::assertIsArray($onlineReport);
            self::assertTrue($onlineReport['ok']);
            self::assertSame('pass', $onlineReport['overall']);
            self::assertSame('pass', $onlineReport['checks']['local_node_ipc']['status']);
        } finally {
            $onlineRuntime->shutdown();
        }
    }

    public function testRunBackupIncludesOnlyAllowlistedFiles(): void
    {
        $storage = $this->tmpDir . DIRECTORY_SEPARATOR . 'storage';
        mkdir($storage, 0o700, true);
        $bridges = $storage . DIRECTORY_SEPARATOR . 'bridges.json';
        $feed = $this->tmpDir . DIRECTORY_SEPARATOR . 'newsletter.json';
        file_put_contents($bridges, '{"connectors":{}}');
        file_put_contents($feed, '{"messages":[]}');
        file_put_contents($this->tmpDir . DIRECTORY_SEPARATOR . '.env', 'DISCORD_TOKEN=never');

        $config = new MeshConfig(enabled: false, ramCache: false);
        $runtime = MeshRuntime::create(
            config: $config,
            baseDir: $this->tmpDir,
            ownerId: '42',
            bridgesPath: $bridges,
            newsletterFeedPath: $feed,
            loop: new StreamSelectLoop(),
        );
        $runtime->auditTrail()->record('system', 'bridge.startup', 'observe', 'ok');

        $res = $runtime->runBackup();
        self::assertTrue($res['ok']);
        self::assertSame(['bridges.json', 'newsletter-feed.json', 'rigmesh-audit.jsonl'], $res['files_included']);
        $runtime->shutdown();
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
