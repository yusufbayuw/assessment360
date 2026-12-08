<?php

namespace App\Filament\Resources;

use App\Enums\PeriodStatus;
use App\Filament\Pages\IssueReviewerAccounts;
use App\Filament\Resources\Pages\ConfigureParticipants;
use App\Filament\Resources\Pages\ManageAssessmentPeriods;
use App\Models\ApplicationSetting;
use App\Models\AssessmentPeriod;
use App\Models\AuditEntry;
use App\Models\Employee;
use App\Models\InstrumentVersion;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\ReviewerCategory;
use App\Services\Assessment\PeriodLifecycle;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AssessmentPeriodResource extends Resource
{
    protected static ?string $model = AssessmentPeriod::class;

    protected static ?string $modelLabel = 'Periode Penilaian';

    protected static ?int $navigationSort = 140;

    protected static string|\UnitEnum|null $navigationGroup = 'Persiapan Penilaian';

    public static function form(Schema $schema): Schema
    {
        $timezone = ApplicationSetting::current()->timezone;

        return $schema->components([
            TextInput::make('name')->label('Nama Periode')->maxLength(255)->unique(ignoreRecord: true)->required(),
            Textarea::make('description')->label('Deskripsi')->maxLength(4000),
            TextInput::make('year')->label('Tahun')->integer()->minValue(2000)->maxValue(2200)->default(now($timezone)->year)->required(),
            DateTimePicker::make('starts_at')->label('Mulai')->timezone($timezone)->seconds(false)->required(),
            DateTimePicker::make('ends_at')->label('Tenggat')->timezone($timezone)->seconds(false)->after('starts_at')->required(),
            DateTimePicker::make('publish_not_before')->label('Publikasi Paling Awal')->timezone($timezone)->seconds(false)->afterOrEqual('ends_at'),
            Select::make('scope_unit_ids')->label('Unit Peserta')->multiple()->searchable()
                ->options(fn (): array => OrganizationalUnit::where('active', true)->orderBy('name')->pluck('name', 'id')->all()),
            Toggle::make('include_subunits')->label('Sertakan subunit aktif')->default(false)->helperText('Opsional: cakupan unit mencakup turunannya.'),
            Select::make('scope_employee_ids')->label('Pegawai Tambahan')->multiple()->searchable()
                ->getSearchResultsUsing(fn (string $search): array => Employee::where('active', true)->where('full_name', 'like', '%'.$search.'%')->limit(50)->pluck('full_name', 'id')->all())
                ->getOptionLabelsUsing(fn (array $values): array => Employee::whereKey($values)->pluck('full_name', 'id')->all())
                ->rules(['array']),
            Select::make('scoring_policy_id')->label('Template Pembobotan Default (opsional)')->relationship('scoringPolicy', 'name')->searchable()->preload()->exists('scoring_policies', 'id')
                ->helperText('Pilih satu template untuk mayoritas peserta. Kosongkan hanya jika seluruh peserta diatur khusus. Bobot dan minimum penilai berasal dari template ini.'),
            Repeater::make('rules')->label('Instrumen Default per Jabatan dan Kategori (opsional)')->helperText('Gunakan aturan ini jika versi instrumen belum dipilih pada template pembobotan atau konfigurasi peserta. Tidak perlu mengulang aturan yang sudah tercakup.')->defaultItems(0)->maxItems(300)->columns(3)->schema([
                Select::make('position_id')->label('Jabatan')->searchable()->required()
                    ->options(fn (): array => Position::where('active', true)->orderBy('name')->pluck('name', 'id')->all()),
                Select::make('reviewer_category_id')->label('Kategori Penilai')->searchable()->required()
                    ->options(fn (): array => ReviewerCategory::where('active', true)->orderBy('name')->pluck('name', 'id')->all()),
                Select::make('instrument_version_id')->label('Versi Instrumen')->searchable()->required()
                    ->options(fn (): array => InstrumentVersion::with('instrumentTemplate')->orderByDesc('id')->get()
                        ->mapWithKeys(fn (InstrumentVersion $version): array => [$version->id => $version->instrumentTemplate->name.' v'.$version->version])->all()),
            ]),
        ]);
    }

    public static function persist(array $data, ?AssessmentPeriod $record = null): AssessmentPeriod
    {
        return DB::transaction(function () use ($data, $record): AssessmentPeriod {
            $actor = Auth::guard('web')->user();
            $period = $record === null ? new AssessmentPeriod : AssessmentPeriod::lockForUpdate()->findOrFail($record->id);
            Gate::forUser($actor)->authorize($record === null ? 'create' : 'update', $record === null ? AssessmentPeriod::class : $period);
            $rules = Validator::make($data + ['rules' => []], [
                'rules' => ['present', 'array', 'max:300'],
                'rules.*.position_id' => ['required', 'exists:positions,id'],
                'rules.*.reviewer_category_id' => ['required', 'exists:reviewer_categories,id'],
                'rules.*.instrument_version_id' => ['required', 'exists:instrument_versions,id'],
            ])->validate()['rules'];

            $keys = collect($rules)->map(fn (array $rule): string => $rule['position_id'].':'.$rule['reviewer_category_id']);
            if ($keys->unique()->count() !== $keys->count()) {
                throw ValidationException::withMessages(['rules' => 'Pasangan jabatan dan kategori harus unik.']);
            }

            $existingKeys = $period->exists ? $period->instrumentRules()->get()->keyBy(fn ($rule): string => $rule->position_id.':'.$rule->reviewer_category_id) : collect();
            foreach ($rules as $rule) {
                if (! $existingKeys->has($rule['position_id'].':'.$rule['reviewer_category_id'])
                    && (! Position::whereKey($rule['position_id'])->where('active', true)->exists()
                        || ! ReviewerCategory::whereKey($rule['reviewer_category_id'])->where('active', true)->exists())) {
                    throw ValidationException::withMessages(['rules' => 'Aturan baru harus menggunakan jabatan dan kategori aktif.']);
                }
            }

            $period->fill($data)->save();
            $period->instrumentRules()->delete();
            $period->instrumentRules()->createMany($rules);
            AuditEntry::record($record === null ? 'period.created' : 'period.updated', $period, $actor);

            return $period;
        }, 3);
    }

    public static function table(Table $table): Table
    {
        $timezone = ApplicationSetting::current()->timezone;

        return $table->stackedOnMobile()->columns([
            TextColumn::make('name')->label('Periode')->searchable()->sortable(),
            TextColumn::make('year')->label('Tahun')->sortable(),
            TextColumn::make('starts_at')->label('Mulai')->dateTime('d M Y H:i', timezone: $timezone)->sortable()->wrap(),
            TextColumn::make('ends_at')->label('Tenggat')->dateTime('d M Y H:i', timezone: $timezone)->sortable()->wrap(),
            TextColumn::make('status')->label('Status')->badge()->sortable()->formatStateUsing(fn (PeriodStatus $state): string => $state->label())
                ->color(fn (PeriodStatus $state): string => match ($state) {
                    PeriodStatus::Open, PeriodStatus::Published => 'success',
                    PeriodStatus::Scheduled, PeriodStatus::Finalized => 'info',
                    PeriodStatus::Processing => 'warning',
                    default => 'gray',
                }),
        ])->filters([
            SelectFilter::make('status')->label('Status')->options(collect(PeriodStatus::cases())->mapWithKeys(fn (PeriodStatus $status): array => [$status->value => $status->label()])->all()),
        ])->recordActions([
            Action::make('configureParticipants')->label('Konfigurasi Peserta')->icon('heroicon-o-adjustments-horizontal')
                ->authorize('view')
                ->url(fn (AssessmentPeriod $record): string => self::getUrl('participants', ['period' => $record->id])),
            ActionGroup::make([
                EditAction::make()->mutateRecordDataUsing(fn (array $data, AssessmentPeriod $record): array => [...$data, 'rules' => $record->instrumentRules()->get()->toArray()])
                    ->using(fn (AssessmentPeriod $record, array $data): AssessmentPeriod => self::persist($data, $record)),
                Action::make('duplicate')->label('Duplikasi Periode')->icon('heroicon-o-document-duplicate')
                    ->authorize(fn (): bool => Gate::allows('create', AssessmentPeriod::class))
                    ->modalDescription('Salin cakupan aktif, referensi templat pembobotan, aturan instrumen, dan konfigurasi peserta yang masih sesuai. Tinjau kembali konfigurasi sebelum menjadwalkan. Akun, penugasan, hasil, dan jadwal publikasi lama tidak disalin.')
                    ->fillForm(fn (AssessmentPeriod $record): array => ['name' => mb_substr($record->name, 0, 235).' (Salinan)'])
                    ->schema([
                        TextInput::make('name')->label('Nama Periode Baru')->required()->maxLength(255)->unique('assessment_periods', 'name'),
                        DateTimePicker::make('starts_at')->label('Mulai')->timezone($timezone)->seconds(false)->required(),
                        DateTimePicker::make('ends_at')->label('Tenggat')->timezone($timezone)->seconds(false)->after('starts_at')->required(),
                    ])->action(function (AssessmentPeriod $record, array $data, Action $action): void {
                        $result = app(PeriodLifecycle::class)->duplicate(Auth::guard('web')->user(), $record->id, $data);
                        $skipped = $result['skipped_units'] + $result['skipped_employees'] + $result['skipped_rules'] + $result['skipped_plans'];
                        $notice = Notification::make()->title('Periode baru dibuat sebagai draf')
                            ->body($skipped > 0
                                ? "Dilewati: {$result['skipped_units']} unit, {$result['skipped_employees']} pegawai, {$result['skipped_rules']} aturan, {$result['skipped_plans']} konfigurasi. Tinjau kembali sebelum menjadwalkan."
                                : 'Konfigurasi disalin. Tinjau peserta dan templat sebelum menjadwalkan.');
                        ($skipped > 0 ? $notice->warning()->persistent() : $notice->success())->send();
                        $action->getLivewire()->redirect(self::getUrl('participants', ['period' => $result['period']->id]));
                    }),
                Action::make('schedule')->label('Jadwalkan')->authorize('transition')->requiresConfirmation()
                    ->modalDescription('Konfigurasi, peserta, dan versi instrumen akan dibekukan. Periksa kesiapan sebelum melanjutkan.')
                    ->modalContent(fn (AssessmentPeriod $record) => view('filament.configuration-readiness', [
                        'readiness' => app(PeriodLifecycle::class)->configurationReadiness(Auth::guard('web')->user(), $record),
                        'period' => $record,
                    ]))
                    ->visible(fn (AssessmentPeriod $record): bool => $record->status === PeriodStatus::Draft)
                    ->action(fn (AssessmentPeriod $record) => app(PeriodLifecycle::class)->schedule(Auth::guard('web')->user(), $record->id)),
                Action::make('returnToDraft')->label('Kembalikan ke Draf')->color('warning')->icon('heroicon-o-arrow-uturn-left')
                    ->authorize('transition')
                    ->visible(fn (AssessmentPeriod $record): bool => in_array($record->status, [PeriodStatus::Scheduled, PeriodStatus::Open], true) && $record->ends_at > now())
                    ->schema([
                        Select::make('reason')->label('Alasan')->options(PeriodLifecycle::DEADLINE_REASONS)->required(),
                        Checkbox::make('confirmed')->label('Saya memahami penugasan yang belum disentuh akan dihapus dan perlu dibuat ulang. Akun penilai tetap ada.')->accepted()->required(),
                    ])
                    ->modalDescription('Hanya tersedia sebelum ada draf atau jawaban terkirim. Versi instrumen yang pernah dibekukan tetap beku. Setelah memperbaiki konfigurasi, jadwalkan kembali dan buat ulang mapping.')
                    ->action(fn (AssessmentPeriod $record, array $data) => app(PeriodLifecycle::class)->returnToDraft(Auth::guard('web')->user(), $record->id, $data['reason'])),
                Action::make('issueReviewers')->label('Terbitkan Akun Penilai')->icon('heroicon-o-user-plus')
                    ->visible(fn (AssessmentPeriod $record): bool => IssueReviewerAccounts::canAccess()
                        && in_array($record->status, [PeriodStatus::Scheduled, PeriodStatus::Open], true) && $record->ends_at > now())
                    ->url(fn (AssessmentPeriod $record): string => IssueReviewerAccounts::getUrl(['period' => $record->id])),
                Action::make('extend')->label('Perpanjang / Buka Kembali')->authorize('transition')
                    ->visible(fn (AssessmentPeriod $record): bool => in_array($record->status, [PeriodStatus::Scheduled, PeriodStatus::Open, PeriodStatus::Closed], true))
                    ->schema([
                        DateTimePicker::make('deadline')->label('Tenggat Baru')->timezone($timezone)->seconds(false)->required(),
                        Select::make('reason')->label('Alasan')->options(PeriodLifecycle::DEADLINE_REASONS)->required(),
                    ])->action(fn (AssessmentPeriod $record, array $data) => app(PeriodLifecycle::class)->changeDeadline(
                        Auth::guard('web')->user(), $record->id, CarbonImmutable::parse($data['deadline'], 'UTC'), $data['reason'],
                    )),
                Action::make('archive')->label('Arsipkan')->authorize('transition')->requiresConfirmation()
                    ->visible(fn (AssessmentPeriod $record): bool => $record->status === PeriodStatus::Published)
                    ->action(fn (AssessmentPeriod $record) => app(PeriodLifecycle::class)->archive(Auth::guard('web')->user(), $record->id)),
            ])->label('Aksi lainnya')->button()->color('gray'),
        ])->defaultSort('starts_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ManageAssessmentPeriods::route('/'), 'participants' => ConfigureParticipants::route('/{period}/participants')];
    }
}
