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
use App\Module\ProjectAutomation;
use App\Module\TaskAgentExecution;
use App\Module\TaskAutomation;
use App\Module\TaskDeliveryEvidence;
use App\Module\TaskExecutionBudget;
use App\Module\TaskExecutionObservation;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\DB;

class TaskAutomationController extends AbstractController
{
    /** @api {get} api/project/execution/one 获取任务执行、证据与审计记录 */
    public function one()
    {
        User::auth();
        $task = ProjectTask::findForDepartmentView((int) Request::input('task_id'));
        $record = ProjectTaskAutomation::whereTaskId($task->id)->first();
        return Base::retSuccess('success', [
            'automation' => $record,
            'server_time' => now()->toISOString(),
            'budget' => $record ? TaskExecutionBudget::summary($task, $record) : null,
            'runs' => ProjectAgentRun::whereTaskId($task->id)->orderByDesc('id')->limit(20)->get(),
            'evidence' => ProjectDeliveryEvidence::whereTaskId($task->id)->orderByDesc('id')->limit(30)->get(),
            'events' => ProjectLifecycleEvent::whereTaskId($task->id)->orderByDesc('id')->limit(50)->get(),
            'missing' => $record ? TaskAutomation::missingEvidence($record) : [],
            'sync' => \Illuminate\Support\Facades\DB::table('project_evidence_syncs')->where('task_id', $task->id)->first(['next_at', 'attempts', 'last_error']),
        ]);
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
        return Base::retSuccess('保存成功', TaskAutomation::target($task, (int) Request::input('revision'),
            (string) Request::input('head_sha'), (int) Request::input('pull_number')));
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
        \App\Module\ProjectAutomationReconciler::enqueue((int) $task->id);
        return Base::retSuccess('已加入证据核验队列');
    }

    /** @api {get} api/project/execution/workbench 获取需要处理的审核与执行事项 */
    public function workbench()
    {
        $user = User::auth();
        // An AK/SK caller must select a project so the middleware can enforce token scope.
        $projectId = (int) Request::input('project_id');
        $query = ProjectTask::authData()->whereNull('project_tasks.complete_at')->whereNull('project_tasks.archived_at')
            ->whereIn('project_tasks.project_id', Project::query()->whereNull('archived_at')->select('id'));
        if ($projectId) {
            Project::userProject($projectId);
            $query->where('project_tasks.project_id', $projectId);
        }
        $filter = (string) Request::input('filter', 'all');
        if (!in_array($filter, ['auto', 'review', 'running', 'waiting', 'all'], true)) {
            throw new ApiException('参数错误');
        }
        $baseQuery = ProjectTaskAutomation::whereIn('task_id', $query->select('project_tasks.id'));
        // Raw aggregate expressions bypass Laravel's automatic table-prefix handling.
        $latestRunId = DB::connection()->getQueryGrammar()->wrap('latest_run.id');
        $latestRun = DB::table('project_agent_runs as latest_run')
            ->selectRaw("MAX({$latestRunId})")
            ->whereColumn('latest_run.task_id', 'project_task_automations.task_id');
        $applyFilter = function ($builder, string $candidate) use ($user, $latestRun): void {
            if ($candidate === 'review') {
                $builder->whereExists(function ($gate) use ($user) {
                    $gate->select(DB::raw(1))->from('project_task_delivery_gates as indexed_gate')
                        ->whereColumn('indexed_gate.task_id', 'project_task_automations.task_id')
                        ->where('indexed_gate.reviewer_id', $user->userid)
                        ->where('indexed_gate.actionable', true);
                });
                return;
            }
            if ($candidate === 'running') {
                $builder->where('project_task_automations.paused', false)
                    ->whereExists(function ($run) use ($latestRun) {
                        $run->select(DB::raw(1))->from('project_agent_runs as current_run')
                            ->whereColumn('current_run.task_id', 'project_task_automations.task_id')
                            ->whereIn('current_run.status', ['queued', 'running'])
                            ->where('current_run.expires_at', '>', now())
                            ->whereIn('current_run.id', $latestRun);
                    });
                return;
            }
            if ($candidate === 'waiting') {
                $builder->where(function ($waiting) use ($latestRun) {
                    $waiting->whereNotNull('project_task_automations.waiting_reason')
                        ->orWhere('project_task_automations.paused', true)
                        ->orWhereExists(function ($run) use ($latestRun) {
                            $run->select(DB::raw(1))->from('project_agent_runs as current_run')
                                ->whereColumn('current_run.task_id', 'project_task_automations.task_id')
                                ->whereIn('current_run.id', $latestRun)
                                ->where(function ($state) {
                                    $state->whereIn('current_run.status', ['waiting', 'failed', 'expired'])
                                        ->orWhere(function ($expired) {
                                            $expired->whereIn('current_run.status', ['queued', 'running', 'waiting'])
                                                ->where('current_run.expires_at', '<=', now());
                                        });
                                });
                        });
                });
            }
        };
        $activeFilter = $filter;
        if ($activeFilter === 'auto') {
            $activeFilter = collect(['review', 'waiting', 'running'])->first(function (string $candidate) use ($baseQuery, $applyFilter) {
                $candidateQuery = clone $baseQuery;
                $applyFilter($candidateQuery, $candidate);
                return $candidateQuery->exists();
            }) ?: 'all';
        }
        $applyFilter($baseQuery, $activeFilter);
        $page = max(1, (int) Request::input('page', 1));
        $pageSize = 50;
        $total = (int) $baseQuery->count();
        $lastPage = max(1, (int) ceil($total / $pageSize));
        $page = min($page, $lastPage);
        $records = (clone $baseQuery)->orderByDesc('updated_at')->orderByDesc('project_task_automations.id')
            ->forPage($page, $pageSize)->get();
        $ids = $records->pluck('task_id');
        $tasks = ProjectTask::whereIn('id', $ids)->get(['id', 'project_id', 'name', 'delivery_gates', 'flow_item_name', 'flow_item_id'])->keyBy('id');
        $runs = ProjectAgentRun::whereIn('task_id', $ids)->orderByDesc('id')->get()->unique('task_id')->keyBy('task_id');
        $states = \App\Models\ProjectFlowItem::whereIn('id', $tasks->pluck('flow_item_id')->filter())->get()->keyBy('id');
        $needReviews = !in_array($activeFilter, ['running', 'waiting'], true);
        $items = $records->map(function ($record) use ($tasks, $runs, $states, $user, $needReviews) {
            $task = $tasks[$record->task_id];
            $run = $runs[$record->task_id] ?? null;
            $state = $states[$task->flow_item_id]?->workflow_key;
            $reviews = $needReviews ? collect($task->delivery_gates ?: [])->filter(function ($gate, $kind) use ($record, $user, $state) {
                if ($gate['status'] !== 'pending' || (int) $gate['reviewer_id'] !== (int) $user->userid) {
                    return false;
                }
                return $kind === 'solution' || ($kind === 'deployment' && $record->head_sha)
                    || ($kind === 'acceptance' && $state === 'acceptance' && !TaskAutomation::missingEvidence($record));
            })->keys()->all() : [];
            return ['task' => $task, 'automation' => $record, 'run' => $run, 'reviews' => $reviews,
                'expired' => $run && $run->expires_at->isPast() && in_array($run->status, ['queued', 'running', 'waiting'], true)];
        });
        $versions = ProjectAutomation::pendingReviews($user->userid, $projectId);
        return Base::retSuccess('success', ['versions' => $versions, 'items' => $items->values(), 'total' => $total,
            'page' => $page, 'last_page' => $lastPage, 'filter' => $activeFilter]);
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
