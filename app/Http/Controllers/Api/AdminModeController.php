<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Module\AdminMode;
use App\Module\Base;

class AdminModeController extends AbstractController
{
    /** @api {post} api/adminmode/switch 切换当前登录会话的管理员模式 */
    public function switch()
    {
        $user = User::auth();
        $mode = request()->input('mode');
        if (!in_array($mode, ['user', 'admin'], true)) {
            return Base::retError('参数错误');
        }
        return Base::retSuccess('切换成功', AdminMode::switchMode($user, $mode === 'admin'));
    }
}
