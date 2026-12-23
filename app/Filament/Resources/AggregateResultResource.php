<?php

namespace App\Filament\Resources;

use App\Enums\ResultStatus;
use App\Filament\Resources\Pages\ListAggregateResults;
use App\Filament\Resources\Pages\ViewAggregateResult;
use App\Models\AggregateResult;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class AggregateResultResource extends Resource
{
    protected static ?string $model = AggregateResult::class;

    protected static ?string $modelLabel = 'Laporan Penilaian';

    protected static string|\UnitEnum|null $navigationGroup = 'Hasil dan Evaluasi';

    protected static ?int $navigationSort = 320;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->published()->visibleTo(Auth::guard('web')->user())->with(['period', 'participant']);
    }

    public static function table(Table $table): Table
    {
        return $table->stackedOnMobile()->columns([
            TextColumn::make('participant.identity_snapshot.name')->label('Pegawai')->wrap()
                ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('participant', fn (Builder $people): Builder => $people->where('identity_snapshot->name', 'like', '%'.$search.'%'))),
            TextColumn::make('participant.identity_snapshot.unit')->label('Unit Organisasi')->wrap()
                ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('participant', fn (Builder $people): Builder => $people->where('identity_snapshot->unit', 'like', '%'.$search.'%'))),
            TextColumn::make('period.name')->label('Periode')->searchable()->sortable(),
            TextColumn::make('report.overall.status')->label('Status')->badge()->formatStateUsing(fn (string $state): string => ResultStatus::from($state)->label())
                ->color(fn (string $state): string => $state === ResultStatus::Valid->value ? 'success' : 'gray'),
            TextColumn::make('report.overall.score')->label('Skor Agregat')->placeholder('—')->numeric(decimalPlaces: 2),
        ])->filters([
            SelectFilter::make('assessment_period_id')->modifyFormFieldUsing(fn ($field) => $field->helperText('Saring hasil menurut periode terpublikasi/terarsip.')->hintIcon('heroicon-o-information-circle', 'Menampilkan snapshot hasil pada periode terpilih. Filter tidak menghitung ulang atau mengubah periode.'))->label('Periode')->relationship('period', 'name', fn (Builder $query): Builder => $query->visibleTo(Auth::guard('web')->user())->whereIn('status', ['published', 'archived']))->searchable()->preload(),
            SelectFilter::make('overall_status')->modifyFormFieldUsing(fn ($field) => $field->helperText('Saring berdasarkan ketersediaan skor.')->hintIcon('heroicon-o-information-circle', 'Valid berarti skor tersedia, bukan lulus target kinerja. Status lain menunjukkan data kosong, kurang, disembunyikan atau tidak berlaku; bukan skor nol.'))->label('Status Hasil')
                ->options(collect(ResultStatus::cases())->mapWithKeys(fn (ResultStatus $status): array => [$status->value => $status->label()])->all())
                ->query(fn (Builder $query, array $data): Builder => $query->when(filled($data['value'] ?? null), fn (Builder $results): Builder => $results->where('report->overall->status', $data['value']))),
        ])->recordActions([ViewAction::make()])->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListAggregateResults::route('/'), 'view' => ViewAggregateResult::route('/{record}')];
    }
}
