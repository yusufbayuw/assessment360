<?php

namespace App\Enums;

enum AssignmentStatus: string
{
    case Pending = 'pending';
    case Draft = 'draft';
    case Completed = 'completed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Belum Diisi',
            self::Draft => 'Draf',
            self::Completed => 'Selesai',
        };
    }
}
