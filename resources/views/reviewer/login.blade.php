@extends('reviewer.layout')
@section('title', 'Masuk')
@section('content')
    <div class="login-grid">
        <section class="login-intro">
            <span class="portal-kicker">Penilaian 360°</span>
            <h1>Portal Penilai</h1>
            <p>Masuk untuk melihat penugasan dan mengisi penilaian pegawai.</p>
            <div class="login-notice">
                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4m-4 4v2"/></svg>
                <p>Gunakan kredensial dari surat penugasan. Simpan surat tersebut secara rahasia.</p>
            </div>
        </section>
        <section class="portal-card login-card">
            <h2>Masuk ke Portal</h2>
            <form method="post" action="{{ route('reviewer.login') }}" class="portal-form">
                @csrf
                <label for="username">Nama Pengguna</label>
                <input id="username" name="username" type="text" value="{{ old('username') }}" placeholder="RV-XXXXXXXX" maxlength="16" autocomplete="username" autocapitalize="characters" spellcheck="false" required>
                <label for="password">Kata Sandi</label>
                <input id="password" name="password" type="password" maxlength="72" autocomplete="current-password" required>
                <button class="button button-primary" type="submit">Masuk</button>
            </form>
        </section>
    </div>
@endsection
