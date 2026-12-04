<?php

namespace App\Services\Assessment;

use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Reader\XLSX\Options as ReaderOptions;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Options as WriterOptions;
use OpenSpout\Writer\XLSX\Writer;
use ZipArchive;

class Workbook
{
    public function read(string $path, array $headers, array $optionalHeaders = []): array
    {
        $this->validateArchive($path);
        $options = new ReaderOptions;
        $options->setTempFolder(dirname($path));
        $reader = new Reader($options);

        try {
            $reader->open($path);
            $records = [];
            $actualHeaders = null;
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $number => $row) {
                    $cells = $row->getCells();
                    $this->require(count($cells) <= count($headers), "Baris {$number} memiliki kolom berlebih.");
                    $values = [];
                    foreach ($cells as $cell) {
                        $value = $cell->getValue();
                        $this->require(! $cell instanceof FormulaCell && (is_scalar($value) || $value === null), "Gunakan nilai teks atau angka pada baris {$number}.");
                        $values[] = trim(is_bool($value) ? ($value ? '1' : '0') : (string) $value);
                    }
                    if ($actualHeaders === null) {
                        $actualHeaders = array_map('strtolower', $values);
                        $expected = array_map('strtolower', $headers);
                        $required = array_diff($expected, array_map('strtolower', $optionalHeaders));
                        $this->require(count($actualHeaders) === count(array_unique($actualHeaders))
                            && array_diff($required, $actualHeaders) === [] && array_diff($actualHeaders, $expected) === [],
                            'Judul kolom harus sesuai templat yang dipilih.');

                        continue;
                    }
                    $this->require(count($records) < 1000, 'Maksimal 1.000 baris data per impor.');
                    $this->require(count($values) <= count($actualHeaders), "Baris {$number} memiliki kolom berlebih.");
                    $records[] = ['row' => $number, ...array_combine($actualHeaders, array_pad($values, count($actualHeaders), ''))];
                }
                break;
            }
            $this->require($records !== [], 'Lembar pertama tidak memiliki data untuk diimpor.');

            return $records;
        } catch (ValidationException $error) {
            throw $error;
        } catch (\Throwable) {
            throw ValidationException::withMessages(['file' => 'Berkas XLSX tidak dapat dibaca.']);
        } finally {
            $reader->close();
        }
    }

    public function write(string $path, array $headers, iterable $records): void
    {
        $options = new WriterOptions;
        $options->setTempFolder(dirname($path));
        $writer = new Writer($options);
        $writer->openToFile($path);
        $headerStyle = (new Style)->setFontBold()->setFontColor('FFFFFF')->setBackgroundColor('20594F');

        try {
            $writer->getCurrentSheet()->setName('Assessment360');
            $writer->addRow($this->row($headers, $headerStyle));
            foreach ($records as $record) {
                $writer->addRow($this->row($record));
            }
        } finally {
            $writer->close();
        }
    }

    public function row(array $values, ?Style $style = null): Row
    {
        return new Row(array_map(fn ($value): Cell => is_string($value) ? new StringCell($value, null) : Cell::fromValue($value), array_values($values)), $style);
    }

    private function validateArchive(string $path): void
    {
        $this->require(is_file($path) && filesize($path) <= 5 * 1024 * 1024, 'Ukuran berkas XLSX maksimal 5 MB.');
        $archive = new ZipArchive;
        $this->require($archive->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'Berkas harus berupa XLSX.');
        try {
            $this->require($archive->numFiles <= 300 && $archive->locateName('xl/workbook.xml') !== false, 'Struktur berkas XLSX tidak valid.');
            $expanded = 0;
            for ($i = 0; $i < $archive->numFiles; $i++) {
                $entry = $archive->statIndex($i);
                $this->require($entry !== false && ! preg_match('~(^/|\\\\|(?:^|/)\.\.(?:$|/)|externalLinks/|vbaProject\.bin$)~i', $entry['name']),
                    'Makro, tautan eksternal dan jalur arsip tidak diizinkan.');
                $expanded += $entry['size'];
                $this->require($expanded <= 32 * 1024 * 1024, 'Isi berkas XLSX terlalu besar.');
            }
        } finally {
            $archive->close();
        }
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['file' => $message]);
        }
    }
}
