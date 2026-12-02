<?php

namespace App\Filament\Resources;

use App\Enums\QuestionType;
use App\Filament\Resources\Pages\ManageInstrumentVersions;
use App\Models\ApplicationSetting;
use App\Models\InstrumentTemplate;
use App\Models\InstrumentVersion;
use App\Services\Assessment\InstrumentVersions;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

class InstrumentVersionResource extends Resource
{
    protected static ?string $model = InstrumentVersion::class;

    protected static ?string $modelLabel = 'Versi Instrumen';

    protected static string|\UnitEnum|null $navigationGroup = 'Persiapan Penilaian';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('instrument_template_id')->label('Templat')->relationship('instrumentTemplate', 'name')
                ->searchable()->preload()->exists('instrument_templates', 'id')->required()->disabledOn('edit')->columnSpanFull(),
            Repeater::make('definition')->label('Dimensi')->minItems(1)->maxItems(15)->collapsible()->columns(2)->columnSpanFull()
                ->addActionLabel('Tambah dimensi')
                ->itemLabel(fn (array $state): ?string => $state['label'] ?? null)->schema([
                    ...static::nodeFields(),
                    Repeater::make('indicators')->label('Indikator')->minItems(1)->maxItems(20)->collapsible()->columns(2)->columnSpanFull()
                        ->addActionLabel('Tambah indikator')
                        ->itemLabel(fn (array $state): ?string => $state['label'] ?? null)->schema([
                            ...static::nodeFields(),
                            Repeater::make('questions')->label('Pertanyaan')->minItems(1)->maxItems(30)->collapsible()->columns(2)->columnSpanFull()
                                ->addActionLabel('Tambah pertanyaan')
                                ->itemLabel(fn (array $state): ?string => $state['label'] ?? null)
                                ->schema(static::questionFields()),
                        ]),
                ]),
        ]);
    }

    protected static function nodeFields(): array
    {
        return [
            TextInput::make('label')->label('Label')->required()->maxLength(255)->live(onBlur: true)->columnSpanFull(),
            TextInput::make('code')->label('Kode')->placeholder('contoh: kolaborasi')->required()->rule('regex:/^[a-z][a-z0-9_-]{0,39}$/D')->maxLength(40),
            TextInput::make('weight')->label('Bobot (%)')->numeric()->minValue(0)->maxValue(100)->default(100)->required(),
        ];
    }

    protected static function questionFields(): array
    {
        return [
            ...static::nodeFields(),
            Select::make('type')->label('Jenis Jawaban')->required()->live()->columnSpanFull()
                ->options(collect(QuestionType::cases())->mapWithKeys(fn (QuestionType $type): array => [$type->value => $type->label()])->all()),
            Textarea::make('description')->label('Deskripsi')->maxLength(1000),
            Textarea::make('help')->label('Petunjuk')->maxLength(1000),
            Toggle::make('required')->label('Wajib Diisi')->default(true),
            Toggle::make('active')->label('Aktif')->default(true),
            Toggle::make('allow_na')->label('Izinkan Tidak Berlaku')->default(false),
            Toggle::make('reverse')->label('Skor Terbalik')->default(false),
            TextInput::make('min')->label('Nilai Minimum')->numeric()->visible(fn (Get $get): bool => $get('type') === QuestionType::Number->value)->required(),
            TextInput::make('max')->label('Nilai Maksimum')->numeric()->visible(fn (Get $get): bool => $get('type') === QuestionType::Number->value)->required(),
            Repeater::make('options')->label('Opsi Jawaban')->columnSpanFull()->visible(fn (Get $get): bool => QuestionType::tryFrom((string) $get('type'))?->hasOptions() ?? false)
                ->minItems(2)->maxItems(30)->columns(3)->schema([
                    TextInput::make('code')->label('Kode')->required()->maxLength(40),
                    TextInput::make('label')->label('Label')->required()->maxLength(255),
                    TextInput::make('score')->label('Skor')->numeric()->required(),
                ]),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('instrumentTemplate.name')->label('Templat')->sortable()->searchable(),
            TextColumn::make('version')->label('Versi')->sortable(),
            TextColumn::make('frozen_at')->label('Dibekukan')->sortable()->dateTime(timezone: ApplicationSetting::current()->timezone)->placeholder('Draf'),
        ])->recordActions([
            EditAction::make()->modalWidth(Width::SixExtraLarge)
                ->using(fn (InstrumentVersion $record, array $data): InstrumentVersion => app(InstrumentVersions::class)->update(Auth::guard('web')->user(), $record->id, $data['definition'])),
            Action::make('preview')->label('Pratinjau')->authorize('view')->modalHeading('Pratinjau Instrumen')
                ->modalContent(fn (InstrumentVersion $record) => view('filament.instrument-preview', ['version' => $record]))
                ->modalSubmitAction(false)->modalCancelActionLabel('Tutup'),
            Action::make('duplicate')->label('Duplikat')->authorize(fn (): bool => static::canCreate())
                ->schema([Select::make('template_id')->label('Templat Tujuan')->searchable()
                    ->placeholder('Templat yang sama')->exists('instrument_templates', 'id')
                    ->options(fn (): array => InstrumentTemplate::orderBy('name')->pluck('name', 'id')->all())])
                ->action(fn (InstrumentVersion $record, array $data) => app(InstrumentVersions::class)->duplicate(
                    Auth::guard('web')->user(), $record, isset($data['template_id']) ? (int) $data['template_id'] : null,
                )),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageInstrumentVersions::route('/')];
    }
}
