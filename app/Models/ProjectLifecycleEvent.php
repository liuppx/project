<?php

namespace App\Models;

class ProjectLifecycleEvent extends AbstractModel
{
    protected $casts = ['payload' => 'array'];
}
