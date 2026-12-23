<?php

namespace App\Models;

use App\Enums\AssignmentStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AssessmentAssignment extends Model
{
    protected $fillable = ['assessment_period_id', 'reviewer_account_id', 'period_employee_id', 'reviewer_category_id', 'instrument_version_id'];

    protected $attributes = ['status' => 'pending', 'revision' => 0];

    protected function casts(): array
    {
        return ['status' => AssignmentStatus::class, 'revision' => 'integer', 'reviewed_revision' => 'integer'];
    }

    public function scopeVisibleTo(Builder $query, User $actor): Builder
    {
        return $actor->scope_unit_id === null ? $query : $query->whereHas('participant', fn (Builder $people): Builder => $actor->limitParticipantUnits($people));
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(AssessmentPeriod::class, 'assessment_period_id');
    }

    public function reviewerAccount(): BelongsTo
    {
        return $this->belongsTo(ReviewerAccount::class);
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(PeriodEmployee::class, 'period_employee_id');
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(InstrumentVersion::class, 'instrument_version_id');
    }

    public function draft(): HasOne
    {
        return $this->hasOne(AssessmentDraft::class);
    }

    public function categoryLabel(): string
    {
        return $this->participant->scoringConfiguration($this->period)['categories'][$this->reviewer_category_id]['name'];
    }
}
