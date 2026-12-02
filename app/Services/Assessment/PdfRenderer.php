<?php

namespace App\Services\Assessment;

use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PdfRenderer
{
    public function render(string $template, #[\SensitiveParameter] array $data, string $orientation = 'portrait'): string
    {
        $options = new Options([
            'isRemoteEnabled' => false,
            'isPhpEnabled' => false,
            'isJavascriptEnabled' => false,
            'defaultFont' => 'DejaVu Sans',
            'chroot' => [resource_path('views')],
        ]);
        $pdf = new Dompdf($options);
        $pdf->setPaper('a4', $orientation);
        $pdf->loadHtml(view($template, $data)->render(), 'UTF-8');
        $pdf->render();

        return $pdf->output();
    }

    public function download(#[\SensitiveParameter] string $pdf, string $name): StreamedResponse
    {
        return response()->streamDownload(static function () use ($pdf): void {
            echo $pdf;
        }, $name, [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
