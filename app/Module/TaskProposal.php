<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\AbstractModel;
use App\Models\ProjectFlowItem;
use App\Models\ProjectTask;
use App\Models\ProjectTaskAutomation;
use App\Models\ProjectTaskProposal;

final class TaskProposal
{
    public static function submit(ProjectTask $task, int $userId, int $revision, string $raw, string $sha): array
    {
        if (TaskAutomation::executionOnly()) {
            throw new ApiException('访问令牌无权调用此接口');
        }
        $document = TaskProposalDocument::parse($raw, $sha);
        return AbstractModel::transaction(function () use ($task, $userId, $revision, $document, $raw, $sha) {
            $locked = ProjectTask::whereId($task->id)->whereProjectId($task->project_id)->lockForUpdate()->firstOrFail();
            TaskDeliveryGate::assertManager($locked, $userId);
            TaskAutomation::assertWritable($locked);
            $record = ProjectTaskAutomation::whereTaskId($locked->id)->first();
            if ($record?->paused || ($record && in_array(ProjectFlowItem::find($locked->flow_item_id)?->workflow_key,
                ['blocked', 'completed', 'cancelled'], true))) {
                throw new ApiException('当前任务状态不允许提交方案');
            }
            TaskProposalDocument::assertBinding($locked, $record, $document);
            $gates = $locked->delivery_gates ?: [];
            $current = $gates['solution'] ?? [];
            $reviewer = (int) ($current['reviewer_id'] ?? $locked->project->userid);
            TaskDeliveryGate::assertReviewer($locked, $reviewer);

            // A delayed retry never reopens a decision or supersedes a different submission.
            if (!empty($current['proposal_id']) && $current['proposal_sha256'] === $sha) {
                return ['created' => false, 'gate' => $current];
            }
            if (($current['revision'] ?? 0) !== $revision) {
                throw new ApiException('关卡已更新，请刷新后重试');
            }
            if (($current['status'] ?? '') === 'approved') {
                throw new ApiException('方案已通过，请负责人重新发起评审后再提交');
            }
            if (($current['status'] ?? '') === 'rejected' && !isset($document['revision_note'])) {
                throw new ApiException('请说明本轮如何回应上轮退回意见');
            }
            TaskProposalRevision::verify($locked, $current, $document);

            $proposal = ProjectTaskProposal::createInstance([
                'project_id' => $locked->project_id, 'task_id' => $locked->id, 'submitted_by' => $userId,
                'gate_revision' => $revision + 1, 'title' => $locked->name, 'sha256' => $sha, 'document' => $raw,
            ]);
            $proposal->save();
            $snapshot = self::reference($proposal, $document);
            $gate = [
                'reviewer_id' => $reviewer, 'revision' => $revision + 1, 'status' => 'pending',
                'evidence' => '', 'decided_by' => null, 'decided_at' => null,
                'proposal_mode' => 'structured', 'proposal_id' => $snapshot['proposal_id'],
                'proposal_version' => $snapshot['proposal_version'], 'proposal_sha256' => $sha,
                'proposal_snapshot' => $snapshot, 'proposal_message_id' => null,
            ];
            if (isset($current['revision_request'])) {
                $gate['revision_request'] = $current['revision_request'];
            }
            if ($record) {
                $gate['managed'] = true;
            }
            $gates['solution'] = $gate;
            $locked->delivery_gates = $gates;
            $locked->save();
            TaskDeliveryGate::syncIndex($locked);
            $log = $locked->addLog('配置任务确认关卡', ['gate_kind' => 'solution', 'gate' => $gate], $userId);
            TaskProposalAlert::queue($locked, $log, $current);
            if ($record) {
                TaskAutomation::event($locked, 'proposal.submitted', ['gate' => $gate]);
            }
            return ['created' => true, 'gate' => $gate];
        });
    }

    private static function reference(ProjectTaskProposal $proposal, array $document): array
    {
        $reference = [
            'schema_version' => 2, 'source' => 'structured', 'proposal_id' => (int) $proposal->id,
            'proposal_version' => substr($proposal->sha256, 0, 16), 'sha256' => $proposal->sha256,
            'submitted_by' => (int) $proposal->submitted_by, 'submitted_revision' => (int) $proposal->gate_revision,
            'title' => $proposal->title, 'summary' => mb_substr($document['recommendation'], 0, 240),
            'captured_at' => $proposal->created_at->copy()->startOfSecond()->toISOString(),
        ];
        foreach (['decision_point' => $document['decision_points'][0] ?? null,
            'revision_note' => $document['revision_note'] ?? null] as $field => $line) {
            if ($line !== null) {
                $reference[$field] = mb_substr($line, 0, 160);
            }
        }
        return $reference;
    }

    /** Caller has checked task detail visibility. A historical document never inherits today's decision. */
    public static function detail(ProjectTask $task, int $proposalId): array
    {
        $proposal = ProjectTaskProposal::whereTaskId($task->id)->whereProjectId($task->project_id)->find($proposalId);
        if (!$proposal || !hash_equals($proposal->sha256, hash('sha256', $proposal->document))) {
            throw new ApiException('方案版本不可用，请重新读取');
        }
        $document = json_decode($proposal->document, true, 12, JSON_THROW_ON_ERROR);
        $current = $task->delivery_gates['solution'] ?? [];
        $matches = ($current['proposal_id'] ?? null) === $proposalId && $current['proposal_sha256'] === $proposal->sha256;
        return self::reference($proposal, $document) + [
            'task_id' => (int) $task->id, 'project_id' => (int) $task->project_id,
            'document' => $document, 'current_gate' => $matches ? $current : null, 'itemized_feedback_available' => true,
        ];
    }

    public static function assertDecision(ProjectTask $task, array $gate, ?int $id, ?string $sha, bool $approve): void
    {
        if (!$id || !$sha || $id !== ($gate['proposal_id'] ?? null) || $sha !== ($gate['proposal_sha256'] ?? null)) {
            throw new ApiException('请打开本轮完整方案后再提交结论');
        }
        $detail = self::detail($task, $id);
        if (!$detail['current_gate'] || $detail['sha256'] !== $sha) {
            throw new ApiException('方案版本不可用，请重新读取');
        }
        if ($approve) {
            TaskProposalDocument::assertBinding($task, ProjectTaskAutomation::whereTaskId($task->id)->first(), $detail['document']);
        }
    }
}
