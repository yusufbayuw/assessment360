@extends('reviewer.layout', ['portalGuard' => 'employee_portal'])
@section('title', 'Portal Pegawai')
@section('content')
    <section class="portal-card employee-portal-card" aria-labelledby="login-heading">
        <p class="portal-kicker">Portal Pegawai</p>
        <h1 id="login-heading">Masuk untuk melihat hasil</h1>
        <p class="login-description">Gunakan nomor pegawai dan kata sandi akun portal pegawai dari SDM. Akun penilai tidak berlaku di sini.</p>
        <form method="post" action="{{ route('employee-portal.login') }}" class="portal-form">
            @csrf
            <div class="portal-field">
                <label for="username">Nomor pegawai</label>
                <input id="username" name="username" type="text" maxlength="50" autocomplete="username" required @error('username') aria-invalid="true" aria-describedby="portal-errors" @enderror>
            </div>
            <div class="portal-field">
                <label for="password">Kata sandi</label>
                <div class="password-field">
                    <input id="password" name="password" type="password" maxlength="72" autocomplete="current-password" required @error('password') aria-invalid="true" aria-describedby="portal-errors" @enderror>
                    <button class="password-toggle" type="button" data-password-toggle aria-controls="password" aria-pressed="false" hidden>Lihat</button>
                </div>
            </div>
            <button class="button button-primary login-submit" type="submit">Masuk</button>
        </form>
        <p class="login-description">Hubungi SDM jika Anda belum menerima akun atau tidak dapat masuk.</p>
        <a class="button button-quiet" href="{{ route('reviewer.home') }}">Kembali ke portal penilai</a>
    </section>
@endsection
