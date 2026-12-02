<?php

namespace App\Enums;

enum ResultStatus: string
{
    case Valid = 'valid';
    case Missing = 'missing';
    case Insufficient = 'insufficient';
    case Suppressed = 'suppressed';
    case NotApplicable = 'not_applicable';

    public function label(): string
    {
        return match ($this) {
            self::Valid => 'Valid',
            self::Missing => 'Belum Tersedia',
            self::Insufficient => 'Jawaban Valid Tidak Cukup',
            self::Suppressed => 'Disembunyikan untuk Kerahasiaan',
            self::NotApplicable => 'Tidak Berlaku',
        };
    }
}
