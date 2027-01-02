<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Http\Controllers\Api\TaskDeliveryGateController;
use App\Http\Controllers\Api\TaskProposalController;
use App\Models\AutomationToken;
use App\Models\ProjectAutomationVersion;
use App\Models\ProjectTask;
use App\Models\ProjectTaskDeliveryGate;
use App\Models\ProjectTaskProposal;
use App\Models\User;
use App\Module\TaskAutomation;
use App\Module\TaskDeliveryGate;
use App\Module\TaskFollowUp;
use App\Module\TaskProposal;
use App\Module\TaskProposalDocument;
use App\Module\TaskReview;
use App\Module\TaskReviewWorkbench;
use App\Services\RequestContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ProjectDeliveryDatabase;
use Tests\TestCase;

class TaskProposalTest extends TestCase
{
    use ProjectDeliveryDatabase {
        setUp as setUpDelivery;
    }

    protected function setUp(): void
    {
        $this->setUpDelivery();
        Schema::create('project_task_contents', function (Blueprint $table) {
            $table->id();
            $table->integer('task_id');
            $table->integer('project_id');
            $table->text('content');
            $table->timestamps();
        });
        DB::table('project_task_contents')->insert(['task_id' => 1, 'project_id' => 1, 'content' => '用户需要按版本评审',
            'created_at' => '2027-01-01 12:00:00']);
    }

    private function document(): array
    {
        return [
            'schema_version' => 2,
            'background' => '无法区分两轮方案', 'recommendation' => '分批上线', 'options' => ['一次上线', '分批上线'],
            'comparison' => '分批上线可以限制影响范围', 'flow' => ['灰度', '观察', '逐步放量'],
            'change_scope' => ['审核页面'], 'risks' => ['旧版本不显示流程'], 'rollback' => '回退前端版本',
            'estimated_time' => '2 小时', 'estimated_cost' => '约 3 美元', 'acceptance_criteria' => ['允许逐版回看'],
            'test_plan' => ['从时间线检查两个版本'], 'agent' => ['source_tool' => 'codex', 'models' => [['id' => 'example']]],
            'design_scope' => [['repository' => 'org/app', 'document_paths' => ['docs/design.md'],
                'required_checks' => ['upstream/github-actions/test'], 'review_required' => true]],
            'task_binding' => ['project_id' => 1, 'task_id' => 1, 'owners' => [2], 'revision' => null, 'repository' => null,
                'content_sha256' => hash('sha256', '["交付测试",1,"2027-01-01 12:00:00","用户需要按版本评审"]')],
        ];
    }

    private function submit(array $doc, int $revision = 0, int $user = 2): array
    {
        $raw = TaskProposalDocument::encode($doc);
        return TaskProposal::submit(ProjectTask::findOrFail(1), $user, $revision, $raw, hash('sha256', $raw));
    }

    private function denied(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail('The operation must be rejected.');
        } catch (ApiException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    private function identity(int $id, ?array $scopes = null): void
    {
        RequestContext::save('auth', User::fillInstance(['userid' => $id]));
        request()->attributes->remove('automation_token');
        if ($scopes !== null) {
            request()->attributes->set('automation_token', AutomationToken::fillInstance([
                'id' => 8, 'userid' => $id, 'project_ids' => [1], 'scopes' => $scopes,
            ]));
        }
    }

    public function test_signed_submission_is_idempotent_and_only_a_human_can_bind_a_decision_to_the_exact_document(): void
    {
        $task = ProjectTask::findOrFail(1);
        $this->identity(2, []);
        $doc = $this->document();
        $raw = TaskProposalDocument::encode($doc);
        request()->replace(['task_id' => 1, 'revision' => 0, 'document' => $raw, 'sha256' => hash('sha256', $raw)]);
        $submitted = (new TaskProposalController)->submit()['data'];
        $this->assertTrue($submitted['created']);
        $gate = $submitted['gate'];
        $id = $gate['proposal_id'];
        $sha = $gate['proposal_sha256'];
        $this->assertSame(1, $gate['reviewer_id']);
        $this->assertSame(2, $gate['proposal_snapshot']['submitted_by']);
        $this->assertSame(hash('sha256', $raw), $sha);
        $this->assertFalse($this->submit($doc)['created']);
        $this->assertDatabaseCount('project_proposal_alerts', 1);
        $this->assertDatabaseHas('project_proposal_alerts', ['event' => 'submitted', 'recipient_id' => 1]);
        $this->assertCount(1, TaskDeliveryGate::history($task));
        $this->assertTrue(ProjectTaskDeliveryGate::whereTaskId(1)->first()->actionable);
        request()->merge(['reviewer_id' => 2]);
        $this->denied(fn () => (new TaskProposalController)->submit(), '参数错误');
        $this->denied(fn () => TaskDeliveryGate::configure($task, 2, 'solution', 2, 1), '实际审核人');
        $this->identity(1, []);
        $this->denied(fn () => TaskDeliveryGate::decide($task, 1, 'solution', 1, 'approved', '同意', $id, $sha), '实际审核人');
        $this->identity(1);
        foreach ([[null, null], [$id + 1, $sha], [$id, str_repeat('c', 64)]] as [$wrongId, $wrongSha]) {
            $this->denied(fn () => TaskDeliveryGate::decide($task, 1, 'solution', 1, 'approved', '同意', $wrongId, $wrongSha), '完整方案');
        }
        $approved = TaskDeliveryGate::decide($task, 1, 'solution', 1, 'approved', '核对完成', $id, $sha)['solution'];
        $this->assertSame('核对完成', $approved['evidence']);
        $this->assertSame($approved, TaskProposal::detail($task->fresh(), $id)['current_gate']);
        $this->identity(2, []);
        $this->assertSame('approved', $this->submit($doc)['gate']['status']);
        $doc['recommendation'] = '另一个方案';
        $this->denied(fn () => $this->submit($doc, 2), '方案已通过');
        $this->assertCount(2, TaskDeliveryGate::history($task));
        $this->assertSame(1, ProjectTaskProposal::count());
    }

    public function test_rejection_revision_history_and_task_invalidation_keep_the_old_document_immutable(): void
    {
        $task = ProjectTask::findOrFail(1);
        TaskDeliveryGate::configure($task, 2, 'solution', 3, 0);
        $first = $this->document();
        $one = $this->submit($first, 1)['gate'];
        $this->assertSame(3, $one['reviewer_id']);
        $this->identity(3);
        TaskDeliveryGate::decide($task, 3, 'solution', 2, 'rejected', '请给出停止条件', $one['proposal_id'], $one['proposal_sha256']);
        $this->identity(2, []);
        $second = $first;
        $second['rollback'] = '错误率超过 1% 立即停止';
        $this->denied(fn () => $this->submit($second, 2), '关卡已更新');
        $this->denied(fn () => $this->submit($second, 3), '退回意见');
        $second['revision_note'] = '补充错误率阈值';
        $two = $this->submit($second, 3)['gate'];
        $this->assertNotSame($two['proposal_id'], $one['proposal_id']);
        $this->assertSame(3, $two['reviewer_id']);
        $this->assertSame('pending', $two['status']);
        $this->assertSame('', $two['evidence']);
        $this->assertNull(TaskProposal::detail($task->fresh(), $one['proposal_id'])['current_gate']);
        $this->identity(2);
        $task->fresh()->updateTask(['name' => '新需求']);
        $task->refresh();
        $this->assertNull($task->delivery_gates['solution']['proposal_id']);
        $this->assertNull(TaskDeliveryGate::preview($task, 2)['proposal']);
        $this->assertFalse(ProjectTaskDeliveryGate::whereTaskId(1)->first()->actionable);
        $history = TaskDeliveryGate::history($task);
        $this->assertSame(['invalidated', 'submitted', 'decision', 'submitted', 'submitted'], array_column($history, 'action'));
        $this->assertSame('请给出停止条件', $history[2]['evidence']);
        $this->assertSame($one['proposal_id'], $history[2]['proposal_snapshot']['proposal_id']);
        foreach ([$one, $two] as $i => $gate) {
            $snapshot = TaskProposal::detail($task, $gate['proposal_id']);
            $this->assertEquals($i === 0 ? $first : $second, $snapshot['document']);
            $this->assertNull($snapshot['current_gate']);
        }
        $this->denied(fn () => $this->submit($second, 5), '任务已变化');
    }

    public function test_itemized_revision_survives_reassignment_and_requires_exact_answers_until_decision(): void
    {
        $task = ProjectTask::findOrFail(1);
        $first = $this->submit($this->document())['gate'];
        $this->identity(1);
        $decision = ['task_id' => 1, 'kind' => 'solution', 'status' => 'rejected', 'revision' => 1,
            'proposal_id' => $first['proposal_id'], 'proposal_sha256' => $first['proposal_sha256'],
            'feedback_mode' => 'lines', 'evidence' => "给出停止条件\r\n\n　补充验收范围"];
        $decide = function (array $overrides = []) use ($decision) {
            request()->replace($overrides + $decision);
            return (new TaskDeliveryGateController)->decide()['data']['solution'];
        };
        $this->denied(fn () => $decide(['feedback_mode' => 'auto']), '参数错误');
        $this->denied(fn () => $decide(['status' => 'approved']), '退回结构化方案');
        foreach (["1\n1", str_repeat('中', 501), implode("\n", range(1, 13)), '　'] as $text) {
            $this->denied(fn () => $decide(['evidence' => $text]), '每行一条');
        }
        $this->assertCount(1, TaskDeliveryGate::history($task));
        $returned = $decide();
        $this->assertSame($decision['evidence'], $returned['evidence']);
        $request = ['proposal_id' => $first['proposal_id'], 'decision_revision' => 2, 'count' => 2];
        $this->assertSame($request, $returned['revision_request']);
        $preview = TaskDeliveryGate::preview($task->fresh(), 1);
        $reassigned = TaskDeliveryGate::configure($task, 1, 'solution', 3, 2, $preview['preview_id'])['solution'];
        $this->assertSame($request, $reassigned['revision_request']);
        $this->identity(2, []);
        $doc = $this->document();
        $doc['revision_note'] = '补充停止条件，保留验收范围';
        $doc['rollback'] = '错误率超过 1% 时停止';
        $answers = ['proposal_id' => $first['proposal_id'], 'decision_revision' => 2, 'items' => [
            ['request' => '给出停止条件', 'outcome' => 'changed', 'response' => '增加错误率阈值', 'evidence' => '见回滚方案'],
            ['request' => '补充验收范围', 'outcome' => 'retained', 'response' => '仅评审版本回看', 'evidence' => '验收标准第一项'],
        ]];
        $this->denied(fn () => $this->submit($doc, 3), '逐项回应');
        $this->denied(fn () => $this->submit(['revision_note' => '　'] + $doc + ['revision_response' => $answers], 3), '请检查方案字段');
        foreach (['proposal_id' => 555, 'decision_revision' => 3, 'items' => [$answers['items'][0]], 'extra' => true] as $k => $v) {
            $this->denied(fn () => $this->submit($doc + ['revision_response' => [$k => $v] + $answers], 3), '逐项回应');
        }
        foreach (['request' => '补充验收范围', 'outcome' => 'approved', 'response' => '　', 'evidence' => str_repeat('a', 1001),
            'unknown' => '不应发送'] as $key => $value) {
            $bad = $answers;
            $bad['items'][0][$key] = $value;
            $this->denied(fn () => $this->submit($doc + ['revision_response' => $bad], 3), '按原顺序');
        }
        $this->assertSame(1, ProjectTaskProposal::count());
        $doc['revision_response'] = $answers;
        $second = $this->submit($doc, 3)['gate'];
        $this->assertFalse($this->submit($doc, 3)['created']);
        $this->assertSame($request, $second['revision_request']);
        $this->assertSame(3, $second['reviewer_id']);
        $this->assertSame('pending', $second['status']);
        $this->assertStringNotContainsString('增加错误率阈值', json_encode(TaskDeliveryGate::history($task), JSON_UNESCAPED_UNICODE));
        $detail = TaskProposal::detail($task->fresh(), $second['proposal_id']);
        $this->assertTrue($detail['itemized_feedback_available']);
        $this->assertEquals($doc, $detail['document']);
        $this->denied(fn () => $this->submit($this->document(), 4), '逐项回应');
        $doc['revision_response']['items'][1]['response'] = '仍然聚焦版本回看';
        $third = $this->submit($doc, 4)['gate'];
        $this->identity(3);
        $approved = TaskDeliveryGate::decide($task, 3, 'solution', 5, 'approved', '同意保留验收范围',
            $third['proposal_id'], $third['proposal_sha256'])['solution'];
        $this->assertArrayNotHasKey('revision_request', $approved);
        $this->assertEquals($answers, TaskProposal::detail($task->fresh(), $second['proposal_id'])['document']['revision_response']);
    }

    public function test_itemized_feedback_cannot_be_invented_or_carried_to_another_rejection_or_task_revision(): void
    {
        $task = ProjectTask::findOrFail(1);
        $doc = $this->document();
        $response = ['proposal_id' => 1, 'decision_revision' => 2, 'items' => [
            ['request' => '回退条件', 'outcome' => 'changed', 'response' => '已补充', 'evidence' => '回滚方案第一行'],
        ]];
        $this->denied(fn () => $this->submit($doc + ['revision_response' => $response]), '不匹配');
        $this->assertSame(0, ProjectTaskProposal::count());
        $first = $this->submit($doc)['gate'];
        $this->identity(1);
        TaskDeliveryGate::decide($task, 1, 'solution', 1, 'rejected', '回退条件', $first['proposal_id'], $first['proposal_sha256'], true);
        $doc['revision_note'] = '已回应上轮要求';
        $doc['revision_response'] = $response;
        $next = $this->submit($doc, 2)['gate'];
        TaskDeliveryGate::decide($task, 1, 'solution', 3, 'rejected', '回退条件', $next['proposal_id'], $next['proposal_sha256'], true);
        $doc['revision_note'] = '再次调整';
        $this->denied(fn () => $this->submit($doc, 4), '逐项回应');
        $this->identity(2);
        $task->fresh()->updateTask(['name' => '版本变更']);
        $this->assertArrayNotHasKey('revision_request', $task->fresh()->delivery_gates['solution']);
    }

    public function test_review_reassignment_preserves_content_and_an_explicit_human_reopen_withdraws_approval(): void
    {
        $task = ProjectTask::findOrFail(1);
        $gate = $this->submit($this->document())['gate'];
        $preview = TaskDeliveryGate::preview($task->fresh(), 2);
        $this->assertSame($gate['proposal_snapshot'], $preview['proposal']);
        $this->assertTrue($preview['reassign_only']);
        $this->assertSame($gate, TaskDeliveryGate::configure($task, 2, 'solution', 1, 1, $preview['preview_id'])['solution']);
        $this->assertDatabaseCount('project_proposal_alerts', 1);
        $this->denied(fn () => TaskDeliveryGate::configure($task, 2, 'solution', 3, 1), '重新预览');
        TaskDeliveryGate::configure($task, 2, 'solution', 3, 1, $preview['preview_id']);
        $this->assertSame('reassigned', TaskDeliveryGate::history($task)[0]['action']);
        $this->assertSame(3, $task->fresh()->delivery_gates['solution']['reviewer_id']);
        $this->identity(3);
        TaskDeliveryGate::decide($task, 3, 'solution', 2, 'approved', '同意', $gate['proposal_id'], $gate['proposal_sha256']);
        $this->identity(2);
        $preview = TaskDeliveryGate::preview($task->fresh(), 2);
        $this->assertFalse($preview['reassign_only']);
        $reopened = TaskDeliveryGate::configure($task, 2, 'solution', 3, 3, $preview['preview_id'])['solution'];
        $this->assertSame('pending', $reopened['status']);
        $this->assertNull($reopened['decided_by']);
        $this->assertSame($gate['proposal_id'], $reopened['proposal_id']);
        $this->assertSame(['submitted', 'reassigned', 'reopened'],
            DB::table('project_proposal_alerts')->orderBy('id')->pluck('event')->all());
        $this->assertDatabaseHas('project_proposal_alerts', ['event' => 'reassigned', 'recipient_id' => 3]);
    }

    public function test_rich_criteria_and_test_mapping_survive_long_multibyte_decisions(): void
    {
        $doc = $this->document();
        $doc['options'] = [['name' => '灰度', 'tradeoffs' => '降低风险']];
        $doc['comparison'] = [['option' => '灰度', 'reason' => '便于回滚']];
        $doc['acceptance_criteria'] = [['id' => 'AC-1', 'description' => '旧账号仍可登录']];
        $doc['test_plan'] = [['id' => 'T-1', 'kind' => 'e2e', 'acceptance_criteria' => ['AC-1'],
            'expected' => '进入首页', 'case_id' => 'PJ-AUTO-021', 'repository' => 'org/tester']];
        $doc['decision_points'] = ['是否先对内部用户开放'];
        $gate = $this->submit($doc)['gate'];
        $this->identity(1);
        $task = ProjectTask::findOrFail(1);
        $evidence = str_repeat('✅👍', 5000);
        TaskDeliveryGate::decide($task, 1, 'solution', 1, 'approved', $evidence, $gate['proposal_id'], $gate['proposal_sha256']);
        $this->assertLessThan(65536, strlen(DB::table('project_logs')->latest('id')->value('record')));
        $this->assertSame($evidence, TaskDeliveryGate::history($task)[0]['evidence']);
        $this->assertEquals($doc, TaskProposal::detail($task->fresh(), $gate['proposal_id'])['document']);
    }

    public function test_large_documents_stay_out_of_lists_logs_and_events_and_are_scoped_to_visible_tasks(): void
    {
        $doc = $this->document();
        $doc['risks'] = array_fill(0, 18, str_repeat('风险', 500));
        $gate = $this->submit($doc)['gate'];
        $id = $gate['proposal_id'];
        $this->assertLessThan(5000, strlen(DB::table('project_logs')->value('record')));
        $this->assertArrayNotHasKey('document', $gate['proposal_snapshot']);
        $this->assertLessThan(5000, strlen(json_encode(ProjectTask::find(1)->delivery_gates)));
        request()->replace(['task_id' => 1, 'proposal_id' => $id]);
        $this->assertEquals($doc, (new TaskProposalController)->proposal()['data']['document']);
        DB::table('project_tasks')->insert(['id' => 2]);
        request()->merge(['task_id' => 2]);
        $this->denied(fn () => (new TaskProposalController)->proposal(), '不可用');
        request()->merge(['task_id' => 1]);
        DB::table('project_tasks')->where('id', 1)->update(['visibility' => 3]);
        $this->identity(3);
        $this->denied(fn () => (new TaskProposalController)->proposal(), '无任务权限');
        $this->identity(2);
        DB::table('project_task_proposals')->where('id', $id)->update(['document' => '{}']);
        $this->denied(fn () => (new TaskProposalController)->proposal(), '不可用');
        $this->denied(fn () => TaskDeliveryGate::decide(ProjectTask::find(1), 1, 'solution', 1, 'approved', '同意', $id, $gate['proposal_sha256']), '不可用');
    }

    public function test_invalid_input_and_changed_owners_cannot_authorize_a_stale_proposal(): void
    {
        $doc = $this->document();
        $this->denied(fn () => $this->submit($doc, 0, 3), '仅限项目或任务负责人');
        $this->identity(2, [AutomationToken::SCOPE_AGENT_EXECUTION]);
        $this->denied(fn () => $this->submit($doc), '无权调用');
        $this->identity(2);
        foreach ([
            ['flow' => ['单步']], ['flow' => [['label' => '文本'], '结束']], ['risks' => []],
            ['document_url' => 'javascript:alert(1)'], ['agent' => ['session_secret' => 'secret']],
            ['rollback' => '  '], ['schema_version' => 1], ['design_scope' => []], ['proposed_reviewer' => 3],
            ['change_scope' => array_fill(0, 32, str_repeat('字', 1000))],
        ] as $change) {
            $this->denied(fn () => $this->submit($change + $doc), '方案字段');
        }
        $this->assertSame(0, ProjectTaskProposal::count());
        $gate = $this->submit($doc)['gate'];
        DB::table('project_task_users')->where('task_id', 1)->update(['userid' => 3]);
        $this->identity(1);
        $this->denied(fn () => TaskDeliveryGate::decide(ProjectTask::find(1), 1, 'solution', 1, 'approved', '同意',
            $gate['proposal_id'], $gate['proposal_sha256']), '任务已变化');
        $this->assertSame('pending', ProjectTask::find(1)->delivery_gates['solution']['status']);
    }

    private function managedTask(): array
    {
        $version = ProjectAutomationVersion::createInstance([
            'project_id' => 1, 'base_version' => 0, 'created_by' => 1, 'status' => 'applied',
            'configuration' => ['repository' => 'org/app', 'acceptance' => ['核对评审记录']], 'provenance' => ['source' => 'test'],
        ]);
        $version->save();
        DB::table('projects')->where('id', 1)->update(['automation_config_id' => $version->id]);
        DB::table('project_flow_items')->where('id', 1)->update(['workflow_key' => 'triage']);
        $task = ProjectTask::findOrFail(1);
        TaskAutomation::initialize($task);
        $record = TaskAutomation::plan($task, ['risk_level' => 'high', 'reason' => '需要审核方案'], 1);
        return [$task, $record];
    }

    public function test_follow_up_is_bound_to_a_returned_proposal_and_never_retargets_on_resubmission(): void
    {
        [$task, $record] = $this->managedTask();
        $revision = (int) $record->revision;
        $doc = $this->document();
        $doc['task_binding']['revision'] = $revision;
        $doc['task_binding']['repository'] = 'org/app';
        $this->identity(2, []);
        $one = $this->submit($doc, 1)['gate'];
        $review = fn (int $id) => TaskReview::summary($task->fresh(), $record->fresh(), $id);
        $input = ['action' => 'set', 'owner_id' => 2, 'reason' => '给出停止条件', 'next_action' => '补充条件',
            'resume_when' => '新方案已重提', 'review_at' => now()->addHour()->toIso8601String(),
            'returned_proposal' => ['proposal_id' => $one['proposal_id'], 'gate_revision' => 3]];
        $set = fn (array $change, int $version = 0) => TaskFollowUp::change($task, 1, $revision, $version, $change);
        $this->identity(1);
        $this->assertArrayNotHasKey('can_link_follow_up', $review(1)['gates']['solution']);
        $this->denied(fn () => $set($input), '退回的方案');
        TaskDeliveryGate::decide($task, 1, 'solution', 2, 'rejected', '给出停止条件', $one['proposal_id'], $one['proposal_sha256']);
        $this->assertTrue($review(1)['gates']['solution']['can_link_follow_up']);
        $this->assertArrayNotHasKey('can_link_follow_up', $review(3)['gates']['solution']);
        foreach ([null, [], ['proposal_id' => $one['proposal_id'], 'gate_revision' => '3'],
            ['proposal_id' => 999, 'gate_revision' => 3], $input['returned_proposal'] + ['extra' => true]] as $ref) {
            $this->denied(fn () => $set(['returned_proposal' => $ref] + $input), '退回的方案');
        }
        $record->paused = true;
        $record->save();
        $this->assertArrayNotHasKey('can_link_follow_up', $review(1)['gates']['solution']);
        $this->denied(fn () => $set($input), '退回的方案');
        $record->paused = false;
        $record->save();
        $this->assertSame(0, $record->fresh()->follow_up_version);
        $saved = $set($input);
        $source = $input['returned_proposal'] + ['proposal_version' => $one['proposal_version']];
        $this->assertSame($source, $saved['follow_up']['returned_proposal']);
        $this->assertFalse($saved['follow_up']['proposal_changed']);
        $this->assertArrayNotHasKey('can_link_follow_up', $review(1)['gates']['solution']);
        $this->denied(fn () => $set($input, 1), '退回的方案');
        $preview = TaskDeliveryGate::preview($task->fresh(), 1);
        TaskDeliveryGate::configure($task, 1, 'solution', 3, 3, $preview['preview_id']);
        $this->assertFalse($review(2)['follow_up']['proposal_changed']);
        $this->identity(2, []);
        $this->denied(fn () => TaskFollowUp::change($task, 2, $revision, 1, $input), '人工跟进');
        $doc['revision_note'] = '已补充条件';
        $two = $this->submit($doc, 4)['gate'];
        $this->assertSame('pending', $two['status']);
        $this->assertSame('recheck_follow_up', $review(2)['next_step']['action']);
        $this->assertTrue($review(2)['follow_up']['proposal_changed']);
        $this->assertFalse($review(2)['follow_up']['stale']);
        $this->assertTrue(TaskReviewWorkbench::page(2, 1, 'waiting', 1)['items'][0]['follow_up']['proposal_changed']);
        $this->identity(1);
        $edit = $input;
        unset($edit['returned_proposal']);
        $edit['owner_id'] = 1;
        $this->assertSame($source, $set($edit, 1)['follow_up']['returned_proposal']);
        TaskFollowUp::change($task, 1, $revision, 2, ['action' => 'resolve', 'result' => '已重新提交，等确认人复审']);
        $this->assertNull($review(1)['follow_up']);
        $this->assertSame('review', $review(1)['next_step']['action']);
        $this->denied(fn () => $set($input, 3), '退回的方案');
        TaskDeliveryGate::decide($task, 1, 'solution', 5, 'rejected', '还需说明范围', $two['proposal_id'], $two['proposal_sha256']);
        $this->denied(fn () => $set($input, 3), '退回的方案');
        $this->assertSame(3, $record->fresh()->follow_up_version);
        $input['returned_proposal'] = ['proposal_id' => $two['proposal_id'], 'gate_revision' => 6];
        $this->assertSame($two['proposal_id'], $set($input, 3)['follow_up']['returned_proposal']['proposal_id']);
    }

    public function test_managed_task_checks_pause_revision_and_repository_and_activates_the_reviewer_inbox(): void
    {
        [$task, $record] = $this->managedTask();
        $this->identity(2, []);
        $doc = $this->document();
        $this->denied(fn () => $this->submit($doc, 1), '任务已变化');
        $doc['task_binding']['revision'] = (int) $record->revision;
        $doc['task_binding']['repository'] = 'org/app';
        $doc['design_scope'][0]['repository'] = 'org/another';
        $this->denied(fn () => $this->submit($doc, 1), '任务已变化');
        $doc['design_scope'][0]['repository'] = 'org/app';
        $record->paused = true;
        $record->save();
        $this->denied(fn () => $this->submit($doc, 1), '已暂停');
        $record->paused = false;
        $record->save();
        $gate = $this->submit($doc, 1)['gate'];
        $this->assertTrue($gate['managed']);
        $this->assertFalse(TaskReview::summary($task->fresh(), $record, 2)['gates']['solution']['can_approve']);
        $this->identity(1);
        $review = TaskReview::summary($task->fresh(), $record, 1);
        $this->assertTrue($review['gates']['solution']['can_approve']);
        $this->assertSame(['action' => 'review', 'kind' => 'solution', 'owner_ids' => [1]], $review['next_step']);
        $event = DB::table('project_lifecycle_events')->where('kind', 'proposal.submitted')->first();
        $this->assertSame('agent', $event->actor_type);
        $this->assertStringNotContainsString('document_paths', $event->payload);
        TaskDeliveryGate::decide($task, 1, 'solution', 2, 'approved', '符合要求', $gate['proposal_id'], $gate['proposal_sha256']);
        $this->assertSame('approved', TaskReview::summary($task->fresh(), $record, 1)['gates']['solution']['status']);
    }

    public function test_workbench_shows_the_current_decision_and_handoff_without_the_document_or_full_feedback(): void
    {
        [$task, $record] = $this->managedTask();
        $doc = $this->document();
        $doc['task_binding']['revision'] = (int) $record->revision;
        $doc['task_binding']['repository'] = 'org/app';
        $doc['decision_points'] = ['是否接受分批上线？', '补充问题只在详情展示'];
        $doc['background'] = '仅在正文展示的背景';
        $this->identity(2, []);
        $one = $this->submit($doc, 1)['gate'];
        $this->identity(1);
        $inbox = fn ($user, $filter) => TaskReviewWorkbench::page($user, 1, $filter, 1)['items'][0];
        DB::enableQueryLog();
        $row = $inbox(1, 'review');
        $this->assertStringNotContainsString('project_task_proposals', implode(' ', array_column(DB::getQueryLog(), 'query')));
        DB::disableQueryLog();
        $card = $row['solution_review'];
        $this->assertSame('是否接受分批上线？', $card['decision_point']);
        $this->assertSame('分批上线', $card['summary']);
        $this->assertSame($one['proposal_id'], $card['proposal_id']);
        $this->assertSame($one['proposal_version'], $card['proposal_version']);
        $this->assertArrayNotHasKey('delivery_gates', $row['task']->toArray());
        $this->assertStringNotContainsString('仅在正文展示', json_encode($row, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('补充问题', json_encode($row, JSON_UNESCAPED_UNICODE));
        $this->travel(2)->minutes();
        TaskDeliveryGate::decide($task, 1, 'solution', 2, 'rejected', str_repeat('退', 300), $one['proposal_id'], $one['proposal_sha256']);
        $this->identity(2);
        $returned = $inbox(2, 'waiting')['solution_review'];
        $this->assertSame(240, mb_strlen($returned['return_reason']));
        $this->assertNotSame($card['waiting_since'], $returned['waiting_since']);
        $this->travel(3)->minutes();
        $preview = TaskDeliveryGate::preview($task->fresh(), 2);
        TaskDeliveryGate::configure($task, 2, 'solution', 3, 3, $preview['preview_id']);
        $this->assertSame(['submitted', 'returned'], DB::table('project_proposal_alerts')->orderBy('id')->pluck('event')->all());
        $this->assertSame($returned['waiting_since'], $inbox(2, 'waiting')['solution_review']['waiting_since']);
        $two = $this->submit($doc + ['revision_note' => '说明灰度范围'], 4)['gate'];
        $this->identity(3);
        $again = $inbox(3, 'review')['solution_review'];
        $this->assertSame('说明灰度范围', $again['revision_note']);
        $this->assertDatabaseHas('project_proposal_alerts', ['event' => 'resubmitted', 'recipient_id' => 3]);
        $this->assertSame([3], $again['owner_ids']);
        $this->assertNull($again['return_reason']);
        $this->assertNotSame($returned['waiting_since'], $again['waiting_since']);
        TaskDeliveryGate::decide($task, 3, 'solution', 5, 'approved', '核对完成', $two['proposal_id'], $two['proposal_sha256']);
        $this->identity(2);
        $this->assertNull($inbox(2, 'all')['solution_review']);
        $timeline = TaskDeliveryGate::history($task);
        $this->assertSame(['phase' => 'review', 'from_id' => $timeline[4]['id'], 'seconds' => 120], $timeline[3]['wait']);
        $this->assertArrayNotHasKey('wait', $timeline[2]);
        $this->assertSame(['phase' => 'revision', 'from_id' => $timeline[3]['id'], 'seconds' => 180], $timeline[1]['wait']);
        $this->assertSame(['phase' => 'review', 'from_id' => $timeline[1]['id'], 'seconds' => 0], $timeline[0]['wait']);
        $this->assertArrayNotHasKey('wait', TaskDeliveryGate::history($task, 1)[0]);
    }
}
