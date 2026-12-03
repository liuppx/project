<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\Project;
use App\Models\ProjectTaskTemplate;

class ProjectTemplate
{
    public static function defaults(): array
    {
        $taskContent = '<h2>目标与范围</h2><h2>主负责人</h2><h2>完成标准</h2>'
            . '<h2>当前动作与下一检查点</h2><h2>依赖、风险与确认关卡</h2>'
            . '<p>按需记录方案评审、部署确认和验收人。</p><h2>交付物与验证结果</h2>'
            . '<p>涉及上线时记录环境、版本、验证和观察结果。</p>';

        return [
            [
                'id' => 'continuous',
                'name' => '持续维护',
                'columns' => ['产品与体验', '工程与质量', '部署与运维', '文档与运营'],
                'purpose' => '持续接收和交付本领域的改进任务，由主负责人组织人和 Agent 推进。',
                'archive_condition' => '领域停止维护，且剩余任务已完成、移交或记录取消原因后归档。',
                'workflow' => 'delivery',
                'task_content' => $taskContent,
            ],
            [
                'id' => 'milestone',
                'name' => '阶段交付',
                'columns' => ['核心交付', '依赖与配套', '收尾与交接'],
                'purpose' => '围绕明确目标和交付范围推进专项工作，在项目介绍中补充目标与里程碑。',
                'archive_condition' => '整体目标验收通过，完成交接，并处置所有剩余任务后归档。',
                'workflow' => 'delivery',
                'task_content' => $taskContent,
            ],
        ];
    }

    public static function catalog(): array
    {
        $saved = self::normalize(Base::setting('columnTemplate'));
        $ids = array_column($saved, 'id');
        foreach (self::defaults() as $template) {
            if (!in_array($template['id'], $ids, true)) {
                $saved[] = $template;
            }
        }
        return $saved;
    }

    public static function normalize(array $list, array $existing = []): array
    {
        $templates = [];
        $ids = [];
        foreach ($list as $position => $item) {
            if (!is_array($item)) {
                throw new ApiException('项目模板格式错误');
            }
            if (isset($item['name']) && !is_string($item['name'])) {
                throw new ApiException('项目模板格式错误');
            }
            $name = trim($item['name'] ?? '');
            if ($name === '') {
                continue;
            }
            foreach ($existing as $previous) {
                if (($item['id'] ?? null) === $previous['id']
                    || (!isset($item['id']) && $name === $previous['name'] && !in_array($previous['id'], $ids, true))) {
                    $item = array_merge($previous, $item);
                    break;
                }
            }
            $columns = $item['columns'] ?? [];
            if (!is_array($columns) && !is_string($columns)) {
                throw new ApiException('项目模板格式错误');
            }
            $columns = is_array($columns) ? $columns : explode(',', $columns);
            if (count(array_filter($columns, 'is_string')) !== count($columns)) {
                throw new ApiException('项目模板格式错误');
            }
            $columns = array_values(array_unique(array_filter(array_map('trim', $columns), fn ($value) => $value !== '')));
            if (isset($item['id']) && !is_string($item['id'])) {
                throw new ApiException('项目模板格式错误');
            }
            $id = $item['id'] ?? 'legacy-' . hash('sha256', $name . ':' . $position);
            if (isset($item['workflow']) && !is_string($item['workflow'])) {
                throw new ApiException('项目模板格式错误');
            }
            $workflow = $item['workflow'] ?? 'delivery';
            if ($workflow === 'legacy') {
                $workflow = 'delivery';
            }
            if (mb_strlen($name) > 20 || count($columns) > 30 || !preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', $id)
                || in_array($id, $ids, true) || !in_array($workflow, ['delivery', 'review'], true)) {
                throw new ApiException('项目模板格式错误');
            }
            foreach ($columns as $column) {
                if (mb_strlen($column) > 255) {
                    throw new ApiException('项目模板格式错误');
                }
            }
            if ((isset($item['purpose']) && !is_string($item['purpose']))
                || (isset($item['archive_condition']) && !is_string($item['archive_condition']))
                || (isset($item['task_content']) && !is_string($item['task_content']))) {
                throw new ApiException('项目模板格式错误');
            }
            $purpose = trim($item['purpose'] ?? '');
            $archiveCondition = trim($item['archive_condition'] ?? '');
            $taskContent = $item['task_content'] ?? '';
            if (mb_strlen($purpose) > 255 || mb_strlen($archiveCondition) > 1000 || mb_strlen($taskContent) > 20000) {
                throw new ApiException('项目模板格式错误');
            }
            $templates[] = [
                'id' => $id,
                'name' => $name,
                'columns' => $columns,
                'purpose' => $purpose,
                'archive_condition' => $archiveCondition,
                'workflow' => $workflow,
                'task_content' => $taskContent,
            ];
            $ids[] = $id;
        }
        return $templates;
    }

    public static function prepare(array $params): array
    {
        unset($params['_template']);
        foreach (['template_id', 'columns', 'desc', 'flow'] as $key) {
            if (isset($params[$key]) && !is_string($params[$key])) {
                throw new ApiException('项目模板格式错误');
            }
        }
        $templateId = (string) ($params['template_id'] ?? '');
        if ($templateId === '') {
            return $params;
        }
        foreach (self::catalog() as $template) {
            if ($template['id'] === $templateId) {
                if (trim((string) ($params['columns'] ?? '')) === '') {
                    $params['columns'] = implode(',', $template['columns']);
                }
                if (trim((string) ($params['desc'] ?? '')) === '') {
                    $params['desc'] = $template['purpose'];
                }
                if (trim((string) ($params['flow'] ?? '')) === '') {
                    $params['flow'] = 'open';
                }
                $params['_template'] = $template;
                return $params;
            }
        }
        throw new ApiException('项目模板不存在，请刷新后重试');
    }

    public static function initialize(Project $project, array $template): void
    {
        $project->template_config = $template;
        $project->save();
        if ($template['task_content'] !== '') {
            ProjectTaskTemplate::createInstance([
                'project_id' => $project->id,
                'userid' => $project->userid,
                'name' => '交付任务',
                'title' => '',
                'content' => $template['task_content'],
                'is_default' => 1,
                'sort' => 0,
                'use_count' => 0,
            ])->save();
        }
    }
}
