<?php

namespace App\Enums;

enum ResultValidity: string
{
    case Normal = 'normal';
    case Review = 'review';
    case ReplacementPending = 'replacement_pending';
    case Superseded = 'superseded';

    public function label(): string
    {
        return match ($this) {
            self::Normal => 'Berlaku',
            self::Review => 'Dalam peninjauan',
            self::ReplacementPending => 'Pengganti diproses',
            self::Superseded => 'Digantikan',
        };
    }
}
