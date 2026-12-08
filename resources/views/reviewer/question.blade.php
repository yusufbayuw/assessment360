@php
    $code = $question['code'];
    $type = \App\Enums\QuestionType::from($question['type']);
    $notApplicable = $value === \App\Services\Assessment\InstrumentDefinition::NOT_APPLICABLE;
    $prefix = $previewPrefix ?? 'answer';
    $id = $prefix.'-'.$code;
    $answerName = isset($previewPrefix) ? 'preview_'.$previewPrefix : 'answers';
    $naName = isset($previewPrefix) ? 'preview_na_'.$previewPrefix : 'answers_na';
    $fieldError = isset($previewPrefix) ? null : $errors->first('answers.'.$code);
    [$answerHint, $answerDetail] = match ($type) {
        \App\Enums\QuestionType::Number => ['Masukkan angka '.$question['min'].'–'.$question['max'].'.', 'Geser slider atau ketik nilai dalam rentang yang tercantum. Desimal diperbolehkan. Slider awal belum dianggap sebagai jawaban hingga Anda memilih nilai.'],
        \App\Enums\QuestionType::ShortText => ['Tuliskan jawaban singkat, maksimal 255 karakter.', 'Jawaban berbentuk teks. Gunakan kalimat yang jelas dan relevan; hindari identitas atau informasi pribadi yang tidak diperlukan.'],
        \App\Enums\QuestionType::LongText => ['Tuliskan uraian, maksimal 4.000 karakter.', 'Berikan pengamatan atau masukan yang relevan dengan pertanyaan. Hindari identitas atau informasi pribadi yang tidak diperlukan.'],
        \App\Enums\QuestionType::MultipleChoice => ['Pilih satu atau beberapa jawaban yang sesuai.', 'Centang setiap pilihan yang sesuai dengan pengamatan Anda. Anda dapat mengubah pilihan selama belum mengirim penilaian.'],
        \App\Enums\QuestionType::Likert => ['Pilih satu tingkat pada skala yang tersedia.', 'Baca makna setiap tingkat dan pilih yang paling sesuai dengan pengamatan Anda. Tidak ada pilihan yang dianggap terisi secara otomatis.'],
        \App\Enums\QuestionType::Boolean => ['Pilih Ya atau Tidak sesuai pengamatan.', 'Pilih satu dari dua jawaban yang tersedia. Jika belum dapat menilai, gunakan Tidak Berlaku hanya bila opsi tersebut tersedia dan memang relevan.'],
        default => ['Pilih satu jawaban yang paling sesuai.', 'Hanya satu pilihan yang dapat dipilih. Anda dapat mengganti pilihan sebelum mengirim penilaian.'],
    };
    $answerDetail .= $question['required'] ? ' Pertanyaan ini wajib dijawab sebelum pengiriman.' : ' Pertanyaan ini opsional; jawaban kosong mengikuti kebijakan periode.';
@endphp
<fieldset @class(['assessment-question', 'has-question-error' => $fieldError]) data-question data-question-type="{{ $type->value }}" data-question-code="{{ $code }}" data-required="{{ $question['required'] ? 'true' : 'false' }}"
    @unless(isset($previewPrefix)) id="question-{{ $code }}" tabindex="-1" @if($fieldError) aria-invalid="true" aria-describedby="{{ $id }}-field-error" @endif @endunless>
    <legend>{{ $question['label'] }} @if($question['required']) <small>(wajib)</small> @endif</legend>
    @if($question['description'] ?? null)<p>{{ $question['description'] }}</p>@endif
    @if($question['help'] ?? null)<p>{{ $question['help'] }}</p>@endif
    <x-field-guidance :hint="$answerHint" :detail="$answerDetail" :id="$id.'-guidance'" :label="$question['label']" />
    @if($fieldError)
        <p id="{{ $id }}-field-error" class="question-field-error" data-question-error>{{ $fieldError }}</p>
    @endif
    <fieldset class="question-control" aria-label="Pilihan jawaban" aria-describedby="{{ $id }}-guidance" @disabled($notApplicable)>
        @if($type === \App\Enums\QuestionType::Number)
            @php
                $hasValue = ! $notApplicable && is_numeric($value);
                $step = \App\Services\Assessment\InstrumentDefinition::sliderStep($question);
                $midpoint = (float) $question['min'] + ((float) $question['max'] - (float) $question['min']) / 2;
            @endphp
            <div class="number-answer" data-number-answer data-empty="{{ $hasValue ? 'false' : 'true' }}">
                <div class="number-answer-header">
                    <span id="{{ $id }}-hint">Geser slider atau ketik nilai secara langsung.</span>
                    <input aria-label="{{ $question['label'] }} — nilai" aria-describedby="{{ $id }}-hint {{ $id }}-range {{ $id }}-status {{ $id }}-error" data-number-input name="{{ $answerName }}[{{ $code }}]" type="number" min="{{ $question['min'] }}" max="{{ $question['max'] }}" step="any" inputmode="decimal" placeholder="Nilai" value="{{ $hasValue ? $value : '' }}">
                </div>
                <input aria-label="{{ $question['label'] }} — slider" aria-describedby="{{ $id }}-range {{ $id }}-status" data-number-slider type="range" min="{{ $question['min'] }}" max="{{ $question['max'] }}" step="{{ $step }}" value="{{ $hasValue ? $value : $midpoint }}" @if(!$hasValue) aria-valuetext="Belum dijawab" @endif>
                <div class="number-range-labels" id="{{ $id }}-range">
                    <span>{{ $question['min'] }} @if(filled($question['slider_min_label'] ?? null))<small>{{ $question['slider_min_label'] }}</small>@endif</span>
                    <span>{{ $question['max'] }} @if(filled($question['slider_max_label'] ?? null))<small>{{ $question['slider_max_label'] }}</small>@endif</span>
                </div>
                <span id="{{ $id }}-status" data-number-status class="answer-hint">{{ $hasValue ? 'Nilai terisi' : 'Belum dijawab' }}</span>
                <p id="{{ $id }}-error" data-number-error class="answer-error" aria-live="polite" hidden>Masukkan angka dalam rentang {{ $question['min'] }}–{{ $question['max'] }}.</p>
            </div>
        @elseif($type->isText())
            @php
                $limit = $type === \App\Enums\QuestionType::ShortText ? 255 : 4000;
                $textValue = $notApplicable ? '' : (string) ($value ?? '');
            @endphp
            @if($type === \App\Enums\QuestionType::ShortText)
                <input aria-label="{{ $question['label'] }}" aria-describedby="{{ $id }}-count" data-text-answer name="{{ $answerName }}[{{ $code }}]" type="text" maxlength="{{ $limit }}" placeholder="Tuliskan jawaban singkat..." value="{{ $textValue }}">
            @else
                <textarea aria-label="{{ $question['label'] }}" aria-describedby="{{ $id }}-count" data-text-answer name="{{ $answerName }}[{{ $code }}]" maxlength="{{ $limit }}" rows="4" placeholder="Tuliskan jawaban Anda...">{{ $textValue }}</textarea>
            @endif
            <span class="answer-count" id="{{ $id }}-count" data-text-count>{{ mb_strlen($textValue) }}/{{ $limit }} karakter</span>
        @elseif($type === \App\Enums\QuestionType::MultipleChoice)
            <div class="answer-options answer-options-multiple" data-multiple-options>
                @foreach($question['options'] as $option)
                    <label class="portal-option answer-option">
                        <input type="checkbox" name="{{ $answerName }}[{{ $code }}][]" value="{{ $option['code'] }}" @checked(is_array($value) && in_array($option['code'], $value, true))>
                        <span>{{ $option['label'] }}</span>
                    </label>
                @endforeach
            </div>
            <span class="answer-hint" data-choice-count>{{ is_array($value) ? count($value) : 0 }} pilihan dipilih</span>
        @elseif(($type === \App\Enums\QuestionType::Likert && count($question['options']) <= 7) || ($type === \App\Enums\QuestionType::SingleChoice && count($question['options']) <= 6) || $type === \App\Enums\QuestionType::Boolean)
            <div @class(['answer-options', 'answer-options-likert' => $type === \App\Enums\QuestionType::Likert, 'answer-options-binary' => $type === \App\Enums\QuestionType::Boolean])>
                @foreach($question['options'] as $option)
                    <label class="portal-option answer-option">
                        <input type="radio" name="{{ $answerName }}[{{ $code }}]" value="{{ $option['code'] }}" @checked($value === $option['code'])>
                        <span>{{ $option['label'] }}</span>
                    </label>
                @endforeach
            </div>
        @else
            <select name="{{ $answerName }}[{{ $code }}]" aria-label="{{ $question['label'] }}">
                <option value="">Pilih jawaban</option>
                @foreach($question['options'] as $option)
                    <option value="{{ $option['code'] }}" @selected($value === $option['code'])>{{ $option['label'] }}</option>
                @endforeach
            </select>
        @endif
    </fieldset>
    @if($question['allow_na'])
        <label class="portal-option na-option"><input type="checkbox" name="{{ $naName }}[{{ $code }}]" value="1" aria-describedby="{{ $id }}-na-guidance" data-not-applicable @checked($notApplicable)> Tidak Berlaku</label>
        <x-field-guidance hint="Pilih hanya jika pertanyaan tidak relevan." detail="Tidak Berlaku menonaktifkan kontrol jawaban untuk pertanyaan ini. Jawaban tidak dihitung sebagai nilai nol; respons dapat tidak menghasilkan skor lengkap bila banyak pertanyaan tidak berlaku. Hapus centang jika ingin menjawab kembali." :id="$id.'-na-guidance'" label="Tidak Berlaku" />
    @endif
</fieldset>
