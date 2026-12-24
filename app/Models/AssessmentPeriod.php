<?php

namespace App\Models;

use App\Enums\PeriodStatus;
use App\Enums\PublicationApprovalPolicy;
use App\Enums\ResultValidity;
use App\Services\Assessment\EmployeePortalPolicy;
use App\Services\Assessment\ResultInterpretationPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class AssessmentPeriod extends Model
{
    protected $fillable = ['name', 'description', 'year', 'starts_at', 'ends_at', 'scope_unit_ids', 'scope_employee_ids', 'scoring_policy_id', 'publish_not_before', 'include_subunits', 'publication_policy', 'result_interpretation_policy', 'employee_portal_policy'];

    protected $attributes = ['status' => 'draft', 'scope_unit_ids' => '[]', 'scope_employee_ids' => '[]', 'publication_policy' => 'maker_checker', 'result_validity' => 'normal'];

    protected function casts(): array
    {
        return [
            'status' => PeriodStatus::class,
            'result_validity' => ResultValidity::class,
            'retention_hold_at' => 'immutable_datetime',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'scope_unit_ids' => 'array',
            'include_subunits' => 'boolean',
            'scope_employee_ids' => 'array',
            'frozen_scoring_policy' => 'array',
            'publish_not_before' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
            'publication_policy' => PublicationApprovalPolicy::class,
            'processed_at' => 'immutable_datetime',
            'result_interpretation_policy' => 'array',
            'employee_portal_policy' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $period): void {
            if ($period->exists && $period->isDirty('publication_policy') && $period->getOriginal('status') !== PeriodStatus::Draft) {
                throw ValidationException::withMessages(['publication_policy' => 'Kebijakan publikasi hanya dapat diubah pada draf.']);
            }
            if ($period->isDirty('result_interpretation_policy')) {
                if ($period->exists && $period->getOriginal('status') !== PeriodStatus::Draft) {
                    throw ValidationException::withMessages(['result_interpretation_policy' => 'Kebijakan interpretasi hanya dapat diubah pada draf.']);
                }
                $period->result_interpretation_policy = ResultInterpretationPolicy::normalize($period->result_interpretation_policy);
            }
            if ($period->isDirty('employee_portal_policy')) {
                if ($period->exists && $period->getOriginal('status') !== PeriodStatus::Draft) {
                    throw ValidationException::withMessages(['employee_portal_policy' => 'Kebijakan portal pegawai hanya dapat diubah pada draf.']);
                }
                $period->employee_portal_policy = EmployeePortalPolicy::normalize($period->employee_portal_policy);
            }
            foreach (['scope_unit_ids' => OrganizationalUnit::class, 'scope_employee_ids' => Employee::class] as $field => $model) {
                if (! $period->isDirty($field)) {
                    continue;
                }
                $ids = array_values(array_diff(array_unique(array_map('intval', $period->getAttribute($field) ?? [])), array_map('intval', $period->getOriginal($field) ?? [])));
                if ($model::whereKey($ids)->where('active', true)->orderBy('id')->lockForUpdate()->get(['id'])->count() !== count($ids)) {
                    throw ValidationException::withMessages([$field => 'Cakupan baru hanya boleh menggunakan master data aktif.']);
                }
            }
        });
    }

    public function processedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function publishedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function approvalSubmittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approval_submitted_by');
    }

    public function scoringPolicy(): BelongsTo
    {
        return $this->belongsTo(ScoringPolicy::class);
    }

    public function participants(): HasMany
    {
        return $this->hasMany(PeriodEmployee::class);
    }

    public function instrumentRules(): HasMany
    {
        return $this->hasMany(PeriodInstrumentRule::class);
    }

    public function participantPlans(): HasMany
    {
        return $this->hasMany(ParticipantPlan::class);
    }

    public function scopeReleased(Builder $query): Builder
    {
        return $query->whereIn('status', [PeriodStatus::Published->value, PeriodStatus::Archived->value])
            ->where('result_validity', ResultValidity::Normal->value);
    }

    public function isReleased(): bool
    {
        return $this->result_validity === ResultValidity::Normal
            && in_array($this->status, [PeriodStatus::Published, PeriodStatus::Archived], true);
    }

    public function replacementPeriod(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replacement_period_id');
    }

    public function scopeVisibleTo(Builder $query, User $actor): Builder
    {
        return $actor->scope_unit_id === null ? $query : $query->whereHas('participants', fn (Builder $people): Builder => $actor->limitParticipantUnits($people));
    }

    public function frozenCategories(?User $actor = null): array
    {
        $categories = [];
        foreach (($actor ? $actor->limitParticipantUnits($this->participants()->getQuery()) : $this->participants()->getQuery())->lazyById(500) as $participant) {
            foreach ($participant->scoringConfiguration($this)['categories'] as $id => $category) {
                $categories[$id] ??= $category;
            }
        }

        return $categories;
    }

    public function acceptsResponses(): bool
    {
        $now = now();

        return $this->status === PeriodStatus::Open && $this->starts_at <= $now && $this->ends_at > $now;
    }
}
