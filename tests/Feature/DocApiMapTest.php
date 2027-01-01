<?php

namespace Tests\Feature;

use App\Console\Commands\DocApiMap;
use ReflectionMethod;
use Tests\TestCase;

class DocApiMapTest extends TestCase
{
    public function test_explicit_project_routes_include_only_methods_allowed_by_each_route(): void
    {
        $command = new DocApiMap;
        $method = new ReflectionMethod($command, 'collectExplicitProjectRoutes');
        $method->setAccessible(true);
        $rows = $method->invoke($command);
        $byUrl = collect($rows)->keyBy('url');

        foreach ([
            'api/project/automation/create' => 'ProjectAutomationController::create()',
            'api/project/automation/one' => 'ProjectAutomationController::one()',
            'api/project/automation/failures' => 'ProjectAutomationController::failures()',
            'api/project/automation/propose' => 'ProjectAutomationController::propose()',
            'api/project/automation/decide' => 'ProjectAutomationController::decide()',
            'api/project/execution/queue' => 'TaskAutomationController::queue()',
            'api/project/execution/request' => 'TaskAutomationController::request()',
            'api/project/execution/report' => 'TaskAutomationController::report()',
            'api/project/integration/receive' => 'ProjectIntegrationController::receive()',
            'api/project/integration/github' => 'ProjectIntegrationController::github()',
            'api/project/gates/lists' => 'TaskDeliveryGateController::lists()',
            'api/project/gates/history' => 'TaskDeliveryGateController::history()',
            'api/project/gates/preview' => 'TaskDeliveryGateController::preview()',
            'api/project/gates/submit' => 'TaskProposalController::submit()',
            'api/project/gates/proposal' => 'TaskProposalController::proposal()',
        ] as $url => $expectedMethod) {
            $this->assertSame($expectedMethod, $byUrl[$url]['method'] ?? null, $url);
        }

        $urls = array_column($rows, 'url');
        $this->assertSame('get', $byUrl['api/project/execution/queue']['http']);
        $this->assertSame('post', $byUrl['api/project/execution/request']['http']);
        $this->assertSame('get', $byUrl['api/project/automation/one']['http']);
        $this->assertSame('post', $byUrl['api/project/automation/create']['http']);
        $this->assertTrue(collect($urls)->contains(fn ($url) => str_starts_with($url, 'api/project/templates/')));
        $this->assertSame(count($urls), count(array_unique($urls)), 'explicit project routes must not be duplicated');
        $this->assertArrayNotHasKey('api/project/automation/queue', $byUrl->all());
        $this->assertArrayNotHasKey('api/project/execution/create', $byUrl->all());
    }
}
