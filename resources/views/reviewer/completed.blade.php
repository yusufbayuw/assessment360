@extends('reviewer.layout')
@section('title', 'Penilaian Selesai')
@section('content')
    <div class="portal-card completed-card">
        <span class="portal-badge status-completed">Selesai</span>
        <h1>Penilaian Terkirim</h1>
        <p>Penilaian untuk <strong>{{ $assignment->participant->identity_snapshot['name'] }}</strong> telah diterima.</p>
        <a class="button button-primary" href="{{ route('reviewer.home') }}">Kembali ke Penugasan</a>
    </div>
@endsection
