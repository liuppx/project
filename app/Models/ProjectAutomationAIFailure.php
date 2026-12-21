<?php

namespace App\Models;

class ProjectAutomationAIFailure extends AbstractModel
{
    protected $table = 'project_automation_ai_failures';

    protected $casts = ['response_usage' => 'array'];
}
