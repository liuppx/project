<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\Project;
use App\Models\ProjectAgentRun;
use App\Models\ProjectTask;
use App\Models\ProjectTaskAutomation;
use App\Models\ProjectTaskDeliveryGate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** All eligibility, ordering and paging happen in SQL. Full decision details load on demand. */
class TaskReviewWorkbench
{
    private const PAGE_SIZE = 50;

    /** The optional overview uses the same visible tasks as the unfiltered workbench. */
    public static function solutionWaits(int $userId, int $projectId): array
    {
        return TaskSolutionWaits::overview(self::scope($userId, $projectId), $projectId, now());
    }

    public static function reviewQueue(int $userId, int $projectId, int $currentId, bool $open): array
    {
        $reviews = self::personalReviews(self::visibleTasks($userId, $projectId), $userId, $projectId);
        return TaskReviewQueue::next($reviews, $userId, $projectId, $currentId, $open);
    }

    public static function daily(int $userId, int $projectId): array
    {
        $base = self::visibleTasks($userId, $projectId);
        return TaskReviewQueue::daily($base, self::personalReviews(clone $base, $userId, $projectId), $userId, $projectId);
    }

    public static function page(int $userId, int $projectId, string $filter, int $page): array
    {
        $queue = TaskSolutionInbox::FILTERS[$filter] ?? null;
        if (!$queue && !in_array($filter, ['auto', 'review', 'running', 'waiting', 'all'], true)) {
            throw new ApiException('参数错误');
        }
        $base = self::scope($userId, $projectId);
        $counts = TaskSolutionInbox::counts($base);
        $now = now();
        if ($filter === 'auto') {
            $filter = collect(['review', 'waiting', 'running'])->first(fn ($candidate) =>
                self::filter(clone $base, $candidate)->exists()) ?: 'all';
        }
        $query = $queue ? TaskSolutionInbox::active($base)->where('solution.mine', $queue === 'mine' ? 1 : 0)
            : self::filter($base, $filter);
        $total = $queue ? $counts[$queue] : $query->count();
        $lastPage = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, $page), $lastPage);
        $records = self::order($query, $filter)->forPage($page, self::PAGE_SIZE)->get();
        $ids = $records->pluck('task_id');
        $tasks = ProjectTask::whereIn('project_tasks.id', $ids)
            ->join('projects', 'projects.id', '=', 'project_tasks.project_id')
            ->get(['project_tasks.id', 'project_tasks.project_id', 'project_tasks.name', 'project_tasks.delivery_gates',
                'project_tasks.flow_item_name', 'project_tasks.flow_item_id', 'projects.userid as project_owner'])->keyBy('id');
        $owners = TaskReview::ownersByTask($ids->all());
        $runs = ProjectAgentRun::whereIn('id', $records->pluck('run_id')->filter())->get()->keyBy('id');
        $gates = ProjectTaskDeliveryGate::whereIn('task_id', $ids)->where(function ($query) use ($userId) {
            $query->where('status', 'rejected')->orWhere(fn ($scope) => $scope->where('reviewer_id', $userId)->where('actionable', true)
                ->where(self::currentGate(...))
                ->whereIn('project_id', DB::table('project_users')->where('userid', $userId)->select('project_id')));
        })->get(['task_id', 'kind', 'status'])->groupBy('task_id');
        $items = $records->map(function ($record) use ($tasks, $runs, $gates, $owners, $now) {
            $task = $tasks->get($record->task_id);
            if (!$task) {
                return null;
            }
            $run = $runs->get($record->run_id);
            $indexed = $gates->get($task->id, collect());
            $due = $record->follow_up_due_at ?? $record->next_review_at;
            $expired = $run && $run->expires_at->lte(now()) && in_array($run->status, TaskExecutionBudget::ACTIVE, true);
            $state = $record->workflow_key;
            $since = $record->waiting_since;
            $reason = $record->paused || $record->next_review_at ? $record->waiting_reason
                : ($record->verification_error !== null || $record->verification_stale ? TaskDeliveryEvidence::GITHUB_FAILURE : null);
            // A report is a handoff, not an incident. Never persist it over a real hold.
            if ($state === 'running' && $run?->status === 'succeeded' && !$record->paused && !$due
                && !$reason && !$record->failed_evidence && !$record->missing_check_count && !$record->reviewer_left
                && $indexed->isEmpty() && !self::hasOpenReview($task, $record)) {
                $reason = TaskReview::needsTarget($record)
                    ? '请关联 PR 和目标提交'
                    : '请核对交付证据和验收条件';
            }
            $record->makeHidden(['run_id', 'workflow_key', 'waiting_since', 'failed_evidence', 'missing_check_count',
                'reviewer_left', 'solution_available', 'solution_since', 'solution_mine', 'verification_error', 'verification_stale']);
            $task->makeHidden(['delivery_gates', 'project_owner']);
            // Do not invoke task file/message/child count accessors for each row.
            return [
                'task' => $task->setAppends([]), 'automation' => $record, 'run' => $run, 'expired' => $expired,
                'solution_review' => self::solutionReview($task, $record, $owners->get($task->id) ?: [(int) $task->project_owner], $now),
                'needs_proposal' => ($task->delivery_gates['solution']['status'] ?? null) === 'pending'
                    && empty($task->delivery_gates['solution']['proposal_snapshot']),
                'reviews' => $indexed->where('status', 'pending')->pluck('kind')->values()->all(),
                'rejected' => $indexed->where('status', 'rejected')->pluck('kind')->values()->all(),
                'state' => $state, 'follow_up' => TaskFollowUp::describe($record, $task), 'failed_evidence' => $record->failed_evidence,
                'missing_check_count' => $record->missing_check_count === null ? null : (int) $record->missing_check_count,
                'reviewer_left' => (bool) $record->reviewer_left,
                'review_at' => $due?->toISOString(), 'overdue' => $due && $due->lte(now()),
                'waiting_since' => $since ? Carbon::parse($since)->toISOString() : null,
                'waiting_reason' => $reason,
            ];
        });
        return ['versions' => ProjectAutomation::pendingReviews($userId, $projectId), 'items' => $items->filter()->values(),
            'solution_counts' => $counts, 'solution_waits_available' => true, 'review_queue_available' => true,
            'total' => $total, 'page' => $page, 'last_page' => $lastPage,
            'filter' => $filter, 'server_time' => $now->toISOString()];
    }

    /** This is a hint about one gate. Follow-up and the full task decision are separate. */
    private static function solutionReview(ProjectTask $task, ProjectTaskAutomation $record, array $owners, Carbon $now): ?array
    {
        $gate = $task->delivery_gates['solution'] ?? null;
        if (!$gate || $record->solution_mine === null || in_array($record->workflow_key, TaskSolutionInbox::CLOSED, true)) {
            return null;
        }
        $snapshot = $gate['proposal_snapshot'] ?? null;
        $returned = $gate['status'] === 'rejected';
        $action = TaskSolutionInbox::action((bool) $record->paused, (bool) $record->solution_available,
            $record->workflow_key, $returned, (bool) $snapshot);
        $active = !$record->paused;
        $since = $record->solution_since ? Carbon::parse($record->solution_since) : null;
        return [
            'status' => $gate['status'], 'revision' => (int) $gate['revision'], 'action' => $action,
            'owner_ids' => $action === 'review' ? [(int) $gate['reviewer_id']] : array_map('intval', $owners),
            'queue' => $active ? ($record->solution_mine ? 'mine' : 'others') : null,
            'waiting_since' => $since?->toISOString(),
            'waiting_seconds' => $active && $since ? max(0, $now->timestamp - $since->timestamp) : null,
            'proposal_id' => $gate['proposal_id'] ?? null, 'proposal_version' => $gate['proposal_version'] ?? null,
            'summary' => TaskReview::proposalSummary($snapshot), 'decision_point' => $snapshot['decision_point'] ?? null,
            'revision_note' => $snapshot['revision_note'] ?? null,
            'return_reason' => $returned ? mb_substr($gate['evidence'] ?? '', 0, 240) : null,
        ];
    }

    /** The page index includes only the viewer's approvals. A different reviewer may be next. */
    private static function hasOpenReview(ProjectTask $task, ProjectTaskAutomation $record): bool
    {
        foreach ($task->delivery_gates ?: [] as $kind => $gate) {
            if ($gate['status'] === 'pending' && !TaskDeliveryGate::approvalBlocker($kind, $record, 'running', [])) {
                return true;
            }
        }
        return false;
    }

    /** The durable index cannot change on its own when the scheduled worker stops. */
    private static function staleTasks(bool $includePending = false): Query
    {
        return DB::table('project_task_automations as linked')
            ->leftJoin('project_evidence_syncs as job', 'linked.task_id', '=', 'job.task_id')
            ->whereNotNull('linked.head_sha')->whereNotNull('linked.pull_number')->where('linked.paused', false)
            ->where(fn ($where) => $where->whereNull('job.task_id')->orWhere('job.next_at', '<=', ProjectAutomationReconciler::overdueBefore())
                ->when($includePending, fn ($pending) => $pending->orWhereNull('job.last_attempt_at')
                    ->orWhereNotNull('job.requested_at')->orWhereNotNull('job.last_error')))
            ->select('linked.task_id');
    }

    private static function currentGate(Builder|Query $gate): void
    {
        $gate->where('status', 'pending')
            ->where(fn ($q) => $q->where('kind', '!=', 'acceptance')->orWhereNotIn('task_id', self::staleTasks(true)))
            ->where(fn ($q) => $q->where(fn ($solution) => $solution->where('kind', 'solution')
                ->whereExists(TaskSolutionInbox::reviewable()))->orWhereExists(TaskReviewQueue::currentDeliveryGate()));
    }

    /** Queue and daily reads apply their own assignment filters, including ownerless blocked tasks. */
    private static function visibleTasks(int $userId, int $projectId): Builder
    {
        return self::openTasks($userId, $projectId)
            ->whereIn('project_tasks.id', ProjectTask::matchesTaskDetailVisibility($userId)->select('project_tasks.id'));
    }

    private static function personalReviews(Builder $base, int $userId, int $projectId): Builder
    {
        $base->joinSub(self::assignments($userId, $projectId), 'assigned', 'assigned.task_id', '=', 'project_task_automations.task_id');
        return self::filter($base, 'review');
    }

    private static function openTasks(int $userId, int $projectId): Builder
    {
        if ($projectId) {
            Project::userProject($projectId);
        }
        return ProjectTaskAutomation::query()
            ->join('project_tasks', 'project_tasks.id', '=', 'project_task_automations.task_id')
            ->leftJoin('project_flow_items as flow', 'flow.id', '=', 'project_tasks.flow_item_id')
            ->whereNull('project_tasks.deleted_at')->whereNull('project_tasks.complete_at')->whereNull('project_tasks.archived_at')
            ->whereColumn('project_tasks.project_id', 'project_task_automations.project_id')
            ->whereIn('project_tasks.project_id', Project::whereNull('archived_at')->select('id'))
            ->whereIn('project_tasks.project_id', DB::table('project_users')->where('userid', $userId)->select('project_id'))
            ->when($projectId, fn ($query) => $query->where('project_tasks.project_id', $projectId));
    }

    private static function assignments(int $userId, int $projectId): Query
    {
        // One aggregate row per task, even when multiple gates are assigned to the same reviewer.
        return DB::table('project_task_delivery_gates')->select('task_id')
            ->selectRaw('MIN(updated_at) as since')
            ->selectRaw("MAX(CASE WHEN kind = 'solution' THEN 1 ELSE 0 END) AS solution")
            ->selectRaw("MAX(CASE WHEN kind = 'deployment' THEN 1 ELSE 0 END) AS deployment")
            ->selectRaw("MAX(CASE WHEN kind = 'acceptance' THEN 1 ELSE 0 END) AS acceptance")
            ->where('reviewer_id', $userId)->where('actionable', true)
            ->when($projectId, fn ($query) => $query->where('project_id', $projectId))
            ->where(self::currentGate(...))
            ->whereIn('project_id', DB::table('project_users')->where('userid', $userId)->select('project_id'))->groupBy('task_id');
    }

    private static function scope(int $userId, int $projectId): Builder
    {
        $assigned = self::assignments($userId, $projectId);
        $returned = DB::table('project_task_delivery_gates')->select('task_id')
            ->selectRaw('MIN(updated_at) as since')->where('status', 'rejected')->groupBy('task_id');
        $latest = DB::table('project_agent_runs as latest_run')->selectRaw('MAX(id)')
            ->whereColumn('latest_run.task_id', 'project_task_automations.task_id')
            ->whereColumn('latest_run.task_revision', 'project_task_automations.revision');
        return self::openTasks($userId, $projectId)
            ->leftJoin('project_evidence_syncs as verification', fn ($join) => $join
                ->on('verification.task_id', '=', 'project_task_automations.task_id')->whereNotNull('project_task_automations.head_sha'))
            ->leftJoinSub($assigned, 'assigned', 'assigned.task_id', '=', 'project_task_automations.task_id')
            ->leftJoinSub($returned, 'returned', 'returned.task_id', '=', 'project_task_automations.task_id')
            ->leftJoinSub(TaskSolutionInbox::assignments($userId, $projectId), 'solution', 'solution.task_id', '=', 'project_task_automations.task_id')
            ->leftJoin('project_agent_runs as run', fn ($join) => $join->where('run.id', '=', $latest))
            ->where(function ($scope) use ($userId) {
                $scope->whereIn('project_tasks.id', ProjectTask::authData($userId)->select('project_tasks.id'))
                    ->orWhere(function ($assigned) use ($userId) {
                        $assigned->where(fn ($where) => $where->whereNotNull('assigned.task_id')->orWhere('follow_up_owner_id', $userId)
                            ->orWhere(fn ($fallback) => $fallback->where('solution.project_owner', $userId)
                                ->whereNull('solution.owned')->where('solution.mine', 1)))
                            ->whereIn('project_tasks.id', ProjectTask::matchesTaskDetailVisibility($userId)->select('project_tasks.id'));
                    });
            });
    }

    private static function departedReviewer(): Query
    {
        return DB::table('project_task_delivery_gates as pending')
            ->whereColumn('pending.task_id', 'project_task_automations.task_id')
            ->where('pending.status', 'pending')
            ->whereNotExists(function ($member) {
                $member->selectRaw('1')->from('project_users')
                    ->whereColumn('project_users.project_id', 'pending.project_id')
                    ->whereColumn('project_users.userid', 'pending.reviewer_id');
            })->selectRaw('1');
    }

    /** Only the latest observation per kind can create a waiting item. */
    private static function currentEvidence(): Query
    {
        return DB::table('project_delivery_evidences as observation')
            ->whereColumn('observation.task_id', 'project_task_automations.task_id')
            ->whereColumn('observation.task_revision', 'project_task_automations.revision')
            ->whereColumn('observation.head_sha', 'project_task_automations.head_sha')
            ->where(fn ($valid) => $valid->whereNotIn('observation.kind', ['pr', 'ci'])->orWhere(fn ($checked) =>
                $checked->whereNotNull('verification.last_attempt_at')->whereNull('verification.last_error')->whereNull('verification.requested_at')
                    ->where('verification.next_at', '>', ProjectAutomationReconciler::overdueBefore())))
            ->where(fn ($valid) => $valid->where('observation.kind', '!=', 'deployment')->orWhereExists(function ($authorization) {
                $authorization->selectRaw('1')->from('project_task_delivery_gates as approval')
                    ->whereColumn('approval.task_id', 'observation.task_id')->where('approval.kind', 'deployment')
                    ->where('approval.status', 'approved')->whereColumn('approval.revision', 'observation.details->gate_revision');
            }))
            ->whereNotExists(function ($newer) {
                $newer->selectRaw('1')->from('project_delivery_evidences as newer')
                    ->whereColumn('newer.task_id', 'observation.task_id')->whereColumn('newer.task_revision', 'observation.task_revision')
                    ->whereColumn('newer.head_sha', 'observation.head_sha')->whereColumn('newer.kind', 'observation.kind')
                    ->whereColumn('newer.id', '>', 'observation.id');
            });
    }

    private static function failedEvidence(): Query
    {
        return self::currentEvidence()->where('observation.status', 'failed');
    }

    private static function missingChecks(): Query
    {
        return self::currentEvidence()->where('observation.kind', 'ci')->where('observation.details->missing_count', '>', 0);
    }

    private static function filter(Builder $query, string $filter): Builder
    {
        return match ($filter) {
            'review' => $query->whereNotNull('assigned.task_id')->where('paused', false)
                ->where(fn ($flow) => $flow->whereNull('flow.workflow_key')->orWhereNotIn('flow.workflow_key', TaskSolutionInbox::CLOSED)),
            'running' => $query->where('paused', false)->whereIn('run.status', ['queued', 'running'])->where('run.expires_at', '>', now()),
            'waiting' => $query->where(function ($waiting) {
                $waiting->whereNotNull('follow_up_owner_id')->orWhereNotNull('returned.task_id')
                    ->orWhere(fn ($q) => $q->where('project_tasks.delivery_gates->solution->status', 'pending')
                        ->whereNull('project_tasks.delivery_gates->solution->proposal_snapshot'))
                    ->orWhere('paused', true)->orWhereIn('flow.workflow_key', ['blocked', 'review'])
                    ->orWhereNotNull('next_review_at')->orWhereNotNull('verification.last_error')
                    ->orWhereIn('project_task_automations.task_id', self::staleTasks())
                    ->orWhereExists(self::failedEvidence()->selectRaw('1'))
                    ->orWhereExists(self::missingChecks()->selectRaw('1'))
                    ->orWhereExists(self::departedReviewer())
                    ->orWhere(fn ($lost) => $lost->whereNotNull('solution.task_id')->whereNull('solution.available'))
                    ->orWhere(fn ($handoff) => $handoff->where('flow.workflow_key', 'running')->where('run.status', 'succeeded'))
                    ->orWhereIn('run.status', ['waiting', 'failed', 'expired'])
                    ->orWhere(fn ($expired) => $expired->whereIn('run.status', TaskExecutionBudget::ACTIVE)->where('run.expires_at', '<=', now()));
            }),
            default => $query,
        };
    }

    private static function order(Builder $query, string $filter): Builder
    {
        $grammar = DB::connection()->getQueryGrammar();
        $query->select('project_task_automations.*', 'run.id as run_id', 'flow.workflow_key', 'verification.last_error as verification_error');
        $query->selectSub(self::failedEvidence()->select('observation.kind')->orderByDesc('observation.id')->limit(1), 'failed_evidence');
        $query->selectSub(self::missingChecks()->select('observation.details->missing_count')->limit(1), 'missing_check_count');
        $query->selectSub(self::departedReviewer()->limit(1), 'reviewer_left');
        $query->addSelect(['solution.available as solution_available', 'solution.mine as solution_mine', 'solution.since as solution_since']);
        $query->selectSub(self::staleTasks()->whereColumn('linked.task_id', 'project_task_automations.task_id'), 'verification_stale');
        if (isset(TaskSolutionInbox::FILTERS[$filter])) {
            return TaskSolutionInbox::oldestFirst($query->addSelect('solution.since as waiting_since'));
        }
        $columns = $filter === 'review' ? ['assigned.since'] : ['follow_up_started_at', 'returned.since', 'run.finished_at', 'run.updated_at', 'project_task_automations.updated_at'];
        if ($filter === 'all') {
            array_unshift($columns, 'assigned.since');
        }
        $since = implode(', ', array_map($grammar->wrap(...), $columns));
        $query->selectRaw(($filter === 'review' ? $since : "COALESCE($since)") . ' as waiting_since');
        if ($filter === 'review') {
            return TaskReviewQueue::prioritize($query, now());
        }
        if ($filter === 'waiting') {
            $returned = $grammar->wrap('returned.task_id');
            $flow = $grammar->wrap('flow.workflow_key');
            $query->orderByRaw('CASE WHEN COALESCE(follow_up_due_at, next_review_at) <= ? THEN 0 ELSE 1 END', [now()])
                ->orderByRaw("CASE risk_level WHEN 'high' THEN 0 WHEN 'medium' THEN 1 ELSE 2 END")
                ->orderByRaw("CASE WHEN $returned IS NOT NULL OR $flow = 'blocked' OR paused = 1 THEN 0 ELSE 1 END")
                ->orderBy('waiting_since');
        } else {
            $query->orderByDesc('project_task_automations.updated_at');
        }
        return $query->orderByDesc('project_task_automations.id');
    }
}
