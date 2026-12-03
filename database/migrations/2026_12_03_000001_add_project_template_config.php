<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->json('template_config')->nullable()->comment('创建项目时采用的模板快照');
        });
        Schema::table('project_tasks', function (Blueprint $table) {
            $table->json('delivery_gates')->nullable()->comment('任务确认关卡与当前决策');
        });
        Schema::table('project_flow_items', function (Blueprint $table) {
            $table->string('gate_role', 20)->nullable()->comment('关卡语义：review、blocked、cancelled');
        });
    }

    public function down(): void
    {
        Schema::table('project_flow_items', function (Blueprint $table) {
            $table->dropColumn('gate_role');
        });
        Schema::table('project_tasks', function (Blueprint $table) {
            $table->dropColumn('delivery_gates');
        });
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn('template_config');
        });
    }
};
