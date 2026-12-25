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

use Bridge\Environment;
use BridgeBot\Mesh\MeshConfig;
use PHPUnit\Framework\TestCase;

final class MeshConfigTest extends TestCase
{
    public function testDefaultsAndSanitizedSummary(): void
    {
        $cfg = MeshConfig::fromArray([]);

        self::assertTrue($cfg->enabled);
        self::assertTrue($cfg->ramCache);
        self::assertSame(MeshConfig::DEFAULT_RAM_MB, $cfg->ramMb);
        self::assertSame(0, $cfg->shardId);
        self::assertSame(1, $cfg->shardCount);
        self::assertSame(MeshConfig::DEFAULT_PEER_ID, $cfg->peerId);
        self::assertSame(MeshConfig::DEFAULT_TIMEOUT_SECONDS, $cfg->timeoutSeconds);

        $summary = $cfg->toSanitizedArray();
        self::assertArrayNotHasKey('state_dir', $summary);
        self::assertArrayHasKey('state_dir_configured', $summary);
        self::assertSame(MeshConfig::DEFAULT_PEER_ID, $summary['peer_id']);
    }

    public function testEnvironmentOverridesAndClamping(): void
    {
        $env = Environment::fromArray([
            'RIGMESH_ENABLED' => 'false',
            'RIGMESH_STATE_DIR' => '/tmp/rigmesh-state',
            'RIGMESH_RAM_CACHE' => '0',
            'RIGMESH_RAM_MB' => '99999',
            'RIGMESH_SHARD_COUNT' => '4',
            'RIGMESH_SHARD_ID' => '9',
            'RIGMESH_PEER_ID' => '127.0.0.1',
            'RIGMESH_TIMEOUT_SECONDS' => '0.01',
        ]);

        $cfg = MeshConfig::fromEnvironment($env);

        self::assertFalse($cfg->enabled);
        self::assertSame('/tmp/rigmesh-state', $cfg->stateDir);
        self::assertFalse($cfg->ramCache);
        self::assertSame(MeshConfig::MAX_RAM_MB, $cfg->ramMb);
        self::assertSame(4, $cfg->shardCount);
        self::assertSame(3, $cfg->shardId);
        self::assertSame(MeshConfig::DEFAULT_PEER_ID, $cfg->peerId);
        self::assertSame(MeshConfig::MIN_TIMEOUT_SECONDS, $cfg->timeoutSeconds);
    }

    public function testIpcStateTakesPrecedenceOverStateDirAndRejectsNullBytes(): void
    {
        $cfg = MeshConfig::fromArray([
            'RIGMESH_IPC_STATE' => "/safe/dir\0evil",
            'RIGMESH_STATE_DIR' => '/fallback/dir',
            'RIGMESH_PEER_ID' => 'bridge-node_1',
        ]);

        self::assertSame('/fallback/dir', $cfg->stateDir);
        self::assertSame('bridge-node_1', $cfg->peerId);
    }
}
