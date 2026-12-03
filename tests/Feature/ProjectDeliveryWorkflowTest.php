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
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('database.connections.delivery_test', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        DB::setDefaultConnection('delivery_test');
        Event::fake();
        Schema::create('projects', function (Blueprint $table) {
            $table->id();
            $table->string('name')->default('Test');
            $table->integer('userid')->default(1);
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('project_tasks', function (Blueprint $table) {
            $table->id();
            $table->integer('project_id')->default(1);
            $table->integer('parent_id')->default(0);
            $table->integer('column_id')->default(1);
            $table->integer('dialog_id')->default(0);
            $table->integer('flow_item_id')->default(1);
            $table->string('flow_item_name')->default('start|待处理|');
            $table->string('name')->default('交付测试');
            $table->string('loop')->default('');
            $table->timestamp('loop_at')->nullable();
            $table->timestamp('complete_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('start_at')->nullable();
            $table->timestamp('end_at')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        $migration = require database_path('migrations/2026_12_03_000001_add_project_template_config.php');
        Schema::create('project_users', function (Blueprint $table) {
            $table->id();
            $table->integer('project_id');
            $table->integer('userid');
            $table->integer('owner');
            $table->timestamps();
        });
        Schema::create('project_task_users', function (Blueprint $table) {
            $table->id();
            $table->integer('project_id')->default(1);
            $table->integer('task_id');
            $table->integer('userid');
            $table->integer('owner')->default(1);
            $table->timestamps();
        });
        Schema::create('project_flows', function (Blueprint $table) {
            $table->id();
            $table->integer('project_id');
            $table->string('name')->default('Default');
            $table->timestamps();
        });
        Schema::create('project_flow_items', function (Blueprint $table) {
            $table->id();
            $table->integer('project_id')->default(1);
            $table->integer('flow_id')->default(1);
            $table->string('name');
            $table->string('status');
            $table->string('color')->default('');
            $table->json('turns');
            $table->json('userids')->default('[]');
            $table->string('usertype')->default('add');
            $table->integer('userlimit')->default(0);
            $table->integer('columnid')->default(0);
            $table->integer('sort')->default(0);
            $table->timestamps();
        });
        $migration->up();
        Schema::create('project_logs', function (Blueprint $table) {
            $table->id();
            $table->integer('project_id');
            $table->integer('column_id')->nullable();
            $table->integer('task_id');
            $table->integer('userid');
            $table->string('detail');
            $table->text('record')->nullable();
            $table->timestamps();
        });
        Schema::create('project_task_flow_changes', function (Blueprint $table) {
            $table->id();
            $table->integer('task_id');
            $table->integer('userid');
            $table->integer('before_flow_item_id');
            $table->string('before_flow_item_name');
            $table->integer('after_flow_item_id');
            $table->string('after_flow_item_name');
            $table->timestamps();
        });
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('setting')->nullable();
            $table->timestamps();
        });
        Schema::create('project_task_templates', function (Blueprint $table) {
            $table->id();
            $table->integer('project_id');
            $table->integer('userid');
            $table->string('name');
            $table->string('title');
            $table->text('content');
            $table->integer('is_default');
            $table->integer('sort');
            $table->integer('use_count');
            $table->timestamps();
        });
        DB::table('projects')->insert(['id' => 1, 'userid' => 1]);
        DB::table('project_users')->insert([
            ['project_id' => 1, 'userid' => 1, 'owner' => 1],
            ['project_id' => 1, 'userid' => 2, 'owner' => 0],
            ['project_id' => 1, 'userid' => 3, 'owner' => 0],
        ]);
        DB::table('project_flows')->insert(['id' => 1, 'project_id' => 1]);
        foreach ([[1, '待处理', 'start', [2]], [2, '待验收', 'test', [1,3]], [3, '已完成', 'end', [1]]] as [$id, $name, $status, $turns]) {
            DB::table('project_flow_items')->insert(['id' => $id, 'name' => $name, 'status' => $status, 'turns' => json_encode($turns)]);
        }
        DB::table('project_tasks')->insert(['id' => 1]);
        DB::table('project_task_users')->insert(['task_id' => 1, 'userid' => 2]);
        RequestContext::save('auth', User::fillInstance(['userid' => 2]));
    }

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
