<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Models\ProjectTask;
use App\Module\TaskDeliveryGate;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('project_task_delivery_gates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('task_id');
            $table->unsignedBigInteger('project_id')->index();
            $table->string('kind', 24);
            $table->unsignedBigInteger('reviewer_id')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->string('status', 24);
            $table->boolean('actionable')->default(false);
            $table->text('evidence')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->boolean('managed')->default(false);
            $table->timestamps();
            $table->unique(['task_id', 'kind']);
            $table->index(['reviewer_id', 'actionable']);
            $table->index(['task_id', 'status']);
        });

        DB::table('project_tasks')->select(['id', 'project_id', 'delivery_gates'])
            ->whereNotNull('delivery_gates')->orderBy('id')->chunkById(500, function ($tasks): void {
                $rows = [];
                $now = now();
                foreach ($tasks as $task) {
                    $gates = is_array($task->delivery_gates)
                        ? $task->delivery_gates
                        : json_decode((string) $task->delivery_gates, true);
                    if (!is_array($gates)) {
                        continue;
                    }
                    foreach ($gates as $kind => $gate) {
                        if (!is_array($gate) || !array_key_exists($kind, [
                            'solution' => true, 'deployment' => true, 'acceptance' => true,
                        ])) {
                            continue;
                        }
                        $reviewer = (int) ($gate['reviewer_id'] ?? 0);
                        $decidedBy = (int) ($gate['decided_by'] ?? 0);
                        $rows[] = [
                            'task_id' => (int) $task->id,
                            'project_id' => (int) $task->project_id,
                            'kind' => $kind,
                            'reviewer_id' => $reviewer > 0 ? $reviewer : null,
                            'revision' => max(1, (int) ($gate['revision'] ?? 1)),
                            'status' => (string) ($gate['status'] ?? 'pending'),
                            'evidence' => (string) ($gate['evidence'] ?? ''),
                            'decided_by' => $decidedBy > 0 ? $decidedBy : null,
                            'decided_at' => $gate['decided_at'] ?? null,
                            'managed' => !empty($gate['managed']),
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }
                }
                if ($rows) {
                    DB::table('project_task_delivery_gates')->insert($rows);
                }
            });

        ProjectTask::whereNotNull('delivery_gates')->orderBy('id')->chunkById(500, function ($tasks): void {
            foreach ($tasks as $task) {
                TaskDeliveryGate::syncIndex($task);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_task_delivery_gates');
    }
};
