<?php

namespace App\Module;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Read only the first item in each queue and a bounded sample of proposal events. */
final class TaskSolutionWaits
{
    private const EVENT_LIMIT = 200;

    public static function overview(Builder $visible, int $projectId, Carbon $now): array
    {
        return [
            'view' => 'solution_waits',
            'project_id' => $projectId,
            'server_time' => $now->toISOString(),
            'queues' => self::queues(TaskSolutionInbox::active(clone $visible), $now),
            'history' => self::history($visible),
        ];
    }

    private static function queues(Builder $active, Carbon $now): array
    {
        $since = DB::connection()->getQueryGrammar()->wrap('solution.since');
        $counts = (clone $active)->select('solution.mine')
            ->selectRaw("COUNT(*) AS total, COUNT(*) - COUNT($since) AS missing_since")
            ->groupBy('solution.mine')->toBase()->get()->keyBy('mine');
        $result = [];
        foreach (['mine' => 1, 'others' => 0] as $name => $mine) {
            $total = (int) ($counts->get($mine)->total ?? 0);
            $unknown = (int) ($counts->get($mine)->missing_since ?? 0);
            $result[$name] = ['total' => $total, 'unknown' => $unknown, 'oldest' => null];
            if ($total === $unknown) {
                continue;
            }
            $item = TaskSolutionInbox::oldestFirst(clone $active)->where('solution.mine', $mine)
                ->whereNotNull('solution.since')->toBase()->first([
                    'project_tasks.id', 'project_tasks.project_id', 'project_tasks.name', 'flow.workflow_key',
                    'solution.since', 'solution.status', 'solution.submitted', 'solution.reviewer_id',
                    'solution.available', 'solution.project_owner',
                ]);
            if (!$item) {
                continue;
            }
            $action = TaskSolutionInbox::action(false, (bool) $item->available,
                $item->workflow_key, $item->status === 'rejected', (bool) $item->submitted);
            $owners = $action === 'review' ? [(int) $item->reviewer_id]
                : (TaskReview::ownersByTask([$item->id])->get($item->id) ?: [(int) $item->project_owner]);
            $start = Carbon::parse($item->since);
            $result[$name]['oldest'] = [
                'task_id' => (int) $item->id, 'project_id' => (int) $item->project_id, 'name' => $item->name,
                'action' => $action, 'owner_ids' => $owners, 'waiting_since' => $start->toISOString(),
                'waiting_seconds' => max(0, $now->timestamp - $start->timestamp),
            ];
        }
        return $result;
    }

    private static function history(Builder $visible): array
    {
        // Old logs use a nullable text column. Do not transfer documents, comments or evidence.
        $events = DB::table('project_logs')->whereIn('detail', array_keys(TaskDeliveryGate::HISTORY_ACTIONS))
            ->select('id', 'project_id', 'task_id', 'detail', 'created_at')
            ->selectRaw('CASE WHEN JSON_VALID(record) THEN record END AS payload');
        $grammar = DB::connection()->getQueryGrammar();
        $parent = $grammar->wrap('project_tasks.parent_id');
        $id = $grammar->wrap('project_tasks.id');
        $tasks = (clone $visible)->select('project_tasks.id', 'project_tasks.project_id')
            ->selectRaw("COALESCE(NULLIF($parent, 0), $id) AS log_task_id");
        $logs = DB::query()->fromSub($events, 'event')
            ->joinSub($tasks, 'visible', fn ($join) => $join->on('visible.project_id', '=', 'event.project_id')
                ->on('visible.log_task_id', '=', 'event.task_id'))
            ->where('event.payload->gate_kind', 'solution')
            // A subtask's log is filed under its parent. Authorize and group the actual task.
            ->where(function ($scope) {
                $scope->where(fn ($root) => $root->whereColumn('visible.id', 'event.task_id')
                    ->whereNull('event.payload->subtask->id'))
                    ->orWhere(fn ($child) => $child->whereColumn('visible.id', '!=', 'event.task_id')
                        ->whereColumn('visible.id', 'event.payload->subtask->id'));
            })
            ->orderByDesc('event.id')->limit(self::EVENT_LIMIT + 1)
            ->get(['visible.id as subject', 'event.id', 'event.detail', 'event.created_at',
                'event.payload->gate->status as status', 'event.payload->gate->revision as revision',
                'event.payload->gate->decided_by as decided_by',
                'event.payload->gate->proposal_snapshot->sha256 as sha256',
                'event.payload->gate->proposal_snapshot->proposal_id as proposal_id',
                'event.payload->gate->proposal_snapshot->source_message_id as source_message_id']);

        $groups = [];
        foreach ($logs->take(self::EVENT_LIMIT) as $log) {
            $groups[$log->subject][] = [
                'id' => (int) $log->id, 'kind' => 'solution', 'action' => TaskDeliveryGate::HISTORY_ACTIONS[$log->detail],
                'status' => $log->status, 'revision' => (int) $log->revision, 'decided_by' => (int) $log->decided_by,
                'created_at' => $log->created_at,
                'proposal_snapshot' => ['sha256' => $log->sha256, 'proposal_id' => $log->proposal_id,
                    'source_message_id' => $log->source_message_id],
            ];
        }
        return [
            'limit' => self::EVENT_LIMIT, 'events' => min($logs->count(), self::EVENT_LIMIT),
            'truncated' => $logs->count() > self::EVENT_LIMIT, 'tasks' => count($groups),
        ] + TaskProposalTiming::summarize($groups);
    }
}
