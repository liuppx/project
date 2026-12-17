<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_agent_runs', function (Blueprint $table) {
            $table->char('claim_request_hash', 64)->nullable()->after('secret_hash');
        });
    }

    public function down(): void
    {
        Schema::table('project_agent_runs', function (Blueprint $table) {
            $table->dropColumn('claim_request_hash');
        });
    }
};
