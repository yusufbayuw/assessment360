<?php

namespace App\Models;

use App\Enums\PeriodStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class DevelopmentPlan extends Model
{
    public const array STATUSES = ['planned' => 'Direncanakan', 'in_progress' => 'Sedang Berjalan', 'completed' => 'Selesai', 'cancelled' => 'Dibatalkan'];

    protected $fillable = ['period_employee_id', 'created_by', 'title', 'objective', 'activities', 'target_date', 'status'];

    protected function casts(): array
    {
        return ['activities' => 'array', 'target_date' => 'immutable_date'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $plan): void {
            if (! in_array($plan->participant?->period?->status, [PeriodStatus::Published, PeriodStatus::Archived], true)) {
                throw ValidationException::withMessages(['period_employee_id' => 'Pilih pegawai dari periode yang dipublikasikan.']);
            }
        });
        static::updating(function (self $plan): void {
            if ($plan->isDirty(['period_employee_id', 'created_by'])) {
                throw new \DomainException('Pemilik dan riwayat tindak lanjut bersifat tetap.');
            }
        });
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(PeriodEmployee::class, 'period_employee_id');
    }
}
