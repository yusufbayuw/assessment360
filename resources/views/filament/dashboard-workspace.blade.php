@php
    $settings = \App\Models\ApplicationSetting::current();
    $shortcuts = collect([
        ['page' => \App\Filament\Resources\InstrumentVersionResource::class, 'title' => 'Versi Instrumen', 'detail' => 'Susun dimensi, indikator, dan pertanyaan.', 'icon' => 'heroicon-o-rectangle-stack'],
        ['page' => \App\Filament\Resources\AssessmentPeriodResource::class, 'title' => 'Periode Penilaian', 'detail' => 'Atur peserta, instrumen, dan jadwal.', 'icon' => 'heroicon-o-calendar-days'],
        ['page' => \App\Filament\Pages\IssueReviewerAccounts::class, 'title' => 'Penerbitan Akun & Surat', 'detail' => 'Terbitkan akun penilai dan surat penugasan rahasia.', 'icon' => 'heroicon-o-user-plus'],
        ['page' => \App\Filament\Pages\MapReviewers::class, 'title' => 'Mapping Penilai', 'detail' => 'Hubungkan akun penilai dengan pegawai.', 'icon' => 'heroicon-o-user-group'],
        ['page' => \App\Filament\Pages\CompletionProgress::class, 'title' => 'Monitoring Pengisian', 'detail' => 'Lihat progres dan penugasan yang masih terbuka.', 'icon' => 'heroicon-o-chart-bar'],
    ])->filter(fn (array $shortcut): bool => $shortcut['page']::canAccess());
@endphp
<x-filament::section heading="Ruang Kerja Penilaian" :description="$settings->organization_name" icon="heroicon-o-clipboard-document-check">
    <p class="text-sm text-gray-600 dark:text-gray-400">Kelola instrumen, penugasan, dan progres penilaian pegawai.</p>

    @if($shortcuts->isNotEmpty())
        <div {{ (new \Illuminate\View\ComponentAttributeBag)->grid(['default' => 1, 'md' => 2, 'xl' => 4])->class(['fi-wi']) }}>
            @foreach($shortcuts as $shortcut)
                <x-filament::section compact :heading="$shortcut['title']" :description="$shortcut['detail']" :icon="$shortcut['icon']">
                    <x-filament::button tag="a" :href="$shortcut['page']::getUrl()" color="gray" icon="heroicon-o-arrow-up-right">
                        Buka
                    </x-filament::button>
                </x-filament::section>
            @endforeach
        </div>
    @endif
</x-filament::section>
