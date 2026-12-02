@extends('reviewer.layout')
@section('title', 'Isi Penilaian')
@section('content')
    <a class="portal-back" href="{{ route('reviewer.home') }}">← Penugasan Saya</a>
    <div class="portal-hero">
        <div>
            <span class="portal-kicker">{{ $assignment->categoryLabel() }}</span>
            <h1>{{ $assignment->participant->identity_snapshot['name'] }}</h1>
            <p>{{ $assignment->participant->identity_snapshot['unit'] }} · {{ $assignment->period->name }}</p>
        </div>
        <div class="portal-deadline"><strong>Tenggat</strong><br>{{ $assignment->period->ends_at->timezone($settings->timezone)->translatedFormat('d M Y, H:i T') }}</div>
    </div>
    <form method="post" action="{{ route('reviewer.prepare-review', $assignment) }}" data-autosave="{{ route('reviewer.autosave', $assignment) }}" class="assessment-form">
        @csrf
        <input type="hidden" name="revision" value="{{ $assignment->revision }}">
        @foreach($assignment->version->definition as $dimension)
            <section class="portal-card question-section">
                <h2>{{ $dimension['label'] }}</h2>
                @foreach($dimension['indicators'] as $indicator)
                    <div class="question-group">
                        <h3>{{ $indicator['label'] }}</h3>
                        @foreach($indicator['questions'] as $question)
                            @continue(! $question['active'])
                            @include('reviewer.question', ['question' => $question, 'value' => $answers[$question['code']] ?? null])
                        @endforeach
                    </div>
                @endforeach
            </section>
        @endforeach
        <div class="portal-card form-footer">
            <p data-save-status role="status" aria-live="polite">{{ $assignment->revision ? 'Draf tersimpan' : 'Jawaban tersimpan otomatis saat Anda mengisi.' }}</p>
            <button class="button button-primary" type="submit">Tinjau Jawaban</button>
        </div>
    </form>
@endsection
