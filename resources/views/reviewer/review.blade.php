@extends('reviewer.layout')
@section('title', 'Tinjau Jawaban')
@section('content')
    <a class="portal-back" href="{{ route('reviewer.assignment', $assignment) }}">← Ubah Jawaban</a>
    <div class="portal-hero">
        <div><span class="portal-kicker">{{ $assignment->categoryLabel() }}</span><h1>Tinjau Jawaban</h1><p>{{ $assignment->participant->identity_snapshot['name'] }}</p></div>
    </div>
    <div class="portal-card review-card">
        <dl>
            @foreach(\App\Services\Assessment\InstrumentDefinition::questions($assignment->version->definition) as $code => $question)
                @php
                    $value = $answers[$code] ?? null;
                    $options = array_column($question['options'] ?? [], 'label', 'code');
                    $display = match (true) {
                        $value === \App\Services\Assessment\InstrumentDefinition::NOT_APPLICABLE => 'Tidak Berlaku',
                        $value === null => $question['required'] ? 'Belum Diisi (wajib)' : 'Kosong',
                        is_array($value) => implode(', ', array_map(fn ($option) => $options[$option], $value)),
                        default => $options[$value] ?? $value,
                    };
                @endphp
                <div><dt>{{ $question['label'] }}</dt><dd>{{ $display }}</dd></div>
            @endforeach
        </dl>
        <form method="post" action="{{ route('reviewer.submit', $assignment) }}" class="submit-confirm">
            @csrf
            <input type="hidden" name="revision" value="{{ $assignment->revision }}">
            <label class="portal-option"><input type="checkbox" name="confirm" value="1" required> Saya telah meninjau jawaban. Jawaban akan terkunci setelah dikirim.</label>
            <button class="button button-primary" type="submit">Kirim Penilaian</button>
        </form>
    </div>
@endsection
