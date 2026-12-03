<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\ProjectFlowItem;
use App\Models\ProjectTask;

class ProjectWorkflow
{
    public static function defaults(string $preset = 'delivery'): array
    {
        $nodes = [
            [-10, '待处理', 'start', [-11, -14]],
            [-11, '进行中', 'progress', [-12, -15, -14]],
            [-12, '待验收', 'test', [-11, -13, -15, -14]],
            [-13, '已完成', 'end', [-10, -11]],
            [-14, '已取消', 'end', [-10]],
            [-15, '阻塞', 'progress', [-10, -11, -12, -14]],
        ];
        if ($preset === 'review') {
            $nodes[0][3] = [-16, -14];
            $nodes[] = [-16, '待方案评审', 'progress', [-11, -15, -14]];
        }
        return array_map(fn ($node, $sort) => [
            'id' => $node[0],
            'name' => $node[1],
            'status' => $node[2],
            'turns' => $node[3],
            'color' => $node[0] === -14 ? '#999999' : '',
            'userids' => [],
            'usertype' => 'add',
            'userlimit' => 0,
            'columnid' => 0,
            'sort' => $sort,
            'gate_role' => [-14 => 'cancelled', -15 => 'blocked', -16 => 'review'][$node[0]] ?? '',
        ], $nodes, array_keys($nodes));
    }

    public static function assertTransition(ProjectTask $task, ProjectFlowItem $target, int $userid): void
    {
        if ((int) $target->project_id !== (int) $task->project_id) {
            throw new ApiException('任务状态不存在');
        }
        TaskDeliveryGate::assertReady($task, $target);
        $current = ProjectFlowItem::whereProjectId($task->project_id)->find($task->flow_item_id);
        if (!$current) {
            return;
        }
        if (!in_array($target->id, $current->turns)) {
            throw new ApiException("当前状态[{$current->name}]不可流转到[{$target->name}]");
        }
        if ($current->userlimit && $task->useridInTheProject($userid) !== 2 && !in_array($userid, $current->userids)) {
            throw new ApiException("当前状态[{$current->name}]仅限状态负责人或项目负责人修改");
        }
    }
}
