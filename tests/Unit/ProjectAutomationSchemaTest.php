<?php

namespace Tests\Unit;

use App\Exceptions\ApiException;
use App\Module\ProjectAutomationSchema;
use PHPUnit\Framework\TestCase;

class ProjectAutomationSchemaTest extends TestCase
{
    private function configuration(array $overrides = []): array
    {
        return array_replace([
            'name' => 'Project 自动化',
            'goal' => '持续改进项目管理交付质量',
            'description' => '由 Agent 生成并由负责人审核',
            'repository' => 'yeying-community/project',
            'mode' => 'continuous',
            'columns' => ['研发'],
            'milestones' => [],
            'acceptance' => ['通过静态检查'],
        ], $overrides);
    }

    public function test_accepts_only_the_declared_configuration_shape(): void
    {
        $result = ProjectAutomationSchema::configuration($this->configuration());

        $this->assertSame('yeying-community/project', $result['repository']);
        $this->assertSame(['研发'], $result['columns']);
    }

    public function test_rejects_unknown_fields_and_non_string_text(): void
    {
        $this->expectException(ApiException::class);
        ProjectAutomationSchema::configuration($this->configuration(['unexpected' => 'value']));
    }

    public function test_rejects_invalid_repository_and_comma_in_category(): void
    {
        try {
            ProjectAutomationSchema::configuration($this->configuration(['repository' => 'https://github.com/yeying-community/project']));
            $this->fail('An invalid repository was accepted');
        } catch (ApiException $exception) {
            $this->assertSame('生成配置中的仓库或项目类型无效', $exception->getMessage());
        }

        $this->expectException(ApiException::class);
        ProjectAutomationSchema::configuration($this->configuration(['columns' => ['研发,测试']]));
    }

    public function test_workflow_has_stable_keys_and_only_declared_transitions(): void
    {
        $workflow = ProjectAutomationSchema::workflow();
        $keys = array_column($workflow, 'workflow_key');
        $this->assertSame(array_keys(ProjectAutomationSchema::STATES), $keys);

        $byKey = array_combine($keys, $workflow);
        $completedId = $byKey['completed']['id'];
        $this->assertNotContains($completedId, $byKey['running']['turns']);
        $this->assertContains($completedId, $byKey['acceptance']['turns']);
    }
}
