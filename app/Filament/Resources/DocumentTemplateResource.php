<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Pages\ManageDocumentTemplates;
use App\Models\AuditEntry;
use App\Models\DocumentTemplate;
use App\Services\Assessment\AssignmentLetters;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

class DocumentTemplateResource extends Resource
{
    protected static ?string $model = DocumentTemplate::class;

    protected static ?string $modelLabel = 'Templat Dokumen';

    protected static string|\UnitEnum|null $navigationGroup = 'Sistem';

    protected static ?int $navigationSort = 540;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->helperText('Nama pilihan templat surat.')
                ->hintIcon('heroicon-o-information-circle', 'Wajib, maksimal 255 karakter. Digunakan ketika operator memilih isi tambahan surat penugasan; tidak mengubah surat yang telah diunduh.')->label('Nama Templat')->maxLength(255)->required(),
            Textarea::make('body')
                ->hintIcon('heroicon-o-information-circle', 'Wajib, maksimal 5.000 karakter. Isi tambahan dapat menggunakan placeholder yang tercantum pada petunjuk. Sistem mengganti placeholder ketika PDF surat dibuat. Excel kredensial bukan surat bertemplat. Jangan menaruh kata sandi tetap dalam templat.')->label('Isi Tambahan')->maxLength(5000)->required()
                ->helperText(implode(' · ', array_map(fn (string $name): string => '{{ '.$name.' }}', AssignmentLetters::PLACEHOLDERS))),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([TextColumn::make('name')->label('Nama Templat')->searchable()->sortable()])
            ->recordActions([EditAction::make()->databaseTransaction()
                ->after(fn (DocumentTemplate $record) => AuditEntry::record('document.template_updated', $record, Auth::guard('web')->user()))]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageDocumentTemplates::route('/')];
    }
}
