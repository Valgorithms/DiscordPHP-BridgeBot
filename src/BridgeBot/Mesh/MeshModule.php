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

namespace BridgeBot\Mesh;

use Bridge\Bot;
use Bridge\Modules\Module;

/**
 * Registers BridgeBot's shard coordinator presence, heartbeat timer, and startup audit receipt.
 */
final class MeshModule implements Module
{
    private const int HEARTBEAT_SECONDS = 60;

    private ?float $lastLatencyMs = null;

    public function __construct(private readonly MeshRuntime $runtime)
    {
    }

    public function name(): string
    {
        return 'rigmesh';
    }

    public function runtime(): MeshRuntime
    {
        return $this->runtime;
    }

    public function boot(Bot $bot): void
    {
        $guildCount = count($bot->guilds);
        $this->runtime->registerLocalShard($guildCount, $this->lastLatencyMs, 'ready');
        $this->runtime->auditTrail()->record('system', 'bridge.ready', 'observe', 'ok', [
            'connectors' => array_keys($bot->connectors()),
            'bridges' => $bot->getStore()->count(),
            'guilds' => $guildCount,
        ]);

        $bot->on('heartbeat-ack', function (mixed $time) use ($bot): void {
            if (is_int($time) || is_float($time)) {
                $ms = (float) $time;
                if (is_finite($ms) && $ms >= 0.0) {
                    $this->lastLatencyMs = round($ms, 2);
                }
            }
            $this->runtime->heartbeatLocalShard(count($bot->guilds), $this->lastLatencyMs, 'ready');
        });

        $bot->getLoop()->addPeriodicTimer(self::HEARTBEAT_SECONDS, function () use ($bot): void {
            $this->runtime->heartbeatLocalShard(count($bot->guilds), $this->lastLatencyMs, 'ready');
        });
    }
}
