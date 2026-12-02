@php
    $settings = \App\Models\ApplicationSetting::current();
    $shortcuts = collect([
        ['page' => \App\Filament\Resources\InstrumentVersionResource::class, 'title' => 'Versi Instrumen', 'detail' => 'Susun dimensi, indikator, dan pertanyaan.', 'icon' => 'heroicon-o-rectangle-stack'],
        ['page' => \App\Filament\Resources\AssessmentPeriodResource::class, 'title' => 'Periode Penilaian', 'detail' => 'Atur peserta, instrumen, dan jadwal.', 'icon' => 'heroicon-o-calendar-days'],
        ['page' => \App\Filament\Pages\MapReviewers::class, 'title' => 'Mapping Penilai', 'detail' => 'Hubungkan akun penilai dengan pegawai.', 'icon' => 'heroicon-o-user-group'],
        ['page' => \App\Filament\Pages\CompletionProgress::class, 'title' => 'Monitoring Pengisian', 'detail' => 'Lihat progres dan penugasan yang masih terbuka.', 'icon' => 'heroicon-o-chart-bar'],
    ])->filter(fn (array $shortcut): bool => $shortcut['page']::canAccess());
@endphp
<div class="assessment-admin-dashboard">
    <section class="assessment-admin-hero" aria-labelledby="workspace-title">
        <div>
            <p>{{ $settings->organization_name }}</p>
            <h2 id="workspace-title">Ruang kerja penilaian</h2>
            <p>Kelola instrumen, penugasan, dan progres penilaian pegawai.</p>
        </div>
        @svg('heroicon-o-clipboard-document-check', 'assessment-admin-hero-icon')
    </section>
    @if($shortcuts->isNotEmpty())
        <section class="assessment-admin-quick-links" aria-labelledby="shortcuts-heading">
            <h2 id="shortcuts-heading">Akses cepat</h2>
            <div class="assessment-admin-shortcuts">
                @foreach($shortcuts as $shortcut)
                    <a class="assessment-admin-shortcut" href="{{ $shortcut['page']::getUrl() }}">
                        <span class="assessment-admin-shortcut-icon">@svg($shortcut['icon'])</span>
                        <span><strong>{{ $shortcut['title'] }}</strong><small>{{ $shortcut['detail'] }}</small></span>
                        @svg('heroicon-o-arrow-up-right', 'assessment-admin-shortcut-arrow')
                    </a>
                @endforeach
            </div>
        </section>
    @endif
</div>
