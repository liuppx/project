<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Models\ProjectTask;
use App\Models\User;
use App\Module\Base;
use App\Module\TaskAutomation;
use App\Module\TaskProposal;
use App\Module\TaskProposalAlertView;
use App\Module\TaskReview;
use Illuminate\Support\Facades\Request;

class TaskProposalController extends AbstractController
{
    /** @api {post} api/project/gates/submit 提交结构化方案并发起评审 */
    public function submit()
    {
        $user = User::auth();
        $task = ProjectTask::userTask((int) Request::input('task_id'));
        $revision = Request::input('revision');
        $raw = Request::input('document');
        $sha = Request::input('sha256');
        if (!is_int($revision) || $revision < 0 || !is_string($raw) || !is_string($sha)
            || Request::hasAny(['reviewer_id', 'status', 'decided_by', 'evidence'])) {
            throw new ApiException('参数错误');
        }
        return Base::retSuccess('保存成功', TaskProposal::submit($task, $user->userid, $revision, $raw, $sha));
    }

    /** @api {get} api/project/gates/proposal 按任务与方案版本读取评审原文 */
    public function proposal()
    {
        User::auth();
        $task = TaskReview::forView((int) Request::input('task_id'));
        return Base::retSuccess('success', TaskProposal::detail($task, (int) Request::input('proposal_id')));
    }

    /** @api {get} api/project/gates/alerts 读取本人站内方案提醒或打开对应版本 */
    public function alerts()
    {
        $user = User::auth();
        TaskAutomation::requireHuman();
        $ids = Request::input('message_ids');
        $open = Request::input('open', '0');
        if (!is_string($ids) || !preg_match('/^[1-9][0-9]{0,15}(,[1-9][0-9]{0,15}){0,19}$/D', $ids)
            || !in_array($open, ['0', '1'], true) || ($open === '1' && str_contains($ids, ','))) {
            throw new ApiException('参数错误');
        }
        return Base::retSuccess('success', TaskProposalAlertView::cards($user->userid, explode(',', $ids), $open === '1'));
    }
}
