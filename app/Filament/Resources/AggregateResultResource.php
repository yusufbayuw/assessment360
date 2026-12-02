<?php

namespace App\Filament\Resources;

use App\Enums\ResultStatus;
use App\Filament\Resources\Pages\ListAggregateResults;
use App\Filament\Resources\Pages\ViewAggregateResult;
use App\Models\AggregateResult;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class AggregateResultResource extends Resource
{
    protected static ?string $model = AggregateResult::class;

    protected static ?string $modelLabel = 'Laporan Penilaian';

    protected static string|\UnitEnum|null $navigationGroup = 'Hasil dan Evaluasi';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->published()->with(['period', 'participant']);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('participant.identity_snapshot.name')->label('Pegawai')
                ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('participant', fn (Builder $people): Builder => $people->where('identity_snapshot->name', 'like', '%'.$search.'%'))),
            TextColumn::make('participant.identity_snapshot.unit')->label('Unit Organisasi'),
            TextColumn::make('period.name')->label('Periode')->searchable()->sortable(),
            TextColumn::make('report.overall.status')->label('Status')->badge()->formatStateUsing(fn (string $state): string => ResultStatus::from($state)->label()),
            TextColumn::make('report.overall.score')->label('Skor Agregat')->placeholder('—')->numeric(decimalPlaces: 2),
        ])->recordActions([ViewAction::make()])->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListAggregateResults::route('/'), 'view' => ViewAggregateResult::route('/{record}')];
    }
}
