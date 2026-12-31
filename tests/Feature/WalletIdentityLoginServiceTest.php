<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Http\Controllers\Api\WalletAuthController;
use App\Models\User;
use App\Models\UserWallet;
use App\Module\Base;
use App\Services\Wallet\IdentityCredentialVerifier;
use App\Services\Wallet\IdentityPresentationVerifier;
use App\Services\Wallet\WalletIdentityLoginService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Request;
use RuntimeException;
use Tests\TestCase;

class WalletIdentityFixtureCredentialVerifier extends IdentityCredentialVerifier
{
    public array $claims = [];

    public function verify(string $token, string $expectedDid, string $expectedType): array
    {
        $claim = $this->claims[$token] ?? null;
        if (!is_array($claim) || ($claim['type'] ?? '') !== $expectedType || ($claim['did'] ?? '') !== $expectedDid) {
            throw new RuntimeException('identity_credential_invalid');
        }
        return $claim['claims'];
    }
}

class WalletIdentityFixturePresentationVerifier extends IdentityPresentationVerifier
{
    public function verify(array $presentation, array $options): array
    {
        return $presentation;
    }
}

class WalletIdentityLoginServiceTest extends TestCase
{
    use DatabaseTransactions;

    private const DID = 'did:yeying:wid_1234567890123456789012';
    private const ADDRESS = '0x1234567890abcdef1234567890abcdef12345678';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('cache.default', 'array');
        config()->set('dootask.wallet_chain_id', '1');
        Cache::flush();
        Base::setting('system', ['reg' => 'open', 'all_group_autoin' => 'no']);
    }

    public function test_first_wallet_identity_login_creates_verified_project_account_and_binding(): void
    {
        $service = $this->serviceWithCredentials();

        $wallet = $service->login(
            self::DID,
            self::ADDRESS,
            '1',
            ['wallet', 'email', 'username', 'avatar'],
            ['identity.wallet', 'identity.email', 'identity.username', 'identity.avatar'],
        );

        $user = User::whereUserid($wallet->userid)->firstOrFail();
        $this->assertSame('new-wallet-user@example.test', $user->email);
        $this->assertSame(1, (int)$user->email_verity);
        $this->assertSame('Wallet New User', $user->nickname);
        $this->assertSame('ipfs://bafywalletavatar', $user->getRawOriginal('userimg'));
        $this->assertSame(self::DID, $wallet->wallet_identity_did);
        $this->assertSame(self::ADDRESS, $wallet->address_normalized);
    }

    public function test_repeated_first_login_reuses_the_same_project_account(): void
    {
        $service = $this->serviceWithCredentials();

        $first = $service->login(self::DID, self::ADDRESS, '1', ['wallet', 'email'], ['identity.wallet', 'identity.email']);
        $second = $service->login(self::DID, self::ADDRESS, '1', ['wallet', 'email'], ['identity.wallet', 'identity.email']);

        $this->assertSame($first->userid, $second->userid);
        $this->assertSame(1, UserWallet::where('wallet_identity_did', self::DID)->count());
    }

    public function test_existing_address_binding_is_reused_and_filled_with_did(): void
    {
        $user = $this->existingUser('legacy-wallet@example.test');
        UserWallet::createInstance([
            'userid' => $user->userid,
            'chain' => 'eip155',
            'chain_id' => '1',
            'address' => self::ADDRESS,
            'address_normalized' => self::ADDRESS,
        ])->save();
        $service = $this->serviceWithCredentials('legacy-wallet@example.test');

        $wallet = $service->login(self::DID, self::ADDRESS, '1', ['wallet', 'email'], ['identity.wallet', 'identity.email']);

        $this->assertSame($user->userid, $wallet->userid);
        $this->assertSame(self::DID, $wallet->fresh()->wallet_identity_did);
    }

    public function test_registration_closed_rejects_only_new_wallet_identities(): void
    {
        Base::setting('system', ['reg' => 'close']);
        $service = $this->serviceWithCredentials();

        try {
            $service->login(self::DID, self::ADDRESS, '1', ['wallet', 'email'], ['identity.wallet', 'identity.email']);
            $this->fail('closed registration must reject first-time wallet identity login');
        } catch (ApiException $exception) {
            $this->assertSame('wallet_registration_closed', $exception->getData()['code'] ?? null);
        }

        $this->assertSame(0, UserWallet::where('wallet_identity_did', self::DID)->count());
        $this->assertSame(0, User::whereEmail('new-wallet-user@example.test')->count());
    }

    public function test_verified_email_owned_by_another_project_user_is_not_automatically_linked(): void
    {
        $owner = $this->existingUser('new-wallet-user@example.test');
        $service = $this->serviceWithCredentials();

        try {
            $service->login(self::DID, self::ADDRESS, '1', ['wallet', 'email'], ['identity.wallet', 'identity.email']);
            $this->fail('wallet login must not take over a separately registered Project account');
        } catch (ApiException $exception) {
            $this->assertSame('wallet_email_account_conflict', $exception->getData()['code'] ?? null);
        }

        $this->assertSame(1, User::whereEmail('new-wallet-user@example.test')->count());
        $this->assertSame(0, UserWallet::where('wallet_identity_did', self::DID)->count());
        $this->assertSame(1, (int)$owner->email_verity);
    }

    public function test_wallet_credential_must_match_the_login_address(): void
    {
        $service = $this->serviceWithCredentials('new-wallet-user@example.test', '0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');

        try {
            $service->login(self::DID, self::ADDRESS, '1', ['wallet', 'email'], ['identity.wallet', 'identity.email']);
            $this->fail('mismatched wallet credential must be rejected');
        } catch (ApiException $exception) {
            $this->assertSame('identity_wallet_binding_mismatch', $exception->getData()['code'] ?? null);
        }

        $this->assertSame(0, UserWallet::where('wallet_identity_did', self::DID)->count());
    }

    public function test_identity_login_endpoint_creates_the_account_and_returns_a_project_token(): void
    {
        $this->serviceWithCredentials();
        app()->instance(IdentityPresentationVerifier::class, new WalletIdentityFixturePresentationVerifier());
        $controller = new WalletAuthController();
        Request::replace([]);
        $session = $controller->login__session();
        $presentation = [
            'version' => 1,
            'holder' => self::DID,
            'scopes' => $session['data']['scopes'],
            'walletProof' => ['chainKey' => 'eip155:1', 'address' => self::ADDRESS],
            'credentials' => ['wallet', 'email', 'username', 'avatar'],
        ];

        Request::replace([
            'session_id' => $session['data']['session_id'],
            'presentation' => $presentation,
        ]);
        $result = $controller->login__verify();

        $this->assertSame(1, $result['ret']);
        $this->assertNotEmpty($result['data']['token']);
        $this->assertSame(self::DID, $result['data']['did']);
        $this->assertSame(self::ADDRESS, $result['data']['walletAddress']);
        $this->assertSame(1, UserWallet::where('wallet_identity_did', self::DID)->count());
    }

    private function serviceWithCredentials(
        string $email = 'new-wallet-user@example.test',
        string $walletAddress = self::ADDRESS,
    ): WalletIdentityLoginService {
        $verifier = new WalletIdentityFixtureCredentialVerifier();
        $verifier->claims = [
            'wallet' => [
                'did' => self::DID,
                'type' => 'WalletAccountCredential',
                'claims' => ['vc' => ['credentialSubject' => [
                    'chainKey' => 'eip155:1',
                    'address' => $walletAddress,
                ]]],
            ],
            'email' => [
                'did' => self::DID,
                'type' => 'EmailCredential',
                'claims' => ['vc' => ['credentialSubject' => ['email' => $email]]],
            ],
            'username' => [
                'did' => self::DID,
                'type' => 'UsernameCredential',
                'claims' => ['vc' => ['credentialSubject' => ['username' => 'Wallet New User']]],
            ],
            'avatar' => [
                'did' => self::DID,
                'type' => 'AvatarCredential',
                'claims' => ['vc' => ['credentialSubject' => ['avatarUri' => 'ipfs://bafywalletavatar']]],
            ],
        ];
        app()->instance(IdentityCredentialVerifier::class, $verifier);
        return app(WalletIdentityLoginService::class);
    }

    private function existingUser(string $email): User
    {
        $user = User::createInstance([
            'email' => $email,
            'nickname' => 'Existing wallet user',
            'identity' => '',
            'encrypt' => 'wallet-test-encrypt',
            'password' => md5('fixture'),
            'email_verity' => 1,
        ]);
        $user->save();
        return $user;
    }
}
