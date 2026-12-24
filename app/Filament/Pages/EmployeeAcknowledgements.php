<?php

namespace App\Filament\Pages;

use App\Models\AggregateResult;
use App\Models\ApplicationSetting;
use App\Models\AssessmentPeriod;
use App\Services\Assessment\EmployeePortal;
use App\Services\Assessment\EmployeePortalPolicy;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class EmployeeAcknowledgements extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Konfirmasi Hasil Pegawai';

    protected static string|\UnitEnum|null $navigationGroup = 'Hasil dan Evaluasi';

    protected static ?int $navigationSort = 315;

    protected string $view = 'filament.pages.operations-table';

    public static function canAccess(): bool
    {
        return EmployeePortal::canManage(Auth::guard('web')->user()) && EmployeePortal::available();
    }

    public function table(Table $table): Table
    {
        abort_unless(static::canAccess(), 403);

        return $table->stackedOnMobile()->query(EmployeePortal::results()->with(['participant.employee.portalAccount', 'period', 'acknowledgement']))
            ->heading('Penerimaan hasil dan klarifikasi')
            ->description('Akun pegawai berlaku untuk seluruh periode yang mengaktifkan portal. Konfirmasi tidak mengubah skor atau status publikasi.')
            ->headerActions([
                Action::make('portal')->label('Buka Portal Pegawai')->url(route('employee-portal.home'))->openUrlInNewTab(),
            ])
            ->columns([
                TextColumn::make('participant.identity_snapshot.name')->label('Pegawai')->wrap()
                    ->description(fn (AggregateResult $record): string => $record->participant->employee->employee_number)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('participant', fn (Builder $people): Builder => $people->where('identity_snapshot->name', 'like', '%'.$search.'%')->orWhereHas('employee', fn (Builder $employee): Builder => $employee->where('employee_number', 'like', '%'.$search.'%')))),
                TextColumn::make('period.name')->label('Periode')->searchable()->wrap()
                    ->description(fn (AggregateResult $record): string => EmployeePortalPolicy::MODES[$record->period->employee_portal_policy['confirmation']]),
                TextColumn::make('account')->label('Akun')->state(fn (AggregateResult $record): string => ! $record->participant->employee->active ? 'Pegawai nonaktif' : match (true) {
                    $record->participant->employee->portalAccount === null => 'Belum dibuat',
                    ! $record->participant->employee->portalAccount->active => 'Dicabut',
                    $record->participant->employee->portalAccount->must_change_password => 'Kata sandi sementara',
                    default => 'Aktif',
                })->badge()->color(fn (string $state): string => match ($state) {
                    'Aktif' => 'success',
                    'Kata sandi sementara' => 'warning',
                    'Dicabut', 'Pegawai nonaktif' => 'danger',
                    default => 'gray',
                }),
                TextColumn::make('confirmation')->label('Konfirmasi')->state(fn (AggregateResult $record): string => EmployeePortal::status($record))->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Dikonfirmasi', 'Klarifikasi selesai' => 'success',
                        'Menunggu klarifikasi', 'Tenggat terlewati' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('deadline')->label('Tenggat')->state(fn (AggregateResult $record) => EmployeePortalPolicy::deadline($record->period))->dateTime('d/m/Y H:i', timezone: ApplicationSetting::current()->timezone)->placeholder('—'),
                TextColumn::make('acknowledgement.confirmed_at')->label('Dikonfirmasi pada')->dateTime('d/m/Y H:i', timezone: ApplicationSetting::current()->timezone)->placeholder('—'),
            ])->filters([
                SelectFilter::make('assessment_period_id')->label('Periode')->options(fn (): array => AssessmentPeriod::whereIn('id', EmployeePortal::results()->select('assessment_period_id'))->orderBy('name')->pluck('name', 'id')->all()),
            ])->recordActions([
                ActionGroup::make([
                    Action::make('reset')->label('Buat / Reset Akun')
                        ->visible(fn (AggregateResult $record): bool => $record->participant->employee->active)
                        ->authorize(fn (): bool => static::canAccess())
                        ->modalSubmitActionLabel('Simpan akun')
                        ->modalDescription('Berikan kata sandi sementara secara pribadi kepada pegawai. Reset membatalkan semua sesi pegawai pada seluruh periode; pegawai wajib mengganti kata sandi sebelum melihat hasil.')
                        ->schema([
                            TextInput::make('password')->label('Kata sandi sementara')->password()->required()->minLength(12)->maxLength(72)->confirmed(),
                            TextInput::make('password_confirmation')->label('Ulangi kata sandi')->password()->required(),
                        ])->action(function (AggregateResult $record, array $data, EmployeePortal $portal): void {
                            $portal->reset(Auth::guard('web')->user(), $record->id, $data['password']);
                            Notification::make()->success()->title('Akun pegawai siap digunakan')->send();
                        }),
                    Action::make('revoke')->label('Cabut Akun')->color('danger')->requiresConfirmation()
                        ->modalDescription('Akses pegawai untuk semua periode akan dicabut. Konfirmasi yang sudah tercatat tetap tersimpan.')
                        ->visible(fn (AggregateResult $record): bool => $record->participant->employee->portalAccount?->active ?? false)
                        ->authorize(fn (): bool => static::canAccess())
                        ->action(function (AggregateResult $record, EmployeePortal $portal): void {
                            $portal->revoke(Auth::guard('web')->user(), $record->id);
                            Notification::make()->success()->title('Akses dicabut')->send();
                        }),
                    Action::make('detail')->label('Tanggapan')->color('gray')
                        ->visible(fn (AggregateResult $record): bool => $record->acknowledgement !== null)
                        ->authorize(fn (): bool => static::canAccess())
                        ->schema(fn (AggregateResult $record): array => [
                            TextEntry::make('status')->label('Status')->state(EmployeePortal::status($record)),
                            TextEntry::make('response')->label('Tanggapan pegawai')->state($record->acknowledgement?->response)->placeholder('Tidak ada tanggapan'),
                            TextEntry::make('resolution')->label('Klarifikasi SDM')->state($record->acknowledgement?->resolution)->placeholder('—'),
                        ])->modalSubmitAction(false)->modalCancelActionLabel('Tutup'),
                    Action::make('resolve')->label('Selesaikan Klarifikasi')->modalSubmitActionLabel('Simpan klarifikasi')
                        ->visible(fn (AggregateResult $record): bool => $record->period->isReleased() && $record->acknowledgement?->clarification_requested && $record->acknowledgement->resolved_at === null)
                        ->authorize(fn (): bool => static::canAccess())
                        ->schema([
                            TextEntry::make('response')->label('Permintaan pegawai')->state(fn (AggregateResult $record) => $record->acknowledgement?->response),
                            Textarea::make('resolution')->label('Klarifikasi SDM')->required()->maxLength(2000)->helperText('Jangan mengungkap identitas penilai, jawaban individu, atau skor yang tidak dirilis.'),
                        ])->action(function (AggregateResult $record, array $data, EmployeePortal $portal): void {
                            $portal->resolve(Auth::guard('web')->user(), $record->id, $data['resolution']);
                            Notification::make()->success()->title('Klarifikasi selesai')->send();
                        }),
                ])->label('Aksi pegawai')->button()->color('gray'),
            ])->defaultSort('id', 'desc')->emptyStateHeading('Belum ada hasil terpublikasi dengan portal aktif');
    }
}
