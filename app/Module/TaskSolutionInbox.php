<?php

namespace App\Module;

use App\Models\ProjectTask;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Facades\DB;

/** One current assignment per open proposal. Counts and pages use the same visible task scope. */
final class TaskSolutionInbox
{
    public const FILTERS = ['solution_mine' => 'mine', 'solution_others' => 'others'];
    public const CLOSED = ['completed', 'cancelled'];

    private static function matchIndex(Query $query, string $index): Query
    {
        return $query->whereColumn("$index.project_id", 'source_task.project_id')
            ->whereColumn("$index.revision", 'source_task.delivery_gates->solution->revision')
            ->whereColumn("$index.status", 'source_task.delivery_gates->solution->status')
            ->whereColumn("$index.reviewer_id", 'source_task.delivery_gates->solution->reviewer_id');
    }

    /** Old actionable rows alone cannot put a task in the personal review list. */
    public static function reviewable(): Query
    {
        $query = DB::table('project_tasks as source_task')
            ->join('project_task_automations as policy', 'policy.task_id', '=', 'source_task.id')
            ->leftJoin('project_flow_items as step', 'step.id', '=', 'source_task.flow_item_id')
            ->whereColumn('source_task.id', 'project_task_delivery_gates.task_id')
            ->where('policy.paused', false)
            ->where(fn ($where) => $where->whereNull('step.workflow_key')->orWhereNotIn('step.workflow_key', self::CLOSED))
            ->where('source_task.delivery_gates->solution->status', 'pending')
            ->whereNotNull('source_task.delivery_gates->solution->proposal_snapshot')->selectRaw('1');
        return self::matchIndex($query, 'project_task_delivery_gates');
    }

    public static function assignments(int $userId, int $projectId): Query
    {
        $grammar = DB::connection()->getQueryGrammar();
        $reviewer = DB::raw($grammar->wrap('candidate.reviewer_id'));
        $visible = ProjectTask::matchesTaskDetailVisibility($reviewer)
            ->whereColumn('project_tasks.id', 'candidate.task_id')
            ->whereExists(DB::table('project_users')->whereColumn('project_users.project_id', 'candidate.project_id')
                ->whereColumn('project_users.userid', 'candidate.reviewer_id')->selectRaw('1'))
            ->selectRaw('1');
        // NULL distinguishes a task with no remaining owner from one owned by somebody else.
        $owner = $grammar->wrap('responsible.userid');
        $owned = TaskReview::ownersQuery()->whereColumn('responsible.task_id', 'candidate.task_id')
            ->selectRaw("MAX(CASE WHEN $owner = ? THEN 1 ELSE 0 END)", [$userId]);
        $snapshot = $grammar->wrap('source_task.delivery_gates->solution->proposal_snapshot');
        $gates = DB::table('project_task_delivery_gates as candidate')
            ->join('project_tasks as source_task', 'source_task.id', '=', 'candidate.task_id')
            ->join('projects as source_project', 'source_project.id', '=', 'candidate.project_id')
            ->where('candidate.kind', 'solution')->whereIn('candidate.status', ['pending', 'rejected'])
            ->when($projectId, fn ($query) => $query->where('candidate.project_id', $projectId))
            ->select(['candidate.task_id', 'candidate.status', 'candidate.reviewer_id', 'candidate.decided_at',
                'candidate.updated_at', 'source_project.userid as project_owner'])
            ->selectRaw("CASE WHEN NULLIF($snapshot, 'null') IS NULL THEN 0 ELSE 1 END AS submitted")
            ->selectSub($visible, 'available')->selectSub($owned, 'owned');

        return DB::query()->fromSub(self::matchIndex($gates, 'candidate'), 'facts')
            ->select(['task_id', 'status', 'submitted', 'reviewer_id', 'available', 'owned', 'project_owner'])
            ->selectRaw("CASE WHEN status = 'rejected' THEN decided_at ELSE updated_at END AS since")
            ->selectRaw("CASE WHEN status = 'pending' AND submitted = 1 AND available = 1
                THEN CASE WHEN reviewer_id = ? THEN 1 ELSE 0 END
                ELSE COALESCE(owned, CASE WHEN project_owner = ? THEN 1 ELSE 0 END) END AS mine", [$userId, $userId]);
    }

    public static function active(Builder $query): Builder
    {
        return $query->whereNotNull('solution.task_id')->where('paused', false)
            ->where(fn ($state) => $state->whereNull('flow.workflow_key')->orWhereNotIn('flow.workflow_key', self::CLOSED));
    }

    public static function oldestFirst(Builder $query): Builder
    {
        $since = DB::connection()->getQueryGrammar()->wrap('solution.since');
        return $query->orderByRaw("CASE WHEN $since IS NULL THEN 1 ELSE 0 END")
            ->orderBy('solution.since')->orderByDesc('project_task_automations.id');
    }

    public static function action(bool $paused, bool $available, ?string $state, bool $returned, bool $submitted): string
    {
        return match (true) {
            $paused => 'check_pause',
            !$available => 'reassign_reviewer',
            $state === 'blocked' && ($returned || !$submitted) => 'unblock',
            $returned => 'revise',
            !$submitted => 'submit_solution',
            default => 'review',
        };
    }

    public static function counts(Builder $base): array
    {
        $counts = self::active(clone $base)->select('solution.mine')->selectRaw('COUNT(*) AS amount')
            ->groupBy('solution.mine')->toBase()->pluck('amount', 'mine');
        return ['mine' => (int) $counts->get(1, 0), 'others' => (int) $counts->get(0, 0)];
    }
}
