@extends('reviewer.layout')
@section('title', 'Isi Penilaian')
@section('content')
    @php
        $dimensions = collect($assignment->version->definition)->filter(fn (array $dimension) =>
            collect($dimension['indicators'])->contains(fn (array $indicator) => collect($indicator['questions'])->contains('active', true))
        );
        $questions = \App\Services\Assessment\InstrumentDefinition::questions($assignment->version->definition);
        $answered = count(array_intersect_key($answers, $questions));
        $deadline = $assignment->period->ends_at->timezone($settings->timezone);
    @endphp
    <a class="portal-back" href="{{ route('reviewer.home') }}">@svg('heroicon-o-arrow-left', 'portal-icon') Penugasan Saya</a>
    <div class="portal-hero">
        <div>
            <p class="portal-kicker">{{ $assignment->categoryLabel() }}</p>
            <h1>{{ $assignment->participant->identity_snapshot['name'] }}</h1>
            <p>{{ $assignment->participant->identity_snapshot['unit'] }} · {{ $assignment->period->name }}</p>
        </div>
        <div class="portal-deadline">@svg('heroicon-o-calendar-days', 'portal-icon')<div><strong>Tenggat</strong><br><time datetime="{{ $deadline->toIso8601String() }}">{{ $deadline->translatedFormat('d M Y, H:i T') }}</time></div></div>
    </div>
    <div class="assessment-layout">
        <aside class="portal-card form-guide">
            <nav aria-labelledby="dimension-heading">
                <h2 id="dimension-heading">Bagian penilaian</h2>
                <ul>
                    @foreach($dimensions as $dimension)
                        <li><a href="#dimensi-{{ $dimension['code'] }}">{{ $dimension['label'] }} @svg('heroicon-o-chevron-right', 'portal-icon')</a></li>
                    @endforeach
                </ul>
            </nav>
        </aside>
        <form method="post" action="{{ route('reviewer.prepare-review', $assignment) }}" data-autosave="{{ route('reviewer.autosave', $assignment) }}" class="assessment-form">
            @csrf
            <input type="hidden" name="revision" value="{{ $assignment->revision }}">
            <div class="portal-card answer-progress">
                <div><strong>Jawaban terisi</strong><span><span data-answered>{{ $answered }}</span> dari {{ count($questions) }}</span></div>
                @include('reviewer.privacy-notice')
                <progress data-answer-progress value="{{ $answered }}" max="{{ max(1, count($questions)) }}" aria-label="Jawaban terisi"></progress>
            </div>
            @foreach($dimensions as $dimension)
                <section id="dimensi-{{ $dimension['code'] }}" class="portal-card question-section">
                    <header><h2>{{ $dimension['label'] }}</h2></header>
                    @foreach($dimension['indicators'] as $indicator)
                        @continue(! collect($indicator['questions'])->contains('active', true))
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
                <div class="save-feedback">
                    @svg('heroicon-o-cloud', 'portal-icon')
                    <p data-save-status role="status">{{ $assignment->revision ? 'Draf tersimpan' : 'Draf disimpan otomatis.' }}</p>
                    <button class="retry-save" type="button" data-save-retry hidden>Coba lagi</button>
                </div>
                <button class="button button-primary" type="submit">Tinjau Jawaban @svg('heroicon-o-arrow-right', 'portal-icon')</button>
            </div>
        </form>
    </div>
@endsection
