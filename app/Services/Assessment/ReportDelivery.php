<?php

namespace App\Services\Assessment;

use App\Jobs\GenerateAssessmentExport;
use App\Models\ApplicationSetting;
use App\Models\AuditEntry;
use App\Models\ReportExport;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportDelivery
{
    public function __construct(private ReportCatalog $catalog, private PdfRenderer $pdf, private Workbook $workbook) {}

    public function request(User $actor, string $type, string $format, array $parameters): ReportExport
    {
        $actor = clone $actor;
        $actor->freezeExportScope();
        $parameters = $this->catalog->authorize($actor, $type, $parameters);
        if ($actor->scope_unit_id !== null) {
            $parameters['_unit_ids'] = $actor->unitScopeIds();
        }
        if (! in_array($format, ['xlsx', 'pdf'], true)) {
            throw ValidationException::withMessages(['format' => 'Pilih PDF atau XLSX.']);
        }
        $export = DB::transaction(function () use ($actor, $type, $format, $parameters): ReportExport {
            $this->catalog->lockResultPeriod($type, $parameters);
            $this->catalog->authorize($actor, $type, $parameters);
            $export = ReportExport::create([
                'requested_by' => $actor->id,
                'type' => $type,
                'format' => $format,
                'parameters' => $parameters,
                'expires_at' => now()->addHours(ApplicationSetting::current()->export_retention_hours),
            ]);
            AuditEntry::record('export.requested', $export, $actor, ['type' => $type, 'format' => $format]);
            GenerateAssessmentExport::dispatch($export->id)->afterCommit();

            return $export;
        });

        return $export;
    }

    public function repeat(User $actor, ReportExport $previous): ReportExport
    {
        return DB::transaction(function () use ($actor, $previous): ReportExport {
            $previous = ReportExport::lockForUpdate()->findOrFail($previous->id);
            Gate::forUser($actor)->authorize('view', $previous);
            if (! in_array($previous->status, ['failed', 'expired'], true) && $previous->expires_at > now()) {
                throw ValidationException::withMessages(['export' => 'Dokumen belum gagal atau kedaluwarsa.']);
            }
            // New UUID prevents stale workers from overwriting the new export.
            $format = $previous->failure_code === 'pdf_size' ? 'xlsx' : $previous->format;
            $next = $this->request($actor, $previous->type, $format, $previous->parameters);
            AuditEntry::record('export.repeated', $next, $actor, ['source_export_id' => $previous->id]);

            return $next;
        }, 3);
    }

    public function generate(string $id): void
    {
        $export = ReportExport::with('requester')->find($id);
        if ($export === null || $export->status !== 'queued') {
            return;
        }
        if ($export->expires_at <= now()) {
            return;
        }
        $export->requester->freezeExportScope();
        if (! Gate::forUser($export->requester)->allows('view', $export)) {
            $this->markFailed($id, 'permission');

            return;
        }
        $disk = Storage::disk('local');
        $disk->makeDirectory(dirname($export->path()));
        $tempPath = $export->path().'.part';
        try {
            $records = $this->catalog->records($export->requester, $export->type, $export->parameters, forPdf: $export->format === 'pdf');
            $headers = $this->catalog->headers($export->type);

            if ($export->format === 'xlsx') {
                $this->workbook->write($disk->path($tempPath), $headers, $records);
            } else {
                $rows = [];
                foreach ($records as $record) {
                    if (count($rows) >= 1500) {
                        $this->markFailed($id, 'pdf_size');

                        return;
                    }
                    $rows[] = $record;
                }
                $document = $this->pdf->render('documents.assessment-report', [
                    'settings' => ApplicationSetting::current(),
                    'title' => ReportCatalog::LABELS[$export->type],
                    'headers' => $headers,
                    'rows' => $rows,
                    'summary' => $this->catalog->summary($export->requester, $export->type, $export->parameters),
                ], count($headers) > 5 ? 'landscape' : 'portrait');
                if (! $disk->put($tempPath, $document)) {
                    throw new \RuntimeException('Berkas laporan tidak dapat ditulis.');
                }
            }
            DB::transaction(function () use ($id, $disk, $tempPath, $export): void {
                $this->catalog->lockResultPeriod($export->type, $export->parameters);
                $current = ReportExport::lockForUpdate()->findOrFail($id);
                if ($current->status !== 'queued' || $current->expires_at <= now()) {
                    return;
                }
                if (! Gate::forUser($current->requester)->allows('view', $current)) {
                    $current->forceFill(['status' => 'failed', 'failure_code' => 'permission'])->save();

                    return;
                }
                $this->catalog->authorize($current->requester, $current->type, $current->parameters);
                if (! $disk->move($tempPath, $current->path())) {
                    throw new \RuntimeException('Berkas laporan tidak dapat disimpan.');
                }
                $current->forceFill(['status' => 'ready'])->save();
            });
        } finally {
            $disk->delete($tempPath);
        }
    }

    public function download(User $actor, ReportExport $export): StreamedResponse
    {
        $export = $export->fresh() ?? abort(404);
        Gate::forUser($actor)->authorize('view', $export);
        $this->catalog->authorize($actor, $export->type, $export->parameters);
        $disk = Storage::disk('local');
        abort_unless($export->ready() && $disk->exists($export->path()), 404);
        AuditEntry::record('export.downloaded', $export, $actor, ['type' => $export->type]);

        return $disk->download($export->path(), 'assessment360-'.$export->type.'.'.$export->format, [
            'Content-Type' => $export->format === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function purge(): void
    {
        ReportExport::where('expires_at', '<=', now())->where('status', '!=', 'expired')->chunkById(100, function ($exports): void {
            foreach ($exports as $export) {
                DB::transaction(function () use ($export): void {
                    $current = ReportExport::lockForUpdate()->findOrFail($export->id);
                    $disk = Storage::disk('local');
                    $directory = dirname($current->path());
                    if ($disk->directoryExists($directory) && ! $disk->deleteDirectory($directory)) {
                        throw new \RuntimeException('Berkas laporan kedaluwarsa tidak dapat dihapus.');
                    }
                    $current->forceFill(['status' => 'expired'])->save();
                });
            }
        });
    }

    public function markFailed(string $id, string $code): void
    {
        ReportExport::whereKey($id)->where('status', 'queued')->update(['status' => 'failed', 'failure_code' => $code]);
    }
}
