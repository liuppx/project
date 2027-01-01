<?php

namespace Tests\Support;

use App\Models\User;
use App\Services\RequestContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

trait ProjectDeliveryDatabase
{
    protected function setUp(): void
    {
        parent::setUp();
        RequestContext::clean();
        request()->attributes->remove('automation_token');
        // Production uses a table prefix. Keep the isolated automation tests
        // representative so raw SQL that bypasses Laravel's prefix grammar fails here.
        config()->set('database.connections.delivery_test', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'pre_']);
        DB::setDefaultConnection('delivery_test');
        Event::fake();
        Schema::create('projects', function (Blueprint $table) {
            $table->id();
            $table->string('name')->default('Test');
            $table->integer('userid')->default(1);
            $table->string('desc')->default('');
            $table->timestamp('archived_at')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('project_tasks', function (Blueprint $table) {
            $table->id();
            $table->integer('project_id')->default(1);
            $table->integer('visibility')->default(1);
            $table->integer('parent_id')->default(0);
            $table->integer('column_id')->default(1);
            $table->integer('dialog_id')->default(0);
            $table->integer('flow_item_id')->default(1);
            $table->text('desc')->default('');
            $table->integer('sort')->default(0);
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
        Schema::create('project_columns', function (Blueprint $table) {
            $table->id();
            $table->integer('project_id');
            $table->string('name');
            $table->integer('sort')->default(0);
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('project_users', function (Blueprint $table) {
            $table->id();
            $table->integer('project_id');
            $table->integer('userid');
            $table->integer('owner');
            $table->timestamp('top_at')->nullable();
            $table->integer('sort')->default(0);
            $table->timestamps();
        });
        Schema::create('project_task_users', function (Blueprint $table) {
            $table->id();
            $table->integer('project_id')->default(1);
            $table->integer('task_id');
            $table->integer('task_pid')->default(0);
            $table->integer('userid');
            $table->integer('owner')->default(1);
            $table->timestamps();
        });
        Schema::create('project_task_visibility_users', function (Blueprint $table) {
            $table->id();
            $table->integer('task_id');
            $table->integer('userid');
        });
        Schema::create('project_permissions', function (Blueprint $table) {
            $table->id();
            $table->integer('project_id');
            $table->text('permissions');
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
        // Requiring an anonymous migration per test permanently registers another class in PHP.
        // Reuse only the definitions. Every isolated database gets fresh migration instances.
        static $classes = [];
        foreach ([
            '2026_12_03_000001_add_project_template_config',
            '2026_12_17_000001_create_project_automation',
            '2026_12_17_000002_add_claim_request_hash_to_project_agent_runs',
            '2026_12_18_000001_create_project_task_delivery_gates',
            '2026_12_21_000001_create_project_automation_ai_failures',
            '2026_12_25_000001_add_execution_budget_observations',
            '2026_12_26_000001_add_task_follow_up',
            '2026_12_26_000002_add_evidence_check_state',
            '2027_01_01_000001_create_project_task_proposals',
            '2027_01_01_000002_create_project_proposal_alerts',
        ] as $name) {
            $class = $classes[$name] ??= (require database_path("migrations/{$name}.php"))::class;
            (new $class)->up();
        }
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
        Schema::create('web_socket_dialog_msgs', function (Blueprint $table) {
            $table->id();
            $table->integer('dialog_id');
            $table->string('type');
            $table->text('msg');
            $table->integer('userid')->default(2);
            $table->timestamp('deleted_at')->nullable();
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
        Schema::create('automation_token_audits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('token_id')->nullable();
            $table->unsignedBigInteger('userid')->nullable();
            $table->string('action', 80);
            $table->string('resource_type', 32)->nullable();
            $table->unsignedBigInteger('resource_id')->nullable();
            $table->string('ip', 64)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->string('request_id', 100)->nullable();
            $table->string('result', 80);
            $table->timestamp('created_at')->useCurrent();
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
        DB::table('project_columns')->insert(['id' => 1, 'project_id' => 1, 'name' => '研发']);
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

    protected function tearDown(): void
    {
        RequestContext::clean();
        parent::tearDown();
    }
}
