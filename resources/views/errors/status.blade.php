@php
    $status = $status ?? $exception->getStatusCode();
    [$title, $description] = match ($status) {
        401 => ['Silakan masuk kembali', 'Sesi Anda tidak tersedia. Masuk kembali untuk melanjutkan.'],
        403 => ['Akses tidak tersedia', 'Anda tidak memiliki izin untuk membuka halaman ini. Kembali ke halaman utama atau hubungi SDM jika membutuhkan bantuan.'],
        404 => ['Halaman tidak ditemukan', 'Halaman mungkin sudah dipindahkan atau tidak tersedia untuk akun Anda.'],
        409 => ['Data telah berubah', 'Data mungkin telah diperbarui. Kembali ke halaman utama dan buka kembali pekerjaan Anda.'],
        419 => ['Sesi telah berakhir', 'Buka kembali aplikasi dan masuk jika diperlukan. Periksa draf terakhir yang tersimpan sebelum melanjutkan.'],
        422 => ['Permintaan belum dapat diproses', 'Periksa kembali informasi yang dimasukkan, lalu coba lagi.'],
        423 => ['Pengisian belum tersedia', 'Penugasan sedang terkunci atau periode pengisian tidak terbuka. Kembali ke penugasan untuk memeriksa jadwal dan status.'],
        429 => ['Terlalu banyak percobaan', 'Tunggu sebelum mencoba kembali. Hubungi SDM jika Anda mengalami kesulitan masuk.'],
        500 => ['Layanan mengalami kendala', 'Terjadi gangguan saat memproses permintaan Anda. Coba kembali nanti atau hubungi pengelola aplikasi.'],
        503 => ['Layanan sementara tidak tersedia', 'Aplikasi mungkin sedang dalam pemeliharaan. Silakan coba kembali nanti.'],
        default => ['Halaman belum dapat dibuka', 'Permintaan belum dapat diproses. Kembali ke halaman utama atau coba lagi nanti.'],
    };
    $admin = request()->is('admin', 'admin/*', 'livewire/*', 'livewire-*/*');
    $home = $admin ? url('/admin') : url('/');
    $retryAfter = isset($exception) ? ($exception->getHeaders()['Retry-After'] ?? null) : ($retryAfter ?? null);
@endphp
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $title }} · Assessment360</title>
    <style>
        :root{color-scheme:light;--paper:#f4f6f2;--surface:#fff;--ink:#102c27;--muted:#536862;--line:#dbe4df;--action:#124c43;--tint:#e7f2ed;font-family:system-ui,-apple-system,"Segoe UI",sans-serif}
        *{box-sizing:border-box}body{min-height:100vh;margin:0;background:var(--paper);color:var(--ink);display:flex;flex-direction:column;line-height:1.55}
        header{background:var(--surface);border-bottom:1px solid var(--line);padding:18px max(20px,calc((100% - 72rem)/2));display:flex;gap:12px;align-items:center;font-weight:750;font-size:1.12rem;letter-spacing:-.025em}
        .mark{width:42px;height:42px;display:grid;place-items:center;border-radius:12px;background:var(--action);color:white;flex:none}.mark svg{width:24px;height:24px}
        main{width:min(100% - 32px,37rem);margin:clamp(2rem,7vw,6rem) auto 2rem;padding:clamp(1.5rem,5vw,3rem);border:1px solid var(--line);border-radius:20px;background:var(--surface);box-shadow:0 8px 30px #18372c10;overflow-wrap:anywhere}
        .eyebrow{color:var(--action);font-size:.78rem;letter-spacing:.09em;font-weight:750;text-transform:uppercase;margin:0 0 12px}
        h1{font-size:clamp(1.75rem,4vw,2.5rem);letter-spacing:-.045em;line-height:1.13;margin:0 0 14px}
        p{color:var(--muted);margin:0 0 16px}.retry{font-weight:650;color:var(--ink)}
        a{display:inline-flex;align-items:center;justify-content:center;gap:12px;min-height:44px;padding:12px 18px;border-radius:10px;background:var(--action);color:white;font-weight:650;text-decoration:none;margin-top:8px}
        a:focus-visible{outline:3px solid #087e75;outline-offset:4px}footer{margin:auto auto 0;padding:20px;color:var(--muted);font-size:.85rem;text-align:center}
        @media(max-width:480px){a{width:100%}}
    </style>
</head>
<body>
<header><span class="mark" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M9 5H6a2 2 0 0 0-2 2v13h16V7a2 2 0 0 0-2-2h-3"/><rect x="9" y="3" width="6" height="4" rx="1"/><path d="m8 13 3 3 5-6"/></svg></span>Assessment360</header>
<main>
    <p class="eyebrow">Informasi layanan · {{ $status }}</p>
    <h1>{{ $title }}</h1>
    <p>{{ $description }}</p>
    @if($status === 429 && is_numeric($retryAfter) && (int) $retryAfter > 0)
        <p class="retry">Coba kembali setelah {{ max(1, (int) $retryAfter) }} detik.</p>
    @endif
    <a href="{{ $home }}">{{ $admin ? 'Kembali ke panel administrasi' : 'Kembali ke portal penilai' }} <span aria-hidden="true">→</span></a>
</main>
<footer>Assessment360 · Layanan penilaian</footer>
</body>
</html>
