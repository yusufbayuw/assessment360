@extends('reviewer.layout')
@section('title', 'Penugasan Saya')
@section('content')
    <div class="portal-hero">
        <div>
            <span class="portal-kicker">Penugasan Saya</span>
            <h1>{{ $period->name }}</h1>
            @if($period->description)<p>{{ $period->description }}</p>@endif
        </div>
        <div class="portal-deadline"><strong>Tenggat Penilaian</strong><br>{{ $period->ends_at->timezone($settings->timezone)->translatedFormat('d M Y, H:i T') }}</div>
    </div>
    <div class="portal-summary portal-card">
        <div>
            <strong>{{ $completed }} dari {{ $assignments->count() }} selesai</strong>
            <p>{{ $settings->instructions ?: 'Pilih pegawai, isi penilaian, lalu tinjau jawaban sebelum mengirim.' }}</p>
        </div>
        @if($assignments->isNotEmpty())
            <progress value="{{ $completed }}" max="{{ $assignments->count() }}" aria-label="Kemajuan pengisian"></progress>
        @endif
    </div>
    @unless($period->acceptsResponses())
        <p class="portal-notice">Pengisian periode saat ini belum tersedia.</p>
    @endunless
    <h2 class="portal-heading">Pegawai yang Dinilai</h2>
    <div class="portal-assignments">
        @forelse($assignments as $assignment)
            <article class="portal-card portal-assignment">
                <div>
                    <h3>{{ $assignment->participant->identity_snapshot['name'] }}</h3>
                    <p>{{ $assignment->participant->identity_snapshot['unit'] }} · {{ $assignment->categoryLabel() }}</p>
                </div>
                <span class="portal-badge status-{{ $assignment->status->value }}">{{ $assignment->status->label() }}</span>
                @if($period->acceptsResponses() || $assignment->status === \App\Enums\AssignmentStatus::Completed)
                    <a class="button button-quiet" href="{{ route('reviewer.assignment', $assignment) }}">
                        {{ match($assignment->status) {
                            \App\Enums\AssignmentStatus::Completed => 'Lihat Status',
                            \App\Enums\AssignmentStatus::Draft => 'Lanjutkan',
                            default => 'Mulai Penilaian',
                        } }}
                    </a>
                @endif
            </article>
        @empty
            <div class="portal-card portal-empty">Belum ada penugasan untuk akun ini.</div>
        @endforelse
    </div>
@endsection
