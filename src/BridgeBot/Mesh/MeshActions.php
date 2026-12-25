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

use Bridge\Capability\ProvidesActions;
use Bridge\Command\Access;
use Bridge\Command\Action;
use Bridge\Command\ActionError;
use Bridge\Command\Arguments;
use Bridge\Command\Context;
use Bridge\Command\Slash;
use Bridge\Command\SlashOption;
use Bridge\Command\Surface;
use Bridge\Support\Format;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

/**
 * `/mesh` — Discord-only operator surface for BridgeBot's Rigmesh integration.
 *
 * Registered through Bridge's {@see ProvidesActions} catalogue so `SlashAdapter`,
 * `DiscordAdapter`, and `CommandSync` pruning all recognise `/mesh` cleanly.
 * Mutating actions enforce both Bridge's `Access::Operator` and Rigmesh's `AuthorizationGate`.
 */
final class MeshActions implements ProvidesActions
{
    public const string QUALIFIER = 'mesh';

    /** @var (\Closure(): mixed)|null */
    private readonly ?\Closure $beforeBackup;

    /**
     * @param (callable(): mixed)|null $beforeBackup Optional extra flush hook (e.g. newsletter feed).
     */
    public function __construct(
        private readonly MeshRuntime $runtime,
        ?callable $beforeBackup = null,
    ) {
        $this->beforeBackup = $beforeBackup !== null ? $beforeBackup(...) : null;
    }

    /** @return list<Action> */
    public function actions(): array
    {
        return [
            new Action(
                self::QUALIFIER,
                'status',
                $this->status(...),
                'Show local Rigmesh daemon, RAM cache, audit, and shard status',
                access: Access::Administrator,
                only: Surface::DISCORD,
                slash: new Slash(ephemeral: true),
            ),
            new Action(
                self::QUALIFIER,
                'metrics',
                $this->metrics(...),
                'Show live host metrics from the local Rigmesh daemon',
                '[peer]',
                access: Access::Administrator,
                only: Surface::DISCORD,
                slash: new Slash([
                    new SlashOption('peer', 'Optional peer id filter.'),
                ], ephemeral: true),
            ),
            new Action(
                self::QUALIFIER,
                'peers',
                $this->peers(...),
                'Show known Rigmesh peer status',
                access: Access::Administrator,
                only: Surface::DISCORD,
                slash: new Slash(ephemeral: true),
            ),
            new Action(
                self::QUALIFIER,
                'cache',
                $this->cache(...),
                'Show rigmesh-ram VirtualRamPool stats and pressure status',
                access: Access::Administrator,
                only: Surface::DISCORD,
                slash: new Slash(ephemeral: true),
            ),
            new Action(
                self::QUALIFIER,
                'shards',
                $this->shards(...),
                'Show registered shard coordinator stats',
                access: Access::Administrator,
                only: Surface::DISCORD,
                slash: new Slash(ephemeral: true),
            ),
            new Action(
                self::QUALIFIER,
                'restart',
                $this->restartPlan(...),
                'Generate an advisory rolling restart plan (owner only)',
                access: Access::Operator,
                only: Surface::DISCORD,
                slash: new Slash(ephemeral: true),
            ),
            new Action(
                self::QUALIFIER,
                'audit',
                $this->audit(...),
                'Verify the Ed25519-signed SHA-256 hash-chained audit trail',
                access: Access::Administrator,
                only: Surface::DISCORD,
                slash: new Slash(ephemeral: true),
            ),
            new Action(
                self::QUALIFIER,
                'backup',
                $this->backup(...),
                'Run an allowlisted chunk-verified backup of BridgeBot state (owner only)',
                access: Access::Operator,
                only: Surface::DISCORD,
                slash: new Slash(ephemeral: true),
            ),
            new Action(
                self::QUALIFIER,
                'job',
                $this->job(...),
                'Query or control Rigmesh daemon jobs (owner only for submit/cancel)',
                '<status|logs|submit|cancel> [job_id] [workload_id] [params_json]',
                access: Access::Operator,
                only: Surface::DISCORD,
                slash: new Slash([
                    new SlashOption('action', 'Job operation: status, logs, submit, or cancel.', required: true),
                    new SlashOption('job_id', 'Job identifier (for status/logs/cancel).'),
                    new SlashOption('workload_id', 'Workload identifier (for submit).'),
                    new SlashOption('params_json', 'Optional JSON object of workload params (for submit).'),
                ], ephemeral: true),
            ),
            new Action(
                self::QUALIFIER,
                'selftest',
                $this->selfTest(...),
                'Run end-to-end Rigmesh subsystem self-tests',
                access: Access::Administrator,
                only: Surface::DISCORD,
                slash: new Slash(ephemeral: true),
            ),
        ];
    }

    /** @return PromiseInterface<string> */
    private function status(): PromiseInterface
    {
        return $this->runtime->bridge()->status()->then(function (array $node): string {
            $cache = $this->runtime->cacheFactory()?->stats();
            $audit = $this->runtime->auditTrail()->summary();
            $shards = $this->runtime->shardCoordinator()->aggregateStats();
            $online = ($node['ok'] ?? false) === true;

            return Format::fields(Surface::discord(), [
                'ipc' => $online
                    ? 'online · peer `' . PrivacySanitizer::sanitizeString((string) ($node['peer_id'] ?? '?')) . '`'
                    : 'offline · ' . PrivacySanitizer::sanitizeString((string) ($node['error'] ?? 'daemon unreachable')),
                'ram cache' => $cache !== null
                    ? sprintf('%.2f / %.1f MiB · spill=%s', ((int) $cache['used_bytes']) / 1048576, ((int) $cache['capacity_bytes']) / 1048576, $cache['spill_enabled'] ? 'on' : 'off')
                    : 'disabled',
                'audit' => ($audit['ok'] ? 'verified' : 'failed') . ' · ' . $audit['entries_verified'] . ' entries · head `' . $audit['head_hash_short'] . '`',
                'shards' => $shards['active_shards'] . '/' . $shards['total_shards'] . ' active · guilds=' . $shards['total_guilds'],
            ], 'Rigmesh status');
        });
    }

    /** @return PromiseInterface<string> */
    private function metrics(Context $context, Arguments $arguments): PromiseInterface
    {
        $peer = $arguments->named('peer') ?? $arguments->get(0);
        $peerFilter = is_string($peer) && trim($peer) !== '' ? trim($peer) : null;

        return $this->runtime->bridge()->metrics($peerFilter)->then(
            static fn (array $res): string => self::jsonBlock('Rigmesh host metrics', $res),
        );
    }

    /** @return PromiseInterface<string> */
    private function peers(): PromiseInterface
    {
        return $this->runtime->bridge()->peers()->then(
            static fn (array $res): string => self::jsonBlock('Rigmesh peers', $res),
        );
    }

    private function cache(): string
    {
        $factory = $this->runtime->cacheFactory();
        if ($factory === null) {
            return 'Rigmesh RAM cache is disabled.';
        }

        $stats = $factory->stats();
        $capMb = round(((int) ($stats['capacity_bytes'] ?? 0)) / 1048576, 1);
        $usedMb = round(((int) ($stats['used_bytes'] ?? 0)) / 1048576, 2);

        return Format::fields(Surface::discord(), [
            'capacity' => "{$usedMb} / {$capMb} MiB",
            'pages / regions' => (int) ($stats['page_count'] ?? 0) . ' / ' . (int) ($stats['region_count'] ?? 0),
            'encrypted spill' => ! empty($stats['spill_enabled']) ? 'enabled' : 'disabled',
            'compression' => 'PageCodec deflate-1; DiscordPHP compress=' . (! empty($stats['discord_compress_flag']) ? 'true' : 'false'),
            'host pressure' => ! empty($stats['under_pressure']) ? 'HIGH' : 'normal (' . ($stats['free_host_ram_percent'] ?? 0) . '% free)',
            'provenance' => '`' . (string) ($stats['provenance'] ?? 'untested') . '`',
        ], 'Rigmesh RAM cache');
    }

    private function shards(): string
    {
        $coord = $this->runtime->shardCoordinator();

        return self::jsonBlock('Rigmesh shard coordinator', [
            'stats' => $coord->aggregateStats(),
            'shards' => $coord->shards(),
        ]);
    }

    private function restartPlan(Context $context): string
    {
        $this->requireOwnerScope($context->invokerId, CapabilityScope::Control, 'mesh.restart');

        $plan = $this->runtime->shardCoordinator()->requestRollingRestart([
            'max_concurrent' => 1,
            'reason' => 'discord_mesh_command',
        ]);
        $this->runtime->auditTrail()->record($context->invokerId, 'mesh.shards.restart_plan', 'control', 'ok', [
            'plan_id' => (string) ($plan['plan_id'] ?? ''),
        ]);

        return self::jsonBlock('Rigmesh rolling restart plan', $plan);
    }

    private function audit(): string
    {
        $summary = $this->runtime->auditTrail()->summary();
        $fields = [
            'integrity' => ! empty($summary['ok']) ? 'verified' : 'failed',
            'entries verified' => (string) ($summary['entries_verified'] ?? 0),
            'head hash' => '`' . (string) ($summary['head_hash_short'] ?? '') . '`',
            'signer peer id' => '`' . (string) ($summary['signer_peer_id'] ?? 'unavailable') . '`',
            'provenance' => '`' . (string) ($summary['provenance'] ?? 'measured') . '`',
        ];
        if (! empty($summary['error'])) {
            $fields['error'] = PrivacySanitizer::sanitizeString((string) $summary['error']);
        }

        return Format::fields(Surface::discord(), $fields, 'Rigmesh signed audit trail');
    }

    private function backup(Context $context): string
    {
        $this->requireOwnerScope($context->invokerId, CapabilityScope::StorageWrite, 'mesh.backup');

        $context->bot->getStore()->flush();
        if ($this->beforeBackup !== null) {
            ($this->beforeBackup)();
        }

        $result = $this->runtime->runBackup();
        $ok = ($result['ok'] ?? false) === true;
        $this->runtime->auditTrail()->record($context->invokerId, 'mesh.backup', 'storage_write', $ok ? 'ok' : 'error', [
            'checkpoint_id' => (string) ($result['checkpoint_id'] ?? ''),
            'files_count' => (int) ($result['files_count'] ?? 0),
        ]);

        return self::jsonBlock('Rigmesh state backup', $result);
    }

    /** @return PromiseInterface<string> */
    private function job(Context $context, Arguments $arguments): PromiseInterface
    {
        $action = strtolower(trim((string) ($arguments->named('action') ?? $arguments->get(0) ?? 'status')));
        $jobId = $arguments->named('job_id') ?? $arguments->get(1);
        $workloadId = $arguments->named('workload_id') ?? $arguments->get(2);
        $paramsJson = $arguments->named('params_json') ?? $arguments->get(3);

        $scope = match ($action) {
            'submit' => CapabilityScope::Compute,
            'cancel' => CapabilityScope::Control,
            'status', 'logs' => CapabilityScope::Observe,
            default => null,
        };
        if ($scope === null) {
            return resolve('Unknown job action. Use `status`, `logs`, `submit`, or `cancel`.');
        }

        $this->requireOwnerScope($context->invokerId, $scope, 'mesh.job.' . $action);

        $bridge = $this->runtime->bridge();
        $jobIdStr = is_string($jobId) && trim($jobId) !== '' ? trim($jobId) : null;

        $promise = match ($action) {
            'status' => $bridge->jobStatus($jobIdStr),
            'logs' => $jobIdStr !== null ? $bridge->jobLogs($jobIdStr) : null,
            'cancel' => $jobIdStr !== null ? $bridge->jobCancel($jobIdStr) : null,
            'submit' => $this->submitJob($bridge, is_string($workloadId) ? $workloadId : null, is_string($paramsJson) ? $paramsJson : null),
        };

        if ($promise === null) {
            return resolve(match ($action) {
                'logs', 'cancel' => 'Provide `job_id` for `/mesh job action:' . $action . '`.',
                'submit' => 'Provide `workload_id` (and optional valid JSON object `params_json`) for `/mesh job action:submit`.',
                default => 'Invalid job parameters.',
            });
        }

        return $promise->then(function (array $res) use ($context, $action, $scope): string {
            if ($action === 'submit' || $action === 'cancel') {
                $this->runtime->auditTrail()->record($context->invokerId, 'mesh.job.' . $action, $scope->value, ($res['ok'] ?? false) ? 'ok' : 'error');
            }

            return self::jsonBlock('Rigmesh job ' . $action, $res);
        });
    }

    /** @return PromiseInterface<string> */
    private function selfTest(Context $context): PromiseInterface
    {
        return $this->runtime->runSelfTest()->then(function (array $report) use ($context): string {
            $this->runtime->auditTrail()->record($context->invokerId, 'mesh.selftest.command', 'observe', ($report['ok'] ?? false) ? 'ok' : 'error', [
                'overall' => (string) ($report['overall'] ?? 'unknown'),
            ]);

            return self::formatSelfTestReport($report);
        });
    }

    /** @param array<string, mixed> $report */
    public static function formatSelfTestReport(array $report): string
    {
        $overall = strtoupper((string) ($report['overall'] ?? 'fail'));
        $lines = ["**Rigmesh self-test:** `{$overall}`"];
        $checks = is_array($report['checks'] ?? null) ? $report['checks'] : [];

        foreach ($checks as $name => $check) {
            if (! is_array($check)) {
                continue;
            }
            $status = strtoupper((string) ($check['status'] ?? 'unknown'));
            $prov = (string) ($check['provenance'] ?? 'untested');
            $detail = '';
            if (isset($check['entries_verified'])) {
                $detail = ' · entries=' . (int) $check['entries_verified'];
            } elseif (isset($check['secrets_excluded'])) {
                $detail = ' · secrets_excluded=' . ($check['secrets_excluded'] ? 'yes' : 'no');
            } elseif (isset($check['peer_id']) && is_string($check['peer_id'])) {
                $detail = ' · peer=`' . PrivacySanitizer::sanitizeString($check['peer_id']) . '`';
            } elseif (isset($check['error']) && is_string($check['error']) && $check['error'] !== '') {
                $detail = ' · ' . PrivacySanitizer::sanitizeString($check['error']);
            }
            $lines[] = "- **{$name}**: `{$status}` (`{$prov}`){$detail}";
        }

        return implode("\n", $lines);
    }

    private function submitJob(RigmeshBridge $bridge, ?string $workloadId, ?string $paramsJson): ?PromiseInterface
    {
        if ($workloadId === null || trim($workloadId) === '') {
            return null;
        }
        $params = [];
        if ($paramsJson !== null && trim($paramsJson) !== '') {
            $decoded = json_decode($paramsJson, true);
            if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
                return null;
            }
            $params = $decoded;
        }

        return $bridge->jobSubmit(trim($workloadId), $params);
    }

    private function requireOwnerScope(string $userId, CapabilityScope $scope, string $auditOp): void
    {
        if (! $this->runtime->isOwnerAuthorized($userId, $scope)) {
            $this->runtime->auditTrail()->record($userId, $auditOp, $scope->value, 'denied');

            throw new ActionError('This action is restricted to the configured bot owner (`DISCORD_OWNER_ID`).');
        }
    }

    /** @param array<string, mixed> $data */
    private static function jsonBlock(string $title, array $data): string
    {
        $safe = PrivacySanitizer::sanitizeArray($data);
        $json = json_encode($safe, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}';

        return Format::clamp("**{$title}**\n```json\n" . mb_substr($json, 0, 1800) . "\n```", Surface::discord());
    }
}
