<?php

namespace App\Models;

use App\Services\Assessment\ScoringConfiguration;
use Illuminate\Database\Eloquent\Model;

class ScoringPolicy extends Model
{
    protected $fillable = ['name', 'missing_policy', 'categories'];

    protected function casts(): array
    {
        return ['categories' => 'array'];
    }

    protected static function booted(): void
    {
        static::saving(fn (self $policy): array => ScoringConfiguration::snapshot($policy));
    }
}
