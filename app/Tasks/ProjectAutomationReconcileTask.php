<?php

namespace App\Tasks;

use App\Module\ProjectAutomationReconciler;

class ProjectAutomationReconcileTask extends AbstractTask
{
    public function start()
    {
        ProjectAutomationReconciler::sweep();
    }

    public function end()
    {
    }
}
