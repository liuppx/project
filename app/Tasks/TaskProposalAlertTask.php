<?php

namespace App\Tasks;

use App\Module\TaskProposalAlert;

class TaskProposalAlertTask extends AbstractTask
{
    public function __construct(private ?int $logId = null)
    {
        parent::__construct($logId);
    }

    public function start()
    {
        TaskProposalAlert::sweep($this->logId);
    }

    public function end()
    {
    }
}
