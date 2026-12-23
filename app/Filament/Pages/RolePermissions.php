<?php

namespace App\Filament\Pages;

use App\Enums\AdminRole;
use App\Filament\Resources\CustomAdminRoleResource;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class RolePermissions extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Peran dan Izin';

    protected static string|\UnitEnum|null $navigationGroup = 'Sistem';

    protected static ?int $navigationSort = 520;

    protected string $view = 'filament.pages.role-permissions';

    public static function canAccess(): bool
    {
        return Auth::guard('web')->user()?->hasPermission('system') ?? false;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('customRoles')->label('Kelola Peran Khusus')->icon('heroicon-o-user-group')
                ->url(CustomAdminRoleResource::getUrl()),
        ];
    }

    private function matrix(): array
    {
        abort_unless(static::canAccess(), 403);

        return [
            'roles' => AdminRole::cases(),
            'permissions' => AdminRole::PERMISSIONS,
        ];
    }

    public function table(Table $table): Table
    {
        abort_unless(static::canAccess(), 403);

        return $table->heading('Matriks Peran Bawaan')
            ->description('Peran bawaan tetap tersedia dan tidak dapat diubah. Buat peran khusus untuk kombinasi izin lain.')
            ->records(function (?string $search): Collection {
                $matrix = $this->matrix();

                return collect($matrix['permissions'])->mapWithKeys(fn (string $label, string $permission): array => [
                    $permission => ['permission' => $label, ...collect($matrix['roles'])->mapWithKeys(fn (AdminRole $role): array => [$role->value => $role->allows($permission)])->all()],
                ])->when(filled($search), fn (Collection $rows): Collection => $rows->filter(fn (array $row): bool => Str::contains(Str::lower($row['permission']), Str::lower($search))));
            })
            ->columns([
                TextColumn::make('permission')->label('Izin')->wrap(),
                ...array_map(fn (AdminRole $role): IconColumn => IconColumn::make($role->value)->label($role->label())->boolean(), AdminRole::cases()),
            ])
            ->searchable()->paginated(false);
    }
}
