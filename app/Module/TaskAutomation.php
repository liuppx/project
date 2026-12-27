<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\AbstractModel;
use App\Models\AutomationToken;
use App\Models\Project;
use App\Models\ProjectAgentRun;
use App\Models\ProjectAutomationVersion;
use App\Models\ProjectFlowItem;
use App\Models\ProjectLifecycleEvent;
use App\Models\ProjectPermission;
use App\Models\ProjectTask;
use App\Models\ProjectTaskAutomation;
use App\Models\User;
use App\Services\RequestContext;
use Illuminate\Support\Str;

class TaskAutomation
{
    public static function isAgent(): bool
    {
        $user = RequestContext::get('auth');
        return request()->attributes->has('automation_token') || (is_object($user) && (bool) $user->bot);
    }

    public static function executionOnly(): bool
    {
        $token = request()->attributes->get('automation_token');
        return $token instanceof AutomationToken && $token->allowsScope(AutomationToken::SCOPE_AGENT_EXECUTION);
    }

    public static function requireHuman(): void
    {
        if (self::isAgent()) {
            throw new ApiException('此操作需要实际审核人确认');
        }
    }

    public static function assertWritable(ProjectTask $task): void
    {
        if (self::isAgent() && ProjectTaskAutomation::whereTaskId($task->id)->where('paused', true)->exists()) {
            throw new ApiException('任务自动化已暂停');
        }
    }

    public static function sortTasks(Project $project, array $sort): void
    {
        AbstractModel::transaction(function () use ($project, $sort) {
            // Hold destination columns until all task writes commit, so configuration
            // migration cannot remove a column between validation and assignment.
            foreach ($sort as $item) {
                if (!is_array($item) || !intval($item['id'] ?? 0) || !is_array($item['task'] ?? null)) {
                    continue;
                }
                ProjectAutomation::lockTaskColumn((int) $project->id, (int) $item['id']);
            }
            foreach ($sort as $item) {
                if (!is_array($item) || !intval($item['id'] ?? 0) || !is_array($item['task'] ?? null)) {
                    continue;
                }
                foreach (array_values($item['task']) as $index => $taskId) {
                    $task = ProjectTask::whereProjectId($project->id)->whereNull('complete_at')->lockForUpdate()->find($taskId);
                    if (!$task) {
                        continue;
                    }
                    self::assertWritable($task);
                    if ((int) $task->column_id !== (int) $item['id']) {
                        ProjectPermission::userTaskPermission($project, ProjectPermission::TASK_MOVE, $task);
                    }
                    $task->column_id = (int) $item['id'];
                    $task->sort = $index;
                    $task->save();
                    ProjectTask::whereParentId($task->id)->whereProjectId($project->id)->update(['column_id' => (int) $item['id']]);
                }
            }
            $project->addLog('调整任务排序');
        });
    }

    public static function initialize(ProjectTask $task): ?ProjectTaskAutomation
    {
        $project = Project::find($task->project_id);
        if (!$project?->automation_config_id) {
            return null;
        }
        if ($existing = ProjectTaskAutomation::whereTaskId($task->id)->first()) {
            return $existing;
        }
        $config = ProjectAutomationVersion::findOrFail($project->automation_config_id)->configuration;
        $policy = ['require_pr' => $config['repository'] !== '', 'require_ci' => $config['repository'] !== '',
            'require_tester' => false, 'require_deployment' => false, 'tester_suite' => '', 'tester_case_ids' => [], 'tester_suite_revision' => '',
            'deployment_environment' => 'production', 'config_version' => (int) $project->automation_config_id, 'acceptance' => $config['acceptance']];
        $record = ProjectTaskAutomation::createInstance([
            'project_id' => $task->project_id, 'task_id' => $task->id, 'revision' => 1,
            'risk_level' => 'medium', 'policy' => $policy, 'repository' => $config['repository'], 'paused' => false,
        ]);
        $record->save();
        self::syncGates($task, $record, (int) $project->userid);
        self::event($task, 'task.registered', ['policy' => $policy, 'config_version' => $project->automation_config_id]);
        return $record;
    }

    public static function plan(ProjectTask $task, array $proposal, int $revision): ProjectTaskAutomation
    {
        return AbstractModel::transaction(function () use ($task, $proposal, $revision) {
            $task = ProjectTask::whereId($task->id)->lockForUpdate()->firstOrFail();
            $record = self::current($task, $revision);
            self::assertWritable($task);
            if ($task->complete_at || $task->archived_at) {
                throw new ApiException('请先重新打开任务再调整执行约定');
            }
            if (array_diff(array_keys($proposal), ['risk_level', 'require_tester', 'require_deployment', 'tester_suite', 'tester_suite_revision', 'tester_case_ids', 'deployment_environment', 'acceptance', 'reason', 'budget'])) {
                throw new ApiException('执行约定包含不支持的字段');
            }
            $reason = ProjectAutomationSchema::text($proposal['reason'] ?? '', 1, 2000);
            $risk = $proposal['risk_level'] ?? $record->risk_level;
            if (!in_array($risk, ['low', 'medium', 'high'], true)) {
                throw new ApiException('任务风险级别无效');
            }
            $policy = $record->policy;
            if (array_key_exists('budget', $proposal)) {
                $policy['budget'] = TaskExecutionBudget::proposal($record, $proposal['budget']);
            }
            foreach (['require_tester', 'require_deployment'] as $key) {
                if (array_key_exists($key, $proposal)) {
                    if (!is_bool($proposal[$key])) {
                        throw new ApiException('执行约定的验证要求必须为布尔值');
                    }
                    if ($policy[$key] && !$proposal[$key]) {
                        self::requireHuman();
                    }
                    $policy[$key] = $proposal[$key];
                }
            }
            foreach (['tester_suite', 'tester_suite_revision', 'deployment_environment'] as $field) {
                if (isset($proposal[$field])) {
                    $value = ProjectAutomationSchema::text($proposal[$field], 1, 200);
                    if (!empty($policy[$field]) && $value !== $policy[$field]) {
                        self::requireHuman();
                    }
                    $policy[$field] = $value;
                }
            }
            if (isset($proposal['tester_case_ids'])) {
                $cases = $proposal['tester_case_ids'];
                if (!is_array($cases) || !array_is_list($cases) || count($cases) > 100) {
                    throw new ApiException('测试用例集合格式无效');
                }
                $cases = array_values(array_unique(array_map(fn ($value) => ProjectAutomationSchema::text($value, 1, 100), $cases)));
                if (array_diff($policy['tester_case_ids'] ?? [], $cases)) {
                    self::requireHuman();
                }
                $policy['tester_case_ids'] = $cases;
            }
            if ($policy['require_tester'] && (empty($policy['tester_suite']) || empty($policy['tester_suite_revision']) || empty($policy['tester_case_ids']))) {
                throw new ApiException('请指定 Tester 套件和必需用例集合');
            }
            if (isset($proposal['acceptance'])) {
                $criteria = $proposal['acceptance'];
                if (!is_array($criteria) || count($criteria) < 1 || count($criteria) > 20) {
                    throw new ApiException('请提供可观察的验收条件');
                }
                $criteria = array_map(fn ($value) => ProjectAutomationSchema::text($value, 1, 500), $criteria);
                if ($criteria !== $policy['acceptance']) {
                    self::requireHuman();
                }
                $policy['acceptance'] = $criteria;
            }
            if (['low' => 0, 'medium' => 1, 'high' => 2][$risk] < ['low' => 0, 'medium' => 1, 'high' => 2][$record->risk_level]) {
                self::requireHuman();
            }
            // A risk declaration can add protection but cannot disable platform requirements.
            if ($policy['require_deployment']) {
                $risk = 'high';
            }
            $previousRisk = $record->risk_level;
            $record->risk_level = $risk;
            $record->policy = $policy;
            self::invalidate($task, $record, '执行约定已变更');
            self::syncGates($task, $record, (int) Project::findOrFail($task->project_id)->userid);
            self::event($task, 'task.policy', ['reason' => $reason, 'previous_risk_level' => $previousRisk, 'risk_level' => $risk, 'policy' => $policy]);
            return $record->fresh();
        });
    }

    private static function syncGates(ProjectTask $task, ProjectTaskAutomation $record, int $reviewer): void
    {
        $required = [];
        if ($record->risk_level === 'high') {
            $required[] = 'solution';
        }
        if ($record->risk_level !== 'low') {
            $required[] = 'acceptance';
        }
        if ($record->policy['require_deployment']) {
            $required[] = 'deployment';
        }
        $gates = $task->delivery_gates ?: [];
        foreach ($required as $kind) {
            if (!isset($gates[$kind])) {
                $gates[$kind] = ['reviewer_id' => $reviewer, 'revision' => 1, 'status' => 'pending',
                    'evidence' => '', 'decided_by' => null, 'decided_at' => null];
            }
            $gates[$kind]['managed'] = true;
        }
        // Existing human requirements are preserved even when risk is reduced.
        $task->delivery_gates = $gates ?: null;
        $task->save();
        TaskDeliveryGate::syncIndex($task);
    }

    public static function current(ProjectTask $task, ?int $revision = null): ProjectTaskAutomation
    {
        $record = ProjectTaskAutomation::whereTaskId($task->id)->first();
        if (!$record) {
            throw new ApiException('任务尚未启用 Agent 协作');
        }
        if ($revision !== null && (int) $record->revision !== $revision) {
            throw new ApiException('任务版本已更新，请刷新后重试');
        }
        return $record;
    }

    public static function target(ProjectTask $task, int $revision, string $sha, int $pullNumber, ?int $reportedRunId = null): ProjectTaskAutomation
    {
        return AbstractModel::transaction(function () use ($task, $revision, $sha, $pullNumber, $reportedRunId) {
            $task = ProjectTask::whereId($task->id)->lockForUpdate()->firstOrFail();
            $record = self::current($task, $revision);
            self::assertWritable($task);
            // A retry can supersede a report without changing the task revision.
            if ($reportedRunId !== null) {
                $review = TaskReview::summary($task, $record, User::userid());
                if ($reportedRunId < 1 || $pullNumber < 1 || ($review['report']['run_id'] ?? null) !== $reportedRunId
                    || ($review['next_step']['action'] ?? null) !== 'link_target') {
                    throw new ApiException('交付信息已变化，请刷新后重新核对执行报告');
                }
            }
            if (!preg_match('/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/D', $sha) || $pullNumber < 0 || $pullNumber > 4294967295
                || !$record->repository || $task->complete_at || $task->archived_at) {
                throw new ApiException('请提供有效的目标提交和 PR');
            }
            if ($record->head_sha !== $sha || (int) $record->pull_number !== $pullNumber) {
                $record->head_sha = $sha;
                $record->pull_number = $pullNumber ?: null;
                self::invalidate($task, $record, '交付版本已变更', true);
                $payload = ['head_sha' => $sha, 'pull_number' => $pullNumber];
                if ($reportedRunId !== null) {
                    $payload['reported_run_id'] = $reportedRunId;
                }
                self::event($task, 'task.target', $payload);
            }
            return $record->fresh();
        });
    }

    public static function invalidate(ProjectTask $task, ProjectTaskAutomation $record, string $reason, bool $preserveRuns = false): void
    {
        $record->revision++;
        $record->waiting_reason = $reason;
        $record->waiting_source = null;
        $record->next_review_at = null;
        $record->save();
        ProjectAutomationReconciler::resetForRevision($record);
        $runs = ProjectAgentRun::whereTaskId($task->id)->whereIn('status', ['queued', 'running', 'waiting']);
        if ($preserveRuns) {
            $runs->update(['task_revision' => $record->revision]);
        } else {
            foreach ($runs->lockForUpdate()->get() as $run) {
                TaskExecutionBudget::finish($run, 'cancelled');
            }
        }
        TaskDeliveryGate::invalidate($task, array_keys(TaskDeliveryGate::KINDS), true);
        $task->save();
    }

    public static function contentChanged(ProjectTask $task): bool
    {
        if ($record = ProjectTaskAutomation::whereTaskId($task->id)->first()) {
            self::invalidate($task, $record, '任务内容已变更');
            self::event($task, 'task.revised', ['reason' => '任务内容已变更']);
            return true;
        }
        return false;
    }

    public static function syncProjectPolicy(ProjectTaskAutomation $record, ProjectAutomationVersion $version): void
    {
        $configuration = $version->configuration;
        $policy = $record->policy;
        $previous = ProjectAutomationVersion::find($policy['config_version'] ?? 0)?->configuration;
        if (!$previous || $policy['acceptance'] === $previous['acceptance']) {
            $policy['acceptance'] = $configuration['acceptance'];
        }
        $policy['require_pr'] = $policy['require_ci'] = $configuration['repository'] !== '';
        $policy['config_version'] = (int) $version->id;
        $record->policy = $policy;
        if ($record->repository !== $configuration['repository']) {
            $record->head_sha = null;
            $record->pull_number = null;
        }
        $record->repository = $configuration['repository'];
    }

    public static function reopened(ProjectTask $task): void
    {
        $project = Project::findOrFail($task->project_id);
        $record = ProjectTaskAutomation::whereTaskId($task->id)->first();
        if (!$record && !$project->automation_config_id) {
            TaskDeliveryGate::invalidate($task, ['deployment', 'acceptance']);
            return;
        }
        self::requireHuman();
        $record ??= self::initialize($task);
        if ($project->automation_config_id) {
            self::syncProjectPolicy($record, ProjectAutomationVersion::findOrFail($project->automation_config_id));
        }
        self::invalidate($task, $record, '任务已重新打开');
        self::event($task, 'task.reopened', ['reason' => '任务已重新打开']);
    }

    public static function assertReady(ProjectTask $task, ?ProjectFlowItem $target): void
    {
        $record = ProjectTaskAutomation::whereTaskId($task->id)->first();
        if (!$record) {
            return;
        }
        if ($target?->workflow_key === 'cancelled' || ($task->complete_at && $target?->workflow_key === 'triage')) {
            self::requireHuman();
        }
        self::assertWritable($task);
        if (in_array($target?->workflow_key, ['triage', 'blocked', 'cancelled', 'review'], true)) {
            return;
        }
        if ($record->paused && self::isAgent()) {
            throw new ApiException('任务自动化已暂停');
        }
        if ($target?->workflow_key === 'ready') {
            if (empty($record->policy['acceptance'])) {
                throw new ApiException('请提供可观察的验收条件');
            }
        }
        if (!$target || $target->status === 'end' || $target->workflow_key === 'acceptance') {
            if (self::missingEvidence($record)) {
                throw new ApiException('交付证据尚未齐全或已过期', ['missing' => self::missingEvidence($record)]);
            }
        }
    }

    public static function missingEvidence(ProjectTaskAutomation $record): array
    {
        return TaskDeliveryEvidence::assessment($record)['missing'];
    }

    /** A manual move can leave a hold created by the transition API. Preserve independent run/sync alerts. */
    public static function stateChanged(ProjectTask $task, int $before): void
    {
        $record = ProjectTaskAutomation::whereTaskId($task->id)->first();
        if (!$record) {
            return;
        }
        $state = ProjectFlowItem::find($task->flow_item_id)?->workflow_key;
        if ($record->waiting_source === 'transition') {
            $record->waiting_reason = null;
            $record->waiting_source = null;
            $record->next_review_at = null;
            $record->save();
        }
        self::event($task, 'task.state', ['before' => $before, 'after' => $task->flow_item_id, 'workflow_key' => $state]);
    }

    public static function transition(ProjectTask $task, int $revision, string $state, string $reason, string $key): ProjectLifecycleEvent
    {
        return AbstractModel::transaction(function () use ($task, $revision, $state, $reason, $key) {
            $task = ProjectTask::whereId($task->id)->lockForUpdate()->firstOrFail();
            $payload = ['revision' => $revision, 'state' => $state, 'reason' => ProjectAutomationSchema::text($reason, 1, 2000)];
            if ($event = self::duplicate($task, $key, $payload)) {
                return $event;
            }
            $record = self::current($task, $revision);
            self::assertWritable($task);
            if ($task->archived_at || !isset(ProjectAutomationSchema::STATES[$state])) {
                throw new ApiException('任务状态不存在或任务已归档');
            }
            if ($state === 'cancelled' || ($task->complete_at && $state === 'triage')) {
                self::requireHuman();
            }
            $target = ProjectFlowItem::whereProjectId($task->project_id)->where('workflow_key', $state)->firstOrFail();
            $task->updateTask(['flow_item_id' => $target->id]);
            $record->refresh();
            if ($state === 'blocked' || $state === 'review') {
                $record->waiting_reason = trim($reason);
                $record->waiting_source = 'transition';
                $record->next_review_at = now()->addDay();
            } else {
                $record->waiting_reason = null;
                $record->waiting_source = null;
                $record->next_review_at = null;
            }
            $record->save();
            // updateTask writes the authoritative state-change event for all entry points.
            return self::event($task, 'task.transition.request', $payload, $key);
        });
    }

    public static function duplicate(ProjectTask $task, string $key, array $payload): ?ProjectLifecycleEvent
    {
        if (!preg_match('/^[A-Za-z0-9_.:-]{8,170}$/D', $key)) {
            throw new ApiException('请提供有效的事件幂等键');
        }
        $event = ProjectLifecycleEvent::whereProjectId($task->project_id)->where('event_key', $key)->first();
        if ($event && ((int) $event->task_id !== (int) $task->id || !hash_equals($event->payload_hash, hash('sha256', json_encode($payload))))) {
            throw new ApiException('事件幂等键已用于其他请求');
        }
        return $event;
    }

    public static function event(ProjectTask $task, string $kind, array $payload, ?string $key = null, ?string $actor = null): ProjectLifecycleEvent
    {
        $record = ProjectTaskAutomation::whereTaskId($task->id)->first();
        $actor ??= RequestContext::get('project_automation_actor') ?: (self::isAgent() ? 'agent' : (User::userid() > 0 ? 'human' : 'system'));
        $event = ProjectLifecycleEvent::createInstance([
            'project_id' => $task->project_id, 'task_id' => $task->id, 'event_key' => $key ?: (string) Str::uuid(),
            'kind' => $kind, 'actor_type' => $actor,
            'actor_id' => in_array($actor, ['human', 'agent'], true) ? User::userid() : 0, 'task_revision' => $record?->revision ?? 0,
            'policy_version' => '1', 'payload_hash' => hash('sha256', json_encode($payload)), 'payload' => $payload,
        ]);
        $event->save();
        return $event;
    }
}
