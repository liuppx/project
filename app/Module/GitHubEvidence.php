<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\ProjectTaskAutomation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** Read the base repository's checks for the exact PR head. Never treat a partial response as success. */
class GitHubEvidence
{
    private const ERRORS = ['access', 'not_found', 'rate_limit', 'unavailable', 'network', 'incomplete', 'changed', 'configuration'];

    public static function failureCode(mixed $code): string
    {
        return in_array($code, self::ERRORS, true) ? $code : 'unknown';
    }

    private static function failure(string $code): never
    {
        throw new ApiException(TaskDeliveryEvidence::GITHUB_FAILURE, ['failure_code' => $code]);
    }

    private static function read(PendingRequest $client, string $url, array $query = []): array
    {
        try {
            $response = $client->get($url, $query);
        } catch (ConnectionException) {
            self::failure('network');
        }
        if (!$response->successful()) {
            self::failure(match (true) {
                $response->status() === 429, $response->status() === 403 && ($response->header('X-RateLimit-Remaining') === '0'
                    || $response->header('Retry-After') !== '') => 'rate_limit',
                in_array($response->status(), [401, 403], true) => 'access',
                $response->status() === 404 => 'not_found',
                default => 'unavailable',
            });
        }
        $body = $response->json();
        if (!is_array($body) || str_contains($response->header('Link'), 'rel="next"')) {
            self::failure('incomplete');
        }
        return $body;
    }

    private static function pull(PendingRequest $client, string $base, ProjectTaskAutomation $record): array
    {
        $pr = self::read($client, $base . '/pulls/' . (int) $record->pull_number);
        $sha = $pr['head']['sha'] ?? null;
        if (($pr['base']['repo']['full_name'] ?? null) !== $record->repository
            || ($pr['number'] ?? null) !== (int) $record->pull_number || !is_bool($pr['merged'] ?? null)
            || !in_array($pr['state'] ?? null, ['open', 'closed'], true)
            || !is_string($sha) || !preg_match('/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/D', $sha)) {
            self::failure('incomplete');
        }
        return ['sha' => $sha, 'merged' => $pr['merged'], 'state' => $pr['state']];
    }

    /** Optional repository-specific minimum. Unknown branch rules are never inferred from green observations. */
    private static function required(string $repository): array
    {
        $raw = config('dootask.project_automation.github_required_checks', '{}');
        $map = is_string($raw) ? json_decode($raw) : null;
        if (!is_object($map)) {
            self::failure('configuration');
        }
        $required = property_exists($map, $repository) ? $map->{$repository} : [];
        if (!is_array($required) || count($required) > 100) {
            self::failure('configuration');
        }
        foreach ($required as $name) {
            if (!is_string($name) || strlen($name) > 250 || !preg_match('/^(check:[a-z0-9-]+:|status:)\S[^\r\n]*$/D', $name)) {
                self::failure('configuration');
            }
        }
        return array_unique($required);
    }

    private static function entries(array $response, string $key): array
    {
        $list = $response[$key] ?? null;
        if (!is_array($list) || !array_is_list($list) || count($list) > 100 || ($response['total_count'] ?? null) !== count($list)) {
            self::failure('incomplete');
        }
        return $list;
    }

    public static function snapshot(ProjectTaskAutomation $record): array
    {
        $required = self::required($record->repository);
        $client = Http::acceptJson()->withHeaders(['X-GitHub-Api-Version' => '2022-11-28'])
            ->withoutRedirecting()->connectTimeout(5)->timeout(15);
        if ($token = config('dootask.project_automation.github_token')) {
            $client = $client->withToken($token);
        }
        $base = 'https://api.github.com/repos/' . $record->repository;
        $pr = self::pull($client, $base, $record);
        $commit = $base . '/commits/' . $pr['sha'];
        $checks = self::entries(self::read($client, $commit . '/check-runs', ['per_page' => 100, 'filter' => 'latest']), 'check_runs');
        $combined = self::read($client, $commit . '/status', ['per_page' => 100]);
        $statuses = self::entries($combined, 'statuses');
        if (($combined['sha'] ?? null) !== $pr['sha'] || !in_array($combined['state'] ?? null, ['success', 'failure', 'pending'], true)) {
            self::failure('incomplete');
        }
        $success = $failed = $pending = 0;
        $observed = [];
        foreach ($checks as $check) {
            $name = $check['name'] ?? null;
            $app = $check['app']['slug'] ?? null;
            if (($check['head_sha'] ?? null) !== $pr['sha'] || !is_string($name) || $name === '' || !is_string($app)
                || !is_string($check['status'] ?? null)) {
                self::failure('incomplete');
            }
            $observed[] = "check:$app:$name";
            if ($check['status'] !== 'completed') {
                $pending++;
            } elseif (($check['conclusion'] ?? null) === 'success') {
                $success++;
            } else {
                $failed++;
            }
        }
        foreach ($statuses as $status) {
            if (!is_string($status['context'] ?? null) || $status['context'] === '') {
                self::failure('incomplete');
            }
            $observed[] = 'status:' . $status['context'];
            match ($status['state'] ?? null) {
                'success' => $success++,
                'failure', 'error' => $failed++,
                'pending' => $pending++,
                default => self::failure('incomplete'),
            };
        }
        if ($statuses && $combined['state'] !== 'success' && !$failed && !$pending) {
            self::failure('incomplete');
        }
        // The head may have moved while reading the two lists, even without a delivered webhook.
        if (self::pull($client, $base, $record) !== $pr) {
            self::failure('changed');
        }
        $missing = array_values(array_diff($required, $observed));
        $prStatus = $pr['merged'] ? 'passed' : ($pr['state'] === 'closed' ? 'failed' : 'pending');
        $ciStatus = $failed ? 'failed' : ((!$observed || $pending || $missing) ? 'pending' : 'passed');
        return [
            'head_sha' => $pr['sha'], 'pr' => $prStatus, 'ci' => $ciStatus,
            'details' => [
                'pull_number' => (int) $record->pull_number, 'check_count' => count($observed),
                'passed' => $success, 'failed' => $failed, 'pending' => $pending,
                'required_count' => count($required), 'missing_count' => count($missing),
                'missing_checks' => array_slice($missing, 0, 3),
                'snapshot_digest' => hash('sha256', json_encode([$pr, $checks, $statuses, $required])),
            ],
        ];
    }
}
