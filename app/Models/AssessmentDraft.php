<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

#[Hidden(['answers'])]
class AssessmentDraft extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'assessment_assignment_id';

    protected $fillable = ['answers'];

    protected function casts(): array
    {
        return ['answers' => 'encrypted:array'];
    }
}
