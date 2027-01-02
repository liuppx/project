<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\AbstractModel;
use App\Models\ProjectTaskDeliveryGate;
use App\Models\ProjectFlowItem;
use App\Models\ProjectTask;
use App\Models\ProjectTaskAutomation;
use App\Models\ProjectLog;
use App\Models\ProjectUser;
use App\Models\WebSocketDialogMsg;
use Illuminate\Support\Facades\DB;

class TaskDeliveryGate
{
    public const KINDS = ['solution' => '方案评审', 'deployment' => '部署确认', 'acceptance' => '最终验收'];

    public static function approvalBlocker(string $kind, ?ProjectTaskAutomation $record, ?string $state, array $missing): ?string
    {
        if (!$record) {
            return null;
        }
        return match (true) {
            $kind === 'deployment' && !$record->head_sha => 'target',
            $kind === 'acceptance' && $missing => 'evidence',
            $kind === 'acceptance' && $state !== 'acceptance' => 'workflow',
            default => null,
        };
    }

    /** Keep the relational workbench index aligned with the task JSON contract. */
    public static function syncIndex(ProjectTask $task): void
    {
        $gates = $task->delivery_gates ?: [];
        if (!$gates) {
            self::removeIndex((int) $task->id);
            return;
        }
        $automation = ProjectTaskAutomation::whereTaskId($task->id)->first();
        $workflowKey = ProjectFlowItem::find($task->flow_item_id)?->workflow_key;
        $missingEvidence = $automation && isset($gates['acceptance']) ? TaskDeliveryEvidence::assessment($automation, $task)['missing'] : [];
        $existing = ProjectTaskDeliveryGate::whereTaskId($task->id)->get()->keyBy('kind');
        $rows = [];
        $changed = false;
        foreach (self::KINDS as $kind => $_label) {
            $gate = $gates[$kind] ?? null;
            if (!is_array($gate)) {
                continue;
            }
            $reviewer = (int) ($gate['reviewer_id'] ?? 0);
            $decidedBy = (int) ($gate['decided_by'] ?? 0);
            $actionable = ($gate['status'] ?? '') === 'pending' && $reviewer > 0 && !$task->complete_at && !$task->archived_at
                && ($kind !== 'solution' || !empty($gate['proposal_snapshot']))
                && !self::approvalBlocker($kind, $automation, $workflowKey, $missingEvidence);
            $previous = $existing->get($kind);
            $unchanged = $previous && (int) $previous->revision === (int) ($gate['revision'] ?? 1)
                && $previous->status === ($gate['status'] ?? 'pending') && $previous->actionable === $actionable
                && (int) $previous->reviewer_id === $reviewer;
            $changed = $changed || !$unchanged || (int) $previous->project_id !== (int) $task->project_id
                || (int) $previous->decided_by !== $decidedBy || $previous->decided_at?->toDateTimeString() !== ($gate['decided_at'] ?? null)
                || $previous->managed !== !empty($gate['managed']) || $previous->evidence !== ($gate['evidence'] ?? '');
            $rows[] = [
                'task_id' => (int) $task->id,
                'project_id' => (int) $task->project_id,
                'kind' => $kind,
                'reviewer_id' => $reviewer > 0 ? $reviewer : null,
                'revision' => max(1, (int) ($gate['revision'] ?? 1)),
                'status' => (string) ($gate['status'] ?? 'pending'),
                'actionable' => $actionable,
                'evidence' => (string) ($gate['evidence'] ?? ''),
                'decided_by' => $decidedBy > 0 ? $decidedBy : null,
                'decided_at' => $gate['decided_at'] ?? null,
                'managed' => !empty($gate['managed']),
                'created_at' => $task->created_at ?: now(),
                'updated_at' => $unchanged ? $previous->updated_at : now(),
            ];
        }
        if (!$changed && count($rows) === $existing->count()) {
            return;
        }
        ProjectTaskDeliveryGate::whereTaskId($task->id)->delete();
        if ($rows) {
            DB::table('project_task_delivery_gates')->insert($rows);
        }
    }

    public static function removeIndex(int $taskId): void
    {
        ProjectTaskDeliveryGate::whereTaskId($taskId)->delete();
    }

    private static function authorizeConfiguration(ProjectTask $task, int $userid, string $kind): bool
    {
        $managed = ProjectTaskAutomation::whereTaskId($task->id)->exists();
        if ($managed || ($kind === 'solution' && ($task->delivery_gates['solution']['proposal_mode'] ?? '') === 'structured')) {
            TaskAutomation::requireHuman();
        }
        self::assertManager($task, $userid);
        return $managed;
    }

    public static function assertManager(ProjectTask $task, int $userid): void
    {
        if ($task->complete_at || $task->archived_at || $task->project?->archived_at) {
            throw new ApiException('请先重新打开任务再配置关卡');
        }
        $role = $task->useridInTheProject($userid);
        if (!$role || ($role !== 2 && $task->useridInTheTask($userid) !== 2)) {
            throw new ApiException('仅限项目或任务负责人操作');
        }
        if (!TaskReview::visibleTo($task, $userid)) {
            throw new ApiException('无任务权限');
        }
    }

    public static function assertReviewer(ProjectTask $task, int $reviewer): void
    {
        if (!ProjectUser::whereProjectId($task->project_id)->whereUserid($reviewer)->exists()) {
            throw new ApiException('请指定项目内的关卡确认人');
        }
        if (!TaskReview::visibleTo($task, $reviewer)) {
            throw new ApiException('请选择可查看该任务的项目成员');
        }
    }

    public static function preview(ProjectTask $task, int $userid): array
    {
        self::authorizeConfiguration($task, $userid, 'solution');
        $gate = $task->delivery_gates['solution'] ?? [];
        if (($gate['proposal_mode'] ?? '') === 'structured') {
            return [
                'revision' => $gate['revision'],
                'proposal' => $gate['proposal_snapshot'],
                'preview_id' => self::structuredPreviewId($task, $gate),
                'reassign_only' => $gate['status'] !== 'approved',
            ];
        }
        $snapshot = self::proposalSnapshot($task);
        unset($snapshot['captured_at']);
        return [
            'revision' => (int) ($task->delivery_gates['solution']['revision'] ?? 0),
            'proposal' => $snapshot,
            'preview_id' => self::previewId($task, $snapshot),
        ];
    }

    private static function structuredPreviewId(ProjectTask $task, array $gate): string
    {
        return hash('sha256', json_encode([$task->id, $gate['revision'], $gate['proposal_id'], $gate['proposal_sha256']], JSON_THROW_ON_ERROR));
    }

    private static function previewId(ProjectTask $task, array $snapshot): string
    {
        return hash('sha256', json_encode([$task->id, $snapshot['source'], $snapshot['source_message_id'],
            $snapshot['title'], $snapshot['content']], JSON_THROW_ON_ERROR));
    }

    public static function configure(ProjectTask $task, int $userid, string $kind, int $reviewer, int $revision,
        ?string $previewId = null): array
    {
        return AbstractModel::transaction(function () use ($task, $userid, $kind, $reviewer, $revision, $previewId) {
            $locked = ProjectTask::whereId($task->id)->lockForUpdate()->firstOrFail();
            $managed = self::authorizeConfiguration($locked, $userid, $kind);
            if (!array_key_exists($kind, self::KINDS)) {
                throw new ApiException('请指定项目内的关卡确认人');
            }
            self::assertReviewer($locked, $reviewer);
            $gates = $locked->delivery_gates ?: [];
            if (($gates[$kind]['revision'] ?? 0) !== $revision) {
                throw new ApiException('关卡已更新，请刷新后重试');
            }
            $previous = $gates[$kind] ?? [];
            $log = '配置任务确认关卡';
            $gates[$kind] = [
                'reviewer_id' => $reviewer,
                'revision' => $revision + 1,
                'status' => 'pending',
                'evidence' => '',
                'decided_by' => null,
                'decided_at' => null,
            ];
            if ($kind === 'solution' && ($previous['proposal_mode'] ?? '') === 'structured') {
                if ($previewId !== self::structuredPreviewId($locked, $previous)) {
                    throw new ApiException('方案已变化，请重新预览后再发起评审');
                }
                if ($previous['status'] === 'approved') {
                    // Only an explicit human re-open can withdraw a live approval.
                    $gates[$kind] += $previous;
                } else {
                    if ($previous['reviewer_id'] === $reviewer) {
                        return $locked->delivery_gates;
                    }
                    $gates[$kind] = array_replace($previous, ['reviewer_id' => $reviewer, 'revision' => $revision + 1]);
                    $log = '更换方案确认人';
                }
            } elseif ($kind === 'solution') {
                $snapshot = self::proposalSnapshot($locked);
                if ($previewId !== null && $previewId !== self::previewId($locked, $snapshot)) {
                    throw new ApiException('方案已变化，请重新预览后再发起评审');
                }
                if (!empty($previous['proposal_snapshot']) && $previous['status'] === 'pending'
                    && ($previous['proposal_sha256'] ?? '') === $snapshot['sha256']
                    && ($previous['proposal_message_id'] ?? null) === $snapshot['source_message_id']) {
                    if ($previous['reviewer_id'] === $reviewer) {
                        return $locked->delivery_gates;
                    }
                    $log = '更换方案确认人';
                    $snapshot = $previous['proposal_snapshot'];
                }
                $gates[$kind]['proposal_snapshot'] = $snapshot;
                $gates[$kind]['proposal_version'] = $snapshot['proposal_version'];
                $gates[$kind]['proposal_sha256'] = $snapshot['sha256'];
                $gates[$kind]['proposal_message_id'] = $snapshot['source_message_id'];
            }
            if ($managed) {
                $gates[$kind]['managed'] = true;
            }
            $locked->delivery_gates = $gates;
            $locked->save();
            self::syncIndex($locked);
            $entry = $locked->addLog($log, ['gate_kind' => $kind, 'gate' => $gates[$kind]], $userid);
            if ($kind === 'solution' && $gates[$kind]['status'] === 'pending') {
                TaskProposalAlert::queue($locked, $entry, $previous);
            }
            return $gates;
        });
    }

    public static function decide(ProjectTask $task, int $userid, string $kind, int $revision, string $status, string $evidence,
        ?int $proposalId = null, ?string $proposalSha = null, bool $itemized = false): array
    {
        TaskAutomation::requireHuman();
        return AbstractModel::transaction(function () use ($task, $userid, $kind, $revision, $status, $evidence, $proposalId, $proposalSha, $itemized) {
            $locked = ProjectTask::whereId($task->id)->lockForUpdate()->firstOrFail();
            $gates = $locked->delivery_gates ?: [];
            $gate = $gates[$kind] ?? null;
            if (!$gate || $gate['revision'] !== $revision) {
                throw new ApiException('关卡已更新，请刷新后重试');
            }
            if ($locked->complete_at || $locked->archived_at || $locked->project?->archived_at || $gate['status'] !== 'pending') {
                throw new ApiException('任务状态或关卡状态已更新，请刷新后重试');
            }
            if (!$locked->useridInTheProject($userid)
                || ($gate['reviewer_id'] !== $userid && $locked->useridInTheProject($userid) !== 2)) {
                throw new ApiException('仅限关卡确认人或项目负责人操作');
            }
            if (!TaskReview::visibleTo($locked, $userid)) {
                throw new ApiException('无任务权限');
            }
            $evidence = trim($evidence);
            if (!in_array($status, ['approved', 'rejected'], true) || $evidence === '' || mb_strlen($evidence) > 10000) {
                throw new ApiException('请填写关卡结论和证据');
            }
            $record = ProjectTaskAutomation::whereTaskId($locked->id)->first();
            if ($status === 'approved' && $record) {
                $blocker = self::approvalBlocker($kind, $record, ProjectFlowItem::find($locked->flow_item_id)?->workflow_key,
                    $kind === 'acceptance' ? TaskDeliveryEvidence::assessment($record, $locked)['missing'] : []);
                if ($blocker === 'target') {
                    throw new ApiException('请先关联目标提交再确认部署');
                }
                if ($blocker) {
                    throw new ApiException('请等待可信证据齐全并进入待验收后确认');
                }
            }
            if ($kind === 'solution' && $status === 'approved' && empty($gate['proposal_snapshot'])) {
                throw new ApiException('当前方案评审没有关联方案快照，请负责人重新发起评审');
            }
            if ($kind === 'solution' && ($gate['proposal_mode'] ?? '') === 'structured') {
                TaskProposal::assertDecision($locked, $gate, $proposalId, $proposalSha, $status === 'approved');
            }
            $gates[$kind] = array_merge($gate, [
                'revision' => $revision + 1,
                'status' => $status,
                'evidence' => $evidence,
                'decided_by' => $userid,
                'decided_at' => now()->toDateTimeString(),
            ]);
            unset($gates[$kind]['revision_request']);
            if ($itemized) {
                if ($kind !== 'solution') {
                    throw new ApiException('只有退回结构化方案时可以要求逐项回应');
                }
                $gates[$kind]['revision_request'] = TaskProposalRevision::request($gates[$kind]);
            }
            $locked->delivery_gates = $gates;
            $locked->save();
            self::syncIndex($locked);
            $entry = $locked->addLog('记录任务关卡结论', ['gate_kind' => $kind, 'gate' => $gates[$kind]], $userid);
            if ($kind === 'solution' && $status === 'rejected') {
                TaskProposalAlert::queue($locked, $entry, $gate);
            }
            if ($record) {
                TaskAutomation::event($locked, 'gate.decided', [
                    'kind' => $kind, 'gate' => $gates[$kind], 'task_revision' => (int) $record->revision,
                    'head_sha' => $record->head_sha, 'pull_number' => $record->pull_number,
                    'environment' => $kind === 'deployment' ? ($record->policy['deployment_environment'] ?? 'production') : null,
                ]);
                TaskDeliveryEvidence::reconcile($locked);
            }
            return $gates;
        });
    }

    public static function assertReady(ProjectTask $task, ?ProjectFlowItem $target = null): void
    {
        TaskAutomation::assertReady($task, $target);
        $gates = $task->delivery_gates ?: [];
        if (in_array($target?->gate_role, ['cancelled', 'blocked', 'review'], true)
            || (!$target?->gate_role && $target?->name === '已取消') || $target?->status === 'start') {
            return;
        }
        $required = $target && $target->status !== 'end' ? ['solution'] : array_keys(self::KINDS);
        foreach ($required as $kind) {
            if (isset($gates[$kind]) && $gates[$kind]['status'] !== 'approved') {
                throw new ApiException('请先通过任务确认关卡', ['gate_kind' => $kind, 'gate_name' => self::KINDS[$kind]]);
            }
        }
    }

    public static function invalidate(ProjectTask $task, array $kinds, bool $newRevision = false): void
    {
        $gates = $task->delivery_gates ?: [];
        foreach ($kinds as $kind) {
            $hasSnapshot = $kind === 'solution' && !empty($gates[$kind]['proposal_snapshot']);
            if (isset($gates[$kind]) && ($newRevision || $gates[$kind]['status'] !== 'pending'
                || !empty($gates[$kind]['managed']) || $hasSnapshot)) {
                $previous = $gates[$kind];
                $gates[$kind] = array_merge($previous, [
                    'revision' => $previous['revision'] + 1,
                    'status' => 'pending',
                    'evidence' => '',
                    'decided_by' => null,
                    'decided_at' => null,
                ]);
                if ($kind === 'solution') {
                    unset($gates[$kind]['revision_request']);
                    $gates[$kind]['proposal_id'] = null;
                    $gates[$kind]['proposal_snapshot'] = null;
                    $gates[$kind]['proposal_version'] = null;
                    $gates[$kind]['proposal_sha256'] = null;
                    $gates[$kind]['proposal_message_id'] = null;
                }
                $task->addLog('任务变更后重新确认关卡', ['gate_kind' => $kind, 'previous' => $previous]);
            }
        }
        $task->delivery_gates = $gates ?: null;
        self::syncIndex($task);
    }

    /** Freeze the latest lifecycle solution message, or the current task title and description. */
    private static function proposalSnapshot(ProjectTask $task): array
    {
        $message = null;
        if ($task->dialog_id) {
            $message = WebSocketDialogMsg::whereDialogId($task->dialog_id)->whereType('text')
                ->where('msg', 'like', '%[lifecycle:' . (int) $task->id . ':solution:%')
                ->orderByDesc('id')->first();
        }
        $text = is_array($message?->msg) ? (string) ($message->msg['text'] ?? '') : '';
        $pattern = '/\\[lifecycle:' . preg_quote((string) $task->id, '/') . ':solution:([a-f0-9]{16})\\]/';
        $lifecycleVersion = $text !== '' && preg_match($pattern, $text, $matches) ? $matches[1] : null;
        if (!$lifecycleVersion) {
            $message = null;
            $text = trim((string) $task->desc);
        }
        if (mb_strlen($text) > 100000) {
            throw new ApiException('方案内容过长，请精简后重新发起评审');
        }
        $title = trim((string) $task->name);
        $digest = hash('sha256', $title . "\n" . $text);
        $summary = trim(preg_replace('/\\s+/u', ' ', strip_tags($text)) ?? $text);
        return [
            'schema_version' => 1,
            'proposal_version' => substr($digest, 0, 16),
            'sha256' => $digest,
            'source' => $message ? 'lifecycle_message' : 'task_description',
            'source_message_id' => $message ? (int) $message->id : null,
            'lifecycle_version' => $lifecycleVersion,
            'title' => $title,
            'summary' => mb_substr($summary, 0, 600),
            'content' => $text,
            'captured_at' => now()->toISOString(),
        ];
    }

    public const HISTORY_ACTIONS = [
        '配置任务确认关卡' => 'submitted',
        '更换方案确认人' => 'reassigned',
        '记录任务关卡结论' => 'decision',
        '任务变更后重新确认关卡' => 'invalidated',
    ];

    /** Return an audit timeline without substituting current content into old decisions. */
    public static function history(ProjectTask $task, int $limit = 100): array
    {
        // Subtask events are stored under the parent task, with the actual ID in the log record.
        $logs = ProjectLog::whereTaskId($task->parent_id ?: $task->id)
            ->when($task->parent_id, fn ($query) => $query->where('record->subtask->id', (int) $task->id),
                fn ($query) => $query->whereNull('record->subtask->id'))
            ->whereIn('detail', array_keys(self::HISTORY_ACTIONS))
            ->orderByDesc('id')->limit(max(1, min(100, $limit)))->get();
        $history = $logs->map(function (ProjectLog $log): ?array {
            $record = $log->record ?: [];
            $kind = (string) ($record['gate_kind'] ?? '');
            if (!array_key_exists($kind, self::KINDS)) {
                return null;
            }
            $action = self::HISTORY_ACTIONS[$log->detail];
            $gate = $action === 'invalidated' ? ($record['previous'] ?? []) : ($record['gate'] ?? []);
            $snapshot = is_array($gate['proposal_snapshot'] ?? null) ? $gate['proposal_snapshot'] : null;
            return [
                'id' => (int) $log->id,
                'kind' => $kind,
                'action' => $action,
                'status' => (string) ($gate['status'] ?? ''),
                'revision' => (int) ($gate['revision'] ?? 0),
                'reviewer_id' => (int) ($gate['reviewer_id'] ?? 0),
                'decided_by' => (int) ($gate['decided_by'] ?? 0),
                'actor_id' => (int) $log->userid,
                'evidence' => (string) ($gate['evidence'] ?? ''),
                'created_at' => $log->created_at?->toISOString(),
                'proposal_snapshot' => $snapshot,
                'proposal_version' => $snapshot['proposal_version'] ?? null,
                'legacy' => $kind === 'solution' && !$snapshot,
            ];
        })->filter()->values()->all();
        return TaskProposalTiming::annotate($history);
    }
}
