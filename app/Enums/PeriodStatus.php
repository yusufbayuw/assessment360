<?php

namespace App\Enums;

enum PeriodStatus: string
{
    case Draft = 'draft';
    case Scheduled = 'scheduled';
    case Open = 'open';
    case Closed = 'closed';
    case Processing = 'processing';
    case Finalized = 'finalized';
    case Published = 'published';
    case Archived = 'archived';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draf',
            self::Scheduled => 'Terjadwal',
            self::Open => 'Dibuka',
            self::Closed => 'Ditutup',
            self::Processing => 'Diproses',
            self::Finalized => 'Difinalisasi',
            self::Published => 'Dipublikasikan',
            self::Archived => 'Diarsipkan',
        };
    }
}
