<!doctype html>
@php($settings = \App\Models\ApplicationSetting::current())
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Kredensial Penilai Rahasia · {{ $settings->application_name }}</title>
    <style>
        :root{color-scheme:light dark;font-family:"Inter","Segoe UI",system-ui,sans-serif;--paper:#f4f6f2;--surface:#fff;--ink:#102c27;--muted:#536862;--line:#dbe4df;--action:#124c43;--tint:#e8f3ee;--control:#82968d;--note:#fff7e5;--note-ink:#694910}
        *{box-sizing:border-box}body{--action:color-mix(in srgb,var(--brand,#087e75) 25%,#10352c);margin:0;background:var(--paper);color:var(--ink);line-height:1.55}
        header{background:var(--surface);border-bottom:1px solid var(--line);padding:16px max(16px,calc((100% - 72rem)/2));display:flex;align-items:center;gap:12px;font-weight:730;letter-spacing:-.025em;overflow-wrap:anywhere}
        .mark{width:42px;height:42px;display:grid;place-items:center;border-radius:12px;background:var(--action);color:#fff;flex:none}.mark svg{width:24px;height:24px}
        header small{display:block;color:var(--muted);font-size:.77rem;font-weight:500;letter-spacing:0}
        main{width:min(100% - 32px,40rem);margin:clamp(1.5rem,5vw,4rem) auto;padding:clamp(1.25rem,4vw,2rem);background:var(--surface);border:1px solid var(--line);border-radius:18px;box-shadow:0 8px 30px #163c3410;overflow-wrap:anywhere}
        h1{font-size:clamp(1.65rem,4vw,2rem);letter-spacing:-.04em;line-height:1.15;margin:0 0 8px}p{margin:0 0 12px}
        .eyebrow{color:var(--action);font-size:.76rem;letter-spacing:.08em;font-weight:750;text-transform:uppercase;margin-bottom:10px}
        .recipient{color:var(--muted);padding-bottom:16px;border-bottom:1px solid var(--line)}
        label{display:block;font-size:.88rem;font-weight:650;margin:16px 0 6px}
        input{width:100%;min-height:48px;padding:12px;border:1px solid var(--control);border-radius:10px;font:1rem ui-monospace,monospace;background:var(--paper);color:var(--ink)}
        button,a.action{display:inline-flex;align-items:center;justify-content:center;font:inherit;font-size:.9rem;font-weight:650;min-height:44px;padding:10px 14px;border:1px solid var(--control);border-radius:10px;background:var(--surface);color:var(--ink);text-decoration:none;cursor:pointer;text-align:center}
        #copy,a.action{background:var(--action);border-color:var(--action);color:white}.actions{display:flex;flex-wrap:wrap;gap:8px;margin:18px 0 10px}
        .note{padding:14px;background:var(--note);border:1px solid #d3b673;border-radius:10px;color:var(--note-ink);font-size:.86rem;margin-top:16px}
        .muted{color:var(--muted);font-size:.85rem}#copy-status:empty{display:none}a.back{display:inline-flex;min-height:44px;align-items:center;color:var(--action);font-weight:650;text-underline-offset:3px}
        button:focus-visible,a:focus-visible,input:focus-visible{outline:3px solid #087e75;outline-offset:3px}
        @media(prefers-color-scheme:dark){:root{--paper:#101c19;--surface:#20332d;--ink:#eef8f1;--muted:#bad0c4;--line:#3c5750;--control:#809e91;--note:#382e1d;--note-ink:#ffe2a2}a.back,.eyebrow{color:#b4d9c8}button:focus-visible,a:focus-visible,input:focus-visible{outline-color:#b4d9c8}}
        @media(max-width:480px){.actions{flex-direction:column}.actions>*{width:100%}}
/* Shared only by application-owned, non-schema fields. Native Filament fields use hintIcon. */
.assessment-field-guidance {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: .25rem .5rem;
    min-width: 0;
    font-size: .78rem;
    line-height: 1.45;
    color: var(--assessment-muted, var(--muted, #536862));
    overflow-wrap: anywhere;
}
.assessment-field-hint { flex: 1 1 9rem; min-width: 0; }
.assessment-field-detail { min-width: 0; }
.assessment-field-detail[open] { flex-basis: 100%; }
.assessment-field-detail summary {
    display: inline-flex;
    align-items: center;
    gap: .25rem;
    color: inherit;
    font-weight: 600;
    cursor: pointer;
    list-style: none;
    min-height: 24px;
    text-decoration: underline;
    text-underline-offset: 2px;
}
.assessment-field-detail summary::-webkit-details-marker { display: none; }
.assessment-field-detail summary:focus-visible { outline: 2px solid currentColor; outline-offset: 3px; border-radius: .2rem; }
.assessment-field-detail-text {
    margin-top: .25rem;
    padding: .55rem .7rem;
    border: 1px solid var(--assessment-border, var(--line, #dbe4df));
    border-radius: .5rem;
    background: var(--assessment-tint, var(--tint, #e8f3ee));
    color: var(--assessment-ink, var(--ink, #102c27));
}
.assessment-question > .assessment-field-guidance { margin: .3rem 0 .55rem; }

    </style>
</head>
<body style="--brand: {{ preg_match('/^#[0-9a-f]{6}$/iD', $settings->primary_color) ? $settings->primary_color : '#087e75' }}">
<header><span class="mark" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3m-4 4v3"/></svg></span><span>{{ $settings->application_name }}@if(filled($settings->organization_name))<small>{{ $settings->organization_name }}</small>@endif</span></header>
<main>
    <p class="eyebrow">Dokumen rahasia</p>
    <h1>Kredensial Penilai</h1>
    <p class="recipient">{{ $entry['account']->recipient?->displayName() ?? 'Penilai' }}</p>
    <label for="portal">Alamat portal</label>
    <input id="portal" aria-describedby="credential-portal-help" readonly value="{{ $portal }}">
    <x-field-guidance hint="Alamat yang dibuka oleh penerima akun." detail="Gunakan alamat portal penilai ini, bukan panel administrasi. Salin alamat bersama kredensial hanya kepada penerima yang bersangkutan." id="credential-portal-help" label="Alamat portal" />
    <label for="username">Nama pengguna</label>
    <input id="username" aria-describedby="credential-username-help" readonly value="{{ $entry['account']->
    <x-field-guidance hint="Username akun yang diterbitkan untuk periode ini." detail="Akun terikat pada periode penugasan. Jangan mengedit username pada surat; pengaturan awalan hanya memengaruhi penerbitan baru." id="credential-username-help" label="Nama pengguna" />username }}">
    @if($entry['password'] !== null)
        <label for="secret">Kata sandi aktif</label>
        <input id="secret" aria-describedby="credential-secret-help" type="password" readonly autocomplete="off" spellcheck="false" value="{{ $entry['password'] }}">
    <x-field-guidance hint="Password tersimpan dalam keadaan tertutup." detail="Tampilkan atau salin hanya ketika diperlukan. Lihat/salin tidak mereset password. Jika password direset, kredensial dan sesi lama tidak berlaku. Jangan menyebarkan password." id="credential-secret-help" label="Kata sandi aktif" />
        <div class="actions">
            <button id="toggle" type="button" aria-controls="secret" aria-pressed="false">Tampilkan kata sandi</button>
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
            toggle.setAttribute('aria-pressed', String(secret.type === 'text'));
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
                toggle.setAttribute('aria-pressed', 'true');
                status.textContent = 'Clipboard tidak tersedia. Salin kata sandi yang dipilih secara manual.';
            }
        });
        window.addEventListener('pagehide', () => { secret.value = ''; secret.defaultValue = ''; });
        window.addEventListener('pageshow', event => { if (event.persisted) location.replace(document.querySelector('a.back').href); });
    }
</script>
</body>
</html>
