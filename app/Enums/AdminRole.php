<?php

namespace App\Enums;

enum AdminRole: string
{
    case SuperAdministrator = 'super_admin';
    case HumanResources = 'hr';
    case Analyst = 'analyst';
    case Monitor = 'monitor';

    public const array PERMISSIONS = [
        'master.read' => 'Lihat master data', 'master.write' => 'Ubah master data',
        'configuration' => 'Persiapan periode dan instrumen', 'reviewers' => 'Lihat daftar akun penilai',
        'recipients' => 'Kelola penerima, akun, kredensial dan surat penilai', 'assignments' => 'Kelola penugasan',
        'monitoring' => 'Pantau pengisian dan kecukupan', 'results' => 'Lihat hasil agregat',
        'results.export' => 'Ekspor hasil agregat', 'results.process' => 'Proses hasil',
        'publication' => 'Setujui publikasi hasil', 'development' => 'Kelola tindak lanjut',
        'employee_portal.manage' => 'Kelola akun dan konfirmasi hasil pegawai',
        'system' => 'Kelola pengguna dan pengaturan', 'audit' => 'Lihat log audit',
    ];

    public const array UNIT_PERMISSIONS = ['monitoring', 'results', 'results.export'];

    public static function delegablePermissions(): array
    {
        return array_diff_key(self::PERMISSIONS, array_flip(['system', 'audit']));
    }

    public function label(): string
    {
        return match ($this) {
            self::SuperAdministrator => 'Administrator Sistem',
            self::HumanResources => 'SDM',
            self::Analyst => 'Analis Penilaian',
            self::Monitor => 'Pemantau',
        };
    }

    public function allows(string $permission): bool
    {
        $roles = match ($permission) {
            'master.read' => self::cases(),
            'master.write', 'configuration', 'reviewers', 'assignments', 'development', 'results.process', 'publication' => [self::SuperAdministrator, self::HumanResources],
            'recipients', 'employee_portal.manage' => [self::SuperAdministrator, self::HumanResources],
            'monitoring' => [self::SuperAdministrator, self::HumanResources, self::Monitor],
            'results', 'results.export' => [self::SuperAdministrator, self::HumanResources, self::Analyst],
            'system', 'audit' => [self::SuperAdministrator],
            default => [],
        };

        return in_array($this, $roles, true);
    }
}
