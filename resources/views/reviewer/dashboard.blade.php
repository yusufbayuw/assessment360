@extends('reviewer.layout')
@section('title', 'Penugasan Saya')
@section('content')
    @php
        $open = $period->acceptsResponses();
        $deadline = $deadline->timezone($settings->timezone);
        $remaining = $total - $completed;
    @endphp
    <div class="dashboard-layout">
        <section class="dashboard-hero">
            <div class="dashboard-hero-copy">
                <p class="portal-kicker">Portal Penilai</p>
                <h1>Penugasan saya</h1>
                <p>{{ $period->name }}</p>
                @if($period->description)<p class="period-description">{{ $period->description }}</p>@endif
            </div>
            <div class="portal-deadline">
                @svg('heroicon-o-calendar-days', 'portal-icon')
                <div><strong>Tenggat penilaian</strong><br><time datetime="{{ $deadline->toIso8601String() }}">{{ $deadline->translatedFormat('d M Y, H:i T') }}</time></div>
            </div>
        </section>

        <div class="dashboard-content">
            <section aria-labelledby="assignments-heading">
                <div class="section-heading"><h2 id="assignments-heading">Pegawai yang dinilai</h2><span>{{ $assignments->count() }} dari {{ $total }} penugasan</span></div>
                @unless($open)
                    <p class="portal-notice">@svg('heroicon-o-clock', 'portal-icon') Pengisian periode saat ini belum tersedia.</p>
                @endunless
                @if($open && $next)
                    <div class="portal-card portal-next">
                        <strong>{{ $next->status === \App\Enums\AssignmentStatus::Draft ? 'Lanjutkan draf' : 'Penugasan berikutnya' }}</strong>
                        <p>{{ $next->participant->identity_snapshot['name'] }}</p>
                        <a class="button button-primary" href="{{ route('reviewer.assignment', $next) }}">{{ $next->status === \App\Enums\AssignmentStatus::Draft ? 'Lanjutkan Penilaian' : 'Mulai Penugasan Berikutnya' }} @svg('heroicon-o-arrow-right', 'portal-icon')</a>
                    </div>
                @endif
                <form method="get" action="{{ route('reviewer.home') }}" class="portal-card assignment-filter">
                    <div class="portal-field">
                        <label for="assignment-search">Cari nama pegawai atau unit</label>
                        <input id="assignment-search" type="search" name="q" maxlength="120" value="{{ $search }}" placeholder="Nama atau unit">
                    </div>
                    <div class="portal-field">
                        <label for="assignment-status">Status penugasan</label>
                        <select id="assignment-status" name="status">
                            <option value="all" @selected($filterStatus === 'all')>Semua</option>
                            <option value="incomplete" @selected($filterStatus === 'incomplete')>Belum Selesai</option>
                            <option value="completed" @selected($filterStatus === 'completed')>Selesai</option>
                        </select>
                    </div>
                    <button class="button button-quiet" type="submit">Terapkan Filter</button>
                </form>
                <div class="portal-assignments">
                    @forelse($assignments as $assignment)
                        @php
                            $person = $assignment->participant->identity_snapshot;
                            $done = $assignment->status === \App\Enums\AssignmentStatus::Completed;
                            $initials = collect(preg_split('/\s+/u', trim($person['name'])))->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('');
                        @endphp
                        <article class="portal-card portal-assignment">
                            <div class="assignment-person">
                                <span class="person-avatar" aria-hidden="true">{{ $initials }}</span>
                                <div><h3>{{ $person['name'] }}</h3><p>{{ $person['unit'] }} · {{ $assignment->categoryLabel() }}</p></div>
                            </div>
                            <span class="portal-badge status-{{ $assignment->status->value }}">{{ $assignment->status->label() }}</span>
                            @if($open || $done)
                                <a class="button {{ $done ? 'button-quiet' : 'button-tinted' }}" href="{{ route('reviewer.assignment', $assignment) }}">
                                    {{ match($assignment->status) {
                                        \App\Enums\AssignmentStatus::Completed => 'Lihat Status',
                                        \App\Enums\AssignmentStatus::Draft => 'Lanjutkan',
                                        default => 'Mulai Penilaian',
                                    } }}
                                    @svg('heroicon-o-arrow-right', 'portal-icon')
                                </a>
                            @endif
                        </article>
                    @empty
                        <div class="portal-card portal-empty">@svg('heroicon-o-clipboard-document-list', 'portal-icon')<p>{{ $total === 0 ? 'Belum ada penugasan untuk akun ini.' : 'Tidak ada penugasan yang sesuai dengan filter.' }}</p></div>
                    @endforelse
                </div>
            </section>
            <aside class="portal-card progress-card" aria-labelledby="progress-heading">
                <h2 id="progress-heading">Kemajuan pengisian</h2>
                <p class="progress-total"><strong>{{ $completed }}</strong> dari {{ $total }} selesai</p>
                @if($total > 0)
                    <progress value="{{ $completed }}" max="{{ $total }}" aria-label="Kemajuan pengisian"></progress>
                @endif
                <p class="progress-note">{{ $remaining > 0 ? $remaining.' penugasan tersisa' : ($completed > 0 ? 'Semua penugasan selesai.' : 'Belum ada penugasan.') }}</p>
                @if($settings->instructions)<p class="progress-instructions">{{ $settings->instructions }}</p>@endif
            </aside>
        </div>
    </div>
@endsection
