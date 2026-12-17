<?php

namespace App\Models;

class ProjectAutomationVersion extends AbstractModel
{
    protected $casts = ['configuration' => 'array', 'provenance' => 'array'];
}
