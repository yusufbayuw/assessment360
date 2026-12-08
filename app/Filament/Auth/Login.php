<?php

namespace App\Filament\Auth;

use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Schemas\Components\Component;

class Login extends BaseLogin
{
    protected function getEmailFormComponent(): Component
    {
        return parent::getEmailFormComponent()
            ->helperText('Gunakan email pengguna administrasi.')
            ->hintIcon('heroicon-o-information-circle', 'Email harus terdaftar pada akun administrasi yang aktif. Username dari surat penugasan digunakan di portal penilai, bukan di panel ini.');
    }

    protected function getPasswordFormComponent(): Component
    {
        return parent::getPasswordFormComponent()
            ->helperText('Masukkan kata sandi akun administrasi.')
            ->hintIcon('heroicon-o-information-circle', 'Gunakan kata sandi terakhir yang berlaku untuk email Anda. Percobaan login berulang dibatasi. Hubungi administrator sistem jika akses bermasalah.');
    }

    protected function getRememberFormComponent(): Component
    {
        return parent::getRememberFormComponent()
            ->helperText('Gunakan hanya pada perangkat pribadi tepercaya.')
            ->hintIcon('heroicon-o-information-circle', 'Pilihan ini mengizinkan login diingat melalui cookie sesuai mekanisme sesi. Hindari pada komputer bersama; pilih Keluar setelah selesai. Tidak menambah hak akses.');
    }
}
