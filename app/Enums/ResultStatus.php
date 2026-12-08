<?php

namespace App\Enums;

enum ResultStatus: string
{
    case Valid = 'valid';
    case Missing = 'missing';
    case Insufficient = 'insufficient';
    case Suppressed = 'suppressed';
    case NotApplicable = 'not_applicable';

    public function explanation(): string
    {
        return match ($this) {
            self::Valid => 'Skor tersedia sesuai aturan penilaian. Valid bukan berarti memenuhi target kinerja.',
            self::Missing => 'Data penilaian yang diperlukan belum tersedia.',
            self::Insufficient => 'Jumlah jawaban yang dapat dinilai belum mencapai minimum.',
            self::Suppressed => 'Hasil tidak ditampilkan karena aturan kerahasiaan atau minimum pengiriman.',
            self::NotApplicable => 'Jawaban yang tersedia tidak menghasilkan skor yang berlaku.',
        };
    }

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
