<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\ProjectTask;
use App\Models\WebSocketDialogMsg;
use Illuminate\Database\Eloquent\Builder;

/** Resolve the original event under today's membership, visibility and assignment. */
final class TaskProposalAlertView
{
    private static function visible(int $userId): Builder
    {
        return ProjectTask::query()
            ->join('project_proposal_alerts as alert', 'alert.task_id', '=', 'project_tasks.id')
            ->join('project_logs as entry', 'entry.id', '=', 'alert.log_id')
            ->join('projects', 'projects.id', '=', 'project_tasks.project_id')
            ->join('project_users as member', 'member.project_id', '=', 'projects.id')
            ->whereColumn('entry.project_id', 'projects.id')
            ->where('member.userid', $userId)->where('alert.recipient_id', $userId)
            ->whereNull('projects.deleted_at')->whereNull('projects.archived_at')->whereNull('project_tasks.archived_at')
            ->matchesTaskDetailVisibility($userId)
            ->select(['project_tasks.id', 'project_tasks.project_id', 'project_tasks.delivery_gates',
                'project_tasks.complete_at', 'projects.userid as project_owner', 'alert.message_id',
                'alert.event', 'entry.record as log_record', 'entry.task_id as log_task_id']);
    }

    public static function actionable(int $userId, int $alertId): bool
    {
        $task = self::visible($userId)->where('alert.id', $alertId)->first();
        if (!$task) {
            return false;
        }
        $gate = self::originalGate($task);
        return $gate && in_array(self::state($task, $gate, $userId,
            $task->event === 'returned' ? TaskReview::ownerIds($task) : []), ['review', 'revise'], true);
    }

    public static function cards(int $userId, array $messageIds, bool $open): array
    {
        $messages = WebSocketDialogMsg::accessibleByUser($userId)->whereIn('id', $messageIds)->select('id');
        $tasks = self::visible($userId)->whereIn('alert.message_id', $messages)->get();
        $returnedIds = $tasks->where('event', 'returned')->pluck('id')->all();
        $owners = $returnedIds ? TaskReview::ownersByTask($returnedIds) : collect();
        $cards = [];
        foreach ($tasks as $task) {
            $gate = self::originalGate($task);
            if (!$gate) {
                continue;
            }
            $snapshot = $gate['proposal_snapshot'];
            $state = self::state($task, $gate, $userId, $owners->get($task->id) ?: [(int) $task->project_owner]);
            $returned = $task->event === 'returned';
            $card = [
                'message_id' => (int) $task->message_id, 'event' => $task->event, 'state' => $state,
                'task_id' => (int) $task->id, 'project_id' => (int) $task->project_id, 'title' => $snapshot['title'],
                'revision' => (int) $gate['revision'], 'proposal_version' => $snapshot['proposal_version'],
                'summary' => TaskReview::proposalSummary($snapshot), 'decision_point' => $snapshot['decision_point'] ?? null,
                'revision_note' => $snapshot['revision_note'] ?? null,
                'return_reason' => $returned ? mb_substr($gate['evidence'], 0, $open ? 10000 : 240) : null,
            ];
            if ($open) {
                if ($snapshot['source'] === 'structured') {
                    $detail = TaskProposal::detail($task, (int) $snapshot['proposal_id']);
                    if ($snapshot['sha256'] !== $detail['sha256']) {
                        throw new ApiException('方案版本不可用，请重新读取');
                    }
                    $snapshot['document'] = $detail['document'];
                    $snapshot['itemized_feedback_available'] = $detail['itemized_feedback_available'];
                }
                $card['snapshot'] = $snapshot;
            }
            $cards[] = $card;
        }
        return $cards;
    }

    private static function originalGate(ProjectTask $task): ?array
    {
        $record = Base::json2array($task->log_record);
        $gate = $record['gate'] ?? null;
        if (($record['gate_kind'] ?? '') !== 'solution' || empty($gate['proposal_snapshot'])
            || (int) ($record['subtask']['id'] ?? $task->log_task_id) !== (int) $task->id) {
            return null;
        }
        return $gate;
    }

    private static function state(ProjectTask $task, array $original, int $userId, array $owners): string
    {
        $current = $task->delivery_gates['solution'] ?? [];
        if ($task->complete_at || empty($current['proposal_snapshot'])) {
            return 'expired';
        }
        if ($current['proposal_sha256'] !== $original['proposal_sha256']
            || ($current['proposal_id'] ?? null) !== ($original['proposal_id'] ?? null)) {
            return 'superseded';
        }
        if ($task->event === 'returned') {
            // Changing the next reviewer after rejection preserves the owner's revision request.
            return $current['status'] === 'rejected' && $current['decided_at'] === $original['decided_at']
                && (!empty($original['proposal_id']) || $current['revision'] === $original['revision'])
                && in_array($userId, $owners, true) ? 'revise' : 'superseded';
        }
        if ((int) $current['reviewer_id'] !== $userId) {
            return 'reassigned';
        }
        if ($current['status'] === 'pending' && $current['revision'] === $original['revision']) {
            return 'review';
        }
        return $current['revision'] === $original['revision'] + 1 && $current['status'] !== 'pending'
            ? $current['status'] : 'superseded';
    }
}
