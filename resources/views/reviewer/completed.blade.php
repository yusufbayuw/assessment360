@extends('reviewer.layout')
@section('title', 'Penilaian Selesai')
@section('content')
    <section class="portal-card completed-card" aria-labelledby="completed-heading">
        @svg('heroicon-o-check-circle', 'portal-icon')
        <h1 id="completed-heading">Penilaian Terkirim</h1>
        <p>Penilaian untuk <strong>{{ $assignment->participant->identity_snapshot['name'] }}</strong> telah diterima.</p>
        @if($next)
            <a class="button button-primary" href="{{ route('reviewer.assignment', $next) }}">Lanjut ke Penugasan Berikutnya @svg('heroicon-o-arrow-right', 'portal-icon')</a>
        @endif
        <a class="button {{ $next ? 'button-quiet' : 'button-primary' }}" href="{{ route('reviewer.home') }}">Kembali ke Penugasan @svg('heroicon-o-arrow-right', 'portal-icon')</a>
    </section>
@endsection
