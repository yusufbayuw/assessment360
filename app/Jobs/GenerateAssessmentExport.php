<?php

namespace App\Jobs;

use App\Services\Assessment\ReportDelivery;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

class GenerateAssessmentExport implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 180;

    public int $uniqueFor = 3600;

    public function __construct(public string $exportId) {}

    public function uniqueId(): string
    {
        return $this->exportId;
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->exportId))->releaseAfter(15)->expireAfter(240)];
    }

    public function handle(ReportDelivery $delivery): void
    {
        $delivery->generate($this->exportId);
    }

    public function failed(?Throwable $exception): void
    {
        app(ReportDelivery::class)->markFailed($this->exportId, 'generation');
    }
}
