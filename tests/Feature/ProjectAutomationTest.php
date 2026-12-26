<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Http\Controllers\Api\ProjectAutomationController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\TaskAutomationController;
use App\Models\AutomationToken;
use App\Models\Project;
use App\Models\ProjectAgentRun;
use App\Models\ProjectAutomationAIFailure;
use App\Models\ProjectAutomationVersion;
use App\Models\ProjectColumn;
use App\Models\ProjectDeliveryEvidence;
use App\Models\ProjectFlowItem;
use App\Models\ProjectLifecycleEvent;
use App\Models\ProjectTask;
use App\Models\ProjectTaskDeliveryGate;
use App\Models\ProjectTaskAutomation;
use App\Models\ProjectUser;
use App\Models\User;
use App\Module\ProjectAutomation;
use App\Module\ProjectAutomationReconciler;
use App\Module\ProjectAutomationSchema;
use App\Module\TaskAgentExecution;
use App\Module\TaskAutomation;
use App\Module\TaskDeliveryEvidence;
use App\Module\TaskDeliveryGate;
use App\Services\AutomationTokenService;
use App\Services\RequestContext;
use App\Tasks\DeleteTmpTask;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ProjectDeliveryDatabase;
use Tests\TestCase;

class ProjectAutomationAIStub extends ProjectAutomation
{
    public static array $responses = [];

    protected static function invokeAI(array $messages): array
    {
        return array_shift(self::$responses) ?? \App\Module\Base::retError('stub response missing');
    }
}

class ProjectAutomationTest extends TestCase
{
    use ProjectDeliveryDatabase;

    private function configuration(array $changes = []): array
    {
        return array_replace(['name' => '自动化测试', 'goal' => '验证自动化协作与交付流程', 'description' => '',
            'repository' => 'yeying-community/project', 'mode' => 'continuous', 'columns' => ['研发'],
            'milestones' => ['首轮交付'], 'acceptance' => ['通过静态检查']], $changes);
    }

    private function managed(string $state = 'triage'): ProjectTask
    {
        $version = ProjectAutomationVersion::createInstance(['project_id' => 1, 'base_version' => 0, 'created_by' => 1,
            'status' => 'applied', 'configuration' => $this->configuration(), 'provenance' => ['source' => 'test']]);
        $version->save();
        DB::table('projects')->where('id', 1)->update(['automation_config_id' => $version->id]);
        DB::table('project_flow_items')->delete();
        $ids = array_combine(array_keys(ProjectAutomationSchema::STATES), range(10, 17));
        foreach (ProjectAutomationSchema::workflow($ids) as $node) {
            $node['turns'] = json_encode($node['turns']);
            $node['userids'] = json_encode($node['userids']);
            DB::table('project_flow_items')->insert($node + ['project_id' => 1, 'flow_id' => 1]);
        }
        $this->setState($state);
        $task = ProjectTask::findOrFail(1);
        TaskAutomation::initialize($task);
        return $task->fresh();
    }

    private function setState(string $state): void
    {
        $node = ProjectFlowItem::where('workflow_key', $state)->firstOrFail();
        DB::table('project_tasks')->where('id', 1)->update(['flow_item_id' => $node->id,
            'flow_item_name' => ProjectTask::formatFlowItemName($node), 'complete_at' => $node->status === 'end' ? now() : null]);
    }

    private function agent(): AutomationToken
    {
        $token = AutomationToken::fillInstance(['id' => 5, 'userid' => 2, 'project_ids' => [1]]);
        request()->attributes->set('automation_token', $token);
        return $token;
    }

    private function evidence(string $kind = 'tester', array $changes = []): array
    {
        $record = TaskAutomation::current(ProjectTask::findOrFail(1));
        return array_replace(['project_id' => 1, 'task_id' => 1, 'revision' => (int) $record->revision,
            'kind' => $kind, 'repository' => $record->repository, 'head_sha' => $record->head_sha,
            'status' => 'passed', 'url' => 'https://tester.example/runs/1',
            'details' => ['occurred_at' => time(), 'run_id' => 'run-1', 'suite' => 'project',
                'suite_revision' => 'suite-v1', 'case_ids' => ['PJ-AUTO-001'], 'passed' => 1, 'failed' => 0, 'skipped' => 0]], $changes);
    }

    private function withTarget(): ProjectTask
    {
        $task = $this->managed('running');
        TaskAutomation::target($task, 1, str_repeat('a', 40), 21);
        return $task->fresh();
    }

    private function fakeGitHub(bool $merged = true, string $conclusion = 'success', ?string $sha = null): void
    {
        // Factory::fake appends URL callbacks. Replace the facade root so each
        // snapshot represents the current GitHub response in this test.
        $http = new \Illuminate\Http\Client\Factory;
        $http->preventStrayRequests();
        $http->fake([
            'api.github.com/repos/*/pulls/*' => Http::response(['number' => 21, 'state' => $merged ? 'closed' : 'open', 'merged' => $merged, 'base' => ['repo' => ['full_name' => 'yeying-community/project']],
                'head' => ['sha' => $sha ?: str_repeat('a', 40)], 'updated_at' => '2026-12-17T12:00:00Z']),
            'api.github.com/repos/*/commits/*/check-runs*' => Http::response(['total_count' => 1, 'check_runs' => [['head_sha' => $sha ?: str_repeat('a', 40),
                'app' => ['slug' => 'github-actions'], 'name' => 'phpunit', 'status' => 'completed', 'conclusion' => $conclusion]]]),
            'api.github.com/repos/*/commits/*/status*' => Http::response(['sha' => $sha ?: str_repeat('a', 40), 'total_count' => 0, 'statuses' => [], 'state' => 'pending']),
        ]);
        Http::swap($http);
    }

    private function rejected(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail('The request should have been rejected');
        } catch (ApiException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    public function test_initialization_uses_default_risk_and_needs_acceptance(): void
    {
        $task = $this->managed();
        $record = TaskAutomation::current($task);
        $this->assertSame('medium', $record->risk_level);
        $this->assertTrue($record->policy['require_pr']);
        $this->assertFalse($record->policy['require_tester']);
        $this->assertSame('pending', $task->delivery_gates['acceptance']['status']);
    }

    public function test_agent_execution_token_can_read_context_and_claim_or_report_runs(): void
    {
        $token = AutomationToken::fillInstance([
            'id' => 5,
            'userid' => 2,
            'project_ids' => [1],
            'scopes' => [AutomationToken::SCOPE_AGENT_EXECUTION],
        ]);

        foreach ([
            Request::create('/api/project/task/one', 'GET', ['task_id' => 1]),
            Request::create('/api/project/execution/one', 'GET', ['task_id' => 1]),
            Request::create('/api/project/execution/claim', 'POST', ['task_id' => 1]),
            Request::create('/api/project/execution/report', 'POST', ['task_id' => 1]),
            Request::create('/api/project/execution/observe', 'POST', ['task_id' => 1]),
        ] as $request) {
            AutomationTokenService::authorizeStandardRequest($token, $request);
        }

        DB::table('project_tasks')->where('id', 1)->update(['dialog_id' => 22]);
        AutomationTokenService::authorizeStandardRequest($token,
            Request::create('/api/dialog/msg/list', 'GET', ['dialog_id' => 22, 'task_id' => 1]));
        $this->rejected(
            fn () => AutomationTokenService::authorizeStandardRequest($token,
                Request::create('/api/dialog/msg/list', 'GET', ['dialog_id' => 23, 'task_id' => 1])),
            '访问令牌无权调用此接口',
        );

        $this->assertTrue(true);
    }

    public function test_agent_execution_scope_cannot_be_combined_with_file_cabinet(): void
    {
        $this->assertTrue(AutomationToken::scopesAreValid([AutomationToken::SCOPE_AGENT_EXECUTION]));
        $this->assertFalse(AutomationToken::scopesAreValid([
            AutomationToken::SCOPE_AGENT_EXECUTION,
            AutomationToken::SCOPE_FILE_CABINET,
        ]));
    }

    public function test_project_skill_signature_fixture_is_accepted_by_the_real_execution_api_route(): void
    {
        $this->managed('running');
        Schema::create('users', function ($table): void {
            $table->unsignedBigInteger('userid')->primary();
            $table->timestamp('disable_at')->nullable();
        });
        DB::table('users')->insert(['userid' => 2]);
        Schema::create('automation_tokens', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('userid');
            $table->string('access_key', 64)->unique();
            $table->char('secret_hash', 64);
            $table->string('name', 100);
            $table->json('scopes');
            $table->json('project_ids');
            $table->timestamp('expires_at');
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 64)->nullable();
            $table->string('status', 16)->default('active');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
        Schema::create('automation_token_nonces', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('token_id');
            $table->char('nonce_hash', 64);
            $table->timestamp('expires_at');
            $table->timestamp('created_at');
            $table->unique(['token_id', 'nonce_hash'], 'automation_token_nonce_unique');
        });
        DB::table('automation_tokens')->insert([
            'id' => 5,
            'userid' => 2,
            'access_key' => 'python-skill-contract-ak',
            'secret_hash' => 'd1c97cdf2bdaa9369bbed27a4e0718f68674f2eca21cbddf653cfb80fc42531f',
            'name' => 'isolated signature fixture',
            'scopes' => json_encode([AutomationToken::SCOPE_AGENT_EXECUTION]),
            'project_ids' => json_encode([1]),
            'expires_at' => '2026-12-19 00:00:00',
            'status' => AutomationToken::STATUS_ACTIVE,
            'created_at' => '2026-12-18 00:00:00',
            'updated_at' => '2026-12-18 00:00:00',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-18T00:00:00Z'));
        try {
            $headers = [
                'X-YY-AK' => 'python-skill-contract-ak',
                'X-YY-Timestamp' => '2026-12-18T00:00:00Z',
                'X-YY-Nonce' => 'python-skill-execution-one-contract-nonce',
                // Generated by the Marketplace yeying-project Python client's signing contract.
                'X-YY-Signature' => 'fd834aae9d9ba1577e35d603aa6a6f98a66368d71628ac49b8666299097b6bf1',
            ];
            $response = $this->get('/api/project/execution/one?task_id=1', $headers);
            $response->assertOk()
                ->assertJsonPath('ret', 1)
                ->assertJsonPath('data.automation.task_id', 1);

            $this->assertDatabaseHas('automation_token_nonces', [
                'token_id' => 5,
                'nonce_hash' => hash('sha256', 'python-skill-execution-one-contract-nonce'),
            ]);

            $replay = $this->get('/api/project/execution/one?task_id=1', $headers);
            $replay->assertOk()->assertJsonPath('ret', 0);
            $this->assertDatabaseHas('automation_token_audits', [
                'token_id' => 5,
                'action' => 'auth.verify',
                'result' => 'replayed_nonce',
            ]);

            $tamperedHeaders = array_replace($headers, ['X-YY-Nonce' => 'different-contract-nonce']);
            $tampered = $this->get('/api/project/execution/one?task_id=2', $tamperedHeaders);
            $tampered->assertOk()->assertJsonPath('ret', 0);
            $this->assertDatabaseHas('automation_token_audits', [
                'token_id' => 5,
                'action' => 'auth.verify',
                'result' => 'invalid_signature',
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_agent_execution_token_cannot_modify_tasks_or_start_runs(): void
    {
        $token = AutomationToken::fillInstance([
            'id' => 5,
            'userid' => 2,
            'project_ids' => [1],
            'scopes' => [AutomationToken::SCOPE_AGENT_EXECUTION],
        ]);

        foreach ([
            Request::create('/api/project/task/update', 'POST', ['task_id' => 1]),
            Request::create('/api/project/execution/request', 'POST', ['task_id' => 1]),
            Request::create('/api/project/execution/transition', 'POST', ['task_id' => 1]),
            Request::create('/api/project/execution/followup', 'POST', ['task_id' => 1]),
            Request::create('/api/dialog/msg/sendtext', 'POST', ['dialog_id' => 1]),
            Request::create('/api/file/lists', 'GET'),
            Request::create('/api/project/execution/claim', 'GET', ['task_id' => 1]),
        ] as $request) {
            $this->rejected(
                fn () => AutomationTokenService::authorizeStandardRequest($token, $request),
                '访问令牌无权调用此接口',
            );
        }
    }

    public function test_agent_cannot_approve_cancel_reopen_or_lower_risk(): void
    {
        $task = $this->managed('running');
        $this->agent();
        $this->rejected(fn () => TaskDeliveryGate::decide($task, 1, 'acceptance', 1, 'approved', '自己审批'), '实际审核人');
        $this->rejected(fn () => TaskAutomation::transition($task, 1, 'cancelled', '取消', 'cancel-event-1'), '实际审核人');
        $this->rejected(fn () => TaskAutomation::plan($task, ['risk_level' => 'low', 'reason' => '降级'], 1), '实际审核人');
        $this->setState('completed');
        $this->rejected(fn () => TaskAutomation::transition($task->fresh(), 1, 'triage', '重开', 'reopen-event-1'), '实际审核人');
    }

    public function test_reopening_a_migrated_finished_task_establishes_current_automation(): void
    {
        DB::table('project_tasks')->where('id', 1)->update(['flow_item_id' => 3,
            'flow_item_name' => 'end|已完成|', 'complete_at' => now()]);
        $version = ProjectAutomation::propose(Project::findOrFail(1), $this->configuration(), [], 1, 0);
        ProjectAutomation::decide(Project::findOrFail(1), $version->id, 1, true, '确认旧项目迁移',
            [1 => 'triage', 2 => 'acceptance', 3 => 'completed']);
        $this->assertNull(ProjectTaskAutomation::whereTaskId(1)->first());
        $triage = ProjectFlowItem::where('workflow_key', 'triage')->firstOrFail();
        $this->agent();
        $this->rejected(fn () => ProjectTask::findOrFail(1)->updateTask(['flow_item_id' => $triage->id]), '实际审核人');
        request()->attributes->remove('automation_token');

        ProjectTask::findOrFail(1)->updateTask(['flow_item_id' => $triage->id]);

        $task = ProjectTask::findOrFail(1);
        $record = TaskAutomation::current($task);
        $this->assertNull($task->complete_at);
        $this->assertSame('medium', $record->risk_level);
        $this->assertSame((int) $version->id, $record->policy['config_version']);
        $this->assertSame('pending', $task->delivery_gates['acceptance']['status']);
        $this->assertSame(['pr', 'ci'], TaskAutomation::missingEvidence($record));
    }

    public function test_reopening_a_finished_task_adopts_the_current_project_policy(): void
    {
        $task = $this->managed('completed');
        $record = TaskAutomation::current($task);
        $record->head_sha = str_repeat('a', 40);
        $record->pull_number = 21;
        $record->save();
        $project = Project::findOrFail(1);
        $configuration = $this->configuration(['repository' => 'yeying-community/marketplace', 'acceptance' => ['满足新项目目标']]);
        $version = ProjectAutomation::propose($project, $configuration, [], 1, $project->automation_config_id);
        ProjectAutomation::decide($project, $version->id, 1, true, '确认新的仓库与验收要求');

        $task->updateTask(['flow_item_id' => ProjectFlowItem::where('workflow_key', 'triage')->firstOrFail()->id]);

        $record = TaskAutomation::current($task);
        $this->assertSame('yeying-community/marketplace', $record->repository);
        $this->assertSame($configuration['acceptance'], $record->policy['acceptance']);
        $this->assertSame((int) $version->id, $record->policy['config_version']);
        $this->assertTrue($record->policy['require_pr']);
        $this->assertTrue($record->policy['require_ci']);
        $this->assertNull($record->head_sha);
        $this->assertNull($record->pull_number);
        $this->assertSame(2, (int) $record->revision);
    }

    public function test_project_policy_sync_preserves_task_specific_acceptance_and_verification(): void
    {
        $task = $this->managed('completed');
        $record = TaskAutomation::current($task);
        $policy = $record->policy;
        $policy['acceptance'] = ['负责人为此任务单独确认的验收标准'];
        $policy['require_tester'] = true;
        $policy['tester_suite'] = 'project';
        $policy['tester_suite_revision'] = 'suite-v1';
        $policy['tester_case_ids'] = ['PJ-AUTO-001'];
        $record->policy = $policy;
        $record->save();
        $project = Project::findOrFail(1);
        $version = ProjectAutomation::propose($project, $this->configuration(['acceptance' => ['新项目通用验收条件']]),
            [], 1, $project->automation_config_id);
        ProjectAutomation::decide($project, $version->id, 1, true, '确认更新项目通用验收要求');

        $task->updateTask(['flow_item_id' => ProjectFlowItem::where('workflow_key', 'triage')->firstOrFail()->id]);

        $current = TaskAutomation::current($task)->policy;
        $this->assertSame($policy['acceptance'], $current['acceptance']);
        $this->assertTrue($current['require_tester']);
        $this->assertSame('suite-v1', $current['tester_suite_revision']);
        $this->assertSame(['PJ-AUTO-001'], $current['tester_case_ids']);
        $this->assertSame((int) $version->id, $current['config_version']);
    }

    public function test_reassigning_a_managed_gate_preserves_revision_invalidation(): void
    {
        $task = $this->managed();
        TaskAutomation::plan($task, ['risk_level' => 'high', 'reason' => '需要方案审核'], 1);
        $gate = $task->fresh()->delivery_gates['solution'];
        $gates = TaskDeliveryGate::configure($task, 1, 'solution', 1, $gate['revision']);
        $this->assertTrue($gates['solution']['managed']);
        $configuredRevision = $gates['solution']['revision'];

        TaskAutomation::contentChanged($task->fresh());

        $this->assertSame($configuredRevision + 1, $task->fresh()->delivery_gates['solution']['revision']);
        $this->rejected(fn () => TaskDeliveryGate::decide($task, 1, 'solution', $configuredRevision, 'approved', '旧版本的方案结论'), '关卡已更新');
    }

    public function test_manual_unblock_clears_only_transition_waits_and_preserves_independent_alerts(): void
    {
        $task = $this->managed();
        TaskAutomation::transition($task, 1, 'blocked', '等待环境', 'transition-blocked');
        $this->assertSame('transition', TaskAutomation::current($task)->waiting_source);
        $ready = ProjectFlowItem::where('workflow_key', 'ready')->firstOrFail();
        $task->refresh()->updateTask(['flow_item_id' => $ready->id]);
        $this->assertNull(TaskAutomation::current($task)->next_review_at);
        $this->assertNull(TaskAutomation::current($task)->waiting_reason);
        TaskAutomation::transition($task, 1, 'blocked', '等待环境', 'transition-blocked-second');
        DB::table('project_task_automations')->where('task_id', 1)->update(['waiting_source' => 'run']);
        $task->refresh()->updateTask(['flow_item_id' => $ready->id]);
        $this->assertSame('等待环境', TaskAutomation::current($task)->waiting_reason);
        $this->assertNotNull(TaskAutomation::current($task)->next_review_at);
    }

    public function test_transition_is_idempotent_and_conflicting_reuse_is_rejected(): void
    {
        $task = $this->managed();
        $first = TaskAutomation::transition($task, 1, 'ready', '验收条件已明确', 'transition-1');
        $second = TaskAutomation::transition($task, 1, 'ready', '验收条件已明确', 'transition-1');
        $this->assertSame($first->id, $second->id);
        $this->rejected(fn () => TaskAutomation::transition($task, 1, 'blocked', '验收条件已明确', 'transition-1'), '幂等键已用于');
        $this->assertSame(1, ProjectLifecycleEvent::where('kind', 'task.transition.request')->count());
    }

    public function test_claim_is_exclusive_and_succeeded_is_only_an_execution_report(): void
    {
        $task = $this->managed();
        $run = TaskAgentExecution::request($task, 1);
        $this->assertSame($run->id, TaskAgentExecution::request($task, 1)->id);
        $token = $this->agent();
        $claimId = 'claim-request-1';
        $claim = TaskAgentExecution::claim($task, $run->id, $token, ['client' => 'codex', 'session_id' => 'session-test'], $claimId);
        $this->assertArrayNotHasKey('secret_hash', $claim['run']->toArray());
        $this->assertArrayNotHasKey('claim_request_hash', $claim['run']->toArray());
        $this->assertNotSame($claim['run_secret'], $claim['run']->secret_hash);
        $this->assertNull($claim['run']->identity['model']);
        $recovered = TaskAgentExecution::claim($task, $run->id, $token, ['client' => 'codex'], $claimId);
        $this->assertSame($claim['run_secret'], $recovered['run_secret']);
        $this->rejected(fn () => TaskAgentExecution::claim($task, $run->id, $token, ['client' => 'codex'], 'another-request'), '已领取');
        $result = TaskAgentExecution::report($task, $run->id, $token, $claim['run_secret'], 'succeeded', '实现结束', 'report-event-1');
        $this->assertSame('succeeded', $result->status);
        $this->assertNull($task->fresh()->complete_at);
        $this->assertSame('running', ProjectFlowItem::find($task->fresh()->flow_item_id)->workflow_key);
    }

    public function test_resuming_or_retrying_agent_execution_clears_stale_waiting_details(): void
    {
        $task = $this->managed();
        $token = $this->agent();
        $run = TaskAgentExecution::request($task, 1);
        $claim = TaskAgentExecution::claim($task, $run->id, $token, ['client' => 'codex'], 'claim-waiting-1');

        TaskAgentExecution::report($task, $run->id, $token, $claim['run_secret'], 'waiting', '等待处理外部依赖', 'report-waiting-1');
        $record = TaskAutomation::current($task);
        $this->assertSame('等待处理外部依赖', $record->waiting_reason);
        $this->assertNotNull($record->next_review_at);

        TaskAgentExecution::report($task, $run->id, $token, $claim['run_secret'], 'running', '已恢复执行', 'report-running-1');
        $this->assertNull($record->fresh()->waiting_reason);
        $this->assertNull($record->fresh()->next_review_at);

        TaskAgentExecution::report($task, $run->id, $token, $claim['run_secret'], 'failed', '执行遇到临时问题', 'report-failed-1');
        $this->assertSame('执行遇到临时问题', $record->fresh()->waiting_reason);
        $this->assertNotNull($record->fresh()->next_review_at);

        $retry = TaskAgentExecution::request($task, 1);
        $this->assertNotSame($run->id, $retry->id);
        $this->assertNull($record->fresh()->waiting_reason);
        $this->assertNull($record->fresh()->next_review_at);
    }

    public function test_task_revision_change_replaces_wait_reason_and_clears_review_time(): void
    {
        $task = $this->managed();
        $record = TaskAutomation::current($task);
        $record->waiting_reason = '等待外部依赖';
        $record->next_review_at = now()->addHour();
        $record->save();

        TaskAutomation::contentChanged($task);

        $record = $record->fresh();
        $this->assertSame('任务内容已变更', $record->waiting_reason);
        $this->assertNull($record->next_review_at);
    }

    public function test_report_requires_secret_and_current_revision(): void
    {
        $task = $this->managed();
        $run = TaskAgentExecution::request($task, 1);
        $token = $this->agent();
        $claim = TaskAgentExecution::claim($task, $run->id, $token, ['client' => 'codex'], 'claim-request-2');
        $this->rejected(fn () => TaskAgentExecution::report($task, $run->id, $token, 'bad', 'succeeded', '执行结束', 'bad-secret-1'), '未获授权');
        TaskAutomation::contentChanged($task->fresh());
        $this->rejected(fn () => TaskAgentExecution::report($task, $run->id, $token, $claim['run_secret'], 'succeeded', '执行结束', 'stale-run-1'), '未获授权');
    }

    public function test_pause_revokes_run_and_blocks_agent_writes(): void
    {
        $task = $this->managed();
        $run = TaskAgentExecution::request($task, 1);
        $agentToken = $this->agent();
        $claim = TaskAgentExecution::claim($task, (int) $run->id, $agentToken, ['client' => 'codex'], 'pause-active-run');
        $this->assertSame('running', $claim['run']->status);
        request()->attributes->remove('automation_token');

        TaskAgentExecution::pause($task, 1, true, '人工接管');
        $agentToken = $this->agent();
        $this->rejected(fn () => TaskAutomation::assertWritable($task), '自动化已暂停');
        $this->assertSame('cancelled', $run->fresh()->status);
        $this->assertNull($run->fresh()->secret_hash);
        $this->rejected(
            fn () => TaskAgentExecution::report($task, (int) $run->id, $agentToken, $claim['run_secret'], 'running', '暂停后继续执行', 'pause-stale-report'),
            '未获授权',
        );
        $this->assertSame(2, (int) TaskAutomation::current($task)->revision);
    }

    public function test_expired_run_cannot_be_claimed_and_retry_limit_requires_human(): void
    {
        $task = $this->managed();
        $run = TaskAgentExecution::request($task, 1);
        $run->expires_at = now()->subMinute();
        $run->save();
        $token = $this->agent();
        $this->rejected(fn () => TaskAgentExecution::claim($task, $run->id, $token, ['client' => 'codex'], 'claim-request-3'), '已失效');
        ProjectAutomationReconciler::sweep();
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $retry = TaskAgentExecution::request($task, 1);
            $retry->status = 'failed';
            $retry->save();
        }
        $this->rejected(fn () => TaskAgentExecution::request($task, 1), '实际审核人');
    }

    public function test_head_change_invalidates_evidence_and_rejects_ambiguous_sha_lengths(): void
    {
        $task = $this->withTarget();
        $this->rejected(fn () => TaskAutomation::target($task, 2, str_repeat('b', 41), 21), '有效的目标提交');
        $this->fakeGitHub(true, 'failure');
        $this->assertTrue(ProjectAutomationReconciler::process(1));
        $this->assertSame(['ci'], TaskAutomation::missingEvidence(TaskAutomation::current($task)));
        TaskAutomation::target($task, 2, str_repeat('b', 40), 21);
        $this->assertSame(['pr', 'ci'], TaskAutomation::missingEvidence(TaskAutomation::current($task)));
    }

    public function test_reopening_task_invalidates_evidence_and_advances_revision(): void
    {
        $task = $this->withTarget();
        $this->fakeGitHub();
        $this->assertTrue(ProjectAutomationReconciler::process(1));
        $record = TaskAutomation::current($task);
        $this->assertSame([], TaskAutomation::missingEvidence($record));

        DB::table('project_tasks')->where('id', $task->id)->update(['complete_at' => now()]);
        $task->refresh()->completeTask(null);

        $record = TaskAutomation::current($task->fresh());
        $this->assertSame(3, (int) $record->revision);
        $this->assertSame(['pr', 'ci'], TaskAutomation::missingEvidence($record));
        $this->assertSame('pending', $task->fresh()->delivery_gates['acceptance']['status']);
    }

    public function test_transition_reopening_preserves_the_new_revision_and_revokes_runs(): void
    {
        $task = $this->withTarget();
        TaskDeliveryEvidence::record($task, 'github', $this->evidence('pr'), 'reopen-transition-pr', false);
        TaskDeliveryEvidence::record($task, 'github', $this->evidence('ci'), 'reopen-transition-ci', false);
        $run = TaskAgentExecution::request($task, 2);
        $this->setState('completed');

        $event = TaskAutomation::transition($task->fresh(), 2, 'triage', '交付目标重新核验', 'reopen-transition-event');

        $record = TaskAutomation::current($task->fresh());
        $this->assertSame(3, (int) $record->revision);
        $this->assertSame(3, (int) $event->task_revision);
        $this->assertSame(['pr', 'ci'], TaskAutomation::missingEvidence($record));
        $this->assertSame('cancelled', $run->fresh()->status);
        $this->assertSame('pending', $task->fresh()->delivery_gates['acceptance']['status']);
        $this->assertNull($task->fresh()->complete_at);
        $this->assertSame('triage', ProjectFlowItem::find($task->fresh()->flow_item_id)->workflow_key);
    }

    public function test_tester_policy_requires_fixed_suite_revision_and_all_cases(): void
    {
        $task = $this->withTarget();
        $this->rejected(fn () => TaskAutomation::plan($task, ['require_tester' => true, 'tester_suite' => 'project', 'tester_case_ids' => ['PJ-AUTO-001'], 'reason' => '要求回归'], 2), '指定 Tester');
        TaskAutomation::plan($task, ['require_tester' => true, 'tester_suite' => 'project', 'tester_suite_revision' => 'suite-v1', 'tester_case_ids' => ['PJ-AUTO-001'], 'reason' => '要求回归'], 2);
        $payload = $this->evidence();
        $payload['details']['suite_revision'] = 'suite-v0';
        $this->rejected(fn () => TaskDeliveryEvidence::record($task, 'tester', $payload, 'tester-old-suite'), '套件和用例');
        $payload['details']['suite_revision'] = 'suite-v1';
        $payload['details']['case_ids'] = [];
        $this->rejected(fn () => TaskDeliveryEvidence::record($task, 'tester', $payload, 'tester-no-cases'), '套件和用例');
    }

    public function test_tester_skip_failure_and_old_events_cannot_satisfy_evidence(): void
    {
        $task = $this->withTarget();
        $payload = $this->evidence();
        $payload['details']['skipped'] = 1;
        $this->rejected(fn () => TaskDeliveryEvidence::record($task, 'tester', $payload, 'tester-skipped'), '全部通过');
        $payload['details']['skipped'] = 0;
        $first = TaskDeliveryEvidence::record($task, 'tester', $payload, 'tester-event-1', false);
        $this->assertFalse($first['duplicate']);
        $this->assertTrue(TaskDeliveryEvidence::record($task, 'tester', $payload, 'tester-event-1', false)['duplicate']);
        $this->rejected(fn () => TaskDeliveryEvidence::record($task, 'tester', $payload, 'tester-older-1'), '事件已过期');
        $payload['details']['occurred_at']++;
        $payload['status'] = 'failed';
        TaskDeliveryEvidence::record($task, 'tester', $payload, 'tester-failed-1', false);
        $this->assertSame('failed', ProjectDeliveryEvidence::orderByDesc('id')->first()->status);
    }

    public function test_a_new_github_notification_holds_acceptance_until_a_current_observation(): void
    {
        $task = $this->withTarget();
        $this->fakeGitHub();
        TaskDeliveryEvidence::github($task);
        $gate = $task->fresh()->delivery_gates['acceptance'];
        $this->assertTrue(ProjectTaskDeliveryGate::where('kind', 'acceptance')->sole()->actionable);
        config()->set('dootask.project_automation.github_secret', 'event-test');
        $body = json_encode(['repository' => ['full_name' => 'yeying-community/project'], 'number' => 21]);
        $request = Request::create('/api/project/integration/github', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_GITHUB_EVENT' => 'pull_request',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, 'event-test'),
        ], $body);
        $this->assertSame([1], TaskDeliveryEvidence::githubWebhook($request));
        $this->assertSame(['pr', 'ci'], TaskAutomation::missingEvidence(TaskAutomation::current($task)));
        $this->assertFalse(ProjectTaskDeliveryGate::where('kind', 'acceptance')->sole()->actionable);
        $this->rejected(fn () => TaskDeliveryGate::decide($task, 1, 'acceptance', $gate['revision'], 'approved', '等待同步'), '证据齐全');
        $this->assertTrue(ProjectAutomationReconciler::process(1));
        $this->assertSame([], TaskAutomation::missingEvidence(TaskAutomation::current($task)));
        $this->assertTrue(ProjectTaskDeliveryGate::where('kind', 'acceptance')->sole()->actionable);
    }

    public function test_tester_success_requires_a_real_count_for_every_distinct_case(): void
    {
        $task = $this->withTarget();
        $caseIds = ['PJ-AUTO-001', 'PJ-AUTO-002'];
        TaskAutomation::plan($task, ['require_tester' => true, 'tester_suite' => 'project',
            'tester_suite_revision' => 'suite-v1', 'tester_case_ids' => $caseIds, 'reason' => '要求双项回归'], 2);
        $payload = $this->evidence();
        $payload['details']['case_ids'] = $caseIds;
        $this->rejected(fn () => TaskDeliveryEvidence::record($task, 'tester', $payload, 'tester-partial-total'), '全部通过');
        $payload['details']['passed'] = 2;
        foreach (['failed' => false, 'skipped' => '0', 'passed' => '2 runs', 'flaky' => 1] as $key => $value) {
            $invalid = $payload;
            $invalid['details'][$key] = $value;
            $this->rejected(fn () => TaskDeliveryEvidence::record($task, 'tester', $invalid, 'tester-bad-' . $key), '全部通过');
        }
        $this->assertFalse(TaskDeliveryEvidence::record($task, 'tester', $payload, 'tester-full-success')['duplicate']);
        $this->assertSame(1, ProjectDeliveryEvidence::count());
    }

    public function test_a_new_batch_with_missing_cases_replaces_an_earlier_success_without_claiming_coverage(): void
    {
        $task = $this->withTarget();
        $cases = ['PJ-AUTO-001', 'PJ-AUTO-002'];
        $record = TaskAutomation::plan($task, ['require_tester' => true, 'tester_suite' => 'project',
            'tester_suite_revision' => 'suite-v1', 'tester_case_ids' => $cases, 'reason' => '检查完整批次'], 2);
        $payload = $this->evidence();
        $payload['details']['case_ids'] = $cases;
        $payload['details']['passed'] = 2;
        $payload['details']['started_at'] = time() - 60;
        $this->rejected(fn () => TaskDeliveryEvidence::record($task, 'tester', $payload, 'tester-before-task'), '已过期');
        $payload['details']['started_at'] = $payload['details']['occurred_at'];
        TaskDeliveryEvidence::record($task, 'tester', $payload, 'tester-first-verified');
        $this->assertNotContains('tester', TaskAutomation::missingEvidence($record));
        $payload['details']['occurred_at']++;
        $payload['details']['run_id'] = 'run-2';
        $payload['details']['case_ids'] = [$cases[0]];
        $payload['details']['missing_case_ids'] = [$cases[1]];
        $payload['details']['passed'] = 1;
        $payload['details']['internal'] = 'private field';
        $this->rejected(fn () => TaskDeliveryEvidence::record($task, 'tester', $payload, 'tester-false-pass'), '套件和用例');
        $payload['status'] = 'failed';
        TaskDeliveryEvidence::record($task, 'tester', $payload, 'tester-next-incomplete');
        $review = TaskDeliveryEvidence::assessment($record);
        $this->assertContains('tester', $review['missing']);
        $this->assertSame('failed', $review['evidence']['tester']['status']);
        $this->assertSame(1, $review['evidence']['tester']['facts']['missing_count']);
        $this->assertSame([$cases[1]], $review['evidence']['tester']['facts']['missing_case_ids']);
        $this->assertStringNotContainsString('private field', json_encode($review));
        $this->assertSame($cases, $review['tester_required']['case_ids']);
    }

    public function test_signed_webhook_enforces_hmac_timestamp_and_project_binding(): void
    {
        $this->withTarget();
        config()->set('dootask.project_automation.tester_secret', 'test-only-secret');
        $make = function (array $payload, string $timestamp, string $secret = 'test-only-secret'): Request {
            $body = json_encode($payload);
            return Request::create('/api/project/integration/receive', 'POST', [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_X_YY_SOURCE' => 'tester', 'HTTP_X_YY_TIMESTAMP' => $timestamp,
                'HTTP_X_YY_EVENT_ID' => 'tester-signed-1', 'HTTP_X_YY_SIGNATURE' => hash_hmac('sha256', $timestamp . "\n" . $body, $secret),
            ], $body);
        };
        $payload = $this->evidence();
        $this->rejected(fn () => TaskDeliveryEvidence::receive($make($payload, (string) time(), 'wrong')), '签名无效');
        $this->rejected(fn () => TaskDeliveryEvidence::receive($make($payload, (string) (time() - 600))), '已过期');
        $this->rejected(fn () => TaskDeliveryEvidence::receive($make(array_replace($payload, ['project_id' => 2]), (string) time())), '来源、仓库');
        $this->rejected(fn () => TaskDeliveryEvidence::receive($make(array_replace($payload, ['revision' => '2x']), (string) time())), '来源、仓库');
        $this->assertFalse(TaskDeliveryEvidence::receive($make($payload, (string) time()))['duplicate']);
        config()->set('dootask.project_automation.tester_secret', 'rotated-test-secret');
        $this->rejected(fn () => TaskDeliveryEvidence::receive($make($payload, (string) time())), '签名无效');
        $this->assertTrue(TaskDeliveryEvidence::receive($make($payload, (string) time(), 'rotated-test-secret'))['duplicate']);
        $this->assertSame(1, ProjectDeliveryEvidence::count());
    }

    public function test_finished_archived_or_paused_task_rejects_new_evidence(): void
    {
        $task = $this->withTarget();
        DB::table('project_tasks')->where('id', 1)->update(['archived_at' => now()]);
        $this->rejected(fn () => TaskDeliveryEvidence::record($task, 'tester', $this->evidence(), 'archived-event'), '已归档');
        DB::table('project_tasks')->where('id', 1)->update(['archived_at' => null, 'complete_at' => now()]);
        $this->rejected(fn () => TaskDeliveryEvidence::record($task, 'tester', $this->evidence(), 'completed-event'), '已结束');
    }

    public function test_github_requires_merge_and_successful_checks_then_waits_for_human_acceptance(): void
    {
        $task = $this->withTarget();
        $this->fakeGitHub(false);
        TaskDeliveryEvidence::github($task);
        $this->assertSame(['pr'], TaskAutomation::missingEvidence(TaskAutomation::current($task)));
        $this->fakeGitHub(true, 'failure');
        TaskDeliveryEvidence::github($task);
        $this->assertSame(['ci'], TaskAutomation::missingEvidence(TaskAutomation::current($task)));
        $this->fakeGitHub();
        TaskDeliveryEvidence::github($task);
        $this->assertNull($task->fresh()->complete_at);
        $this->assertSame('acceptance', ProjectFlowItem::find($task->fresh()->flow_item_id)->workflow_key);
        $gate = $task->fresh()->delivery_gates['acceptance'];
        TaskDeliveryGate::decide($task, 1, 'acceptance', $gate['revision'], 'approved', '审查通过');
        $this->assertNotNull($task->fresh()->complete_at);
    }

    public function test_new_pr_head_is_reconciled_at_a_new_task_revision(): void
    {
        $task = $this->withTarget();
        $this->fakeGitHub(true, 'success', str_repeat('b', 40));
        TaskDeliveryEvidence::github($task);
        $record = TaskAutomation::current($task);
        $this->assertSame(3, (int) $record->revision);
        $this->assertSame(str_repeat('b', 40), $record->head_sha);
        $this->assertSame([], TaskAutomation::missingEvidence($record));
    }

    public function test_deployment_requires_current_approved_gate_and_observation(): void
    {
        $task = $this->withTarget();
        TaskAutomation::plan($task, ['require_deployment' => true, 'reason' => '需要上线观察'], 2);
        $this->assertSame('high', TaskAutomation::current($task)->risk_level);
        $payload = $this->evidence('deployment');
        $payload['details'] = ['occurred_at' => time(), 'gate_revision' => 1, 'environment' => 'production', 'deployment_id' => 'deployment-1', 'healthy_seconds' => 600];
        $this->rejected(fn () => TaskDeliveryEvidence::record($task, 'deployer', $payload, 'deployment-unapproved'), '部署授权');
        $gate = $task->fresh()->delivery_gates['deployment'];
        TaskDeliveryGate::decide($task, 1, 'deployment', $gate['revision'], 'approved', '允许本次上线');
        $this->rejected(fn () => TaskDeliveryEvidence::record($task, 'deployer', $payload, 'deployment-old-gate'), '部署授权');
        $payload['details']['gate_revision'] = $task->fresh()->delivery_gates['deployment']['revision'];
        $this->assertFalse(TaskDeliveryEvidence::record($task, 'deployer', $payload, 'deployment-approved', false)['duplicate']);
        $record = TaskAutomation::current($task);
        $this->assertNotContains('deployment', TaskAutomation::missingEvidence($record));
        TaskDeliveryGate::configure($task, 2, 'deployment', 1, 2);
        TaskDeliveryGate::decide($task, 1, 'deployment', 3, 'approved', '第二次授权');
        $this->assertContains('deployment', TaskAutomation::missingEvidence($record));
        $this->assertSame('outdated', TaskDeliveryEvidence::assessment($record)['evidence']['deployment']['status']);
    }

    public function test_configuration_cas_and_automatic_additions_preserve_meaning(): void
    {
        $this->managed();
        $project = Project::find(1);
        $base = (int) $project->automation_config_id;
        $this->rejected(fn () => ProjectAutomation::propose($project, $this->configuration(), [], 1, 0), '配置已更新');
        $addition = ProjectAutomation::propose($project, $this->configuration(['columns' => ['研发', '运维']]), [], 1, $base);
        $this->assertSame('applied', $addition->status);
        $major = ProjectAutomation::propose($project->fresh(), $this->configuration(['goal' => '改变项目的交付目标']), [], 1, $addition->id);
        $this->assertSame('pending', $major->status);
        $this->assertSame($addition->id, (int) $project->fresh()->automation_config_id);
        $removal = ProjectAutomation::propose($project->fresh(), $this->configuration(['columns' => ['研发', '运维'], 'milestones' => []]), [], 1, $addition->id);
        $this->assertSame('pending', $removal->status);
    }

    public function test_configuration_version_keeps_model_request_source(): void
    {
        $this->managed();
        $project = Project::findOrFail(1);
        $version = ProjectAutomation::propose($project, $this->configuration(), [
            'source' => 'project-ai',
            'model' => 'configured-model',
            'model_provider' => 'openai-compatible',
            'model_source' => 'request_configuration',
            'response_model' => 'response-model-alias',
            'response_model_source' => 'response_body',
            'model_calls' => [[
                'request_id' => 'request-123',
                'response_trace_id' => 'trace-123',
                'response_usage' => ['prompt_tokens' => 12, 'completion_tokens' => 7, 'total_tokens' => 19],
                'usage_source' => 'response_body',
            ]],
        ], 1, (int) $project->automation_config_id);

        $this->assertSame('configured-model', $version->provenance['model']);
        $this->assertSame('openai-compatible', $version->provenance['model_provider']);
        $this->assertSame('request_configuration', $version->provenance['model_source']);
        $this->assertSame('response-model-alias', $version->provenance['response_model']);
        $this->assertSame('request-123', $version->provenance['model_calls'][0]['request_id']);
        $this->assertSame(19, $version->provenance['model_calls'][0]['response_usage']['total_tokens']);
    }

    public function test_ai_generation_failure_persists_only_bounded_audit_metadata(): void
    {
        $digest = hash_hmac('sha256', 'goal and repository', (string) config('app.key'));
        $failure = ProjectAutomation::recordGenerationFailure(2, 1, 'propose', 2, $digest, [
            'failure_stage' => 'http_response',
            'failure_code' => 'http_error',
            'request_id' => 'request-audit-1',
            'model_provider' => 'openai',
            'model' => 'configured-model',
            'response_model' => 'router-model',
            'response_id' => 'response-audit-1',
            'response_trace_id' => 'trace-audit-1',
            'http_status' => 429,
            'response_usage' => ['prompt_tokens' => 12, 'total_tokens' => 12, 'private_cost' => 999],
            'usage_source' => 'response_body',
            'prompt' => 'private project goal',
            'api_key' => 'private-api-key',
            'raw_response' => '{"error":"provider detail"}',
        ]);

        $this->assertInstanceOf(ProjectAutomationAIFailure::class, $failure);
        $this->assertSame('propose', $failure->operation);
        $this->assertSame(2, (int) $failure->attempt);
        $this->assertSame('http_response', $failure->failure_stage);
        $this->assertSame('http_error', $failure->failure_code);
        $this->assertSame(429, (int) $failure->http_status);
        $this->assertSame(['prompt_tokens' => 12, 'total_tokens' => 12], $failure->response_usage);
        $this->assertSame($digest, $failure->context_digest);
        $this->assertArrayNotHasKey('prompt', $failure->getAttributes());
        $this->assertArrayNotHasKey('api_key', $failure->getAttributes());
        $this->assertArrayNotHasKey('raw_response', $failure->getAttributes());
    }

    public function test_generation_transport_failure_is_recorded_with_request_context_without_error_payload(): void
    {
        ProjectAutomationAIStub::$responses = [\App\Module\Base::retError('private transport detail', [
            'failure_stage' => 'transport',
            'failure_code' => 'request_failed',
            'request_id' => 'request-failed-1',
            'model' => 'configured-model',
            'model_provider' => 'openai',
            'error' => 'private transport detail',
            'api_key' => 'private-api-key',
        ])];

        try {
            ProjectAutomationAIStub::generate('维护项目任务管理', 'yeying-community/project', 2, 1, 'propose');
            $this->fail('The request should have been rejected');
        } catch (ApiException $exception) {
            $this->assertStringContainsString('项目配置生成失败', $exception->getMessage());
            $this->assertSame([
                [
                    'id' => 1,
                    'attempt' => 1,
                    'failure_stage' => 'transport',
                    'failure_code' => 'request_failed',
                    'request_id' => 'request-failed-1',
                    'model_provider' => 'openai',
                    'model' => 'configured-model',
                    'http_status' => null,
                ],
            ], $exception->getData()['failure_diagnostics'] ?? null);
            $this->assertArrayNotHasKey('error', $exception->getData());
            $this->assertArrayNotHasKey('api_key', $exception->getData());
            $response = $this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class)
                ->render(request(), $exception);
            $body = json_decode($response->getContent(), true);
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame(0, $body['ret']);
            $this->assertSame($exception->getData(), $body['data']);
        }

        $failure = ProjectAutomationAIFailure::firstOrFail();
        $this->assertSame(1, ProjectAutomationAIFailure::count());
        $this->assertSame('propose', $failure->operation);
        $this->assertSame(1, (int) $failure->attempt);
        $this->assertSame('request_failed', $failure->failure_code);
        $this->assertSame('request-failed-1', $failure->request_id);
        $this->assertSame('configured-model', $failure->model);
        $this->assertArrayNotHasKey('error', $failure->getAttributes());
        $this->assertArrayNotHasKey('api_key', $failure->getAttributes());
    }

    public function test_invalid_generation_responses_are_audited_for_each_retry_without_storing_generated_text(): void
    {
        ProjectAutomationAIStub::$responses = [];
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            ProjectAutomationAIStub::$responses[] = \App\Module\Base::retSuccess('success', [
                'content' => '{"name":"invalid project"}',
                'request_id' => "request-invalid-$attempt",
                'response_id' => "response-invalid-$attempt",
                'model' => 'configured-model',
                'model_provider' => 'openai',
                'response_model' => 'response-model',
                'response_usage' => ['total_tokens' => 20],
                'usage_source' => 'response_body',
            ]);
        }

        try {
            ProjectAutomationAIStub::generate('维护项目任务管理', 'yeying-community/project', 2, null, 'create');
            $this->fail('The request should have been rejected');
        } catch (ApiException $exception) {
            $this->assertStringContainsString('项目配置校验失败', $exception->getMessage());
            $this->assertCount(3, $exception->getData()['failure_diagnostics'] ?? []);
            foreach ($exception->getData()['failure_diagnostics'] as $index => $diagnostic) {
                $failure = ProjectAutomationAIFailure::whereRequestId('request-invalid-' . ($index + 1))->firstOrFail();
                $this->assertSame((int) $failure->id, $diagnostic['id']);
                $this->assertSame($index + 1, $diagnostic['attempt']);
                $this->assertSame('configuration_validation', $diagnostic['failure_stage']);
                $this->assertSame('configuration_invalid', $diagnostic['failure_code']);
                $this->assertSame('request-invalid-' . ($index + 1), $diagnostic['request_id']);
            }
            $this->assertArrayNotHasKey('reason', $exception->getData()['failure_diagnostics'][0]);
            $this->assertArrayNotHasKey('response_usage', $exception->getData()['failure_diagnostics'][0]);
        }

        $this->assertSame(3, ProjectAutomationAIFailure::count());
        $failures = ProjectAutomationAIFailure::orderBy('attempt')->get();
        foreach ($failures as $index => $failure) {
            $this->assertSame('create', $failure->operation);
            $this->assertSame($index + 1, (int) $failure->attempt);
            $this->assertSame('configuration_validation', $failure->failure_stage);
            $this->assertSame('configuration_invalid', $failure->failure_code);
            $this->assertSame("request-invalid-" . ($index + 1), $failure->request_id);
            $this->assertNull($failure->project_id);
            $this->assertArrayNotHasKey('content', $failure->getAttributes());
        }
    }

    public function test_successful_generation_keeps_success_metadata_in_provenance_without_failure_rows(): void
    {
        ProjectAutomationAIStub::$responses = [\App\Module\Base::retSuccess('success', [
            'content' => json_encode($this->configuration(), JSON_UNESCAPED_UNICODE),
            'request_id' => 'request-success-1',
            'model' => 'configured-model',
            'model_provider' => 'openai',
            'response_model' => 'response-model',
            'response_usage' => ['total_tokens' => 42],
            'usage_source' => 'response_body',
        ])];

        $generated = ProjectAutomationAIStub::generate('维护项目任务管理', 'yeying-community/project', 2, 1, 'propose');

        $this->assertSame('自动化测试', $generated['configuration']['name']);
        $this->assertSame('request-success-1', $generated['provenance']['model_calls'][0]['request_id']);
        $this->assertSame(0, ProjectAutomationAIFailure::count());
    }

    public function test_preflight_generation_failure_returns_an_audit_id_without_requiring_a_request_id(): void
    {
        ProjectAutomationAIStub::$responses = [\App\Module\Base::retError('private preflight detail', [
            'failure_stage' => 'preflight',
            'failure_code' => 'provider_not_configured',
            'prompt' => 'private user goal',
        ])];

        try {
            ProjectAutomationAIStub::generate('维护项目任务管理', createdBy: 2);
            $this->fail('The request should have been rejected');
        } catch (ApiException $exception) {
            $diagnostics = $exception->getData()['failure_diagnostics'] ?? [];
            $this->assertCount(1, $diagnostics);
            $failure = ProjectAutomationAIFailure::firstOrFail();
            $this->assertSame((int) $failure->id, $diagnostics[0]['id']);
            $this->assertSame('preflight', $diagnostics[0]['failure_stage']);
            $this->assertSame('provider_not_configured', $diagnostics[0]['failure_code']);
            $this->assertNull($diagnostics[0]['request_id']);
            $this->assertNull($diagnostics[0]['model']);
            $this->assertNull($diagnostics[0]['model_provider']);
            $this->assertArrayNotHasKey('prompt', $diagnostics[0]);
            $this->assertArrayNotHasKey('context_digest', $diagnostics[0]);
            request()->query->set('project_id', 0);
            RequestContext::save('auth', User::fillInstance(['userid' => 2]));
            $result = (new ProjectAutomationController)->failures();
            $this->assertSame($diagnostics[0]['id'], $result['data']['items'][0]['id']);
        }
    }

    public function test_transport_failure_after_invalid_configuration_returns_all_current_attempts_only(): void
    {
        $previous = ProjectAutomation::recordGenerationFailure(2, null, 'create', 1, str_repeat('a', 64), [
            'request_id' => 'previous-call',
        ]);
        ProjectAutomationAIStub::$responses = [
            \App\Module\Base::retSuccess('success', [
                'content' => 'invalid JSON', 'request_id' => 'current-invalid',
            ]),
            \App\Module\Base::retError('private HTTP error', [
                'failure_stage' => 'http_response', 'failure_code' => 'http_error',
                'request_id' => 'current-http-error', 'http_status' => 429,
            ]),
        ];

        try {
            ProjectAutomationAIStub::generate('维护项目任务管理', createdBy: 2);
            $this->fail('The request should have been rejected');
        } catch (ApiException $exception) {
            $diagnostics = $exception->getData()['failure_diagnostics'] ?? [];
            $this->assertCount(2, $diagnostics);
            $this->assertSame([1, 2], array_column($diagnostics, 'attempt'));
            $this->assertSame(['current-invalid', 'current-http-error'], array_column($diagnostics, 'request_id'));
            $this->assertSame('configuration_validation', $diagnostics[0]['failure_stage']);
            $this->assertSame('http_response', $diagnostics[1]['failure_stage']);
            $this->assertSame(429, $diagnostics[1]['http_status']);
            $this->assertNotContains((int) $previous->id, array_column($diagnostics, 'id'));
            $this->assertCount(0, ProjectAutomationAIStub::$responses);
        }
        $this->assertSame(3, ProjectAutomationAIFailure::count());
    }

    public function test_generation_failure_diagnostics_reuse_normalized_persisted_metadata(): void
    {
        ProjectAutomationAIStub::$responses = [\App\Module\Base::retError('private detail', [
            'failure_stage' => 'untrusted-stage', 'failure_code' => 'untrusted-code',
            'request_id' => str_repeat('r', 90), 'model_provider' => str_repeat('p', 50),
            'model' => str_repeat('m', 250), 'http_status' => '429',
            'response_usage' => ['total_tokens' => 42], 'response_id' => 'private-response-id',
            'response_trace_id' => 'private-response-trace', 'api_key' => 'private-api-key',
        ])];

        try {
            ProjectAutomationAIStub::generate('维护项目任务管理', createdBy: 2);
            $this->fail('The request should have been rejected');
        } catch (ApiException $exception) {
            $failure = ProjectAutomationAIFailure::firstOrFail();
            $this->assertSame([
                'id' => (int) $failure->id,
                'attempt' => 1,
                'failure_stage' => 'transport',
                'failure_code' => 'request_failed',
                'request_id' => str_repeat('r', 64),
                'model_provider' => str_repeat('p', 32),
                'model' => str_repeat('m', 191),
                'http_status' => null,
            ], $exception->getData()['failure_diagnostics'][0] ?? null);
            $this->assertSame(['failure_diagnostics'], array_keys($exception->getData()));
        }
    }

    public function test_successful_retry_keeps_earlier_failure_in_audit_without_changing_success_response(): void
    {
        ProjectAutomationAIStub::$responses = [
            \App\Module\Base::retSuccess('success', [
                'content' => 'invalid JSON', 'request_id' => 'failed-before-success',
            ]),
            \App\Module\Base::retSuccess('success', [
                'content' => json_encode($this->configuration(), JSON_UNESCAPED_UNICODE),
                'request_id' => 'success-after-retry',
            ]),
        ];

        $generated = ProjectAutomationAIStub::generate('维护项目任务管理', createdBy: 2);

        $this->assertSame(['configuration', 'provenance'], array_keys($generated));
        $this->assertSame(2, $generated['provenance']['attempts']);
        $this->assertSame(['failed-before-success', 'success-after-retry'],
            array_column($generated['provenance']['model_calls'], 'request_id'));
        $this->assertSame(1, ProjectAutomationAIFailure::count());
        $this->assertSame('failed-before-success', ProjectAutomationAIFailure::firstOrFail()->request_id);
        $this->assertCount(0, ProjectAutomationAIStub::$responses);
    }

    public function test_ai_failure_list_is_limited_to_project_leads_or_their_own_unassigned_creation_attempts(): void
    {
        ProjectAutomation::recordGenerationFailure(2, 1, 'propose', 1, str_repeat('a', 64), [
            'failure_stage' => 'http_response', 'failure_code' => 'http_error', 'request_id' => 'private-project-call',
        ]);
        ProjectAutomation::recordGenerationFailure(2, null, 'create', 1, str_repeat('b', 64), [
            'failure_stage' => 'transport', 'failure_code' => 'request_failed', 'request_id' => 'own-create-call',
        ]);
        ProjectAutomation::recordGenerationFailure(3, null, 'create', 1, str_repeat('c', 64), [
            'failure_stage' => 'transport', 'failure_code' => 'request_failed', 'request_id' => 'other-user-call',
        ]);

        request()->query->set('project_id', 1);
        RequestContext::save('auth', User::fillInstance(['userid' => 2]));
        $this->rejected(fn () => (new ProjectAutomationController)->failures(), '仅限项目负责人操作');

        RequestContext::save('auth', User::fillInstance(['userid' => 1]));
        $projectResult = (new ProjectAutomationController)->failures();
        $this->assertSame(1, count($projectResult['data']['items']));
        $this->assertSame('private-project-call', $projectResult['data']['items'][0]['request_id']);
        $this->assertArrayNotHasKey('context_digest', $projectResult['data']['items'][0]);
        $this->assertSame(90, $projectResult['data']['retention_days']);

        ProjectUser::whereProjectId(1)->whereUserid(3)->update(['owner' => ProjectUser::OWNER_DEPUTY]);
        RequestContext::save('auth', User::fillInstance(['userid' => 3]));
        $deputyResult = (new ProjectAutomationController)->failures();
        $this->assertSame(1, count($deputyResult['data']['items']));
        $this->assertSame('private-project-call', $deputyResult['data']['items'][0]['request_id']);

        request()->query->set('project_id', 0);
        RequestContext::save('auth', User::fillInstance(['userid' => 2]));
        $personalResult = (new ProjectAutomationController)->failures();
        $this->assertSame(1, count($personalResult['data']['items']));
        $this->assertSame('own-create-call', $personalResult['data']['items'][0]['request_id']);
    }

    public function test_ai_failure_list_uses_descending_id_cursor_without_skipping_records(): void
    {
        for ($index = 1; $index <= 23; $index++) {
            ProjectAutomation::recordGenerationFailure(1, 1, 'propose', 1, str_repeat('a', 64), [
                'failure_stage' => 'http_response', 'failure_code' => 'http_error', 'request_id' => "cursor-$index",
            ]);
        }
        RequestContext::save('auth', User::fillInstance(['userid' => 1]));
        request()->query->set('project_id', 1);
        $firstPage = (new ProjectAutomationController)->failures();
        $this->assertCount(20, $firstPage['data']['items']);
        $this->assertNotNull($firstPage['data']['next_before_id']);

        request()->query->set('before_id', $firstPage['data']['next_before_id']);
        $secondPage = (new ProjectAutomationController)->failures();
        $this->assertCount(3, $secondPage['data']['items']);
        $this->assertNull($secondPage['data']['next_before_id']);
        $ids = array_merge(
            array_column($firstPage['data']['items']->all(), 'id'),
            array_column($secondPage['data']['items']->all(), 'id'),
        );
        $this->assertCount(23, array_unique($ids));
    }

    public function test_ai_failure_retention_removes_records_older_than_ninety_days(): void
    {
        $expired = ProjectAutomation::recordGenerationFailure(1, 1, 'propose', 1, str_repeat('a', 64), []);
        $retained = ProjectAutomation::recordGenerationFailure(1, 1, 'propose', 1, str_repeat('b', 64), []);
        DB::table('project_automation_ai_failures')->where('id', $expired->id)->update(['created_at' => now()->subDays(91)]);
        DB::table('project_automation_ai_failures')->where('id', $retained->id)->update(['created_at' => now()->subDays(89)]);

        $task = (new \ReflectionClass(DeleteTmpTask::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(DeleteTmpTask::class, 'data'))->setValue($task, 'project_automation_ai_failures');
        (new \ReflectionProperty(DeleteTmpTask::class, 'hours'))->setValue($task, 90 * 24);
        $task->start();

        $this->assertDatabaseMissing('project_automation_ai_failures', ['id' => $expired->id]);
        $this->assertDatabaseHas('project_automation_ai_failures', ['id' => $retained->id]);
    }

    public function test_ai_generation_failure_defaults_to_safe_codes_and_allows_projectless_creation(): void
    {
        $failure = ProjectAutomation::recordGenerationFailure(
            2,
            null,
            'unknown-operation',
            7,
            'not-a-digest',
            ['failure_stage' => 'untrusted-stage', 'failure_code' => 'untrusted-code'],
        );

        $this->assertNull($failure->project_id);
        $this->assertSame('create', $failure->operation);
        $this->assertSame(3, (int) $failure->attempt);
        $this->assertSame('transport', $failure->failure_stage);
        $this->assertSame('request_failed', $failure->failure_code);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $failure->context_digest);
    }

    public function test_external_provenance_cannot_claim_project_ai_response_metadata(): void
    {
        $provenance = ProjectAutomation::externalProvenance([
            'source' => 'project-ai',
            'model' => 'client-model',
            'model_source' => 'request_configuration',
            'response_model' => 'forged-response-model',
            'response_model_source' => 'response_body',
            'model_calls' => [['request_id' => 'forged-request-id']],
        ]);

        $this->assertSame('external-agent', $provenance['source']);
        $this->assertSame('client_reported', $provenance['model_source']);
        $this->assertArrayNotHasKey('response_model', $provenance);
        $this->assertArrayNotHasKey('response_model_source', $provenance);
        $this->assertArrayNotHasKey('model_calls', $provenance);
    }

    public function test_legacy_workflow_migration_requires_all_node_mappings(): void
    {
        $project = Project::find(1);
        $version = ProjectAutomation::propose($project, $this->configuration(), [], 1, 0);
        $this->rejected(fn () => ProjectAutomation::decide($project, $version->id, 1, true, '审核迁移', []), '旧工作流');
        $applied = ProjectAutomation::decide($project, $version->id, 1, true, '映射已审核', [1 => 'triage', 2 => 'acceptance', 3 => 'completed']);
        $this->assertSame('applied', $applied->status);
        $this->assertCount(3, $applied->provenance['migration_snapshot']);
        $this->assertSame(8, ProjectFlowItem::count());
        $this->assertSame('triage', ProjectFlowItem::find(ProjectTask::find(1)->flow_item_id)->workflow_key);
        $this->assertNotNull(ProjectTaskAutomation::whereTaskId(1)->first());
    }

    public function test_column_removal_requires_a_reviewed_destination_and_preserves_every_task(): void
    {
        $this->managed();
        DB::table('project_columns')->insert(['id' => 2, 'project_id' => 1, 'name' => '运维', 'sort' => 1]);
        DB::table('project_tasks')->insert([
            ['id' => 2, 'column_id' => 1, 'archived_at' => now(), 'deleted_at' => null],
            ['id' => 3, 'column_id' => 1, 'archived_at' => null, 'deleted_at' => now()],
        ]);
        $project = Project::findOrFail(1);
        $base = (int) $project->automation_config_id;
        $version = ProjectAutomation::propose($project, $this->configuration(['columns' => ['运维', '产品']]), [], 1, $base);
        $this->assertSame('pending', $version->status);
        $this->rejected(fn () => ProjectAutomation::decide($project, $version->id, 1, true, '调整分类'), '目标分类');
        $this->rejected(fn () => ProjectAutomation::decide($project, $version->id, 1, true, '调整分类', [], [1 => '不存在']), '目标分类');
        $this->assertSame($base, (int) $project->fresh()->automation_config_id);
        $this->assertSame(2, ProjectColumn::count());
        $this->assertSame(3, ProjectTask::withTrashed()->whereColumnId(1)->count());

        $applied = ProjectAutomation::decide($project, $version->id, 1, true, '合并分类并保留所有历史任务', [], [1 => '运维']);

        $this->assertSame('applied', $applied->status);
        $this->assertSame(['运维', '产品'], ProjectColumn::orderBy('sort')->pluck('name')->all());
        $this->assertSame(2, ProjectColumn::whereName('运维')->value('id'));
        $this->assertNotNull(ProjectColumn::withTrashed()->findOrFail(1)->deleted_at);
        $this->assertSame(3, ProjectTask::withTrashed()->whereColumnId(2)->count());
        $this->assertSame(2, ProjectTask::count());
        $this->assertNotNull(ProjectTask::findOrFail(2)->archived_at);
        $this->assertNotNull(ProjectTask::withTrashed()->findOrFail(3)->deleted_at);
        $this->assertCount(2, $applied->provenance['column_snapshot']);
        $this->assertSame('运维', $applied->provenance['column_mapping'][1]);
    }

    public function test_column_reordering_needs_review_and_empty_removed_columns_do_not_delete_tasks(): void
    {
        $this->managed();
        $project = Project::findOrFail(1);
        $added = ProjectAutomation::propose($project, $this->configuration(['columns' => ['研发', '产品', '运维']]), [], 1, $project->automation_config_id);
        $version = ProjectAutomation::propose($project->fresh(), $this->configuration(['columns' => ['产品', '研发']]), [], 1, $added->id);
        $this->assertSame('pending', $version->status);

        ProjectAutomation::decide($project, $version->id, 1, true, '移除空分类并调整顺序');

        $this->assertSame(['产品', '研发'], ProjectColumn::orderBy('sort')->pluck('name')->all());
        $this->assertSame([0, 1], ProjectColumn::orderBy('sort')->pluck('sort')->all());
        $this->assertSame(1, ProjectTask::count());
        $this->assertSame(1, ProjectTask::findOrFail(1)->column_id);
        $snapshot = collect(ProjectAutomationVersion::findOrFail($version->id)->provenance['column_snapshot'])->keyBy('name');
        $this->assertSame(0, $snapshot['研发']['sort']);
        $this->assertSame(1, $snapshot['产品']['sort']);
    }

    public function test_workbench_limits_current_proposals_only_and_preserves_review_order(): void
    {
        $this->managed();
        $project = Project::findOrFail(1);
        $base = (int) $project->automation_config_id;
        $proposal = $this->configuration(['goal' => '待确认的交付目标']);
        for ($i = 0; $i < 50; $i++) {
            ProjectAutomation::propose($project, $proposal, [], 1, $base);
        }
        $added = ProjectAutomation::propose($project, $this->configuration(['columns' => ['研发', '运维']]), [], 1, $base);
        $this->assertSame('applied', $added->status);
        $this->assertTrue(ProjectAutomation::pendingReviews(1)->isEmpty());

        $ids = [];
        for ($i = 0; $i < 51; $i++) {
            $ids[] = ProjectAutomation::propose($project, $proposal, [], 1, $added->id)->id;
        }
        $this->assertSame(array_slice($ids, 0, 50), ProjectAutomation::pendingReviews(1)->modelKeys());
        $this->assertSame(array_reverse($ids), ProjectAutomation::versionHistory(1, 1)->modelKeys());
        $this->assertSame(array_slice(array_reverse($ids), 0, 30), ProjectAutomation::versionHistory(1, 2)->modelKeys());
        ProjectAutomation::decide($project, $ids[0], 1, false, '目标需要补充');
        $this->assertSame(array_slice($ids, 1), ProjectAutomation::pendingReviews(1, 1)->modelKeys());
        $this->assertSame(array_reverse(array_slice($ids, 1)), ProjectAutomation::versionHistory(1, 1)->modelKeys());
        $this->assertSame(100, ProjectAutomationVersion::where('status', 'pending')->count());
    }

    public function test_workbench_respects_legacy_baselines_roles_and_project_scope(): void
    {
        $project = Project::findOrFail(1);
        $proposal = ProjectAutomation::propose($project, $this->configuration(), [], 1, 0);
        $this->assertSame([$proposal->id], ProjectAutomation::pendingReviews(1)->modelKeys());
        $this->assertTrue(ProjectAutomation::pendingReviews(2)->isEmpty());
        DB::table('project_users')->where('userid', 2)->update(['owner' => 2]);
        $this->assertSame([$proposal->id], ProjectAutomation::pendingReviews(2, 1)->modelKeys());
        $this->assertTrue(ProjectAutomation::pendingReviews(1, 2)->isEmpty());
        RequestContext::save('access_token_project_ids', [2]);
        $this->assertTrue(ProjectAutomation::pendingReviews(1)->isEmpty());
        RequestContext::save('access_token_project_ids', [1]);
        $this->assertSame([$proposal->id], ProjectAutomation::pendingReviews(1)->modelKeys());
        DB::table('projects')->where('id', 1)->update(['archived_at' => now()]);
        $this->assertTrue(ProjectAutomation::pendingReviews(1)->isEmpty());
        DB::table('projects')->where('id', 1)->update(['archived_at' => null, 'deleted_at' => now()]);
        $this->assertTrue(ProjectAutomation::pendingReviews(1)->isEmpty());
    }

    public function test_workbench_filters_before_pagination(): void
    {
        $this->assertSame('pre_', DB::connection()->getTablePrefix());
        $this->assertStringContainsString('pre_latest_run', DB::connection()->getQueryGrammar()->wrap('latest_run.id'));
        $this->managed();
        for ($i = 0; $i < 50; $i++) {
            $taskId = 10 + $i;
            DB::table('project_tasks')->insert(['id' => $taskId, 'project_id' => 1, 'flow_item_id' => 10]);
            DB::table('project_task_users')->insert(['task_id' => $taskId, 'userid' => 2]);
            $task = ProjectTask::findOrFail($taskId);
            $record = TaskAutomation::initialize($task);
            $record->waiting_reason = '等待外部依赖';
            $record->updated_at = now()->addSeconds($i + 1);
            $record->save();
        }
        $runningId = 70;
        DB::table('project_tasks')->insert(['id' => $runningId, 'project_id' => 1, 'flow_item_id' => 10]);
        DB::table('project_task_users')->insert(['task_id' => $runningId, 'userid' => 2]);
        $runningTask = ProjectTask::findOrFail($runningId);
        $runningRecord = TaskAutomation::initialize($runningTask);
        $run = ProjectAgentRun::createInstance([
            'project_id' => 1, 'task_id' => $runningId, 'task_revision' => $runningRecord->revision,
            'requested_by' => 1, 'status' => 'running', 'capabilities' => [], 'expires_at' => now()->addHour(),
        ]);
        $run->save();

        RequestContext::save('auth', User::fillInstance(['userid' => 2]));
        request()->replace(['page' => 1, 'filter' => 'running']);
        $payload = (new TaskAutomationController)->workbench();

        $this->assertSame(1, $payload['ret']);
        $this->assertSame(1, $payload['data']['total']);
        $this->assertSame(1, $payload['data']['last_page']);
        $this->assertSame([$runningId], collect($payload['data']['items'])->pluck('task.id')->all());
        $this->assertSame('running', $payload['data']['filter']);
    }

    public function test_workbench_clamps_page_after_filtered_results_shrink(): void
    {
        $this->managed();
        $runningId = 2;
        DB::table('project_tasks')->insert(['id' => $runningId, 'project_id' => 1, 'flow_item_id' => 10]);
        DB::table('project_task_users')->insert(['task_id' => $runningId, 'userid' => 2]);
        $runningTask = ProjectTask::findOrFail($runningId);
        $record = TaskAutomation::initialize($runningTask);
        ProjectAgentRun::createInstance([
            'project_id' => 1, 'task_id' => $runningId, 'task_revision' => $record->revision,
            'requested_by' => 1, 'status' => 'running', 'capabilities' => [], 'expires_at' => now()->addHour(),
        ])->save();

        RequestContext::save('auth', User::fillInstance(['userid' => 2]));
        request()->replace(['page' => 500, 'filter' => 'running']);
        $payload = (new TaskAutomationController)->workbench();

        $this->assertSame(1, $payload['data']['total']);
        $this->assertSame(1, $payload['data']['page']);
        $this->assertSame(1, $payload['data']['last_page']);
        $this->assertSame([$runningId], collect($payload['data']['items'])->pluck('task.id')->all());
    }

    public function test_workbench_review_filter_uses_actionable_gate_index(): void
    {
        $task = $this->managed();
        TaskDeliveryGate::configure($task, 1, 'solution', 2, 0);

        $indexed = ProjectTaskDeliveryGate::whereTaskId($task->id)->where('kind', 'solution')->firstOrFail();
        $this->assertTrue($indexed->actionable);

        RequestContext::save('auth', User::fillInstance(['userid' => 2]));
        request()->replace(['page' => 1, 'filter' => 'review']);
        $payload = (new TaskAutomationController)->workbench();

        $this->assertSame(1, $payload['data']['total']);
        $this->assertSame([$task->id], collect($payload['data']['items'])->pluck('task.id')->all());
        $this->assertSame(['solution'], $payload['data']['items'][0]['reviews']);
    }

    public function test_legacy_configuration_writes_cannot_bypass_managed_versions(): void
    {
        $this->managed();
        RequestContext::save('auth', User::fillInstance(['userid' => 1]));
        $controller = new ProjectController;
        foreach ([
            ['column__add', ['project_id' => 1, 'name' => '绕过配置']],
            ['column__update', ['column_id' => 1, 'name' => '绕过配置']],
            ['column__remove', ['column_id' => 1]],
            ['sort', ['project_id' => 1, 'only_column' => 1, 'sort' => []]],
            ['task__add', ['project_id' => 1, 'column_id' => '绕过配置']],
            ['update', ['project_id' => 1, 'name' => '绕过版本的名称']],
        ] as [$method, $input]) {
            request()->replace($input);
            $this->rejected(fn () => $controller->$method(), '提交配置变更');
        }
        $this->assertSame('研发', ProjectColumn::findOrFail(1)->name);
        $this->assertSame(1, ProjectColumn::count());
        $this->assertSame(1, ProjectTask::count());
    }

    public function test_legacy_project_without_workflow_migrates_existing_tasks(): void
    {
        DB::table('project_flow_items')->delete();
        DB::table('project_tasks')->where('id', 1)->update(['flow_item_id' => 0]);
        $project = Project::find(1);
        $version = ProjectAutomation::propose($project, $this->configuration(), [], 1, 0);
        ProjectAutomation::decide($project, $version->id, 1, true, '迁移无工作流项目');
        $this->assertSame('triage', ProjectFlowItem::find(ProjectTask::find(1)->flow_item_id)->workflow_key);
    }

    public function test_task_sorting_validates_all_destinations_and_preserves_children(): void
    {
        $this->managed();
        DB::table('project_columns')->insert(['id' => 2, 'project_id' => 1, 'name' => '运维', 'sort' => 1]);
        DB::table('project_tasks')->insert(['id' => 2, 'parent_id' => 1]);
        RequestContext::save('auth', User::fillInstance(['userid' => 1]));
        $project = Project::userProject(1);

        $this->rejected(fn () => TaskAutomation::sortTasks($project, [
            ['id' => 2, 'task' => [1]], ['id' => 999, 'task' => [2]],
        ]), '任务列表不存在');
        $this->assertSame(2, ProjectTask::whereColumnId(1)->count());

        TaskAutomation::sortTasks($project, [['id' => 2, 'task' => [1]]]);
        $this->assertSame(2, ProjectTask::whereColumnId(2)->count());
        $this->assertSame(0, ProjectTask::findOrFail(1)->sort);

        DB::table('project_task_automations')->where('task_id', 1)->update(['paused' => true]);
        $this->agent();
        $this->rejected(fn () => TaskAutomation::sortTasks($project, [['id' => 1, 'task' => [1]]]), '任务自动化已暂停');
        $this->assertSame(2, ProjectTask::whereColumnId(2)->count());
    }

    public function test_removed_columns_cannot_be_used_by_stale_task_writers(): void
    {
        $task = $this->managed();
        DB::table('project_columns')->where('id', 1)->update(['deleted_at' => now()]);

        $this->rejected(fn () => \App\Models\AbstractModel::transaction(
            fn () => ProjectAutomation::lockTaskColumn(1, 1)
        ), '任务列表不存在');
        $this->rejected(fn () => $task->moveTask(1, 1), '任务列表不存在');
        $this->rejected(fn () => $task->updateTask(['column_id' => 1]), '任务列表不存在');
        $this->assertSame(1, ProjectTask::count());
    }

    public function test_cross_project_copying_cannot_carry_automation_into_another_project(): void
    {
        $this->managed();
        DB::table('projects')->insert([['id' => 2], ['id' => 3]]);
        $managed = Project::findOrFail(1);
        $legacy = Project::findOrFail(2);

        $this->rejected(fn () => ProjectAutomation::assertTaskTransfer($managed, $legacy, true), '跨项目复制');
        $this->rejected(fn () => ProjectAutomation::assertTaskTransfer($legacy, $managed, true), '跨项目复制');
        $this->rejected(fn () => ProjectAutomation::assertTaskTransfer($managed, $legacy), '跨项目移动');
        ProjectAutomation::assertTaskTransfer($managed, $managed, true);
        ProjectAutomation::assertTaskTransfer($legacy, Project::findOrFail(3), true);
        $this->assertSame(1, ProjectTask::count());
    }

    public function test_reconciler_obeys_leases_retries_and_preserves_new_requests(): void
    {
        $this->withTarget();
        $http = new \Illuminate\Http\Client\Factory;
        $http->preventStrayRequests();
        $http->fake(['*' => Http::response([], 503)]);
        Http::swap($http);
        $this->assertFalse(ProjectAutomationReconciler::process(1));
        $job = DB::table('project_evidence_syncs')->where('task_id', 1)->first();
        $this->assertSame(1, (int) $job->attempts);
        $this->assertNull($job->lease_until);
        $this->assertFalse(ProjectAutomationReconciler::process(1));
        ProjectAutomationReconciler::enqueue(1);
        DB::table('project_evidence_syncs')->where('task_id', 1)->update(['lease_until' => now()->addMinute()]);
        $this->assertFalse(ProjectAutomationReconciler::process(1));
        DB::table('project_evidence_syncs')->where('task_id', 1)->update(['lease_until' => null]);
        Http::fake(function () {
            ProjectAutomationReconciler::enqueue(1);
            return Http::response([], 503);
        });
        ProjectAutomationReconciler::process(1);
        $job = DB::table('project_evidence_syncs')->where('task_id', 1)->first();
        $this->assertSame(0, (int) $job->attempts);
        $this->assertNull($job->lease_until);
        $this->assertLessThanOrEqual(now()->toDateTimeString(), $job->next_at);
    }

    public function test_failed_github_reconciliation_blocks_previously_passed_evidence(): void
    {
        $task = $this->withTarget();
        $this->fakeGitHub();
        TaskDeliveryEvidence::github($task);
        $record = TaskAutomation::current($task);
        $this->assertSame([], TaskAutomation::missingEvidence($record));

        $http = new \Illuminate\Http\Client\Factory;
        $http->preventStrayRequests();
        $http->fake(['*' => Http::response([], 503)]);
        Http::swap($http);
        $this->assertTrue(ProjectTaskDeliveryGate::where('kind', 'acceptance')->sole()->actionable);
        $this->assertFalse(ProjectAutomationReconciler::process((int) $task->id));
        $this->assertFalse(ProjectTaskDeliveryGate::where('kind', 'acceptance')->sole()->actionable);
        $this->assertSame('unverified', TaskDeliveryEvidence::assessment($record)['evidence']['ci']['status']);

        $this->assertSame(['pr', 'ci'], TaskAutomation::missingEvidence($record->fresh()));
        $gate = $task->fresh()->delivery_gates['acceptance'];
        $this->rejected(fn () => TaskDeliveryGate::decide($task, 1, 'acceptance', $gate['revision'], 'approved', '核验期间不应通过'), '证据齐全');

        ProjectAutomationReconciler::enqueue((int) $task->id);
        $this->assertSame(['pr', 'ci'], TaskAutomation::missingEvidence($record->fresh()));
        $this->fakeGitHub();
        $this->assertTrue(ProjectAutomationReconciler::process((int) $task->id));
        $this->assertSame([], TaskAutomation::missingEvidence($record->fresh()));
        $this->assertNull($record->fresh()->waiting_reason);
        $this->assertNull($record->fresh()->next_review_at);
        $this->assertSame(4, ProjectDeliveryEvidence::whereTaskId($task->id)->count());
        $this->assertTrue(ProjectTaskDeliveryGate::where('kind', 'acceptance')->sole()->actionable);
    }

    public function test_repeated_github_snapshot_can_restore_a_previous_success(): void
    {
        $task = $this->withTarget();
        $this->fakeGitHub();
        TaskDeliveryEvidence::github($task);
        $this->fakeGitHub(true, 'failure');
        TaskDeliveryEvidence::github($task);
        $this->assertSame(['ci'], TaskAutomation::missingEvidence(TaskAutomation::current($task)));

        $this->fakeGitHub();
        TaskDeliveryEvidence::github($task);

        $this->assertSame([], TaskAutomation::missingEvidence(TaskAutomation::current($task)));
        $this->assertSame(6, ProjectDeliveryEvidence::whereTaskId($task->id)->count());
    }

    public function test_webhook_enqueues_every_matching_task_beyond_fifty(): void
    {
        $this->withTarget();
        for ($id = 2; $id <= 55; $id++) {
            DB::table('project_tasks')->insert(['id' => $id]);
            $copy = ProjectTaskAutomation::whereTaskId(1)->first()->replicate();
            $copy->task_id = $id;
            $copy->save();
        }
        config()->set('dootask.project_automation.github_secret', 'github-test-secret');
        $body = json_encode(['repository' => ['full_name' => 'yeying-community/project'], 'number' => 21]);
        $request = Request::create('/api/project/integration/github', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_GITHUB_EVENT' => 'pull_request',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, 'github-test-secret'),
        ], $body);
        $this->assertCount(55, TaskDeliveryEvidence::githubWebhook($request));
        $this->assertSame(55, DB::table('project_evidence_syncs')->count());
    }

    public function test_system_audit_identity_does_not_impersonate_a_human(): void
    {
        $task = $this->managed();
        RequestContext::save('project_automation_actor', 'system');
        $event = TaskAutomation::event($task, 'test.system', []);
        $this->assertSame('system', $event->actor_type);
        $this->assertSame(0, (int) $event->actor_id);
    }

    public function test_task_scope_checks_allow_cross_project_move_only_with_both_projects(): void
    {
        DB::table('projects')->insert(['id' => 2]);
        DB::table('project_users')->insert(['project_id' => 2, 'userid' => 2, 'owner' => 1]);
        $token = AutomationToken::fillInstance(['id' => 5, 'userid' => 2, 'project_ids' => [1, 2]]);
        $move = Request::create('/api/project/task/move', 'GET', ['task_id' => 1, 'project_id' => 2]);
        AutomationTokenService::authorizeStandardRequest($token, $move);
        $this->assertTrue(true);
        $mismatch = Request::create('/api/project/execution/one', 'GET', ['task_id' => 1, 'project_id' => 2]);
        $this->rejected(fn () => AutomationTokenService::authorizeStandardRequest($token, $mismatch), '项目范围不匹配');
    }
}
