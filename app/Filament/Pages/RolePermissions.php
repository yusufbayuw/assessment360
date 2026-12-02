<?php

namespace App\Filament\Pages;

use App\Enums\AdminRole;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

class RolePermissions extends Page
{
    protected static ?string $title = 'Peran dan Izin';

    protected static string|\UnitEnum|null $navigationGroup = 'Sistem';

    protected string $view = 'filament.pages.role-permissions';

    public static function canAccess(): bool
    {
        return Auth::guard('web')->user()?->hasPermission('system') ?? false;
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);

        return [
            'roles' => AdminRole::cases(),
            'permissions' => [
                'master.read' => 'Lihat master data', 'master.write' => 'Ubah master data',
                'configuration' => 'Persiapan periode dan instrumen', 'reviewers' => 'Terbitkan akun dan surat penilai',
                'recipients' => 'Lihat pemetaan penerima', 'assignments' => 'Kelola penugasan',
                'monitoring' => 'Pantau pengisian', 'results' => 'Lihat hasil agregat',
                'publication' => 'Proses dan publikasikan hasil', 'development' => 'Kelola tindak lanjut',
                'system' => 'Kelola pengguna dan pengaturan', 'audit' => 'Lihat log audit',
            ],
        ];
    }
}
