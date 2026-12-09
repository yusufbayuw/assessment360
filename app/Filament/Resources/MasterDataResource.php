<?php

namespace App\Filament\Resources;

use App\Filament\Support\ReadOnlyPresentation;
use App\Models\MasterRecord;
use App\Services\Assessment\MasterDataDeletion;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

abstract class MasterDataResource extends Resource
{
    protected static string|\UnitEnum|null $navigationGroup = 'Master Data';

    abstract protected static function fields(): array;

    abstract protected static function columns(): array;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([...static::fields(), Toggle::make('active')
            ->helperText('Nonaktifkan data yang tidak lagi digunakan.')
            ->hintIcon('heroicon-o-information-circle', 'Data nonaktif tidak dipilih sebagai referensi baru dalam operasi yang mensyaratkan data aktif. Relasi dan histori yang sudah tersimpan tidak otomatis dihapus. Penonaktifan bukan penghapusan permanen.')->label('Aktif')->default(true)]);
    }

    public static function table(Table $table): Table
    {
        return $table->stackedOnMobile()
            ->columns([...static::columns(), IconColumn::make('active')->label('Aktif')->boolean()->sortable()])
            ->filters([TernaryFilter::make('active')->modifyFormFieldUsing(fn ($field) => $field->helperText('Saring data aktif atau nonaktif.')->hintIcon('heroicon-o-information-circle', 'Memilih filter tidak mengubah status aktif data. Gunakan aksi edit/nonaktifkan jika ingin mengubah status.'))->label('Aktif')])
            ->recordActions([
                EditAction::make()->databaseTransaction(),
                Action::make('deleteMaster')->label('Hapus Permanen')->color('danger')->icon('heroicon-o-trash')
                    ->authorize('delete')->visible(fn (MasterRecord $record): bool => Gate::allows('delete', $record))
                    ->requiresConfirmation()->modalHeading('Periksa penghapusan permanen')
                    ->modalDescription('Penghapusan hanya dapat dilakukan jika data nonaktif dan tidak digunakan oleh relasi lain. Histori dan audit tidak dihapus.')
                    ->schema(fn (MasterRecord $record): array => ReadOnlyPresentation::deletion(app(MasterDataDeletion::class)->blockers($record)))
                    ->modalSubmitAction(fn (Action $action, MasterRecord $record) => app(MasterDataDeletion::class)->blockers($record) === [] ? $action->label('Hapus Permanen') : false)
                    ->action(function (MasterRecord $record): void {
                        app(MasterDataDeletion::class)->delete(Auth::guard('web')->user(), $record);
                        Notification::make()->success()->title('Data master dihapus')->send();
                    }),
            ])
            ->toolbarActions([
                BulkAction::make('deactivate')->label('Nonaktifkan')->requiresConfirmation()
                    ->visible(fn (): bool => static::canCreate())
                    ->action(function (Collection $records): void {
                        DB::transaction(function () use ($records): void {
                            foreach ($records as $record) {
                                /** @var MasterRecord $record */
                                Gate::authorize('update', $record);
                                $record->update(['active' => false]);
                            }
                        });
                    })->deselectRecordsAfterCompletion(),
            ]);
    }
}
