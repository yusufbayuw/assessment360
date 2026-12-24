@extends('reviewer.layout', ['portalGuard' => 'employee_portal'])
@section('title', 'Ganti Kata Sandi')
@section('content')
    <section class="portal-card employee-portal-card" aria-labelledby="password-heading">
        <h1 id="password-heading">Buat kata sandi pribadi</h1>
        <p class="login-description">Kata sandi sementara harus diganti sebelum Anda dapat melihat hasil. Gunakan minimal 12 karakter dan jangan bagikan kepada siapa pun.</p>
        <form method="post" action="{{ route('employee-portal.password') }}" class="portal-form">
            @csrf
            <div class="portal-field">
                <label for="password">Kata sandi baru</label>
                <input id="password" name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required @error('password') aria-invalid="true" aria-describedby="portal-errors" @enderror>
            </div>
            <div class="portal-field">
                <label for="password_confirmation">Ulangi kata sandi baru</label>
                <input id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="72" autocomplete="new-password" required @if($errors->has('password')) aria-describedby="portal-errors" @endif>
            </div>
            <button class="button button-primary" type="submit">Simpan kata sandi</button>
        </form>
    </section>
@endsection
