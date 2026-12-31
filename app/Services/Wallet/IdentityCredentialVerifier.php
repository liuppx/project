<?php

namespace App\Services\Wallet;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class IdentityCredentialVerifier
{
    private const ISSUER_CACHE_SECONDS = 300;
    private const ISSUER_MAX_STALE_SECONDS = 1800;
    private const STATUS_CACHE_SECONDS = 300;
    private const STATUS_MAX_STALE_SECONDS = 900;
    private const REQUEST_TIMEOUT_SECONDS = 5;
    private const RESPONSE_LIMIT_BYTES = 1048576;

    /**
     * Verify a Node-issued JWT-VC using issuer metadata, JWKS, and live credential status.
     */
    public function verify(string $token, string $expectedDid, string $expectedType): array
    {
        $token = trim($token);
        $expectedDid = trim($expectedDid);
        if ($token === '' || $expectedDid === '') {
            throw new RuntimeException('identity_credential_invalid');
        }

        $issuerMaterial = $this->issuerMaterial();
        $keyId = $this->tokenKeyId($token);
        if (!$this->jwksContainsKey($issuerMaterial['jwks'], $keyId)) {
            $issuerMaterial = $this->issuerMaterial(true);
        }
        $decoded = JWT::decode($token, JWK::parseKeySet($issuerMaterial['jwks']));
        $claims = json_decode(json_encode($decoded, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
        if (($claims['iss'] ?? '') !== $issuerMaterial['issuer'] || ($claims['sub'] ?? '') !== $expectedDid) {
            throw new RuntimeException('identity_credential_subject_mismatch');
        }
        if (empty($claims['jti']) || empty($claims['exp']) || intval($claims['exp']) <= time() || (!empty($claims['nbf']) && intval($claims['nbf']) > time())) {
            throw new RuntimeException('identity_credential_expired');
        }

        $this->verifyCredentialStatus($issuerMaterial, (string)$claims['jti']);

        $types = $claims['vc']['type'] ?? [];
        if (!is_array($types) || !in_array('VerifiableCredential', $types, true) || !in_array($expectedType, $types, true)) {
            throw new RuntimeException('identity_credential_type_mismatch');
        }
        if (($claims['vc']['credentialSubject']['id'] ?? '') !== $expectedDid) {
            throw new RuntimeException('identity_credential_subject_mismatch');
        }

        return $claims;
    }

    private function issuerMaterial(bool $forceRefresh = false): array
    {
        $nodeUrl = $this->nodeUrl();
        $cacheKey = 'identity_issuer_material:' . hash('sha256', $nodeUrl);
        $cached = Cache::get($cacheKey);
        if (!$forceRefresh && is_array($cached) && isset($cached['fetched_at'], $cached['issuer'], $cached['jwks'])
            && time() - intval($cached['fetched_at']) <= self::ISSUER_CACHE_SECONDS) {
            return $cached;
        }

        try {
            $metadata = $this->getJson($this->resolveEndpoint($nodeUrl, '/.well-known/openid-credential-issuer'));
            $issuer = trim((string)($metadata['issuer'] ?? ''));
            $expectedIssuer = $this->expectedIssuer($nodeUrl);
            if ($issuer === '' || $issuer !== $expectedIssuer) {
                throw new RuntimeException('identity_issuer_invalid');
            }

            $jwksUrl = $this->resolveEndpoint($nodeUrl, (string)($metadata['jwks_uri'] ?? ''));
            try {
                $jwks = $this->getJson($jwksUrl);
            } catch (\Throwable $error) {
                throw new RuntimeException('identity_issuer_jwks_unavailable', 0, $error);
            }
            if (!is_array($jwks['keys'] ?? null) || $jwks['keys'] === []) {
                throw new RuntimeException('identity_issuer_jwks_invalid');
            }

            $statusUrl = $this->resolveEndpoint($nodeUrl, (string)($metadata['credential_status_uri'] ?? ''));
            $material = [
                'issuer' => $issuer,
                'jwks' => $jwks,
                'status_url' => $statusUrl,
                'fetched_at' => time(),
            ];
            Cache::put($cacheKey, $material, self::ISSUER_MAX_STALE_SECONDS);
            return $material;
        } catch (\Throwable $error) {
            if (is_array($cached) && isset($cached['fetched_at'], $cached['issuer'], $cached['jwks'], $cached['status_url'])
                && time() - intval($cached['fetched_at']) <= self::ISSUER_MAX_STALE_SECONDS
                && in_array($error->getMessage(), ['identity_issuer_metadata_unavailable', 'identity_issuer_jwks_unavailable'], true)) {
                return $cached;
            }
            if ($error instanceof RuntimeException) {
                throw $error;
            }
            throw new RuntimeException('identity_issuer_metadata_unavailable', 0, $error);
        }
    }

    private function verifyCredentialStatus(array $issuerMaterial, string $credentialId): void
    {
        if ($credentialId === '' || strlen($credentialId) > 512) {
            throw new RuntimeException('identity_credential_invalid');
        }

        $cacheKey = 'identity_credential_status:' . hash('sha256', $issuerMaterial['issuer'] . "\0" . $credentialId);
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && isset($cached['status'], $cached['checked_at'])
            && time() - intval($cached['checked_at']) <= self::STATUS_CACHE_SECONDS) {
            $this->assertActiveStatus((string)$cached['status']);
            return;
        }

        try {
            $response = Http::timeout(self::REQUEST_TIMEOUT_SECONDS)
                ->withoutRedirecting()
                ->acceptJson()
                ->post($issuerMaterial['status_url'], [
                    'issuer' => $issuerMaterial['issuer'],
                    'credentials' => [$credentialId],
                ]);
            if (!$response->successful() || strlen($response->body()) > self::RESPONSE_LIMIT_BYTES) {
                throw new RuntimeException('identity_credential_status_unavailable');
            }

            $envelope = $response->json();
            $data = is_array($envelope) ? ($envelope['data'] ?? null) : null;
            if (!is_array($data) || intval($envelope['code'] ?? -1) !== 0 || ($data['issuer'] ?? '') !== $issuerMaterial['issuer']) {
                throw new RuntimeException('identity_credential_status_response_invalid');
            }
            $checkedAt = strtotime((string)($data['checkedAt'] ?? ''));
            if (!$checkedAt || $checkedAt > time() + 300 || time() - $checkedAt > self::STATUS_MAX_STALE_SECONDS) {
                throw new RuntimeException('identity_credential_status_response_stale');
            }
            $status = $data['statuses'][$credentialId] ?? '';
            if (!in_array($status, ['active', 'revoked', 'replaced', 'expired', 'unknown'], true)) {
                throw new RuntimeException('identity_credential_status_response_invalid');
            }
            Cache::put($cacheKey, ['status' => $status, 'checked_at' => $checkedAt], self::STATUS_MAX_STALE_SECONDS);
            if ($status !== 'active') {
                $this->assertActiveStatus($status);
            }
            $this->assertActiveStatus($status);
        } catch (RuntimeException $error) {
            $this->throwOrUseCachedActiveStatus($cached, $error);
        } catch (\Throwable $error) {
            $this->throwOrUseCachedActiveStatus($cached, new RuntimeException('identity_credential_status_unavailable', 0, $error));
        }
    }

    private function assertActiveStatus(string $status): void
    {
        if ($status === 'revoked' || $status === 'replaced') {
            throw new RuntimeException('identity_credential_revoked');
        }
        if ($status !== 'active') {
            throw new RuntimeException('identity_credential_status_unavailable', 1);
        }
    }

    private function throwOrUseCachedActiveStatus(mixed $cached, RuntimeException $error): void
    {
        if ($error->getMessage() === 'identity_credential_revoked' || $error->getCode() !== 0) {
            throw $error;
        }
        if (is_array($cached) && ($cached['status'] ?? '') === 'active'
            && time() - intval($cached['checked_at'] ?? 0) <= self::STATUS_MAX_STALE_SECONDS) {
            return;
        }
        throw $error;
    }

    private function getJson(string $url): array
    {
        try {
            $response = Http::timeout(self::REQUEST_TIMEOUT_SECONDS)
                ->withoutRedirecting()
                ->acceptJson()
                ->get($url);
        } catch (\Throwable $error) {
            throw new RuntimeException('identity_issuer_metadata_unavailable', 0, $error);
        }
        if (!$response->successful() || strlen($response->body()) > self::RESPONSE_LIMIT_BYTES) {
            throw new RuntimeException('identity_issuer_metadata_unavailable');
        }
        $data = $response->json();
        if (!is_array($data)) {
            throw new RuntimeException('identity_issuer_response_invalid');
        }
        return $data;
    }

    private function nodeUrl(): string
    {
        $url = rtrim(trim((string)config('dootask.passport_node_url', '')), '/');
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host']) || !in_array($parts['scheme'] ?? '', ['https', 'http'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new RuntimeException('identity_node_url_invalid');
        }
        if (($parts['scheme'] ?? '') === 'http' && !in_array(strtolower($parts['host']), ['localhost', '127.0.0.1', '[::1]'], true)) {
            throw new RuntimeException('identity_node_url_https_required');
        }
        return $url;
    }

    private function expectedIssuer(string $nodeUrl): string
    {
        $host = parse_url($nodeUrl, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            throw new RuntimeException('identity_node_url_invalid');
        }
        $scheme = strtolower((string)parse_url($nodeUrl, PHP_URL_SCHEME));
        $port = parse_url($nodeUrl, PHP_URL_PORT);
        $defaultPort = match ($scheme) {
            'http' => 80,
            'https' => 443,
            default => null,
        };
        $authority = strtolower($host);
        if (is_int($port) && $port !== $defaultPort) {
            $authority .= ':' . $port;
        }
        return 'did:web:' . $authority;
    }

    private function tokenKeyId(string $token): string
    {
        $segments = explode('.', $token);
        if (count($segments) !== 3) {
            throw new RuntimeException('identity_credential_invalid');
        }
        $header = json_decode(JWT::urlsafeB64Decode($segments[0]), true);
        if (!is_array($header) || ($header['alg'] ?? '') !== 'EdDSA' || !is_string($header['kid'] ?? null) || $header['kid'] === '') {
            throw new RuntimeException('identity_credential_invalid');
        }
        return $header['kid'];
    }

    private function jwksContainsKey(array $jwks, string $keyId): bool
    {
        foreach ($jwks['keys'] ?? [] as $key) {
            if (is_array($key) && ($key['kid'] ?? '') === $keyId && ($key['kty'] ?? '') === 'OKP'
                && ($key['crv'] ?? '') === 'Ed25519' && ($key['alg'] ?? '') === 'EdDSA') {
                return true;
            }
        }
        return false;
    }

    private function resolveEndpoint(string $nodeUrl, string $endpoint): string
    {
        $base = parse_url($nodeUrl);
        $target = parse_url($endpoint);
        if (!is_array($base) || !is_array($target) || isset($target['user']) || isset($target['pass'])
            || isset($target['query']) || isset($target['fragment'])) {
            throw new RuntimeException('identity_issuer_endpoint_uri_invalid');
        }
        if (isset($target['scheme']) || isset($target['host'])) {
            if (($target['scheme'] ?? '') !== ($base['scheme'] ?? '') || strcasecmp((string)($target['host'] ?? ''), (string)($base['host'] ?? '')) !== 0
                || ($target['port'] ?? null) !== ($base['port'] ?? null)) {
                throw new RuntimeException('identity_issuer_endpoint_origin_mismatch');
            }
            return $endpoint;
        }
        if (!str_starts_with($endpoint, '/')) {
            throw new RuntimeException('identity_issuer_endpoint_uri_invalid');
        }
        return $nodeUrl . $endpoint;
    }
}
