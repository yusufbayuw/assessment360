<?php

namespace App\Http\Controllers;

use App\Models\AssessmentAssignment;
use App\Models\ReportExport;
use App\Services\Assessment\AssignmentSpreadsheet;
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
        $model = $kind === 'assignments' ? AssessmentAssignment::class : $master->model($kind);
        Gate::forUser($request->user('web'))->authorize('create', $model);
        $headers = $kind === 'assignments' ? AssignmentSpreadsheet::HEADERS : $master->headers($kind);
        $disk = Storage::disk('local');
        $disk->makeDirectory('templates');
        $path = 'templates/'.Str::uuid().'.xlsx';

        return response()->streamDownload(function () use ($disk, $path, $workbook, $headers): void {
            try {
                $workbook->write($disk->path($path), $headers, []);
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
