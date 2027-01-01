<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Models\Project;
use App\Models\ProjectFlowItem;
use App\Models\ProjectTask;
use App\Models\User;
use App\Module\ProjectTemplate;
use App\Module\ProjectWorkflow;
use App\Module\TaskDeliveryGate;
use App\Services\RequestContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProjectDeliveryWorkflowTest extends TestCase
{
    use \Tests\Support\ProjectDeliveryDatabase;

    public function test_presets_have_explicit_paths_and_blocked_is_an_intermediate_state(): void
    {
        $nodes = collect(ProjectWorkflow::defaults())->keyBy('name');
        $this->assertNotContains($nodes['已完成']['id'], $nodes['待处理']['turns']);
        $this->assertNotContains($nodes['已完成']['id'], $nodes['进行中']['turns']);
        $this->assertContains($nodes['已完成']['id'], $nodes['待验收']['turns']);
        $this->assertSame('progress', $nodes['阻塞']['status']);
        $this->assertCount(7, ProjectWorkflow::defaults('review'));
    }

    public function test_legacy_template_save_retains_delivery_metadata_and_stable_id(): void
    {
        $preset = ProjectTemplate::defaults()[0];
        $saved = ProjectTemplate::normalize([['name' => $preset['name'], 'columns' => '模块一,模块二']], [$preset]);
        $this->assertSame($preset['id'], $saved[0]['id']);
        $this->assertSame($preset['task_content'], $saved[0]['task_content']);
        $this->assertSame(['模块一', '模块二'], $saved[0]['columns']);
    }

    public function test_selecting_template_prepares_columns_and_initializes_task_template(): void
    {
        $params = ProjectTemplate::prepare(['template_id' => 'continuous', 'name' => '测试']);
        $this->assertSame('open', $params['flow']);
        $this->assertStringContainsString('产品与体验', $params['columns']);
        ProjectTemplate::initialize(Project::find(1), $params['_template']);
        $this->assertSame('continuous', Project::find(1)->template_config['id']);
        $this->assertSame(1, DB::table('project_task_templates')->where('is_default', 1)->count());
    }

    public function test_single_end_direct_completion_cannot_skip_review(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('不可流转到');
        ProjectTask::find(1)->updateTask(['complete_at' => now()->toDateTimeString()]);
    }

    public function test_single_end_direct_completion_obeys_current_state_reviewer(): void
    {
        DB::table('project_tasks')->where('id', 1)->update(['flow_item_id' => 2, 'flow_item_name' => 'test|待验收|']);
        DB::table('project_flow_items')->where('id', 2)->update(['userlimit' => 1, 'userids' => '[3]']);
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('仅限状态负责人');
        ProjectTask::find(1)->updateTask(['complete_at' => now()->toDateTimeString()]);
    }

    public function test_direct_completion_from_review_works_and_is_audited(): void
    {
        DB::table('project_tasks')->where('id', 1)->update(['flow_item_id' => 2, 'flow_item_name' => 'test|待验收|']);
        ProjectTask::find(1)->updateTask(['complete_at' => now()->toDateTimeString()]);
        $task = ProjectTask::find(1);
        $this->assertNotNull($task->complete_at);
        $this->assertSame(3, $task->flow_item_id);
        $this->assertSame(1, DB::table('project_task_flow_changes')->count());
    }

    public function test_explicit_flow_and_conflicting_completion_flag_are_rejected(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('完成标记与工作流状态不一致');
        ProjectTask::find(1)->updateTask(['flow_item_id' => 2, 'complete_at' => now()->toDateTimeString()]);
    }

    public function test_task_owner_can_require_review_and_only_designated_member_can_decide(): void
    {
        $task = ProjectTask::find(1);
        TaskDeliveryGate::configure($task, 2, 'solution', 3, 0);
        try {
            TaskDeliveryGate::decide($task, 2, 'solution', 1, 'approved', 'review');
            $this->fail('Undesignated user approved a gate');
        } catch (ApiException $exception) {
            $this->assertStringContainsString('仅限关卡确认人', $exception->getMessage());
        }
        $gates = TaskDeliveryGate::decide($task, 3, 'solution', 1, 'approved', '方案版本 abc 已检查');
        $this->assertSame(3, $gates['solution']['decided_by']);
        $this->assertSame('approved', $gates['solution']['status']);
        $this->assertSame(2, DB::table('project_logs')->count());
    }

    public function test_solution_review_snapshots_are_frozen_and_timeline_keeps_each_version(): void
    {
        DB::table('project_tasks')->where('id', 1)->update(['dialog_id' => 9, 'desc' => '任务说明']);
        DB::table('web_socket_dialog_msgs')->insert([
            'dialog_id' => 9, 'type' => 'text', 'userid' => 2,
            'msg' => json_encode(['text' => "第一轮方案内容\n\n[lifecycle:1:solution:aaaaaaaaaaaaaaaa]"]),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $task = ProjectTask::find(1);
        TaskDeliveryGate::configure($task, 2, 'solution', 3, 0);
        $firstSnapshot = ProjectTask::find(1)->delivery_gates['solution']['proposal_snapshot'];
        $this->assertSame('lifecycle_message', $firstSnapshot['source']);
        $this->assertSame('aaaaaaaaaaaaaaaa', $firstSnapshot['lifecycle_version']);
        $this->assertStringContainsString('第一轮方案内容', $firstSnapshot['content']);

        DB::table('web_socket_dialog_msgs')->insert([
            'dialog_id' => 9, 'type' => 'text', 'userid' => 2,
            'msg' => json_encode(['text' => "第二轮修改方案\n\n[lifecycle:1:solution:bbbbbbbbbbbbbbbb]"]),
            'created_at' => now()->addSecond(), 'updated_at' => now()->addSecond(),
        ]);
        TaskDeliveryGate::decide($task, 3, 'solution', 1, 'rejected', '补充回滚说明');
        $this->assertSame($firstSnapshot, ProjectTask::find(1)->delivery_gates['solution']['proposal_snapshot']);

        TaskDeliveryGate::configure(ProjectTask::find(1), 2, 'solution', 3, 2);
        $secondSnapshot = ProjectTask::find(1)->delivery_gates['solution']['proposal_snapshot'];
        $this->assertNotSame($firstSnapshot['proposal_version'], $secondSnapshot['proposal_version']);
        $this->assertSame('bbbbbbbbbbbbbbbb', $secondSnapshot['lifecycle_version']);
        TaskDeliveryGate::decide(ProjectTask::find(1), 3, 'solution', 3, 'approved', '第二轮已核对');

        $history = TaskDeliveryGate::history(ProjectTask::find(1));
        $decisions = array_values(array_filter($history, fn (array $item) => $item['action'] === 'decision'));
        $this->assertCount(2, $decisions);
        $this->assertSame($secondSnapshot['proposal_version'], $decisions[0]['proposal_version']);
        $this->assertSame($firstSnapshot['proposal_version'], $decisions[1]['proposal_version']);
        $this->assertStringContainsString('第一轮方案内容', $decisions[1]['proposal_snapshot']['content']);
    }

    public function test_round_wait_starts_at_submission_across_reassignment_but_reopening_starts_a_new_wait(): void
    {
        $this->freezeSecond();
        $task = ProjectTask::findOrFail(1);
        TaskDeliveryGate::configure($task, 2, 'solution', 3, 0);
        $this->travel(6)->minutes();
        TaskDeliveryGate::configure($task, 2, 'solution', 1, 1);
        $this->travel(4)->minutes();
        TaskDeliveryGate::decide($task, 1, 'solution', 2, 'approved', '审核完成');
        $this->travel(1)->day();
        TaskDeliveryGate::configure($task, 2, 'solution', 3, 3);
        $this->travel(12)->seconds();
        TaskDeliveryGate::decide($task, 3, 'solution', 4, 'approved', '复审完成');

        $history = TaskDeliveryGate::history($task);
        $this->assertSame(['phase' => 'review', 'from_id' => $history[4]['id'], 'seconds' => 600], $history[2]['wait']);
        $this->assertArrayNotHasKey('wait', $history[1]);
        $this->assertSame(['phase' => 'review', 'from_id' => $history[1]['id'], 'seconds' => 12], $history[0]['wait']);
        $this->assertArrayNotHasKey('wait', TaskDeliveryGate::history($task, 4)[2]);
    }

    public function test_preview_rechecks_the_message_and_never_publishes_a_different_proposal(): void
    {
        DB::table('project_tasks')->where('id', 1)->update(['dialog_id' => 9, 'desc' => '原任务摘要']);
        $task = ProjectTask::findOrFail(1);
        $preview = TaskDeliveryGate::preview($task, 2);
        $this->assertSame('原任务摘要', $preview['proposal']['content']);
        $this->assertArrayNotHasKey('captured_at', $preview['proposal']);
        $this->assertSame(0, $preview['revision']);
        $message = ['dialog_id' => 9, 'type' => 'text', 'userid' => 2,
            'msg' => json_encode(['text' => "原方案\n[lifecycle:1:solution:aaaaaaaaaaaaaaaa]"])];
        $first = DB::table('web_socket_dialog_msgs')->insertGetId($message);
        $stale = [$preview, TaskDeliveryGate::preview($task, 2)];
        DB::table('web_socket_dialog_msgs')->where('id', $first)->update([
            'msg' => json_encode(['text' => "修改的方案\n[lifecycle:1:solution:aaaaaaaaaaaaaaaa]"]),
        ]);
        $stale[] = TaskDeliveryGate::preview($task, 2);
        $last = DB::table('web_socket_dialog_msgs')->insertGetId($message);
        foreach ($stale as $old) {
            try {
                TaskDeliveryGate::configure($task, 2, 'solution', 3, 0, $old['preview_id']);
                $this->fail('A changed source or body must invalidate the preview.');
            } catch (ApiException $exception) {
                $this->assertStringContainsString('重新预览', $exception->getMessage());
            }
        }
        $this->assertNull($task->fresh()->delivery_gates);
        $this->assertSame([], TaskDeliveryGate::history($task));
        $current = TaskDeliveryGate::preview($task, 2);
        $gate = TaskDeliveryGate::configure($task, 2, 'solution', 3, 0, $current['preview_id'])['solution'];
        $this->assertSame($last, $gate['proposal_message_id']);
        $this->assertSame($current['proposal']['sha256'], $gate['proposal_sha256']);
        $this->assertCount(1, TaskDeliveryGate::history($task));
    }

    public function test_preview_requires_configuration_rights(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('仅限项目或任务负责人操作');
        TaskDeliveryGate::preview(ProjectTask::findOrFail(1), 3);
    }

    public function test_each_subtask_has_its_own_solution_timeline(): void
    {
        $parent = ProjectTask::findOrFail(1);
        TaskDeliveryGate::configure($parent, 2, 'solution', 3, 0);
        foreach ([2, 3] as $id) {
            DB::table('project_tasks')->insert(['id' => $id, 'parent_id' => 1, 'name' => "子任务{$id}"]);
            TaskDeliveryGate::configure(ProjectTask::findOrFail($id), 1, 'solution', 3, 0);
        }
        foreach ([1, 2, 3] as $id) {
            $task = ProjectTask::findOrFail($id);
            $history = TaskDeliveryGate::history($task, 1);
            $this->assertSame($task->name, $history[0]['proposal_snapshot']['title']);
            $this->assertCount(1, TaskDeliveryGate::history($task));
        }
    }

    public function test_legacy_solution_decision_without_snapshot_cannot_be_approved_or_backfilled(): void
    {
        $task = ProjectTask::find(1);
        $task->delivery_gates = ['solution' => [
            'reviewer_id' => 3, 'revision' => 1, 'status' => 'pending', 'evidence' => '',
            'decided_by' => null, 'decided_at' => null,
        ]];
        $task->save();
        TaskDeliveryGate::syncIndex($task->fresh());

        try {
            TaskDeliveryGate::decide($task, 3, 'solution', 1, 'approved', '旧方案审核');
            $this->fail('A legacy solution gate without a frozen snapshot must not be approved.');
        } catch (ApiException $exception) {
            $this->assertSame('当前方案评审没有关联方案快照，请负责人重新发起评审', $exception->getMessage());
        }

        $task->addLog('记录任务关卡结论', ['gate_kind' => 'solution', 'gate' => $task->delivery_gates['solution']], 3);
        $history = TaskDeliveryGate::history($task->fresh());
        $this->assertTrue($history[0]['legacy']);
        $this->assertNull($history[0]['proposal_snapshot']);
    }

    public function test_solution_snapshot_falls_back_to_task_title_and_description(): void
    {
        DB::table('project_tasks')->where('id', 1)->update(['name' => '备用方案标题', 'desc' => '备用方案说明']);
        TaskDeliveryGate::configure(ProjectTask::find(1), 2, 'solution', 3, 0);

        $snapshot = ProjectTask::find(1)->delivery_gates['solution']['proposal_snapshot'];
        $this->assertSame('task_description', $snapshot['source']);
        $this->assertNull($snapshot['source_message_id']);
        $this->assertSame('备用方案标题', $snapshot['title']);
        $this->assertSame('备用方案说明', $snapshot['content']);
    }

    public function test_changing_task_name_invalidates_pending_solution_snapshot_and_keeps_history(): void
    {
        TaskDeliveryGate::configure(ProjectTask::find(1), 2, 'solution', 3, 0);
        $original = ProjectTask::find(1)->delivery_gates['solution']['proposal_snapshot'];
        ProjectTask::find(1)->updateTask(['name' => '调整后的任务标题']);

        $current = ProjectTask::find(1)->delivery_gates['solution'];
        $this->assertSame('pending', $current['status']);
        $this->assertNull($current['proposal_snapshot']);
        $history = TaskDeliveryGate::history(ProjectTask::find(1));
        $this->assertSame('invalidated', $history[0]['action']);
        $this->assertSame($original['proposal_version'], $history[0]['proposal_version']);
    }

    public function test_unapproved_solution_gate_stops_starting_work(): void
    {
        TaskDeliveryGate::configure(ProjectTask::find(1), 2, 'solution', 3, 0);
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('请先通过任务确认关卡');
        ProjectTask::find(1)->updateTask(['flow_item_id' => 2]);
    }

    public function test_stale_gate_revision_does_not_overwrite_a_decision(): void
    {
        $task = ProjectTask::find(1);
        TaskDeliveryGate::configure($task, 2, 'acceptance', 3, 0);
        TaskDeliveryGate::decide($task, 3, 'acceptance', 1, 'approved', '验证通过');
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('关卡已更新');
        TaskDeliveryGate::decide($task, 3, 'acceptance', 1, 'rejected', '旧请求');
    }

    public function test_project_manager_can_decide_and_pending_acceptance_blocks_completion(): void
    {
        $task = ProjectTask::find(1);
        TaskDeliveryGate::configure($task, 2, 'acceptance', 3, 0);
        DB::table('project_tasks')->where('id', 1)->update(['flow_item_id' => 2, 'flow_item_name' => 'test|待验收|']);
        try {
            ProjectTask::find(1)->updateTask(['complete_at' => now()->toDateTimeString()]);
            $this->fail('Pending acceptance allowed completion');
        } catch (ApiException $exception) {
            $this->assertSame('请先通过任务确认关卡', $exception->getMessage());
        }
        TaskDeliveryGate::decide($task, 1, 'acceptance', 1, 'approved', '项目负责人核验完成');
        ProjectTask::find(1)->updateTask(['complete_at' => now()->toDateTimeString()]);
        $this->assertNotNull(ProjectTask::find(1)->complete_at);
    }

    public function test_gate_semantics_survive_renaming_blocked_and_cancelled_nodes(): void
    {
        TaskDeliveryGate::configure(ProjectTask::find(1), 2, 'solution', 3, 0);
        DB::table('project_flow_items')->where('id', 2)->update(['name' => '等待外部处理', 'status' => 'progress', 'gate_role' => 'blocked']);
        ProjectTask::find(1)->updateTask(['flow_item_id' => 2]);
        DB::table('project_flow_items')->where('id', 3)->update(['name' => '终止交付', 'gate_role' => 'cancelled']);
        ProjectTask::find(1)->updateTask(['flow_item_id' => 3]);
        $this->assertNotNull(ProjectTask::find(1)->complete_at);
        $this->assertSame('pending', ProjectTask::find(1)->delivery_gates['solution']['status']);
    }

    public function test_reopening_invalidates_acceptance_and_preserves_its_old_audit_record(): void
    {
        $task = ProjectTask::find(1);
        TaskDeliveryGate::configure($task, 2, 'acceptance', 3, 0);
        TaskDeliveryGate::decide($task, 3, 'acceptance', 1, 'approved', '首轮验收证据');
        DB::table('project_tasks')->where('id', 1)->update(['flow_item_id' => 2, 'flow_item_name' => 'test|待验收|']);
        ProjectTask::find(1)->updateTask(['complete_at' => now()->toDateTimeString()]);
        ProjectTask::find(1)->updateTask(['complete_at' => false]);
        $reopened = ProjectTask::find(1);
        $this->assertNull($reopened->complete_at);
        $this->assertSame('pending', $reopened->delivery_gates['acceptance']['status']);
        $this->assertSame(3, $reopened->delivery_gates['acceptance']['revision']);
        $record = \App\Models\ProjectLog::whereDetail('记录任务关卡结论')->first()->record;
        $this->assertSame('首轮验收证据', $record['gate']['evidence']);
    }

    public function test_stale_task_state_cannot_overwrite_a_new_state(): void
    {
        $stale = ProjectTask::find(1);
        ProjectTask::find(1)->updateTask(['flow_item_id' => 2]);
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('任务状态已更新');
        $stale->updateTask(['flow_item_id' => 3]);
    }

    public function test_stale_completion_request_cannot_reopen_a_task_after_completion(): void
    {
        $stale = ProjectTask::find(1);
        DB::table('project_tasks')->where('id', 1)->update(['complete_at' => now()]);

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('任务状态已更新');
        $stale->updateTask(['complete_at' => false]);
    }

    public function test_moving_between_columns_cannot_bypass_the_workflow_path(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('不可流转到');
        ProjectTask::find(1)->moveTask(1, 2, 3);
    }

    public function test_invalid_template_and_client_supplied_internal_snapshot_are_handled(): void
    {
        $prepared = ProjectTemplate::prepare(['name' => 'Test', '_template' => ['task_content' => 'injected']]);
        $this->assertArrayNotHasKey('_template', $prepared);
        $this->expectException(ApiException::class);
        ProjectTemplate::prepare(['template_id' => 'missing']);
    }

    public function test_duplicate_template_ids_are_rejected(): void
    {
        $this->expectException(ApiException::class);
        ProjectTemplate::normalize([ProjectTemplate::defaults()[0], ProjectTemplate::defaults()[0]]);
    }

    public function test_legacy_templates_with_duplicate_names_receive_distinct_ids(): void
    {
        $templates = ProjectTemplate::normalize([
            ['name' => '旧模板', 'columns' => '第一列'],
            ['name' => '旧模板', 'columns' => '第二列'],
        ]);

        $this->assertNotSame($templates[0]['id'], $templates[1]['id']);
        $saved = ProjectTemplate::normalize([
            ['name' => '旧模板', 'columns' => '调整第一列'],
            ['name' => '旧模板', 'columns' => '调整第二列'],
        ], $templates);
        $this->assertSame(array_column($templates, 'id'), array_column($saved, 'id'));
        $this->assertSame(['调整第一列'], $saved[0]['columns']);
        $this->assertSame(['调整第二列'], $saved[1]['columns']);
    }

    public function test_completed_task_cannot_receive_a_new_pending_gate(): void
    {
        DB::table('project_tasks')->where('id', 1)->update(['complete_at' => now()]);
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('请先重新打开任务');
        TaskDeliveryGate::configure(ProjectTask::find(1), 2, 'acceptance', 3, 0);
    }
}
