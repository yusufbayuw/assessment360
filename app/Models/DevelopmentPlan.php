<?php

namespace App\Models;

use App\Enums\PeriodStatus;
use App\Services\Assessment\AdministrativeMasterData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DevelopmentPlan extends Model
{
    public const array STATUSES = ['planned' => 'Direncanakan', 'in_progress' => 'Sedang Berjalan', 'completed' => 'Selesai', 'cancelled' => 'Dibatalkan'];

    protected $fillable = ['period_employee_id', 'created_by', 'title', 'objective', 'activities', 'target_date', 'status', 'responsible_employee_id'];

    protected function casts(): array
    {
        return ['activities' => 'array', 'target_date' => 'immutable_date'];
    }

    protected static function booted(): void
    {
        static::saving(function (self $plan): void {
            if ($plan->isDirty('responsible_employee_id')) {
                $employee = $plan->responsible_employee_id === null ? null : Employee::whereKey($plan->responsible_employee_id)->where('active', true)->first();
                if ($plan->responsible_employee_id !== null && $employee === null) {
                    throw ValidationException::withMessages(['responsible_employee_id' => 'Pilih penanggung jawab dari pegawai aktif.']);
                }
                $plan->responsible_name = $employee?->full_name;
            }
            if ($plan->isDirty('activities')) {
                $plan->normalizeActivities();
            }
        });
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

    public function activityTypeOptions(): array
    {
        $active = $options = AdministrativeMasterData::options('development');
        foreach ($this->activities ?? [] as $activity) {
            $code = $activity['type'];
            $options[$code] = self::storedActivityLabel($activity).(isset($active[$code]) ? '' : ' (tidak tersedia untuk aktivitas baru)');
        }

        return $options;
    }

    private static function storedActivityLabel(array $activity): string
    {
        return $activity['type_label'] ?? AdministrativeMasterData::DEFAULTS['development'][$activity['type']] ?? $activity['type'];
    }

    private function normalizeActivities(): void
    {
        $data = Validator::make(['activities' => $this->activities], [
            'activities' => ['required', 'array', 'min:1', 'max:30'],
            'activities.*.type' => ['required', 'string', 'max:40'],
            'activities.*.activity' => ['required', 'string', 'max:255'],
            'activities.*.target' => ['required', 'date'],
            'activities.*.status' => ['required', Rule::in(array_keys(self::STATUSES))],
        ])->validate()['activities'];
        $options = AdministrativeMasterData::options('development');
        $previous = collect($this->getOriginal('activities') ?? [])->groupBy('type');
        $used = [];
        $activities = [];
        foreach ($data as $activity) {
            $code = $activity['type'];
            $used[$code] = ($used[$code] ?? 0) + 1;
            $old = $previous->get($code);
            if (! isset($options[$code]) && $used[$code] > ($old?->count() ?? 0)) {
                throw ValidationException::withMessages(['activities' => 'Pilih jenis aktivitas yang masih tersedia untuk kegiatan baru.']);
            }
            $activity['type_label'] = $old?->first() ? self::storedActivityLabel($old->first()) : $options[$code];
            $activities[] = $activity;
        }
        $this->activities = $activities;
    }

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'responsible_employee_id');
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(PeriodEmployee::class, 'period_employee_id');
    }
}
