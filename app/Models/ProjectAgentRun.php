<?php

namespace App\Models;

class ProjectAgentRun extends AbstractModel
{
    protected $casts = ['identity' => 'array', 'capabilities' => 'array', 'expires_at' => 'datetime'];
    protected $hidden = ['secret_hash', 'claim_request_hash'];
}
