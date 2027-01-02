<?php

namespace App\Module;

use App\Exceptions\ApiException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** A live personal queue. Reading the next task never submits a gate decision. */
final class TaskReviewQueue
{
    private const LIMIT = 5;

    /** Do not surface old deployment or acceptance assignments after a task or gate changes. */
    public static function currentDeliveryGate(): Query
    {
        $index = 'project_task_delivery_gates';
        return DB::table('project_tasks as subject')
            ->join('project_task_automations as policy', 'policy.task_id', '=', 'subject.id')
            ->leftJoin('project_flow_items as step', 'step.id', '=', 'subject.flow_item_id')
            ->whereColumn('subject.id', "$index.task_id")->whereColumn('subject.project_id', "$index.project_id")
            ->where('policy.paused', false)
            ->where(fn ($state) => $state->whereNull('step.workflow_key')->orWhereNotIn('step.workflow_key', TaskSolutionInbox::CLOSED))
            ->where(function ($scope) use ($index) {
                foreach (['deployment', 'acceptance'] as $kind) {
                    $scope->orWhere(function ($gate) use ($index, $kind) {
                        $gate->where("$index.kind", $kind)
                            ->where("subject.delivery_gates->{$kind}->status", 'pending')
                            ->whereColumn("subject.delivery_gates->{$kind}->revision", "$index.revision")
                            ->whereColumn("subject.delivery_gates->{$kind}->reviewer_id", "$index.reviewer_id");
                        if ($kind === 'deployment') {
                            $gate->whereNotNull('policy.head_sha')->where('policy.head_sha', '!=', '');
                        } else {
                            $gate->where('step.workflow_key', 'acceptance');
                        }
                    });
                }
            })->selectRaw('1');
    }

    public static function prioritize(Builder $query, Carbon $now): Builder
    {
        $grammar = DB::connection()->getQueryGrammar();
        $flow = $grammar->wrap('flow.workflow_key');
        $solution = $grammar->wrap('assigned.solution');
        $since = $grammar->wrap('assigned.since');
        return self::dueFirst($query, $now)
            ->orderByRaw("CASE WHEN $solution = 1 OR $flow = 'blocked' THEN 0 ELSE 1 END")
            ->orderByRaw("CASE risk_level WHEN 'high' THEN 0 WHEN 'medium' THEN 1 ELSE 2 END")
            ->orderByRaw("CASE WHEN $since IS NULL THEN 1 ELSE 0 END")
            ->orderBy('assigned.since')->orderByDesc('project_task_automations.id');
    }

    private static function dueFirst(Builder $query, Carbon $now): Builder
    {
        return $query->orderByRaw('CASE WHEN COALESCE(follow_up_due_at, next_review_at) <= ? THEN 0 ELSE 1 END', [$now]);
    }

    public static function next(Builder $reviews, int $userId, int $projectId, int $currentId, bool $open): array
    {
        $now = now();
        $current = (clone $reviews)->where('project_tasks.id', $currentId)->exists();
        $others = $reviews->where('project_tasks.id', '!=', $currentId);
        $remaining = (clone $others)->count();
        $result = [
            'view' => 'review_queue', 'server_time' => $now->toISOString(), 'project_id' => $projectId,
            'current_task_id' => $currentId, 'current_pending' => $current, 'remaining' => $remaining, 'next' => null,
        ];
        if (!$open || !$remaining) {
            return $result;
        }
        // Select afresh on every click. A count from a previous request is never a cursor.
        $record = self::prioritize($others, $now)->firstOrFail(['project_task_automations.*']);
        $task = TaskReview::forView((int) $record->task_id);
        $review = TaskReview::summary($task, $record, $userId);
        foreach ($review['gates'] as $gate) {
            if ((int) $gate['reviewer_id'] === $userId && $gate['can_approve']) {
                $result['next'] = ['review' => $review, 'budget' => TaskExecutionBudget::summary($task, $record)];
                return $result;
            }
        }
        throw new ApiException('关卡已更新，请刷新后重试');
    }

    /** Keep the daily read bounded even if the workbench has many pages. */
    public static function daily(Builder $base, Builder $reviews, int $userId, int $projectId): array
    {
        $now = now();
        $base->where(fn ($state) => $state->whereNull('flow.workflow_key')->orWhereNotIn('flow.workflow_key', TaskSolutionInbox::CLOSED));
        $follow = (clone $base)->where('follow_up_owner_id', $userId)->orderBy('follow_up_due_at')
            ->orderByDesc('project_task_automations.id');
        $owners = TaskReview::ownersQuery()->whereColumn('responsible.task_id', 'project_tasks.id')->selectRaw('1');
        $blocked = $base->where('flow.workflow_key', 'blocked')
            ->where(function ($owned) use ($owners, $userId) {
                $owned->whereExists((clone $owners)->where('responsible.userid', $userId))
                    ->orWhere(fn ($fallback) => $fallback->whereNotExists($owners)
                        ->whereIn('project_tasks.project_id', DB::table('projects')->select('id')->where('userid', $userId)));
            });
        self::dueFirst($blocked, $now)
            ->orderByRaw("CASE risk_level WHEN 'high' THEN 0 WHEN 'medium' THEN 1 ELSE 2 END")
            ->orderBy('project_task_automations.updated_at')->orderByDesc('project_task_automations.id');
        return [
            'view' => 'daily', 'server_time' => $now->toISOString(), 'project_id' => $projectId, 'limit' => self::LIMIT,
            'reviews' => self::group(self::prioritize($reviews, $now), $now, true),
            'follow_ups' => self::group($follow, $now),
            'blocked' => self::group($blocked, $now),
        ];
    }

    private static function group(Builder $query, Carbon $now, bool $review = false): array
    {
        $total = (clone $query)->count();
        $columns = ['project_tasks.id', 'project_tasks.project_id', 'project_tasks.name', 'risk_level', 'paused',
            'flow.workflow_key', 'follow_up_due_at', 'next_review_at'];
        if ($review) {
            array_push($columns, 'assigned.since', 'assigned.solution', 'assigned.deployment', 'assigned.acceptance');
        }
        $items = [];
        if ($total) {
            foreach ($query->limit(self::LIMIT)->toBase()->get($columns) as $row) {
                $due = $row->follow_up_due_at ?? $row->next_review_at;
                $due = $due ? Carbon::parse($due) : null;
                $item = [
                    'task_id' => (int) $row->id, 'project_id' => (int) $row->project_id, 'name' => $row->name,
                    'risk_level' => $row->risk_level, 'paused' => (bool) $row->paused,
                    'blocked' => $row->workflow_key === 'blocked', 'review_at' => $due?->toISOString(),
                    'overdue' => $due && $due->lte($now),
                ];
                if ($review) {
                    $item['reviews'] = array_values(array_filter(array_keys(TaskDeliveryGate::KINDS), fn ($kind) => $row->$kind));
                    $item['waiting_since'] = $row->since ? Carbon::parse($row->since)->toISOString() : null;
                }
                $items[] = $item;
            }
        }
        return ['total' => $total, 'items' => $items];
    }
}
