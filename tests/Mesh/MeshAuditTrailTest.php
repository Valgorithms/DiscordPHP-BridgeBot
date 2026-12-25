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

use BridgeBot\Mesh\MeshAuditTrail;
use PHPUnit\Framework\TestCase;

final class MeshAuditTrailTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bridgebot-audit-test-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0o700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
    }

    public function testGeneratesIdentityAppendsReceiptsAndVerifiesChain(): void
    {
        $logPath = $this->tmpDir . DIRECTORY_SEPARATOR . 'audit.jsonl';
        $identityPath = $this->tmpDir . DIRECTORY_SEPARATOR . 'identity.json';

        $trail = MeshAuditTrail::create($logPath, $identityPath);
        self::assertTrue($trail->isAvailable());
        self::assertNotNull($trail->peerId());
        self::assertNotNull($trail->publicKeyB64());

        $emptyVerify = $trail->verify();
        self::assertTrue($emptyVerify['ok']);
        self::assertSame(0, $emptyVerify['entries_verified']);

        $first = $trail->record('12345', 'bridge.startup', 'observe', 'ok', ['connectors' => ['twitch']]);
        $second = $trail->record('', 'newsletter.enabled', 'observe', 'ok');
        self::assertNotNull($first);
        self::assertNotNull($second);

        $summary = $trail->summary();
        self::assertTrue($summary['ok']);
        self::assertSame(2, $summary['entries_verified']);
        self::assertSame(16, strlen((string) $summary['head_hash_short']));

        // Reloading the persisted identity must continue verifying the same chain.
        $reloaded = MeshAuditTrail::create($logPath, $identityPath);
        self::assertTrue($reloaded->verify()['ok']);
        self::assertSame($trail->peerId(), $reloaded->peerId());
    }

    public function testTamperedLogFailsVerification(): void
    {
        $logPath = $this->tmpDir . DIRECTORY_SEPARATOR . 'audit.jsonl';
        $identityPath = $this->tmpDir . DIRECTORY_SEPARATOR . 'identity.json';

        $trail = MeshAuditTrail::create($logPath, $identityPath);
        $trail->record('system', 'bridge.startup', 'observe', 'ok', ['count' => 1]);
        $trail->record('system', 'mesh.backup', 'storage_write', 'ok', ['count' => 2]);

        $contents = (string) file_get_contents($logPath);
        file_put_contents($logPath, str_replace('mesh.backup', 'mesh.tamper', $contents));

        $result = $trail->verify();
        self::assertFalse($result['ok']);
    }

    public function testInvalidPathsFailSoft(): void
    {
        $trail = MeshAuditTrail::create("bad\0path", $this->tmpDir . DIRECTORY_SEPARATOR . 'id.json');
        self::assertFalse($trail->isAvailable());
        self::assertNull($trail->record('system', 'noop', 'observe', 'ok'));
        self::assertFalse($trail->verify()['ok']);
    }
}
