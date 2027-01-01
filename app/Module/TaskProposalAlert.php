<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\ProjectLog;
use App\Models\ProjectTask;
use App\Models\User;
use App\Models\WebSocketDialog;
use App\Models\WebSocketDialogMsg;
use App\Tasks\TaskProposalAlertTask;
use Hhxsv5\LaravelS\Swoole\Task\Task;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** One delivery per committed review event and recipient, including an explicit reopen of the same document. */
final class TaskProposalAlert
{
    private const TITLES = [
        'submitted' => '方案已提交评审',
        'resubmitted' => '方案已重新提交',
        'returned' => '方案已退回',
        'reassigned' => '方案确认人已变更',
        'reopened' => '方案已重新发起评审',
    ];

    public static function queue(ProjectTask $task, ProjectLog $log, array $previous): void
    {
        $gate = $task->delivery_gates['solution'];
        if (empty($gate['proposal_snapshot'])) {
            return;
        }
        $event = match (true) {
            $gate['status'] === 'rejected' => 'returned',
            $log->detail === '更换方案确认人' => 'reassigned',
            ($previous['status'] ?? '') === 'approved' => 'reopened',
            !empty($previous['proposal_snapshot']) => 'resubmitted',
            default => 'submitted',
        };
        $recipients = $event === 'returned' ? TaskReview::ownerIds($task) : [(int) $gate['reviewer_id']];
        $logId = (int) $log->id;
        $now = now();
        DB::table('project_proposal_alerts')->insert(array_map(fn ($id) => [
            'task_id' => $task->id, 'log_id' => $logId, 'recipient_id' => $id, 'event' => $event,
            'next_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ], array_unique($recipients)));

        // The minute sweep also picks up committed rows if the worker was unavailable.
        DB::afterCommit(static function () use ($logId) {
            if (app()->bound('swoole')) {
                try {
                    Task::deliver(new TaskProposalAlertTask($logId));
                } catch (Throwable $error) {
                    Log::warning('Proposal alert dispatch deferred', ['log_id' => $logId, 'error' => $error::class]);
                }
            }
        });
    }

    public static function sweep(?int $logId = null): void
    {
        $ids = DB::table('project_proposal_alerts')->where('next_at', '<=', now())
            ->when($logId, fn ($query) => $query->where('log_id', $logId))
            ->orderBy('next_at')->orderBy('id')->limit(50)->pluck('id');
        foreach ($ids as $id) {
            self::deliver((int) $id);
        }
    }

    private static function deliver(int $id): void
    {
        $due = fn () => DB::table('project_proposal_alerts')->where('id', $id)->where('next_at', '<=', now());
        try {
            DB::transaction(function () use ($due) {
                $alert = $due()->lockForUpdate()->first();
                if (!$alert) {
                    return;
                }
                $userId = (int) $alert->recipient_id;
                $messageId = null;
                if (User::whereUserid($userId)->whereNull('disable_at')->whereBot(0)->exists()
                    && TaskProposalAlertView::actionable($userId, (int) $alert->id)) {
                    $messageId = self::send($userId, self::TITLES[$alert->event]);
                }
                // The private message and its reference commit together. A stale job is terminal.
                $due()->update(['message_id' => $messageId, 'next_at' => null, 'updated_at' => now()]);
            });
        } catch (Throwable $error) {
            DB::transaction(function () use ($id, $due, $error) {
                $alert = $due()->lockForUpdate()->first();
                if (!$alert) {
                    return;
                }
                $attempt = $alert->attempts + 1;
                $delay = [1, 5, 15, 60][$attempt - 1] ?? null;
                $due()->update(['attempts' => $attempt, 'next_at' => $delay ? now()->addMinutes($delay) : null, 'updated_at' => now()]);
                Log::warning('Proposal alert delivery failed', ['alert_id' => $id, 'attempt' => $attempt, 'error' => $error::class]);
            });
        }
    }

    private static function send(int $userId, string $title): int
    {
        $bot = User::botGetOrCreate('task-alert');
        if (!$bot) {
            throw new ApiException('获取会话失败');
        }
        $dialog = WebSocketDialog::checkUserDialog($bot, $userId);
        // Only the persisted message ID links to the alert. Never store a task title or proposal in chat.
        $sent = WebSocketDialogMsg::sendMsg(null, $dialog->id, 'template', [
            'type' => 'proposal_review', 'source' => 'system', 'title' => $title,
        ], $bot->userid, true, true, true);
        return (int) $sent['data']->id;
    }
}
