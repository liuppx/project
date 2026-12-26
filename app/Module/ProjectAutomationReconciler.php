<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\ProjectTask;
use App\Models\ProjectTaskAutomation;
use App\Services\RequestContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Durable GitHub reconciliation. Always lock the task before changing evidence or the queue together. */
class ProjectAutomationReconciler
{
    public const MAX_ATTEMPTS = 6;
    public const INTERVAL_MINUTES = 5;

    /** A new revision has no current observations. Do not carry a previous outage or retry limit into it. */
    public static function resetForRevision(ProjectTaskAutomation $record): void
    {
        if (!$record->pull_number || !$record->head_sha || $record->paused) {
            DB::table('project_evidence_syncs')->where('task_id', $record->task_id)->delete();
            return;
        }
        self::schedule((int) $record->task_id, true);
    }

    /** A webhook or manual request supersedes even a successful in-flight check. */
    public static function enqueue(int $taskId, ?int $revision = null, bool $webhook = false, ?int $actorId = null): bool
    {
        return DB::transaction(function () use ($taskId, $revision, $webhook, $actorId) {
            $task = ProjectTask::whereId($taskId)->lockForUpdate()->first();
            if ($actorId !== null) {
                $role = $task?->useridInTheProject($actorId);
                if (!$role || TaskAutomation::executionOnly() || ($role !== 2 && $task->useridInTheTask($actorId) !== 2)
                    || !TaskReview::visibleTo($task, $actorId)) {
                    throw new ApiException('仅限项目或任务负责人操作');
                }
            }
            $record = ProjectTaskAutomation::whereTaskId($taskId)->first();
            if (!$task || !$record || $task->complete_at || $task->archived_at || $task->project?->archived_at || $record->paused
                || !$record->repository || !$record->pull_number || !$record->head_sha || ($revision !== null && (int) $record->revision !== $revision)) {
                if ($webhook) {
                    return false;
                }
                if ($record && $revision !== null && (int) $record->revision !== $revision) {
                    throw new ApiException('任务版本已更新，请刷新后重试');
                }
                if (!$task || !$record || !$record->repository || !$record->pull_number || !$record->head_sha) {
                    throw new ApiException('请先关联仓库、PR 和目标提交');
                }
                throw new ApiException('任务已结束、已归档或自动化已暂停');
            }
            self::schedule($taskId, false);
            TaskDeliveryGate::syncIndex($task);
            return true;
        });
    }

    private static function schedule(int $taskId, bool $reset): void
    {
        DB::table('project_evidence_syncs')->insertOrIgnore([
            'task_id' => $taskId, 'next_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        // Keep an active lease. Only the latest generation may publish results.
        DB::table('project_evidence_syncs')->where('task_id', $taskId)->update([
            'generation' => DB::raw('generation + 1'), 'next_at' => now(), 'attempts' => 0, 'updated_at' => now(),
            'requested_at' => $reset ? null : now(),
        ] + ($reset ? ['last_error' => null, 'last_attempt_at' => null, 'failure_code' => null] : []));
    }

    /** Explicit notifications hold acceptance immediately. Periodic checks allow one missed interval. */
    public static function overdueBefore(): Carbon
    {
        return now()->subMinutes(self::INTERVAL_MINUTES);
    }

    public static function describe(ProjectTaskAutomation $record, bool $open): ?array
    {
        if (!$record->repository) {
            return null;
        }
        $linked = $record->head_sha && $record->pull_number;
        $job = $linked ? DB::table('project_evidence_syncs')->where('task_id', $record->task_id)->first() : null;
        $active = $open && !$record->paused && $linked;
        $attempts = (int) ($job->attempts ?? 0);
        $exhausted = $attempts >= self::MAX_ATTEMPTS;
        $checking = $job?->lease_until && $job->lease_until > now()->toDateTimeString();
        $late = $job && !$exhausted && $job->next_at <= self::overdueBefore()->toDateTimeString();
        $error = $job?->last_error !== null;
        // Older installations have no timestamp proving the new checks ran.
        $pending = $job && ($job->requested_at !== null || $job->last_attempt_at === null);
        $state = match (true) {
            !$open => 'closed',
            $record->paused => 'paused',
            !$linked => 'unlinked',
            !$job => 'unscheduled',
            $exhausted => 'exhausted',
            $late => 'overdue',
            $checking => 'checking',
            $job->next_at <= now()->toDateTimeString() => 'queued',
            $error => 'retrying',
            default => 'scheduled',
        };
        $iso = static fn ($date) => $date ? Carbon::parse($date)->toISOString() : null;
        return [
            'state' => $state, 'attempts' => $attempts, 'max_attempts' => self::MAX_ATTEMPTS,
            'next_at' => $active && !$exhausted ? $iso($job?->next_at) : null,
            'last_attempt_at' => $iso($job->last_attempt_at ?? null),
            'failure_code' => $error ? GitHubEvidence::failureCode($job->failure_code ?? null) : null,
            'hold' => match (true) {
                !$active => null,
                $error, $late, !$job => 'unverified',
                $pending => 'checking',
                default => null,
            },
        ];
    }

    public static function sweep(int $limit = 20): array
    {
        TaskExecutionBudget::expireRuns();
        $ids = DB::table('project_evidence_syncs')->where('attempts', '<', self::MAX_ATTEMPTS)->where('next_at', '<=', now())
            ->where(fn ($query) => $query->whereNull('lease_until')->orWhere('lease_until', '<=', now()))
            ->orderBy('next_at')->limit(max(1, min(100, $limit)))->pluck('task_id');
        $results = [];
        foreach ($ids as $id) {
            $results[$id] = self::process((int) $id);
        }
        return $results;
    }

    /** Called with the task locked, before applying a successful or failed response. */
    public static function owns(object $job): bool
    {
        return DB::table('project_evidence_syncs')->where('task_id', $job->task_id)
            ->where('generation', $job->generation)->where('lease_token', $job->lease_token)
            ->where('lease_until', '>', now())->lockForUpdate()->first() !== null;
    }

    public static function process(int $taskId): bool
    {
        $job = DB::transaction(function () use ($taskId) {
            $job = DB::table('project_evidence_syncs')->where('task_id', $taskId)->lockForUpdate()->first();
            if (!$job || $job->attempts >= self::MAX_ATTEMPTS || $job->next_at > now()->toDateTimeString()
                || ($job->lease_until && $job->lease_until > now()->toDateTimeString())) {
                return null;
            }
            $job->lease_token = (string) Str::uuid();
            DB::table('project_evidence_syncs')->where('task_id', $taskId)->update([
                'lease_until' => now()->addMinutes(2), 'lease_token' => $job->lease_token,
            ]);
            return $job;
        });
        if (!$job) {
            return false;
        }
        $owned = fn () => DB::table('project_evidence_syncs')->where('task_id', $taskId)->where('lease_token', $job->lease_token);
        $previousActor = RequestContext::get('project_automation_actor');
        RequestContext::save('project_automation_actor', 'system');
        try {
            $task = ProjectTask::find($taskId);
            $record = ProjectTaskAutomation::whereTaskId($taskId)->first();
            if (!$task || !$record || $task->complete_at || $task->archived_at || $task->project?->archived_at
                || $record->paused || !$record->pull_number || !$record->head_sha) {
                $owned()->where('generation', $job->generation)->delete();
                return true;
            }
            return TaskDeliveryEvidence::github($task, $job) !== [];
        } catch (\Throwable $error) {
            $attempts = (int) $job->attempts + 1;
            $code = GitHubEvidence::failureCode($error instanceof ApiException ? ($error->getData()['failure_code'] ?? null) : null);
            DB::transaction(function () use ($taskId, $owned, $job, $attempts, $code) {
                $task = ProjectTask::whereId($taskId)->lockForUpdate()->first();
                if (!$task || $task->complete_at || $task->archived_at || !self::owns($job)) {
                    return;
                }
                $owned()->update([
                    'next_at' => now()->addSeconds(min(3600, 60 * (2 ** $attempts))), 'attempts' => $attempts,
                    'last_error' => TaskDeliveryEvidence::GITHUB_FAILURE, 'failure_code' => $code,
                    'last_attempt_at' => now(), 'requested_at' => null, 'updated_at' => now(),
                ]);
                $current = ProjectTaskAutomation::whereTaskId($taskId)->first();
                // Do not replace a user's hold or an Agent's waiting reason with a network error.
                if ($current && !$current->next_review_at && !$current->waiting_source) {
                    $current->updateInstance([
                        'waiting_source' => 'github', 'waiting_reason' => TaskDeliveryEvidence::GITHUB_FAILURE, 'next_review_at' => now()->addHour(),
                    ]);
                    $current->save();
                }
                TaskDeliveryGate::syncIndex($task);
            });
            Log::warning('Project evidence reconciliation failed', ['task_id' => $taskId, 'attempt' => $attempts, 'failure_code' => $code]);
            return false;
        } finally {
            $owned()->update(['lease_until' => null, 'lease_token' => null]);
            RequestContext::save('project_automation_actor', $previousActor);
        }
    }
}
