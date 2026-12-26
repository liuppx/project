<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\AbstractModel;
use App\Models\AutomationToken;
use App\Models\ProjectAgentRun;
use App\Models\ProjectTask;

/** Bounded client observations remain separate from execution authorization and delivery evidence. */
class TaskExecutionObservation
{
    public const STOP_REASONS = [
        'process_completed', 'project_paused', 'task_revision_changed', 'run_cancelled', 'run_expired',
        'run_state_changed', 'budget_runtime', 'budget_tokens', 'budget_cost', 'local_signal',
        'project_control_unavailable', 'supervisor_restarted', 'supervisor_exception', 'usage_unavailable',
    ];

    public static function record(ProjectTask $task, int $runId, AutomationToken $token, string $secret, array $input): ProjectAgentRun
    {
        return AbstractModel::transaction(function () use ($task, $runId, $token, $secret, $input) {
            $task = ProjectTask::whereId($task->id)->lockForUpdate()->firstOrFail();
            $run = ProjectAgentRun::whereTaskId($task->id)->lockForUpdate()->findOrFail($runId);
            if ((int) $run->token_id !== (int) $token->id || (int) $run->claimed_by !== (int) $token->userid
                || !$token->allowsProject((int) $task->project_id) || !$run->observation_secret_hash
                || !hash_equals($run->observation_secret_hash, hash('sha256', $secret))
                || $run->expires_at->copy()->addDays(7)->lte(now())) {
                throw new ApiException('执行观察凭据已失效或未获授权');
            }
            $payload = self::payload($input);
            $hash = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE));
            if ($payload['sequence'] === $run->observation_sequence && $run->observation_payload_hash
                && hash_equals($run->observation_payload_hash, $hash)) {
                return $run;
            }
            if ($payload['sequence'] !== $run->observation_sequence + 1) {
                throw new ApiException('执行观察序号已过期或内容冲突');
            }
            $savedStop = isset($run->observation['stop']) ? self::normalizeStop($run->observation['stop']) : null;
            if ($run->usage_finalized_at || ($run->process_exit_reported_at
                && (empty($payload['usage_final']) || !isset($payload['usage'])
                    || (isset($payload['stop']) && $payload['stop'] !== $savedStop)))) {
                throw new ApiException('本机退出回执已确认，不能继续修改观察记录');
            }
            if (!empty($payload['usage_final']) && !$run->process_exit_reported_at
                && ($payload['stop']['process_group_exited'] ?? null) !== true) {
                throw new ApiException('最终用量需要同时确认本机进程已退出');
            }
            foreach ($payload['usage'] ?? [] as $metric => $value) {
                if ($run->{$metric} !== null && ($value === null || $value < $run->{$metric})) {
                    throw new ApiException('执行累计用量不能减少或改为未知');
                }
                $run->{$metric} = $value;
            }
            $observation = $run->observation ?: [];
            $previousStop = $savedStop;
            if (array_key_exists('stop', $payload)) {
                $observation['stop'] = $payload['stop'];
                if ($payload['stop']['process_group_exited'] === true) {
                    $run->process_exit_reported_at = now();
                    TaskExecutionBudget::finish($run);
                }
            }
            $observation['usage_source'] = 'client_reported';
            $observation['billing_verified'] = false;
            if (!empty($payload['usage_final'])) {
                $run->usage_finalized_at = now();
            }
            $observation['received_at'] = now()->toIso8601String();
            $run->observation = $observation;
            $run->observation_sequence = $payload['sequence'];
            $run->observation_payload_hash = $hash;
            $run->save();

            $record = TaskAutomation::current($task);
            $summary = TaskExecutionBudget::summary($task, $record);
            $exhausted = array_values(array_intersect($summary['request_blockers'], [
                'runtime_seconds_exhausted', 'total_tokens_exhausted', 'cost_microusd_exhausted',
            ]));
            $stopping = isset($payload['stop']) && $payload['stop']['reason'] !== 'process_completed';
            if (in_array($run->status, TaskExecutionBudget::ACTIVE, true) && ($exhausted || $stopping)) {
                TaskExecutionBudget::finish($run, 'cancelled');
                $record->waiting_reason = $exhausted ? '执行预算已达到上限，请负责人处理' : '本机执行已停止，等待负责人处理';
                $record->waiting_source = 'stop';
                $record->next_review_at = now();
                $record->save();
                TaskAutomation::event($task, $exhausted ? 'run.budget_exhausted' : 'run.stopped', [
                    'run_id' => $run->id, 'run_revision' => $run->task_revision, 'reasons' => $exhausted,
                ]);
            }
            if (isset($payload['stop']) && $previousStop !== $payload['stop']) {
                TaskAutomation::event($task, 'run.observed', [
                    'run_id' => $run->id, 'run_revision' => $run->task_revision,
                    'source' => 'client_reported', 'stop' => $payload['stop'],
                ]);
            }
            return $run;
        });
    }

    private static function payload(array $input): array
    {
        if (array_diff(array_keys($input), ['sequence', 'usage', 'usage_final', 'stop'])
            || !is_int($input['sequence'] ?? null) || $input['sequence'] < 1 || $input['sequence'] > 4_294_967_295
            || (!array_key_exists('usage', $input) && !array_key_exists('stop', $input))) {
            throw new ApiException('执行观察数据格式无效');
        }
        $payload = ['sequence' => $input['sequence']];
        if (array_key_exists('usage', $input)) {
            $usage = $input['usage'];
            if (!is_array($usage) || !$usage || array_diff(array_keys($usage), ['total_tokens', 'cost_microusd'])) {
                throw new ApiException('执行用量格式无效');
            }
            $payload['usage'] = [];
            foreach (['total_tokens', 'cost_microusd'] as $metric) {
                if (!array_key_exists($metric, $usage)) {
                    continue;
                }
                $value = $usage[$metric];
                if ($value !== null && (!is_int($value) || $value < 0 || $value > TaskExecutionBudget::MAX_COUNTER)) {
                    throw new ApiException('执行累计用量格式无效，请提供非负整数或空值');
                }
                $payload['usage'][$metric] = $value;
            }
        }
        if (array_key_exists('stop', $input)) {
            $stop = $input['stop'];
            if (!is_array($stop) || array_diff(array_keys($stop), ['reason', 'host_interrupt', 'process_group_exited', 'exit_code'])
                || !in_array($stop['reason'] ?? null, self::STOP_REASONS, true)
                || !in_array($stop['host_interrupt'] ?? null, ['not_requested', 'requested', 'confirmed', 'unavailable'], true)
                || !array_key_exists('process_group_exited', $stop)
                || ($stop['process_group_exited'] !== null && !is_bool($stop['process_group_exited']))
                || (isset($stop['exit_code']) && (!is_int($stop['exit_code']) || $stop['exit_code'] < -255 || $stop['exit_code'] > 255))) {
                throw new ApiException('本机停止回执格式无效');
            }
            $payload['stop'] = self::normalizeStop($stop);
        }
        if (array_key_exists('usage_final', $input)) {
            if (!is_bool($input['usage_final']) || ($input['usage_final']
                && (!isset($payload['usage']) || count($payload['usage']) !== 2))) {
                throw new ApiException('最终用量标记格式无效，需提供两项累计用量及布尔标记');
            }
            $payload['usage_final'] = $input['usage_final'];
        }
        return $payload;
    }

    private static function normalizeStop(array $stop): array
    {
        return [
            'reason' => $stop['reason'], 'host_interrupt' => $stop['host_interrupt'],
            'process_group_exited' => $stop['process_group_exited'], 'exit_code' => $stop['exit_code'] ?? null,
        ];
    }
}
