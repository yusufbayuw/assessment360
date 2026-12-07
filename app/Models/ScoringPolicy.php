<?php

namespace App\Models;

use App\Services\Assessment\ScoringConfiguration;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class ScoringPolicy extends Model
{
    protected $fillable = ['name', 'missing_policy', 'categories'];

    protected function casts(): array
    {
        return ['categories' => 'array'];
    }

    protected static function booted(): void
    {
        static::saving(function (self $policy): void {
            $snapshot = ScoringConfiguration::snapshot($policy);
            $policy->categories = ScoringConfiguration::normalizeRows($policy->categories, $snapshot);
        });
        static::created(fn (self $policy) => $policy->auditRules(true));
        static::updated(fn (self $policy) => $policy->auditRules(false));
    }

    private function auditRules(bool $created): void
    {
        if ($created || $this->wasChanged(['categories', 'missing_policy'])) {
            AuditEntry::record('scoring.policy_rules_saved', $this, Auth::guard('web')->user(), [
                'before' => $created ? null : json_encode(['categories' => $this->getOriginal('categories'), 'missing_policy' => $this->getOriginal('missing_policy')], JSON_THROW_ON_ERROR),
                'after' => json_encode($this->only(['categories', 'missing_policy']), JSON_THROW_ON_ERROR),
            ]);
        }
    }
}
