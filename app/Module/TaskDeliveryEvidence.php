<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\AbstractModel;
use App\Models\ProjectDeliveryEvidence;
use App\Models\ProjectFlowItem;
use App\Models\ProjectTask;
use App\Models\ProjectTaskAutomation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
        $syncFailed = $record->head_sha && DB::table('project_evidence_syncs')
            ->where('task_id', $record->task_id)->whereNotNull('last_error')->exists();
        $evidence = $missing = [];
        foreach (['pr', 'ci', 'tester', 'deployment'] as $kind) {
            $required = !empty($record->policy['require_' . $kind]);
            $item = $latest->get($kind);
            if (!$required && !$item) {
                continue;
            }
            $status = $item?->status ?? 'missing';
            if ($syncFailed && in_array($kind, ['pr', 'ci'], true)) {
                $status = 'unverified';
            }
            if ($kind === 'deployment' && $item) {
                $task ??= ProjectTask::find($record->task_id);
                $gate = $task?->delivery_gates['deployment'] ?? [];
                if (($gate['status'] ?? null) !== 'approved' || (int) ($item->details['gate_revision'] ?? 0) !== (int) $gate['revision']) {
                    $status = 'outdated';
                }
            }
            $evidence[$kind] = ['required' => $required, 'status' => $status, 'source' => $item?->source,
                'url' => $item?->url, 'received_at' => $item?->created_at?->toISOString()];
            if ($required && $status !== 'passed') {
                $missing[] = $kind;
            }
        }
        return ['evidence' => $evidence, 'missing' => $missing];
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
        $task = ProjectTask::findOrFail((int) ($payload['task_id'] ?? 0));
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
            if ($kind === 'tester' && !empty($record->policy['require_tester'])
                && (($details['suite'] ?? '') !== ($record->policy['tester_suite'] ?? '')
                    || !is_array($details['case_ids'] ?? null)
                    || array_diff($record->policy['tester_case_ids'] ?? [], $details['case_ids'])
                    || ($details['suite_revision'] ?? '') !== ($record->policy['tester_suite_revision'] ?? '')
                    || empty($record->policy['tester_suite_revision']))) {
                throw new ApiException('测试证据未覆盖约定的套件和用例');
            }
            if ($kind === 'tester' && ($payload['status'] ?? '') === 'passed'
                && (empty($details['run_id']) || (int) ($details['passed'] ?? 0) < 1 || (int) ($details['failed'] ?? -1) !== 0 || (int) ($details['skipped'] ?? -1) !== 0)) {
                throw new ApiException('测试批次未满足全部通过条件');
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

    public static function github(ProjectTask $task): array
    {
        $record = TaskAutomation::current($task);
        if (!$record->repository || !$record->pull_number || !$record->head_sha) {
            throw new ApiException('请先关联仓库、PR 和目标提交');
        }
        $client = Http::acceptJson()->withHeaders(['X-GitHub-Api-Version' => '2022-11-28'])->timeout(15);
        if ($token = config('dootask.project_automation.github_token')) {
            $client = $client->withToken($token);
        }
        $base = 'https://api.github.com/repos/' . $record->repository;
        $pr = $client->get($base . '/pulls/' . (int) $record->pull_number);
        if (!$pr->successful() || $pr->json('base.repo.full_name') !== $record->repository) {
            throw new ApiException('GitHub 证据读取失败或 PR 版本不匹配');
        }
        if ($pr->json('head.sha') !== $record->head_sha) {
            $record = TaskAutomation::target($task, (int) $record->revision, (string) $pr->json('head.sha'), (int) $record->pull_number);
        }
        $checks = $client->get($base . '/commits/' . $record->head_sha . '/check-runs', ['per_page' => 100, 'filter' => 'latest']);
        $statuses = $client->get($base . '/commits/' . $record->head_sha . '/status', ['per_page' => 100]);
        if (!$pr->successful() || !$checks->successful() || !$statuses->successful()
            || $pr->json('head.sha') !== $record->head_sha || $pr->json('base.repo.full_name') !== $record->repository) {
            throw new ApiException('GitHub 证据读取失败或 PR 版本不匹配');
        }
        $checkList = $checks->json('check_runs', []);
        $statusList = $statuses->json('statuses', []);
        if (!is_array($checkList) || !is_array($statusList)) {
            throw new ApiException('GitHub 证据格式无效');
        }
        $hasChecks = count($checkList) + count($statusList) > 0;
        $passed = $hasChecks && (int) $checks->json('total_count') <= 100 && (int) $statuses->json('total_count') <= 100
            && collect($checkList)->every(fn ($check) => $check['status'] === 'completed' && $check['conclusion'] === 'success')
            && (!$statusList || $statuses->json('state') === 'success');
        $url = 'https://github.com/' . $record->repository . '/pull/' . $record->pull_number;
        $common = ['repository' => $record->repository, 'head_sha' => $record->head_sha, 'revision' => (int) $record->revision,
            'project_id' => (int) $task->project_id, 'task_id' => (int) $task->id,
            'url' => $url, 'details' => ['pull_number' => (int) $record->pull_number,
                'snapshot_digest' => hash('sha256', json_encode([$pr->json('updated_at'), $pr->json('merged'), $checkList, $statusList]))]];
        // Fetch outside the transaction, then enforce the original revision for each result.
        return AbstractModel::transaction(function () use ($task, $common, $pr, $passed, $checkList, $statusList) {
            $result = [];
            $observation = (string) Str::uuid();
            foreach (['pr' => (bool) $pr->json('merged'), 'ci' => $passed] as $kind => $ok) {
                $failed = $kind === 'ci' && (collect($checkList)->contains(fn ($check) => in_array($check['conclusion'] ?? '', ['failure', 'timed_out', 'cancelled', 'action_required'], true)) || collect($statusList)->contains(fn ($status) => in_array($status['state'] ?? '', ['failure', 'error'], true)));
                $payload = $common + ['kind' => $kind, 'status' => $ok ? 'passed' : ($failed ? 'failed' : 'pending')];
                $payload['details']['check_count'] = count($checkList) + count($statusList);
                $result[$kind] = self::record($task, 'github', $payload, 'github:' . $observation . ':' . $kind, false);
            }
            DB::table('project_evidence_syncs')->where('task_id', $task->id)->update(['last_error' => null]);
            $record = TaskAutomation::current($task);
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
                $task = ProjectTask::find($record->task_id);
                if ($task && !$task->complete_at && !$task->archived_at && !$task->project?->archived_at && $record->pull_number && $record->head_sha) {
                    ProjectAutomationReconciler::enqueue((int) $task->id);
                    $results[] = $task->id;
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
