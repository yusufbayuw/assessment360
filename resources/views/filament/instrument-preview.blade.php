<div class="space-y-5">
    <p class="font-semibold">{{ $version->instrumentTemplate->name }} · {{ __('Versi') }} {{ $version->version }}</p>
    @foreach ($version->definition as $dimension)
        <section class="space-y-3">
            <h3 class="font-semibold">{{ $dimension['label'] }} ({{ $dimension['weight'] }}%)</h3>
            @foreach ($dimension['indicators'] as $indicator)
                <div class="space-y-2">
                    <h4 class="font-medium">{{ $indicator['label'] }} ({{ $indicator['weight'] }}%)</h4>
                    <ul class="list-inside list-disc text-sm">
                        @foreach ($indicator['questions'] as $question)
                            @continue(! $question['active'])
                            <li>
                                {{ $question['label'] }}
                                <span class="text-gray-500">· {{ \App\Enums\QuestionType::from($question['type'])->label() }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
        </section>
    @endforeach
</div>
