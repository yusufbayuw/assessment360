<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Kredensial Penilai Rahasia</title>
    <style>
        :root{color-scheme:light dark;font-family:system-ui,sans-serif}body{margin:0;background:#eef4f2;color:#163c34;padding:24px}
        main{max-width:620px;margin:32px auto;padding:28px;background:white;border:1px solid #c8dad4;border-radius:16px;box-shadow:0 8px 30px #163c3410}
        h1{font-size:1.55rem;margin:0 0 8px}p{line-height:1.55}label{display:block;font-weight:600;margin:18px 0 6px}input{box-sizing:border-box;width:100%;padding:13px;border:1px solid #a3bdb5;border-radius:8px;font:1rem ui-monospace,monospace;background:#f2f7f5;color:#173c34}
        button,a.action{display:inline-block;font:inherit;padding:10px 14px;border:1px solid #20594f;border-radius:8px;background:#20594f;color:white;text-decoration:none;cursor:pointer}
        .actions{display:flex;flex-wrap:wrap;gap:8px;margin:18px 0}.note{padding:14px;background:#fff7df;border:1px solid #e9d4a0;border-radius:8px;color:#6b4a11}
        .muted{color:#526861;font-size:.9rem}a.back{color:#20594f}button:focus-visible,a:focus-visible,input:focus-visible{outline:3px solid #d89f3c;outline-offset:3px}
        @media(prefers-color-scheme:dark){body{background:#111c19;color:#e2f1eb}main{background:#20332d;border-color:#3c5750}input{background:#152620;color:#e2f1eb;border-color:#59736a}.muted,a.back{color:#b4d2c8}}
        @media(max-width:480px){body{padding:12px}main{margin:12px auto;padding:18px}}
    </style>
</head>
<body>
<main>
    <p class="muted">Assessment360 · Dokumen rahasia</p>
    <h1>Kredensial Penilai</h1>
    <p>{{ $entry['account']->username }} · {{ $entry['account']->recipient?->displayName() ?? 'Penilai' }}</p>
    <label for="portal">Alamat portal</label>
    <input id="portal" readonly value="{{ $portal }}">
    <label for="username">Nama pengguna</label>
    <input id="username" readonly value="{{ $entry['account']->username }}">
    @if($entry['password'] !== null)
        <label for="secret">Kata sandi aktif</label>
        <input id="secret" type="password" readonly autocomplete="off" spellcheck="false" value="{{ $entry['password'] }}">
        <div class="actions">
            <button id="toggle" type="button">Tampilkan kata sandi</button>
            <button id="copy" type="button">Salin kredensial</button>
        </div>
        <p id="copy-status" role="status" class="muted"></p>
        <p class="note">Hanya berikan kepada penerima yang bersangkutan. Akses ini telah dicatat. Salinan clipboard berada di perangkat Anda; hapus setelah digunakan. Tutup halaman setelah selesai.</p>
    @else
        <p class="note">{{ $entry['credential_note'] }}</p>
        @if($resetUrl)
            <div class="actions"><a class="action" href="{{ $resetUrl }}">Reset dan Unduh</a></div>
        @endif
    @endif
    <a class="back" href="{{ $backUrl }}">Kembali ke unduhan rahasia</a>
</main>
<script nonce="{{ $viewNonce }}">
    const secret = document.getElementById('secret');
    if (secret) {
        const toggle = document.getElementById('toggle');
        const status = document.getElementById('copy-status');
        toggle.addEventListener('click', () => {
            secret.type = secret.type === 'password' ? 'text' : 'password';
            toggle.textContent = secret.type === 'password' ? 'Tampilkan kata sandi' : 'Sembunyikan kata sandi';
        });
        document.getElementById('copy').addEventListener('click', async () => {
            const value = 'Portal: ' + document.getElementById('portal').value + '\nUsername: ' + document.getElementById('username').value + '\nPassword: ' + secret.value;
            try {
                await navigator.clipboard.writeText(value);
                status.textContent = 'Kredensial disalin. Bagikan hanya kepada penerima.';
            } catch {
                secret.type = 'text';
                secret.select();
                toggle.textContent = 'Sembunyikan kata sandi';
                status.textContent = 'Clipboard tidak tersedia. Salin kata sandi yang dipilih secara manual.';
            }
        });
        window.addEventListener('pagehide', () => { secret.value = ''; secret.defaultValue = ''; });
        window.addEventListener('pageshow', event => { if (event.persisted) location.replace(document.querySelector('a.back').href); });
    }
</script>
</body>
</html>
