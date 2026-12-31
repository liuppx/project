<?php

namespace App\Services\Wallet;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Models\UserWallet;
use App\Module\Base;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Maps a verified Wallet Identity to one Project account.
 *
 * Wallet plugin login and Passport login use this service so first login,
 * legacy address migration, credential synchronization, and conflict rules
 * have one implementation.
 */
class WalletIdentityLoginService
{
    private const CREDENTIAL_SCOPES = [
        'identity.wallet' => 'WalletAccountCredential',
        'identity.email' => 'EmailCredential',
        'identity.username' => 'UsernameCredential',
        'identity.avatar' => 'AvatarCredential',
    ];

    /**
     * @param array<int, string|array<string, mixed>> $credentials
     * @param array<int, string> $requiredScopes
     * @param array<string, mixed> $walletProof
     */
    public function login(
        string $did,
        string $address,
        string $chainId,
        array $credentials,
        array $requiredScopes = [],
        array $walletProof = [],
    ): UserWallet {
        $did = trim($did);
        $address = strtolower(trim($address));
        $chainId = trim($chainId);
        if (!preg_match('/^did:yeying:wid_[A-Za-z0-9_-]{22,}$/', $did)) {
            throw $this->error('钱包身份服务返回异常', 'wallet_identity_missing');
        }
        if (!$this->validAddress($address)) {
            throw $this->error('钱包身份未返回有效地址证明', 'identity_wallet_proof_missing');
        }

        $claims = $this->verifyCredentials($did, $credentials, $requiredScopes);
        $walletClaim = data_get($claims, 'WalletAccountCredential.vc.credentialSubject');
        if (is_array($walletClaim)) {
            $claimAddress = strtolower(trim((string)($walletClaim['address'] ?? '')));
            $claimChain = trim((string)($walletClaim['chainKey'] ?? ''));
            if ($claimAddress !== $address || $claimChain !== 'eip155:' . $chainId) {
                throw $this->error('钱包身份与当前钱包地址不匹配', 'identity_wallet_binding_mismatch');
            }
        }
        if ($walletProof !== []) {
            $proofAddress = strtolower(trim((string)($walletProof['address'] ?? '')));
            $proofChain = trim((string)($walletProof['chainKey'] ?? ''));
            if ($proofAddress !== $address || $proofChain !== 'eip155:' . $chainId) {
                throw $this->error('钱包身份授权地址不匹配', 'identity_wallet_mismatch');
            }
        }

        $email = strtolower(trim((string)data_get($claims, 'EmailCredential.vc.credentialSubject.email', '')));
        $lockKeys = [
            'wallet-identity-login:address:' . hash('sha256', 'eip155:' . $chainId . ':' . $address),
            'wallet-identity-login:did:' . hash('sha256', $did),
        ];
        if ($email !== '') {
            $lockKeys[] = 'wallet-identity-login:email:' . hash('sha256', $email);
        }
        sort($lockKeys);

        $runWithLocks = function (int $index) use (&$runWithLocks, $lockKeys, $did, $address, $chainId, $claims, $email): UserWallet {
            if ($index >= count($lockKeys)) {
                return DB::transaction(
                    fn () => $this->resolveAccount($did, $address, $chainId, $claims, $email),
                    3,
                );
            }
            return Cache::lock($lockKeys[$index], 20)->block(8, fn () => $runWithLocks($index + 1));
        };

        try {
            return $runWithLocks(0);
        } catch (LockTimeoutException) {
            throw $this->error('钱包登录正在处理中，请稍后重试', 'wallet_identity_login_busy');
        }
    }

    /** @param array<string, array<string, mixed>> $claims */
    private function resolveAccount(string $did, string $address, string $chainId, array $claims, string $email): UserWallet
    {
        $identityWallet = UserWallet::where('wallet_identity_did', $did)->lockForUpdate()->first();
        $addressWallet = UserWallet::where('chain', 'eip155')
            ->where('chain_id', $chainId)
            ->where('address_normalized', $address)
            ->lockForUpdate()
            ->first();

        if ($identityWallet && $addressWallet && $identityWallet->getKey() !== $addressWallet->getKey()) {
            throw $this->error('钱包身份已绑定其他身份，无法自动切换', 'wallet_identity_binding_conflict');
        }
        if ($identityWallet && $this->walletAddress($identityWallet) !== $address) {
            throw $this->error('钱包身份与当前钱包地址不匹配', 'identity_wallet_binding_mismatch');
        }
        if ($addressWallet && !empty($addressWallet->wallet_identity_did) && $addressWallet->wallet_identity_did !== $did) {
            throw $this->error('钱包身份已绑定其他身份，无法自动切换', 'wallet_identity_binding_conflict');
        }

        $wallet = $identityWallet ?: $addressWallet;
        $created = false;
        if (!$wallet) {
            if (!isset($claims['WalletAccountCredential'])) {
                throw $this->error('钱包身份缺少有效的钱包账号凭证', 'identity_credential_required');
            }
            if (!$this->validEmail($email)) {
                throw $this->error('请先在夜莺钱包中完成邮箱验证', 'wallet_email_required');
            }
            if (User::whereEmail($email)->exists()) {
                throw $this->error('该邮箱已用于其他 Project 账号，请登录原账号后绑定夜莺钱包', 'wallet_email_account_conflict');
            }
            $this->assertRegistrationAllowed();

            $placeholder = 'wallet-' . substr(hash('sha256', $address . ':' . $chainId), 0, 24) . '@wallet.yeying.local';
            $user = User::whereEmail($placeholder)->lockForUpdate()->first();
            if (!$user) {
                $user = User::reg($placeholder, Str::random(32), ['nickname' => '夜莺用户']);
                $user->email_verity = 0;
                $user->save();
            }
            $wallet = UserWallet::createInstance([
                'userid' => $user->userid,
                'chain' => 'eip155',
                'chain_id' => $chainId,
                'address' => $address,
                'address_normalized' => $address,
                'wallet_identity_did' => $did,
                'last_login_at' => Carbon::now(),
            ]);
            $wallet->save();
            $created = true;
        } elseif (empty($wallet->wallet_identity_did)) {
            $wallet->wallet_identity_did = $did;
            $wallet->save();
        }

        $user = User::whereUserid($wallet->userid)->lockForUpdate()->first();
        if (!$user || $user->disable_at) {
            throw $this->error('钱包绑定的账号不可用', 'wallet_user_disabled');
        }
        $this->applyClaims($user, $claims, $email, $created);
        if (!$this->verifiedEmail($user)) {
            throw $this->error('请先在夜莺钱包中完成邮箱验证', 'wallet_email_required');
        }

        $now = Carbon::now();
        $wallet->last_login_at = $now;
        $wallet->save();
        $user->updateInstance([
            'login_num' => $user->login_num + 1,
            'last_ip' => Base::getIp(),
            'last_at' => $now,
            'line_ip' => Base::getIp(),
            'line_at' => $now,
        ]);
        $user->save();

        Log::info('wallet identity login completed', [
            'event' => 'wallet_identity_login_completed',
            'identity_hash' => substr(hash('sha256', $did), 0, 16),
            'wallet_suffix' => substr($address, -8),
            'created_user' => $created,
            'binding' => $identityWallet ? 'did' : ($addressWallet ? 'address' : 'new'),
        ]);
        return $wallet;
    }

    /** @param array<int, string|array<string, mixed>> $credentials */
    private function verifyCredentials(string $did, array $credentials, array $requiredScopes): array
    {
        $tokens = [];
        foreach ($credentials as $credential) {
            if (is_string($credential)) {
                $tokens[] = ['type' => '', 'token' => $credential];
            } elseif (is_array($credential) && is_string($credential['credential'] ?? null)) {
                $tokens[] = [
                    'type' => trim((string)($credential['type'] ?? '')),
                    'token' => $credential['credential'],
                ];
            }
        }
        $requiredTypes = [];
        foreach (self::CREDENTIAL_SCOPES as $scope => $type) {
            if (in_array($scope, $requiredScopes, true)) {
                $requiredTypes[] = $type;
            }
        }
        $types = array_values(array_unique(array_merge(array_values(self::CREDENTIAL_SCOPES), $requiredTypes)));
        $verified = [];
        foreach ($types as $type) {
            foreach ($tokens as $token) {
                if ($token['type'] !== '' && $token['type'] !== $type) {
                    continue;
                }
                try {
                    $verified[$type] = app(IdentityCredentialVerifier::class)->verify($token['token'], $did, $type);
                    break;
                } catch (Throwable) {
                    // A presentation can contain several versions of one credential.
                }
            }
            if (in_array($type, $requiredTypes, true) && !isset($verified[$type])) {
                throw $this->error('钱包身份缺少有效的已验证资料', 'identity_credential_required');
            }
        }
        return $verified;
    }

    /** @param array<string, array<string, mixed>> $claims */
    private function applyClaims(User $user, array $claims, string $email, bool $created): void
    {
        if (isset($claims['EmailCredential'])) {
            if (!$this->validEmail($email)) {
                throw $this->error('请先在夜莺钱包中完成邮箱验证', 'wallet_email_required');
            }
            $current = strtolower(trim((string)$user->email));
            if ($current === '' || str_ends_with($current, '@wallet.yeying.local') || $current === $email) {
                if (($created || str_ends_with($current, '@wallet.yeying.local'))
                    && User::where('userid', '<>', $user->userid)->whereEmail($email)->exists()) {
                    throw $this->error('该邮箱已用于其他 Project 账号，请登录原账号后绑定夜莺钱包', 'wallet_email_account_conflict');
                }
                $user->email = $email;
                $user->email_verity = 1;
                $user->save();
            }
        }

        $username = trim((string)data_get($claims, 'UsernameCredential.vc.credentialSubject.username', ''));
        if (mb_strlen($username) >= 2 && mb_strlen($username) <= 20 && $user->nickname !== $username) {
            $user->nickname = $username;
            $user->az = Base::getFirstCharter($username);
            $user->pinyin = Base::cn2pinyin($username);
            $user->save();
        }

        $avatarUri = trim((string)data_get($claims, 'AvatarCredential.vc.credentialSubject.avatarUri', ''));
        $avatar = $this->normalizeAvatarUri($avatarUri);
        $currentAvatar = trim((string)$user->getRawOriginal('userimg'));
        if ($avatar !== '' && ($currentAvatar === '' || str_contains($currentAvatar, 'avatar/'))) {
            $user->userimg = $avatar;
            $user->save();
        }
    }

    private function assertRegistrationAllowed(): void
    {
        $registration = (string)(Base::setting('system')['reg'] ?? 'open');
        if ($registration === 'close') {
            throw $this->error('当前未开放注册，请先使用已有账号登录或联系管理员', 'wallet_registration_closed');
        }
        if ($registration === 'invite') {
            throw $this->error('当前注册需要邀请码，请先完成邀请码注册后再绑定夜莺钱包', 'wallet_registration_invite_required');
        }
    }

    private function walletAddress(UserWallet $wallet): string
    {
        return strtolower(trim((string)($wallet->address_normalized ?: $wallet->address)));
    }

    private function validAddress(string $address): bool
    {
        return preg_match('/^0x[a-f0-9]{40}$/', $address) === 1;
    }

    private function validEmail(string $email): bool
    {
        return Base::isEmail($email) && !str_ends_with($email, '@wallet.yeying.local');
    }

    private function verifiedEmail(User $user): bool
    {
        $email = strtolower(trim((string)$user->email));
        return $this->validEmail($email) && intval($user->email_verity) === 1;
    }

    private function normalizeAvatarUri(string $avatarUri): string
    {
        if ($avatarUri === '' || strlen($avatarUri) > 2048) {
            return '';
        }
        if (str_starts_with($avatarUri, 'ipfs://')) {
            return $avatarUri;
        }
        $parts = parse_url($avatarUri);
        if (!is_array($parts) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true) || empty($parts['host'])) {
            return '';
        }
        return Base::unFillUrl($avatarUri);
    }

    private function error(string $message, string $code): ApiException
    {
        return new ApiException($message, ['code' => $code], 0, false);
    }
}
