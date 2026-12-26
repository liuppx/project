<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('project_task_automations', function (Blueprint $table) {
            $table->string('waiting_source', 16)->nullable();
            $table->unsignedInteger('follow_up_version')->default(0);
            $table->json('follow_up')->nullable();
            $table->unsignedBigInteger('follow_up_owner_id')->nullable();
            $table->dateTime('follow_up_due_at')->nullable();
            $table->dateTime('follow_up_started_at')->nullable();
            $table->index(['follow_up_owner_id', 'follow_up_due_at'], 'task_follow_up_owner_due');
        });
        Schema::table('project_agent_runs', function (Blueprint $table) {
            $table->index(['task_id', 'task_revision', 'id'], 'task_revision_latest_run');
        });
        Schema::table('project_delivery_evidences', function (Blueprint $table) {
            $table->index(['task_id', 'task_revision', 'kind', 'id'], 'task_revision_latest_evidence');
        });
    }

    public function down(): void
    {
        Schema::table('project_delivery_evidences', fn (Blueprint $table) => $table->dropIndex('task_revision_latest_evidence'));
        Schema::table('project_agent_runs', fn (Blueprint $table) => $table->dropIndex('task_revision_latest_run'));
        Schema::table('project_task_automations', function (Blueprint $table) {
            $table->dropIndex('task_follow_up_owner_due');
            $table->dropColumn(['waiting_source', 'follow_up_version', 'follow_up', 'follow_up_owner_id', 'follow_up_due_at', 'follow_up_started_at']);
        });
    }
};
