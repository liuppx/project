<?php

namespace App\Models;

class ProjectDeliveryEvidence extends AbstractModel
{
    protected $table = 'project_delivery_evidences';

    protected $casts = ['details' => 'array'];
}
