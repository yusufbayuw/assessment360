@php
    $policy = $assignment->participant->scoringConfiguration($assignment->period)['categories'][$assignment->reviewer_category_id];
    $threshold = \App\Services\Assessment\CategoryPrivacy::threshold($policy);
@endphp
<p class="portal-kicker">{{ \App\Services\Assessment\CategoryPrivacy::label($policy) }}</p>
<p>
    @if($threshold === null)
        Skor kategori ini dapat dikaitkan dengan penilai, terutama jika hanya satu orang menilai.
    @else
        Skor kategori hanya ditampilkan setelah minimal {{ \App\Services\Assessment\CategoryPrivacy::effectiveMinimum($policy) }} respons valid.
        @if(\App\Services\Assessment\CategoryPrivacy::effectiveMinimum($policy) === 1)
            Identitas tidak ditampilkan pada hasil, tetapi jika hanya satu orang menilai, skor tersebut dapat mengungkap penilaian dan identitasnya.
        @elseif(\App\Services\Assessment\CategoryPrivacy::effectiveMinimum($policy) === 2)
            Kelompok dua penilai memiliki risiko saling menyimpulkan skor lebih tinggi.
        @endif
    @endif
    Jawaban mentah tetap dirahasiakan.
</p>
