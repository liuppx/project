<?php

namespace App\Models;

class ProjectAgentRun extends AbstractModel
{
    protected $casts = [
        'identity' => 'array', 'capabilities' => 'array', 'expires_at' => 'datetime',
        'started_at' => 'datetime', 'finished_at' => 'datetime', 'process_exit_reported_at' => 'datetime',
        'usage_finalized_at' => 'datetime',
        'runtime_seconds' => 'integer', 'total_tokens' => 'integer', 'cost_microusd' => 'integer',
        'observation_sequence' => 'integer', 'observation' => 'array',
    ];
    protected $hidden = ['secret_hash', 'claim_request_hash', 'observation_secret_hash', 'observation_payload_hash'];

    protected function serializeDate(\DateTimeInterface $date): string
    {
        return $date->format(\DateTimeInterface::ATOM);
    }
}
