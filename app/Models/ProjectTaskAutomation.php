<?php

namespace App\Models;

class ProjectTaskAutomation extends AbstractModel
{
    protected $casts = ['policy' => 'array', 'paused' => 'boolean', 'next_review_at' => 'datetime'];
}
