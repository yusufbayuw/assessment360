<?php

namespace App\Filament\Support;

use App\Models\ApplicationSetting;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;

/** The fields contain only issuance parameters, never generated credentials. */
final class CredentialFields
{
    public static function expiry(): DateTimePicker
    {
        return DateTimePicker::make('expires_at')->label('Batas Akses Khusus (Opsional)')
            ->seconds(false)->timezone(fn () => ApplicationSetting::current()->timezone)
            ->helperText('Kosongkan untuk mengikuti tenggat periode.')
            ->hintIcon('heroicon-o-information-circle', 'Jika diisi, waktu harus setelah sekarang dan waktu mulai, paling lambat tenggat periode. Akun tidak dapat mengisi setelah batas efektifnya. Perpanjangan periode tidak otomatis memperpanjang batas khusus ini.');
    }

    public static function localExpiry(?string $value): ?string
    {
        return filled($value) ? CarbonImmutable::parse($value, config('app.timezone'))
            ->timezone(ApplicationSetting::current()->timezone)->format('Y-m-d\TH:i') : null;
    }

    public static function format(): Select
    {
        return Select::make('format')->label('Format Unduhan Rahasia')->options([
            'pdf' => 'PDF — Surat Penugasan', 'xlsx' => 'Excel (XLSX) — Daftar Kredensial',
        ])->default('pdf')->required()->selectablePlaceholder(false)
            ->helperText('PDF berupa surat, XLSX berupa daftar kredensial.')
            ->hintIcon('heroicon-o-information-circle', 'Dokumen dapat memuat kata sandi aktif dan wajib dirahasiakan. PDF dapat memakai templat, sedangkan Excel memuat daftar kredensial. Format tidak memengaruhi akun, penugasan atau skor.');
    }

    public static function confirmation(string $label, string $hint, string $detail): Checkbox
    {
        return Checkbox::make('confirmed')->label($label)->accepted()->required()
            ->helperText($hint)->hintIcon('heroicon-o-information-circle', $detail);
    }
}
