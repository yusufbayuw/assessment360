<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Employee extends MasterRecord
{
    use HasFactory;

    protected $fillable = ['employee_number', 'full_name', 'organizational_unit_id', 'position_id', 'supervisor_id', 'employment_status', 'photo_path', 'active'];

    protected static function booted(): void
    {
        parent::booted();
        static::saving(function (self $employee): void {
            $employee->validateHierarchy('supervisor_id');
            $employee->validateActiveReference('supervisor_id', self::class);
            $employee->validateActiveReference('organizational_unit_id', OrganizationalUnit::class);
            $employee->validateActiveReference('position_id', Position::class);
        });
    }

    public function portalAccount(): HasOne
    {
        return $this->hasOne(EmployeePortalAccount::class);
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
