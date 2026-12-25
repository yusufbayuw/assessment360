<?php

namespace App\Filament\Resources;

use App\Enums\PeriodStatus;
use App\Enums\PublicationApprovalPolicy;
use App\Enums\ResultValidity;
use App\Filament\Pages\IssueReviewerAccounts;
use App\Filament\Resources\Pages\ConfigureParticipants;
use App\Filament\Resources\Pages\ManageAssessmentPeriods;
use App\Filament\Support\ReadOnlyPresentation;
use App\Models\ApplicationSetting;
use App\Models\AssessmentPeriod;
use App\Models\AuditEntry;
use App\Models\Employee;
use App\Models\InstrumentVersion;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\ReviewerCategory;
use App\Services\Assessment\AdministrativeMasterData;
use App\Services\Assessment\EmployeePortalPolicy;
use App\Services\Assessment\PeriodLifecycle;
use App\Services\Assessment\ResultInterpretationPolicy;
use App\Services\Assessment\RetentionReview;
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
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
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
            Section::make('Konfigurasi Dasar')->columns(2)->columnSpanFull()->schema([
                TextInput::make('name')
                    ->helperText('Nama periode yang membedakan siklus penilaian.')
                    ->hintIcon('heroicon-o-information-circle', 'Wajib dan unik, maksimal 255 karakter. Ditampilkan pada dashboard, portal, surat dan laporan. Gunakan nama yang memudahkan pemilihan periode.')->label('Nama Periode')->maxLength(255)->unique(ignoreRecord: true)->required(),
                Textarea::make('description')
                    ->helperText('Opsional, jelaskan tujuan atau cakupan siklus.')
                    ->hintIcon('heroicon-o-information-circle', 'Maksimal 4.000 karakter. Deskripsi memberikan konteks periode, termasuk bagi penilai; tidak mengubah aturan skor atau batas akses. Jangan cantumkan informasi rahasia.')->label('Deskripsi')->maxLength(4000),
                TextInput::make('year')
                    ->helperText('Tahun referensi administratif.')
                    ->hintIcon('heroicon-o-information-circle', 'Bilangan bulat 2000–2200. Digunakan untuk mengelompokkan periode, bukan untuk membuka atau menutup pengisian; waktu aktual ditentukan oleh Mulai dan Tenggat.')->label('Tahun')->integer()->minValue(2000)->maxValue(2200)->default(now($timezone)->year)->required(),
                DateTimePicker::make('starts_at')
                    ->helperText('Waktu mulai pengisian.')
                    ->hintIcon('heroicon-o-information-circle', 'Gunakan zona waktu tampilan aplikasi. Harus lebih awal dari tenggat. Jadwal membuka periode otomatis ketika waktunya tiba; akun yang masih berlaku baru dapat mengisi saat periode terbuka.')->label('Mulai')->timezone($timezone)->seconds(false)->required(),
                DateTimePicker::make('ends_at')
                    ->helperText('Waktu terakhir penilaian dapat dikirim.')
                    ->hintIcon('heroicon-o-information-circle', 'Harus setelah waktu mulai dan masih di masa depan saat penjadwalan. Sistem menutup periode otomatis dan menolak perubahan jawaban setelah tenggat, meskipun scheduler terlambat.')->label('Tenggat')->timezone($timezone)->seconds(false)->after('starts_at')->required(),
                Select::make('scope_unit_ids')
                    ->helperText('Pilih unit dengan pegawai yang akan dinilai.')
                    ->hintIcon('heroicon-o-information-circle', 'Pilih unit aktif. Cakupan menghasilkan peserta dari pegawai aktif dengan unit dan jabatan aktif. Gabungkan dengan pegawai tambahan bila perlu. Daftar peserta dibekukan saat penjadwalan.')->label('Unit Peserta')->multiple()->searchable()
                    ->options(fn (): array => OrganizationalUnit::where('active', true)->orderBy('name')->pluck('name', 'id')->all()),
                Toggle::make('include_subunits')
                    ->hintIcon('heroicon-o-information-circle', 'Aktif berarti cakupan unit yang dipilih juga mencakup unit turunannya yang memenuhi syarat aktif. Tidak menambah unit di luar hierarki. Berlaku saat penyusunan cakupan sebelum snapshot peserta dibekukan.')->label('Sertakan subunit aktif')->default(false)->helperText('Opsional: cakupan unit mencakup turunannya.'),
                Select::make('scope_employee_ids')
                    ->helperText('Tambahkan peserta tertentu di luar pilihan unit.')
                    ->hintIcon('heroicon-o-information-circle', 'Pilih pegawai aktif yang memiliki unit dan jabatan aktif. Pilihan digabung dengan cakupan unit tanpa duplikasi. Peserta yang dipilih di sini ikut dinilai, bukan otomatis menjadi penilai.')->label('Pegawai Tambahan')->multiple()->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => Employee::where('active', true)->where('full_name', 'like', '%'.$search.'%')->limit(50)->pluck('full_name', 'id')->all())
                    ->getOptionLabelsUsing(fn (array $values): array => Employee::whereKey($values)->pluck('full_name', 'id')->all())
                    ->rules(['array']),
                Select::make('scoring_policy_id')
                    ->hintIcon('heroicon-o-information-circle', 'Template menjadi konfigurasi bagi peserta tanpa override khusus. Boleh kosong hanya jika seluruh peserta memiliki konfigurasi sendiri. Kategori, bobot, minimum, anonimitas dan versi yang berlaku disalin ke snapshot saat periode dijadwalkan.')->label('Template Pembobotan Default (opsional)')->relationship('scoringPolicy', 'name')->searchable()->preload()->exists('scoring_policies', 'id')
                    ->helperText('Pilih satu template untuk mayoritas peserta. Kosongkan hanya jika seluruh peserta diatur khusus. Bobot dan minimum penilai berasal dari template ini.'),
            ]),
            Section::make('Instrumen Khusus Jabatan dan Kategori')
                ->description('Opsional jika versi instrumen sudah tercakup dalam template atau konfigurasi peserta.')
                ->collapsible()->collapsed()->columnSpanFull()->schema([
                    Repeater::make('rules')
                        ->hintIcon('heroicon-o-information-circle', 'Maksimal 300 aturan unik berdasarkan pasangan jabatan dan kategori aktif. Digunakan ketika kategori pada konfigurasi peserta tidak menetapkan versi instrumen sendiri. Kategori berbobot positif wajib memiliki instrumen yang valid saat penjadwalan.')->label('Instrumen Default per Jabatan dan Kategori (opsional)')->helperText('Gunakan aturan ini jika versi instrumen belum dipilih pada template pembobotan atau konfigurasi peserta. Tidak perlu mengulang aturan yang sudah tercakup.')->defaultItems(0)->maxItems(300)->columns(3)->schema([
                            Select::make('position_id')
                                ->helperText('Jabatan peserta yang menerima instrumen.')
                                ->hintIcon('heroicon-o-information-circle', 'Aturan berlaku bagi jabatan pegawai yang dinilai, bukan jabatan penilai. Pasangan jabatan dan kategori hanya boleh ditetapkan satu kali.')->label('Jabatan')->searchable()->required()
                                ->options(fn (): array => Position::where('active', true)->orderBy('name')->pluck('name', 'id')->all()),
                            Select::make('reviewer_category_id')
                                ->helperText('Kategori penilai untuk jabatan tersebut.')
                                ->hintIcon('heroicon-o-information-circle', 'Pilih kategori aktif yang digunakan dalam konfigurasi pembobotan. Kategori dan jabatan menentukan instrumen default; instrumen eksplisit pada konfigurasi peserta lebih diutamakan.')->label('Kategori Penilai')->searchable()->required()
                                ->options(fn (): array => ReviewerCategory::where('active', true)->orderBy('name')->pluck('name', 'id')->all()),
                            Select::make('instrument_version_id')
                                ->helperText('Pilih versi kuesioner untuk pasangan ini.')
                                ->hintIcon('heroicon-o-information-circle', 'Versi harus memiliki definisi valid dan tidak sedang memiliki draf penyuntingan saat dijadwalkan. Setelah digunakan dalam snapshot, versi dibekukan agar penilaian konsisten.')->label('Versi Instrumen')->searchable()->required()
                                ->options(fn (): array => InstrumentVersion::with('instrumentTemplate')->orderByDesc('id')->get()
                                    ->mapWithKeys(fn (InstrumentVersion $version): array => [$version->id => $version->instrumentTemplate->name.' v'.$version->version])->all()),
                        ]),
                ]),
            Section::make('Interpretasi Hasil (opsional)')->description('Tetapkan standar pelaporan sebelum periode dijadwalkan. Kosongkan predikat dan target jika organisasi belum menetapkannya.')
                ->statePath('result_interpretation_policy')->collapsible()->collapsed()->columnSpanFull()->schema([
                    Repeater::make('bands')->label('Predikat berdasarkan skor agregat')->defaultItems(0)->maxItems(20)->reorderable(false)
                        ->helperText('Batas bawah inklusif; rentang berakhir sebelum batas berikutnya. Mulai dari 0. Contoh: 0, 60, 80. Nama dan batas harus unik.')
                        ->columns(2)->schema([
                            TextInput::make('minimum_score')->label('Skor mulai dari')->numeric()->minValue(0)->maxValue(100)->step(0.01)->required(),
                            TextInput::make('label')->label('Nama predikat')->maxLength(80)->required(),
                        ]),
                    TextInput::make('target')->label('Target skor (0–100)')->numeric()->minValue(0)->maxValue(100)->step(0.01)
                        ->helperText('Opsional. Hanya skor agregat valid yang dibandingkan; bukan keputusan lulus/gagal otomatis.'),
                    Select::make('self_comparison')->label('Pembanding penilaian diri')->options(ResultInterpretationPolicy::SELF_COMPARISONS)->default('overall')->required()
                        ->helperText('Penilai lain menggunakan rata-rata berbobot kategori non-diri dengan skor valid; tidak menghitung ulang skor agregat.'),
                    TextInput::make('unit_minimum')->label('Minimum peserta rekap unit')->integer()->minValue(ResultInterpretationPolicy::MINIMUM_UNIT_SIZE)->maxValue(10000)->default(ResultInterpretationPolicy::MINIMUM_UNIT_SIZE)->required()
                        ->helperText('Minimal 3. Semua skor unit harus tersedia dan sebanding. Tidak melonggarkan kerahasiaan.'),
                ]),
            Section::make('Portal Pegawai dan Konfirmasi Hasil')->description('Opsional. Pegawai hanya dapat mengakses hasil sendiri setelah publikasi. Kebijakan dibekukan saat periode dijadwalkan.')
                ->statePath('employee_portal_policy')->collapsible()->collapsed()->columnSpanFull()->schema([
                    Toggle::make('enabled')->label('Aktifkan portal pegawai')->default(false)->live(),
                    Select::make('confirmation')->label('Konfirmasi penerimaan')->options(EmployeePortalPolicy::MODES)->default('none')->required()->live()
                        ->visible(fn ($get): bool => (bool) $get('enabled'))
                        ->helperText('Konfirmasi menyatakan penerimaan hasil, bukan persetujuan skor. Tidak menahan publikasi.'),
                    Toggle::make('allow_response')->label('Izinkan tanggapan dan permintaan klarifikasi')->default(false)
                        ->visible(fn ($get): bool => $get('enabled') && $get('confirmation') !== 'none'),
                    TextInput::make('deadline_days')->label('Tenggat konfirmasi (hari sejak publikasi)')->integer()->minValue(1)->maxValue(365)
                        ->visible(fn ($get): bool => $get('enabled') && $get('confirmation') !== 'none')
                        ->helperText('Kosong berarti tanpa tenggat. Setelah tenggat, hasil tetap dapat dibaca.'),
                ]),
            Section::make('Kebijakan dan Waktu Publikasi')
                ->description(function (Get $get, ?AssessmentPeriod $record): string {
                    $value = $get('publication_policy');
                    $policy = $value instanceof PublicationApprovalPolicy ? $value : PublicationApprovalPolicy::tryFrom((string) $value);

                    return 'Kebijakan publikasi: '.($policy ?? $record?->publication_policy ?? PublicationApprovalPolicy::MakerChecker)->label();
                })
                ->collapsible()->collapsed()->columnSpanFull()->schema([
                    DateTimePicker::make('publish_not_before')
                        ->helperText('Opsional, waktu paling awal untuk menyetujui publikasi.')
                        ->hintIcon('heroicon-o-information-circle', 'Harus sama dengan atau setelah tenggat. Mengisi tanggal ini menunda persetujuan publikasi hingga waktu tersebut; hasil tetap harus diproses dan disetujui manual. Kosong bukan berarti publikasi otomatis.')->label('Publikasi Paling Awal')->timezone($timezone)->seconds(false)->afterOrEqual('ends_at'),
                    Select::make('publication_policy')->label('Kebijakan Persetujuan Publikasi')
                        ->options(collect(PublicationApprovalPolicy::cases())->mapWithKeys(fn (PublicationApprovalPolicy $policy): array => [$policy->value => $policy->label()])->all())
                        ->default(PublicationApprovalPolicy::MakerChecker->value)->required()->live()
                        ->disabled(fn (): bool => ! Auth::guard('web')->user()->hasPermission('system'))
                        ->helperText('Maker-checker: pemeriksa harus berbeda dari pemroses dan pengaju terakhir. Persetujuan langsung: satu pengguna berwenang dapat memproses dan menerbitkan. Hanya Administrator Sistem dapat mengubah kebijakan pada draf.'),
                ]),
        ]);
    }

    public static function persist(array $data, ?AssessmentPeriod $record = null): AssessmentPeriod
    {
        return DB::transaction(function () use ($data, $record): AssessmentPeriod {
            $actor = Auth::guard('web')->user();
            $period = $record === null ? new AssessmentPeriod : AssessmentPeriod::lockForUpdate()->findOrFail($record->id);
            Gate::forUser($actor)->authorize($record === null ? 'create' : 'update', $record === null ? AssessmentPeriod::class : $period);
            $beforePolicy = $period->publication_policy;
            if (array_key_exists('publication_policy', $data)) {
                Validator::make($data, ['publication_policy' => ['required', Rule::enum(PublicationApprovalPolicy::class)]])->validate();
                if ($data['publication_policy'] !== $beforePolicy->value && ! $actor->hasPermission('system')) {
                    throw ValidationException::withMessages(['publication_policy' => 'Hanya Administrator Sistem dapat mengubah kebijakan publikasi.']);
                }
            }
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

            $beforeInterpretation = $period->result_interpretation_policy;
            $beforePortal = $period->employee_portal_policy;
            if (array_key_exists('employee_portal_policy', $data)) {
                $data['employee_portal_policy'] = EmployeePortalPolicy::normalize($data['employee_portal_policy']);
            }
            if (array_key_exists('result_interpretation_policy', $data)) {
                $data['result_interpretation_policy'] = ResultInterpretationPolicy::normalize($data['result_interpretation_policy']);
            }
            $period->fill($data)->save();
            if ($beforeInterpretation != $period->result_interpretation_policy) {
                AuditEntry::record('period.interpretation_policy_changed', $period, $actor, [
                    'before' => json_encode($beforeInterpretation, JSON_THROW_ON_ERROR),
                    'after' => json_encode($period->result_interpretation_policy, JSON_THROW_ON_ERROR),
                ]);
            }
            if ($beforePortal != $period->employee_portal_policy) {
                AuditEntry::record('period.employee_portal_policy_changed', $period, $actor, [
                    'before' => json_encode($beforePortal, JSON_THROW_ON_ERROR),
                    'after' => json_encode($period->employee_portal_policy, JSON_THROW_ON_ERROR),
                ]);
            }
            if ($beforePolicy !== $period->publication_policy) {
                AuditEntry::record('publication.policy_changed', $period, $actor, ['from' => $beforePolicy->value, 'to' => $period->publication_policy->value]);
            }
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
            TextColumn::make('employee_portal')->label('Portal Pegawai')->state(fn (AssessmentPeriod $record): string => $record->employee_portal_policy === null ? 'Nonaktif' : 'Aktif')->badge()->color(fn (string $state): string => $state === 'Aktif' ? 'success' : 'gray')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('starts_at')->label('Mulai')->dateTime('d M Y H:i', timezone: $timezone)->sortable()->wrap(),
            TextColumn::make('ends_at')->label('Tenggat')->dateTime('d M Y H:i', timezone: $timezone)->sortable()->wrap(),
            TextColumn::make('status')->label('Status')->badge()->sortable()->formatStateUsing(fn (PeriodStatus $state): string => $state->label())
                ->color(fn (PeriodStatus $state): string => match ($state) {
                    PeriodStatus::Open, PeriodStatus::Published => 'success',
                    PeriodStatus::Scheduled, PeriodStatus::Finalized => 'info',
                    PeriodStatus::Processing => 'warning',
                    default => 'gray',
                }),
            TextColumn::make('result_validity')->label('Validitas hasil')->badge()->formatStateUsing(fn (ResultValidity $state): string => $state->label())->color(fn (ResultValidity $state): string => $state === ResultValidity::Normal ? 'gray' : 'warning'),
            TextColumn::make('retention_review')->label('Tinjauan retensi')->badge()->state(fn (AssessmentPeriod $record): string => RetentionReview::status($record))
                ->visible(fn (): bool => RetentionReview::allowed(Auth::guard('web')->user()))
                ->color(fn (string $state): string => in_array($state, ['Ditahan', 'Perlu tinjauan', 'Perlu verifikasi tanggal'], true) ? 'warning' : 'gray'),
        ])->filters([
            SelectFilter::make('id')->label('Periode')->searchable()
                ->options(fn (): array => AssessmentPeriod::orderBy('name')->pluck('name', 'id')->all()),
            Filter::make('retention_due')->label('Perlu tinjauan retensi')
                ->visible(fn (): bool => RetentionReview::allowed(Auth::guard('web')->user()))
                ->query(fn ($query) => RetentionReview::allowed(Auth::guard('web')->user()) ? RetentionReview::due($query) : $query),
            SelectFilter::make('status')->modifyFormFieldUsing(fn ($field) => $field->helperText('Saring berdasarkan tahap siklus periode.')->hintIcon('heroicon-o-information-circle', 'Filter hanya menampilkan periode dengan status terpilih, tanpa menjadwalkan, membuka, menutup atau mengubah periode.'))->label('Status')->options(collect(PeriodStatus::cases())->mapWithKeys(fn (PeriodStatus $status): array => [$status->value => $status->label()])->all()),
        ])->recordActions([
            Action::make('configureParticipants')->label('Konfigurasi Peserta')->icon('heroicon-o-adjustments-horizontal')
                ->authorize('view')
                ->url(fn (AssessmentPeriod $record): string => self::getUrl('participants', ['period' => $record->id])),
            ActionGroup::make([
                Action::make('holdRetention')->label('Tahan Tinjauan Retensi')
                    ->color('warning')->authorize(fn (): bool => RetentionReview::allowed(Auth::guard('web')->user()))
                    ->visible(fn (AssessmentPeriod $record): bool => RetentionReview::allowed(Auth::guard('web')->user()) && $record->retention_hold_at === null)
                    ->modalDescription('Penahanan berlaku pada tinjauan retensi, bukan pada publikasi hasil. Tidak ada data yang dihapus.')
                    ->schema([TextInput::make('reason')->label('Alasan (tanpa data pribadi)')->required()->maxLength(500)])
                    ->action(fn (AssessmentPeriod $record, array $data) => app(RetentionReview::class)->setHold(Auth::guard('web')->user(), $record->id, true, $data['reason'])),
                Action::make('releaseRetention')->label('Lepas Penahanan Retensi')
                    ->color('warning')->authorize(fn (): bool => RetentionReview::allowed(Auth::guard('web')->user()))
                    ->visible(fn (AssessmentPeriod $record): bool => RetentionReview::allowed(Auth::guard('web')->user()) && $record->retention_hold_at !== null)
                    ->modalDescription('Periode kembali dinilai berdasarkan kebijakan retensi tersimpan. Tidak ada data yang dihapus.')
                    ->schema([TextInput::make('reason')->label('Alasan (tanpa data pribadi)')->required()->maxLength(500)])
                    ->action(fn (AssessmentPeriod $record, array $data) => app(RetentionReview::class)->setHold(Auth::guard('web')->user(), $record->id, false, $data['reason'])),
                EditAction::make()->mutateRecordDataUsing(fn (array $data, AssessmentPeriod $record): array => [...$data, 'rules' => $record->instrumentRules()->get()->toArray(), 'result_interpretation_policy' => ResultInterpretationPolicy::settings($record->result_interpretation_policy), 'employee_portal_policy' => $record->employee_portal_policy ?? EmployeePortalPolicy::DEFAULTS])
                    ->using(fn (AssessmentPeriod $record, array $data): AssessmentPeriod => self::persist($data, $record)),
                Action::make('viewInterpretation')->label('Lihat Kebijakan Interpretasi')->icon('heroicon-o-eye')
                    ->authorize('view')->visible(fn (AssessmentPeriod $record): bool => $record->status !== PeriodStatus::Draft && $record->result_interpretation_policy !== null)
                    ->schema(fn (AssessmentPeriod $record): array => ReadOnlyPresentation::interpretationPolicy($record))
                    ->modalSubmitAction(false)->modalCancelActionLabel('Tutup'),
                Action::make('viewEmployeePortal')->label('Lihat Kebijakan Portal Pegawai')->icon('heroicon-o-eye')
                    ->authorize('view')->visible(fn (AssessmentPeriod $record): bool => $record->status !== PeriodStatus::Draft && $record->employee_portal_policy !== null)
                    ->schema(fn (AssessmentPeriod $record): array => [
                        TextEntry::make('mode')->label('Konfirmasi')->state(EmployeePortalPolicy::MODES[$record->employee_portal_policy['confirmation']]),
                        TextEntry::make('allow_response')->label('Tanggapan dan klarifikasi')->state($record->employee_portal_policy['allow_response'] ? 'Diizinkan' : 'Tidak diizinkan'),
                        TextEntry::make('deadline')->label('Tenggat')->state($record->employee_portal_policy['deadline_days'] === null ? 'Tanpa tenggat' : $record->employee_portal_policy['deadline_days'].' hari sejak publikasi'),
                    ])->modalSubmitAction(false)->modalCancelActionLabel('Tutup'),
                Action::make('duplicate')->label('Duplikasi Periode')->icon('heroicon-o-document-duplicate')
                    ->authorize(fn (): bool => Gate::allows('create', AssessmentPeriod::class))
                    ->modalDescription('Salin cakupan aktif, referensi templat pembobotan, aturan instrumen, dan konfigurasi peserta yang masih sesuai. Tinjau kembali konfigurasi sebelum menjadwalkan. Akun, penugasan, hasil, dan jadwal publikasi lama tidak disalin. Kebijakan persetujuan kembali ke maker-checker. Kebijakan interpretasi dan portal pegawai disalin untuk ditinjau.')
                    ->fillForm(fn (AssessmentPeriod $record): array => ['name' => mb_substr($record->name, 0, 235).' (Salinan)'])
                    ->schema([
                        TextInput::make('name')
                            ->helperText('Nama unik untuk periode hasil duplikasi.')
                            ->hintIcon('heroicon-o-information-circle', 'Wajib, maksimal 255 karakter. Salinan menjadi draf baru; akun, penugasan, jawaban, hasil dan jadwal publikasi sebelumnya tidak ikut disalin.')->label('Nama Periode Baru')->required()->maxLength(255)->unique('assessment_periods', 'name'),
                        DateTimePicker::make('starts_at')
                            ->helperText('Waktu mulai siklus baru.')
                            ->hintIcon('heroicon-o-information-circle', 'Tentukan jadwal baru, bukan menyalin waktu aktual periode lama. Waktu mulai harus sebelum tenggat baru. Salinan masih draf hingga dijadwalkan.')->label('Mulai')->timezone($timezone)->seconds(false)->required(),
                        DateTimePicker::make('ends_at')
                            ->helperText('Tenggat untuk periode salinan.')
                            ->hintIcon('heroicon-o-information-circle', 'Harus setelah waktu mulai dan setelah waktu saat ini. Salinan tidak langsung dibuka; periksa konfigurasi peserta sebelum menjadwalkan.')->label('Tenggat')->timezone($timezone)->seconds(false)->after('starts_at')->required(),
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
                    ->schema(fn (AssessmentPeriod $record): array => [
                        ...ReadOnlyPresentation::readiness(app(PeriodLifecycle::class)->configurationReadiness(Auth::guard('web')->user(), $record)),
                        ...ReadOnlyPresentation::interpretationPolicy($record),
                    ])
                    ->visible(fn (AssessmentPeriod $record): bool => $record->status === PeriodStatus::Draft)
                    ->action(fn (AssessmentPeriod $record) => app(PeriodLifecycle::class)->schedule(Auth::guard('web')->user(), $record->id)),
                Action::make('returnToDraft')->label('Kembalikan ke Draf')->color('warning')->icon('heroicon-o-arrow-uturn-left')
                    ->authorize('transition')
                    ->visible(fn (AssessmentPeriod $record): bool => in_array($record->status, [PeriodStatus::Scheduled, PeriodStatus::Open], true) && $record->ends_at > now())
                    ->schema([
                        Select::make('reason')
                            ->helperText('Catat alasan kembali ke draf.')
                            ->hintIcon('heroicon-o-information-circle', 'Alasan wajib dicatat untuk audit. Hanya dapat kembali ke draf sebelum ada draf jawaban, respons atau hasil. Penugasan yang belum disentuh dan snapshot peserta dihapus, tetapi akun tetap ada.')->label('Alasan')->options(fn (): array => AdministrativeMasterData::options('period'))->required(),
                        Checkbox::make('confirmed')
                            ->helperText('Centang setelah memahami dampaknya.')
                            ->hintIcon('heroicon-o-information-circle', 'Wajib untuk melanjutkan. Penugasan lama yang belum disentuh dibuang dan harus dibuat ulang setelah jadwal baru; akun penilai tetap ada dan versi instrumen yang pernah dibekukan tetap beku.')->label('Saya memahami penugasan yang belum disentuh akan dihapus dan perlu dibuat ulang. Akun penilai tetap ada.')->accepted()->required(),
                    ])
                    ->modalDescription('Hanya tersedia sebelum ada draf atau jawaban terkirim. Versi instrumen yang pernah dibekukan tetap beku. Setelah memperbaiki konfigurasi, jadwalkan kembali dan buat ulang penugasan.')
                    ->action(fn (AssessmentPeriod $record, array $data) => app(PeriodLifecycle::class)->returnToDraft(Auth::guard('web')->user(), $record->id, $data['reason'])),
                Action::make('issueReviewers')->label('Terbitkan Akun Penilai')->icon('heroicon-o-user-plus')
                    ->visible(fn (AssessmentPeriod $record): bool => IssueReviewerAccounts::canAccess()
                        && in_array($record->status, [PeriodStatus::Scheduled, PeriodStatus::Open], true) && $record->ends_at > now())
                    ->url(fn (AssessmentPeriod $record): string => IssueReviewerAccounts::getUrl(['period' => $record->id])),
                Action::make('extend')->label('Perpanjang / Buka Kembali')->authorize('transition')
                    ->visible(fn (AssessmentPeriod $record): bool => in_array($record->status, [PeriodStatus::Scheduled, PeriodStatus::Open, PeriodStatus::Closed], true))
                    ->schema([
                        DateTimePicker::make('deadline')
                            ->helperText('Tenggat baru untuk perpanjangan.')
                            ->hintIcon('heroicon-o-information-circle', 'Harus lebih lambat dari tenggat lama dan sekarang. Berlaku untuk periode terjadwal, terbuka atau ditutup sebelum pengolahan. Jika batas publikasi paling awal lebih cepat dari tenggat baru, batas itu ikut digeser. Akun dengan batas akses khusus perlu ditinjau terpisah.')->label('Tenggat Baru')->timezone($timezone)->seconds(false)->required(),
                        Select::make('reason')
                            ->helperText('Catat alasan perpanjangan tenggat.')
                            ->hintIcon('heroicon-o-information-circle', 'Alasan wajib untuk audit perubahan periode. Perpanjangan periode tertutup dapat membukanya kembali sebelum pengolahan; hasil yang sudah final tidak dapat dibuka melalui tindakan ini.')->label('Alasan')->options(fn (): array => AdministrativeMasterData::options('period'))->required(),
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
