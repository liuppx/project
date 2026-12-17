<?php

namespace App\Console\Commands;

use App\Module\ProjectAutomationReconciler;
use Illuminate\Console\Command;

class ReconcileProjectAutomation extends Command
{
    protected $signature = 'project:reconcile {--limit=20}';
    protected $description = '核对 Agent 执行期限并重试 GitHub 交付证据';

    public function handle(): int
    {
        $results = ProjectAutomationReconciler::sweep((int) $this->option('limit'));
        $this->info(json_encode($results));
        return in_array(false, $results, true) ? 1 : 0;
    }
}
