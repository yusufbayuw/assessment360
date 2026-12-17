<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Surat Penugasan Penilai</title>
    <style>
        @page { margin: 44px 50px; }
        body { color: #182322; font-family: DejaVu Sans, sans-serif; font-size: 10.5pt; line-height: 1.5; }
        header { border-bottom: 2px solid #203a36; padding-bottom: 12px; }
        .logo { float: right; max-width: 110px; max-height: 52px; }
        .organization { font-size: 15pt; font-weight: bold; }
        h1 { font-size: 16pt; margin: 20px 0 4px; }
        h2 { font-size: 11pt; }
        .box { padding: 12px; border: 1px solid #7d9690; background: #f1f7f5; margin: 12px 0; page-break-inside: avoid; }
        .credentials { width: 100%; border-collapse: collapse; margin-top: 6px; }
        .credentials td { padding: 5px 0; vertical-align: top; }
        .credentials .label { width: 29%; color: #49615c; }
        .secret { font-family: DejaVu Sans Mono, monospace; font-weight: bold; }
        .note { font-size: 9pt; color: #49615c; }
        .notice { margin-top: 18px; border-left: 3px solid #203a36; padding-left: 10px; }
        .break { page-break-after: always; }
    </style>
</head>
<body>
    @foreach($letters as $letter)
        <header>
            @if($logo)
                <img class="logo" src="{{ $logo }}" alt="">
            @endif
            <div class="organization">{{ $settings->letterhead ?: ($letter['organization'] ?: $letter['application']) }}</div>
            @if($settings->organization_address)
                <div>{{ $settings->organization_address }}</div>
            @endif
        </header>
        <h1>Surat Penugasan Penilai</h1>
        <div>Nomor {{ $letter['document_number'] }} · Rahasia</div>
        <p>Kepada Yth. {{ $letter['recipient'] }}</p>
        <p>Anda ditugaskan sebagai penilai untuk periode <strong>{{ $letter['period'] }}</strong>.</p>
        <div class="box">
            <strong>Kredensial Akses {{ $letter['application'] }}</strong>
            <table class="credentials">
                <tr><td class="label">Alamat portal</td><td>{{ $letter['application_url'] }}</td></tr>
                <tr><td class="label">Nama pengguna</td><td class="secret">{{ $letter['username'] }}</td></tr>
                @if($letter['password'] !== null)
                    <tr><td class="label">Kata sandi</td><td class="secret">{{ $letter['password'] }}</td></tr>
                @else
                    <tr><td class="label">Kata sandi</td><td class="note">{{ $letter['credential_note'] ?? 'Tidak disertakan pada salinan ini.' }}</td></tr>
                @endif
                <tr><td class="label">Tenggat penilaian</td><td><strong>{{ $letter['deadline'] }}</strong></td></tr>
            </table>
        </div>
        @if($letter['show_employees'] && $letter['employee_list'] !== [])
            <h2>Pegawai yang Dinilai</h2>
            <ul>
                @foreach($letter['employee_list'] as $employee)
                    <li>{{ $employee }}</li>
                @endforeach
            </ul>
        @else
            <p>Daftar pegawai yang dinilai tersedia pada halaman penugasan di portal setelah ditetapkan oleh SDM.</p>
        @endif
        <p>{{ $letter['instructions'] }}</p>
        @if($letter['body'])
            <p>{!! nl2br(e($letter['body'])) !!}</p>
        @endif
        <p class="notice">{{ $letter['confidentiality'] }}</p>
        <p>Hormat kami,<br><strong>{{ $letter['signatory'] }}</strong></p>
        @unless($loop->last)
            <div class="break"></div>
        @endunless
    @endforeach
</body>
</html>
