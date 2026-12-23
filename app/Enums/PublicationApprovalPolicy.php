<?php

namespace App\Enums;

enum PublicationApprovalPolicy: string
{
    case Direct = 'direct';
    case MakerChecker = 'maker_checker';

    public function label(): string
    {
        return match ($this) {
            self::Direct => 'Persetujuan langsung',
            self::MakerChecker => 'Maker-checker (dua pengguna)',
        };
    }
}
