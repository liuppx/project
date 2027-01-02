<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Http\Controllers\Api\TaskAutomationController;
use App\Models\AutomationToken;
use App\Models\ProjectAgentRun;
use App\Models\ProjectAutomationVersion;
use App\Models\ProjectLifecycleEvent;
use App\Models\ProjectTask;
use App\Models\ProjectTaskDeliveryGate;
use App\Models\User;
use App\Module\TaskAgentExecution;
use App\Module\TaskAutomation;
use App\Module\TaskDeliveryGate;
use App\Module\TaskFollowUp;
use App\Module\TaskReview;
use App\Services\RequestContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProjectDeliveryDatabase;
use Tests\TestCase;

class TaskReviewTest extends TestCase
{
    use ProjectDeliveryDatabase;

    private function task(): ProjectTask
    {
        $version = ProjectAutomationVersion::createInstance([
            'project_id' => 1, 'base_version' => 0, 'created_by' => 1, 'status' => 'applied',
            'configuration' => ['repository' => 'yeying-community/project', 'acceptance' => ['通过隔离回归']],
            'provenance' => ['source' => 'test'],
        ]);
        $version->save();
        DB::table('projects')->where('id', 1)->update(['automation_config_id' => $version->id]);
        DB::table('project_flow_items')->where('id', 1)->update(['workflow_key' => 'triage']);
        DB::table('project_flow_items')->where('id', 2)->update(['workflow_key' => 'acceptance']);
        $task = ProjectTask::findOrFail(1);
        TaskAutomation::initialize($task);
        return $task->fresh();
    }

    private function workbench(int $user = 2, string $filter = 'waiting', int $page = 1, int $project = 0): array
    {
        RequestContext::save('auth', User::fillInstance(['userid' => $user]));
        request()->replace(['filter' => $filter, 'page' => $page, 'project_id' => $project]);
        return (new TaskAutomationController)->workbench()['data'];
    }

    private function waits(int $user = 2, int $project = 0): array
    {
        RequestContext::save('auth', User::fillInstance(['userid' => $user]));
        request()->replace(['view' => 'solution_waits', 'project_id' => $project]);
        return (new TaskAutomationController)->workbench()['data'];
    }

    private function queueView(int $user, array $options = [], int $project = 0): array
    {
        RequestContext::save('auth', User::fillInstance(['userid' => $user]));
        request()->replace($options + ['view' => 'daily', 'project_id' => $project]);
        return (new TaskAutomationController)->workbench()['data'];
    }

    private function anotherTask(int $id): ProjectTask
    {
        DB::table('project_tasks')->insert(['id' => $id, 'name' => '任务' . $id]);
        DB::table('project_task_users')->insert(['task_id' => $id, 'userid' => 2]);
        $task = ProjectTask::findOrFail($id);
        TaskAutomation::initialize($task);
        return $task->fresh();
    }

    public function test_next_review_reselects_after_reassignment_and_skips_current_paused_and_hidden_tasks(): void
    {
        $this->freezeSecond();
        $current = $this->task();
        $first = $this->anotherTask(2);
        $second = $this->anotherTask(3);
        foreach ([$current, $first, $second] as $task) {
            TaskDeliveryGate::configure($task, 2, 'solution', 3, 0);
            $this->travel(1)->minute();
        }
        $options = ['view' => 'review_queue', 'current_task_id' => 1];
        $open = ['open' => '1'] + $options;
        $this->assertTrue($this->workbench(3, 'review')['review_queue_available']);
        $queue = $this->queueView(3, $options);
        $this->assertTrue($queue['current_pending']);
        $this->assertSame(2, $queue['remaining']);
        $this->assertNull($queue['next']);
        $this->assertSame(2, $this->queueView(3, $open)['next']['review']['task_id']);
        TaskDeliveryGate::decide($current, 3, 'solution', 1, 'approved', '仅供本次审批');
        TaskDeliveryGate::configure($first, 2, 'solution', 1, 1);
        $queue = $this->queueView(3, $open);
        $this->assertFalse($queue['current_pending']);
        $this->assertSame(1, $queue['remaining']);
        $this->assertSame(3, $queue['next']['review']['task_id']);
        $this->assertTrue($queue['next']['review']['gates']['solution']['can_approve']);
        $this->assertSame('pending', $second->fresh()->delivery_gates['solution']['status']);
        $this->assertStringNotContainsString('仅供本次审批', json_encode($queue, JSON_UNESCAPED_UNICODE));
        DB::table('project_task_automations')->where('task_id', 3)->update(['paused' => true]);
        $this->assertSame(0, $this->queueView(3, $open)['remaining']);
        DB::table('project_task_automations')->where('task_id', 3)->update(['paused' => false]);
        DB::table('project_tasks')->where('id', 3)->update(['visibility' => 3]);
        $this->assertNull($this->queueView(3, $open)['next']);
        $this->assertSame(0, $this->queueView(3)['reviews']['total']);
        $this->assertSame(1, ProjectLifecycleEvent::where('kind', 'gate.decided')->count());
        DB::table('project_users')->where('userid', 3)->delete();
        $this->denied(fn () => $this->queueView(3, $open, 1), '不在成员列表');
    }

    public function test_daily_shows_personal_follow_ups_and_owned_blocks_without_materials_or_other_peoples_notes(): void
    {
        $this->freezeSecond();
        $task = $this->task();
        $second = $this->anotherTask(2);
        TaskDeliveryGate::configure($task, 2, 'solution', 3, 0);
        TaskFollowUp::change($task, 2, 1, 0, $this->followUp());
        DB::table('project_flow_items')->where('id', 1)->update(['workflow_key' => 'blocked']);
        $this->travel(2)->hours();
        $owner = $this->queueView(2);
        $this->assertSame(0, $owner['follow_ups']['total']);
        $this->assertSame(2, $owner['blocked']['total']);
        $this->assertSame(0, $owner['reviews']['total']);
        $reviewer = $this->queueView(3, [], 1);
        $this->assertSame('daily', $reviewer['view']);
        $this->assertSame(1, $reviewer['project_id']);
        $this->assertSame(0, $reviewer['blocked']['total']);
        $this->assertSame(1, $reviewer['follow_ups']['total']);
        $this->assertTrue($reviewer['follow_ups']['items'][0]['overdue']);
        $this->assertSame(['solution'], $reviewer['reviews']['items'][0]['reviews']);
        foreach (['等待测试环境', '核验部署', 'follow_up_owner_id', 'evidence', 'proposal_snapshot', 'identity'] as $text) {
            $this->assertStringNotContainsString($text, json_encode($reviewer, JSON_UNESCAPED_UNICODE));
        }
        $this->assertSame(1, $this->queueView(3, ['view' => 'review_queue', 'current_task_id' => 2])['remaining']);
        DB::table('project_tasks')->where('id', $second->id)->update(['complete_at' => now()]);
        $this->assertSame(1, $this->queueView(2)['blocked']['total']);
        DB::table('project_users')->where('userid', 3)->delete();
        $this->assertSame(0, $this->queueView(3)['follow_ups']['total']);
        $this->denied(fn () => $this->queueView(3, [], 1), '不在成员列表');
    }

    public function test_daily_hands_an_unowned_block_to_the_project_owner_only_while_it_is_visible_and_open(): void
    {
        $this->task();
        DB::table('project_flow_items')->where('id', 1)->update(['workflow_key' => 'blocked']);
        $blocks = fn (int $user) => array_column($this->queueView($user)['blocked']['items'], 'task_id');
        $this->assertSame([], $blocks(1));
        $this->assertSame([1], $blocks(2));
        DB::table('project_users')->where('userid', 2)->delete();
        $this->assertSame([1], $blocks(1));
        $this->assertSame([], $blocks(2));
        $this->assertSame([], $blocks(3));
        DB::table('project_task_users')->insert(['task_id' => 1, 'userid' => 3]);
        $this->assertSame([], $blocks(1));
        $this->assertSame([1], $blocks(3));
        DB::table('projects')->where('id', 1)->update(['archived_at' => now()]);
        $this->assertSame([], $blocks(3));
    }

    public function test_review_priority_blocks_first_then_risk_and_keeps_multiple_gates_on_one_task(): void
    {
        $this->freezeSecond();
        $first = $this->task();
        $second = $this->anotherTask(2);
        foreach ([$first, $second] as $task) {
            DB::table('project_task_automations')->where('task_id', $task->id)->update(['head_sha' => str_repeat('a', 40)]);
            TaskDeliveryGate::configure($task, 2, 'deployment', 3, 0);
        }
        DB::table('project_task_automations')->where('task_id', 2)->update(['risk_level' => 'high']);
        $order = fn () => array_column($this->queueView(3)['reviews']['items'], 'task_id');
        $this->assertSame([2, 1], $order());
        DB::table('project_flow_items')->where('id', 2)->update(['workflow_key' => 'blocked']);
        DB::table('project_tasks')->where('id', 1)->update(['flow_item_id' => 2]);
        $this->assertSame([1, 2], $order());
        DB::table('project_task_automations')->where('task_id', 2)->update(['next_review_at' => now()->subMinute()]);
        $this->assertSame([2, 1], $order());
        DB::table('project_task_automations')->where('task_id', 2)->update(['next_review_at' => null]);
        DB::table('project_tasks')->where('id', 1)->update(['flow_item_id' => 1]);
        TaskDeliveryGate::configure($first, 2, 'solution', 3, 0);
        $this->assertSame([1, 2], $order());
        $this->assertSame(['solution', 'deployment'], $this->queueView(3)['reviews']['items'][0]['reviews']);
        $this->assertSame([1, 2], $this->workbench(3, 'review')['items']->pluck('task.id')->all());
        $options = ['view' => 'review_queue', 'current_task_id' => 1, 'open' => 1];
        TaskDeliveryGate::decide($first, 3, 'solution', 1, 'approved', '已通过第一项');
        $next = $this->queueView(3, $options);
        $this->assertTrue($next['current_pending']);
        $this->assertSame(1, $next['remaining']);
        $this->assertSame(2, $next['next']['review']['task_id']);
        DB::table('project_task_delivery_gates')->where('task_id', 2)->where('kind', 'deployment')->update(['revision' => 9]);
        $this->assertSame([1], $order());
        $this->assertNull($this->queueView(3, $options)['next']);
        DB::table('project_task_automations')->where('task_id', 1)->update(['head_sha' => null]);
        $this->assertSame([], $order());
    }

    public function test_queue_is_human_only_and_token_daily_is_scoped(): void
    {
        $task = $this->task();
        TaskDeliveryGate::configure($task, 2, 'solution', 2, 0);
        $view = ['view' => 'review_queue'];
        foreach ([[], ['current_task_id' => 0], ['current_task_id' => '2x'], ['current_task_id' => 1, 'open' => 'yes']] as $params) {
            $this->denied(fn () => $this->queueView(2, $view + $params), '参数错误');
        }
        request()->attributes->set('automation_token', AutomationToken::fillInstance(['id' => 8, 'userid' => 2, 'project_ids' => [1]]));
        $this->denied(fn () => $this->queueView(2), '请指定项目');
        $this->assertSame(1, $this->queueView(2, [], 1)['reviews']['total']);
        $this->denied(fn () => $this->queueView(2, $view + ['current_task_id' => 1, 'open' => 1], 1), '实际审核人');
    }

    public function test_waits_separate_current_handoffs_from_closed_rounds_without_copying_materials(): void
    {
        $this->freezeSecond();
        $task = $this->task();
        $empty = $this->waits();
        $this->assertSame('solution_waits', $empty['view']);
        $this->assertSame(0, $empty['history']['events']);
        $this->assertSame(['count' => 0, 'median_seconds' => null, 'max_seconds' => null], $empty['history']['review']);
        $page = $this->workbench(2, 'all');
        $this->assertTrue($page['solution_waits_available']);
        $this->assertArrayNotHasKey('history', $page);
        TaskDeliveryGate::configure($task, 2, 'solution', 3, 0);
        $this->travel(5)->minutes();
        TaskDeliveryGate::configure($task, 2, 'solution', 1, 1);
        $this->travel(1)->minute();
        $pending = $this->waits(2, 1);
        $this->assertSame(1, $pending['project_id']);
        $this->assertSame(60, $pending['queues']['others']['oldest']['waiting_seconds']);
        $this->assertSame([1], $pending['queues']['others']['oldest']['owner_ids']);
        $this->assertSame('review', $pending['queues']['others']['oldest']['action']);
        $this->assertSame(0, $pending['history']['unpaired_decisions']);
        $this->assertSame(0, $this->waits(3)['history']['events']);
        TaskDeliveryGate::decide($task, 1, 'solution', 2, 'rejected', 'sensitive return reason');
        $this->travel(17)->seconds();
        $returned = $this->waits();
        $this->assertSame(360, $returned['history']['review']['median_seconds']);
        $this->assertSame(17, $returned['queues']['mine']['oldest']['waiting_seconds']);
        $this->assertSame('revise', $returned['queues']['mine']['oldest']['action']);
        $this->assertSame([2], $returned['queues']['mine']['oldest']['owner_ids']);
        TaskDeliveryGate::configure($task, 2, 'solution', 1, 3);
        $this->travel(1)->second();
        TaskDeliveryGate::decide($task, 1, 'solution', 4, 'approved', 'sensitive approval');
        $approved = $this->waits();
        $this->assertSame(['total' => 0, 'unknown' => 0, 'oldest' => null], $approved['queues']['mine']);
        $this->assertSame(5, $approved['history']['events']);
        $this->assertSame(1, $approved['history']['tasks']);
        $this->assertSame(['count' => 2, 'median_seconds' => 180.5, 'max_seconds' => 360], $approved['history']['review']);
        $this->assertSame(['count' => 1, 'median_seconds' => 17, 'max_seconds' => 17], $approved['history']['revision']);
        foreach (['sensitive', 'proposal_snapshot', 'evidence', 'sha256', 'delivery_gates'] as $field) {
            $this->assertStringNotContainsString($field, json_encode([$approved, $returned, $pending]));
        }
        DB::table('project_tasks')->where('id', 1)->update(['complete_at' => now()]);
        $this->assertSame(0, $this->waits()['history']['events']);
    }

    public function test_waits_authorize_subtask_events_independently_and_bound_the_history_window(): void
    {
        $this->freezeSecond();
        $parent = $this->task();
        TaskDeliveryGate::configure($parent, 2, 'solution', 2, 0);
        DB::table('project_tasks')->insert(['id' => 2, 'parent_id' => 1, 'visibility' => 3]);
        DB::table('project_task_users')->insert(['task_id' => 2, 'userid' => 3]);
        $child = ProjectTask::findOrFail(2);
        TaskAutomation::initialize($child);
        TaskDeliveryGate::configure($child, 3, 'solution', 3, 0);
        TaskDeliveryGate::decide($child, 3, 'solution', 1, 'approved', 'child only');
        $this->assertSame(1, $this->waits(2)['history']['events']);
        $this->assertSame(0, $this->waits(2)['history']['review']['count']);
        $history = $this->waits(3)['history'];
        $this->assertSame(2, $history['events']);
        $this->assertSame(0, $history['review']['median_seconds']);
        $this->assertFalse($history['truncated']);
        $entry = ['project_id' => 1, 'task_id' => 1, 'userid' => 2, 'detail' => '记录任务关卡结论',
            'record' => json_encode(['gate_kind' => 'solution', 'gate' => ['status' => 'approved']])];
        DB::table('project_logs')->insert(array_fill(0, 200, $entry));
        DB::table('project_logs')->insert(array_replace($entry, ['record' => 'bad json']));
        $bounded = $this->waits(2)['history'];
        $this->assertTrue($bounded['truncated']);
        $this->assertSame(200, $bounded['events']);
        $this->assertSame(200, $bounded['unpaired_decisions']);
        $this->assertNull($bounded['review']['max_seconds']);
        $this->assertSame($history, $this->waits(3)['history']);
    }

    private function followUp(): array
    {
        return ['action' => 'set', 'owner_id' => 3, 'reason' => '等待测试环境', 'next_action' => '核验部署',
            'resume_when' => '健康检查通过', 'review_at' => now()->addHour()->setTimezone('Asia/Shanghai')->toIso8601String()];
    }

    private function successfulRun(): ProjectAgentRun
    {
        DB::table('project_flow_items')->where('id', 1)->update(['workflow_key' => 'running']);
        $run = ProjectAgentRun::createInstance(['project_id' => 1, 'task_id' => 1, 'task_revision' => 1,
            'requested_by' => 2, 'status' => 'succeeded', 'summary' => '完成实现', 'capabilities' => [],
            'expires_at' => now()->subHour(), 'finished_at' => now()->subHours(2)]);
        $run->save();
        return $run;
    }

    public function test_success_needs_delivery_until_superseded_without_a_fake_failure_or_approval(): void
    {
        $task = $this->task();
        $run = $this->successfulRun();
        $page = $this->workbench(2, 'auto');
        $this->assertSame('waiting', $page['filter']);
        $this->assertSame(1, $page['total']);
        $item = $page['items'][0];
        $this->assertStringContainsString('PR', $item['waiting_reason']);
        $this->assertSame($run->finished_at->toISOString(), $item['waiting_since']);
        $this->assertFalse($item['expired']);
        $this->assertSame(0, $this->workbench(2, 'running')['total']);
        $this->assertSame(0, $this->workbench(1, 'review')['total']);
        $record = TaskAutomation::current($task);
        $review = TaskReview::summary($task, $record, 2);
        $this->assertSame(['action' => 'link_target', 'owner_ids' => [2]], $review['next_step']);
        $this->assertSame(['pr', 'ci'], $review['missing']);
        $this->assertFalse($review['gates']['acceptance']['can_approve']);
        $this->assertNull($record->waiting_reason);
        $this->assertNull($record->next_review_at);

        $new = $run->replicate();
        $new->status = 'queued';
        $new->finished_at = null;
        $new->expires_at = now()->addHour();
        $new->save();
        $this->assertSame(0, $this->workbench()['total']);
        $this->assertSame('running', $this->workbench(2, 'auto')['filter']);
        $this->assertNull(TaskReview::summary($task, $record, 2)['next_step']);
        $this->denied(fn () => TaskAutomation::target($task, 1, str_repeat('a', 40), 7, $run->id), '交付信息已变化');
        $this->assertNull($record->fresh()->head_sha);
    }

    public function test_delivery_action_respects_follow_up_workflow_and_evidence(): void
    {
        $task = $this->task();
        $this->successfulRun();
        $record = TaskAutomation::current($task);
        $record->repository = '';
        $record->policy = array_replace($record->policy, ['require_pr' => false, 'require_ci' => false]);
        $record->save();
        $next = fn () => TaskReview::summary($task->fresh(), $record->fresh(), 2)['next_step']['action'] ?? null;
        $this->assertSame('prepare_acceptance', $next());
        $this->assertStringNotContainsString('PR', $this->workbench()['items'][0]['waiting_reason']);
        $record->policy = array_replace($record->policy, ['require_tester' => true]);
        $record->save();
        $this->assertSame('verify_delivery', $next());
        DB::table('project_flow_items')->where('id', 1)->update(['workflow_key' => 'blocked']);
        $this->assertSame('unblock', $next());
        DB::table('project_flow_items')->where('id', 1)->update(['workflow_key' => 'acceptance']);
        $this->assertSame(0, $this->workbench()['total']);
        DB::table('project_flow_items')->where('id', 1)->update(['workflow_key' => 'running']);
        TaskFollowUp::change($task, 2, 1, 0, $this->followUp());
        $this->assertSame('follow_up', $next());
        $this->assertNull($this->workbench()['items'][0]['waiting_reason']);
        $this->assertSame(1, $this->workbench()['total']);
    }

    public function test_report_bound_target_requires_current_run_and_retires_the_old_handoff(): void
    {
        $task = $this->task();
        $run = $this->successfulRun();
        $this->workbench();
        $sha = str_repeat('c', 40);
        $this->denied(fn () => TaskAutomation::target($task, 1, $sha, 0, $run->id), '交付信息已变化');
        $this->denied(fn () => TaskAutomation::target($task, 1, $sha, 4294967296, $run->id), '有效的目标提交');
        $record = TaskAutomation::target($task, 1, $sha, 9, $run->id);
        $this->assertSame(2, $record->revision);
        $this->assertSame(0, $this->workbench()['total']);
        $this->assertNull($this->workbench(2, 'all')['items'][0]['run']);
        $review = TaskReview::summary($task->fresh(), $record, 2);
        $this->assertNull($review['report']);
        $this->assertSame('checking', $review['github_sync']['hold']);
        $this->assertSame('pending', $review['gates']['acceptance']['status']);
        $this->assertSame('succeeded', $run->fresh()->status);
        $this->assertSame($run->id, ProjectLifecycleEvent::where('kind', 'task.target')->first()->payload['reported_run_id']);
        $this->denied(fn () => TaskAutomation::target($task, 1, $sha, 10, $run->id), '任务版本');
    }

    public function test_another_reviewers_gate_supersedes_the_report_and_blocks_a_stale_form(): void
    {
        $task = $this->task();
        $run = $this->successfulRun();
        TaskDeliveryGate::configure($task, 2, 'solution', 3, 0);
        $this->assertNull($this->workbench()['items'][0]['waiting_reason']);
        $review = TaskReview::summary($task->fresh(), TaskAutomation::current($task), 2);
        $this->assertSame(['action' => 'review', 'kind' => 'solution', 'owner_ids' => [3]], $review['next_step']);
        $this->denied(fn () => TaskAutomation::target($task, 1, str_repeat('f', 40), 7, $run->id), '交付信息已变化');
        $this->assertNull(TaskAutomation::current($task)->head_sha);
    }

    private function denied(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail('The operation must be rejected.');
        } catch (ApiException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    public function test_assignment_does_not_override_visibility_or_membership_and_wait_time_is_stable(): void
    {
        $task = $this->task();
        TaskDeliveryGate::configure($task, 2, 'solution', 3, 0);
        $row = $this->workbench(3, 'auto');
        $this->assertSame('review', $row['filter']);
        $this->assertSame(['solution'], $row['items'][0]['reviews']);
        $since = $row['items'][0]['waiting_since'];
        $this->assertNotEmpty($since);
        $this->travel(4)->minutes();
        TaskDeliveryGate::syncIndex($task->fresh());
        $this->assertSame($since, $this->workbench(3, 'review')['items'][0]['waiting_since']);
        $this->assertSame(['mine' => 1, 'others' => 0], $row['solution_counts']);
        $this->assertSame(240, $this->workbench(3, 'solution_mine')['items'][0]['solution_review']['waiting_seconds']);
        $this->assertSame('others', $this->workbench(2, 'solution_others')['items'][0]['solution_review']['queue']);
        DB::table('project_tasks')->where('id', 1)->update(['visibility' => 3]);
        $this->assertSame(0, $this->workbench(3, 'all')['total']);
        $this->assertSame(0, $this->waits(3)['history']['events']);
        $this->assertSame('reassign_reviewer', $this->waits(2)['queues']['mine']['oldest']['action']);
        $this->assertSame(['mine' => 0, 'others' => 0], $this->workbench(3, 'solution_mine')['solution_counts']);
        $this->assertSame(['mine' => 1, 'others' => 0], $this->workbench(2, 'solution_others')['solution_counts']);
        $unavailable = $this->workbench(2, 'waiting')['items'][0];
        $this->assertFalse($unavailable['reviewer_left']);
        $this->assertSame('reassign_reviewer', $unavailable['solution_review']['action']);
        $this->assertSame([2], $unavailable['solution_review']['owner_ids']);
        $summary = TaskReview::summary($task->fresh(), TaskAutomation::current($task), 2);
        $this->assertTrue($summary['gates']['solution']['needs_reassignment']);
        $this->assertSame(['action' => 'reassign_reviewer', 'owner_ids' => [2]], $summary['next_step']);
        $this->denied(fn () => TaskDeliveryGate::decide($task, 3, 'solution', 1, 'approved', '已核对'), '无任务权限');
        DB::table('project_task_visibility_users')->insert(['task_id' => 1, 'userid' => 3]);
        $this->assertSame(1, $this->workbench(3, 'review')['total']);
        $this->assertSame(1, $this->workbench(2, 'solution_others')['total']);
        $this->assertSame(0, $this->workbench(2, 'waiting')['total']);
        DB::table('project_users')->where('userid', 3)->delete();
        $this->assertSame(0, $this->workbench(3, 'all')['total']);
        $this->assertTrue($this->workbench(2, 'waiting')['items'][0]['reviewer_left']);
        TaskDeliveryGate::configure($task, 2, 'solution', 2, 1);
        $this->assertSame(0, $this->workbench(2, 'waiting')['total']);
        $this->assertSame(['action' => 'review', 'kind' => 'solution', 'owner_ids' => [2]],
            TaskReview::summary($task->fresh(), TaskAutomation::current($task), 2)['next_step']);
    }

    public function test_unsubmitted_solution_waits_for_owner_then_routes_to_reviewer_without_old_run(): void
    {
        $task = $this->task();
        ProjectAgentRun::createInstance(['project_id' => 1, 'task_id' => 1, 'task_revision' => 1, 'requested_by' => 2,
            'status' => 'failed', 'summary' => '旧报告', 'capabilities' => [], 'expires_at' => now()->addHour()])->save();
        $this->assertSame(1, $this->workbench()['total']);
        TaskAutomation::plan($task, ['risk_level' => 'high', 'reason' => '影响账户'], 1);
        $this->assertFalse(ProjectTaskDeliveryGate::whereKind('solution')->sole()->actionable);
        // Simulate a pre-upgrade index that has not yet been resynced.
        ProjectTaskDeliveryGate::whereKind('solution')->update(['actionable' => true]);
        $pending = $this->workbench(2, 'auto');
        $this->assertSame('waiting', $pending['filter']);
        $this->assertTrue($pending['items'][0]['needs_proposal']);
        $this->assertSame('submit_solution', $pending['items'][0]['solution_review']['action']);
        $this->assertSame('mine', $pending['items'][0]['solution_review']['queue']);
        $this->assertSame([2], $pending['items'][0]['solution_review']['owner_ids']);
        $this->assertNull($pending['items'][0]['solution_review']['proposal_version']);
        $this->assertSame([], $pending['items'][0]['reviews']);
        $this->assertNull($this->workbench(2, 'all')['items'][0]['run']);
        $review = TaskReview::summary($task->fresh(), TaskAutomation::current($task), 1);
        $this->assertSame('medium', $review['risk']['previous']);
        $this->assertSame('high', $review['risk']['level']);
        $this->assertNull($review['report']);
        $this->assertFalse($review['gates']['solution']['can_approve']);
        $this->assertSame('proposal', $review['gates']['solution']['blocker']);
        $this->assertSame(['action' => 'submit_solution', 'owner_ids' => [2]], $review['next_step']);
        $this->assertSame(0, $this->workbench(1, 'review')['total']);
        $this->assertFalse($review['gates']['acceptance']['can_approve']);
        TaskDeliveryGate::configure($task, 2, 'solution', 1, 1);
        $this->assertSame(0, $this->workbench()['total']);
        $assigned = $this->workbench(1, 'auto');
        $this->assertSame('review', $assigned['filter']);
        $this->assertFalse($assigned['items'][0]['needs_proposal']);
        $this->assertSame(['solution'], $assigned['items'][0]['reviews']);
        $this->assertSame('review', $assigned['items'][0]['solution_review']['action']);
        $this->assertSame([1], $assigned['items'][0]['solution_review']['owner_ids']);
        $this->assertSame($assigned['items'][0]['waiting_since'], $assigned['items'][0]['solution_review']['waiting_since']);
        $review = TaskReview::summary($task->fresh(), TaskAutomation::current($task), 1);
        $this->assertTrue($review['gates']['solution']['can_approve']);
        $this->assertSame('task_description', $review['gates']['solution']['proposal_snapshot']['source']);
        TaskDeliveryGate::decide($task, 1, 'solution', 2, 'rejected', '需要补回滚步骤');
        $this->assertSame(['solution'], $this->workbench()['items'][0]['rejected']);
        $returned = $this->workbench()['items'][0]['solution_review'];
        $this->assertSame('revise', $returned['action']);
        $this->assertSame([2], $returned['owner_ids']);
        $this->assertSame('需要补回滚步骤', $returned['return_reason']);
        $this->assertNotNull($returned['waiting_since']);
        $this->assertSame(0, $this->workbench(1, 'review')['total']);
        TaskDeliveryGate::configure($task, 2, 'solution', 1, 3);
        $this->assertSame(0, $this->workbench()['total']);
        DB::table('project_flow_items')->where('id', 1)->update(['workflow_key' => 'blocked']);
        $this->assertSame(1, $this->workbench()['total']);
    }

    public function test_next_step_matches_the_proposal_handler_until_a_person_arranges_follow_up(): void
    {
        $task = $this->task();
        TaskDeliveryGate::configure($task, 2, 'solution', 3, 0);
        DB::table('project_flow_items')->where('id', 1)->update(['workflow_key' => 'blocked']);
        $step = fn () => TaskReview::summary($task->fresh(), TaskAutomation::current($task), 2)['next_step'];
        $this->assertSame(['action' => 'review', 'kind' => 'solution', 'owner_ids' => [3]], $step());
        TaskDeliveryGate::decide($task, 3, 'solution', 1, 'rejected', '需要补充依据');
        $this->assertSame(['action' => 'unblock', 'owner_ids' => [2]], $step());
        $this->assertSame('unblock', $this->waits()['queues']['mine']['oldest']['action']);
        DB::table('project_flow_items')->where('id', 1)->update(['workflow_key' => 'triage']);
        $this->assertSame(['action' => 'revise', 'owner_ids' => [2]], $step());
        TaskFollowUp::change($task, 2, 1, 0, $this->followUp());
        $this->assertSame(['action' => 'follow_up', 'owner_ids' => [3]], $step());
        DB::table('project_users')->where('userid', 3)->delete();
        $this->assertSame(['action' => 'reassign', 'owner_ids' => [2]], $step());
        TaskFollowUp::change($task, 2, 1, 1, ['action' => 'resolve', 'result' => '完成复查']);
        $this->assertSame(['action' => 'reassign_reviewer', 'owner_ids' => [2]], $step());
        $this->assertSame('reassign_reviewer', $this->waits()['queues']['mine']['oldest']['action']);
    }

    public function test_solution_queue_tracks_active_owners_fallback_and_pause_without_broadening_read_access(): void
    {
        $task = $this->task();
        TaskDeliveryGate::configure($task, 2, 'solution', 1, 0);
        DB::table('project_task_users')->insert(['task_id' => 1, 'userid' => 3, 'owner' => 1]);
        $this->assertSame(['mine' => 0, 'others' => 1], $this->workbench(2, 'auto')['solution_counts']);
        $this->assertSame(['mine' => 1, 'others' => 0], $this->workbench(1, 'solution_mine')['solution_counts']);
        TaskDeliveryGate::decide($task, 1, 'solution', 1, 'rejected', '请补充恢复步骤');
        foreach ([2, 3] as $id) {
            $mine = $this->workbench($id, 'solution_mine');
            $this->assertSame(['mine' => 1, 'others' => 0], $mine['solution_counts']);
            $this->assertSame([2, 3], $mine['items'][0]['solution_review']['owner_ids']);
        }
        $this->assertSame(0, $this->workbench(1, 'solution_others')['total']);
        DB::table('project_task_automations')->update(['paused' => true]);
        $paused = $this->workbench(2, 'waiting');
        $this->assertSame(['mine' => 0, 'others' => 0], $paused['solution_counts']);
        $this->assertNull($paused['items'][0]['solution_review']['queue']);
        $this->assertNull($paused['items'][0]['solution_review']['waiting_seconds']);
        $this->assertSame('check_pause', $paused['items'][0]['solution_review']['action']);
        DB::table('project_task_automations')->update(['paused' => false]);
        DB::table('project_users')->where('userid', 3)->delete();
        $this->assertSame(0, $this->workbench(3, 'solution_mine')['total']);
        $this->assertSame([2], $this->workbench(2, 'solution_mine')['items'][0]['solution_review']['owner_ids']);
        DB::table('project_task_users')->where('userid', 2)->update(['owner' => 0]);
        $fallback = $this->workbench(1, 'solution_mine');
        $this->assertSame([1], $fallback['items'][0]['solution_review']['owner_ids']);
        $this->assertSame(['mine' => 0, 'others' => 1], $this->workbench(2, 'solution_others')['solution_counts']);
        DB::table('project_flow_items')->where('id', 1)->update(['workflow_key' => 'cancelled']);
        $this->assertSame(['mine' => 0, 'others' => 0], $this->workbench(2, 'all')['solution_counts']);
        DB::table('project_flow_items')->where('id', 1)->update(['workflow_key' => 'triage']);
        DB::table('project_tasks')->update(['complete_at' => now()]);
        $this->assertSame(0, $this->workbench(1, 'solution_mine')['total']);
    }

    public function test_solution_queue_ignores_outdated_index_and_unknown_times_and_bounds_clock_skew(): void
    {
        $task = $this->task();
        TaskDeliveryGate::configure($task, 2, 'solution', 3, 0);
        $gate = DB::table('project_task_delivery_gates')->where('kind', 'solution');
        $gate->update(['updated_at' => now()->addDay()]);
        $this->assertSame(0, $this->workbench(3, 'solution_mine')['items'][0]['solution_review']['waiting_seconds']);
        $gate->update(['updated_at' => null]);
        $this->assertSame(['total' => 1, 'unknown' => 1, 'oldest' => null], $this->waits(2)['queues']['others']);
        $this->assertNull($this->workbench(2, 'solution_others')['items'][0]['solution_review']['waiting_seconds']);
        $gate->update(['revision' => 2]);
        $this->assertSame(0, $this->workbench(3, 'solution_mine')['total']);
        $this->assertSame(['mine' => 0, 'others' => 0], $this->workbench(2, 'solution_others')['solution_counts']);
        $this->assertNull($this->workbench(2, 'all')['items'][0]['solution_review']);
        $this->assertSame(0, $this->workbench(3, 'review')['total']);
        $this->assertSame(0, $this->workbench(3, 'all')['total']);
        $this->denied(fn () => $this->workbench(2, 'solution_any'), '参数错误');
    }

    public function test_solution_counts_respect_project_scope_archival_and_removed_membership(): void
    {
        $task = $this->task();
        TaskDeliveryGate::configure($task, 2, 'solution', 2, 0);
        DB::table('projects')->insert(['id' => 2, 'userid' => 1]);
        DB::table('project_users')->insert([
            ['project_id' => 2, 'userid' => 1, 'owner' => 1],
            ['project_id' => 2, 'userid' => 2, 'owner' => 0],
        ]);
        DB::table('project_tasks')->insert(['id' => 2, 'project_id' => 2]);
        DB::table('project_task_users')->insert(['task_id' => 2, 'project_id' => 2, 'userid' => 2]);
        DB::table('project_task_automations')->insert(['task_id' => 2, 'project_id' => 2, 'policy' => '{}',
            'repository' => 'org/repo', 'risk_level' => 'high']);
        TaskDeliveryGate::configure(ProjectTask::findOrFail(2), 2, 'solution', 1, 0);
        $this->assertSame(['mine' => 1, 'others' => 1], $this->workbench(2, 'review')['solution_counts']);
        $this->assertSame(['mine' => 1, 'others' => 0], $this->workbench(2, 'all', 1, 1)['solution_counts']);
        $second = $this->workbench(2, 'solution_others', 1, 2);
        $this->assertSame(2, $this->waits(2)['history']['tasks']);
        $this->assertSame(1, $this->waits(2, 2)['history']['tasks']);
        $this->assertSame(2, $this->waits(2, 2)['queues']['others']['oldest']['task_id']);
        $this->assertSame(['mine' => 0, 'others' => 1], $second['solution_counts']);
        $this->assertSame([2], $second['items']->pluck('task.id')->all());
        DB::table('projects')->where('id', 1)->update(['archived_at' => now()]);
        $this->assertSame(['mine' => 0, 'others' => 1], $this->workbench(2, 'all')['solution_counts']);
        DB::table('project_users')->where('project_id', 2)->where('userid', 2)->delete();
        $this->assertSame(['mine' => 0, 'others' => 0], $this->workbench(2, 'all')['solution_counts']);
        $this->denied(fn () => $this->workbench(2, 'solution_others', 1, 2), '不在成员列表');
        $this->denied(fn () => $this->waits(2, 2), '不在成员列表');
        $this->assertSame(0, $this->waits(2)['history']['events']);
    }

    public function test_follow_up_is_versioned_and_resolution_never_resumes_a_task(): void
    {
        $task = $this->task();
        $result = TaskFollowUp::change($task, 2, 1, 0, $this->followUp());
        $this->assertSame(1, $result['version']);
        $this->assertSame(1, TaskAutomation::current($task)->revision);
        $this->assertSame(1, $this->workbench(3)['total']);
        $this->denied(fn () => TaskFollowUp::change($task, 2, 1, 0, $this->followUp()), '跟进已更新');
        TaskAgentExecution::pause($task, 1, true, '人工核对');
        $this->travel(2)->hours();
        $review = TaskReview::summary($task->fresh(), TaskAutomation::current($task), 3);
        $this->assertTrue($review['follow_up']['stale']);
        $this->assertTrue($review['follow_up']['overdue']);
        $this->assertTrue($review['permissions']['resolve_follow_up']);
        $this->assertFalse($review['permissions']['set_follow_up']);
        $resolve = ['action' => 'resolve', 'result' => '健康检查通过'];
        $this->denied(fn () => TaskFollowUp::change($task, 3, 1, 1, $resolve), '任务版本');
        $resolved = TaskFollowUp::change($task, 3, 2, 1, $resolve);
        $this->assertSame(2, $resolved['version']);
        $this->assertNull($resolved['follow_up']);
        $this->assertTrue(TaskAutomation::current($task)->paused);
        $this->assertSame(0, $this->workbench(3)['total']);
        $this->assertSame(1, $this->workbench()['total']);
        $this->assertSame(0, ProjectAgentRun::count());
        $event = ProjectLifecycleEvent::where('kind', 'followup.resolved')->sole();
        $this->assertSame('健康检查通过', $event->payload['result']);
        $this->assertSame(3, $event->actor_id);
    }

    public function test_follow_up_enforces_permissions_deadline_and_visibility_before_writing(): void
    {
        $task = $this->task();
        foreach (['2026-02-30T08:00:00Z', 'tomorrow', now()->subHour()->toISOString(), now()->addDay()->toDateTimeString()] as $invalid) {
            $this->denied(fn () => TaskFollowUp::change($task, 2, 1, 0, ['review_at' => $invalid] + $this->followUp()), '复查时间');
        }
        $this->denied(fn () => TaskFollowUp::change($task, 3, 1, 0, $this->followUp()), '负责人');
        $this->denied(fn () => TaskFollowUp::change($task, 2, 1, 0, ['owner_id' => 99] + $this->followUp()), '可查看');
        $this->denied(fn () => TaskFollowUp::change($task, 2, 1, 0, ['resume_when' => ' '] + $this->followUp()), '跟进');
        $this->denied(fn () => TaskFollowUp::change($task, 2, 1, 0, ['paused' => false] + $this->followUp()), '跟进');
        DB::table('project_tasks')->where('id', 1)->update(['visibility' => 3]);
        $this->denied(fn () => TaskFollowUp::change($task, 2, 1, 0, $this->followUp()), '可查看');
        $this->denied(fn () => TaskDeliveryGate::configure($task, 2, 'solution', 3, 0), '可查看');
        $this->assertSame(0, TaskAutomation::current($task)->follow_up_version);
        request()->attributes->set('automation_token', AutomationToken::fillInstance(['id' => 8, 'userid' => 2, 'project_ids' => [1]]));
        TaskFollowUp::change($task, 2, 1, 0, ['owner_id' => 1] + $this->followUp());
        $this->denied(fn () => TaskFollowUp::change($task, 2, 1, 1, ['action' => 'resolve', 'result' => '已处理']), '实际审核人');
        $this->assertFalse(TaskReview::summary($task->fresh(), TaskAutomation::current($task), 2)['permissions']['resolve_follow_up']);
    }

    public function test_workbench_prioritizes_overdue_then_risk_before_paginating_and_deduplicates(): void
    {
        $task = $this->task();
        for ($id = 1; $id <= 52; $id++) {
            if ($id > 1) {
                DB::table('project_tasks')->insert(['id' => $id, 'project_id' => 1, 'flow_item_id' => 1]);
                DB::table('project_task_users')->insert(['task_id' => $id, 'userid' => 2]);
                $task = ProjectTask::findOrFail($id);
                TaskAutomation::initialize($task);
            }
            TaskDeliveryGate::configure($task, 2, 'solution', 2, 0);
        }
        DB::table('project_task_automations')->where('task_id', 51)->update(['risk_level' => 'high']);
        DB::table('project_task_automations')->where('task_id', 52)->update(['next_review_at' => now()->subDay()]);
        $first = $this->workbench(2, 'review');
        $this->assertSame(52, $first['total']);
        $this->assertSame([52, 51], collect($first['items'])->pluck('task.id')->take(2)->all());
        $this->assertTrue($first['items'][0]['overdue']);
        $second = $this->workbench(2, 'review', 2);
        $this->assertCount(2, $second['items']);
        $this->assertCount(52, collect($first['items'])->concat($second['items'])->pluck('task.id')->unique());
        DB::enableQueryLog();
        $daily = $this->queueView(2);
        $this->assertLessThanOrEqual(6, count(DB::getQueryLog()));
        DB::disableQueryLog();
        DB::flushQueryLog();
        $this->assertSame(52, $daily['reviews']['total']);
        $this->assertSame(5, $daily['limit']);
        $this->assertSame(collect($first['items'])->pluck('task.id')->take(5)->all(), array_column($daily['reviews']['items'], 'task_id'));
        $live = $this->queueView(2, ['view' => 'review_queue', 'current_task_id' => 52, 'open' => 1]);
        $this->assertSame(51, $live['remaining']);
        $this->assertSame(51, $live['next']['review']['task_id']);

        TaskDeliveryGate::configure($task, 2, 'solution', 3, 1);
        DB::table('project_task_delivery_gates')->where('kind', 'solution')->where('task_id', 1)
            ->update(['updated_at' => now()->subDay()]);
        $mine = $this->workbench(2, 'solution_mine');
        $this->assertSame(['mine' => 51, 'others' => 1], $mine['solution_counts']);
        $this->assertSame(51, $mine['total']);
        $this->assertSame(1, $mine['items'][0]['task']->id);
        $this->assertCount(50, $mine['items']);
        $end = $this->workbench(2, 'solution_mine', 100);
        $this->assertSame(2, $end['page']);
        $this->assertCount(1, $end['items']);
        $this->assertCount(51, $mine['items']->concat($end['items'])->pluck('task.id')->unique());
        $other = $this->workbench(2, 'solution_others', 2);
        $this->assertSame(1, $other['page']);
        $this->assertSame([52], $other['items']->pluck('task.id')->all());
        DB::enableQueryLog();
        $overview = $this->waits(2);
        $this->assertLessThanOrEqual(6, count(DB::getQueryLog()));
        DB::disableQueryLog();
        $this->assertSame(51, $overview['queues']['mine']['total']);
        $this->assertSame(52, $overview['history']['tasks']);
        $this->assertSame(1, $overview['queues']['mine']['oldest']['task_id']);
        $this->assertSame(52, $overview['queues']['others']['oldest']['task_id']);
    }

    public function test_deployment_requires_a_target_and_decision_history_binds_the_task_revision(): void
    {
        $task = $this->task();
        TaskAutomation::plan($task, ['require_deployment' => true, 'reason' => '审核生产变更'], 1);
        $this->denied(fn () => TaskDeliveryGate::decide($task, 1, 'deployment', 1, 'approved', '通过'), '目标提交');
        TaskAutomation::target($task, 2, str_repeat('a', 40), 14);
        TaskDeliveryGate::decide($task, 1, 'deployment', 2, 'approved', '已核对环境');
        $event = ProjectLifecycleEvent::where('kind', 'gate.decided')->sole();
        $this->assertSame(3, $event->payload['task_revision']);
        $this->assertSame(str_repeat('a', 40), $event->payload['head_sha']);
        $this->assertSame(14, $event->payload['pull_number']);
        $this->assertSame('production', $event->payload['environment']);
        $this->assertFalse(ProjectTaskDeliveryGate::where('kind', 'deployment')->sole()->actionable);
    }

    public function test_compact_view_omits_history_and_finds_latest_required_evidence_beyond_thirty_items(): void
    {
        $task = $this->task();
        TaskAutomation::target($task, 1, str_repeat('b', 40), 15);
        DB::table('project_evidence_syncs')->where('task_id', 1)->update(['last_attempt_at' => now()]);
        $evidence = ['project_id' => 1, 'task_id' => 1, 'task_revision' => 2, 'head_sha' => str_repeat('b', 40),
            'status' => 'passed', 'source' => 'github', 'kind' => 'pr', 'details' => '{}', 'url' => 'https://github.com/example/a/pull/15'];
        DB::table('project_delivery_evidences')->insert($evidence);
        for ($i = 0; $i < 31; $i++) {
            DB::table('project_delivery_evidences')->insert(['kind' => 'ci'] + $evidence);
        }
        DB::table('project_delivery_evidences')->insert(['kind' => 'ci', 'status' => 'failed'] + $evidence);
        DB::table('project_delivery_evidences')->insert(['kind' => 'ci', 'task_revision' => 1] + $evidence);
        request()->replace(['task_id' => 1, 'view' => 'review']);
        $data = (new TaskAutomationController)->one()['data'];
        $this->assertSame(['server_time', 'review', 'budget'], array_keys($data));
        $this->assertSame('passed', $data['review']['evidence']['pr']['status']);
        $this->assertSame('failed', $data['review']['evidence']['ci']['status']);
        $this->assertSame(['ci'], $data['review']['missing']);
        $this->assertSame(['ci'], TaskAutomation::missingEvidence(TaskAutomation::current($task)));
        $this->assertSame('check_evidence', $data['review']['next_step']['action']);
        $this->assertSame([2], $data['review']['next_step']['owner_ids']);
        $this->assertSame('ci', $this->workbench()['items'][0]['failed_evidence']);
        DB::table('project_delivery_evidences')->insert(['kind' => 'ci'] + $evidence);
        $this->assertSame(0, $this->workbench()['total']);
        request()->replace(['task_id' => 1, 'view' => 'review']);
        DB::table('project_tasks')->where('id', 1)->update(['visibility' => 3]);
        RequestContext::save('auth', User::fillInstance(['userid' => 3]));
        $this->denied(fn () => (new TaskAutomationController)->one(), '无任务权限');
    }

    public function test_follow_up_controller_requires_versions_and_cannot_overwrite_a_human_decision_with_a_token(): void
    {
        $task = $this->task();
        $input = ['task_id' => 1, 'revision' => 1, 'change' => $this->followUp()];
        request()->replace($input);
        $this->denied(fn () => (new TaskAutomationController)->followup(), '跟进版本');
        request()->replace($input + ['follow_up_version' => 0]);
        $this->assertSame(1, (new TaskAutomationController)->followup()['data']['version']);
        request()->attributes->set('automation_token', AutomationToken::fillInstance(['id' => 8, 'userid' => 2, 'project_ids' => [1]]));
        $this->denied(fn () => TaskFollowUp::change($task, 2, 1, 1, $this->followUp()), '人工跟进');
        $this->denied(fn () => (new TaskAutomationController)->workbench(), '请指定项目');
        $this->denied(fn () => $this->waits(), '请指定项目');
        $this->assertSame(1, ProjectLifecycleEvent::where('kind', 'followup.set')->count());
    }

    public function test_agent_scope_has_no_human_or_project_write_permissions_in_review(): void
    {
        $task = $this->task();
        request()->attributes->set('automation_token', AutomationToken::fillInstance([
            'id' => 9, 'userid' => 2, 'project_ids' => [1], 'scopes' => [AutomationToken::SCOPE_AGENT_EXECUTION],
        ]));
        $summary = TaskReview::summary($task, TaskAutomation::current($task), 2);
        $this->assertSame([], array_filter($summary['permissions']));
        $this->assertFalse($summary['gates']['acceptance']['can_reject']);
        $this->assertFalse($summary['gates']['acceptance']['can_approve']);
    }

    public function test_replaced_deployment_authorization_does_not_keep_a_previous_failure_in_the_inbox(): void
    {
        $task = $this->task();
        TaskAutomation::plan($task, ['require_deployment' => true, 'reason' => '发布前确认'], 1);
        TaskAutomation::target($task, 2, str_repeat('a', 40), 42);
        // Clear the separate solution handoff so this test isolates deployment evidence.
        TaskDeliveryGate::configure($task, 2, 'solution', 1, $task->fresh()->delivery_gates['solution']['revision']);
        TaskDeliveryGate::decide($task, 1, 'deployment', 2, 'approved', '已核对环境');
        DB::table('project_delivery_evidences')->insert([
            'project_id' => 1, 'task_id' => 1, 'task_revision' => 3, 'head_sha' => str_repeat('a', 40),
            'source' => 'deployer', 'kind' => 'deployment', 'status' => 'failed',
            'details' => json_encode(['gate_revision' => 3]), 'url' => 'https://example.test/deploy/42',
        ]);
        $this->assertSame('deployment', $this->workbench()['items'][0]['failed_evidence']);
        TaskDeliveryGate::configure($task, 2, 'deployment', 1, 3);
        $this->assertSame(0, $this->workbench()['total']);
        TaskDeliveryGate::decide($task, 1, 'deployment', 4, 'approved', '核对新的部署授权');
        $this->assertSame(0, $this->workbench()['total']);
        $this->assertSame('outdated', TaskReview::summary($task->fresh(), TaskAutomation::current($task), 2)['evidence']['deployment']['status']);
    }

    public function test_an_unverified_pull_remains_visible_even_when_a_run_clears_the_general_wait(): void
    {
        $task = $this->task();
        TaskAutomation::target($task, 1, str_repeat('d', 40), 43);
        DB::table('project_evidence_syncs')->where('task_id', 1)->update(['last_error' => 'GitHub 证据核验失败，请检查集成配置并重新同步']);
        DB::table('project_delivery_evidences')->insert([
            'project_id' => 1, 'task_id' => 1, 'task_revision' => 2, 'head_sha' => str_repeat('d', 40),
            'source' => 'github', 'kind' => 'ci', 'status' => 'failed',
            'details' => '{}', 'url' => 'https://github.com/example/test/pull/43',
        ]);
        $item = $this->workbench()['items'][0];
        $this->assertNull($item['failed_evidence']);
        $this->assertStringContainsString('GitHub', $item['waiting_reason']);
        $this->assertSame('sync_github', TaskReview::summary($task->fresh(), TaskAutomation::current($task), 2)['next_step']['action']);
        DB::table('project_delivery_evidences')->where('task_id', 1)->update(['status' => 'passed']);
        $this->assertSame(1, $this->workbench()['total']);
        DB::table('project_evidence_syncs')->where('task_id', 1)->update(['last_error' => null]);
        $this->assertSame(0, $this->workbench()['total']);
    }

    public function test_new_revision_also_invalidates_legacy_gates_on_an_automated_task(): void
    {
        TaskDeliveryGate::configure(ProjectTask::find(1), 2, 'deployment', 1, 0);
        $task = $this->task();
        $this->assertSame(1, $task->delivery_gates['deployment']['revision']);
        TaskAutomation::target($task, 1, str_repeat('c', 40), 14);
        $this->assertSame(2, $task->fresh()->delivery_gates['deployment']['revision']);
        $this->denied(fn () => TaskDeliveryGate::decide($task, 1, 'deployment', 1, 'approved', '旧窗口'), '关卡已更新');
    }

    public function test_a_task_edit_increments_gate_revision_only_once(): void
    {
        $task = $this->task();
        $task->updateTask(['name' => '目标已调整']);
        $this->assertSame(2, TaskAutomation::current($task)->revision);
        $this->assertSame(2, $task->fresh()->delivery_gates['acceptance']['revision']);
    }

    public function test_removed_follow_up_owner_loses_inbox_visibility_and_manager_sees_reassignment(): void
    {
        $task = $this->task();
        TaskFollowUp::change($task, 2, 1, 0, $this->followUp());
        DB::table('project_users')->where('userid', 3)->delete();
        $this->assertSame(0, $this->workbench(3, 'all')['total']);
        $review = TaskReview::summary($task, TaskAutomation::current($task), 2);
        $this->assertTrue($review['follow_up']['needs_reassignment']);
        $this->assertSame(['action' => 'reassign', 'owner_ids' => [2]], $review['next_step']);
    }
}
