<?php

namespace App\Enums;

enum AdminRole: string
{
    case SuperAdministrator = 'super_admin';
    case HumanResources = 'hr';
    case Analyst = 'analyst';
    case Monitor = 'monitor';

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
            'master.write', 'configuration', 'reviewers', 'assignments', 'development', 'publication' => [self::SuperAdministrator, self::HumanResources],
            'recipients' => [self::SuperAdministrator, self::HumanResources],
            'monitoring' => [self::SuperAdministrator, self::HumanResources, self::Monitor],
            'results' => [self::SuperAdministrator, self::HumanResources, self::Analyst],
            'system', 'audit' => [self::SuperAdministrator],
            default => [],
        };

        return in_array($this, $roles, true);
    }
}
