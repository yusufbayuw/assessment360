<?php

namespace App\Filament\Auth;

use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Schemas\Components\Component;
use Filament\Support\Components\Attributes\Exposed;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

class Login extends BaseLogin
{
    // The approved synthetic workload is ten distinct administrators on one NAT.
    // Keep the native five-failure budget and bound all password requests separately.
    private const int IP_REQUEST_LIMIT = 15;

    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        // Leave the native MFA challenge, including its own limiter, untouched.
        if ($this->isSubmittingMultiFactorChallenge()) {
            return parent::authenticate();
        }

        // Serialize password checks per IP across HTTP workers. Without this, concurrent
        // guesses could all pass the failure-budget check before any failure is counted.
        try {
            return Cache::store(config('cache.limiter'))->lock($this->ipKey('lock'), 30)
                ->block(10, fn (): ?LoginResponse => parent::authenticate());
        } catch (LockTimeoutException) {
            $this->getRateLimitedNotification(new TooManyRequestsException(
                static::class, 'authenticate', request()->ip(), 1,
            ))?->send();

            return null;
        }
    }

    protected function rateLimit($maxAttempts, $decaySeconds = 60, $method = null, $component = null)
    {
        if ($method !== null && $method !== 'authenticate') {
            parent::rateLimit($maxAttempts, $decaySeconds, $method, $component);

            return;
        }

        $email = $this->data['email'] ?? '';
        $normalized = is_string($email) ? mb_strtolower(trim($email)) : '';
        $account = $this->ipKey('account').':'.hash('sha256', $normalized);
        $requests = $this->ipKey('requests');
        $failures = $this->ipKey('failures');
        foreach ([$account => $maxAttempts, $failures => $maxAttempts, $requests => self::IP_REQUEST_LIMIT] as $key => $limit) {
            if (RateLimiter::tooManyAttempts($key, $limit)) {
                throw new TooManyRequestsException(
                    static::class, 'authenticate', request()->ip(), max(1, RateLimiter::availableIn($key)),
                );
            }
        }

        // Reserve an attempt before any database/password work. Malformed submissions
        // and repeated successful logins also consume the bounded request budgets.
        RateLimiter::hit($account, $decaySeconds);
        RateLimiter::hit($requests, $decaySeconds);
    }

    protected function throwFailureValidationException(): never
    {
        // Native Filament calls this for wrong credentials, unknown/disabled users
        // and rejected panel access. A success never clears another user's failures.
        RateLimiter::hit($this->ipKey('failures'), 60);
        parent::throwFailureValidationException();
    }

    private function ipKey(string $kind): string
    {
        return 'assessment360:admin-login:'.$kind.':'.hash('sha256', (string) request()->ip());
    }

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
