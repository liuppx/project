<?php

namespace App\Http\Controllers\Api;

use App\Models\ProjectTask;
use App\Models\User;
use App\Module\Base;
use App\Module\TaskDeliveryGate;
use App\Module\TaskReview;
use Illuminate\Support\Facades\Request;

class TaskDeliveryGateController extends AbstractController
{
    /** @api {get} api/project/gates/lists 获取任务确认关卡 */
    public function lists()
    {
        User::auth();
        $task = TaskReview::forView((int) Request::input('task_id'));
        $gates = $task->delivery_gates ?: [];
        if (isset($gates['solution']) && $gates['solution']['status'] === 'pending'
            && empty($gates['solution']['proposal_snapshot'])) {
            $gates['solution']['blocker'] = 'proposal';
            $gates['solution']['can_approve'] = false;
        }
        return Base::retSuccess('success', $gates ?: (object) []);
    }

    /** @api {get} api/project/gates/history 获取任务确认关卡评审历史 */
    public function history()
    {
        User::auth();
        $task = TaskReview::forView((int) Request::input('task_id'));
        return Base::retSuccess('success', TaskDeliveryGate::history($task));
    }

    /** @api {post} api/project/gates/save 配置或重新发起任务确认关卡 */
    public function save()
    {
        $user = User::auth();
        $task = ProjectTask::userTask((int) Request::input('task_id'));
        $gates = TaskDeliveryGate::configure($task, $user->userid, (string) Request::input('kind'),
            (int) Request::input('reviewer_id'), (int) Request::input('revision'));
        return Base::retSuccess('保存成功', $gates);
    }

    /** @api {post} api/project/gates/decide 记录任务确认关卡结论 */
    public function decide()
    {
        $user = User::auth();
        $task = ProjectTask::userTask((int) Request::input('task_id'));
        $gates = TaskDeliveryGate::decide($task, $user->userid, (string) Request::input('kind'),
            (int) Request::input('revision'), (string) Request::input('status'), (string) Request::input('evidence'));
        return Base::retSuccess('保存成功', $gates);
    }
}
