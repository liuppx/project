<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Models\UserWallet;
use App\Module\Base;
use App\Module\Doo;
use App\Services\Wallet\IdentityCredentialVerifier;
use App\Services\Wallet\IdentityPresentationVerifier;
use App\Services\Wallet\WalletIdentityLoginService;
use Carbon\Carbon;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Request;
use Throwable;

class WalletAuthController extends AbstractController
{
    private const IDENTITY_LOGIN_TTL = 300;

    public function info()
    {
        $user = User::auth();
        $wallet = UserWallet::whereUserid($user->userid)
            ->orderByDesc('id')
            ->first(['address', 'chain', 'chain_id']);
        return Base::retSuccess('success', $wallet ?: json_decode('{}'));
    }

    public function login__session()
    {
        $address = $this->normalizeAddress(Request::input('address'), true);
        $chainId = trim((string)config('dootask.wallet_chain_id', '1'));
        $this->validateChain($chainId);
        $sessionId = (string)Str::uuid();
        $scopes = $this->projectIdentityScopes($this->identityScopes(Request::input('identity_scopes', [
            'identity.basic',
            'identity.username',
            'identity.wallet',
            'identity.email',
            'identity.avatar',
        ])));
        $nonce = $this->base64UrlEncode(random_bytes(32));
        $audience = $this->projectOrigin();
        Cache::put($this->identityLoginKey($sessionId), [
            'address' => $address,
            'chain_id' => $chainId,
            'audience' => $audience,
            'nonce' => $nonce,
            'scopes' => $scopes,
        ], self::IDENTITY_LOGIN_TTL);
        return Base::retSuccess('success', [
            'session_id' => $sessionId,
            'request_id' => $sessionId,
            'audience' => $audience,
            'nonce' => $nonce,
            'scopes' => $scopes,
            'issuerEndpoint' => $this->nodeBaseUrl(),
            'expires_at' => Carbon::now()->addSeconds(self::IDENTITY_LOGIN_TTL)->toIso8601String(),
        ]);
    }

    public function login__verify()
    {
        $sessionId = trim((string)Request::input('session_id'));
        $address = $this->normalizeAddress(Request::input('address'), true);
        $session = $sessionId ? Cache::pull($this->identityLoginKey($sessionId)) : null;
        if (!is_array($session) || (($session['address'] ?? '') !== '' && ($session['address'] ?? '') !== $address)) {
            return $this->sdkError('钱包身份登录会话已过期或无效', 'wallet_identity_session_invalid');
        }
        $presentation = Request::input('presentation', Request::input('identity_presentation'));
        if (!is_array($presentation)) {
            return $this->sdkError('缺少钱包身份授权证明', 'identity_presentation_required');
        }
        $verifier = app(IdentityPresentationVerifier::class);
        try {
            $presentation = $verifier->verify($presentation, [
                'audience' => $session['audience'],
                'nonce' => $session['nonce'],
                'scopes' => $session['scopes'],
            ]);
        } catch (Throwable $exception) {
            $reason = trim($exception->getMessage());
            if ($reason === '') $reason = 'identity_presentation_invalid';
            return $this->sdkError('钱包身份授权证明无效', $reason);
        }
        $proofAddress = $this->normalizeAddress($verifier->walletAddress($presentation));
        if ($proofAddress === '') {
            return $this->sdkError('钱包身份未返回有效地址证明', 'identity_wallet_proof_missing');
        }
        if ($address !== '' && $proofAddress !== $address) {
            return $this->sdkError('钱包身份授权地址不匹配', 'identity_wallet_mismatch');
        }
        $address = $proofAddress;
        $did = $this->normalizeDid($presentation['holder'] ?? '');
        if ($did === '') {
            return $this->sdkError('钱包身份服务返回异常', 'wallet_identity_missing');
        }

        try {
            $wallet = app(WalletIdentityLoginService::class)->login(
                $did,
                $address,
                (string)$session['chain_id'],
                $verifier->credentialTokens($presentation),
                $session['scopes'],
                is_array($presentation['walletProof'] ?? null) ? $presentation['walletProof'] : [],
            );
        } catch (ApiException $exception) {
            $code = (string)($exception->getData()['code'] ?? 'wallet_identity_login_failed');
            Log::info('wallet identity login rejected', [
                'event' => 'wallet_identity_login_rejected',
                'session_id' => substr($sessionId, 0, 12),
                'identity_hash' => substr(hash('sha256', $did), 0, 16),
                'wallet_suffix' => substr($address, -8),
                'code' => $code,
            ]);
            return $this->sdkError($exception->getMessage(), $code);
        }

        $user = User::where('userid', $wallet->userid)->first();
        if (!$user || $user->disable_at) {
            return $this->sdkError('钱包绑定的账号不可用', 'wallet_user_disabled');
        }

        return Base::retSuccess('success', [
            'token' => User::generateToken($user, true),
            'can_switch_admin' => $user->hasAdminRole(),
            'admin_mode' => false,
            'userid' => $user->userid,
            'did' => $did,
            'walletAddress' => $address,
        ]);
    }

    public function account__challenge()
    {
        $userid = Doo::userId();
        if (!$userid) {
            return Base::retError('请先登录夜莺账号', ['code' => 'login_required']);
        }
        $address = $this->normalizeAddress(Request::input('address'));
        $chainKey = $this->normalizeChainKey(Request::input('chainKey'));
        $identity = $this->normalizeDid(Request::input('identity'));
        $result = $this->nodeIdentityRequest('/api/v1/public/identity/account-links/challenge', [
            'identity' => $identity,
            'account' => ['chainKey' => $chainKey, 'address' => $address],
        ]);
        return Base::retSuccess('success', $result);
    }

    public function account__verify()
    {
        $userid = Doo::userId();
        if (!$userid) {
            return Base::retError('请先登录夜莺账号', ['code' => 'login_required']);
        }
        $address = $this->normalizeAddress(Request::input('address'));
        $chainKey = $this->normalizeChainKey(Request::input('chainKey'));
        $identity = $this->normalizeDid(Request::input('identity'));
        $payload = [
            'identityDocument' => Request::input('identityDocument'),
            'identity' => $identity,
            'account' => ['chainKey' => $chainKey, 'address' => $address],
            'nonce' => trim((string)Request::input('nonce')),
            'issuedAt' => trim((string)Request::input('issuedAt')),
            'expiresAt' => trim((string)Request::input('expiresAt')),
            'accountSignature' => trim((string)Request::input('accountSignature')),
        ];
        $result = $this->nodeIdentityRequest('/api/v1/public/identity/account-links/verify', $payload);
        try {
            $this->upsertWalletIdentity($userid, $identity, $address, $this->chainIdFromChainKey($chainKey));
        } catch (ApiException $exception) {
            return $this->sdkError($exception->getMessage(), (string)($exception->getData()['code'] ?? 'wallet_binding_failed'));
        }
        return Base::retSuccess('success', $result);
    }

    private function applyIdentityCredentials(User $user, array $presentation, array $requiredScopes = []): void
    {
        $tokens = app(IdentityPresentationVerifier::class)->credentialTokens($presentation);
        $verified = [];
        $scopeTypes = [
            'identity.wallet' => 'WalletAccountCredential',
            'identity.email' => 'EmailCredential',
            'identity.username' => 'UsernameCredential',
            'identity.avatar' => 'AvatarCredential',
        ];
        foreach ($scopeTypes as $scope => $type) {
            if (!in_array($scope, $requiredScopes, true)) continue;
            foreach ($tokens as $credential) {
                try {
                    $verified[$type] = app(IdentityCredentialVerifier::class)->verify($credential, $presentation['holder'], $type);
                    break;
                } catch (Throwable) {
                    // Continue until a credential of the required type verifies.
                }
            }
            if (!isset($verified[$type])) throw new \RuntimeException("identity_credential_required:{$type}");
        }
        if (isset($verified['WalletAccountCredential'])) {
            $claim = data_get($verified['WalletAccountCredential'], 'vc.credentialSubject', []);
            $proof = $presentation['walletProof'] ?? [];
            $claimChain = trim((string)($claim['chainKey'] ?? ''));
            $proofChain = trim((string)($proof['chainKey'] ?? ''));
            $claimAddress = $this->normalizeAddress($claim['address'] ?? '');
            $proofAddress = $this->normalizeAddress($proof['address'] ?? '');
            if ($claimChain === '' || $claimChain !== $proofChain || $claimAddress === '' || $claimAddress !== $proofAddress) {
                throw new \RuntimeException('identity_wallet_credential_mismatch');
            }
        }
        if (isset($verified['EmailCredential'])) {
            $claims = $verified['EmailCredential'];
            try {
                $email = strtolower(trim((string)data_get($claims, 'vc.credentialSubject.email', '')));
            } catch (Throwable) { $email = ''; }
            if (!Base::isEmail($email)) throw new \RuntimeException('identity_email_credential_invalid');
            $current = strtolower(trim((string)$user->email));
            if ($current === '' || str_ends_with($current, '@wallet.yeying.local') || $current === $email) {
                $user->email = $email;
                $user->email_verity = 1;
                $user->save();
            }
        }
        if (isset($verified['UsernameCredential'])) {
            $this->applyUsernameClaim($user, (string)data_get($verified['UsernameCredential'], 'vc.credentialSubject.username', ''));
        }
        if (isset($verified['AvatarCredential'])) {
            $this->applyAvatarClaim($user, (string)data_get($verified['AvatarCredential'], 'vc.credentialSubject.avatarUri', ''));
        }
    }

    private function applyUsernameClaim(User $user, string $username): void
    {
        $username = trim($username);
        if (mb_strlen($username) < 2 || mb_strlen($username) > 20) {
            return;
        }
        if ($user->nickname === $username) {
            return;
        }
        $user->nickname = $username;
        $user->az = Base::getFirstCharter($username);
        $user->pinyin = Base::cn2pinyin($username);
        $user->save();
    }

    private function applyAvatarClaim(User $user, string $avatarUri): void
    {
        $avatar = $this->normalizeAvatarUri($avatarUri);
        if ($avatar === '') {
            return;
        }
        $current = trim((string)$user->getRawOriginal('userimg'));
        if ($current !== '' && !str_contains($current, 'avatar/')) {
            return;
        }
        $user->userimg = $avatar;
        $user->save();
    }

    private function normalizeAvatarUri(string $avatarUri): string
    {
        $avatarUri = trim($avatarUri);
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

    private function upsertWalletIdentity(int $userid, string $did, string $address, string $chainId): UserWallet
    {
        $identityWallet = UserWallet::where('wallet_identity_did', $did)->lockForUpdate()->first();
        $addressWallet = UserWallet::where('chain', 'eip155')
            ->where('chain_id', $chainId)
            ->where('address_normalized', $address)
            ->lockForUpdate()
            ->first();
        if (($identityWallet && (int)$identityWallet->userid !== $userid)
            || ($addressWallet && (int)$addressWallet->userid !== $userid)) {
            throw new ApiException('该钱包已绑定其他夜莺账号', ['code' => 'wallet_already_bound']);
        }
        if ($identityWallet && $addressWallet && $identityWallet->getKey() !== $addressWallet->getKey()) {
            throw new ApiException('钱包身份与地址绑定记录冲突', ['code' => 'wallet_binding_conflict']);
        }
        if ($identityWallet && $this->normalizeAddress($identityWallet->address_normalized ?: $identityWallet->address) !== $address) {
            throw new ApiException('钱包身份与当前钱包地址不匹配', ['code' => 'identity_wallet_binding_mismatch']);
        }
        $wallet = $identityWallet ?: $addressWallet;
        if ($wallet) {
            if (!empty($wallet->wallet_identity_did) && $wallet->wallet_identity_did !== $did) {
                throw new ApiException('钱包身份已绑定其他身份，无法自动切换', ['code' => 'wallet_identity_binding_conflict']);
            }
            $wallet->update(['wallet_identity_did' => $did]);
            return $wallet;
        }
        $wallet = UserWallet::createInstance([
            'userid' => $userid,
            'chain' => 'eip155',
            'chain_id' => $chainId,
            'address' => $address,
            'address_normalized' => $address,
            'wallet_identity_did' => $did,
            'last_login_at' => Carbon::now(),
        ]);
        $wallet->save();
        return $wallet;
    }

    private function sdkError(string $message, string $code, array $extra = []): array
    {
        return array_merge(Base::retError($message, ['code' => $code]), [
            'code' => $code,
            'message' => $message,
        ], $extra);
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function identityLoginKey(string $sessionId): string
    {
        return 'wallet_identity_login:' . hash('sha256', $sessionId);
    }

    private function normalizeAddress($address, bool $allowEmpty = false): string
    {
        $address = trim((string)$address);
        if ($allowEmpty && $address === '') return '';
        if (!preg_match('/^0x[a-fA-F0-9]{40}$/', $address)) {
            abort(422, '钱包地址格式无效');
        }
        return strtolower($address);
    }

    private function normalizeChainKey($chainKey): string
    {
        $chainKey = trim((string)$chainKey);
        if ($chainKey === '') {
            $chainKey = 'eip155:' . config('dootask.wallet_chain_id', '1');
        }
        if (!preg_match('/^eip155:[0-9]+$/', $chainKey)) {
            abort(422, '暂不支持该链网络');
        }
        $this->validateChain($this->chainIdFromChainKey($chainKey));
        return $chainKey;
    }

    private function chainIdFromChainKey(string $chainKey): string
    {
        return substr($chainKey, strlen('eip155:'));
    }

    private function normalizeDid($did): string
    {
        $did = trim((string)$did);
        if (!preg_match('/^did:yeying:wid_[A-Za-z0-9_-]{22,}$/', $did)) {
            abort(422, '钱包身份格式无效');
        }
        return $did;
    }

    private function validateChain(string $chainId): void
    {
        if ($chainId !== (string)config('dootask.wallet_chain_id', '1')) {
            abort(422, '暂不支持该链网络');
        }
    }

    private function identityScopes($input): array
    {
        $scopes = is_array($input) ? $input : preg_split('/\s+/', trim((string)$input));
        $allowed = ['identity.basic', 'identity.wallet', 'identity.username', 'identity.email', 'identity.avatar'];
        $scopes = array_values(array_unique(array_filter(array_map('trim', $scopes))));
        if (array_diff($scopes, $allowed)) abort(422, '不支持的钱包身份 scope');
        return $scopes;
    }

    private function projectIdentityScopes(array $scopes): array
    {
        foreach (['identity.basic', 'identity.username', 'identity.wallet', 'identity.email', 'identity.avatar'] as $scope) {
            if (!in_array($scope, $scopes, true)) {
                $scopes[] = $scope;
            }
        }
        return $scopes;
    }

    private function projectOrigin(): string
    {
        $appUrl = rtrim((string)config('app.url'), '/');
        if ($appUrl !== '') {
            $parts = parse_url($appUrl);
            if (is_array($parts) && !empty($parts['scheme']) && !empty($parts['host'])) {
                return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
            }
        }
        return Request::getSchemeAndHttpHost();
    }

    private function nodeBaseUrl(): string
    {
        return rtrim(trim((string)config('dootask.passport_node_url', '')), '/');
    }

    private function nodeIdentityRequest(string $path, array $payload): array
    {
        $base = rtrim(trim((string)config('dootask.passport_node_url', '')), '/');
        if ($base === '' || !config('dootask.passport_client_id')) abort(503, '钱包身份服务未配置');
        $response = (new Client(['base_uri' => $base, 'timeout' => 15, 'connect_timeout' => 5]))->post($path, ['json' => $payload]);
        $body = json_decode((string)$response->getBody(), true);
        if (!is_array($body) || intval($body['code'] ?? -1) !== 0 || !is_array($body['data'] ?? null)) abort(502, '钱包身份服务返回异常');
        return $body['data'];
    }
}
