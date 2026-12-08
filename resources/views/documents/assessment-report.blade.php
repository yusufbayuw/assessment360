<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        @page { margin: 34px; }
        body { color: #182b27; font: 9pt DejaVu Sans, sans-serif; }
        h1 { margin: 7pt 0; font-size: 17pt; }
        p { margin: 4pt 0 12pt; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        th, td { border: 1px solid #ccd9d5; padding: 5pt; text-align: left; vertical-align: top; overflow-wrap: break-word; }
        th { background: #eaf3f0; }
        h2 { margin: 12pt 0 6pt; font-size: 12pt; }
        .summary { margin-bottom: 8pt; }
        .summary th { width: 34%; }
        .summary-notes { padding-left: 14pt; margin: 5pt 0 10pt; }
        .summary-notes li { margin-bottom: 4pt; }
        tr { page-break-inside: avoid; }
        thead { display: table-header-group; }
    </style>
</head>
<body>
    <strong>{{ $settings->organization_name }}</strong>
    <h1>{{ $title }}</h1>
    <p>Dokumen internal · {{ now($settings->timezone)->format('d/m/Y H:i T') }}</p>
    @if(!empty($summary))
        <h2>{{ $summary['title'] }}</h2>
        <table class="summary">
            @foreach($summary['items'] as $item)
                <tr><th scope="row">{{ $item['label'] }}</th><td>{{ $item['value'] }}</td></tr>
            @endforeach
        </table>
        <ul class="summary-notes">
            @foreach($summary['notes'] as $note)
                <li>{{ $note }}</li>
            @endforeach
        </ul>
        <h2>Rincian Hasil</h2>
    @endif
    <table>
        <thead>
            <tr>@foreach($headers as $header)<th scope="col">{{ $header }}</th>@endforeach</tr>
        </thead>
        <tbody>
            @forelse($rows as $row)
                <tr>@foreach($row as $cell)<td>{{ $cell ?? '—' }}</td>@endforeach</tr>
            @empty
                <tr><td colspan="{{ count($headers) }}">Tidak ada data.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
