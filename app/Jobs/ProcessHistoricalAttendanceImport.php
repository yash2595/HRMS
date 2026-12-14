<?php

namespace App\Jobs;

use App\Services\Biometrics\BiometricAttendanceImportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ProcessHistoricalAttendanceImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 900;

    public function __construct(public readonly int $importId, public readonly int $workspaceRoleId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(BiometricAttendanceImportService $imports): void
    {
        $imports->processHistoricalImport($this->importId, $this->workspaceRoleId);
    }

    public function failed(Throwable $exception): void
    {
        app(BiometricAttendanceImportService::class)->markHistoricalImportFailed($this->importId, 'worker_failed');
    }
}
