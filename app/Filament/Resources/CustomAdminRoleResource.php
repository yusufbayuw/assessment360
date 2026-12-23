<?php

namespace App\Filament\Resources;

use App\Enums\AdminRole;
use App\Filament\Resources\Pages\ManageCustomAdminRoles;
use App\Models\CustomAdminRole;
use Closure;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class CustomAdminRoleResource extends Resource
{
    protected static ?string $model = CustomAdminRole::class;

    protected static ?string $modelLabel = 'Peran Khusus';

    protected static bool $shouldRegisterNavigation = false;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('Nama peran')->required()->maxLength(255)->unique(ignoreRecord: true),
            CheckboxList::make('permissions')->label('Izin')->options(AdminRole::delegablePermissions())->columns(['default' => 1, 'md' => 2])
                ->required()->columnSpanFull()
                ->rule(fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_array($value) && in_array('results.export', $value, true) && ! in_array('results', $value, true)) {
                        $fail('Ekspor hasil memerlukan izin melihat hasil.');
                    }
                })
                ->helperText('Perubahan berlaku bagi seluruh pengguna peran ini. Izin sistem dan audit hanya untuk Administrator Sistem. Cakupan unit diatur pada pengguna.'),
            Toggle::make('active')->label('Aktif')->default(true)
                ->helperText('Menonaktifkan peran menghentikan akses pengguna terkait tanpa menghapus riwayat.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->stackedOnMobile()->columns([
            TextColumn::make('name')->label('Nama peran')->searchable()->sortable(),
            TextColumn::make('permissions')->label('Izin')->formatStateUsing(fn (string $state): string => AdminRole::PERMISSIONS[$state] ?? $state)->listWithLineBreaks()->limitList(4)->expandableLimitedList(),
            IconColumn::make('active')->label('Aktif')->boolean(),
        ])->recordActions([EditAction::make()->databaseTransaction()])
            ->emptyStateHeading('Belum ada peran khusus');
    }

    public static function getPages(): array
    {
        return ['index' => ManageCustomAdminRoles::route('/')];
    }
}
