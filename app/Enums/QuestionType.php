<?php

namespace App\Enums;

enum QuestionType: string
{
    case Likert = 'likert';
    case Number = 'numeric';
    case SingleChoice = 'single_choice';
    case MultipleChoice = 'multiple_choice';
    case ShortText = 'short_text';
    case LongText = 'long_text';
    case Boolean = 'yes_no';

    public function label(): string
    {
        return match ($this) {
            self::Likert => 'Skala Likert',
            self::Number => 'Nilai Numerik',
            self::SingleChoice => 'Pilihan Tunggal',
            self::MultipleChoice => 'Pilihan Majemuk',
            self::ShortText => 'Teks Pendek',
            self::LongText => 'Teks Panjang',
            self::Boolean => 'Ya/Tidak',
        };
    }

    public function hasOptions(): bool
    {
        return in_array($this, [self::Likert, self::SingleChoice, self::MultipleChoice, self::Boolean], true);
    }

    public function isText(): bool
    {
        return in_array($this, [self::ShortText, self::LongText], true);
    }
}
