<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\AbstractModel;
use App\Models\ProjectDeliveryEvidence;
use App\Models\ProjectLifecycleEvent;
use App\Models\ProjectFlowItem;
use App\Models\ProjectTask;
use App\Models\ProjectTaskAutomation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TaskDeliveryEvidence
{
    public const GITHUB_FAILURE = 'GitHub 证据核验失败，请检查集成配置并重新同步';

    /** Evaluate exactly the latest observation per kind, independently of the history page. */
    public static function assessment(ProjectTaskAutomation $record, ?ProjectTask $task = null): array
    {
        $latest = collect();
        if ($record->head_sha) {
            $ids = ProjectDeliveryEvidence::whereTaskId($record->task_id)->where('task_revision', $record->revision)
                ->where('head_sha', $record->head_sha)->selectRaw('MAX(id)')->groupBy('kind');
            $latest = ProjectDeliveryEvidence::whereIn('id', $ids)->get()->keyBy('kind');
        }
        $task ??= ProjectTask::find($record->task_id);
        $github = ProjectAutomationReconciler::describe($record, $task && !$task->complete_at && !$task->archived_at && !$task->project?->archived_at);
        $evidence = $missing = [];
        foreach (['pr', 'ci', 'tester', 'deployment'] as $kind) {
            $required = !empty($record->policy['require_' . $kind]);
            $item = $latest->get($kind);
            if (!$required && !$item) {
                continue;
            }
            $status = $item?->status ?? 'missing';
            $held = !empty($github['hold']) && in_array($kind, ['pr', 'ci'], true);
            if ($held) {
                $status = $github['hold'];
            }
            if ($kind === 'deployment' && $item) {
                $gate = $task?->delivery_gates['deployment'] ?? [];
                if (($gate['status'] ?? null) !== 'approved' || (int) ($item->details['gate_revision'] ?? 0) !== (int) $gate['revision']) {
                    $status = 'outdated';
                }
            }
            $evidence[$kind] = ['required' => $required, 'status' => $status, 'source' => $item?->source,
                'url' => $item?->url, 'received_at' => $item?->created_at?->toISOString(),
                'facts' => $item && !$held && $status !== 'outdated' ? self::facts($item) : null];
            if ($required && $status !== 'passed') {
                $missing[] = $kind;
            }
        }
        return ['evidence' => $evidence, 'missing' => $missing, 'github_sync' => $github,
            'tester_required' => empty($record->policy['require_tester']) ? null : [
                'suite' => $record->policy['tester_suite'], 'suite_revision' => $record->policy['tester_suite_revision'],
                'case_ids' => $record->policy['tester_case_ids'],
            ]];
    }

    private static function facts(ProjectDeliveryEvidence $item): ?array
    {
        $keys = match ($item->kind) {
            'ci' => ['check_count', 'passed', 'failed', 'pending', 'required_count', 'missing_count'],
            'tester' => ['run_id', 'suite', 'suite_revision', 'passed', 'failed', 'skipped', 'flaky', 'occurred_at'],
            'deployment' => ['environment', 'deployment_id', 'gate_revision', 'healthy_seconds', 'occurred_at'],
            default => [],
        };
        $facts = [];
        foreach ($keys as $key) {
            $value = $item->details[$key] ?? null;
            if ((is_int($value) && $value >= 0) || (in_array($key, ['run_id', 'suite', 'suite_revision', 'environment', 'deployment_id'], true)
                && is_string($value) && mb_strlen($value) <= 200)) {
                $facts[$key] = $value;
            }
        }
        if ($item->kind === 'tester' && is_array($item->details['missing_case_ids'] ?? null)) {
            $facts['missing_count'] = count($item->details['missing_case_ids']);
        }
        $names = match ($item->kind) {
            'ci' => 'missing_checks', 'tester' => 'missing_case_ids', default => null,
        };
        if ($names && !empty($facts['missing_count']) && is_array($item->details[$names] ?? null)) {
            $facts[$names] = array_values(array_filter(array_slice($item->details[$names], 0, 3),
                fn ($name) => is_string($name) && strlen($name) <= 400));
        }
        return $facts ?: null;
    }

    public static function receive(Request $request): array
    {
        $source = (string) $request->header('X-YY-Source');
        if (!in_array($source, ['tester', 'deployer'], true)) {
            throw new ApiException('集成来源无效');
        }
        $secret = (string) config("dootask.project_automation.{$source}_secret", '');
        $timestamp = (string) $request->header('X-YY-Timestamp');
        $expected = hash_hmac('sha256', $timestamp . "\n" . $request->getContent(), $secret);
        if (!$secret || !ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300
            || !hash_equals($expected, (string) $request->header('X-YY-Signature'))) {
            throw new ApiException('集成签名无效或已过期');
        }
        $payload = $request->json()->all();
        $eventId = (string) $request->header('X-YY-Event-ID');
        if (!preg_match('/^[A-Za-z0-9_.:-]{8,120}$/D', $eventId)) {
            throw new ApiException('请提供有效的事件幂等键');
        }
        foreach (['task_id', 'project_id', 'revision'] as $field) {
            if (!is_int($payload[$field] ?? null) || $payload[$field] < 1) {
                throw new ApiException('交付证据的来源、仓库或提交版本不匹配');
            }
        }
        $task = ProjectTask::findOrFail($payload['task_id']);
        return self::record($task, $source, $payload, $source . ':' . $eventId);
    }

    public static function record(ProjectTask $task, string $source, array $payload, string $key, bool $reconcile = true): array
    {
        return AbstractModel::transaction(function () use ($task, $source, $payload, $key, $reconcile) {
            $task = ProjectTask::whereId($task->id)->lockForUpdate()->firstOrFail();
            if ($event = TaskAutomation::duplicate($task, $key, $payload)) {
                return ['event_id' => $event->id, 'duplicate' => true];
            }
            $record = TaskAutomation::current($task, (int) ($payload['revision'] ?? 0));
            if ($task->complete_at || $task->archived_at || $task->project?->archived_at || $record->paused) {
                throw new ApiException('任务已结束、已归档或自动化已暂停');
            }
            $kind = $payload['kind'] ?? '';
            if (!in_array($kind, ['pr', 'ci', 'tester', 'deployment'], true)
                || (int) ($payload['task_id'] ?? 0) !== (int) $task->id
                || (int) ($payload['project_id'] ?? 0) !== (int) $task->project_id
                || !in_array($payload['status'] ?? '', ['passed', 'failed', 'pending'], true)
                || (['pr' => 'github', 'ci' => 'github', 'tester' => 'tester', 'deployment' => 'deployer'][$kind] ?? '') !== $source
                || ($payload['repository'] ?? '') !== $record->repository || !$record->head_sha || ($payload['head_sha'] ?? '') !== $record->head_sha) {
                throw new ApiException('交付证据的来源、仓库或提交版本不匹配');
            }
            $url = $payload['url'] ?? '';
            if (!is_string($url) || strlen($url) > 2000 || !filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https'
                || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null) {
                throw new ApiException('请提供有效的 HTTPS 证据链接');
            }
            $details = $payload['details'] ?? [];
            if (!is_array($details) || strlen(json_encode($details)) > 8000) {
                throw new ApiException('交付证据详情格式无效');
            }
            if ($source !== 'github') {
                $occurred = $details['occurred_at'] ?? 0;
                if (!is_int($occurred) || $occurred > time() + 300 || $occurred < 1) {
                    throw new ApiException('请提供证据产生时间');
                }
                $latest = ProjectDeliveryEvidence::whereTaskId($task->id)->where('task_revision', $record->revision)->where('kind', $kind)->orderByDesc('id')->first();
                if ($latest && $occurred <= (int) ($latest->details['occurred_at'] ?? 0)) {
                    throw new ApiException('交付证据事件已过期');
                }
            }
            if ($kind === 'tester') {
                self::checkTester($record, $payload['status'], $details);
            }
            if ($kind === 'deployment') {
                $gate = $task->delivery_gates['deployment'] ?? null;
                if (!$gate || $gate['status'] !== 'approved' || (int) ($details['gate_revision'] ?? 0) !== (int) $gate['revision']
                    || empty($details['deployment_id']) || ($details['environment'] ?? '') !== ($record->policy['deployment_environment'] ?? 'production')
                    || ($payload['status'] === 'passed' && ((int) ($details['healthy_seconds'] ?? 0) < (int) config('dootask.project_automation.observation_seconds', 600)))) {
                    throw new ApiException('部署授权或健康观察证据不完整');
                }
            }
            ProjectDeliveryEvidence::createInstance([
                'task_id' => $task->id, 'project_id' => $task->project_id, 'task_revision' => $record->revision,
                'source' => $source, 'kind' => $kind, 'head_sha' => $record->head_sha,
                'status' => $payload['status'], 'url' => $url, 'details' => $details,
            ])->save();
            TaskDeliveryGate::syncIndex($task);
            $event = TaskAutomation::event($task, 'evidence.received', $payload, $key, $source);
            if ($reconcile) {
                self::reconcile($task);
            }
            return ['event_id' => $event->id, 'duplicate' => false];
        });
    }

    private static function checkTester(ProjectTaskAutomation $record, string $status, array $details): void
    {
        $policy = $record->policy;
        $cases = $details['case_ids'] ?? null;
        $missing = $details['missing_case_ids'] ?? [];
        if (!is_array($cases) || !array_is_list($cases) || !is_array($missing) || !array_is_list($missing)
            || (!$cases && !$missing) || ($missing && $status !== 'failed')) {
            throw new ApiException('测试证据未覆盖约定的套件和用例');
        }
        $all = array_merge($cases, $missing);
        if (array_filter($all, fn ($id) => !is_string($id) || trim($id) === '' || mb_strlen($id) > 100)
            || count(array_unique($all)) !== count($all)) {
            throw new ApiException('测试证据未覆盖约定的套件和用例');
        }
        foreach (['suite', 'suite_revision', 'run_id'] as $key) {
            if (!is_string($details[$key] ?? null) || trim($details[$key]) === '' || mb_strlen($details[$key]) > 200) {
                throw new ApiException('交付证据详情格式无效');
            }
        }
        if (!empty($policy['require_tester']) && ($details['suite'] !== $policy['tester_suite']
            || $details['suite_revision'] !== $policy['tester_suite_revision'] || array_diff($policy['tester_case_ids'], $all)
            || array_diff($missing, $policy['tester_case_ids']))) {
            throw new ApiException('测试证据未覆盖约定的套件和用例');
        }
        if (array_key_exists('started_at', $details)) {
            $revision = ProjectLifecycleEvent::whereTaskId($record->task_id)->where('task_revision', $record->revision)
                ->orderBy('id')->first();
            if (!is_int($details['started_at']) || $details['started_at'] < 1 || $details['started_at'] > $details['occurred_at']
                || ($revision?->created_at && $details['started_at'] < $revision->created_at->getTimestamp())) {
                throw new ApiException('交付证据事件已过期');
            }
        }
        $details += ['flaky' => 0];
        foreach (['passed', 'failed', 'skipped', 'flaky'] as $key) {
            if (!is_int($details[$key] ?? null) || $details[$key] < 0 || $details[$key] > 2147483647) {
                throw new ApiException('测试批次未满足全部通过条件');
            }
        }
        if ($status === 'passed' && ($details['passed'] < count($cases) || $details['failed'] || $details['skipped'] || $details['flaky'])) {
            throw new ApiException('测试批次未满足全部通过条件');
        }
    }

    public static function github(ProjectTask $task, ?object $job = null): array
    {
        $record = TaskAutomation::current($task);
        if (!$record->repository || !$record->pull_number || !$record->head_sha) {
            throw new ApiException('请先关联仓库、PR 和目标提交');
        }
        $snapshot = GitHubEvidence::snapshot($record);
        // No database locks during HTTP. Guard both the head update and evidence publication.
        return AbstractModel::transaction(function () use ($task, $record, $snapshot, $job) {
            $task = ProjectTask::whereId($task->id)->lockForUpdate()->firstOrFail();
            if ($job && !ProjectAutomationReconciler::owns($job)) {
                return [];
            }
            $record = TaskAutomation::current($task, (int) $record->revision);
            if ($snapshot['head_sha'] !== $record->head_sha) {
                $record = TaskAutomation::target($task, (int) $record->revision, $snapshot['head_sha'], (int) $record->pull_number);
                $task->refresh();
            }
            $common = ['repository' => $record->repository, 'head_sha' => $record->head_sha, 'revision' => (int) $record->revision,
                'project_id' => (int) $task->project_id, 'task_id' => (int) $task->id,
                'url' => 'https://github.com/' . $record->repository . '/pull/' . $record->pull_number,
                'details' => $snapshot['details']];
            $result = [];
            $observation = (string) Str::uuid();
            foreach (['pr', 'ci'] as $kind) {
                $payload = $common + ['kind' => $kind, 'status' => $snapshot[$kind]];
                if ($kind === 'ci') {
                    $payload['url'] .= '/checks';
                }
                $result[$kind] = self::record($task, 'github', $payload, 'github:' . $observation . ':' . $kind, false);
            }
            DB::table('project_evidence_syncs')->where('task_id', $task->id)->update([
                'last_error' => null, 'failure_code' => null, 'attempts' => 0, 'requested_at' => null,
                'last_attempt_at' => now(), 'updated_at' => now(),
            ] + ($job ? ['next_at' => now()->addMinutes(ProjectAutomationReconciler::INTERVAL_MINUTES)] : []));
            if ($record->waiting_source === 'github' || ($record->waiting_source === null
                && $record->waiting_reason === self::GITHUB_FAILURE)) {
                $record->waiting_source = null;
                $record->waiting_reason = null;
                $record->next_review_at = null;
                $record->save();
            }
            self::reconcile($task);
            TaskDeliveryGate::syncIndex($task->refresh());
            return $result;
        });
    }

    public static function githubWebhook(Request $request): array
    {
        $secret = (string) config('dootask.project_automation.github_secret', '');
        if (!$secret || !hash_equals('sha256=' . hash_hmac('sha256', $request->getContent(), $secret), (string) $request->header('X-Hub-Signature-256'))) {
            throw new ApiException('集成签名无效或已过期');
        }
        $event = $request->header('X-GitHub-Event');
        if (!in_array($event, ['pull_request', 'check_run', 'check_suite', 'status'], true)) {
            return ['ignored' => true];
        }
        $repo = $request->json('repository.full_name');
        if (!is_string($repo) || !preg_match('~^[A-Za-z0-9][A-Za-z0-9-]{0,38}/[A-Za-z0-9_][A-Za-z0-9_.-]{0,99}$~D', $repo)) {
            throw new ApiException('生成配置中的仓库或项目类型无效');
        }
        $query = \App\Models\ProjectTaskAutomation::where('repository', $repo)->where('paused', false);
        if ($event === 'pull_request') {
            $query->where('pull_number', (int) $request->json('number'));
        } else {
            $sha = $event === 'status' ? $request->json('sha') : $request->json($event . '.head_sha');
            if (!is_string($sha) || !preg_match('/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/D', $sha)) {
                throw new ApiException('请提供有效的目标提交和 PR');
            }
            $query->where('head_sha', $sha);
        }
        $results = [];
        // Re-read GitHub instead of trusting event arrival order or a single successful check.
        $query->chunkById(100, function ($records) use (&$results) {
            foreach ($records as $record) {
                if (ProjectAutomationReconciler::enqueue((int) $record->task_id, (int) $record->revision, true)) {
                    $results[] = $record->task_id;
                }
            }
        });
        return $results;
    }

    public static function reconcile(ProjectTask $task): void
    {
        $record = TaskAutomation::current($task);
        $task->refresh();
        if ($record->paused || $task->complete_at || $task->archived_at || TaskAutomation::missingEvidence($record)) {
            return;
        }
        if (isset($task->delivery_gates['solution']) && $task->delivery_gates['solution']['status'] !== 'approved') {
            return;
        }
        $current = ProjectFlowItem::find($task->flow_item_id);
        if (!in_array($current?->workflow_key, ['running', 'review', 'acceptance'], true)) {
            return;
        }
        if ($current->workflow_key !== 'acceptance') {
            $target = ProjectFlowItem::whereProjectId($task->project_id)->where('workflow_key', 'acceptance')->firstOrFail();
            $task->updateTask(['flow_item_id' => $target->id]);
        }
        if (collect($task->delivery_gates ?: [])->contains(fn ($gate) => $gate['status'] !== 'approved')) {
            return;
        }
        if (!$task->hasOwner() || ProjectTask::whereParentId($task->id)->whereNull('complete_at')->exists()) {
            return;
        }
        $target = ProjectFlowItem::whereProjectId($task->project_id)->where('workflow_key', 'completed')->firstOrFail();
        $task->updateTask(['flow_item_id' => $target->id]);
    }
}
