<?php

namespace App\Http\Controllers;

use App\Models\AssessmentAssignment;
use App\Models\InstrumentVersion;
use App\Models\ReportExport;
use App\Services\Assessment\AssignmentSpreadsheet;
use App\Services\Assessment\InstrumentSpreadsheet;
use App\Services\Assessment\MasterSpreadsheet;
use App\Services\Assessment\ReportDelivery;
use App\Services\Assessment\Workbook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AssessmentFileController
{
    public function download(Request $request, ReportExport $export, ReportDelivery $delivery): StreamedResponse
    {
        return $delivery->download($request->user('web'), $export);
    }

    public function template(Request $request, string $kind, MasterSpreadsheet $master, Workbook $workbook): StreamedResponse
    {
        $model = match ($kind) {
            'assignments' => AssessmentAssignment::class,
            'instruments' => InstrumentVersion::class,
            default => $master->model($kind),
        };
        Gate::forUser($request->user('web'))->authorize('create', $model);
        $headers = match ($kind) {
            'assignments' => [...AssignmentSpreadsheet::HEADERS, ...AssignmentSpreadsheet::OPTIONAL_HEADERS],
            'instruments' => InstrumentSpreadsheet::HEADERS,
            default => $master->headers($kind),
        };
        $records = $kind === 'instruments' ? [InstrumentSpreadsheet::EXAMPLE] : [];
        $disk = Storage::disk('local');
        $disk->makeDirectory('templates');
        $path = 'templates/'.Str::uuid().'.xlsx';

        return response()->streamDownload(function () use ($disk, $path, $workbook, $headers, $records): void {
            try {
                $workbook->write($disk->path($path), $headers, $records);
                readfile($disk->path($path));
            } finally {
                $disk->delete($path);
            }
        }, 'templat-'.$kind.'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }
}
