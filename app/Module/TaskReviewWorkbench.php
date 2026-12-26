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

    public static function page(int $userId, int $projectId, string $filter, int $page): array
    {
        if (!in_array($filter, ['auto', 'review', 'running', 'waiting', 'all'], true)) {
            throw new ApiException('参数错误');
        }
        if ($projectId) {
            Project::userProject($projectId);
        }
        $base = self::scope($userId, $projectId);
        if ($filter === 'auto') {
            $filter = collect(['review', 'waiting', 'running'])->first(fn ($candidate) =>
                self::filter(clone $base, $candidate)->exists()) ?: 'all';
        }
        $query = self::filter($base, $filter);
        $total = $query->count();
        $lastPage = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, $page), $lastPage);
        $records = self::order($query, $filter)->forPage($page, self::PAGE_SIZE)->get();
        $ids = $records->pluck('task_id');
        $tasks = ProjectTask::whereIn('id', $ids)->get(['id', 'project_id', 'name', 'delivery_gates', 'flow_item_name', 'flow_item_id'])->keyBy('id');
        $runs = ProjectAgentRun::whereIn('id', $records->pluck('run_id')->filter())->get()->keyBy('id');
        $gates = ProjectTaskDeliveryGate::whereIn('task_id', $ids)->where(function ($query) use ($userId) {
            $query->where('status', 'rejected')->orWhere(fn ($scope) => $scope->where('reviewer_id', $userId)->where('actionable', true)
                ->whereIn('project_id', DB::table('project_users')->where('userid', $userId)->select('project_id')));
        })->get(['task_id', 'kind', 'status'])->groupBy('task_id');
        $items = $records->map(function ($record) use ($tasks, $runs, $gates) {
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
            $record->makeHidden(['run_id', 'workflow_key', 'waiting_since', 'failed_evidence', 'reviewer_left', 'verification_error']);
            // Do not invoke task file/message/child count accessors for each row.
            return [
                'task' => $task->setAppends([]), 'automation' => $record, 'run' => $run, 'expired' => $expired,
                'reviews' => $indexed->where('status', 'pending')->pluck('kind')->values()->all(),
                'rejected' => $indexed->where('status', 'rejected')->pluck('kind')->values()->all(),
                'state' => $state, 'follow_up' => TaskFollowUp::describe($record), 'failed_evidence' => $record->failed_evidence,
                'reviewer_left' => (bool) $record->reviewer_left,
                'review_at' => $due?->toISOString(), 'overdue' => $due && $due->lte(now()),
                'waiting_since' => $since ? Carbon::parse($since)->toISOString() : null,
                'waiting_reason' => $record->paused || $record->next_review_at ? $record->waiting_reason
                    : ($record->verification_error !== null ? TaskDeliveryEvidence::GITHUB_FAILURE : null),
            ];
        });
        return ['versions' => ProjectAutomation::pendingReviews($userId, $projectId), 'items' => $items->filter()->values(),
            'total' => $total, 'page' => $page, 'last_page' => $lastPage, 'filter' => $filter, 'server_time' => now()->toISOString()];
    }

    private static function scope(int $userId, int $projectId): Builder
    {
        // One aggregate row per task, even when multiple gates are assigned to the same reviewer.
        $assigned = DB::table('project_task_delivery_gates')->select('task_id')
            ->selectRaw('MIN(updated_at) as since')->where('reviewer_id', $userId)->where('actionable', true)
            ->whereIn('project_id', DB::table('project_users')->where('userid', $userId)->select('project_id'))->groupBy('task_id');
        $returned = DB::table('project_task_delivery_gates')->select('task_id')
            ->selectRaw('MIN(updated_at) as since')->where('status', 'rejected')->groupBy('task_id');
        $latest = DB::table('project_agent_runs as latest_run')->selectRaw('MAX(id)')
            ->whereColumn('latest_run.task_id', 'project_task_automations.task_id')
            ->whereColumn('latest_run.task_revision', 'project_task_automations.revision');
        $query = ProjectTaskAutomation::query()
            ->join('project_tasks', 'project_tasks.id', '=', 'project_task_automations.task_id')
            ->leftJoin('project_flow_items as flow', 'flow.id', '=', 'project_tasks.flow_item_id')
            ->leftJoin('project_evidence_syncs as verification', fn ($join) => $join
                ->on('verification.task_id', '=', 'project_task_automations.task_id')->whereNotNull('project_task_automations.head_sha'))
            ->leftJoinSub($assigned, 'assigned', 'assigned.task_id', '=', 'project_task_automations.task_id')
            ->leftJoinSub($returned, 'returned', 'returned.task_id', '=', 'project_task_automations.task_id')
            ->leftJoin('project_agent_runs as run', fn ($join) => $join->where('run.id', '=', $latest))
            ->whereNull('project_tasks.deleted_at')->whereNull('project_tasks.complete_at')->whereNull('project_tasks.archived_at')
            ->whereColumn('project_tasks.project_id', 'project_task_automations.project_id')
            ->whereIn('project_tasks.project_id', Project::whereNull('archived_at')->select('id'))
            ->where(function ($scope) use ($userId) {
                $scope->whereIn('project_tasks.id', ProjectTask::authData($userId)->select('project_tasks.id'))
                    ->orWhere(function ($assigned) use ($userId) {
                        $assigned->where(fn ($where) => $where->whereNotNull('assigned.task_id')->orWhere('follow_up_owner_id', $userId))
                            ->whereIn('project_tasks.project_id', DB::table('project_users')->where('userid', $userId)->select('project_id'))
                            ->whereIn('project_tasks.id', ProjectTask::matchesTaskDetailVisibility($userId)->select('project_tasks.id'));
                    });
            });
        if ($projectId) {
            $query->where('project_tasks.project_id', $projectId);
        }
        return $query;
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

    /** A subsequent observation supersedes the failure, even if its status is pending. */
    private static function failedEvidence(): Query
    {
        return DB::table('project_delivery_evidences as failed')
            ->whereColumn('failed.task_id', 'project_task_automations.task_id')
            ->whereColumn('failed.task_revision', 'project_task_automations.revision')
            ->whereColumn('failed.head_sha', 'project_task_automations.head_sha')
            ->where('failed.status', 'failed')
            ->where(fn ($valid) => $valid->whereNotIn('failed.kind', ['pr', 'ci'])->orWhereNull('verification.last_error'))
            ->where(fn ($valid) => $valid->where('failed.kind', '!=', 'deployment')->orWhereExists(function ($authorization) {
                $authorization->selectRaw('1')->from('project_task_delivery_gates as approval')
                    ->whereColumn('approval.task_id', 'failed.task_id')->where('approval.kind', 'deployment')
                    ->where('approval.status', 'approved')->whereColumn('approval.revision', 'failed.details->gate_revision');
            }))
            ->whereNotExists(function ($newer) {
                $newer->selectRaw('1')->from('project_delivery_evidences as newer')
                    ->whereColumn('newer.task_id', 'failed.task_id')->whereColumn('newer.task_revision', 'failed.task_revision')
                    ->whereColumn('newer.head_sha', 'failed.head_sha')->whereColumn('newer.kind', 'failed.kind')
                    ->whereColumn('newer.id', '>', 'failed.id');
            });
    }

    private static function filter(Builder $query, string $filter): Builder
    {
        return match ($filter) {
            'review' => $query->whereNotNull('assigned.task_id'),
            'running' => $query->where('paused', false)->whereIn('run.status', ['queued', 'running'])->where('run.expires_at', '>', now()),
            'waiting' => $query->where(function ($waiting) {
                $waiting->whereNotNull('follow_up_owner_id')->orWhereNotNull('returned.task_id')
                    ->orWhere('paused', true)->orWhereIn('flow.workflow_key', ['blocked', 'review'])
                    ->orWhereNotNull('next_review_at')->orWhereNotNull('verification.last_error')
                    ->orWhereExists(self::failedEvidence()->selectRaw('1'))
                    ->orWhereExists(self::departedReviewer())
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
        $query->selectSub(self::failedEvidence()->select('failed.kind')->orderByDesc('failed.id')->limit(1), 'failed_evidence');
        $query->selectSub(self::departedReviewer()->limit(1), 'reviewer_left');
        $columns = $filter === 'review' ? ['assigned.since'] : ['follow_up_started_at', 'returned.since', 'run.updated_at', 'project_task_automations.updated_at'];
        if ($filter === 'all') {
            array_unshift($columns, 'assigned.since');
        }
        $since = implode(', ', array_map($grammar->wrap(...), $columns));
        $query->selectRaw(($filter === 'review' ? $since : "COALESCE($since)") . ' as waiting_since');
        if (in_array($filter, ['waiting', 'review'], true)) {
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
