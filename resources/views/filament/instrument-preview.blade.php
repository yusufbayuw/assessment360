<div class="space-y-5">
    <p class="font-semibold">{{ $version->instrumentTemplate->name }} · {{ __('Versi') }} {{ $version->version }}</p>
    @foreach ($version->definition as $dimension)
        <x-filament::section :heading="$dimension['label']" :description="'Bobot dimensi: '.$dimension['weight'].'%'" collapsible>
            @foreach ($dimension['indicators'] as $indicator)
                <x-filament::section :heading="$indicator['label']" :description="'Bobot indikator: '.$indicator['weight'].'%'" compact collapsible>
                    <ul class="list-inside list-disc text-sm">
                        @foreach ($indicator['questions'] as $question)
                            @continue(! $question['active'])
                            <li>
                                {{ $question['label'] }}
                                <x-filament::badge color="gray">{{ \App\Enums\QuestionType::from($question['type'])->label() }}</x-filament::badge>
                            </li>
                        @endforeach
                    </ul>
                </x-filament::section>
            @endforeach
        </x-filament::section>
    @endforeach
</div>
