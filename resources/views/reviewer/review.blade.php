@extends('reviewer.layout')
@section('title', 'Tinjau Jawaban')
@section('content')
    <a class="portal-back" href="{{ route('reviewer.assignment', $assignment) }}">@svg('heroicon-o-arrow-left', 'portal-icon') Ubah Jawaban</a>
    <div class="portal-hero">
        <div><p class="portal-kicker">{{ $assignment->categoryLabel() }}</p><h1>Tinjau Jawaban</h1><p>{{ $assignment->participant->identity_snapshot['name'] }}</p></div>
    </div>
    <div class="review-layout">
        <div class="review-groups">
            @foreach($assignment->version->definition as $dimension)
                @php
                    $questions = \App\Services\Assessment\InstrumentDefinition::questions([$dimension]);
                    $emptyOptional = count(array_filter($questions, fn (array $question) => !$question['required'] && !array_key_exists($question['code'], $answers)));
                @endphp
                @continue($questions === [])
                <section class="portal-card review-card">
                    <header class="review-card-heading">
                        <h2>{{ $dimension['label'] }}</h2>
                        <a class="review-edit" href="{{ route('reviewer.assignment', $assignment) }}#dimensi-{{ $dimension['code'] }}" aria-label="Ubah bagian {{ $dimension['label'] }}">Ubah bagian @svg('heroicon-o-pencil-square', 'portal-icon')</a>
                    </header>
                    <dl>
                        @foreach($questions as $code => $question)
                            @continue(!$question['required'] && !array_key_exists($code, $answers))
                            @php
                                $value = $answers[$code] ?? null;
                                $options = array_column($question['options'] ?? [], 'label', 'code');
                                $display = match (true) {
                                    $value === \App\Services\Assessment\InstrumentDefinition::NOT_APPLICABLE => 'Tidak Berlaku',
                                    $value === null => $question['required'] ? 'Belum Diisi (wajib)' : 'Kosong',
                                    is_array($value) => implode(', ', array_map(fn ($option) => $options[$option], $value)),
                                    is_string($value) => $options[$value] ?? $value,
                                    default => $value,
                                };
                            @endphp
                            <div><dt>{{ $question['label'] }}</dt><dd>{{ $display }}</dd></div>
                        @endforeach
                    </dl>
                    @if($emptyOptional > 0)
                        <p class="review-optional">{{ $emptyOptional }} pertanyaan opsional tidak diisi.</p>
                    @endif
                </section>
            @endforeach
        </div>
        <form method="post" action="{{ route('reviewer.submit', $assignment) }}" class="portal-card submit-confirm">
            @csrf
            <input type="hidden" name="revision" value="{{ $assignment->revision }}">
            <h2>Konfirmasi pengiriman</h2>
            <p>Batas pengiriman: <time datetime="{{ $deadline->toIso8601String() }}">{{ $deadline->timezone($settings->timezone)->translatedFormat('d M Y, H:i T') }}</time></p>
            @include('reviewer.privacy-notice')
            <label class="portal-option"><input type="checkbox" name="confirm" value="1" required aria-describedby="review-confirm-help"> Jawaban sudah saya tinjau. Jawaban akan terkunci setelah dikirim.</label>
            <x-field-guidance hint="Centang setelah meninjau jawaban Anda." detail="Kirim Penilaian menyelesaikan penugasan secara permanen; jawaban terkirim tidak dapat disunting atau dibatalkan melalui portal. Kembali ke formulir jika masih perlu memperbaiki jawaban." id="review-confirm-help" label="Konfirmasi pengiriman" />
            <button class="button button-primary" type="submit">Kirim Penilaian @svg('heroicon-o-paper-airplane', 'portal-icon')</button>
        </form>
    </div>
@endsection
