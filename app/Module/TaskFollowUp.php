<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\AbstractModel;
use App\Models\ProjectTask;
use App\Models\ProjectTaskAutomation;
use Illuminate\Support\Carbon;

/** One outstanding hand-off per task. A hand-off never authorizes a workflow change. */
class TaskFollowUp
{
    public static function describe(ProjectTaskAutomation $record, ProjectTask $task): ?array
    {
        if (!$record->follow_up) {
            return null;
        }
        $result = $record->follow_up + [
            'owner_id' => $record->follow_up_owner_id,
            'review_at' => $record->follow_up_due_at->toISOString(),
            'started_at' => $record->follow_up_started_at->toISOString(),
            'overdue' => $record->follow_up_due_at->lte(now()),
            'stale' => (int) $record->follow_up['task_revision'] !== (int) $record->revision,
        ];
        if (isset($result['returned_proposal'])) {
            $solution = $task->delivery_gates['solution'] ?? [];
            // Reassignment alone preserves the rejected document and the outstanding work.
            $result['proposal_changed'] = ($solution['status'] ?? '') !== 'rejected'
                || ($solution['proposal_id'] ?? null) !== $result['returned_proposal']['proposal_id'];
        }
        return $result;
    }

    public static function canLinkReturn(ProjectTaskAutomation $record, array $gate): bool
    {
        return !$record->follow_up && !$record->paused && ($gate['status'] ?? '') === 'rejected'
            && ($gate['proposal_mode'] ?? '') === 'structured' && !empty($gate['proposal_id'])
            && !empty($gate['proposal_version']) && !empty($gate['decided_by']);
    }

    private static function returnedProposal(ProjectTask $task, ProjectTaskAutomation $record, array $input): ?array
    {
        if (!array_key_exists('returned_proposal', $input)) {
            // Editing the assignment must never move an existing follow-up to a newer rejection.
            return $record->follow_up['returned_proposal'] ?? null;
        }
        $ref = $input['returned_proposal'];
        $gate = $task->delivery_gates['solution'] ?? [];
        if (!self::canLinkReturn($record, $gate) || !is_array($ref) || count($ref) !== 2
            || ($ref['proposal_id'] ?? null) !== $gate['proposal_id'] || ($ref['gate_revision'] ?? null) !== $gate['revision']) {
            throw new ApiException('退回的方案或跟进已变化，请重新读取后再安排跟进');
        }
        return ['proposal_id' => $gate['proposal_id'], 'gate_revision' => $gate['revision'],
            'proposal_version' => $gate['proposal_version']];
    }

    public static function permissions(ProjectTaskAutomation $record, int $userId, bool $manager, bool $member): array
    {
        return [
            'set_follow_up' => $member && $manager && !TaskAutomation::executionOnly() && (!TaskAutomation::isAgent()
                || (!$record->paused && (!$record->follow_up || $record->follow_up['actor_type'] === 'agent'))),
            'resolve_follow_up' => $member && !TaskAutomation::isAgent() && $record->follow_up
                && ($manager || $record->follow_up_owner_id === $userId),
        ];
    }

    public static function change(ProjectTask $task, int $userId, int $revision, int $version, array $input): array
    {
        return AbstractModel::transaction(function () use ($task, $userId, $revision, $version, $input) {
            $task = ProjectTask::whereId($task->id)->lockForUpdate()->firstOrFail();
            $record = TaskAutomation::current($task, $revision);
            $role = $task->useridInTheProject($userId);
            if (!$role || !TaskReview::visibleTo($task, $userId)) {
                throw new ApiException('无任务权限');
            }
            if ($task->complete_at || $task->archived_at || $task->project?->archived_at) {
                throw new ApiException('任务已结束或已归档，无法修改跟进');
            }
            TaskAutomation::assertWritable($task);
            if ($version !== $record->follow_up_version) {
                throw new ApiException('跟进已更新，请刷新后重试');
            }
            $manager = $role === 2 || $task->useridInTheTask($userId) === 2;
            $permissions = self::permissions($record, $userId, $manager, true);
            $action = $input['action'] ?? null;
            $previous = self::describe($record, $task);
            $audit = ['version' => $version + 1, 'head_sha' => $record->head_sha, 'pull_number' => $record->pull_number];
            if ($action === 'set') {
                if (!$permissions['set_follow_up']) {
                    throw new ApiException($manager ? '人工跟进需要负责人登录后修改' : '仅限项目或任务负责人操作');
                }
                if (array_diff(array_keys($input), ['action', 'owner_id', 'review_at', 'reason', 'next_action', 'resume_when', 'returned_proposal'])) {
                    throw new ApiException('跟进包含不支持的字段');
                }
                $source = self::returnedProposal($task, $record, $input);
                $owner = $input['owner_id'] ?? null;
                if (!is_int($owner) || $owner < 1 || !$task->useridInTheProject($owner) || !TaskReview::visibleTo($task, $owner)) {
                    throw new ApiException('请选择可查看该任务的项目成员');
                }
                $record->follow_up_due_at = self::reviewTime($input['review_at'] ?? null);
                $record->follow_up_started_at ??= now();
                $record->follow_up_owner_id = $owner;
                $followUp = [
                    'task_revision' => (int) $record->revision,
                    'reason' => self::text($input['reason'] ?? null),
                    'next_action' => self::text($input['next_action'] ?? null),
                    'resume_when' => self::text($input['resume_when'] ?? null),
                    'actor_type' => TaskAutomation::isAgent() ? 'agent' : 'human',
                    'actor_id' => $userId,
                ];
                if ($source) {
                    $followUp['returned_proposal'] = $source;
                }
                $record->follow_up = $followUp;
                $event = 'followup.set';
                $audit['follow_up'] = self::describe($record, $task);
            } elseif ($action === 'resolve') {
                TaskAutomation::requireHuman();
                if (!$permissions['resolve_follow_up']) {
                    throw new ApiException('仅限跟进人或负责人处理当前跟进');
                }
                if (array_diff(array_keys($input), ['action', 'result'])) {
                    throw new ApiException('跟进包含不支持的字段');
                }
                $audit['result'] = self::text($input['result'] ?? null);
                $audit['previous'] = $previous;
                $record->follow_up = null;
                $record->follow_up_owner_id = null;
                $record->follow_up_due_at = null;
                $record->follow_up_started_at = null;
                $event = 'followup.resolved';
            } else {
                throw new ApiException('跟进操作无效');
            }
            $record->follow_up_version = $version + 1;
            $record->save();
            TaskAutomation::event($task, $event, $audit);
            return ['version' => $record->follow_up_version, 'follow_up' => self::describe($record, $task)];
        });
    }

    private static function text($value): string
    {
        if (!is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > 500) {
            throw new ApiException('请填写跟进内容，每项最多 500 字');
        }
        return trim($value);
    }

    private static function reviewTime($value): Carbon
    {
        if (is_string($value) && preg_match('/^([1-9]\d{3})-(\d{2})-(\d{2})T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?(?:Z|[+-](?:(?:0\d|1[0-3]):[0-5]\d|14:00))$/D', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $time = Carbon::parse($value)->setTimezone(config('app.timezone'))->startOfSecond();
            if ($time->isFuture() && $time->year <= 9999) {
                return $time;
            }
        }
        throw new ApiException('复查时间需要晚于当前时间并包含时区');
    }
}
