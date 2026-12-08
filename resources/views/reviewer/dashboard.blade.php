@extends('reviewer.layout')
@section('title', 'Penugasan Saya')
@section('content')
    @php
        $open = $period->acceptsResponses();
        $deadline = $deadline->timezone($settings->timezone);
        $remaining = $total - $completed;
        $upcoming = $period->status === \App\Enums\PeriodStatus::Scheduled && $period->starts_at > now();
        $filtered = $search !== '' || $filterStatus !== 'all';
    @endphp
    <div class="dashboard-layout">
        <section class="dashboard-hero">
            <div class="dashboard-hero-copy">
                <p class="portal-kicker">Portal Penilai</p>
                <h1>Penugasan saya</h1>
                <p>{{ $period->name }}</p>
                @if($period->description)<p class="period-description">{{ $period->description }}</p>@endif
            </div>
            <div class="dashboard-summary">
                <div class="hero-progress" aria-label="Kemajuan pengisian">
                    <div class="hero-progress-count"><strong>{{ $completed }}/{{ $total }}</strong><span>{{ $total === 0 ? 'Belum ada tugas' : ($remaining === 0 ? 'Semua selesai' : 'Selesai') }}</span></div>
                    @if($total > 0)
                        <progress value="{{ $completed }}" max="{{ $total }}" aria-label="Kemajuan pengisian"></progress>
                        <p>{{ $remaining > 0 ? $remaining.' penugasan tersisa' : 'Terima kasih, seluruh penugasan selesai.' }}</p>
                    @endif
                </div>
                <div class="portal-deadline">
                    @svg('heroicon-o-calendar-days', 'portal-icon')
                    <div><strong>{{ $upcoming ? 'Pengisian mulai' : 'Tenggat penilaian' }}</strong><br><time datetime="{{ ($upcoming ? $period->starts_at : $deadline)->toIso8601String() }}">{{ ($upcoming ? $period->starts_at->timezone($settings->timezone) : $deadline)->translatedFormat('d M Y, H:i T') }}</time></div>
                </div>
            </div>
        </section>

        <div @class(['dashboard-content', 'dashboard-content-wide' => !$settings->instructions])>
            <section aria-labelledby="assignments-heading">
                <div class="section-heading"><h2 id="assignments-heading">Pegawai yang dinilai</h2><span>{{ $assignments->count() }} dari {{ $total }} penugasan</span></div>
                @unless($open)
                    <div class="portal-notice">@svg('heroicon-o-clock', 'portal-icon') <div><strong>{{ $upcoming ? 'Pengisian belum dibuka' : 'Pengisian tidak tersedia' }}</strong><p>{{ $upcoming ? 'Anda dapat mulai pada '.$period->starts_at->timezone($settings->timezone)->translatedFormat('d M Y, H:i T').'.' : 'Periode pengisian tidak sedang berlangsung. Hubungi SDM jika membutuhkan bantuan.' }}</p></div></div>
                @endunless
                @if($open && $next)
                    <div class="portal-card portal-next">
                        <strong>{{ $next->status === \App\Enums\AssignmentStatus::Draft ? 'Lanjutkan draf' : 'Penugasan berikutnya' }}</strong>
                        <p>{{ $next->participant->identity_snapshot['name'] }}</p>
                        <a class="button button-primary" href="{{ route('reviewer.assignment', $next) }}">{{ $next->status === \App\Enums\AssignmentStatus::Draft ? 'Lanjutkan Penilaian' : 'Mulai Penugasan Berikutnya' }} @svg('heroicon-o-arrow-right', 'portal-icon')</a>
                    </div>
                @endif
                @if($total > 0)
                <form method="get" action="{{ route('reviewer.home') }}" class="portal-card assignment-filter">
                    <div class="portal-field">
                        <label for="assignment-search">Cari nama pegawai atau unit</label>
                        <input id="assignment-search" aria-describedby="assignment-search-help" type="search" name="q" maxlength="120" value="{{ $search }}" placeholder="Nama atau unit">
                        <x-field-guidance hint="Cari penugasan Anda berdasarkan nama atau unit." detail="Pencarian memakai identitas peserta pada periode akun ini. Tidak mencari pegawai di luar penugasan Anda, tidak mengubah daftar tugas yang diberikan." id="assignment-search-help" label="Cari penugasan" />
                    </div>
                    <div class="portal-field">
                        <label for="assignment-status">Status penugasan</label>
                        <select id="assignment-status" name="status" aria-describedby="assignment-status-help">
                            <option value="all" @selected($filterStatus === 'all')>Semua</option>
                            <option value="incomplete" @selected($filterStatus === 'incomplete')>Belum Selesai</option>
                            <option value="completed" @selected($filterStatus === 'completed')>Selesai</option>
                        </select>
                        <x-field-guidance hint="Pilih semua, belum selesai, atau selesai." detail="Belum selesai mencakup penugasan baru dan draf. Selesai adalah jawaban yang telah dikirim dan terkunci. Filter tidak mengubah progres keseluruhan." id="assignment-status-help" label="Status penugasan" />
                    </div>
                    <button class="button button-quiet" type="submit">Terapkan Filter</button>
                </form>
                @endif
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
                        <div class="portal-card portal-empty">
                            <span class="empty-mark">@svg('heroicon-o-clipboard-document-list', 'portal-icon')</span>
                            <div>
                                <h3>{{ $total === 0 ? 'Belum ada penugasan untuk akun ini.' : 'Tidak ada penugasan yang sesuai dengan filter.' }}</h3>
                                <p>{{ $total === 0 ? 'Hubungi SDM jika Anda seharusnya menerima penugasan.' : 'Ubah kata pencarian atau tampilkan kembali semua penugasan.' }}</p>
                                @if($total > 0 && $filtered)<a class="button button-quiet" href="{{ route('reviewer.home') }}">Hapus Filter</a>@endif
                            </div>
                        </div>
                    @endforelse
                </div>
            </section>
            @if($settings->instructions)
                <aside class="portal-card progress-card" aria-labelledby="instructions-heading">
                    <h2 id="instructions-heading">Petunjuk pengisian</h2>
                    <p class="progress-note">{{ $settings->instructions }}</p>
                </aside>
            @endif
        </div>
    </div>
@endsection
