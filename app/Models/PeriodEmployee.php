<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PeriodEmployee extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['identity_snapshot' => 'array', 'frozen_configuration' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $participant): void {
            if ($participant->isDirty(['frozen_configuration', 'identity_snapshot', 'employee_id', 'position_id', 'organizational_unit_id', 'assessment_period_id'])) {
                throw new \DomainException('Konfigurasi peserta periode telah dibekukan.');
            }
        });
    }

    public function scoringConfiguration(AssessmentPeriod $period): array
    {
        return $this->frozen_configuration ?? $period->frozen_scoring_policy ?? ['engine' => 1, 'missing_policy' => 'strict', 'categories' => []];
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(AssessmentPeriod::class, 'assessment_period_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
