<?php

namespace App\Services\Assessment;

use App\Models\ApplicationSetting;
use Symfony\Component\HttpFoundation\StreamedResponse;
use XMLWriter;

/** Bounded, memory-only XLSX for confidential credential delivery. */
class CredentialWorkbook
{
    public function render(#[\SensitiveParameter] array $entries, bool $reprint = false): string
    {
        if (count($entries) < 1 || count($entries) > 100) {
            throw new \InvalidArgumentException('Maksimal 100 akun per dokumen.');
        }

        $settings = ApplicationSetting::current();
        $rows = [['Nama Pengguna', $reprint ? 'Kata Sandi Aktif' : 'Kata Sandi Baru', 'Penerima', 'Periode', 'Batas Akses', 'URL Portal']];
        if ($reprint) {
            $rows[0][] = 'Status Kredensial';
        }
        foreach ($entries as $entry) {
            $account = $entry['account']->loadMissing(['recipient.employee', 'period']);
            $period = $account->period;
            $rows[] = [
                $account->username,
                $entry['password'] ?? '',
                $account->recipient?->displayName() ?? 'Penilai',
                $period->name,
                ($account->expires_at?->min($period->ends_at) ?? $period->ends_at)->timezone($settings->timezone)->format('d/m/Y H:i T'),
                rtrim(config('app.url'), '/').'/',
            ];
            if ($reprint) {
                $rows[array_key_last($rows)][] = $entry['password'] !== null ? 'Tersedia' : ($entry['credential_note'] ?? 'Tidak tersedia');
            }
        }

        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->startDocument('1.0', 'UTF-8', 'yes');
        $xml->startElementNs(null, 'worksheet', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $xml->startElement('sheetViews');
        $xml->startElement('sheetView');
        $xml->writeAttribute('workbookViewId', '0');
        $xml->startElement('pane');
        $xml->writeAttribute('ySplit', '1');
        $xml->writeAttribute('topLeftCell', 'A2');
        $xml->writeAttribute('activePane', 'bottomLeft');
        $xml->writeAttribute('state', 'frozen');
        $xml->endElement();
        $xml->endElement();
        $xml->endElement();
        $xml->startElement('cols');
        foreach (($reprint ? [20, 32, 32, 32, 28, 48, 64] : [20, 32, 32, 32, 28, 48]) as $index => $width) {
            $xml->startElement('col');
            $xml->writeAttribute('min', (string) ($index + 1));
            $xml->writeAttribute('max', (string) ($index + 1));
            $xml->writeAttribute('width', (string) $width);
            $xml->writeAttribute('customWidth', '1');
            $xml->endElement();
        }
        $xml->endElement();
        $xml->startElement('sheetData');
        foreach ($rows as $index => $row) {
            $xml->startElement('row');
            $xml->writeAttribute('r', (string) ($index + 1));
            foreach ($row as $column => $value) {
                $xml->startElement('c');
                $xml->writeAttribute('r', chr(65 + $column).($index + 1));
                $xml->writeAttribute('t', 'inlineStr');
                $xml->startElement('is');
                $xml->startElement('t');
                $xml->writeAttribute('xml:space', 'preserve');
                $xml->text(preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string) $value) ?? '');
                $xml->endElement();
                $xml->endElement();
                $xml->endElement();
            }
            $xml->endElement();
        }
        $xml->endElement();
        $xml->endElement();
        $xml->endDocument();

        return $this->archive([
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><bookViews><workbookView/></bookViews><sheets><sheet name="Kredensial Rahasia" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
            'xl/worksheets/sheet1.xml' => $xml->outputMemory(),
        ]);
    }

    public function download(#[\SensitiveParameter] string $workbook, string $name): StreamedResponse
    {
        return response()->streamDownload(static function () use ($workbook): void {
            echo $workbook;
        }, $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /** ZIP32 with fixed part names, no temporary files or external resources. */
    private function archive(#[\SensitiveParameter] array $files): string
    {
        $body = '';
        $directory = '';
        foreach ($files as $name => $content) {
            $compressed = gzdeflate($content, 6);
            if ($compressed === false) {
                throw new \RuntimeException('Berkas tidak dapat dibuat.');
            }
            $crc = crc32($content);
            $size = strlen($content);
            $packed = strlen($compressed);
            $length = strlen($name);
            $offset = strlen($body);
            $body .= pack('VvvvvvVVVvv', 0x04034B50, 20, 0, 8, 0, 33, $crc, $packed, $size, $length, 0).$name.$compressed;
            $directory .= pack('VvvvvvvVVVvvvvvVV', 0x02014B50, 20, 20, 0, 8, 0, 33, $crc, $packed, $size, $length, 0, 0, 0, 0, 0, $offset).$name;
        }

        return $body.$directory.pack('VvvvvVVv', 0x06054B50, 0, 0, count($files), count($files), strlen($directory), strlen($body), 0);
    }
}
