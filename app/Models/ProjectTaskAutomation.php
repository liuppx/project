<?php

namespace App\Models;

class ProjectTaskAutomation extends AbstractModel
{
    protected $casts = [
        'policy' => 'array', 'paused' => 'boolean', 'next_review_at' => 'datetime',
        'follow_up' => 'array', 'follow_up_version' => 'integer', 'follow_up_owner_id' => 'integer',
        'follow_up_due_at' => 'datetime', 'follow_up_started_at' => 'datetime',
    ];
}
