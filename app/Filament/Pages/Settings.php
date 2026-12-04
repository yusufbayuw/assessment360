<?php

namespace App\Filament\Pages;

use App\Models\ApplicationSetting;
use App\Models\AuditEntry;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class Settings extends Page
{
    protected static ?string $title = 'Pengaturan Aplikasi';

    protected static string|\UnitEnum|null $navigationGroup = 'Sistem';

    protected static ?int $navigationSort = 510;

    protected string $view = 'filament.pages.settings';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return Gate::allows('update', ApplicationSetting::current());
    }

    public function mount(): void
    {
        $settings = ApplicationSetting::current();
        Gate::authorize('update', $settings);
        $this->form->fill([
            ...$settings->attributesToArray(),
            'enabled_modules' => $settings->enabled_modules ?? array_keys(ApplicationSetting::MODULES),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->model(ApplicationSetting::current())->statePath('data')->components([
            Section::make('Identitas')->columns(2)->schema([
                TextInput::make('organization_name')->label('Nama Organisasi')->required()->maxLength(255),
                TextInput::make('application_name')->label('Nama Aplikasi')->required()->maxLength(255),
                TextInput::make('timezone')->label('Zona Waktu Tampilan')->required()->rule('timezone')->maxLength(64),
                Select::make('locale')->label('Bahasa')->options(['id' => 'Indonesia', 'en' => 'Inggris'])->required(),
                ColorPicker::make('primary_color')->label('Warna Utama')->required()->rule('regex:/^#[0-9a-fA-F]{6}$/'),
                ...array_map(fn (string $name, string $label): FileUpload => FileUpload::make($name)->label($label)
                    ->disk('local')->directory('branding')->visibility('private')->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
                    ->maxSize(1024)->preventFilePathTampering()->previewable(false), ['logo_path', 'favicon_path'], ['Logo', 'Favicon']),
            ]),
            Section::make('Dokumen dan Portal')->columns(2)->schema([
                Textarea::make('organization_address')->label('Alamat')->maxLength(1000),
                Textarea::make('letterhead')->label('Kop Surat')->maxLength(1000),
                Textarea::make('instructions')->label('Petunjuk Penilaian')->maxLength(4000),
                Textarea::make('confidentiality_notice')->label('Pemberitahuan Kerahasiaan')->maxLength(3000),
                TextInput::make('document_prefix')->label('Awalan Nomor Surat')->required()->maxLength(40),
                TextInput::make('signatory')->label('Penanda Tangan')->maxLength(255),
            ]),
            Section::make('Modul dan Penyimpanan')->columns(2)->schema([
                CheckboxList::make('enabled_modules')->label('Modul Aktif')->options(ApplicationSetting::MODULES)->columnSpanFull(),
                TextInput::make('draft_retention_days')->label('Retensi Draf (hari)')->integer()->minValue(1)->maxValue(365)->required(),
                TextInput::make('export_retention_hours')->label('Retensi Ekspor (jam)')->integer()->minValue(1)->maxValue(168)->required(),
            ]),
        ]);
    }

    public function save(): void
    {
        Gate::authorize('update', ApplicationSetting::current());
        $data = $this->form->getState();
        DB::transaction(function () use ($data): void {
            $record = ApplicationSetting::updateOrCreate(['id' => 1], $data);
            AuditEntry::record('settings.updated', $record, Auth::guard('web')->user());
        });
        Notification::make()->success()->title('Pengaturan disimpan')->send();
    }
}
