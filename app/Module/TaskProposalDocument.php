<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\ProjectTask;
use App\Models\ProjectTaskAutomation;
use App\Models\ProjectTaskUser;

/** A versioned, bounded JSON contract shared with the local lifecycle client. */
final class TaskProposalDocument
{
    private const TEXT = ['background', 'recommendation', 'rollback', 'estimated_time', 'estimated_cost'];
    private const LISTS = ['options', 'change_scope', 'risks', 'acceptance_criteria', 'test_plan', 'flow'];
    private const OPTIONAL = ['revision_note', 'document_url', 'summary', 'next_step', 'rollout', 'documentation_impact'];
    private const ITEMS = [
        'options' => ['name', 'tradeoffs|description'],
        'comparison' => ['option|name', 'reason|tradeoffs'],
        'acceptance_criteria' => ['id', 'description'],
        'test_plan' => ['id', 'kind', 'acceptance_criteria', 'expected'],
    ];

    public static function encode(array $data): string
    {
        self::sortKeys($data);
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS);
    }

    private static function sortKeys(array &$data): void
    {
        if (!array_is_list($data)) {
            ksort($data, SORT_STRING);
        }
        foreach ($data as &$value) {
            if (is_array($value)) {
                self::sortKeys($value);
            }
        }
    }

    private static function check(bool $ok, string $field): void
    {
        if (!$ok) {
            throw new ApiException('请检查方案字段', ['field' => $field]);
        }
    }

    private static function text(mixed $value, string $field, int $limit = 4000): void
    {
        self::check(is_string($value) && trim($value) !== '' && mb_strlen($value) <= $limit, $field);
    }

    private static function lines(mixed $values, string $field, int $min = 1, int $max = 32, int $limit = 1000): void
    {
        self::check(is_array($values) && array_is_list($values) && count($values) >= $min && count($values) <= $max, $field);
        foreach ($values as $value) {
            self::text($value, $field, $limit);
        }
    }

    /** Keep the developer skill's criterion IDs, test coverage and tradeoffs intact. */
    private static function items(mixed $items, string $field): void
    {
        self::check(is_array($items) && array_is_list($items) && count($items) >= 1 && count($items) <= 32, $field);
        $keys = self::ITEMS[$field];
        $allowed = explode('|', implode('|', $keys));
        if ($field === 'test_plan') {
            $allowed = array_merge($allowed, ['command', 'case_id', 'location', 'repository']);
        }
        foreach ($items as $item) {
            if (is_string($item)) {
                self::text($item, $field, 1000);
                continue;
            }
            self::check(is_array($item) && !array_diff(array_keys($item), $allowed), $field);
            foreach ($keys as $key) {
                self::check((bool) array_intersect(explode('|', $key), array_keys($item)), $field);
            }
            foreach ($item as $key => $value) {
                if (is_array($value) && in_array($key, ['acceptance_criteria', 'command'], true)) {
                    self::lines($value, $field);
                } else {
                    self::text($value, $field, 1000);
                }
            }
        }
    }

    /** The signed client sends an entire JSON string to preserve whitespace inside the reviewed text. */
    public static function parse(string $raw, string $sha): array
    {
        self::check(strlen($raw) <= 65536 && hash_equals(hash('sha256', $raw), $sha), 'sha256');
        $data = json_decode($raw, true, 12);
        self::check(is_array($data) && ($data['schema_version'] ?? null) === 2
            && !array_diff(array_keys($data), self::TEXT, self::LISTS, self::OPTIONAL,
                ['schema_version', 'task_binding', 'design_scope', 'agent', 'comparison', 'decision_points', 'revision_response'])
            && self::encode($data) === $raw, 'document');
        foreach (self::TEXT as $field) {
            self::text($data[$field] ?? null, $field, str_starts_with($field, 'estimated_') ? 160 : 4000);
        }
        foreach ([...self::LISTS, 'comparison'] as $field) {
            if ($field === 'comparison' && is_string($data[$field] ?? null)) {
                self::text($data[$field], $field);
            } elseif (isset(self::ITEMS[$field])) {
                self::items($data[$field] ?? null, $field);
            } elseif ($field === 'flow') {
                self::lines($data[$field] ?? null, $field, 2, 8, 80);
            } else {
                self::lines($data[$field] ?? null, $field);
            }
        }
        if (array_key_exists('decision_points', $data)) {
            self::lines($data['decision_points'], 'decision_points');
        }
        foreach (self::OPTIONAL as $field) {
            if (array_key_exists($field, $data)) {
                self::text($data[$field], $field, 2000);
                if ($field === 'revision_note') {
                    self::check((bool) preg_match('/\S/u', $data[$field]), $field);
                }
            }
        }
        if (isset($data['document_url'])) {
            self::check(str_starts_with($data['document_url'], 'https://') && filter_var($data['document_url'], FILTER_VALIDATE_URL)
                && !isset(parse_url($data['document_url'])['user']), 'document_url');
        }
        $scope = $data['design_scope'] ?? null;
        self::check(is_array($scope) && array_is_list($scope) && count($scope) >= 1 && count($scope) <= 16, 'design_scope');
        $repositories = [];
        foreach ($scope as $row) {
            $repo = $row['repository'] ?? null;
            self::check(is_string($repo) && preg_match('~^[\w-]+/[\w.-]+$~D', $repo) && strlen($repo) <= 200
                && !isset($repositories[strtolower($repo)]) && is_bool($row['review_required'] ?? null)
                && !array_diff(array_keys($row), ['repository', 'document_paths', 'index_paths', 'document_roots', 'required_checks', 'review_required']),
                'design_scope');
            $repositories[strtolower($repo)] = true;
            foreach (['document_paths', 'required_checks', 'index_paths', 'document_roots'] as $key) {
                $optional = in_array($key, ['index_paths', 'document_roots'], true);
                self::lines(array_key_exists($key, $row) ? $row[$key] : [], $key, $optional ? 0 : 1, 64, 512);
            }
        }
        self::check(is_array($data['task_binding'] ?? null), 'task_binding');
        $agent = $data['agent'] ?? null;
        self::check(is_array($agent) && !array_diff(array_keys($agent), ['source_tool', 'client_version', 'models', 'model_missing_reason'])
            && is_array($agent['models'] ?? null) && array_is_list($agent['models']) && count($agent['models']) <= 8, 'agent');
        foreach (['source_tool', 'client_version', 'model_missing_reason'] as $field) {
            if (isset($agent[$field])) {
                self::text($agent[$field], 'agent', 200);
            }
        }
        foreach ($agent['models'] as $model) {
            self::check(is_array($model) && isset($model['id'])
                && !array_diff(array_keys($model), ['id', 'role', 'source', 'provider', 'reasoning_effort']), 'agent.models');
            foreach ($model as $value) {
                self::text($value, 'agent.models', 200);
            }
        }
        return $data;
    }

    public static function assertBinding(ProjectTask $task, ?ProjectTaskAutomation $record, array $document): void
    {
        $content = $task->content?->getContentInfo();
        $owners = ProjectTaskUser::whereTaskId($task->id)->whereOwner(1)->orderBy('userid')
            ->pluck('userid')->map(fn ($id) => (int) $id)->all();
        if (!$owners || !$content || !$content['content'] || (int) $content['project_id'] !== (int) $task->project_id) {
            throw new ApiException('请先填写任务正文并指定负责人');
        }
        $binding = [
            'project_id' => (int) $task->project_id,
            'task_id' => (int) $task->id,
            'owners' => $owners,
            'revision' => $record ? (int) $record->revision : null,
            'repository' => $record?->repository,
            'content_sha256' => hash('sha256', self::encode([$task->name, (int) $content['id'], $content['created_at'], $content['content']])),
        ];
        if (self::encode($binding) !== self::encode($document['task_binding'])
            || ($record?->repository && !in_array($record->repository, array_column($document['design_scope'], 'repository'), true))) {
            throw new ApiException('方案对应的任务已变化，请重新读取任务并提交方案');
        }
    }
}
