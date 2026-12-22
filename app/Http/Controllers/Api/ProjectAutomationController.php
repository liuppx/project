<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Models\Project;
use App\Models\ProjectAutomationAIFailure;
use App\Models\ProjectAutomationVersion;
use App\Models\ProjectColumn;
use App\Models\ProjectFlowItem;
use App\Models\ProjectTask;
use App\Models\User;
use App\Module\Base;
use App\Module\ProjectAutomation;
use App\Module\TaskAutomation;
use Illuminate\Support\Facades\Request;

class ProjectAutomationController extends AbstractController
{
    /** @api {post} api/project/automation/create 根据目标自动创建项目 */
    public function create()
    {
        $user = User::auth();
        if (!Project::userCanCreate($user->userid)) {
            throw new ApiException('当前仅指定人员可以创建项目');
        }
        $input = Request::input('configuration');
        $generated = is_array($input)
            ? ['configuration' => $input, 'provenance' => ProjectAutomation::externalProvenance((array) Request::input('provenance', []))]
            : ProjectAutomation::generate(
                (string) Request::input('goal'),
                (string) Request::input('repository', ''),
                createdBy: (int) $user->userid,
                operation: 'create',
            );
        $project = ProjectAutomation::initialize($generated['configuration'], $generated['provenance'], $user->userid);
        $project->pushMsg('update', $project->toArray());
        return Base::retSuccess('添加成功', $project);
    }

    /** @api {get} api/project/automation/one 获取项目配置版本与迁移依据 */
    public function one()
    {
        $user = User::auth();
        $project = Project::findForDepartmentView((int) Request::input('project_id'), true);
        $versions = ProjectAutomation::versionHistory($project->id, $user->userid);
        $states = ProjectFlowItem::whereProjectId($project->id)->get(['id', 'name', 'status', 'workflow_key', 'gate_role']);
        $counts = ProjectTask::withTrashed()->whereProjectId($project->id)->selectRaw('column_id, count(*) as task_count')
            ->groupBy('column_id')->pluck('task_count', 'column_id');
        $columns = ProjectColumn::whereProjectId($project->id)->orderBy('sort')->orderBy('id')->get(['id', 'name', 'sort']);
        foreach ($columns as $column) {
            $column->task_count = (int) ($counts[$column->id] ?? 0);
        }
        $suggested = [];
        foreach ($states as $state) {
            $suggested[$state->id] = $state->workflow_key ?: match ($state->status) {
                'start' => 'triage', 'test' => 'acceptance',
                'end' => $state->gate_role === 'cancelled' || $state->name === '已取消' ? 'cancelled' : 'completed',
                default => match ($state->gate_role) { 'review' => 'review', 'blocked' => 'blocked', default => 'running' },
            };
        }
        return Base::retSuccess('success', [
            'suggested_mapping' => (object) $suggested,
            'active_version' => (int) $project->automation_config_id,
            'active_configuration' => $project->automation_config_id ? ProjectAutomationVersion::whereProjectId($project->id)->find($project->automation_config_id) : null,
            'versions' => $versions,
            'states' => $states,
            'columns' => $columns,
            'platform' => ['production_requires_human' => true, 'policy_version' => '1'],
        ]);
    }

    /** @api {get} api/project/automation/failures 获取受权限保护的 AI 配置生成失败记录 */
    public function failures()
    {
        $user = User::auth();
        $projectId = max(0, (int) Request::input('project_id', 0));
        $query = ProjectAutomationAIFailure::query();
        if ($projectId > 0) {
            // Only project owners and deputies may inspect model failure metadata.
            Project::userProject($projectId, true, true);
            $query->where('project_id', $projectId);
        } else {
            // Failed project creation has no project id yet, so it remains private to its initiator.
            $query->whereNull('project_id')->where('created_by', $user->userid)->where('operation', 'create');
        }

        $beforeId = max(0, (int) Request::input('before_id', 0));
        if ($beforeId > 0) {
            $query->where('id', '<', $beforeId);
        }
        $records = $query->orderByDesc('id')->limit(21)->get([
            'id', 'project_id', 'operation', 'attempt', 'failure_stage', 'failure_code',
            'request_id', 'model_provider', 'model', 'response_model', 'response_id',
            'response_trace_id', 'http_status', 'response_usage', 'usage_source', 'created_at',
        ]);
        $hasMore = $records->count() > 20;
        $items = $records->take(20)->map(fn (ProjectAutomationAIFailure $failure) => [
            'id' => (int) $failure->id,
            'operation' => $failure->operation,
            'attempt' => (int) $failure->attempt,
            'failure_stage' => $failure->failure_stage,
            'failure_code' => $failure->failure_code,
            'request_id' => $failure->request_id,
            'model_provider' => $failure->model_provider,
            'model' => $failure->model,
            'response_model' => $failure->response_model,
            'response_id' => $failure->response_id,
            'response_trace_id' => $failure->response_trace_id,
            'http_status' => $failure->http_status ? (int) $failure->http_status : null,
            'response_usage' => $failure->response_usage,
            'usage_source' => $failure->usage_source,
            'created_at' => $failure->created_at,
        ])->values();
        return Base::retSuccess('success', [
            'items' => $items,
            'next_before_id' => $hasMore && $items->isNotEmpty() ? (int) $items->last()['id'] : null,
            'retention_days' => 90,
        ]);
    }

    /** @api {post} api/project/automation/propose 生成项目配置变更 */
    public function propose()
    {
        $user = User::auth();
        $project = Project::userProject((int) Request::input('project_id'), true, true);
        $input = Request::input('configuration');
        $generated = is_array($input)
            ? ['configuration' => $input, 'provenance' => ProjectAutomation::externalProvenance((array) Request::input('provenance', []))]
            : ProjectAutomation::generate(
                (string) Request::input('goal'),
                (string) Request::input('repository', ''),
                createdBy: (int) $user->userid,
                projectId: (int) $project->id,
                operation: 'propose',
            );
        $version = ProjectAutomation::propose($project, $generated['configuration'], $generated['provenance'], $user->userid, (int) Request::input('base_version'));
        if ($version->status === 'applied') {
            $project->fresh()->pushMsg('update', $project->fresh()->toArray());
            $project->pushMsg('sort');
        }
        return Base::retSuccess('保存成功', $version);
    }

    /** @api {post} api/project/automation/decide 审核项目配置变更及存量状态映射 */
    public function decide()
    {
        $user = User::auth();
        TaskAutomation::requireHuman();
        $project = Project::userProject((int) Request::input('project_id'), true, true);
        $decision = Request::input('decision');
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            throw new ApiException('请选择通过或退回');
        }
        $version = ProjectAutomation::decide($project, (int) Request::input('version_id'), $user->userid,
            $decision === 'approved', (string) Request::input('reason'), (array) Request::input('mapping', []),
            (array) Request::input('column_mapping', []));
        $project->fresh()->pushMsg('update', $project->fresh()->toArray());
        if ($version->status === 'applied') {
            $project->pushMsg('sort');
        }
        return Base::retSuccess('保存成功', $version);
    }
}
