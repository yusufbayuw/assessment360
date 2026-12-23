@extends('reviewer.layout')
@section('title', 'Isi Penilaian')
@section('form-errors', '1')
@section('content')
    @php
        $dimensions = collect($assignment->version->definition)->filter(fn (array $dimension) =>
            collect($dimension['indicators'])->contains(fn (array $indicator) => collect($indicator['questions'])->contains('active', true))
        );
        $questions = \App\Services\Assessment\InstrumentDefinition::questions($assignment->version->definition);
        $answered = count(array_intersect_key($answers, $questions));
        $required = array_filter($questions, fn (array $question) => $question['required']);
        $requiredAnswered = count(array_intersect_key($answers, $required));
        $fieldErrors = array_filter($questions, fn (array $question) => $errors->has('answers.'.$question['code']));
        $otherErrors = array_diff_key($errors->getMessages(), array_fill_keys(array_map(fn ($code) => 'answers.'.$code, array_keys($fieldErrors)), true));
        $deadline = $deadline->timezone($settings->timezone);
    @endphp
    <a class="portal-back" href="{{ route('reviewer.home') }}">@svg('heroicon-o-arrow-left', 'portal-icon') Penugasan Saya</a>
    <div class="portal-hero assessment-hero">
        <div>
            <p class="portal-kicker">{{ $assignment->categoryLabel() }}</p>
            <h1>{{ $assignment->participant->identity_snapshot['name'] }}</h1>
            <p>{{ $assignment->participant->identity_snapshot['unit'] }} · {{ $assignment->period->name }}</p>
        </div>
        <div class="portal-deadline">@svg('heroicon-o-calendar-days', 'portal-icon')<div><strong>Tenggat</strong><br><time datetime="{{ $deadline->toIso8601String() }}">{{ $deadline->translatedFormat('d M Y, H:i T') }}</time></div></div>
    </div>
    <div class="assessment-layout">
        <aside class="portal-card form-guide">
            <details open data-dimension-guide>
                <summary id="dimension-heading">Bagian penilaian <span>{{ $dimensions->count() }} bagian</span></summary>
                <nav aria-labelledby="dimension-heading">
                <ul>
                    @foreach($dimensions as $dimension)
                        @php
                            $sectionRequired = array_filter(\App\Services\Assessment\InstrumentDefinition::questions([$dimension]), fn (array $question) => $question['required']);
                        @endphp
                        <li><a href="#dimensi-{{ $dimension['code'] }}">
                            <span>{{ $dimension['label'] }}</span>
                            <span class="dimension-progress" data-dimension-progress>{{ count($sectionRequired) ? count(array_intersect_key($answers, $sectionRequired)).'/'.count($sectionRequired).' wajib' : 'Opsional' }}</span>
                        </a></li>
                    @endforeach
                </ul>
                </nav>
            </details>
        </aside>
        <form method="post" action="{{ route('reviewer.prepare-review', $assignment) }}" data-autosave="{{ route('reviewer.autosave', $assignment) }}" class="assessment-form">
            @csrf
            <input type="hidden" name="revision" value="{{ $assignment->revision }}">
            @if($errors->any())
                <div class="portal-error question-validation-summary" role="alert" data-validation-summary>
                    @svg('heroicon-o-exclamation-circle', 'portal-icon')
                    <div>
                        <strong>{{ count($fieldErrors) ? count($fieldErrors).' jawaban perlu diperiksa' : 'Periksa penilaian Anda' }}</strong>
                        <p>Perbaiki bagian berikut sebelum meninjau jawaban. Draf yang telah tersimpan tetap tersedia.</p>
                        <ul>
                            @foreach($fieldErrors as $code => $question)
                                <li><a href="#question-{{ $code }}" data-validation-target>{{ $question['label'] }}</a> — {{ $errors->first('answers.'.$code) }}</li>
                            @endforeach
                            @foreach(array_unique(array_merge([], ...array_values($otherErrors))) as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            @endif
            <div class="portal-card answer-progress">
                <div><strong>Jawaban wajib</strong><span><span data-required-answered>{{ $requiredAnswered }}</span> dari {{ count($required) }}</span></div>
                @if(count($required))
                    <progress data-required-progress value="{{ $requiredAnswered }}" max="{{ count($required) }}" aria-label="Jawaban wajib terisi"></progress>
                @endif
                <p class="answer-total"><span data-answered>{{ $answered }}</span> dari {{ count($questions) }} jawaban terisi (termasuk opsional)</p>
                <p class="mobile-save-summary" data-mobile-save-status aria-hidden="true">{{ $assignment->revision ? 'Draf tersimpan' : 'Draf disimpan otomatis.' }}</p>
                <div class="form-privacy">@include('reviewer.privacy-notice')</div>
            </div>
            @foreach($dimensions as $dimension)
                <section id="dimensi-{{ $dimension['code'] }}" class="portal-card question-section" tabindex="-1" aria-labelledby="dimension-title-{{ $dimension['code'] }}">
                    <header><h2 id="dimension-title-{{ $dimension['code'] }}">{{ $dimension['label'] }}</h2></header>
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
                    @if($dimensions->count() > 1)
                        <div class="section-navigation">
                            <a class="button button-quiet" href="#dimension-heading" data-dimension-return>@svg('heroicon-o-list-bullet', 'portal-icon') Daftar bagian</a>
                        </div>
                    @endif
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
