<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_agent_runs', function (Blueprint $table) {
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('runtime_seconds')->nullable();
            $table->unsignedBigInteger('total_tokens')->nullable();
            $table->unsignedBigInteger('cost_microusd')->nullable();
            $table->timestamp('usage_finalized_at')->nullable();
            $table->char('observation_secret_hash', 64)->nullable();
            $table->unsignedInteger('observation_sequence')->default(0);
            $table->char('observation_payload_hash', 64)->nullable();
            $table->json('observation')->nullable();
            $table->timestamp('process_exit_reported_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('project_agent_runs', function (Blueprint $table) {
            $table->dropColumn([
                'started_at', 'finished_at', 'runtime_seconds', 'total_tokens', 'cost_microusd', 'usage_finalized_at',
                'observation_secret_hash', 'observation_sequence', 'observation_payload_hash',
                'observation', 'process_exit_reported_at',
            ]);
        });
    }
};
