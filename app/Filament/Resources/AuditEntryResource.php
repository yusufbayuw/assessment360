<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Pages\ListAuditEntries;
use App\Models\ApplicationSetting;
use App\Models\AuditEntry;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class AuditEntryResource extends Resource
{
    protected static ?string $model = AuditEntry::class;

    protected static ?string $modelLabel = 'Log Audit';

    protected static string|\UnitEnum|null $navigationGroup = 'Sistem';

    protected static ?int $navigationSort = 550;

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('created_at')->label('Waktu')->dateTime(timezone: ApplicationSetting::current()->timezone)->sortable(),
            TextColumn::make('actor.name')->label('Pelaksana')->placeholder('Sistem')->searchable()->sortable(),
            TextColumn::make('event')->label('Peristiwa')->searchable()->sortable()->wrap(),
            TextColumn::make('subject_type')->label('Jenis Data')->searchable(),
            TextColumn::make('context.reason_label')->label('Alasan')->wrap()
                ->state(fn (AuditEntry $record): ?string => $record->context['reason_label'] ?? $record->context['reason_code'] ?? null)
                ->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('subject_id')->label('ID Data')->searchable(),
        ])->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListAuditEntries::route('/')];
    }
}
