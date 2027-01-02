<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\ProjectAgentRun;
use App\Models\ProjectFlowItem;
use App\Models\ProjectLifecycleEvent;
use App\Models\ProjectTask;
use App\Models\ProjectTaskAutomation;
use App\Models\ProjectTaskDeliveryGate;
use App\Models\ProjectUser;
use App\Models\User;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The task, workbench and CLI use the same decision facts and permissions. */
class TaskReview
{
    public static function needsTarget(ProjectTaskAutomation $record): bool
    {
        return $record->repository && (!$record->head_sha || !$record->pull_number);
    }

    public static function visibleTo(ProjectTask $task, int $userId): bool
    {
        return (int) $task->visibility === 1
            || ProjectTask::whereId($task->id)->matchesTaskDetailVisibility($userId)->exists();
    }

    public static function forView(int $taskId): ProjectTask
    {
        $task = ProjectTask::findForDepartmentView($taskId);
        if (!self::visibleTo($task, User::userid())) {
            throw new ApiException('无任务权限');
        }
        return $task;
    }

    public static function summary(ProjectTask $task, ProjectTaskAutomation $record, int $userId): array
    {
        $assessment = TaskDeliveryEvidence::assessment($record, $task);
        $state = ProjectFlowItem::find($task->flow_item_id)?->workflow_key;
        $policyEvent = ProjectLifecycleEvent::whereTaskId($task->id)->where('kind', 'task.policy')
            ->where('task_revision', '<=', $record->revision)->latest('id')->first();
        $run = ProjectAgentRun::whereTaskId($task->id)->where('task_revision', $record->revision)->latest('id')->first();
        $role = $task->useridInTheProject($userId);
        $open = !$task->complete_at && !$task->archived_at && !$task->project?->archived_at;
        $manager = $open && $role && ($role === 2 || $task->useridInTheTask($userId) === 2);
        $human = !TaskAutomation::isAgent();
        $index = ProjectTaskDeliveryGate::whereTaskId($task->id)->get()->keyBy('kind');
        $assigned = array_column($task->delivery_gates ?: [], 'reviewer_id');
        $assigned[] = $record->follow_up_owner_id;
        $members = ProjectUser::whereProjectId($task->project_id)->whereIn('userid', array_unique(array_filter($assigned)))
            ->pluck('userid')->filter(fn ($id) => self::visibleTo($task, (int) $id))->flip();
        $gates = [];
        foreach ($task->delivery_gates ?: [] as $kind => $gate) {
            $pending = $gate['status'] === 'pending' && $open;
            $decide = $pending && $human && $role && ($role === 2 || (int) $gate['reviewer_id'] === $userId);
            $blocker = TaskDeliveryGate::approvalBlocker($kind, $record, $state, $assessment['missing']);
            if ($kind === 'solution' && $pending && empty($gate['proposal_snapshot'])) {
                $blocker = 'proposal';
            }
            $row = $index->get($kind);
            $gates[$kind] = $gate + [
                'can_approve' => $decide && !$blocker,
                'can_reject' => $decide,
                'needs_reassignment' => ($pending || ($open && $kind === 'solution' && $gate['status'] === 'rejected'))
                    && !$members->has($gate['reviewer_id']),
                'blocker' => $pending ? $blocker : null,
                'waiting_since' => $pending && !$blocker && $row?->actionable ? $row->updated_at?->toISOString() : null,
            ];
        }
        $report = $run ? [
            'run_id' => $run->id, 'status' => $run->status, 'summary' => $run->summary,
            'client' => $run->identity['client'] ?? null, 'model' => $run->identity['model'] ?? null,
            'reported_by' => $run->claimed_by, 'updated_at' => $run->updated_at?->toISOString(),
            'expired' => in_array($run->status, TaskExecutionBudget::ACTIVE, true) && $run->expires_at->lte(now()),
        ] : null;
        $waiting = $record->paused || $record->next_review_at;
        $followUp = TaskFollowUp::describe($record, $task);
        if ($followUp) {
            $followUp['needs_reassignment'] = !$members->has($followUp['owner_id']);
        }
        $next = $open ? self::nextStep($task, $record, $followUp, $state, $gates, $assessment, $report) : null;
        $permissions = TaskFollowUp::permissions($record, $userId, $manager, $open && $role);
        if ($permissions['set_follow_up'] && TaskFollowUp::canLinkReturn($record, $gates['solution'] ?? [])) {
            $gates['solution']['can_link_follow_up'] = true;
        }
        return $assessment + [
            'task_id' => $task->id, 'project_id' => $task->project_id, 'goal' => $task->name,
            'state' => $state, 'revision' => (int) $record->revision, 'paused' => $record->paused,
            'acceptance' => $record->policy['acceptance'] ?? [],
            'risk' => ['level' => $record->risk_level, 'previous' => $policyEvent?->payload['previous_risk_level'] ?? null,
                'reason' => $policyEvent?->payload['reason'] ?? null, 'revision' => $policyEvent?->task_revision],
            'repository' => $record->repository, 'head_sha' => $record->head_sha, 'pull_number' => $record->pull_number,
            'environment' => isset($gates['deployment']) ? ($record->policy['deployment_environment'] ?? 'production') : null,
            'gates' => $gates ?: (object) [], 'report' => $report,
            'waiting_reason' => $waiting ? $record->waiting_reason : null,
            'waiting_source' => $waiting ? $record->waiting_source : null,
            'review_at' => ($record->follow_up_due_at ?? $record->next_review_at)?->toISOString(),
            'next_step' => $next, 'follow_up' => $followUp, 'follow_up_version' => (int) $record->follow_up_version,
            'permissions' => $permissions + [
                'configure_gates' => $human && $manager, 'manage' => $human && $manager,
                'sync_github' => $manager && !TaskAutomation::executionOnly() && !$record->paused
                    && $record->repository && $record->head_sha && $record->pull_number,
                'request' => $manager && !TaskAutomation::executionOnly() && !$record->paused && in_array($state, ['triage', 'ready', 'running'], true)
                    && (!isset($gates['solution']) || $gates['solution']['status'] === 'approved'),
            ],
        ];
    }

    private static function nextStep(ProjectTask $task, ProjectTaskAutomation $record, ?array $followUp, ?string $state,
        array $gates, array $assessment, ?array $report): ?array
    {
        if ($followUp && !$followUp['needs_reassignment']) {
            $recheck = $followUp['stale'] || ($followUp['proposal_changed'] ?? false);
            return ['action' => $recheck ? 'recheck_follow_up' : 'follow_up', 'owner_ids' => [$followUp['owner_id']]];
        }
        // A pending proposal can still be reviewed while delivery is blocked.
        // Submission and revision, however, need the owner to clear the block first.
        $solution = $gates['solution'] ?? null;
        if (!$followUp && $solution && in_array($solution['status'], ['pending', 'rejected'], true)
            && !in_array($state, TaskSolutionInbox::CLOSED, true)) {
            $step = TaskSolutionInbox::action((bool) $record->paused, !$solution['needs_reassignment'],
                $state, $solution['status'] === 'rejected', !empty($solution['proposal_snapshot']));
            return $step === 'review'
                ? ['action' => $step, 'kind' => 'solution', 'owner_ids' => [(int) $solution['reviewer_id']]]
                : ['action' => $step, 'owner_ids' => self::ownerIds($task)];
        }
        $action = match (true) {
            (bool) $followUp => 'reassign',
            $record->paused => 'check_pause',
            in_array('rejected', array_column($gates, 'status'), true) => 'revise',
            in_array(true, array_column($gates, 'needs_reassignment'), true) => 'reassign_reviewer',
            ($gates['solution']['blocker'] ?? null) === 'proposal' => 'submit_solution',
            in_array('unverified', array_column($assessment['evidence'], 'status'), true) => 'sync_github',
            ($assessment['evidence']['ci']['facts']['missing_count'] ?? 0) > 0 => 'check_evidence',
            in_array('failed', array_column($assessment['evidence'], 'status'), true) => 'check_evidence',
            $state === 'blocked' => 'unblock',
            in_array($report['status'] ?? null, ['waiting', 'failed', 'expired'], true) || ($report['expired'] ?? false) => 'check_run',
            default => null,
        };
        if (!$action) {
            foreach (TaskDeliveryGate::KINDS as $kind => $_label) {
                $gate = $gates[$kind] ?? null;
                if ($gate && $gate['status'] === 'pending' && !$gate['blocker']) {
                    return ['action' => 'review', 'kind' => $kind, 'owner_ids' => [(int) $gate['reviewer_id']]];
                }
            }
            if ($record->next_review_at || $state === 'review') {
                $action = 'check_waiting';
            } elseif ($state === 'running' && ($report['status'] ?? null) === 'succeeded') {
                $action = match (true) {
                    self::needsTarget($record) => 'link_target',
                    (bool) $assessment['missing'] => 'verify_delivery',
                    default => 'prepare_acceptance',
                };
            } else {
                return null;
            }
        }
        return ['action' => $action, 'owner_ids' => self::ownerIds($task)];
    }

    public static function ownerIds(ProjectTask $task): array
    {
        return self::ownersByTask([$task->id])->get($task->id) ?: [(int) $task->project->userid];
    }

    public static function ownersByTask(array $ids): Collection
    {
        return self::ownersQuery()->whereIn('responsible.task_id', $ids)
            ->orderBy('responsible.id')->get(['responsible.task_id', 'responsible.userid'])->groupBy('task_id')
            ->map(fn ($rows) => array_values(array_unique(array_map('intval', $rows->pluck('userid')->all()))));
    }

    public static function ownersQuery(): Query
    {
        return DB::table('project_task_users as responsible')
            ->join('project_users as member', fn ($join) => $join->on('member.project_id', '=', 'responsible.project_id')
                ->on('member.userid', '=', 'responsible.userid'))
            ->where('responsible.owner', 1);
    }

    public static function proposalSummary(?array $snapshot): string
    {
        $summary = $snapshot['summary'] ?? '';
        if (($snapshot['source'] ?? '') === 'lifecycle_message') {
            // Never copy the comment's transport marker or a raw Markdown block into a reminder.
            $summary = preg_match('/^\*\*推荐方案\*\*[ \t]*(.+)$/m', $snapshot['content'] ?? '', $matches) ? $matches[1] : '';
        }
        return mb_substr(trim($summary), 0, 240);
    }
}
