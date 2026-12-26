<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\AbstractModel;
use App\Models\AutomationToken;
use App\Models\ProjectAgentRun;
use App\Models\ProjectFlowItem;
use App\Models\ProjectTask;
use App\Models\User;

class TaskAgentExecution
{
    public static function request(ProjectTask $task, int $revision): ProjectAgentRun
    {
        return AbstractModel::transaction(function () use ($task, $revision) {
            $task = ProjectTask::whereId($task->id)->lockForUpdate()->firstOrFail();
            $record = TaskAutomation::current($task, $revision);
            if ($record->paused || $task->complete_at || $task->archived_at) {
                throw new ApiException('任务当前无法启动 Agent 执行');
            }
            TaskExecutionBudget::expireRuns((int) $task->id);
            if ($existing = ProjectAgentRun::whereTaskId($task->id)->whereIn('status', ['queued', 'running', 'waiting'])->first()) {
                return $existing;
            }
            $budget = TaskExecutionBudget::summary($task, $record);
            TaskExecutionBudget::assertAvailable($budget);
            $attempts = ProjectAgentRun::whereTaskId($task->id)->where('task_revision', $record->revision)->whereIn('status', ['failed', 'expired'])->count();
            if ($attempts >= 3) {
                TaskAutomation::requireHuman();
            }
            $state = ProjectFlowItem::find($task->flow_item_id)?->workflow_key;
            if ($state === 'triage') {
                $ready = ProjectFlowItem::whereProjectId($task->project_id)->where('workflow_key', 'ready')->firstOrFail();
                $task->updateTask(['flow_item_id' => $ready->id]);
            }
            if (!in_array($state, ['triage', 'ready', 'running'], true)) {
                throw new ApiException('请先处理任务审核或阻塞事项');
            }
            TaskDeliveryGate::assertReady($task, ProjectFlowItem::whereProjectId($task->project_id)->where('workflow_key', 'running')->firstOrFail());
            $run = ProjectAgentRun::createInstance([
                'task_id' => $task->id, 'project_id' => $task->project_id, 'task_revision' => $record->revision,
                'requested_by' => User::userid(), 'status' => 'queued',
                'capabilities' => ['repository' => $record->repository, 'actions' => ['analyze', 'implement', 'test', 'pull_request'],
                    'production' => false, 'max_attempts' => 3, 'attempt' => $attempts + 1, 'acceptance' => $record->policy['acceptance'],
                    'budget' => TaskExecutionBudget::snapshot($budget)],
                'expires_at' => now()->addSeconds(max(60, min(3600, (int) config('dootask.project_automation.run_ttl', 1800))))->startOfSecond(),
            ]);
            $run->save();
            $record->waiting_reason = null;
            $record->waiting_source = null;
            $record->next_review_at = null;
            $record->save();
            TaskAutomation::event($task, 'run.queued', ['run_id' => $run->id, 'expires_at' => $run->expires_at->toIso8601String()]);
            return $run;
        });
    }

    public static function claim(ProjectTask $task, int $runId, AutomationToken $token, array $identity, string $claimId, array $control = []): array
    {
        return AbstractModel::transaction(function () use ($task, $runId, $token, $identity, $claimId, $control) {
            $task = ProjectTask::whereId($task->id)->lockForUpdate()->firstOrFail();
            $run = ProjectAgentRun::whereTaskId($task->id)->lockForUpdate()->findOrFail($runId);
            $record = TaskAutomation::current($task, (int) $run->task_revision);
            $claimId = trim($claimId) === '' ? bin2hex(random_bytes(16)) : ProjectAutomationSchema::text($claimId, 1, 100);
            $claimHash = hash('sha256', $claimId);
            if (!$token->allowsProject((int) $task->project_id) || $run->expires_at->lte(now())
                || $record->paused || $task->complete_at || $task->archived_at) {
                throw new ApiException('执行请求已领取、已失效或未获授权');
            }

            if ($run->status === 'running' && (int) $run->token_id === (int) $token->id
                && $run->claim_request_hash && hash_equals($run->claim_request_hash, $claimHash)) {
                $secret = self::claimSecret($run, $token, $claimId);
                if (!$run->secret_hash || !hash_equals($run->secret_hash, hash('sha256', $secret))) {
                    throw new ApiException('执行密钥无法恢复，请等待运行过期后重试');
                }
                return self::claimResponse($run, $token, $claimId, $secret);
            }

            if ($run->status !== 'queued') {
                throw new ApiException('执行请求已领取、已失效或未获授权');
            }
            $budget = TaskExecutionBudget::summary($task, $record);
            TaskExecutionBudget::assertAvailable($budget, true);
            $control = TaskExecutionBudget::controls($control, $budget);
            $identity = array_intersect_key($identity, array_flip(['client', 'model', 'session_id', 'archive_url', 'model_missing_reason']));
            $identity['client'] = ProjectAutomationSchema::text($identity['client'] ?? '', 1, 80);
            foreach (['model', 'session_id', 'archive_url', 'model_missing_reason'] as $field) {
                if (isset($identity[$field])) {
                    $identity[$field] = ProjectAutomationSchema::text($identity[$field], 0, 1000);
                }
            }
            if (empty($identity['model'])) {
                $identity['model'] = null;
                $identity['model_missing_reason'] = '执行客户端未提供可核实的模型标识';
            }
            if (strlen(json_encode($identity)) > 4000) {
                throw new ApiException('执行身份信息过长');
            }
            $secret = self::claimSecret($run, $token, $claimId);
            $run->claimed_by = $token->userid;
            $run->token_id = $token->id;
            $run->identity = $identity;
            $run->secret_hash = hash('sha256', $secret);
            $run->claim_request_hash = $claimHash;
            $run->observation_secret_hash = hash('sha256', self::observationSecret($run, $token, $claimId));
            $run->started_at = now()->startOfSecond();
            $deadlineSource = 'run_ttl';
            if ($budget['remaining']['runtime_seconds'] !== null) {
                $budgetDeadline = $run->started_at->copy()->addSeconds($budget['remaining']['runtime_seconds']);
                if ($budgetDeadline->lte($run->expires_at)) {
                    $run->expires_at = $budgetDeadline;
                    $deadlineSource = 'task_runtime';
                }
            }
            $run->capabilities = array_replace($run->capabilities, [
                'budget' => TaskExecutionBudget::snapshot($budget) + ['deadline_source' => $deadlineSource], 'client_control' => $control,
            ]);
            $run->status = 'running';
            $run->save();
            $target = ProjectFlowItem::whereProjectId($task->project_id)->where('workflow_key', 'running')->firstOrFail();
            if ((int) $task->flow_item_id !== (int) $target->id) {
                $task->updateTask(['flow_item_id' => $target->id]);
            }
            TaskAutomation::event($task, 'run.claimed', ['run_id' => $run->id, 'identity' => $identity]);
            return self::claimResponse($run, $token, $claimId, $secret);
        });
    }

    private static function observationSecret(ProjectAgentRun $run, AutomationToken $token, string $claimId): string
    {
        return hash_hmac('sha256', implode("\n", ['project-agent-observation', $run->id, $token->id, $claimId]), (string) config('app.key'));
    }

    private static function claimResponse(ProjectAgentRun $run, AutomationToken $token, string $claimId, string $secret): array
    {
        $result = ['run' => $run, 'run_secret' => $secret, 'server_time' => now()->toISOString()];
        $observationSecret = self::observationSecret($run, $token, $claimId);
        if ($run->observation_secret_hash && hash_equals($run->observation_secret_hash, hash('sha256', $observationSecret))) {
            $result['observation_secret'] = $observationSecret;
            $result['observation_expires_at'] = $run->expires_at->copy()->addDays(7)->toIso8601String();
        }
        return $result;
    }

    private static function claimSecret(ProjectAgentRun $run, AutomationToken $token, string $claimId): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new ApiException('执行密钥服务暂不可用');
        }
        return hash_hmac('sha256', implode("\n", ['project-agent-run', $run->id, $token->id, $claimId]), $key);
    }

    public static function report(ProjectTask $task, int $runId, AutomationToken $token, string $secret, string $status, string $summary, string $key): ProjectAgentRun
    {
        return AbstractModel::transaction(function () use ($task, $runId, $token, $secret, $status, $summary, $key) {
            $task = ProjectTask::whereId($task->id)->lockForUpdate()->firstOrFail();
            $run = ProjectAgentRun::whereTaskId($task->id)->lockForUpdate()->findOrFail($runId);
            if ((int) $run->token_id !== (int) $token->id || !$run->secret_hash
                || !hash_equals($run->secret_hash, hash('sha256', $secret)) || $run->expires_at->lte(now())) {
                throw new ApiException('执行身份已失效或未获授权');
            }
            $payload = ['run_id' => $runId, 'status' => $status, 'summary' => ProjectAutomationSchema::text($summary, 1, 4000)];
            if (TaskAutomation::duplicate($task, $key, $payload)) {
                return $run;
            }
            $record = TaskAutomation::current($task, (int) $run->task_revision);
            if (!in_array($run->status, ['running', 'waiting'], true) || !in_array($status, ['running', 'waiting', 'succeeded', 'failed'], true)
                || $record->paused || $task->complete_at || $task->archived_at) {
                throw new ApiException('执行状态已结束或任务已暂停');
            }
            if ($run->process_exit_reported_at && !in_array($status, ['succeeded', 'failed'], true)) {
                throw new ApiException('本机执行已结束，请回报终态');
            }
            $run->status = $status;
            $run->summary = $summary;
            if (in_array($status, ['succeeded', 'failed'], true)) {
                TaskExecutionBudget::finish($run);
            } else {
                $run->save();
            }
            if (in_array($status, ['failed', 'waiting'], true)) {
                $record->waiting_reason = $summary;
                $record->waiting_source = 'run';
                $record->next_review_at = now()->addHour();
                $record->save();
            } elseif ($status === 'running' || $status === 'succeeded') {
                $record->waiting_reason = null;
                $record->waiting_source = null;
                $record->next_review_at = null;
                $record->save();
            }
            TaskAutomation::event($task, 'run.reported', $payload, $key);
            // A successful execution is a report, never proof that delivery requirements passed.
            return $run;
        });
    }

    public static function pause(ProjectTask $task, int $revision, bool $paused, string $reason): void
    {
        TaskAutomation::requireHuman();
        AbstractModel::transaction(function () use ($task, $revision, $paused, $reason) {
            $task = ProjectTask::whereId($task->id)->lockForUpdate()->firstOrFail();
            $record = TaskAutomation::current($task, $revision);
            $record->paused = $paused;
            $record->save();
            TaskAutomation::invalidate($task, $record, ProjectAutomationSchema::text($reason, 1, 2000));
            TaskAutomation::event($task, $paused ? 'task.paused' : 'task.resumed', ['reason' => $reason]);
        });
    }
}
