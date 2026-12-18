<?php

namespace App\Models;

class ProjectTaskDeliveryGate extends AbstractModel
{
    protected $table = 'project_task_delivery_gates';

    protected $casts = [
        'decided_at' => 'datetime',
        'managed' => 'boolean',
        'actionable' => 'boolean',
    ];
}
