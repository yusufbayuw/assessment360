<?php

namespace App\Filament\Resources;

use App\Enums\PeriodStatus;
use App\Filament\Resources\Pages\ManageDevelopmentPlans;
use App\Models\AuditEntry;
use App\Models\DevelopmentPlan;
use App\Models\PeriodEmployee;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class DevelopmentPlanResource extends Resource
{
    protected static ?string $model = DevelopmentPlan::class;

    protected static ?string $modelLabel = 'Tindak Lanjut Pengembangan';

    protected static string|\UnitEnum|null $navigationGroup = 'Hasil dan Evaluasi';

    protected static ?int $navigationSort = 340;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('period_employee_id')->label('Pegawai dan Periode')->required()->disabledOn('edit')->searchable()
                ->unique('development_plans', 'period_employee_id', ignoreRecord: true)
                ->getSearchResultsUsing(fn (string $search): array => PeriodEmployee::whereHas('period', fn ($query) => $query->whereIn('status', [PeriodStatus::Published->value, PeriodStatus::Archived->value]))
                    ->where('identity_snapshot->name', 'like', '%'.$search.'%')->with('period')->limit(50)->get()
                    ->mapWithKeys(fn (PeriodEmployee $person): array => [$person->id => static::label($person)])->all())
                ->getOptionLabelUsing(fn ($value): ?string => ($person = PeriodEmployee::with('period')->find($value)) ? static::label($person) : null),
            TextInput::make('title')->label('Judul Rencana')->required()->maxLength(255),
            Textarea::make('objective')->label('Tujuan Pengembangan')->required()->maxLength(5000),
            DatePicker::make('target_date')->label('Target Penyelesaian')->required(),
            Select::make('status')->label('Status')->options(DevelopmentPlan::STATUSES)->default('planned')->required(),
            Repeater::make('activities')->label('Aktivitas dan Pelatihan')->minItems(1)->maxItems(30)->columns(2)->schema([
                Select::make('type')->label('Jenis')->options(['training' => 'Rekomendasi Pelatihan', 'follow_up' => 'Aktivitas Tindak Lanjut', 'coaching' => 'Pendampingan'])->required(),
                TextInput::make('activity')->label('Aktivitas')->required()->maxLength(255),
                DatePicker::make('target')->label('Target Aktivitas')->required(),
                Select::make('status')->label('Status')->options(DevelopmentPlan::STATUSES)->default('planned')->required(),
            ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn ($query) => $query->with('participant.period'))->columns([
            TextColumn::make('participant.identity_snapshot.name')->label('Pegawai')->wrap()
                ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('participant', fn (Builder $people): Builder => $people->where('identity_snapshot->name', 'like', '%'.$search.'%'))),
            TextColumn::make('participant.period.name')->label('Periode')->searchable()->sortable(),
            TextColumn::make('title')->label('Rencana')->searchable()->sortable()->wrap(),
            TextColumn::make('target_date')->label('Target')->date()->sortable(),
            TextColumn::make('status')->label('Status')->badge()->formatStateUsing(fn (string $state): string => DevelopmentPlan::STATUSES[$state])
                ->color(fn (string $state): string => match ($state) {
                    'completed' => 'success',
                    'in_progress' => 'info',
                    'cancelled' => 'danger',
                    default => 'gray',
                }),
        ])->filters([
            SelectFilter::make('status')->label('Status')->options(DevelopmentPlan::STATUSES),
        ])->recordActions([
            EditAction::make()->databaseTransaction()
                ->after(fn (DevelopmentPlan $record) => AuditEntry::record('development.updated', $record, Auth::guard('web')->user())),
        ])->defaultSort('target_date');
    }

    public static function getPages(): array
    {
        return ['index' => ManageDevelopmentPlans::route('/')];
    }

    private static function label(PeriodEmployee $person): string
    {
        return $person->identity_snapshot['name'].' · '.$person->period->name;
    }
}
