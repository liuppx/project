<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Models\AutomationToken;
use App\Models\Project;
use App\Models\ProjectAgentRun;
use App\Models\ProjectDeliveryEvidence;
use App\Models\ProjectLifecycleEvent;
use App\Models\ProjectTask;
use App\Models\ProjectTaskAutomation;
use App\Models\User;
use App\Module\Base;
use App\Module\ProjectAutomationReconciler;
use App\Module\TaskAgentExecution;
use App\Module\TaskAutomation;
use App\Module\TaskExecutionBudget;
use App\Module\TaskExecutionObservation;
use App\Module\TaskFollowUp;
use App\Module\TaskReview;
use App\Module\TaskReviewWorkbench;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\DB;

class TaskAutomationController extends AbstractController
{
    /** @api {get} api/project/execution/one 获取任务执行、证据与审计记录 */
    public function one()
    {
        $user = User::auth();
        // Keep the target, gate versions and evidence in one read snapshot.
        return DB::transaction(function () use ($user) {
            $task = TaskReview::forView((int) Request::input('task_id'));
            $record = ProjectTaskAutomation::whereTaskId($task->id)->first();
            $review = $record ? TaskReview::summary($task, $record, (int) $user->userid) : null;
            $summary = [
                'server_time' => now()->toISOString(), 'review' => $review,
                'budget' => $record ? TaskExecutionBudget::summary($task, $record) : null,
            ];
            if (Request::input('view') === 'review') {
                return Base::retSuccess('success', $summary);
            }
            return Base::retSuccess('success', $summary + [
                'automation' => $record,
                'runs' => ProjectAgentRun::whereTaskId($task->id)->orderByDesc('id')->limit(20)->get(),
                'evidence' => ProjectDeliveryEvidence::whereTaskId($task->id)->orderByDesc('id')->limit(30)->get(),
                'events' => ProjectLifecycleEvent::whereTaskId($task->id)->orderByDesc('id')->limit(50)->get(),
                'missing' => $review['missing'] ?? [],
                'sync' => DB::table('project_evidence_syncs')->where('task_id', $task->id)->first(['next_at', 'attempts', 'last_error']),
            ]);
        });
    }

    /** @api {post} api/project/execution/followup 指派或处理任务跟进 */
    public function followup()
    {
        $user = User::auth();
        $task = ProjectTask::userTask((int) Request::input('task_id'));
        $revision = Request::input('revision');
        $version = Request::input('follow_up_version');
        $change = Request::input('change');
        if (!is_int($revision) || $revision < 1 || !is_int($version) || $version < 0 || !is_array($change)) {
            throw new ApiException('请提供任务版本、跟进版本和跟进内容');
        }
        return Base::retSuccess('保存成功', TaskFollowUp::change($task, (int) $user->userid, $revision, $version, $change));
    }

    /** @api {post} api/project/execution/plan 更新任务自动生成的执行约定 */
    public function plan()
    {
        $task = $this->editableTask();
        $proposal = Request::input('proposal');
        if (!is_array($proposal)) {
            throw new ApiException('执行约定格式无效');
        }
        return Base::retSuccess('保存成功', TaskAutomation::plan($task, $proposal, (int) Request::input('revision')));
    }

    /** @api {post} api/project/execution/target 关联目标提交与 PR */
    public function target()
    {
        $task = $this->editableTask();
        $report = Request::input('reported_run_id');
        if (Request::has('reported_run_id') && (!is_int($report) || $report < 1
            || !is_int(Request::input('pull_number')) || Request::input('pull_number') < 1)) {
            throw new ApiException('请提供有效的运行编号和 PR 编号');
        }
        return Base::retSuccess('保存成功', TaskAutomation::target($task, (int) Request::input('revision'),
            (string) Request::input('head_sha'), (int) Request::input('pull_number'), $report));
    }

    /** @api {post} api/project/execution/transition 按任务版本与证据推进工作状态 */
    public function transition()
    {
        $task = $this->editableTask();
        $event = TaskAutomation::transition($task, (int) Request::input('revision'), (string) Request::input('state'),
            (string) Request::input('reason'), (string) Request::input('event_key'));
        return Base::retSuccess('保存成功', $event);
    }

    /** @api {post} api/project/execution/request 建立受限 Agent 执行请求 */
    public function request()
    {
        $task = $this->editableTask();
        return Base::retSuccess('保存成功', TaskAgentExecution::request($task, (int) Request::input('revision')));
    }

    /** @api {get} api/project/execution/queue 获取项目待领取执行请求 */
    public function queue()
    {
        User::auth();
        $project = Project::userProject((int) Request::input('project_id'));
        $runs = ProjectAgentRun::whereProjectId($project->id)->where('status', 'queued')->where('expires_at', '>', now())
            ->whereIn('task_id', ProjectTask::authData()->select('project_tasks.id'))->orderBy('id')->limit(50)->get();
        return Base::retSuccess('success', $runs);
    }

    /** @api {post} api/project/execution/claim 使用执行身份领取任务 */
    public function claim()
    {
        $task = $this->editableTask();
        $token = request()->attributes->get('automation_token');
        if (!$token instanceof AutomationToken) {
            throw new ApiException('领取执行任务需要使用项目范围的访问令牌');
        }
        $control = Request::input('control', []);
        if (!is_array($control)) {
            throw new ApiException('执行客户端控制能力格式无效');
        }
        return Base::retSuccess('保存成功', TaskAgentExecution::claim($task, (int) Request::input('run_id'), $token,
            (array) Request::input('identity', []), (string) Request::input('claim_id'), $control));
    }

    /** @api {post} api/project/execution/observe 回传有限用量与本机停止观察 */
    public function observe()
    {
        $user = User::auth();
        $task = ProjectTask::userTask((int) Request::input('task_id'), null);
        $token = request()->attributes->get('automation_token');
        if (!$token instanceof AutomationToken
            || ($task->useridInTheProject($user->userid) !== 2 && $task->useridInTheTask($user->userid) !== 2)) {
            throw new ApiException('回传执行观察需要使用原领取令牌及任务操作权限');
        }
        $observation = Request::input('observation');
        if (!is_array($observation)) {
            throw new ApiException('执行观察数据格式无效');
        }
        return Base::retSuccess('保存成功', TaskExecutionObservation::record($task, (int) Request::input('run_id'), $token,
            (string) Request::header('X-YY-Observation-Secret'), $observation));
    }

    /** @api {post} api/project/execution/report 回传执行状态与摘要 */
    public function report()
    {
        $task = $this->editableTask();
        $token = request()->attributes->get('automation_token');
        if (!$token instanceof AutomationToken) {
            throw new ApiException('回传执行结果需要使用项目范围的访问令牌');
        }
        $run = TaskAgentExecution::report($task, (int) Request::input('run_id'), $token, (string) Request::header('X-YY-Run-Secret'),
            (string) Request::input('status'), (string) Request::input('summary'), (string) Request::input('event_key'));
        return Base::retSuccess('保存成功', $run);
    }

    /** @api {post} api/project/execution/pause 暂停或恢复任务自动化 */
    public function pause()
    {
        $task = $this->editableTask();
        $paused = Request::input('paused');
        if (!is_bool($paused) && !in_array($paused, ['true', 'false', '1', '0', 0, 1], true)) {
            throw new ApiException('暂停状态无效');
        }
        TaskAgentExecution::pause($task, (int) Request::input('revision'), filter_var($paused, FILTER_VALIDATE_BOOLEAN), (string) Request::input('reason'));
        return Base::retSuccess('保存成功');
    }

    /** @api {post} api/project/execution/sync 从 GitHub 重新核验交付证据 */
    public function sync()
    {
        $task = $this->editableTask();
        $revision = Request::input('revision');
        if ($revision !== null && (!is_int($revision) || $revision < 1)) {
            throw new ApiException('任务版本已更新，请刷新后重试');
        }
        ProjectAutomationReconciler::enqueue((int) $task->id, $revision, actorId: User::userid());
        return Base::retSuccess('已加入证据核验队列');
    }

    /** @api {get} api/project/execution/workbench 获取需要处理的审核与执行事项 */
    public function workbench()
    {
        $user = User::auth();
        $projectId = (int) Request::input('project_id');
        if (request()->attributes->has('automation_token') && $projectId < 1) {
            throw new ApiException('请指定项目');
        }
        $view = Request::input('view');
        if ($view === 'review_queue') {
            TaskAutomation::requireHuman();
            $current = Request::input('current_task_id');
            $open = Request::input('open', 0);
            if ((!is_int($current) && !is_string($current)) || !preg_match('/^[1-9][0-9]{0,15}$/D', (string) $current)
                || !in_array($open, [0, 1, '0', '1'], true)) {
                throw new ApiException('参数错误');
            }
            return Base::retSuccess('success', DB::transaction(fn () => TaskReviewWorkbench::reviewQueue(
                (int) $user->userid, $projectId, (int) $current, (bool) $open)));
        }
        if ($view === 'daily') {
            return Base::retSuccess('success', DB::transaction(fn () =>
                TaskReviewWorkbench::daily((int) $user->userid, $projectId)));
        }
        if ($view === 'solution_waits') {
            return Base::retSuccess('success', DB::transaction(fn () =>
                TaskReviewWorkbench::solutionWaits((int) $user->userid, $projectId)));
        }
        return Base::retSuccess('success', DB::transaction(fn () => TaskReviewWorkbench::page((int) $user->userid, $projectId,
            (string) Request::input('filter', 'all'), (int) Request::input('page', 1))));
    }

    private function editableTask(): ProjectTask
    {
        $user = User::auth();
        $task = ProjectTask::userTask((int) Request::input('task_id'));
        if ($task->project?->archived_at) {
            throw new ApiException('项目已归档');
        }
        if ($task->useridInTheProject($user->userid) !== 2 && $task->useridInTheTask($user->userid) !== 2) {
            throw new ApiException('仅限项目或任务负责人操作');
        }
        return $task;
    }
}
