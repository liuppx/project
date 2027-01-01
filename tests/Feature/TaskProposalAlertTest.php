<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Http\Controllers\Api\TaskProposalController;
use App\Models\ProjectTask;
use App\Module\TaskDeliveryGate;
use App\Module\TaskProposalAlert;
use App\Module\TaskProposalAlertView;
use App\Services\RequestContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ProjectDeliveryDatabase;
use Tests\TestCase;

class TaskProposalAlertTest extends TestCase
{
    use ProjectDeliveryDatabase {
        setUp as setUpDelivery;
    }

    protected function setUp(): void
    {
        $this->setUpDelivery();
        RequestContext::save('setting_system', ['user_private_chat_mute' => 'open']);
        Schema::create('users', function (Blueprint $table) {
            $table->integer('userid')->primary();
            $table->string('email');
            $table->boolean('bot');
            $table->timestamp('disable_at')->nullable();
        });
        Schema::create('web_socket_dialogs', function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->softDeletes();
        });
        Schema::create('web_socket_dialog_users', function (Blueprint $table) {
            $table->id();
            $table->integer('userid');
            $table->integer('dialog_id');
            $table->integer('hide')->default(0);
            $table->timestamp('last_at')->nullable();
            $table->timestamps();
        });
        Schema::table('web_socket_dialog_msgs', function (Blueprint $table) {
            foreach (['dialog_type', 'mtype', 'key'] as $field) {
                $table->string($field)->nullable();
            }
            foreach (['session_id', 'reply_id', 'forward_id', 'link', 'bot', 'read', 'send'] as $field) {
                $table->integer($field)->nullable();
            }
        });
        Schema::create('task_workers', function (Blueprint $table) {
            $table->id();
            $table->text('args');
            $table->timestamps();
        });
        DB::table('users')->insert(['userid' => 9, 'email' => 'task-alert@bot.system', 'bot' => 1]);
        foreach ([1, 2, 3] as $id) {
            DB::table('users')->insert(['userid' => $id, 'email' => "user$id@example.test", 'bot' => 0]);
            DB::table('web_socket_dialogs')->insert(['id' => $id, 'type' => 'user']);
            DB::table('web_socket_dialog_users')->insert([
                ['userid' => $id, 'dialog_id' => $id], ['userid' => 9, 'dialog_id' => $id],
            ]);
        }
        DB::table('project_tasks')->where('id', 1)->update(['desc' => '先小流量验证']);
    }

    private function submit(int $reviewer = 3, int $revision = 0): array
    {
        return TaskDeliveryGate::configure(ProjectTask::findOrFail(1), 2, 'solution', $reviewer, $revision)['solution'];
    }

    private function cards(int $userId, bool $open = false): array
    {
        $ids = DB::table('web_socket_dialog_msgs')->pluck('id')->all();
        return TaskProposalAlertView::cards($userId, $ids, $open);
    }

    public function test_review_is_atomic_and_repeated_sweeps_only_send_one_private_reference(): void
    {
        DB::beginTransaction();
        $this->submit();
        $this->assertDatabaseCount('project_proposal_alerts', 1);
        $this->assertDatabaseCount('web_socket_dialog_msgs', 0);
        DB::rollBack();
        TaskProposalAlert::sweep();
        $this->assertDatabaseCount('project_proposal_alerts', 0);
        $gate = $this->submit();
        $this->assertSame($gate, $this->submit(3, 1));
        $this->assertDatabaseCount('project_proposal_alerts', 1);
        TaskProposalAlert::sweep();
        TaskProposalAlert::sweep();
        $this->assertDatabaseCount('web_socket_dialog_msgs', 1);
        $message = DB::table('web_socket_dialog_msgs')->first();
        $this->assertSame(3, $message->dialog_id);
        $this->assertSame(9, $message->userid);
        $this->assertSame(['type' => 'proposal_review', 'source' => 'system', 'title' => '方案已提交评审'],
            json_decode($message->msg, true));
        $this->assertSame([], $this->cards(1));
        $card = $this->cards(3)[0];
        $this->assertSame('review', $card['state']);
        $this->assertSame('先小流量验证', $card['summary']);
        $this->assertArrayNotHasKey('snapshot', $card);
        $this->assertSame($gate['proposal_snapshot'], $this->cards(3, true)[0]['snapshot']);
        TaskDeliveryGate::decide(ProjectTask::find(1), 3, 'solution', 1, 'approved', '已核对');
        $this->assertSame('approved', $this->cards(3)[0]['state']);
        $this->submit(3, 2);
        TaskProposalAlert::sweep();
        $cards = collect($this->cards(3))->keyBy('event');
        $this->assertSame('review', $cards['reopened']['state']);
        $this->assertSame('superseded', $cards['submitted']['state']);
        $this->assertSame($cards['submitted']['proposal_version'], $cards['reopened']['proposal_version']);
    }

    public function test_reassignment_back_to_the_first_reviewer_never_reactivates_an_old_message(): void
    {
        $this->submit();
        TaskProposalAlert::sweep();
        $this->submit(1, 1);
        TaskProposalAlert::sweep();
        $this->assertSame('reassigned', $this->cards(3)[0]['state']);
        $this->assertSame('review', $this->cards(1)[0]['state']);
        $this->submit(3, 2);
        TaskProposalAlert::sweep();
        $cards = collect($this->cards(3))->keyBy('revision');
        $this->assertSame('superseded', $cards[1]['state']);
        $this->assertSame('review', $cards[3]['state']);
        $task = ProjectTask::find(1);
        TaskDeliveryGate::invalidate($task, ['solution']);
        $task->save();
        $this->assertSame(['expired', 'expired'], array_column($this->cards(3), 'state'));
        $this->assertSame('先小流量验证', $this->cards(3, true)[0]['snapshot']['content']);
    }

    public function test_subtask_alerts_are_scoped_to_the_subtask_and_batch_reads_do_not_query_each_message(): void
    {
        $this->submit();
        foreach ([2, 3] as $id) {
            DB::table('project_tasks')->insert(['id' => $id, 'parent_id' => 1, 'name' => "子任务{$id}"]);
            TaskDeliveryGate::configure(ProjectTask::find($id), 1, 'solution', 3, 0);
        }
        TaskProposalAlert::sweep();
        DB::enableQueryLog();
        $cards = collect($this->cards(3))->keyBy('task_id');
        $this->assertCount(2, DB::getQueryLog()); // Fixture IDs followed by one joined read.
        DB::disableQueryLog();
        $this->assertSame('子任务2', $cards[2]['title']);
        $this->assertSame('子任务3', $cards[3]['title']);
        DB::table('project_proposal_alerts')->where('task_id', 3)->update(['task_id' => 1]);
        $this->assertCount(2, $this->cards(3));
    }

    public function test_only_current_eligible_owners_receive_feedback_and_the_original_reason_survives_resubmission(): void
    {
        DB::table('project_task_users')->insert(['task_id' => 1, 'userid' => 1]);
        $this->submit();
        $reason = str_repeat('请补充', 100);
        TaskDeliveryGate::decide(ProjectTask::find(1), 3, 'solution', 1, 'rejected', $reason);
        TaskProposalAlert::sweep();
        $this->assertDatabaseCount('web_socket_dialog_msgs', 2);
        $this->assertSame([], $this->cards(3));
        foreach ([1, 2] as $id) {
            $card = $this->cards($id)[0];
            $this->assertSame('revise', $card['state']);
            $this->assertSame(240, mb_strlen($card['return_reason']));
            $this->assertSame($reason, $this->cards($id, true)[0]['return_reason']);
        }
        $this->submit(3, 2);
        TaskProposalAlert::sweep();
        $this->assertSame('superseded', $this->cards(2)[0]['state']);
        $this->assertSame('resubmitted', $this->cards(3)[0]['event']);
        $this->assertNull($this->cards(3)[0]['return_reason']);
    }

    public function test_deleted_hidden_and_archived_records_never_expose_content(): void
    {
        $this->submit();
        TaskProposalAlert::sweep();
        $this->assertCount(1, $this->cards(3));
        foreach ([
            ['project_tasks', ['visibility' => 3]], ['project_tasks', ['archived_at' => now()]],
            ['projects', ['deleted_at' => now()]], ['projects', ['archived_at' => now()]],
            ['web_socket_dialog_msgs', ['deleted_at' => now()]], ['project_logs', ['project_id' => 9]],
        ] as [$table, $changes]) {
            DB::beginTransaction();
            DB::table($table)->update($changes);
            $this->assertSame([], $this->cards(3, true));
            DB::rollBack();
        }
        DB::table('project_users')->where('userid', 3)->delete();
        $this->assertSame([], $this->cards(3, true));
    }

    public function test_failed_send_is_rolled_back_and_retried_only_after_backoff(): void
    {
        $this->submit();
        DB::statement("CREATE TRIGGER fail_receipt BEFORE UPDATE OF message_id ON pre_project_proposal_alerts
            WHEN NEW.message_id IS NOT NULL BEGIN SELECT RAISE(ABORT, 'receipt failure'); END");
        TaskProposalAlert::sweep();
        $this->assertDatabaseCount('web_socket_dialog_msgs', 0);
        $this->assertDatabaseHas('project_proposal_alerts', ['attempts' => 1, 'message_id' => null]);
        $this->assertSame('pending', ProjectTask::find(1)->delivery_gates['solution']['status']);
        DB::statement('DROP TRIGGER fail_receipt');
        TaskProposalAlert::sweep();
        $this->assertDatabaseCount('web_socket_dialog_msgs', 0);
        $this->travel(61)->seconds();
        TaskProposalAlert::sweep();
        $this->assertCount(1, $this->cards(3));
        $this->assertDatabaseHas('project_proposal_alerts', ['attempts' => 1, 'next_at' => null]);
    }

    public function test_recheck_assignment_and_visibility_before_sending_and_fall_back_to_project_owner(): void
    {
        $this->submit();
        DB::table('users')->where('userid', 3)->update(['disable_at' => now()]);
        TaskProposalAlert::sweep();
        $this->assertDatabaseCount('web_socket_dialog_msgs', 0);
        $this->submit(2, 1);
        DB::table('project_task_users')->delete();
        TaskDeliveryGate::decide(ProjectTask::find(1), 2, 'solution', 2, 'rejected', '补充停用条件');
        TaskProposalAlert::sweep();
        $this->assertSame('revise', $this->cards(1)[0]['state']);
        $this->assertDatabaseCount('web_socket_dialog_msgs', 1);
        TaskDeliveryGate::configure(ProjectTask::find(1), 1, 'solution', 1, 3);
        DB::table('project_users')->where('userid', 1)->delete();
        TaskProposalAlert::sweep();
        $this->assertDatabaseCount('web_socket_dialog_msgs', 1);
    }

    public function test_alert_api_rejects_invalid_batches_and_automation_tokens(): void
    {
        $this->submit(2);
        TaskProposalAlert::sweep();
        $controller = new TaskProposalController();
        request()->replace(['message_ids' => '1', 'open' => '1']);
        $this->assertSame('先小流量验证', $controller->alerts()['data'][0]['snapshot']['content']);
        foreach ([['1,2', '1'], ['0', '0'], ['1', '2'], [str_repeat('1,', 20) . '1', '0'], [['1'], '0']] as [$ids, $open]) {
            request()->replace(['message_ids' => $ids, 'open' => $open]);
            try {
                $controller->alerts();
                $this->fail('Invalid request accepted');
            } catch (ApiException $error) {
                $this->assertSame('参数错误', $error->getMessage());
            }
        }
        request()->replace(['message_ids' => '1']);
        request()->attributes->set('automation_token', true);
        $this->expectExceptionMessage('实际审核人');
        $controller->alerts();
    }
}
