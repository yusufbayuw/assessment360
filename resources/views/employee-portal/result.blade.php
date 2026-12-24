@extends('reviewer.layout', ['portalGuard' => 'employee_portal'])
@section('title', 'Hasil Penilaian')
@section('content')
    @php($settings = \App\Models\ApplicationSetting::current())
    @php($policy = $result->period->employee_portal_policy)
    @php($deadline = \App\Services\Assessment\EmployeePortalPolicy::deadline($result->period))
    @php($ack = $result->acknowledgement)
    <article class="portal-card employee-portal-card" aria-labelledby="result-heading">
        <a class="button button-quiet" href="{{ route('employee-portal.home') }}">Kembali ke hasil saya</a>
        <h1 id="result-heading">{{ $result->period->name }}</h1>
        <p>{{ $result->participant->identity_snapshot['name'] }} · {{ $result->participant->identity_snapshot['position'] }} · {{ $result->participant->identity_snapshot['unit'] }}</p>
        @if($report === null)
            <section class="portal-field" role="status">
                <h2>{{ $result->period->result_validity->label() }}</h2>
                <p>Hasil ini tidak berlaku untuk penggunaan resmi. Hubungi SDM untuk informasi berikutnya. Konfirmasi lama tetap tercatat sebagai histori.</p>
                @if($replacement)
                    <a class="button button-primary" href="{{ route('employee-portal.result', $replacement) }}">Lihat hasil pengganti</a>
                @endif
            </section>
        @else
        <section class="portal-field" aria-labelledby="score-heading">
            <h2 id="score-heading">Skor agregat</h2>
            <p><strong>{{ $report['score'] === null ? 'Tidak tersedia' : number_format($report['score'], 2, ',', '.').' / 100' }}</strong></p>
            <p>{{ $report['status']->label() }}. {{ $report['status']->explanation() }}</p>
            @if($report['band'] !== null)
                <p>Predikat: {{ $report['band'] }}</p>
            @endif
            @if($report['target_met'] !== null)
                <p>Target: {{ $report['target_met'] ? 'Mencapai target' : 'Belum mencapai target' }}</p>
            @endif
            @if($report['dimensions'] !== [])
                <h3>Dimensi gabungan</h3>
                <dl>
                    @foreach($report['dimensions'] as $metric)
                        <dt>{{ $metric['label'] }}</dt><dd>{{ number_format($metric['score'], 2, ',', '.') }} / 100</dd>
                    @endforeach
                </dl>
            @endif
            <p class="login-description">Identitas penilai, jawaban individu dan rincian kategori tidak ditampilkan. Hasil yang tidak tersedia bukan nilai nol.</p>
        </section>
        @if($policy['confirmation'] !== 'none')
            <section class="portal-field" aria-labelledby="ack-heading">
                <h2 id="ack-heading">Konfirmasi penerimaan hasil</h2>
                <p>{{ \App\Services\Assessment\EmployeePortalPolicy::MODES[$policy['confirmation']] }} · {{ \App\Services\Assessment\EmployeePortal::status($result) }}</p>
                @if($deadline)
                    <p>Tenggat: {{ $deadline->setTimezone($settings->timezone)->format('d/m/Y H:i') }} ({{ $settings->timezone }})</p>
                @endif
                <p>Konfirmasi hanya menyatakan bahwa Anda telah menerima hasil, bukan bahwa Anda menyetujui skor.</p>
                @if($ack)
                    <p>Dikonfirmasi pada {{ $ack->confirmed_at->setTimezone($settings->timezone)->format('d/m/Y H:i') }}</p>
                    @if($ack->response)
                        <h3>Tanggapan Anda</h3><p style="white-space: pre-wrap; overflow-wrap: anywhere">{{ $ack->response }}</p>
                    @endif
                    @if($ack->resolution)
                        <h3>Klarifikasi SDM</h3><p style="white-space: pre-wrap; overflow-wrap: anywhere">{{ $ack->resolution }}</p>
                    @endif
                @elseif(\App\Services\Assessment\EmployeePortalPolicy::canConfirm($result))
                    <form method="post" action="{{ route('employee-portal.acknowledge', $result) }}" class="portal-form">
                        @csrf
                        <label><input type="checkbox" name="confirmed" value="1" required @checked($errors->any() && old('employee_result_id') === (string) $result->id && old('confirmed') === true) @error('confirmed') aria-invalid="true" aria-describedby="portal-errors" @enderror> Saya telah menerima dan membaca hasil penilaian ini.</label>
                        @if($policy['allow_response'])
                            <div class="portal-field">
                                <label for="response">Tanggapan (opsional, maksimal 2.000 karakter)</label>
                                <textarea id="response" name="response" rows="5" maxlength="2000" aria-describedby="response-help{{ $errors->has('response') ? ' portal-errors' : '' }}" @error('response') aria-invalid="true" @enderror></textarea>
                                <small id="response-help">Jangan sertakan nama atau dugaan identitas penilai. Tanggapan disampaikan kepada SDM yang berwenang.</small>
                            </div>
                            <label><input type="checkbox" name="clarification_requested" value="1" @checked($errors->any() && old('employee_result_id') === (string) $result->id && old('clarification_requested') === true) @error('clarification_requested') aria-invalid="true" aria-describedby="portal-errors" @enderror> Saya meminta klarifikasi SDM atas tanggapan ini.</label>
                        @endif
                        <p class="login-description">Konfirmasi dan tanggapan tidak dapat diedit setelah dikirim.</p>
                        <button class="button button-primary" type="submit">Kirim konfirmasi</button>
                    </form>
                @else
                    <p>Tenggat konfirmasi telah berakhir. Hasil tetap dapat Anda baca. Hubungi SDM jika memerlukan bantuan.</p>
                @endif
            </section>
        @endif
        @endif
    </article>
@endsection
