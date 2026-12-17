<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Models\UserDevice;
use App\Module\AdminMode;
use App\Module\Doo;
use App\Services\RequestContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class AdminModeTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        RequestContext::begin(request());
        $this->beforeApplicationDestroyed(fn () => RequestContext::clean());
    }

    private function member(array $attributes = []): User
    {
        $member = User::createInstance($attributes + [
            'email' => bin2hex(random_bytes(6)) . '@example.test',
            'nickname' => 'Test member',
            'identity' => '',
            'encrypt' => 'abc123',
            'password' => md5('fixture'),
        ]);
        $member->save();
        return $member->fresh();
    }

    private function authenticate(string $token): User
    {
        RequestContext::begin(request());
        Doo::load($token);
        return User::auth();
    }

    public function test_console_only_grants_an_existing_member_without_changing_credentials(): void
    {
        $member = $this->member(['identity' => ',ldap,']);
        $count = User::count();
        $this->artisan('dootask:ensure-admin')->assertSuccessful();
        $this->artisan('dootask:ensure-admin', ['--email' => 'missing@example.test'])->assertFailed();
        $this->artisan('dootask:ensure-admin', ['--userid' => $member->userid, '--email' => $member->email])->assertFailed();
        $this->assertSame($count, User::count());
        $this->assertFalse($member->fresh()->hasAdminRole());
        $this->artisan('dootask:ensure-admin', ['--userid' => $member->userid])->assertSuccessful();
        $this->artisan('dootask:ensure-admin', ['--email' => $member->email])->assertSuccessful();
        $after = $member->fresh();
        $this->assertSame(['ldap', 'admin'], $after->identity);
        foreach (['email', 'password', 'encrypt', 'changepass', 'email_verity', 'nickname'] as $field) {
            $this->assertSame($member->$field, $after->$field);
        }
        $this->assertFalse($after->isAdmin());
    }

    public function test_ineligible_members_cannot_be_granted_or_reactivated(): void
    {
        foreach ([['bot' => 1], ['identity' => ',temp,'], ['identity' => ',disable,'], ['disable_at' => now()]] as $state) {
            $member = $this->member($state);
            $this->artisan('dootask:ensure-admin', ['--userid' => $member->userid])->assertFailed();
            $this->assertSame($member->identity, $member->fresh()->identity);
            $this->assertFalse($member->fresh()->canBeAdmin());
        }
    }

    public function test_new_sessions_start_in_user_mode_and_cannot_share_or_revive_admin_mode(): void
    {
        $member = $this->member(['identity' => ',admin,']);
        $a = User::generateToken($member->fresh(), true);
        $b = User::generateToken($member->fresh(), true);
        $this->assertNotSame($a, $b);
        $actor = $this->authenticate($a);
        $this->assertFalse($actor->isAdmin());
        AdminMode::switchMode($actor, true);
        $this->assertTrue(User::auth('admin')->isAdmin());
        $this->assertFalse($this->authenticate($b)->isAdmin());
        $this->assertTrue($this->authenticate($a)->isAdmin());
        AdminMode::switchMode(User::auth(), false);
        $this->assertFalse($member->fresh()->isAdmin());
        $this->expectException(ApiException::class);
        User::auth('admin');
    }

    public function test_automated_requests_and_forgotten_devices_do_not_inherit_admin_mode(): void
    {
        $member = $this->member(['identity' => ',admin,']);
        $actor = $this->authenticate(User::generateToken($member, true));
        AdminMode::switchMode($actor, true);
        request()->attributes->set('access_token_user', $actor);
        $this->assertFalse(User::auth()->isAdmin());
        $this->assertNull(UserDevice::currentSession($actor));
        request()->attributes->remove('access_token_user');
        UserDevice::forget();
        $this->assertFalse($actor->isAdmin());
        $this->expectException(ApiException::class);
        AdminMode::switchMode($actor, true);
    }

    public function test_no_device_token_cannot_become_an_admin_session_via_profile_refresh(): void
    {
        $user = $this->member(['identity' => ',admin,']);
        $token = User::generateTokenNoDevice($user, 60);
        $actor = $this->authenticate($token);
        User::generateToken($actor);
        $this->assertNull(UserDevice::currentSession($actor));
        $this->assertFalse(AdminMode::profile($actor)['can_switch_admin']);
        $this->expectException(ApiException::class);
        AdminMode::switchMode($actor, true);
    }

    public function test_expired_device_cannot_reenter_admin_mode(): void
    {
        $actor = $this->authenticate(User::generateToken($this->member(['identity' => ',admin,']), true));
        AdminMode::switchMode($actor, true);
        UserDevice::whereUserid($actor->userid)->update(['expired_at' => now()->subMinute()]);
        $this->assertFalse($actor->isAdmin());
        $this->assertNull(UserDevice::currentSession($actor));
        $this->expectException(ApiException::class);
        AdminMode::switchMode($actor, true);
    }

    public function test_admin_cannot_delete_own_account_before_handover(): void
    {
        $member = $this->member(['identity' => ',admin,']);
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('请先由其他管理员取消该成员的管理员角色');
        $member->deleteUser('test');
    }
}
