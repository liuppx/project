<?php

namespace App\Module;

use App\Exceptions\ApiException;

/** Validates generated configuration without granting tools or changing platform permissions. */
class ProjectAutomationSchema
{
    public const STATES = [
        'triage' => ['待分拣', 'start', ['ready', 'blocked', 'cancelled']],
        'ready' => ['可执行', 'progress', ['running', 'blocked', 'cancelled']],
        'running' => ['执行中', 'progress', ['review', 'acceptance', 'blocked', 'cancelled']],
        'review' => ['待人工审核', 'progress', ['ready', 'running', 'acceptance', 'blocked', 'cancelled']],
        'blocked' => ['阻塞', 'progress', ['triage', 'ready', 'running', 'review', 'acceptance', 'cancelled']],
        'acceptance' => ['待验收', 'test', ['running', 'review', 'blocked', 'completed', 'cancelled']],
        'completed' => ['已完成', 'end', ['triage']],
        'cancelled' => ['已取消', 'end', ['triage']],
    ];

    public static function configuration(array $input): array
    {
        if (array_diff(array_keys($input), ['name', 'goal', 'description', 'repository', 'mode', 'columns', 'milestones', 'acceptance'])) {
            throw new ApiException('生成配置包含不支持的字段');
        }
        $result = [
            'name' => self::text($input['name'] ?? null, 2, 32),
            'goal' => self::text($input['goal'] ?? null, 5, 8000),
            'description' => self::text($input['description'] ?? '', 0, 255),
            'repository' => self::text($input['repository'] ?? '', 0, 200),
            'mode' => $input['mode'] ?? 'continuous',
        ];
        if (($result['repository'] !== '' && !preg_match('~^[A-Za-z0-9][A-Za-z0-9-]{0,38}/[A-Za-z0-9_][A-Za-z0-9_.-]{0,99}$~D', $result['repository']))
            || !in_array($result['mode'], ['continuous', 'delivery'], true)) {
            throw new ApiException('生成配置中的仓库或项目类型无效');
        }
        foreach (['columns' => [1, 15, 32], 'milestones' => [0, 20, 200], 'acceptance' => [1, 20, 500]] as $key => [$min, $max, $length]) {
            $values = $input[$key] ?? [];
            if (!is_array($values) || !array_is_list($values) || count($values) < $min || count($values) > $max) {
                throw new ApiException('生成配置的列表格式或数量无效');
            }
            $result[$key] = array_values(array_unique(array_map(fn ($value) => self::text($value, 1, $length), $values)));
        }
        foreach ($result['columns'] as $name) {
            if (preg_match('/[,，]/u', $name)) {
                throw new ApiException('分类名称不能包含逗号');
            }
        }
        return $result;
    }

    public static function workflow(array $existing = []): array
    {
        $ids = [];
        foreach (array_keys(self::STATES) as $index => $key) {
            $ids[$key] = (int) ($existing[$key] ?? (-100 - $index));
        }
        $result = [];
        foreach (self::STATES as $key => [$name, $status, $turns]) {
            $result[] = [
                'id' => $ids[$key], 'name' => $name, 'status' => $status,
                'turns' => array_map(fn ($next) => $ids[$next], $turns),
                'workflow_key' => $key, 'color' => '', 'userids' => [],
                'usertype' => 'add', 'userlimit' => 0, 'columnid' => 0, 'sort' => count($result),
                'gate_role' => in_array($key, ['review', 'blocked', 'cancelled'], true) ? $key : '',
            ];
        }
        return $result;
    }

    public static function text($value, int $min, int $max): string
    {
        if (!is_string($value) || mb_strlen(trim($value)) < $min || mb_strlen(trim($value)) > $max) {
            throw new ApiException('生成配置的文本长度无效');
        }
        // Generated data is rendered as text, never as trusted HTML.
        return trim($value);
    }
}
