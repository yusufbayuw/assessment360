<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Pages\ManageInstrumentTemplates;
use App\Models\AuditEntry;
use App\Models\InstrumentTemplate;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

class InstrumentTemplateResource extends Resource
{
    protected static ?string $model = InstrumentTemplate::class;

    protected static ?string $modelLabel = 'Templat Instrumen';

    protected static ?int $navigationSort = 110;

    protected static string|\UnitEnum|null $navigationGroup = 'Persiapan Penilaian';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('code')->label('Kode')->required()->maxLength(50)->unique(ignoreRecord: true),
            TextInput::make('name')->label('Nama')->required()->maxLength(255),
            Textarea::make('description')->label('Deskripsi')->maxLength(4000),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('code')->label('Kode')->searchable()->sortable(),
            TextColumn::make('name')->label('Nama')->searchable()->sortable(),
            TextColumn::make('versions_count')->counts('versions')->label('Versi')->sortable(),
        ])->recordActions([
            EditAction::make()->databaseTransaction()
                ->after(fn (InstrumentTemplate $record) => AuditEntry::record('instrument.template_updated', $record, Auth::guard('web')->user())),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageInstrumentTemplates::route('/')];
    }
}
