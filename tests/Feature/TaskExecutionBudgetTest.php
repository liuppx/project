<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Http\Controllers\Api\TaskAutomationController;
use App\Models\AutomationToken;
use App\Models\ProjectAgentRun;
use App\Models\ProjectAutomationVersion;
use App\Models\ProjectFlowItem;
use App\Models\ProjectLifecycleEvent;
use App\Models\ProjectTask;
use App\Module\ProjectAutomationSchema;
use App\Module\TaskAgentExecution;
use App\Module\TaskAutomation;
use App\Module\TaskExecutionBudget;
use App\Module\TaskExecutionObservation;
use App\Services\AutomationTokenService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ProjectDeliveryDatabase;
use Tests\TestCase;

class TaskExecutionBudgetTest extends TestCase
{
    use ProjectDeliveryDatabase;

    private function managed(array $budget = []): ProjectTask
    {
        $version = ProjectAutomationVersion::createInstance([
            'project_id' => 1, 'base_version' => 0, 'created_by' => 1, 'status' => 'applied',
            'configuration' => ['repository' => 'yeying-community/project', 'acceptance' => ['通过隔离回归']],
            'provenance' => ['source' => 'test'],
        ]);
        $version->save();
        DB::table('projects')->where('id', 1)->update(['automation_config_id' => $version->id]);
        DB::table('project_flow_items')->delete();
        $ids = array_combine(array_keys(ProjectAutomationSchema::STATES), range(10, 17));
        foreach (ProjectAutomationSchema::workflow($ids) as $node) {
            $node['turns'] = json_encode($node['turns']);
            $node['userids'] = json_encode($node['userids']);
            DB::table('project_flow_items')->insert($node + ['project_id' => 1, 'flow_id' => 1]);
        }
        DB::table('project_tasks')->where('id', 1)->update(['flow_item_id' => $ids['triage']]);
        $task = ProjectTask::findOrFail(1);
        TaskAutomation::initialize($task);
        if ($budget) {
            TaskAutomation::plan($task, ['budget' => $budget, 'reason' => '为本轮执行设定可审计额度'], 1);
        }
        return $task->fresh();
    }

    private function agent(int $id = 5): AutomationToken
    {
        $token = AutomationToken::fillInstance(['id' => $id, 'userid' => 2, 'project_ids' => [1]]);
        request()->attributes->set('automation_token', $token);
        return $token;
    }

    private function claim(ProjectTask $task, array $control = []): array
    {
        $run = TaskAgentExecution::request($task, (int) TaskAutomation::current($task)->revision);
        return TaskAgentExecution::claim($task, (int) $run->id, $this->agent(), ['client' => 'test-runtime'], 'claim-' . $run->id,
            $control ?: ['version' => 1, 'deadline' => true, 'stop_receipts' => true, 'usage_metrics' => ['total_tokens', 'cost_microusd']]);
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

    private function observe(ProjectTask $task, array $claim, array $payload): ProjectAgentRun
    {
        return TaskExecutionObservation::record($task, (int) $claim['run']->id, $this->agent(), $claim['observation_secret'], $payload);
    }

    private function stopped(string $reason = 'process_completed'): array
    {
        return ['reason' => $reason, 'host_interrupt' => 'unavailable', 'process_group_exited' => true, 'exit_code' => 0];
    }

    public function test_budget_is_optional_and_existing_tasks_keep_their_ttl(): void
    {
        $this->travelTo(now()->startOfSecond());
        $task = $this->managed();
        $run = TaskAgentExecution::request($task, 1);
        $summary = TaskExecutionBudget::summary($task, TaskAutomation::current($task));
        $this->assertFalse($summary['enabled']);
        $this->assertSame([], $summary['request_blockers']);
        $this->assertSame(1, $summary['usage']['runs']);
        $this->assertSame(0, $summary['usage']['total_tokens']);
        $this->assertEquals(1800, now()->diffInSeconds($run->expires_at));
    }

    public function test_budget_plan_preserves_unknowns_and_agent_cannot_raise_or_remove_limits(): void
    {
        $task = $this->managed(['max_runs' => 3, 'max_runtime_seconds' => 120]);
        $this->agent();
        $tightened = TaskAutomation::plan($task, ['budget' => ['max_runs' => 2], 'reason' => '缩小本轮自动执行范围'], 2);
        $this->assertSame(2, $tightened->policy['budget']['max_runs']);
        $this->assertSame(120, $tightened->policy['budget']['max_runtime_seconds']);
        $this->assertNull($tightened->policy['budget']['max_total_tokens']);
        $this->rejected(fn () => TaskAutomation::plan($task, ['budget' => ['max_runs' => 3], 'reason' => '尝试自动续额'], 3), '实际审核人');
        $this->rejected(fn () => TaskAutomation::plan($task, ['budget' => ['max_runs' => null], 'reason' => '尝试移除上限'], 3), '实际审核人');
        request()->attributes->remove('automation_token');
        $raised = TaskAutomation::plan($task, ['budget' => ['max_runs' => 4], 'reason' => '负责人确认增加额度'], 3);
        $this->assertSame(4, $raised->policy['budget']['max_runs']);
    }

    public function test_run_limit_is_cumulative_across_task_revisions_and_cancelled_queues(): void
    {
        $task = $this->managed(['max_runs' => 1]);
        $run = TaskAgentExecution::request($task, 2);
        TaskAutomation::contentChanged($task);
        $this->assertSame('cancelled', $run->fresh()->status);
        $this->rejected(fn () => TaskAgentExecution::request($task, 3), '执行预算');
        $this->assertSame(1, ProjectAgentRun::whereTaskId($task->id)->count());
    }

    public function test_budget_input_rejects_unknown_fields_coercions_and_overflow(): void
    {
        $task = $this->managed();
        foreach ([null, false, '120', ['max_runs' => 0], ['max_runs' => true], ['max_runs' => 1.0],
            ['max_runs' => '2'], ['max_runtime_seconds' => -1], ['max_runtime_seconds' => 2_592_001],
            ['max_total_tokens' => TaskExecutionBudget::MAX_COUNTER + 1], ['verified_cost' => 0],
            ['max_cost_microusd' => ['secret' => 'private-value']]] as $budget) {
            $this->rejected(fn () => TaskAutomation::plan($task, ['budget' => $budget, 'reason' => '拒绝无效额度'], 1), '执行预算');
            $this->assertSame(1, (int) TaskAutomation::current($task)->revision);
        }
    }

    public function test_budgeted_claim_requires_explicit_control_and_required_usage_capabilities(): void
    {
        $task = $this->managed(['max_total_tokens' => 100]);
        $run = TaskAgentExecution::request($task, 2);
        $token = $this->agent();
        $claim = fn ($control) => TaskAgentExecution::claim($task, $run->id, $token, ['client' => 'runtime'], 'capability-claim', $control);
        $this->rejected(fn () => $claim([]), '截止时间');
        foreach ([['version' => '1'], ['version' => 1, 'deadline' => true, 'stop_receipts' => true, 'usage_metrics' => [['private']]]] as $invalid) {
            $this->rejected(fn () => $claim($invalid), '控制能力格式无效');
        }
        $this->rejected(fn () => $claim(['version' => 1, 'deadline' => true, 'stop_receipts' => true, 'usage_metrics' => []]), '用量读取能力');
        $this->assertSame('queued', $run->fresh()->status);
        $this->assertNull($run->fresh()->started_at);
    }

    public function test_claim_returns_distinct_recoverable_secrets_and_hides_their_hashes(): void
    {
        $task = $this->managed();
        $claim = $this->claim($task);
        $run = $claim['run'];
        $retry = TaskAgentExecution::claim($task, $run->id, $this->agent(), ['client' => 'ignored-retry'], 'claim-' . $run->id);
        $this->assertSame($claim['run_secret'], $retry['run_secret']);
        $this->assertSame($claim['observation_secret'], $retry['observation_secret']);
        $this->assertNotSame($claim['run_secret'], $claim['observation_secret']);
        $this->assertSame(hash('sha256', $claim['observation_secret']), $run->fresh()->observation_secret_hash);
        $this->assertSame($run->expires_at->toIso8601String(), $run->toArray()['expires_at']);
        $this->assertSame($run->started_at->toIso8601String(), $run->toArray()['started_at']);
        foreach (['secret_hash', 'claim_request_hash', 'observation_secret_hash', 'observation_payload_hash'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $run->toArray());
        }
    }

    public function test_queue_time_is_not_charged_and_claim_deadline_uses_remaining_runtime(): void
    {
        $this->travelTo(now()->startOfSecond());
        $task = $this->managed(['max_runtime_seconds' => 120]);
        $run = TaskAgentExecution::request($task, 2);
        $this->travel(30)->seconds();
        $claim = $this->claim($task);
        $this->assertSame($run->id, $claim['run']->id);
        $this->assertEquals(120, now()->diffInSeconds($claim['run']->expires_at));
        $this->travel(50)->seconds();
        $summary = TaskExecutionBudget::summary($task, TaskAutomation::current($task));
        $this->assertSame(50, $summary['usage']['runtime_seconds']);
        $this->observe($task, $claim, ['sequence' => 1, 'stop' => $this->stopped()]);
        TaskAgentExecution::report($task, $run->id, $this->agent(), $claim['run_secret'], 'failed', '完成本轮受限尝试', 'runtime-finished');
        $this->travel(100)->seconds();
        $retry = $this->claim($task);
        $this->assertEquals(70, now()->diffInSeconds($retry['run']->expires_at));
        $this->assertSame(70, $retry['run']->capabilities['budget']['run_limits']['runtime_seconds']);
    }

    public function test_runtime_expiry_cannot_be_bypassed_by_a_new_revision_or_human_request(): void
    {
        $this->travelTo(now()->startOfSecond());
        $task = $this->managed(['max_runtime_seconds' => 60]);
        $claim = $this->claim($task);
        $this->travel(60)->seconds();
        $this->rejected(fn () => TaskAgentExecution::report($task, $claim['run']->id, $this->agent(), $claim['run_secret'], 'succeeded', '迟到报告', 'late-budget'), '未获授权');
        request()->attributes->remove('automation_token');
        TaskAutomation::contentChanged($task);
        $this->observe($task, $claim, ['sequence' => 1, 'stop' => $this->stopped('run_expired')]);
        request()->attributes->remove('automation_token');
        $this->rejected(fn () => TaskAgentExecution::request($task, 3), '执行预算');
        $this->assertSame(60, TaskExecutionBudget::summary($task, TaskAutomation::current($task))['usage']['runtime_seconds']);
    }

    public function test_usage_is_monotonic_idempotent_bounded_and_never_billing_verified(): void
    {
        $task = $this->managed();
        $claim = $this->claim($task);
        $eventCount = ProjectLifecycleEvent::count();
        $payload = ['sequence' => 1, 'usage' => ['total_tokens' => 25, 'cost_microusd' => 10]];
        $first = $this->observe($task, $claim, $payload);
        $this->observe($task, $claim, $payload);
        $this->assertSame($eventCount, ProjectLifecycleEvent::count());
        $this->assertSame(1, $first->fresh()->observation_sequence);
        $this->assertSame('client_reported', $first->observation['usage_source']);
        $this->assertFalse($first->observation['billing_verified']);
        $this->rejected(fn () => $this->observe($task, $claim, ['sequence' => 1, 'usage' => ['total_tokens' => 26]]), '序号');
        $this->rejected(fn () => $this->observe($task, $claim, ['sequence' => 3, 'usage' => ['total_tokens' => 26]]), '序号');
        $this->rejected(fn () => $this->observe($task, $claim, ['sequence' => 2, 'usage' => ['total_tokens' => 24]]), '不能减少');
        $this->rejected(fn () => $this->observe($task, $claim, ['sequence' => 2, 'usage' => ['cost_microusd' => null]]), '不能减少');
        $second = $this->observe($task, $claim, ['sequence' => 2, 'usage' => ['total_tokens' => 30]]);
        $this->assertSame(30, $second->total_tokens);
        $this->assertSame(10, $second->cost_microusd);
    }

    public function test_unknown_usage_blocks_new_runs_until_final_receipt_and_measurement_arrive(): void
    {
        $task = $this->managed(['max_total_tokens' => 100]);
        $claim = $this->claim($task);
        TaskAgentExecution::report($task, $claim['run']->id, $this->agent(), $claim['run_secret'], 'failed', '本轮停止，等待用量回执', 'usage-pending');
        $summary = TaskExecutionBudget::summary($task, TaskAutomation::current($task));
        $this->assertNull($summary['usage']['total_tokens']);
        $this->assertSame(0, $summary['usage']['reported_total_tokens']);
        $this->assertContains('total_tokens_unknown', $summary['request_blockers']);
        $this->assertContains('process_exit_unconfirmed', $summary['request_blockers']);
        $this->rejected(fn () => TaskAgentExecution::request($task, 2), '执行预算');
        $this->observe($task, $claim, ['sequence' => 1, 'usage' => ['total_tokens' => 40, 'cost_microusd' => null],
            'usage_final' => true, 'stop' => $this->stopped()]);
        $retry = $this->claim($task);
        $this->assertSame(60, $retry['run']->capabilities['budget']['run_limits']['total_tokens']);
    }

    public function test_token_exhaustion_revokes_status_writes_but_retains_the_stop_observation_channel(): void
    {
        $task = $this->managed(['max_total_tokens' => 100]);
        $claim = $this->claim($task);
        $run = $this->observe($task, $claim, ['sequence' => 1, 'usage' => ['total_tokens' => 100]]);
        $this->assertSame('cancelled', $run->status);
        $this->assertNull($run->secret_hash);
        $this->assertNotNull($run->observation_secret_hash);
        $this->rejected(fn () => TaskAgentExecution::report($task, $run->id, $this->agent(), $claim['run_secret'], 'running', '尝试超额执行', 'over-budget-report'), '未获授权');
        $this->observe($task, $claim, ['sequence' => 2, 'usage' => ['total_tokens' => 102, 'cost_microusd' => null],
            'usage_final' => true, 'stop' => $this->stopped('budget_tokens')]);
        $this->rejected(fn () => TaskAgentExecution::request($task, 2), '执行预算');
        request()->attributes->remove('automation_token');
        TaskAutomation::plan($task, ['budget' => ['max_total_tokens' => 200], 'reason' => '负责人确认续额'], 2);
        $retry = $this->claim($task);
        $this->assertSame(98, $retry['run']->capabilities['budget']['run_limits']['total_tokens']);
    }

    public function test_cost_limits_keep_unknown_costs_and_client_reported_estimates_separate(): void
    {
        $task = $this->managed(['max_cost_microusd' => 50]);
        $claim = $this->claim($task);
        $this->observe($task, $claim, ['sequence' => 1, 'usage' => ['total_tokens' => 5]]);
        $summary = TaskExecutionBudget::summary($task, TaskAutomation::current($task));
        $this->assertNull($summary['usage']['cost_microusd']);
        $this->assertNull($summary['remaining']['cost_microusd']);
        $run = $this->observe($task, $claim, ['sequence' => 2, 'usage' => ['cost_microusd' => 50]]);
        $this->assertSame('cancelled', $run->status);
        $this->assertFalse($run->observation['billing_verified']);
    }

    public function test_pause_keeps_only_the_scoped_observation_channel_and_cannot_be_undone_by_a_receipt(): void
    {
        $task = $this->managed(['max_runs' => 3]);
        $claim = $this->claim($task);
        $originalFlow = $task->fresh()->flow_item_id;
        request()->attributes->remove('automation_token');
        TaskAgentExecution::pause($task, 2, true, '人工接管并停止本机执行');
        $token = $this->agent();
        $this->rejected(fn () => TaskExecutionObservation::record($task, $claim['run']->id, $token, $claim['run_secret'], ['sequence' => 1, 'stop' => $this->stopped()]), '未获授权');
        $this->rejected(fn () => TaskExecutionObservation::record($task, $claim['run']->id, $this->agent(6), $claim['observation_secret'], ['sequence' => 1, 'stop' => $this->stopped()]), '未获授权');
        $run = $this->observe($task, $claim, ['sequence' => 1, 'stop' => $this->stopped('project_paused')]);
        $this->assertSame('cancelled', $run->status);
        $this->assertNull($run->secret_hash);
        $this->assertNotNull($run->process_exit_reported_at);
        $this->assertTrue(TaskAutomation::current($task)->paused);
        $this->assertSame($originalFlow, $task->fresh()->flow_item_id);
        $this->assertNull($task->fresh()->complete_at);
        $this->assertSame('pending', $task->fresh()->delivery_gates['acceptance']['status']);
    }

    public function test_observation_secret_cannot_be_used_to_report_status(): void
    {
        $task = $this->managed();
        $claim = $this->claim($task);
        $this->rejected(fn () => TaskAgentExecution::report($task, $claim['run']->id, $this->agent(), $claim['observation_secret'], 'succeeded', '观察凭据不能推进状态', 'wrong-channel'), '未获授权');
    }

    public function test_final_usage_accepts_identical_stop_fields_after_database_json_key_reordering(): void
    {
        $task = $this->managed();
        $claim = $this->claim($task);
        $stop = $this->stopped();
        $run = $this->observe($task, $claim, ['sequence' => 1, 'stop' => $stop]);
        $observation = $run->observation;
        // MySQL JSON columns may return object fields in a different order.
        $observation['stop'] = array_reverse($stop, true);
        DB::table('project_agent_runs')->whereId($run->id)->update(['observation' => json_encode($observation)]);
        $eventCount = ProjectLifecycleEvent::count();

        $settled = $this->observe($task, $claim, [
            'sequence' => 2, 'usage' => ['total_tokens' => 12, 'cost_microusd' => null],
            'usage_final' => true, 'stop' => $stop,
        ]);

        $this->assertSame(12, $settled->total_tokens);
        $this->assertNotNull($settled->usage_finalized_at);
        $this->assertSame($eventCount, ProjectLifecycleEvent::count());
    }

    public function test_observation_window_is_bounded_even_for_a_cancelled_run(): void
    {
        $this->travelTo(now()->startOfSecond());
        $task = $this->managed();
        $claim = $this->claim($task);
        $this->travelTo($claim['run']->expires_at->copy()->addDays(7));
        $this->rejected(fn () => $this->observe($task, $claim, ['sequence' => 1, 'stop' => $this->stopped()]), '已失效');
    }

    public function test_final_stop_receipt_is_immutable_and_only_allows_a_terminal_status_report(): void
    {
        $task = $this->managed();
        $claim = $this->claim($task);
        $payload = ['sequence' => 1, 'stop' => $this->stopped()];
        $run = $this->observe($task, $claim, $payload);
        $eventCount = ProjectLifecycleEvent::count();
        $this->observe($task, $claim, $payload);
        $this->assertSame($eventCount, ProjectLifecycleEvent::count());
        $this->rejected(fn () => $this->observe($task, $claim, ['sequence' => 2, 'stop' => $this->stopped()]), '退出回执已确认');
        $this->rejected(fn () => TaskAgentExecution::report($task, $run->id, $this->agent(), $claim['run_secret'], 'running', '尝试重放命令', 'after-process-exit'), '回报终态');
        $completed = TaskAgentExecution::report($task, $run->id, $this->agent(), $claim['run_secret'], 'succeeded', '本轮完成，等待审核', 'valid-terminal-report');
        $this->assertSame('succeeded', $completed->status);
        $this->assertNull($task->fresh()->complete_at);
    }

    public function test_observation_payload_rejects_private_data_type_coercions_and_false_verification_claims(): void
    {
        $task = $this->managed();
        $claim = $this->claim($task);
        foreach ([
            ['sequence' => '1', 'usage' => ['total_tokens' => 1]],
            ['sequence' => 1, 'usage' => ['total_tokens' => -1]],
            ['sequence' => 1, 'usage' => ['total_tokens' => true]],
            ['sequence' => 1, 'usage' => ['total_tokens' => 1.0]],
            ['sequence' => 1, 'usage' => ['cost_microusd' => TaskExecutionBudget::MAX_COUNTER + 1]],
            ['sequence' => 1, 'usage' => ['total_tokens' => 1, 'billing_verified' => true]],
            ['sequence' => 1, 'usage' => ['source' => 'provider_verified']],
            ['sequence' => 1, 'prompt' => 'private-prompt'],
            ['sequence' => 1, 'stop' => array_replace($this->stopped(), ['process_group_exited' => 'true'])],
            ['sequence' => 1, 'stop' => array_replace($this->stopped(), ['reason' => 'private-command'])],
            ['sequence' => 1, 'stop' => $this->stopped() + ['raw_output' => 'private-process-output']],
            ['sequence' => 1, 'usage' => ['total_tokens' => 1], 'usage_final' => true],
            ['sequence' => 1, 'usage' => ['total_tokens' => 1, 'cost_microusd' => null], 'usage_final' => 'true'],
        ] as $payload) {
            $this->rejected(fn () => $this->observe($task, $claim, $payload), '格式无效');
        }
        $this->assertSame(0, $claim['run']->fresh()->observation_sequence);
    }

    public function test_partial_usage_after_exit_stays_unknown_until_final_usage_is_settled(): void
    {
        $task = $this->managed(['max_total_tokens' => 100]);
        $claim = $this->claim($task);
        $this->observe($task, $claim, ['sequence' => 1, 'usage' => ['total_tokens' => 20]]);
        $this->observe($task, $claim, ['sequence' => 2, 'stop' => $this->stopped()]);
        TaskAgentExecution::report($task, $claim['run']->id, $this->agent(), $claim['run_secret'], 'failed', '等待最终用量', 'pending-settlement');
        $summary = TaskExecutionBudget::summary($task, TaskAutomation::current($task));
        $this->assertSame(20, $summary['usage']['reported_total_tokens']);
        $this->assertNull($summary['usage']['total_tokens']);
        $this->rejected(fn () => TaskAgentExecution::request($task, 2), '执行预算');
        $settlement = ['sequence' => 3, 'usage' => ['total_tokens' => 30, 'cost_microusd' => null], 'usage_final' => true];
        $run = $this->observe($task, $claim, $settlement);
        $this->observe($task, $claim, $settlement);
        $this->assertNotNull($run->usage_finalized_at);
        $this->assertSame('process_completed', $run->observation['stop']['reason']);
        $this->rejected(fn () => $this->observe($task, $claim, ['sequence' => 4, 'usage' => ['total_tokens' => 31]]), '退出回执已确认');
        $this->assertSame(70, $this->claim($task)['run']->capabilities['budget']['run_limits']['total_tokens']);
    }

    public function test_final_usage_requires_process_exit_and_cannot_change_a_saved_stop_receipt(): void
    {
        $task = $this->managed(['max_total_tokens' => 100]);
        $claim = $this->claim($task);
        $usage = ['total_tokens' => 20, 'cost_microusd' => null];
        $this->rejected(fn () => $this->observe($task, $claim, ['sequence' => 1, 'usage' => $usage, 'usage_final' => true]), '进程已退出');
        $this->observe($task, $claim, ['sequence' => 1, 'stop' => $this->stopped('local_signal')]);
        $this->rejected(fn () => $this->observe($task, $claim, ['sequence' => 2, 'usage' => $usage,
            'usage_final' => true, 'stop' => $this->stopped()]), '退出回执已确认');
        $this->assertSame(1, $claim['run']->fresh()->observation_sequence);
    }

    public function test_signed_observation_http_enforces_revocation_membership_and_task_scope_after_archival(): void
    {
        $task = $this->managed(['max_runs' => 3]);
        Schema::create('users', function ($table) {
            $table->unsignedBigInteger('userid')->primary();
            $table->timestamp('disable_at')->nullable();
        });
        DB::table('users')->insert(['userid' => 2]);
        Schema::drop('automation_token_audits');
        (require database_path('migrations/2026_08_06_000001_create_automation_tokens_tables.php'))->up();
        (require database_path('migrations/2026_08_06_000002_create_automation_token_nonces_table.php'))->up();
        $issued = AutomationTokenService::issue(2, 'isolated observation', [1], now()->addDay(), [AutomationToken::SCOPE_AGENT_EXECUTION]);
        $run = TaskAgentExecution::request($task, 2);
        $claim = TaskAgentExecution::claim($task, $run->id, $issued['token'], ['client' => 'signed-test'], 'http-observation',
            ['version' => 1, 'deadline' => true, 'stop_receipts' => true, 'usage_metrics' => []]);
        TaskAgentExecution::pause($task, 2, true, '验证归档后的受限回执');
        DB::table('project_tasks')->whereId($task->id)->update(['archived_at' => now()]);
        $send = function (array $changes = [], ?string $observationSecret = null) use ($task, $run, $issued, $claim) {
            $path = '/api/project/execution/observe';
            $body = json_encode(array_replace(['task_id' => $task->id, 'run_id' => $run->id,
                'observation' => ['sequence' => 1, 'stop' => $this->stopped('project_paused')]], $changes));
            $timestamp = now()->toIso8601String();
            $nonce = bin2hex(random_bytes(16));
            $signature = hash_hmac('sha256', implode("\n", ['POST', $path, '', hash('sha256', $body), $timestamp, $nonce]),
                hash('sha256', $issued['secret_key']));
            return $this->call('POST', $path, [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_YY_AK' => $issued['token']->access_key, 'HTTP_X_YY_TIMESTAMP' => $timestamp,
                'HTTP_X_YY_NONCE' => $nonce, 'HTTP_X_YY_SIGNATURE' => $signature,
                'HTTP_X_YY_OBSERVATION_SECRET' => $observationSecret ?? $claim['observation_secret'],
            ], $body);
        };
        $send([], $claim['run_secret'])->assertOk()->assertJsonPath('ret', 0);
        $send(['run_id' => $run->id + 1])->assertOk()->assertJsonPath('ret', 0);
        DB::table('projects')->insert(['id' => 2, 'userid' => 2]);
        DB::table('project_tasks')->insert(['id' => 2, 'project_id' => 2]);
        $send(['task_id' => 2])->assertOk()->assertJsonPath('ret', 0);
        DB::table('automation_tokens')->whereId($issued['token']->id)->update(['status' => AutomationToken::STATUS_DISABLED]);
        $send()->assertOk()->assertJsonPath('ret', 0);
        DB::table('automation_tokens')->whereId($issued['token']->id)->update(['status' => AutomationToken::STATUS_ACTIVE]);
        DB::table('project_users')->where('project_id', 1)->whereUserid(2)->delete();
        $send()->assertOk()->assertJsonPath('ret', 0);
        DB::table('project_users')->insert(['project_id' => 1, 'userid' => 2, 'owner' => 0]);
        $send()->assertOk()->assertJsonPath('ret', 1)->assertJsonPath('data.status', 'cancelled');
        $this->assertNotNull($run->fresh()->process_exit_reported_at);
        $this->assertTrue(TaskAutomation::current($task)->paused);
    }

    public function test_historical_unmeasured_runs_do_not_acquire_invented_runtime_or_token_usage(): void
    {
        $task = $this->managed(['max_runtime_seconds' => 100, 'max_total_tokens' => 100]);
        $legacy = ProjectAgentRun::createInstance([
            'project_id' => 1, 'task_id' => 1, 'task_revision' => 1, 'requested_by' => 2, 'claimed_by' => 2,
            'status' => 'succeeded', 'capabilities' => [], 'expires_at' => now()->subDay(),
        ]);
        $legacy->save();
        $summary = TaskExecutionBudget::summary($task, TaskAutomation::current($task));
        $this->assertNull($summary['usage']['runtime_seconds']);
        $this->assertNull($summary['usage']['total_tokens']);
        $this->assertSame(1, $summary['usage']['unknown_runtime_runs']);
        $this->rejected(fn () => TaskAgentExecution::request($task, 2), '执行预算');
    }

    public function test_execution_read_exposes_budget_and_server_time_without_observation_credentials(): void
    {
        $task = $this->managed(['max_runs' => 2]);
        $this->claim($task);
        request()->query->set('task_id', $task->id);
        $response = (new TaskAutomationController)->one();
        $this->assertSame(1, $response['ret']);
        $this->assertSame(2, $response['data']['budget']['limits']['max_runs']);
        $this->assertNotEmpty($response['data']['server_time']);
        $json = json_encode($response);
        $this->assertStringNotContainsString('observation_secret', $json);
        $this->assertStringNotContainsString('secret_hash', $json);
    }
}
