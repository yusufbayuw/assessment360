@php
    $definition = $definition ?? $version->definition;
    $title = $title ?? $version->instrumentTemplate->name.' · Versi '.$version->version;
    $previewPrefix = 'simulation-'.\Illuminate\Support\Str::uuid();
@endphp
<div class="assessment-preview-shell" data-question-preview>
    <p class="font-semibold">{{ $title }}</p>
    <p class="text-sm text-gray-500">Simulasi interaktif pertanyaan aktif. Coba isi jawaban seperti penilai. Tidak ada respons yang disimpan atau penugasan yang dibuat.</p>
    <x-filament::button type="button" color="gray" icon="heroicon-o-arrow-path" data-preview-reset>Reset simulasi</x-filament::button>
    <div class="assessment-preview-sections">
        @foreach ($definition as $dimension)
            @continue(!collect($dimension['indicators'])->contains(fn (array $indicator): bool => collect($indicator['questions'])->contains('active', true)))
            <x-filament::section :heading="$dimension['label']">
                <div class="space-y-4 assessment-builder-preview">
                    @foreach ($dimension['indicators'] as $indicator)
                        @continue(!collect($indicator['questions'])->contains('active', true))
                        <h3 class="font-semibold">{{ $indicator['label'] }}</h3>
                        @foreach ($indicator['questions'] as $question)
                            @continue(! $question['active'])
                            @include('reviewer.question', ['question' => $question, 'value' => null, 'previewPrefix' => $previewPrefix])
                        @endforeach
                    @endforeach
                </div>
            </x-filament::section>
        @endforeach
    </div>
</div>
