@php
    $definition = $definition ?? $version->definition;
    $title = $title ?? $version->instrumentTemplate->name.' · Versi '.$version->version;
@endphp
<div class="space-y-5">
    <p class="font-semibold">{{ $title }}</p>
    <p class="text-sm text-gray-500">Simulasi pertanyaan aktif. Tidak ada jawaban yang disimpan atau penugasan yang dibuat.</p>
    <fieldset disabled class="space-y-4">
        @foreach ($definition as $dimension)
            @continue(!collect($dimension['indicators'])->contains(fn (array $indicator): bool => collect($indicator['questions'])->contains('active', true)))
            <x-filament::section :heading="$dimension['label']">
                <div class="space-y-4 assessment-builder-preview">
                    @foreach ($dimension['indicators'] as $indicator)
                        @continue(!collect($indicator['questions'])->contains('active', true))
                        <h3 class="font-semibold">{{ $indicator['label'] }}</h3>
                        @foreach ($indicator['questions'] as $question)
                            @continue(! $question['active'])
                            @include('reviewer.question', ['question' => $question, 'value' => null])
                        @endforeach
                    @endforeach
                </div>
            </x-filament::section>
        @endforeach
    </fieldset>
</div>
