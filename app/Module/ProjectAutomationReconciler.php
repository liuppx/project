<?php

namespace App\Module;

use App\Models\ProjectAgentRun;
use App\Models\ProjectTask;
use App\Models\ProjectTaskAutomation;
use App\Services\RequestContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Durable reconciliation requests survive a dropped webhook or an unavailable task worker. */
class ProjectAutomationReconciler
{
    public static function enqueue(int $taskId): void
    {
        DB::transaction(function () use ($taskId) {
            DB::table('project_evidence_syncs')->insertOrIgnore([
                'task_id' => $taskId, 'next_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            // Preserve an existing worker's lease. A new generation prevents stale acknowledgement.
            DB::table('project_evidence_syncs')->where('task_id', $taskId)->update([
                'generation' => DB::raw('generation + 1'), 'next_at' => now(), 'attempts' => 0,
                'updated_at' => now(),
            ]);
        });
    }

    public static function sweep(int $limit = 20): array
    {
        ProjectAgentRun::whereIn('status', ['queued', 'running', 'waiting'])->where('expires_at', '<=', now())
            ->update(['status' => 'expired', 'secret_hash' => null]);
        $ids = DB::table('project_evidence_syncs')->where('attempts', '<', 6)->where('next_at', '<=', now())
            ->where(fn ($query) => $query->whereNull('lease_until')->orWhere('lease_until', '<=', now()))
            ->orderBy('next_at')->limit(max(1, min(100, $limit)))->pluck('task_id');
        $results = [];
        foreach ($ids as $id) {
            $results[$id] = self::process((int) $id);
        }
        return $results;
    }

    public static function process(int $taskId): bool
    {
        $lease = (string) Str::uuid();
        $job = DB::transaction(function () use ($taskId, $lease) {
            $job = DB::table('project_evidence_syncs')->where('task_id', $taskId)->lockForUpdate()->first();
            if (!$job || $job->attempts >= 6 || $job->next_at > now()->toDateTimeString()
                || ($job->lease_until && $job->lease_until > now()->toDateTimeString())) {
                return null;
            }
            DB::table('project_evidence_syncs')->where('task_id', $taskId)->update([
                'lease_until' => now()->addMinutes(2), 'lease_token' => $lease,
            ]);
            return $job;
        });
        if (!$job) {
            return false;
        }
        $owned = fn () => DB::table('project_evidence_syncs')->where('task_id', $taskId)->where('lease_token', $lease);
        $previousActor = RequestContext::get('project_automation_actor');
        RequestContext::save('project_automation_actor', 'system');
        $record = null;
        try {
            $task = ProjectTask::find($taskId);
            $record = ProjectTaskAutomation::whereTaskId($taskId)->first();
            if (!$task || !$record || $task->complete_at || $task->archived_at || $task->project?->archived_at) {
                $owned()->where('generation', $job->generation)->delete();
                return true;
            }
            if (!$record->paused && $record->pull_number && $record->head_sha) {
                TaskDeliveryEvidence::github($task);
            }
            $owned()->where('generation', $job->generation)->update([
                'next_at' => now()->addMinutes(5), 'attempts' => 0, 'last_error' => null, 'updated_at' => now(),
            ]);
            return true;
        } catch (\Throwable $error) {
            $attempts = (int) $job->attempts + 1;
            DB::transaction(function () use ($taskId, $owned, $job, $attempts, $record) {
                $task = ProjectTask::whereId($taskId)->lockForUpdate()->first();
                $current = ProjectTaskAutomation::whereTaskId($taskId)->first();
                if (!$task || !$current || !$record || $task->complete_at || $task->archived_at
                    || $current->revision !== $record->revision || $current->head_sha !== $record->head_sha) {
                    return;
                }
                $updated = $owned()->where('generation', $job->generation)->update([
                    'next_at' => now()->addSeconds(min(3600, 60 * (2 ** $attempts))),
                    'attempts' => $attempts, 'last_error' => 'GitHub 证据核验失败，请检查集成配置并重新同步', 'updated_at' => now(),
                ]);
                if ($updated) {
                    $current->updateInstance([
                        'waiting_reason' => 'GitHub 证据核验失败，请检查集成配置并重新同步', 'next_review_at' => now()->addHour(),
                    ]);
                    $current->save();
                }
            });
            // Do not log exception messages, which can contain remote response bodies or credentials.
            Log::warning('Project evidence reconciliation failed', ['task_id' => $taskId, 'attempt' => $attempts, 'exception_class' => get_class($error)]);
            return false;
        } finally {
            $owned()->update(['lease_until' => null, 'lease_token' => null]);
            RequestContext::save('project_automation_actor', $previousActor);
        }
    }
}
