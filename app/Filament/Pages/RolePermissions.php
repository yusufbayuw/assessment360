<?php

namespace App\Filament\Pages;

use App\Enums\AdminRole;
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

    private function matrix(): array
    {
        abort_unless(static::canAccess(), 403);

        return [
            'roles' => AdminRole::cases(),
            'permissions' => [
                'master.read' => 'Lihat master data', 'master.write' => 'Ubah master data',
                'configuration' => 'Persiapan periode dan instrumen', 'reviewers' => 'Lihat daftar akun penilai',
                'recipients' => 'Kelola penerima, akun, kredensial dan surat penilai', 'assignments' => 'Kelola penugasan',
                'monitoring' => 'Pantau pengisian', 'results' => 'Lihat hasil agregat',
                'publication' => 'Proses dan publikasikan hasil', 'development' => 'Kelola tindak lanjut',
                'system' => 'Kelola pengguna dan pengaturan', 'audit' => 'Lihat log audit',
            ],
        ];
    }

    public function table(Table $table): Table
    {
        abort_unless(static::canAccess(), 403);

        return $table->heading('Matriks Hak Akses')
            ->description('Informasi izin bawaan sistem. Matriks ini bersifat hanya baca.')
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
