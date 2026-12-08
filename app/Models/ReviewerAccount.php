<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;

#[Hidden(['password', 'credential_version'])]
class ReviewerAccount extends Authenticatable
{
    protected $fillable = ['assessment_period_id', 'username', 'password', 'expires_at'];

    protected $attributes = ['credential_version' => 1];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'credential_version' => 'integer',
            'expires_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(AssessmentPeriod::class, 'assessment_period_id');
    }

    public function recipient(): HasOne
    {
        return $this->hasOne(ReviewerRecipient::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(AssessmentAssignment::class);
    }

    public function effectiveDeadline(): CarbonImmutable
    {
        return $this->expires_at?->min($this->period->ends_at) ?? $this->period->ends_at;
    }

    public function usable(): bool
    {
        return $this->revoked_at === null && now() < $this->effectiveDeadline();
    }
}
