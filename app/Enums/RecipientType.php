<?php

namespace App\Enums;

enum RecipientType: string
{
    case Internal = 'internal';
    case NamedExternal = 'external_named';
    case UnidentifiedExternal = 'external_unidentified';

    public function label(): string
    {
        return match ($this) {
            self::Internal => 'Pegawai Internal',
            self::NamedExternal => 'Penerima Eksternal Bernama',
            self::UnidentifiedExternal => 'Penerima Eksternal Tanpa Nama',
        };
    }
}
