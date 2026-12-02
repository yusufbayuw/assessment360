@php
    $code = $question['code'];
    $type = \App\Enums\QuestionType::from($question['type']);
    $notApplicable = $value === \App\Services\Assessment\InstrumentDefinition::NOT_APPLICABLE;
@endphp
<fieldset class="assessment-question" data-question>
    <legend>{{ $question['label'] }} @if($question['required']) <small>(wajib)</small> @endif</legend>
    @if($question['description'] ?? null)<p>{{ $question['description'] }}</p>@endif
    @if($question['help'] ?? null)<p>{{ $question['help'] }}</p>@endif
    <div class="question-control">
        @if($type === \App\Enums\QuestionType::Number)
            <div class="number-answer">
                <input aria-label="{{ $question['label'] }}" aria-describedby="range-{{ $code }}" name="answers[{{ $code }}]" type="number" min="{{ $question['min'] }}" max="{{ $question['max'] }}" step="any" inputmode="decimal" value="{{ $notApplicable ? '' : $value }}">
                <span id="range-{{ $code }}">Rentang {{ $question['min'] }}–{{ $question['max'] }}</span>
            </div>
        @elseif($type === \App\Enums\QuestionType::ShortText)
            <input aria-label="{{ $question['label'] }}" name="answers[{{ $code }}]" type="text" maxlength="255" value="{{ $notApplicable ? '' : $value }}">
        @elseif($type === \App\Enums\QuestionType::LongText)
            <textarea aria-label="{{ $question['label'] }}" name="answers[{{ $code }}]" maxlength="4000" rows="4">{{ $notApplicable ? '' : $value }}</textarea>
        @elseif($type === \App\Enums\QuestionType::MultipleChoice)
            @foreach($question['options'] as $option)
                <label class="portal-option">
                    <input type="checkbox" name="answers[{{ $code }}][]" value="{{ $option['code'] }}" @checked(is_array($value) && in_array($option['code'], $value, true))>
                    {{ $option['label'] }}
                </label>
            @endforeach
        @elseif($type === \App\Enums\QuestionType::Likert && count($question['options']) <= 7 || $type === \App\Enums\QuestionType::Boolean)
            <div class="rating-options">
                @foreach($question['options'] as $option)
                    <label class="portal-option">
                        <input type="radio" name="answers[{{ $code }}]" value="{{ $option['code'] }}" @checked($value === $option['code'])>
                        <span>{{ $option['label'] }}</span>
                    </label>
                @endforeach
            </div>
        @else
            <select name="answers[{{ $code }}]" aria-label="{{ $question['label'] }}">
                <option value="">Pilih jawaban</option>
                @foreach($question['options'] as $option)
                    <option value="{{ $option['code'] }}" @selected($value === $option['code'])>{{ $option['label'] }}</option>
                @endforeach
            </select>
        @endif
    </div>
    @if($question['allow_na'])
        <label class="portal-option na-option"><input type="checkbox" name="answers_na[{{ $code }}]" value="1" data-not-applicable @checked($notApplicable)> Tidak Berlaku</label>
    @endif
</fieldset>
