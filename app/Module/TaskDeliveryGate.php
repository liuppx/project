<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\AbstractModel;
use App\Models\ProjectTaskDeliveryGate;
use App\Models\ProjectFlowItem;
use App\Models\ProjectTask;
use App\Models\ProjectUser;
use Illuminate\Support\Facades\DB;

class TaskDeliveryGate
{
    public const KINDS = ['solution' => '方案评审', 'deployment' => '部署确认', 'acceptance' => '最终验收'];

    /** Keep the relational workbench index aligned with the task JSON contract. */
    public static function syncIndex(ProjectTask $task): void
    {
        $gates = $task->delivery_gates ?: [];
        $automation = \App\Models\ProjectTaskAutomation::whereTaskId($task->id)->first();
        $workflowKey = ProjectFlowItem::find($task->flow_item_id)?->workflow_key;
        $missingEvidence = $automation ? TaskAutomation::missingEvidence($automation) : [];
        $rows = [];
        foreach (self::KINDS as $kind => $_label) {
            $gate = $gates[$kind] ?? null;
            if (!is_array($gate)) {
                continue;
            }
            $reviewer = (int) ($gate['reviewer_id'] ?? 0);
            $decidedBy = (int) ($gate['decided_by'] ?? 0);
            $actionable = ($gate['status'] ?? '') === 'pending' && $reviewer > 0 && match ($kind) {
                'solution' => true,
                'deployment' => (bool) ($automation?->head_sha),
                'acceptance' => $workflowKey === 'acceptance' && !$missingEvidence,
                default => false,
            };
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
                'updated_at' => now(),
            ];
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

    public static function configure(ProjectTask $task, int $userid, string $kind, int $reviewer, int $revision): array
    {
        return AbstractModel::transaction(function () use ($task, $userid, $kind, $reviewer, $revision) {
            $locked = ProjectTask::whereId($task->id)->lockForUpdate()->firstOrFail();
            $managed = \App\Models\ProjectTaskAutomation::whereTaskId($locked->id)->exists();
            if ($managed) {
                TaskAutomation::requireHuman();
            }
            if ($locked->complete_at || $locked->archived_at) {
                throw new ApiException('请先重新打开任务再配置关卡');
            }
            if (!$locked->useridInTheProject($userid)
                || ($locked->useridInTheProject($userid) !== 2 && $locked->useridInTheTask($userid) !== 2)) {
                throw new ApiException('仅限项目或任务负责人操作');
            }
            if (!array_key_exists($kind, self::KINDS)
                || !ProjectUser::whereProjectId($locked->project_id)->whereUserid($reviewer)->exists()) {
                throw new ApiException('请指定项目内的关卡确认人');
            }
            $gates = $locked->delivery_gates ?: [];
            if (($gates[$kind]['revision'] ?? 0) !== $revision) {
                throw new ApiException('关卡已更新，请刷新后重试');
            }
            $gates[$kind] = [
                'reviewer_id' => $reviewer,
                'revision' => $revision + 1,
                'status' => 'pending',
                'evidence' => '',
                'decided_by' => null,
                'decided_at' => null,
            ];
            if ($managed) {
                $gates[$kind]['managed'] = true;
            }
            $locked->delivery_gates = $gates;
            $locked->save();
            self::syncIndex($locked);
            $locked->addLog('配置任务确认关卡', ['gate_kind' => $kind, 'gate' => $gates[$kind]], $userid);
            return $gates;
        });
    }

    public static function decide(ProjectTask $task, int $userid, string $kind, int $revision, string $status, string $evidence): array
    {
        TaskAutomation::requireHuman();
        return AbstractModel::transaction(function () use ($task, $userid, $kind, $revision, $status, $evidence) {
            $locked = ProjectTask::whereId($task->id)->lockForUpdate()->firstOrFail();
            $gates = $locked->delivery_gates ?: [];
            $gate = $gates[$kind] ?? null;
            if (!$gate || $gate['revision'] !== $revision) {
                throw new ApiException('关卡已更新，请刷新后重试');
            }
            if ($locked->complete_at || $locked->archived_at || $gate['status'] !== 'pending') {
                throw new ApiException('任务状态或关卡状态已更新，请刷新后重试');
            }
            if (!$locked->useridInTheProject($userid)
                || ($gate['reviewer_id'] !== $userid && $locked->useridInTheProject($userid) !== 2)) {
                throw new ApiException('仅限关卡确认人或项目负责人操作');
            }
            $evidence = trim($evidence);
            if (!in_array($status, ['approved', 'rejected'], true) || $evidence === '' || mb_strlen($evidence) > 10000) {
                throw new ApiException('请填写关卡结论和证据');
            }
            if ($status === 'approved' && $kind === 'acceptance' && ($record = \App\Models\ProjectTaskAutomation::whereTaskId($locked->id)->first())) {
                if (TaskAutomation::missingEvidence($record) || \App\Models\ProjectFlowItem::find($locked->flow_item_id)?->workflow_key !== 'acceptance') {
                    throw new ApiException('请等待可信证据齐全并进入待验收后确认');
                }
            }
            $gates[$kind] = array_merge($gate, [
                'revision' => $revision + 1,
                'status' => $status,
                'evidence' => $evidence,
                'decided_by' => $userid,
                'decided_at' => now()->toDateTimeString(),
            ]);
            $locked->delivery_gates = $gates;
            $locked->save();
            self::syncIndex($locked);
            $locked->addLog('记录任务关卡结论', ['gate_kind' => $kind, 'gate' => $gates[$kind]], $userid);
            if (\App\Models\ProjectTaskAutomation::whereTaskId($locked->id)->exists()) {
                TaskAutomation::event($locked, 'gate.decided', ['kind' => $kind, 'gate' => $gates[$kind]]);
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

    public static function invalidate(ProjectTask $task, array $kinds): void
    {
        $gates = $task->delivery_gates ?: [];
        foreach ($kinds as $kind) {
            if (isset($gates[$kind]) && ($gates[$kind]['status'] !== 'pending' || !empty($gates[$kind]['managed']))) {
                $previous = $gates[$kind];
                $gates[$kind] = array_merge($previous, [
                    'revision' => $previous['revision'] + 1,
                    'status' => 'pending',
                    'evidence' => '',
                    'decided_by' => null,
                    'decided_at' => null,
                ]);
                $task->addLog('任务变更后重新确认关卡', ['gate_kind' => $kind, 'previous' => $previous]);
            }
        }
        $task->delivery_gates = $gates ?: null;
        self::syncIndex($task);
    }
}
