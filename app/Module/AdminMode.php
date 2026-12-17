<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class AdminMode
{
    public static function active(User $user): bool
    {
        return $user->hasAdminRole() && (bool) UserDevice::currentSession($user)?->admin_mode;
    }

    /** 个人资料只向旧客户端展示生效中的身份。团队成员列表仍展示授予的角色。 */
    public static function profile(User $user): array
    {
        $data = $user->toArray();
        $eligible = $user->hasAdminRole();
        $current = $user->token === Doo::userToken();
        $device = $current && $eligible ? UserDevice::currentSession($user) : null;
        $data['can_switch_admin'] = $eligible && (!$current || $device !== null);
        $data['admin_mode'] = (bool) $device?->admin_mode;
        if (!$data['admin_mode']) {
            $data['identity'] = array_values(array_diff($user->identity, ['admin']));
        }
        return $data;
    }

    public static function switchMode(User $user, bool $enabled): array
    {
        return DB::transaction(function () use ($user, $enabled) {
            $member = User::whereUserid($user->userid)->lockForUpdate()->first();
            if (!$member?->hasAdminRole() || !($device = UserDevice::currentSession($member, true))) {
                throw new ApiException('权限不足');
            }
            if ((bool) $device->admin_mode !== $enabled) {
                $device->admin_mode = $enabled;
                $device->save();
                Log::info('admin.mode', ['userid' => $member->userid, 'device_id' => $device->id, 'enabled' => $enabled]);
            }
            return ['userid' => $member->userid, 'can_switch_admin' => true, 'admin_mode' => $enabled];
        });
    }

    /** 仅服务端命令可在没有当前操作人的情况下指定已有成员。 */
    public static function grantFromConsole(int $userid): void
    {
        self::changeRole($userid, true, null);
    }

    public static function assign(User $actor, int $userid, bool $grant): void
    {
        if ($actor->userid === $userid) {
            throw new ApiException('不能修改自己的管理员角色');
        }
        self::changeRole($userid, $grant, $actor);
    }

    private static function changeRole(int $userid, bool $grant, ?User $actor): void
    {
        DB::transaction(function () use ($userid, $grant, $actor) {
            // 固定锁顺序并在锁内复核操作者，防止两个管理员同时撤销对方。
            $members = User::whereIn('userid', $actor ? [$actor->userid, $userid] : [$userid])
                ->orderBy('userid')->lockForUpdate()->get()->keyBy('userid');
            if ($actor && !$members->get($actor->userid)?->isAdmin()) {
                throw new ApiException('权限不足');
            }
            $member = $members->get($userid);
            if (!$member) {
                throw new ApiException('成员不存在或已被删除');
            }
            if ($grant && !$member->canBeAdmin()) {
                throw new ApiException('只能将正常在职的正式成员设为管理员');
            }
            if ($grant === in_array('admin', $member->identity, true)) {
                return;
            }
            $roles = array_diff($member->identity, ['admin']);
            if ($grant) {
                $roles[] = 'admin';
            }
            $member->identity = Base::arrayImplode($roles);
            $member->save();
            UserDevice::whereUserid($userid)->where('admin_mode', true)->update(['admin_mode' => false]);
            Log::info('admin.role', [
                'actor' => $actor?->userid ?? 'console', 'userid' => $userid, 'granted' => $grant,
            ]);
        });
    }
}
