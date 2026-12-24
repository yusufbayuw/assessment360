<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AggregateResult extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['assessment_period_id', 'period_employee_id', 'comparability_key', 'checksum', 'report'];

    protected function casts(): array
    {
        return ['report' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new \DomainException('Snapshot hasil tidak dapat diubah.');
        });
        static::deleting(function (): never {
            throw new \DomainException('Snapshot hasil tidak dapat dihapus.');
        });
    }

    public function acknowledgement(): HasOne
    {
        return $this->hasOne(EmployeeResultAcknowledgement::class);
    }

    public function administrativeFollowup(): HasOne
    {
        return $this->hasOne(EmployeeResultFollowup::class);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(AssessmentPeriod::class, 'assessment_period_id');
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(PeriodEmployee::class, 'period_employee_id');
    }

    public function scopeVisibleTo(Builder $query, User $actor): Builder
    {
        return $actor->scope_unit_id === null ? $query : $query->whereHas('participant', fn (Builder $people): Builder => $actor->limitParticipantUnits($people));
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->whereHas('period', fn (Builder $period): Builder => $period->released());
    }
}
