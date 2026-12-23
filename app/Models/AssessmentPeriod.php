<?php

namespace App\Models;

use App\Enums\PeriodStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class AssessmentPeriod extends Model
{
    protected $fillable = ['name', 'description', 'year', 'starts_at', 'ends_at', 'scope_unit_ids', 'scope_employee_ids', 'scoring_policy_id', 'publish_not_before', 'include_subunits'];

    protected $attributes = ['status' => 'draft', 'scope_unit_ids' => '[]', 'scope_employee_ids' => '[]'];

    protected function casts(): array
    {
        return [
            'status' => PeriodStatus::class,
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'scope_unit_ids' => 'array',
            'include_subunits' => 'boolean',
            'scope_employee_ids' => 'array',
            'frozen_scoring_policy' => 'array',
            'publish_not_before' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $period): void {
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
