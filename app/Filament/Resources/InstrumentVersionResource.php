<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Pages\BuildInstrument;
use App\Filament\Resources\Pages\ManageInstrumentVersions;
use App\Models\ApplicationSetting;
use App\Models\InstrumentTemplate;
use App\Models\InstrumentVersion;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\InstrumentVersions;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class InstrumentVersionResource extends Resource
{
    protected static ?string $model = InstrumentVersion::class;

    protected static ?string $modelLabel = 'Versi Instrumen';

    protected static ?string $navigationLabel = 'Instrumen Penilaian';

    protected static ?int $navigationSort = 120;

    protected static string|\UnitEnum|null $navigationGroup = 'Persiapan Penilaian';

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('instrumentTemplate.name')->label('Templat')->sortable()->searchable(),
            TextColumn::make('version')->label('Versi')->sortable(),
            TextColumn::make('frozen_at')->label('Dibekukan')->sortable()->dateTime(timezone: ApplicationSetting::current()->timezone)->placeholder('Belum dibekukan'),
            TextColumn::make('builderDraft.id')->label('Perubahan')->state(fn (InstrumentVersion $record): string => $record->builderDraft ? 'Draf penyuntingan' : 'Tersimpan')->badge(),
        ])->recordActions([
            Action::make('builder')->label('Susun Instrumen')->icon('heroicon-o-pencil-square')
                ->visible(fn (InstrumentVersion $record): bool => Gate::allows('update', $record))
                ->action(function (InstrumentVersion $record, Action $action): void {
                    $draft = app(InstrumentBuilder::class)->start(Auth::guard('web')->user(), (int) $record->instrument_template_id, $record->id);
                    $action->getLivewire()->redirect(static::getUrl('builder', ['draft' => $draft->id]));
                }),
            Action::make('preview')->label('Pratinjau')->authorize('view')->modalHeading('Pratinjau Instrumen')
                ->modalContent(fn (InstrumentVersion $record) => view('filament.instrument-preview', ['version' => $record]))
                ->modalSubmitAction(false)->modalCancelActionLabel('Tutup'),
            Action::make('duplicate')->label('Duplikat')->authorize(fn (): bool => static::canCreate())
                ->schema([Select::make('template_id')
                    ->helperText('Kosongkan untuk menduplikasi dalam template yang sama.')
                    ->hintIcon('heroicon-o-information-circle', 'Pilih template tujuan jika ingin menyalin struktur ke keluarga instrumen lain. Sistem membuat versi baru yang dapat disunting; versi sumber dan hasil yang sudah dibekukan tidak berubah.')->label('Templat Tujuan')->searchable()
                    ->placeholder('Templat yang sama')->exists('instrument_templates', 'id')
                    ->options(fn (): array => InstrumentTemplate::orderBy('name')->pluck('name', 'id')->all())])
                ->action(fn (InstrumentVersion $record, array $data) => app(InstrumentVersions::class)->duplicate(
                    Auth::guard('web')->user(), $record, isset($data['template_id']) ? (int) $data['template_id'] : null,
                )),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageInstrumentVersions::route('/'),
            'builder' => BuildInstrument::route('/builder/{draft}'),
        ];
    }
}
