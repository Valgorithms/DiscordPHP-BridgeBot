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

use BridgeBot\Mesh\RigmeshBridge;
use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use React\Socket\ConnectionInterface;
use React\Socket\SocketServer;
use Valgorithms\Rigmesh\Protocol\Framing\Frame;
use Valgorithms\Rigmesh\Protocol\Framing\FrameCodec;

final class RigmeshBridgeTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bridgebot-ipc-test-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0o700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
    }

    public function testInjectedTransportStripsTokensAndSanitizesSecrets(): void
    {
        $seenHeader = null;
        $bridge = new RigmeshBridge('', transport: static function (string $op, array $header) use (&$seenHeader): array {
            $seenHeader = $header;

            return [
                'ok' => true,
                'peer_id' => 'node-a',
                'token' => 'should-never-surface',
                'note' => 'Bearer abcdef1234567890',
            ];
        });

        $result = null;
        $bridge->request('status', ['token' => 'caller-token'])->then(static function (array $res) use (&$result): void {
            $result = $res;
        });

        self::assertSame([], $seenHeader);
        self::assertIsArray($result);
        self::assertTrue($result['ok']);
        self::assertArrayNotHasKey('token', $result);
        self::assertStringNotContainsString('should-never-surface', (string) json_encode($result));
    }

    public function testRejectsInvalidOpNameAndNonLoopbackDiscovery(): void
    {
        file_put_contents($this->tmpDir . DIRECTORY_SEPARATOR . 'ipc-token', 'secret-token');
        file_put_contents($this->tmpDir . DIRECTORY_SEPARATOR . 'ipc.json', json_encode([
            'schema' => RigmeshBridge::IPC_SCHEMA,
            'host' => '0.0.0.0',
            'port' => 12345,
            'pid' => 999,
            'token_file' => 'ipc-token',
        ]));

        $bridge = new RigmeshBridge($this->tmpDir, 1.0, new StreamSelectLoop());
        self::assertFalse($bridge->probeAvailable());

        $badOp = null;
        $bridge->request('bad op!')->then(static function (array $res) use (&$badOp): void {
            $badOp = $res;
        });
        self::assertFalse($badOp['ok']);

        $offline = null;
        $bridge->status()->then(static function (array $res) use (&$offline): void {
            $offline = $res;
        });
        self::assertFalse($offline['ok']);
        self::assertTrue($offline['offline']);
    }

    public function testRejectsTokenFileTraversal(): void
    {
        file_put_contents($this->tmpDir . DIRECTORY_SEPARATOR . 'ipc.json', json_encode([
            'schema' => RigmeshBridge::IPC_SCHEMA,
            'host' => '127.0.0.1',
            'port' => 12345,
            'pid' => 999,
            'token_file' => '../outside-token',
        ]));

        $bridge = new RigmeshBridge($this->tmpDir, 1.0, new StreamSelectLoop());
        self::assertFalse($bridge->probeAvailable());
    }

    public function testLoopbackRm01RoundTripAndErrorTokenScrubbing(): void
    {
        $token = 'unit-ipc-secret-' . bin2hex(random_bytes(8));
        $loop = new StreamSelectLoop();
        $codec = new FrameCodec();
        $server = new SocketServer('127.0.0.1:0', [], $loop);
        $address = (string) $server->getAddress();
        $port = (int) parse_url($address, PHP_URL_PORT);

        $receivedToken = null;
        $server->on('connection', static function (ConnectionInterface $conn) use ($codec, $token, &$receivedToken): void {
            $buf = '';
            $conn->on('data', static function (string $chunk) use ($conn, $codec, $token, &$buf, &$receivedToken): void {
                $buf .= $chunk;
                $frames = $codec->drain($buf);
                if ($frames === []) {
                    return;
                }
                $receivedToken = $frames[0]->header['token'] ?? null;
                $op = (string) ($frames[0]->header['op'] ?? '');
                $reply = $op === 'doctor'
                    ? new Frame(['error' => 'failed with ' . $token])
                    : new Frame(['ok' => true, 'peer_id' => 'loopback-daemon', 'os_env' => 'test', 'token' => $token]);
                $conn->write($codec->encode($reply));
            });
        });

        file_put_contents($this->tmpDir . DIRECTORY_SEPARATOR . 'ipc-token', $token);
        file_put_contents($this->tmpDir . DIRECTORY_SEPARATOR . 'ipc.json', json_encode([
            'schema' => RigmeshBridge::IPC_SCHEMA,
            'host' => '127.0.0.1',
            'port' => $port,
            'pid' => getmypid(),
            'token_file' => 'ipc-token',
        ]));

        $bridge = new RigmeshBridge($this->tmpDir, 2.0, $loop);
        self::assertTrue($bridge->probeAvailable());

        $status = null;
        $errorReply = null;
        $bridge->status()->then(static function (array $res) use (&$status, $bridge, &$errorReply, $loop, $server): void {
            $status = $res;
            $bridge->doctor()->then(static function (array $err) use (&$errorReply, $loop, $server): void {
                $errorReply = $err;
                $server->close();
                $loop->stop();
            });
        });
        $loop->run();

        self::assertSame($token, $receivedToken);
        self::assertIsArray($status);
        self::assertTrue($status['ok']);
        self::assertSame('loopback-daemon', $status['peer_id']);
        self::assertArrayNotHasKey('token', $status);

        self::assertIsArray($errorReply);
        self::assertFalse($errorReply['ok']);
        self::assertStringNotContainsString($token, (string) $errorReply['error']);
        self::assertStringContainsString('[REDACTED_TOKEN]', (string) $errorReply['error']);
    }

    public function testPeersFallsBackToStatusOnUnknownOp(): void
    {
        $bridge = new RigmeshBridge('', transport: static function (string $op): array {
            if ($op === 'peers') {
                return ['ok' => false, 'error' => 'unknown op: peers'];
            }

            return ['ok' => true, 'peer_id' => 'local-peer', 'network_exposed' => false];
        });

        $result = null;
        $bridge->peers()->then(static function (array $res) use (&$result): void {
            $result = $res;
        });

        self::assertTrue($result['ok']);
        self::assertSame('peers', $result['op']);
        self::assertSame('local-peer', $result['peer_id']);
    }
}
