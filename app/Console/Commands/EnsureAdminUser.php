<?php

namespace App\Console\Commands;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Module\AdminMode;
use Illuminate\Console\Command;

class EnsureAdminUser extends Command
{
    protected $signature = 'dootask:ensure-admin {--userid= : 已有成员 ID} {--email= : 已有成员邮箱}';
    protected $description = '查看系统管理员状态，或指定已有正式成员为系统管理员';

    public function handle(): int
    {
        $id = trim((string) $this->option('userid'));
        $email = trim((string) $this->option('email'));
        if ($id === '' && $email === '') {
            $ids = User::where('identity', 'like', '%,admin,%')->get()
                ->filter(fn (User $user) => $user->hasAdminRole())->pluck('userid');
            if ($ids->isEmpty()) {
                $this->warn('尚无可用管理员。请核实成员身份后执行 ./cmd ensure-admin --userid=成员ID');
            } else {
                $this->info('可用管理员成员 ID：' . $ids->implode(', '));
            }
            return self::SUCCESS;
        }
        if ($id !== '' && ($email !== '' || !filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            $this->error('请指定一个有效成员 ID 或邮箱');
            return self::FAILURE;
        }
        $userid = $id !== '' ? (int) $id : User::whereEmail($email)->value('userid');
        if (!$userid) {
            $this->error('成员不存在或已被删除');
            return self::FAILURE;
        }
        try {
            AdminMode::grantFromConsole($userid);
        } catch (ApiException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
        $this->info("成员 ID {$userid} 已具有管理员角色，请登录后在头像菜单切换到管理员模式。");
        return self::SUCCESS;
    }
}
