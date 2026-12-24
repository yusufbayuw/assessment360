<?php

namespace App\Filament\Pages;

use App\Models\ApplicationSetting;
use App\Models\AuditEntry;
use App\Services\Assessment\AdministrativeMasterData;
use App\Services\Assessment\RetentionReview;
use App\Services\Assessment\ReviewerUsername;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class Settings extends Page
{
    protected static ?string $title = 'Pengaturan Aplikasi';

    protected static string|\UnitEnum|null $navigationGroup = 'Sistem';

    protected static ?int $navigationSort = 510;

    protected string $view = 'filament.pages.settings';

    public ?array $data = [];

    #[Locked]
    public string $settingsVersion = '';

    public static function canAccess(): bool
    {
        return Gate::allows('update', ApplicationSetting::current());
    }

    public function mount(): void
    {
        $settings = ApplicationSetting::current();
        Gate::authorize('update', $settings);
        $this->settingsVersion = $this->versionOf($settings);
        $this->form->fill([
            ...$settings->attributesToArray(),
            'enabled_modules' => $settings->enabled_modules ?? array_keys(ApplicationSetting::MODULES),
            'administrative_master_data' => AdministrativeMasterData::rows($settings->administrative_master_data),
            'retention_review_policy' => $settings->retention_review_policy ?? array_fill_keys(array_keys(RetentionReview::LABELS), null),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->model(ApplicationSetting::current())->statePath('data')->components([
            Section::make('Identitas')->columns(2)->schema([
                TextInput::make('organization_name')
                    ->helperText('Opsional. Kosongkan untuk menggunakan identitas aplikasi saja.')
                    ->hintIcon('heroicon-o-information-circle', 'Opsional, maksimal 255 karakter. Tidak mengubah nama unit atau identitas peserta pada snapshot.')->label('Nama Organisasi')->maxLength(255),
                TextInput::make('application_name')
                    ->helperText('Nama produk yang tampil pada antarmuka.')
                    ->hintIcon('heroicon-o-information-circle', 'Wajib, maksimal 255 karakter. Mengubah judul dan branding aplikasi, bukan URL, database atau akses pengguna.')->label('Nama Aplikasi')->required()->maxLength(255),
                TextInput::make('timezone')
                    ->helperText('Gunakan zona waktu IANA, misalnya Asia/Jakarta.')
                    ->hintIcon('heroicon-o-information-circle', 'Wajib, zona waktu valid, maksimal 64 karakter. Digunakan untuk menampilkan waktu dan menafsirkan input jadwal terkait; perubahan tampilan tidak menggeser waktu absolut yang telah tersimpan.')->label('Zona Waktu Tampilan')->required()->rule('timezone')->maxLength(64),
                Select::make('locale')
                    ->helperText('Pilih bahasa lokal aplikasi.')
                    ->hintIcon('heroicon-o-information-circle', 'Mengatur locale Laravel dan format lokal yang mendukung terjemahan. Label bisnis yang ditulis dalam bahasa Indonesia tidak otomatis diterjemahkan seluruhnya. Tidak mengubah skor.')->label('Bahasa')->options(['id' => 'Indonesia', 'en' => 'Inggris'])->required(),
                ColorPicker::make('primary_color')
                    ->helperText('Pilih warna utama branding.')
                    ->hintIcon('heroicon-o-information-circle', 'Wajib berupa kode hex enam digit, misalnya #087E75. Digunakan untuk warna utama panel dan portal; komponen menyesuaikan palet tampilan. Tidak memengaruhi aturan penilaian.')->label('Warna Utama')->required()->rule('regex:/^#[0-9a-fA-F]{6}$/'),
                ...array_map(fn (string $name, string $label): FileUpload => FileUpload::make($name)->label($label)
                    ->helperText($name === 'logo_path' ? 'Logo organisasi, PNG/JPG/WebP maksimal 1 MB.' : 'Ikon tab browser, PNG/JPG/WebP maksimal 1 MB.')
                    ->hintIcon('heroicon-o-information-circle', $name === 'logo_path'
                        ? 'Opsional. Logo dipakai untuk identitas visual dan dokumen yang mendukung branding. Disimpan secara privat; mengganti logo tidak mengubah data penilaian.'
                        : 'Opsional. Favicon adalah ikon tab browser; tidak mengganti logo utama. Disimpan secara privat. Gunakan gambar persegi agar mudah dikenali.')
                    ->disk('local')->directory('branding')->visibility('private')->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
                    ->maxSize(1024)->preventFilePathTampering()->previewable(false), ['logo_path', 'favicon_path'], ['Logo', 'Favicon']),
            ]),
            Section::make('Dokumen dan Portal')->columns(2)->schema([
                Textarea::make('organization_address')
                    ->helperText('Opsional, alamat resmi untuk surat.')
                    ->hintIcon('heroicon-o-information-circle', 'Maksimal 1.000 karakter. Dicantumkan pada surat penugasan yang dihasilkan apabila diisi. Tidak mengubah data lokasi unit.')->label('Alamat')->maxLength(1000),
                Textarea::make('letterhead')
                    ->helperText('Opsional, isi teks kop surat.')
                    ->hintIcon('heroicon-o-information-circle', 'Maksimal 1.000 karakter. Menggantikan nama organisasi pada bagian kop surat; jika kedua pengaturan kosong, nama aplikasi digunakan. Berlaku pada PDF yang dibuat setelah pengaturan disimpan.')->label('Kop Surat')->maxLength(1000),
                Textarea::make('instructions')
                    ->helperText('Petunjuk umum pengisian bagi penilai.')
                    ->hintIcon('heroicon-o-information-circle', 'Opsional, maksimal 4.000 karakter. Ditampilkan di portal sebagai arahan umum. Bukan pengganti aturan wajib, tenggat atau instrumen. Hindari memasukkan informasi pribadi dan kredensial.')->label('Petunjuk Penilaian')->maxLength(4000),
                Textarea::make('confidentiality_notice')
                    ->helperText('Teks pemberitahuan kerahasiaan untuk penilai.')
                    ->hintIcon('heroicon-o-information-circle', 'Opsional, maksimal 3.000 karakter. Menjelaskan kebijakan kerahasiaan pada portal; teks ini tidak mengubah mekanisme anonimitas, minimum rilis, enkripsi atau hak akses.')->label('Pemberitahuan Kerahasiaan')->maxLength(3000),
                TextInput::make('document_prefix')
                    ->helperText('Awalan nomor surat yang diterbitkan.')
                    ->hintIcon('heroicon-o-information-circle', 'Wajib, maksimal 40 karakter. Digunakan dalam penomoran surat yang dihasilkan. Tidak mengubah username atau nomor pegawai.')->label('Awalan Nomor Surat')->required()->maxLength(40),
                TextInput::make('signatory')
                    ->helperText('Opsional, nama atau jabatan penanda tangan surat.')
                    ->hintIcon('heroicon-o-information-circle', 'Maksimal 255 karakter. Ditampilkan pada PDF surat penugasan. Bukan tanda tangan elektronik terverifikasi dan tidak memberikan hak akses sistem.')->label('Penanda Tangan')->maxLength(255),
                Toggle::make('letter_show_assessed_employees')
                    ->hintIcon('heroicon-o-information-circle', 'Jika aktif, surat penugasan dapat menyertakan daftar pegawai yang dinilai. Default mati untuk meminimalkan informasi rahasia pada dokumen. Mapping terbaru selalu dilihat di portal, dan dokumen harus dibagikan hanya kepada penerima.')->label('Tampilkan daftar pegawai yang dinilai pada surat')
                    ->default(false)->helperText('Default tidak ditampilkan. Penugasan selalu tersedia di portal penilai.')->columnSpanFull(),
            ]),
            Section::make('Akun Penilai')->description('Awalan hanya berlaku untuk penerbitan akun baru. Akun lama dan kata sandinya tetap berlaku.')->columns(2)->schema([
                TextInput::make('reviewer_username_prefix')
                    ->hintIcon('heroicon-o-information-circle', 'Awalan 1–7 huruf/angka tanpa spasi atau tanda hubung, dinormalisasi menjadi huruf besar. Username baru berbentuk AWALAN-8 karakter acak. Hanya akun yang baru diterbitkan terpengaruh; akun dan kata sandi lama tetap berlaku.')->label('Awalan Username')->required()
                    ->maxLength(ReviewerUsername::MAX_PREFIX_LENGTH)
                    ->rule('regex:'.ReviewerUsername::PREFIX_PATTERN)
                    ->live(debounce: 300)
                    ->helperText(fn ($state): string => ReviewerUsername::validPrefix($state)
                        ? 'Contoh: '.ReviewerUsername::normalizePrefix($state).'-K7M4X9AB. Gunakan 1–7 huruf atau angka.'
                        : 'Gunakan 1–7 huruf atau angka tanpa spasi atau tanda hubung.'),
            ]),
            Section::make('Master Tindak Lanjut dan Alasan Administratif')
                ->description('Kelola pilihan untuk tindakan baru. Gunakan kode huruf kecil, angka dan garis bawah, dimulai dengan huruf. Menghapus pilihan tidak menghapus riwayat atau mengubah kewenangan.')
                ->statePath('administrative_master_data')->collapsible()->collapsed()->schema(
                    array_map(fn (string $group): Repeater => Repeater::make($group)
                        ->label(AdministrativeMasterData::GROUPS[$group])->minItems(1)->maxItems(50)->columns(2)
                        ->addActionLabel('Tambah pilihan')->schema([
                            TextInput::make('code')->label('Kode')->required()->maxLength(40)->rule('regex:/^[a-z][a-z0-9_]*$/D')->distinct(),
                            TextInput::make('label')->label('Nama pilihan')->required()->maxLength(80),
                        ]), array_keys(AdministrativeMasterData::GROUPS)),
                ),
            Section::make('Tinjauan Retensi Data')->description('Hanya penanda tinjauan administratif. Tidak ada penghapusan otomatis respons, snapshot, konfirmasi atau log audit. Kosongkan untuk tidak menetapkan tenggat tinjauan.')->columns(2)->schema([
                ...array_map(fn (string $key): TextInput => TextInput::make('retention_review_policy.'.$key)
                    ->label(RetentionReview::LABELS[$key].' (hari)')->integer()->minValue(1)->maxValue(36500)
                    ->helperText('Kosong = belum ditetapkan.'), array_keys(RetentionReview::LABELS)),
                TextEntry::make('retention_preview')->label('Ringkasan kebijakan tersimpan')->state(fn (): string => RetentionReview::preview(Auth::guard('web')->user()))->columnSpanFull(),
            ]),
            Section::make('Modul dan Penyimpanan')->columns(2)->schema([
                CheckboxList::make('enabled_modules')
                    ->helperText('Centang modul yang boleh digunakan.')
                    ->hintIcon('heroicon-o-information-circle', 'Modul yang tidak dicentang tidak tersedia melalui navigasi dan akses aplikasi yang terkait, sesuai pemeriksaan izin. Data modul tidak dihapus. Periksa kebutuhan setiap role sebelum menonaktifkan modul inti.')->label('Modul Aktif')->options(ApplicationSetting::MODULES)->columnSpanFull(),
                TextInput::make('draft_retention_days')
                    ->helperText('Jumlah hari sebelum draf lama dibersihkan.')
                    ->hintIcon('heroicon-o-information-circle', 'Bilangan bulat 1–365 hari. Pembersihan terjadwal hanya menghapus draf yang melewati usia ini pada periode final, terpublikasi atau terarsip; bukan respons terkirim. Retensi lebih pendek mengurangi masa penyimpanan draf.')->label('Retensi Draf (hari)')->integer()->minValue(1)->maxValue(365)->required(),
                TextInput::make('export_retention_hours')
                    ->helperText('Masa berlaku unduhan ekspor dalam jam.')
                    ->hintIcon('heroicon-o-information-circle', 'Bilangan bulat 1–168 jam. Menentukan kedaluwarsa file ekspor baru; file yang kedaluwarsa dibersihkan oleh scheduler. Tidak menghapus sumber laporan atau salinan file yang telah diunduh pengguna.')->label('Retensi Ekspor (jam)')->integer()->minValue(1)->maxValue(168)->required(),
            ]),
        ]);
    }

    public function save(): void
    {
        Gate::authorize('update', ApplicationSetting::current());
        $saved = DB::transaction(function (): ?array {
            $record = ApplicationSetting::query()->lockForUpdate()->find(1) ?? new ApplicationSetting;
            if ($this->settingsVersion !== $this->versionOf($record)) {
                return null;
            }

            // Check the loaded version before dehydrating the form (including file uploads).
            $data = $this->form->getState();
            try {
                $data['administrative_master_data'] = AdministrativeMasterData::normalize($data['administrative_master_data']);
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages(
                    collect($exception->errors())->mapWithKeys(fn (array $messages, string $key): array => ['data.'.$key => $messages])->all(),
                );
            }
            $data['organization_name'] = trim((string) ($data['organization_name'] ?? ''));
            $data['reviewer_username_prefix'] = ReviewerUsername::normalizePrefix($data['reviewer_username_prefix']);
            $previousPrefix = $record->reviewer_username_prefix;
            $previousList = $record->letter_show_assessed_employees;
            $previousMaster = $record->administrative_master_data;
            $previousRetention = $record->retention_review_policy;
            $data['retention_review_policy'] = RetentionReview::normalize($data['retention_review_policy'] ?? null);
            $record->fill($data)->save();
            $context = $previousPrefix !== $record->reviewer_username_prefix ? [
                'reviewer_username_prefix_before' => $previousPrefix,
                'reviewer_username_prefix_after' => $record->reviewer_username_prefix,
            ] : [];
            if ($previousList !== $record->letter_show_assessed_employees) {
                $context['letter_show_assessed_employees_before'] = $previousList;
                $context['letter_show_assessed_employees_after'] = $record->letter_show_assessed_employees;
            }
            if ($previousMaster != $record->administrative_master_data) {
                AuditEntry::record('settings.administrative_master_data_changed', $record, Auth::guard('web')->user(), [
                    'before' => json_encode(AdministrativeMasterData::rows($previousMaster), JSON_THROW_ON_ERROR),
                    'after' => json_encode(AdministrativeMasterData::rows($record->administrative_master_data), JSON_THROW_ON_ERROR),
                ]);
            }
            if ($previousRetention !== $record->retention_review_policy) {
                AuditEntry::record('retention.policy_changed', $record, Auth::guard('web')->user(), [
                    'before' => json_encode($previousRetention, JSON_THROW_ON_ERROR),
                    'after' => json_encode($record->retention_review_policy, JSON_THROW_ON_ERROR),
                ]);
            }
            AuditEntry::record('settings.updated', $record, Auth::guard('web')->user(), $context);

            return [
                'version' => $this->versionOf($record->refresh()),
                'prefix' => $record->reviewer_username_prefix,
            ];
        }, 3);

        if ($saved === null) {
            Notification::make()->warning()->persistent()
                ->title('Pengaturan telah berubah')
                ->body('Perubahan Anda belum tersimpan. Catat perubahan Anda, muat ulang halaman, lalu terapkan kembali pada pengaturan terbaru.')
                ->send();

            return;
        }

        $this->settingsVersion = $saved['version'];
        $this->data['reviewer_username_prefix'] = $saved['prefix'];
        Notification::make()->success()->title('Pengaturan disimpan')->send();
    }

    private function versionOf(ApplicationSetting $record): string
    {
        if (! $record->exists) {
            return 'missing';
        }

        // Hash the stored values, including changes within the same timestamp second.
        $attributes = $record->getRawOriginal();
        ksort($attributes);

        return hash('sha256', serialize($attributes));
    }
}
