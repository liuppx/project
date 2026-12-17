<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->unsignedBigInteger('automation_config_id')->nullable();
        });
        Schema::table('project_flow_items', function (Blueprint $table) {
            $table->string('workflow_key', 32)->nullable();
        });
        Schema::create('project_automation_versions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('project_id')->index();
            $table->unsignedBigInteger('base_version')->default(0);
            $table->string('status', 24);
            $table->json('configuration');
            $table->json('provenance');
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->text('reason')->nullable();
            $table->timestamps();
        });
        Schema::create('project_task_automations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('task_id')->unique();
            $table->unsignedBigInteger('project_id')->index();
            $table->unsignedInteger('revision')->default(1);
            $table->string('risk_level', 16);
            $table->json('policy');
            $table->string('repository', 200);
            $table->string('head_sha', 64)->nullable();
            $table->unsignedInteger('pull_number')->nullable();
            $table->text('waiting_reason')->nullable();
            $table->timestamp('next_review_at')->nullable();
            $table->boolean('paused')->default(false);
            $table->timestamps();
        });
        Schema::create('project_agent_runs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('project_id')->index();
            $table->unsignedBigInteger('task_id')->index();
            $table->unsignedInteger('task_revision');
            $table->unsignedBigInteger('requested_by');
            $table->unsignedBigInteger('claimed_by')->nullable();
            $table->unsignedBigInteger('token_id')->nullable();
            $table->string('status', 24);
            $table->json('identity')->nullable();
            $table->json('capabilities');
            $table->string('secret_hash', 64)->nullable();
            $table->text('summary')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
        });
        Schema::create('project_delivery_evidences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('project_id')->index();
            $table->unsignedBigInteger('task_id')->index();
            $table->unsignedInteger('task_revision');
            $table->string('source', 24);
            $table->string('kind', 24);
            $table->string('head_sha', 64);
            $table->string('status', 24);
            $table->text('url')->nullable();
            $table->json('details');
            $table->timestamps();
        });
        Schema::create('project_evidence_syncs', function (Blueprint $table) {
            $table->unsignedBigInteger('task_id')->primary();
            $table->timestamp('next_at')->index();
            $table->timestamp('lease_until')->nullable();
            $table->string('lease_token', 36)->nullable();
            $table->unsignedInteger('generation')->default(0);
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
        Schema::create('project_lifecycle_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('project_id')->index();
            $table->unsignedBigInteger('task_id')->default(0)->index();
            $table->string('event_key', 191);
            $table->string('kind', 32);
            $table->string('actor_type', 24);
            $table->unsignedBigInteger('actor_id')->default(0);
            $table->unsignedInteger('task_revision')->default(0);
            $table->string('policy_version', 32)->default('1');
            $table->string('payload_hash', 64);
            $table->json('payload');
            $table->timestamps();
            $table->unique(['project_id', 'event_key'], 'project_lifecycle_event_key');
        });
    }

    public function down(): void
    {
        foreach (['project_evidence_syncs', 'project_lifecycle_events', 'project_delivery_evidences', 'project_agent_runs', 'project_task_automations', 'project_automation_versions'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('project_flow_items', fn (Blueprint $table) => $table->dropColumn('workflow_key'));
        Schema::table('projects', fn (Blueprint $table) => $table->dropColumn('automation_config_id'));
    }
};
