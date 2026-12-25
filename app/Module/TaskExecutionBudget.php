<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\AbstractModel;
use App\Models\ProjectAgentRun;
use App\Models\ProjectTask;
use App\Models\ProjectTaskAutomation;
use Carbon\CarbonInterface;

/** Task-wide admission limits and server-observed authorization time. */
class TaskExecutionBudget
{
    public const ACTIVE = ['queued', 'running', 'waiting'];
    public const MAX_COUNTER = 1_000_000_000_000;
    public const LIMITS = [
        'max_runtime_seconds' => 2_592_000,
        'max_runs' => 1000,
        'max_total_tokens' => self::MAX_COUNTER,
        'max_cost_microusd' => self::MAX_COUNTER,
    ];

    public static function limits(ProjectTaskAutomation $record): array
    {
        return array_replace(array_fill_keys(array_keys(self::LIMITS), null), $record->policy['budget'] ?? []);
    }

    public static function proposal(ProjectTaskAutomation $record, mixed $input): array
    {
        if (!is_array($input) || array_diff(array_keys($input), array_keys(self::LIMITS))) {
            throw new ApiException('执行预算格式无效');
        }
        $limits = self::limits($record);
        foreach ($input as $field => $value) {
            if ($value !== null && (!is_int($value) || $value < 1 || $value > self::LIMITS[$field])) {
                throw new ApiException('执行预算必须为有效的正整数或空值');
            }
            if ($limits[$field] !== null && ($value === null || $value > $limits[$field])) {
                TaskAutomation::requireHuman();
            }
            $limits[$field] = $value;
        }
        return $limits;
    }

    public static function summary(ProjectTask $task, ProjectTaskAutomation $record): array
    {
        $limits = self::limits($record);
        $totals = ProjectAgentRun::whereTaskId($task->id)->selectRaw('COUNT(*) AS run_count')
            ->selectRaw('COALESCE(SUM(runtime_seconds), 0) AS runtime_total')
            ->selectRaw('COALESCE(SUM(total_tokens), 0) AS token_total')
            ->selectRaw('COALESCE(SUM(cost_microusd), 0) AS cost_total')
            ->selectRaw('COALESCE(SUM(CASE WHEN claimed_by IS NOT NULL AND started_at IS NULL THEN 1 ELSE 0 END), 0) AS runtime_unknown')
            ->selectRaw('COALESCE(SUM(CASE WHEN claimed_by IS NOT NULL AND (total_tokens IS NULL OR (finished_at IS NOT NULL AND usage_finalized_at IS NULL)) THEN 1 ELSE 0 END), 0) AS token_unknown')
            ->selectRaw('COALESCE(SUM(CASE WHEN claimed_by IS NOT NULL AND (cost_microusd IS NULL OR (finished_at IS NOT NULL AND usage_finalized_at IS NULL)) THEN 1 ELSE 0 END), 0) AS cost_unknown')
            ->first();
        $runtime = (int) $totals->runtime_total;
        foreach (ProjectAgentRun::whereTaskId($task->id)->whereNotNull('started_at')->whereNull('finished_at')->get() as $run) {
            $runtime += self::elapsed($run, now());
        }
        $usage = [
            'runs' => (int) $totals->run_count,
            'runtime_seconds' => (int) $totals->runtime_unknown ? null : $runtime,
            'reported_runtime_seconds' => $runtime,
            'unknown_runtime_runs' => (int) $totals->runtime_unknown,
            'total_tokens' => (int) $totals->token_unknown ? null : (int) $totals->token_total,
            'reported_total_tokens' => (int) $totals->token_total,
            'unknown_token_runs' => (int) $totals->token_unknown,
            'cost_microusd' => (int) $totals->cost_unknown ? null : (int) $totals->cost_total,
            'reported_cost_microusd' => (int) $totals->cost_total,
            'unknown_cost_runs' => (int) $totals->cost_unknown,
            'runtime_source' => 'server_authorization', 'usage_source' => 'client_reported', 'billing_verified' => false,
        ];
        $remaining = [];
        $blockers = [];
        foreach (['max_runtime_seconds' => 'runtime_seconds', 'max_runs' => 'runs',
            'max_total_tokens' => 'total_tokens', 'max_cost_microusd' => 'cost_microusd'] as $limit => $metric) {
            $remaining[$metric] = $limits[$limit] === null || $usage[$metric] === null
                ? null : max(0, $limits[$limit] - $usage[$metric]);
            if ($limits[$limit] !== null) {
                if ($usage[$metric] === null) {
                    $blockers[] = $metric . '_unknown';
                } elseif ($remaining[$metric] === 0) {
                    $blockers[] = $metric . '_exhausted';
                }
            }
        }
        $enabled = count(array_filter($limits, fn ($value) => $value !== null)) > 0;
        if ($enabled && ProjectAgentRun::whereTaskId($task->id)->whereNotNull('started_at')
            ->whereNotNull('observation_secret_hash')->whereNotIn('status', self::ACTIVE)
            ->whereNull('process_exit_reported_at')->exists()) {
            $blockers[] = 'process_exit_unconfirmed';
        }
        return [
            'version' => 1, 'enabled' => $enabled, 'limits' => $limits, 'usage' => $usage,
            'remaining' => $remaining, 'request_blockers' => $blockers,
            'server_enforcement' => 'admission_and_authorization', 'local_enforcement' => 'cooperative',
        ];
    }

    public static function assertAvailable(array $summary, bool $claim = false): void
    {
        $blockers = $claim ? array_values(array_diff($summary['request_blockers'], ['runs_exhausted'])) : $summary['request_blockers'];
        if ($blockers) {
            throw new ApiException('执行预算不足或用量尚未确认，请负责人处理', ['budget' => $summary, 'blockers' => $blockers]);
        }
    }

    public static function controls(array $input, array $budget): array
    {
        if ($input && (array_diff(array_keys($input), ['version', 'deadline', 'stop_receipts', 'usage_metrics'])
            || ($input['version'] ?? null) !== 1 || ($input['deadline'] ?? null) !== true
            || ($input['stop_receipts'] ?? null) !== true || !is_array($input['usage_metrics'] ?? null)
            || !array_is_list($input['usage_metrics']) || count($input['usage_metrics']) > 2
            || array_filter($input['usage_metrics'], fn ($value) => !in_array($value, ['total_tokens', 'cost_microusd'], true)))) {
            throw new ApiException('执行客户端控制能力格式无效');
        }
        if ($budget['enabled'] && !$input) {
            throw new ApiException('执行预算要求客户端支持截止时间与停止回执');
        }
        foreach (['max_total_tokens' => 'total_tokens', 'max_cost_microusd' => 'cost_microusd'] as $limit => $metric) {
            if ($budget['limits'][$limit] !== null && !in_array($metric, $input['usage_metrics'] ?? [], true)) {
                throw new ApiException('执行预算要求客户端提供对应的用量读取能力');
            }
        }
        return $input;
    }

    public static function snapshot(array $summary): array
    {
        return [
            'version' => 1, 'enabled' => $summary['enabled'], 'limits' => $summary['limits'],
            'run_limits' => array_intersect_key($summary['remaining'], array_flip(['runtime_seconds', 'total_tokens', 'cost_microusd'])),
            'usage_source' => 'client_reported', 'billing_verified' => false,
        ];
    }

    public static function elapsed(ProjectAgentRun $run, CarbonInterface $at): int
    {
        return $run->started_at ? max(0, min($at->getTimestamp(), $run->expires_at->getTimestamp()) - $run->started_at->getTimestamp()) : 0;
    }

    /** Call while holding the task lock. Ending authorization cannot prove local process exit. */
    public static function finish(ProjectAgentRun $run, ?string $status = null): void
    {
        if (!$run->finished_at) {
            $run->finished_at = now()->min($run->expires_at);
            $run->runtime_seconds = $run->started_at ? self::elapsed($run, $run->finished_at) : ($run->claimed_by ? null : 0);
        }
        if ($status !== null) {
            $run->status = $status;
            $run->secret_hash = null;
        }
        $run->save();
    }

    public static function expireRuns(?int $taskId = null): void
    {
        $query = ProjectAgentRun::whereIn('status', self::ACTIVE)->where('expires_at', '<=', now());
        if ($taskId !== null) {
            $query->whereTaskId($taskId);
        }
        foreach ($query->orderBy('id')->limit(100)->get(['id', 'task_id']) as $candidate) {
            AbstractModel::transaction(function () use ($candidate) {
                ProjectTask::withTrashed()->whereId($candidate->task_id)->lockForUpdate()->first();
                $run = ProjectAgentRun::whereId($candidate->id)->lockForUpdate()->first();
                if ($run && in_array($run->status, self::ACTIVE, true) && $run->expires_at->lte(now())) {
                    self::finish($run, 'expired');
                }
            });
        }
    }
}
