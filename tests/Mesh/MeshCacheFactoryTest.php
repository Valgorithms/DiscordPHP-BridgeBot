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

use BridgeBot\Mesh\MeshCacheFactory;
use BridgeBot\Mesh\MeshConfig;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Ram\MemoryPressureMonitor;

final class MeshCacheFactoryTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bridgebot-cache-test-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0o700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    public function testCacheConfigDisablesDoubleCompressionAndRoundTrips(): void
    {
        $spillDir = $this->tmpDir . DIRECTORY_SEPARATOR . 'spill';
        $config = new MeshConfig(ramMb: 16, peerId: 'bridgebot-test');
        $monitor = new MemoryPressureMonitor(sampler: static fn (): array => [
            'total_bytes' => 16 * 1024 * 1024 * 1024,
            'free_bytes' => 12 * 1024 * 1024 * 1024,
            'provenance' => Provenance::Simulated,
        ]);

        $factory = MeshCacheFactory::create($config, $spillDir, pressureMonitor: $monitor);

        try {
            self::assertFalse($factory->cacheConfig()->compress, 'DiscordPHP compress must stay false when PageCodec compresses');
            self::assertFalse($factory->cacheConfig()->sweep);
            self::assertSame(':', $factory->cacheConfig()->separator);
            self::assertTrue($factory->hasSpillStore());

            $report = null;
            $factory->selfTest()->then(static function (array $res) use (&$report): void {
                $report = $res;
            });

            self::assertIsArray($report);
            self::assertTrue($report['ok']);
            self::assertTrue($report['roundtrip_match']);
            self::assertTrue($report['deleted']);

            $stats = $factory->stats();
            self::assertFalse($stats['discord_compress_flag']);
            self::assertTrue($stats['compression_enabled']);
            self::assertFalse($stats['closed']);
        } finally {
            $factory->close();
        }

        self::assertTrue($factory->stats()['closed']);
    }

    public function testClosedCacheSelfTestFailsSafely(): void
    {
        $factory = MeshCacheFactory::create(new MeshConfig(ramMb: 16), '');
        $factory->close();

        $report = null;
        $factory->selfTest()->then(static function (array $res) use (&$report): void {
            $report = $res;
        });

        self::assertIsArray($report);
        self::assertFalse($report['ok']);
        self::assertSame('fail', $report['status']);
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
