<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('project_task_proposals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('task_id');
            $table->unsignedBigInteger('submitted_by');
            $table->unsignedInteger('gate_revision');
            $table->string('title', 512);
            $table->char('sha256', 64);
            // Preserve the exact canonical JSON, including object key order, on MySQL and SQLite.
            $table->mediumText('document');
            $table->timestamp('created_at');
            $table->unique(['task_id', 'gate_revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_task_proposals');
    }
};
