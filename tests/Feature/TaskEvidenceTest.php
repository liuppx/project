<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Http\Controllers\Api\TaskAutomationController;
use App\Models\ProjectAutomationVersion;
use App\Models\ProjectDeliveryEvidence;
use App\Models\ProjectTask;
use App\Models\ProjectTaskDeliveryGate;
use App\Module\ProjectAutomationReconciler;
use App\Module\TaskAgentExecution;
use App\Module\TaskAutomation;
use App\Module\TaskDeliveryGate;
use App\Module\TaskReview;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\ProjectDeliveryDatabase;
use Tests\TestCase;

class TaskEvidenceTest extends TestCase
{
    use ProjectDeliveryDatabase;

    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private function linked(): ProjectTask
    {
        $version = ProjectAutomationVersion::createInstance([
            'project_id' => 1, 'base_version' => 0, 'created_by' => 1, 'status' => 'applied',
            'configuration' => ['repository' => 'example/project', 'acceptance' => ['核对检查情况']], 'provenance' => [],
        ]);
        $version->save();
        DB::table('projects')->where('id', 1)->update(['automation_config_id' => $version->id]);
        DB::table('project_flow_items')->where('id', 1)->update(['workflow_key' => 'acceptance']);
        $task = ProjectTask::findOrFail(1);
        TaskAutomation::initialize($task);
        TaskAutomation::target($task, 1, self::SHA, 76);
        TaskDeliveryGate::configure($task, 2, 'acceptance', 2, 2);
        config()->set('dootask.project_automation.github_required_checks', '{}');
        return $task->fresh();
    }

    private function review(ProjectTask $task): array
    {
        return TaskReview::summary($task->fresh(), TaskAutomation::current($task), 2);
    }

    private function inbox(string $filter): array
    {
        request()->replace(['filter' => $filter]);
        return (new TaskAutomationController)->workbench()['data'];
    }

    private function fake(?callable $intercept = null): void
    {
        $client = new Factory;
        $client->preventStrayRequests();
        $index = 0;
        $client->fake(function ($request) use (&$index, $intercept) {
            $index++;
            $snapshot = match (basename(parse_url($request->url(), PHP_URL_PATH))) {
                '76' => ['number' => 76, 'state' => 'closed', 'merged' => true, 'base' => ['repo' => ['full_name' => 'example/project']],
                    'head' => ['sha' => self::SHA]],
                'check-runs' => ['total_count' => 1, 'check_runs' => [['head_sha' => self::SHA, 'name' => 'phpunit',
                    'app' => ['slug' => 'github-actions'], 'status' => 'completed', 'conclusion' => 'success']]],
                'status' => ['sha' => self::SHA, 'total_count' => 1, 'state' => 'success', 'statuses' => [['context' => 'lint', 'state' => 'success']]],
            };
            return ($intercept ? $intercept($index, $snapshot) : null) ?? Http::response($snapshot);
        });
        Http::swap($client);
    }

    public function test_only_the_current_generation_and_lease_can_publish_success_or_move_the_target(): void
    {
        $task = $this->linked();
        $this->fake(function ($index, $body) {
            if ($index === 3) {
                ProjectAutomationReconciler::enqueue(1);
            }
            return Http::response(json_decode(str_replace(self::SHA, str_repeat('b', 40), json_encode($body)), true));
        });
        $this->assertFalse(ProjectAutomationReconciler::process(1));
        $this->assertSame('checking', $this->review($task)['evidence']['ci']['status']);
        $this->assertSame(self::SHA, TaskAutomation::current($task)->head_sha);
        $this->assertSame(2, $this->review($task)['revision']);
        $this->fake(function ($index) {
            if ($index === 4) {
                $this->travel(3)->minutes();
            }
        });
        $this->assertFalse(ProjectAutomationReconciler::process(1));
        $this->assertSame(0, ProjectDeliveryEvidence::count());
        $this->fake();
        $this->assertTrue(ProjectAutomationReconciler::process(1));
        $this->assertSame(2, ProjectDeliveryEvidence::count());
        $this->assertSame('scheduled', $this->review($task)['github_sync']['state']);
    }

    public function test_expired_observations_are_not_actionable_even_when_the_worker_stops(): void
    {
        $task = $this->linked();
        $this->fake();
        $this->assertTrue(ProjectAutomationReconciler::process(1));
        $this->assertSame(1, $this->inbox('review')['total']);
        $this->assertSame(0, $this->inbox('waiting')['total']);
        $this->travel(10)->minutes();
        $this->assertTrue(ProjectTaskDeliveryGate::where('kind', 'acceptance')->sole()->actionable);
        $this->assertSame(0, $this->inbox('review')['total']);
        $this->assertSame([], $this->inbox('waiting')['items'][0]['reviews']);
        $review = $this->review($task);
        $this->assertSame('overdue', $review['github_sync']['state']);
        $this->assertSame('unverified', $review['evidence']['ci']['status']);
        $this->assertNull($review['evidence']['ci']['facts']);
        $this->assertFalse($review['gates']['acceptance']['can_approve']);
        $this->assertTrue(ProjectAutomationReconciler::process(1));
        $this->assertSame(1, $this->inbox('review')['total']);
        $this->assertSame(0, $this->inbox('waiting')['total']);
    }

    public function test_required_names_are_exact_and_success_is_not_inferred_from_the_combined_state(): void
    {
        $task = $this->linked();
        $this->fake();
        config()->set('dootask.project_automation.github_required_checks', '{"example/project":["check:another-app:phpunit","status:lint"]}');
        $this->assertTrue(ProjectAutomationReconciler::process(1));
        $ci = $this->review($task)['evidence']['ci'];
        $this->assertSame('pending', $ci['status']);
        $this->assertSame(1, $ci['facts']['missing_count']);
        $this->assertSame(['check:another-app:phpunit'], $ci['facts']['missing_checks']);
        $this->assertSame('https://github.com/example/project/pull/76/checks', $ci['url']);
        $this->assertSame(2, $ci['facts']['required_count']);
        $this->assertSame(2, $ci['facts']['passed']);
        $this->assertSame('check_evidence', $this->review($task)['next_step']['action']);
        $this->assertSame(1, $this->inbox('waiting')['total']);
        $waiting = $this->inbox('waiting')['items'][0];
        $this->assertNull($waiting['failed_evidence']);
        $this->assertSame(1, $waiting['missing_check_count']);
        config()->set('dootask.project_automation.github_required_checks', '{"example/project":["check:github-actions:phpunit","status:lint"]}');
        ProjectAutomationReconciler::enqueue(1);
        $this->assertSame(0, $this->inbox('waiting')['total']);
        $this->assertTrue(ProjectAutomationReconciler::process(1));
        $this->assertSame([], $this->review($task)['missing']);
        $this->assertSame(0, $this->inbox('waiting')['total']);
        $this->fake(function ($index, $body) {
            if ($index === 3) {
                $body['statuses'][0]['state'] = 'error';
                return Http::response($body);
            }
        });
        ProjectAutomationReconciler::enqueue(1);
        $this->assertTrue(ProjectAutomationReconciler::process(1));
        $this->assertSame('failed', $this->review($task)['evidence']['ci']['status']);
        $this->assertSame('ci', $this->inbox('waiting')['items'][0]['failed_evidence']);
    }

    public function test_legacy_success_does_not_grant_approval_until_the_first_current_observation(): void
    {
        $task = $this->linked();
        $this->fake();
        $this->assertTrue(ProjectAutomationReconciler::process(1));
        DB::table('project_evidence_syncs')->where('task_id', 1)->update(['last_attempt_at' => null]);
        $this->assertSame(0, $this->inbox('review')['total']);
        $this->assertSame('checking', $this->review($task)['evidence']['ci']['status']);
        $this->assertFalse($this->review($task)['gates']['acceptance']['can_approve']);
        try {
            TaskDeliveryGate::decide($task, 2, 'acceptance', $task->delivery_gates['acceptance']['revision'], 'approved', '核对升级前的结果');
            $this->fail('Old checks cannot approve the gate');
        } catch (ApiException $e) {
            $this->assertStringContainsString('可信证据', $e->getMessage());
        }
        ProjectAutomationReconciler::enqueue(1);
        $this->assertTrue(ProjectAutomationReconciler::process(1));
        $this->assertSame(1, $this->inbox('review')['total']);
        $this->assertTrue($this->review($task)['gates']['acceptance']['can_approve']);
    }

    public function test_incomplete_changed_or_misconfigured_github_reads_cannot_reuse_old_results(): void
    {
        $task = $this->linked();
        $this->fake();
        $this->assertTrue(ProjectAutomationReconciler::process(1));
        foreach ([
            [1, ['merged' => 'false'], 'incomplete'],
            [2, ['total_count' => 2], 'incomplete'],
            [2, ['check_runs' => [['head_sha' => str_repeat('b', 40)]]], 'incomplete'],
            [3, ['sha' => str_repeat('b', 40)], 'incomplete'],
            [4, ['head' => ['sha' => str_repeat('c', 40)]], 'changed'],
        ] as [$step, $change, $reason]) {
            $this->fake(fn ($index, $body) => $index === $step ? Http::response($change + $body) : null);
            ProjectAutomationReconciler::enqueue(1);
            $this->assertFalse(ProjectAutomationReconciler::process(1));
            $review = $this->review($task);
            $this->assertSame($reason, $review['github_sync']['failure_code']);
            $this->assertSame('unverified', $review['evidence']['pr']['status']);
            $this->assertSame(['pr', 'ci'], $review['missing']);
            $this->assertSame(0, $this->inbox('review')['total']);
            $this->assertSame(2, ProjectDeliveryEvidence::count());
        }
        config()->set('dootask.project_automation.github_required_checks', '{"example/project":"lint"}');
        ProjectAutomationReconciler::enqueue(1);
        $this->assertFalse(ProjectAutomationReconciler::process(1));
        $this->assertSame('configuration', $this->review($task)['github_sync']['failure_code']);
    }

    public function test_retry_exhaustion_manual_recovery_and_new_revision_preserve_user_context(): void
    {
        $this->freezeTime();
        $task = $this->linked();
        DB::table('project_task_automations')->where('task_id', 1)->update(['waiting_source' => 'transition',
            'waiting_reason' => '等待负责人答复', 'next_review_at' => now()->addDay()]);
        $this->fake(fn () => Http::response('private response', 403, ['X-RateLimit-Remaining' => '0']));
        foreach ([2, 4, 8, 16, 32, null] as $attempt => $minutes) {
            $this->assertFalse(ProjectAutomationReconciler::process(1));
            $review = $this->review($task);
            $sync = $review['github_sync'];
            $this->assertSame($attempt + 1, $sync['attempts']);
            $this->assertSame('rate_limit', $sync['failure_code']);
            $this->assertSame('等待负责人答复', $review['waiting_reason']);
            $this->assertStringNotContainsString('private response', json_encode($review));
            $this->assertArrayNotHasKey('lease_token', $sync);
            if ($minutes) {
                $this->assertSame('retrying', $sync['state']);
                $this->assertSame(now()->addMinutes($minutes)->startOfSecond()->toISOString(), $sync['next_at']);
                $this->travel($minutes)->minutes();
            }
        }
        $this->assertSame('exhausted', $sync['state']);
        $this->assertNull($sync['next_at']);
        $this->assertTrue($review['permissions']['sync_github']);
        $this->assertFalse(TaskReview::summary($task, TaskAutomation::current($task), 3)['permissions']['sync_github']);
        request()->replace(['task_id' => 1, 'revision' => 2]);
        $this->assertSame(1, (new TaskAutomationController)->sync()['ret']);
        $review = $this->review($task);
        $this->assertSame('queued', $review['github_sync']['state']);
        $this->assertSame('unverified', $review['evidence']['ci']['status']);
        $this->fake();
        $this->assertTrue(ProjectAutomationReconciler::process(1));
        $this->assertSame('等待负责人答复', $this->review($task)['waiting_reason']);
        $this->assertSame([], $this->review($task)['missing']);
        TaskAgentExecution::pause($task, 2, true, '暂停核验');
        $this->assertFalse($this->review($task)['permissions']['sync_github']);
        $this->assertSame(0, DB::table('project_evidence_syncs')->count());
        TaskAgentExecution::pause($task, 3, false, '恢复核验');
        $this->assertSame('queued', $this->review($task)['github_sync']['state']);
        $this->assertNull($this->review($task)['github_sync']['last_attempt_at']);
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('任务版本已更新');
        (new TaskAutomationController)->sync();
    }
}
