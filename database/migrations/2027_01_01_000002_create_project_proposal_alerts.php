<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('project_proposal_alerts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('task_id');
            $table->unsignedBigInteger('log_id');
            $table->unsignedBigInteger('recipient_id');
            $table->string('event', 16);
            $table->unsignedBigInteger('message_id')->nullable()->unique();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_at')->nullable()->index();
            $table->timestamps();
            $table->unique(['log_id', 'recipient_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_proposal_alerts');
    }
};
