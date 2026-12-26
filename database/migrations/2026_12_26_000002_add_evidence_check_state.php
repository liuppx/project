<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('project_evidence_syncs', function (Blueprint $table) {
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->string('failure_code', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('project_evidence_syncs', fn (Blueprint $table) =>
            $table->dropColumn(['requested_at', 'last_attempt_at', 'failure_code']));
    }
};
