<?php

namespace App\Filament\Widgets;

use App\Enums\PeriodStatus;
use App\Models\AssessmentPeriod;
use App\Services\Assessment\CompletionMonitoring;
use App\Services\Assessment\WorkspacePeriod;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;

class MonitoringOverview extends StatsOverviewWidget
{
    protected ?string $heading = 'Monitoring Pengisian';

    protected int|array|null $columns = ['default' => 2, 'md' => 3];

    protected ?string $pollingInterval = '60s';

    #[Locked]
    public ?int $periodId = null;

    public static function canView(): bool
    {
        return CompletionMonitoring::allowed(Auth::guard('web')->user());
    }

    protected function getStats(): array
    {
        abort_unless(static::canView(), 403);
        $period = $this->periodId !== null
            ? AssessmentPeriod::visibleTo(Auth::guard('web')->user())->where('status', '!=', PeriodStatus::Draft->value)->findOrFail($this->periodId)
            : WorkspacePeriod::operational()->visibleTo(Auth::guard('web')->user())->first();
        if ($period === null) {
            return [Stat::make('Periode', 'Belum tersedia')];
        }
        $data = app(CompletionMonitoring::class)->summary(Auth::guard('web')->user(), $period);
        $minutes = $data['remaining_minutes'];
        $remaining = $minutes >= 1440 ? intdiv($minutes, 1440).' hari' : ($minutes >= 60 ? intdiv($minutes, 60).' jam' : "{$minutes} menit");

        return [
            Stat::make('Pegawai Peserta', $data['participants'])->description($period->name)->icon('heroicon-o-user-group'),
            Stat::make('Akun Penilai', $data['reviewers'])->icon('heroicon-o-identification'),
            Stat::make('Penugasan', $data['assignments'])->description($data['incomplete'].' belum selesai')->icon('heroicon-o-clipboard-document-list'),
            Stat::make('Selesai', $data['complete'])->description(number_format($data['percentage'], 1, ',', '.').'%')->color('success'),
            Stat::make('Kelompok di Bawah Ambang', $data['below_threshold'])->description('Kategori berbobot · minimum penilai')->color($data['below_threshold'] > 0 ? 'warning' : 'success')->icon('heroicon-o-shield-check'),
            Stat::make('Sisa Waktu', $remaining)->icon('heroicon-o-clock'),
        ];
    }
}
