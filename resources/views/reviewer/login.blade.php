@extends('reviewer.layout')
@section('title', 'Masuk')
@section('content')
    <div class="login-grid">
        <section class="login-card" aria-labelledby="login-heading">
            <p class="portal-kicker">Portal Penilai</p>
            <h1 id="login-heading">Masuk ke Portal</h1>
            <p class="login-description">Gunakan nama pengguna dan kata sandi dari surat penugasan Anda.</p>

            <form method="post" action="{{ route('reviewer.login') }}" class="portal-form">
                @csrf
                <div class="portal-field">
                    <label for="username">Nama pengguna</label>
                    <input id="username" name="username" aria-describedby="reviewer-login-name-help{{ $errors->has('username') ? ' portal-errors' : '' }}" type="text" placeholder="Contoh: {{ $settings->reviewer_username_prefix }}-XXXXXXXX" maxlength="16" autocomplete="username" autocapitalize="characters" spellcheck="false" required @error('username') aria-invalid="true" @enderror>
                    <x-field-guidance hint="Gunakan username dari surat penugasan." detail="Ini akun penilai untuk satu periode, bukan email panel administrasi. Salin username yang diterbitkan SDM secara utuh. Akun yang dicabut atau kedaluwarsa tidak dapat digunakan." id="reviewer-login-name-help" label="Nama pengguna" />
                </div>
                <div class="portal-field">
                    <label for="password">Kata sandi</label>
                    <div class="password-field">
                        <input id="password" name="password" aria-describedby="reviewer-login-password-help{{ $errors->has('password') ? ' portal-errors' : '' }}" type="password" maxlength="72" autocomplete="current-password" required @error('password') aria-invalid="true" @enderror>
                        <button class="password-toggle" type="button" data-password-toggle aria-controls="password" aria-pressed="false" hidden>Lihat</button>
                    </div>
                    <x-field-guidance hint="Masukkan kata sandi sesuai surat terbaru." detail="Jaga kerahasiaan password. Jika SDM melakukan reset, gunakan kredensial baru; password lama tidak berlaku. Percobaan login berulang dibatasi. Hubungi SDM jika akses bermasalah." id="reviewer-login-password-help" label="Kata sandi" />
                </div>
                <button class="button button-primary login-submit" type="submit">Masuk @svg('heroicon-o-arrow-right', 'portal-icon')</button>
            </form>
            @if(\App\Services\Assessment\EmployeePortal::available())
                <a class="button button-quiet mt-4" href="{{ route('employee-portal.home') }}">Masuk sebagai pegawai yang dinilai</a>
            @endif
            <aside class="login-notice">
                @svg('heroicon-o-lock-closed', 'portal-icon')
                <div><strong>Jaga kerahasiaan akun</strong><p>Hubungi SDM jika Anda belum menerima surat penugasan atau tidak bisa masuk.</p></div>
            </aside>
        </section>
        <aside class="login-visual" aria-label="Proses penilaian">
            <img src="{{ asset('images/assessment-workspace.webp') }}" alt="" fetchpriority="high" width="1100" height="1375">
            <div class="login-visual-content">
                <h2>Langkah penilaian</h2>
                <ol>
                    <li>Pilih penugasan</li>
                    <li>Isi penilaian</li>
                    <li>Tinjau dan kirim</li>
                </ol>
            </div>
        </aside>
    </div>
@endsection
