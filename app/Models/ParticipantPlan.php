<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ParticipantPlan extends Model
{
    protected $fillable = ['assessment_period_id', 'employee_id', 'source_policy_id', 'configuration'];

    protected function casts(): array
    {
        return ['configuration' => 'array'];
    }
}
