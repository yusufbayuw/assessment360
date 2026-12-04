<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Employee extends MasterRecord
{
    use HasFactory;

    protected $fillable = ['employee_number', 'full_name', 'organizational_unit_id', 'position_id', 'supervisor_id', 'employment_status', 'photo_path', 'active'];

    protected static function booted(): void
    {
        parent::booted();
        static::saving(fn (self $employee) => $employee->validateHierarchy('supervisor_id'));
    }

    public function organizationalUnit(): BelongsTo
    {
        return $this->belongsTo(OrganizationalUnit::class);
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }

    public function participantPlans(): HasMany
    {
        return $this->hasMany(ParticipantPlan::class);
    }

    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supervisor_id');
    }
}
