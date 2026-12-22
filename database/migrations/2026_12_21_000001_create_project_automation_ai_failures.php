<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('project_automation_ai_failures', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('project_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('operation', 32);
            $table->unsignedTinyInteger('attempt');
            $table->string('failure_stage', 32);
            $table->string('failure_code', 48);
            $table->string('request_id', 64)->nullable();
            $table->string('model_provider', 32)->nullable();
            $table->string('model', 191)->nullable();
            $table->string('response_model', 191)->nullable();
            $table->string('response_id', 191)->nullable();
            $table->string('response_trace_id', 191)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->json('response_usage')->nullable();
            $table->string('usage_source', 24)->nullable();
            $table->char('context_digest', 64);
            $table->timestamps();
            $table->index('created_at', 'project_ai_failures_retention');
            $table->index('request_id', 'project_ai_failures_request');
            $table->index(['created_by', 'created_at'], 'project_ai_failures_user_time');
            $table->index(['project_id', 'created_at'], 'project_ai_failures_project_time');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_automation_ai_failures');
    }
};
