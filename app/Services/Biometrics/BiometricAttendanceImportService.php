<?php

namespace App\Services\Biometrics;

use App\Jobs\ProcessHistoricalAttendanceImport;
use App\Models\BiometricDevice;
use App\Models\BiometricDeviceEmployeeMapping;
use App\Models\BiometricHistoricalImport;
use App\Models\BiometricIngestionBatch;
use App\Models\User;
use App\Services\Employees\DocumentMalwareScanner;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

class BiometricAttendanceImportService
{
    private const PREVIEW_TTL_MINUTES = 20;

    private const SOURCE_CHUNK_BYTES = 262144;

    public function __construct(
        private readonly BiometricAttendanceFileParser $parser,
        private readonly BiometricAuthorizationService $authorization,
        private readonly BiometricIngestionService $ingestion,
        private readonly BiometricTimestampNormalizer $timestamps,
        private readonly DocumentMalwareScanner $scanner,
    ) {}

    /** @return array<string, mixed> */
    public function uploadHistorical(User $actor, int $deviceId, UploadedFile $file): array
    {
        $device = $this->authorizedDevice($actor, $deviceId);
        $this->scanUploadedBackup($file, historical: true);
        $records = $this->normalizeRows($this->parser->parseHistorical($file));
        $path = $file->getRealPath();
        $size = $file->getSize();
        if (! is_string($path) || ! is_file($path) || ! is_int($size) || $size < 1) {
            throw ValidationException::withMessages(['file' => 'The attendance file is unavailable.']);
        }

        $checksum = hash_file('sha256', $path);
        if (! is_string($checksum)) {
            throw ServiceUnavailableHttpException(null, 'The attendance backup could not be verified.');
        }

        $previewRows = [];
        $invalidRows = 0;
        foreach ($records as $offset => $record) {
            $errorCode = $this->rowError($record, $device);
            $rowNumber = (int) ($record['__file_row_number'] ?? $offset + 2);
            if ($errorCode !== null) {
                $invalidRows++;
            }
            if (count($previewRows) < 20) {
                $previewRows[] = [
                    'row_number' => $rowNumber,
                    'timestamp' => is_string($record['timestamp'] ?? null) ? $record['timestamp'] : null,
                    'timezone' => is_string($record['timezone'] ?? null) ? $record['timezone'] : $device->source_timezone,
                    'event_type' => is_string($record['event_type'] ?? null) ? $record['event_type'] : null,
                    'employee_identifier_present' => is_string($record['employee_identifier'] ?? null) && $record['employee_identifier'] !== '',
                    'error_code' => $errorCode,
                ];
            }
        }

        $mappingRequirements = $this->mappingRequirements($device, $records);
        $encryptedMappingRequirements = Crypt::encryptString(json_encode($mappingRequirements, JSON_THROW_ON_ERROR));

        $extension = strtolower($file->getClientOriginalExtension());
        $retentionDays = max(0, (int) config('biometric-historical-import.source_retention_days', 0));
        $retentionUntil = $retentionDays > 0 ? now('UTC')->addDays($retentionDays) : null;
        $safeName = basename(str_replace('\\', '/', (string) $file->getClientOriginalName()));
        $safeName = mb_strcut(preg_replace('/[^A-Za-z0-9._ -]/', '_', $safeName) ?: 'attendance-backup.'.$extension, 0, 255, 'UTF-8');

        $import = DB::transaction(function () use ($actor, $device, $records, $path, $size, $checksum, $extension, $invalidRows, $safeName, $retentionUntil, $encryptedMappingRequirements): BiometricHistoricalImport {
            $currentActor = $this->authorization->activeActor($actor);
            $this->authorization->assertDeviceScope($currentActor, 'attendance.import', $device);
            $import = BiometricHistoricalImport::query()->create([
                'device_id' => $device->id,
                'issued_by_user_id' => $currentActor->id,
                'original_filename' => $safeName,
                'source_format' => $extension,
                'source_sha256' => $checksum,
                'source_size_bytes' => $size,
                'status' => 'uploaded',
                'total_records' => count($records),
                'preview_invalid_rows' => $invalidRows,
                'encrypted_mapping_requirements' => $encryptedMappingRequirements,
                'next_source_row' => 2,
                'source_retention_until' => $retentionUntil,
            ]);
            $this->persistEncryptedSource((int) $import->id, $path, $size, $checksum);

            return $import;
        }, 3);

        return [
            'import_id' => (int) $import->id,
            'status' => $import->status,
            'source' => ['filename' => $import->original_filename, 'format' => $import->source_format, 'size_bytes' => (int) $import->source_size_bytes, 'sha256' => $import->source_sha256],
            'total_records' => count($records),
            'processed_records' => 0,
            'successful_records' => 0,
            'duplicate_records' => 0,
            'unmatched_records' => 0,
            'ambiguous_records' => 0,
            'failed_records' => 0,
            'rows_valid' => count($records) - $invalidRows,
            'rows_invalid' => $invalidRows,
            'preview_rows' => $previewRows,
            'preview_truncated' => count($records) > count($previewRows),
            'mapping_requirements' => $mappingRequirements,
        ];
    }

    public function confirmHistorical(User $actor, int $importId, int $workspaceRoleId): BiometricHistoricalImport
    {
        $candidate = $this->historicalImport($actor, $importId, false);
        if ($candidate->status === 'uploaded') {
            $plainPath = $this->materializeEncryptedSource($candidate);
            try {
                $upload = new UploadedFile($plainPath, 'attendance-backup.'.$candidate->source_format, null, UPLOAD_ERR_OK, true);
                $device = $this->authorizedDevice($actor, (int) $candidate->device_id);
                $records = $this->normalizeRows($this->parser->parseHistorical($upload));
                foreach ($records as $record) {
                    if ($this->rowError($record, $device) !== null) {
                        throw new ConflictHttpException('Resolve all attendance row validation issues before confirmation.');
                    }
                }
                if ($this->mappingRequirements($device, $records) !== []) {
                    throw new ConflictHttpException('Create authorized historical employee mappings for all listed biometric IDs, then confirm the import.');
                }
            } finally {
                @unlink($plainPath);
            }
        }
        $dispatch = false;
        $import = DB::transaction(function () use ($actor, $importId, &$dispatch): BiometricHistoricalImport {
            $import = BiometricHistoricalImport::query()->whereKey($importId)->lockForUpdate()->firstOrFail();
            $this->authorizeImport($actor, $import);
            if ($import->status === 'uploaded') {
                $import->status = 'queued';
                $import->encrypted_mapping_requirements = Crypt::encryptString('[]');
                $import->confirmed_at = now('UTC');
                $import->save();
                $dispatch = true;
            } elseif (! in_array($import->status, ['queued', 'processing', 'completed', 'completed_with_errors'], true)) {
                throw new ConflictHttpException('This attendance import cannot be confirmed in its current state.');
            }

            return $import;
        }, 3);

        if ($dispatch) {
            ProcessHistoricalAttendanceImport::dispatch((int) $import->id, $workspaceRoleId);
        }

        return $import->refresh();
    }

    public function resumeHistorical(User $actor, int $importId, int $workspaceRoleId): BiometricHistoricalImport
    {
        $dispatch = false;
        $import = DB::transaction(function () use ($actor, $importId, &$dispatch): BiometricHistoricalImport {
            $import = BiometricHistoricalImport::query()->whereKey($importId)->lockForUpdate()->firstOrFail();
            $this->authorizeImport($actor, $import);
            if ($import->status === 'uploaded') {
                throw new ConflictHttpException('Confirm the validated attendance backup before processing it.');
            }
            if (in_array($import->status, ['completed', 'completed_with_errors'], true)) {
                return $import;
            }
            if ($import->status === 'processing' && $import->processing_lease_until?->isFuture()) {
                throw new ConflictHttpException('This attendance import is already processing.');
            }

            $import->status = 'queued';
            $import->processing_token = null;
            $import->processing_lease_until = null;
            $import->last_error_code = null;
            $import->save();
            $dispatch = true;

            return $import;
        }, 3);

        if ($dispatch) {
            ProcessHistoricalAttendanceImport::dispatch((int) $import->id, $workspaceRoleId);
        }

        return $import->refresh();
    }

    public function historicalImport(User $actor, int $importId, bool $refreshMappingRequirements = true): BiometricHistoricalImport
    {
        $import = BiometricHistoricalImport::query()->whereKey($importId)->firstOrFail();
        $this->authorizeImport($actor, $import);
        if ($refreshMappingRequirements && $import->status === 'uploaded') {
            $plainPath = $this->materializeEncryptedSource($import);
            try {
                $upload = new UploadedFile($plainPath, 'attendance-backup.'.$import->source_format, null, UPLOAD_ERR_OK, true);
                $records = $this->normalizeRows($this->parser->parseHistorical($upload));
                $import->encrypted_mapping_requirements = Crypt::encryptString(json_encode(
                    $this->mappingRequirements($import->device, $records),
                    JSON_THROW_ON_ERROR,
                ));
            } finally {
                @unlink($plainPath);
            }
        }

        return $import;
    }

    public function historicalImportsForDevice(User $actor, int $deviceId, int $perPage = 20): LengthAwarePaginator
    {
        $device = BiometricDevice::query()->whereKey($deviceId)->firstOrFail();
        $currentActor = $this->authorization->activeActor($actor);
        $this->authorization->assertDeviceScope($currentActor, 'attendance.import', $device);

        return BiometricHistoricalImport::query()->where('device_id', $device->id)
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(max(1, min($perPage, 50)));
    }

    public function historicalRecords(User $actor, int $importId, int $perPage = 50): LengthAwarePaginator
    {
        $import = $this->historicalImport($actor, $importId, false);

        return DB::table('biometric_ingestion_records')
            ->join('biometric_ingestion_batches', 'biometric_ingestion_batches.id', '=', 'biometric_ingestion_records.batch_id')
            ->where('biometric_ingestion_batches.historical_import_id', $import->id)
            ->orderBy('biometric_ingestion_batches.id')->orderBy('biometric_ingestion_records.row_number')
            ->select([
                'biometric_ingestion_records.id', 'biometric_ingestion_records.row_number',
                'biometric_ingestion_records.external_employee_identifier', 'biometric_ingestion_records.original_timestamp',
                'biometric_ingestion_records.source_timezone', 'biometric_ingestion_records.occurred_at_utc',
                'biometric_ingestion_records.source_event_type', 'biometric_ingestion_records.employee_id',
                'biometric_ingestion_records.result', 'biometric_ingestion_records.safe_error_code',
            ])->paginate(max(1, min($perPage, 100)));
    }

    public function historicalSource(User $actor, int $importId): StreamedResponse
    {
        $import = $this->historicalImport($actor, $importId, false);
        if ($import->source_retention_until !== null && $import->source_retention_until->lessThanOrEqualTo(CarbonImmutable::now('UTC'))) {
            abort(410, 'The preserved attendance source reached its configured retention limit.');
        }
        $this->assertEncryptedSourceIntegrity($import);
        $chunkBytes = max(16384, min((int) config('biometric-historical-import.chunk_bytes', self::SOURCE_CHUNK_BYTES), 1048576));

        return response()->streamDownload(function () use ($import): void {
            foreach (DB::table('biometric_historical_import_chunks')->where('historical_import_id', $import->id)
                ->orderBy('chunk_index')->cursor() as $row) {
                echo Crypt::decryptString((string) $row->encrypted_payload);
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            }
        }, 'biometric-attendance-backup.'.$import->source_format, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function processHistoricalImport(int $importId, int $workspaceRoleId): void
    {
        $import = BiometricHistoricalImport::query()->whereKey($importId)->firstOrFail();
        $actor = User::query()->whereKey($import->issued_by_user_id)->firstOrFail();
        $this->activateWorkspaceForJob($actor, $workspaceRoleId);
        $token = (string) Str::uuid();

        $claimed = DB::transaction(function () use ($actor, $importId, $token): ?BiometricHistoricalImport {
            $import = BiometricHistoricalImport::query()->whereKey($importId)->lockForUpdate()->firstOrFail();
            $this->authorizeImport($actor, $import);
            if (in_array($import->status, ['completed', 'completed_with_errors'], true)) {
                return null;
            }
            if ($import->status === 'uploaded' || $import->confirmed_at === null) {
                throw new ConflictHttpException('The attendance import has not been confirmed.');
            }
            if ($import->status === 'processing' && $import->processing_lease_until?->isFuture()) {
                return null;
            }

            $now = now('UTC');
            $import->status = 'processing';
            $import->processing_token = $token;
            $import->processing_lease_until = $now->copy()->addSeconds((int) config('biometric-historical-import.processing_lease_seconds', 900));
            $import->started_at ??= $now;
            $import->retry_count++;
            $import->save();

            return $import;
        }, 3);

        if ($claimed === null) {
            return;
        }

        $plainPath = null;
        try {
            $plainPath = $this->materializeEncryptedSource($claimed);
            $this->scanHistoricalBackup($plainPath);
            $upload = new UploadedFile($plainPath, 'attendance-backup.'.$claimed->source_format, null, UPLOAD_ERR_OK, true);
            $records = $this->normalizeRows($this->parser->parseHistorical($upload));
            if (count($records) !== (int) $claimed->total_records) {
                throw new ServiceUnavailableHttpException(null, 'The preserved attendance backup no longer matches its validation summary.');
            }

            $offset = (int) $claimed->records_processed;
            $batchSize = max(1, min((int) config('biometric-historical-import.batch_size', 500), 500));
            while ($offset < count($records)) {
                $chunk = array_slice($records, $offset, $batchSize);
                $lastSourceRow = (int) ($chunk[array_key_last($chunk)]['__file_row_number'] ?? ($offset + count($chunk) + 1));
                $nextSourceRow = $lastSourceRow + 1;
                $batch = $this->ingestion->ingestHistoricalImportBatch(
                    $actor, (int) $claimed->device_id, (int) $claimed->id, $token,
                    $offset, $nextSourceRow, $chunk,
                );
                if (! in_array($batch->status, ['completed', 'completed_with_errors'], true)) {
                    throw new ServiceUnavailableHttpException(null, 'A historical attendance batch could not be saved. Retry the import safely.');
                }
                $offset += count($chunk);
            }
        } catch (Throwable $exception) {
            $this->releaseHistoricalImportAfterFailure($importId, $token, $this->safeHistoricalFailureCode($exception));
            throw $exception;
        } finally {
            if (is_string($plainPath) && is_file($plainPath)) {
                @unlink($plainPath);
            }
        }
    }

    public function markHistoricalImportFailed(int $importId, string $safeCode): void
    {
        DB::table('biometric_historical_imports')->where('id', $importId)
            ->where('status', 'processing')->where('processing_lease_until', '<=', now('UTC'))
            ->update(['status' => 'failed', 'processing_token' => null, 'processing_lease_until' => null, 'last_error_code' => $safeCode, 'updated_at' => now('UTC')]);
    }

    /** @return array<string, mixed> */
    public function historicalImportData(BiometricHistoricalImport $import): array
    {
        $mappingRequirements = [];
        if (is_string($import->encrypted_mapping_requirements) && $import->encrypted_mapping_requirements !== '') {
            try {
                $decoded = json_decode(Crypt::decryptString($import->encrypted_mapping_requirements), true, 512, JSON_THROW_ON_ERROR);
                $mappingRequirements = is_array($decoded) ? $decoded : [];
            } catch (Throwable) {
                $mappingRequirements = [];
            }
        }

        return [
            'id' => (int) $import->id,
            'device_id' => (int) $import->device_id,
            'filename' => $import->original_filename,
            'format' => $import->source_format,
            'sha256' => $import->source_sha256,
            'size_bytes' => (int) $import->source_size_bytes,
            'status' => $import->status,
            'total_records' => (int) $import->total_records,
            'processed_records' => (int) $import->records_processed,
            'successful_records' => (int) $import->records_accepted,
            'duplicate_records' => (int) $import->records_duplicate,
            'unmatched_records' => (int) $import->records_unmapped,
            'ambiguous_records' => (int) $import->records_ambiguous,
            'failed_records' => (int) $import->records_rejected,
            'remaining_records' => max(0, (int) $import->total_records - (int) $import->records_processed),
            'preview_invalid_rows' => (int) $import->preview_invalid_rows,
            'mapping_requirements' => $mappingRequirements,
            'next_source_row' => $import->next_source_row === null ? null : (int) $import->next_source_row,
            'retry_count' => (int) $import->retry_count,
            'last_error_code' => $import->last_error_code,
            'confirmed_at' => $import->confirmed_at?->toISOString(),
            'started_at' => $import->started_at?->toISOString(),
            'completed_at' => $import->completed_at?->toISOString(),
            'source_download_url' => route('api.v1.biometric.historical-imports.source', ['import' => $import->id]),
            'records_url' => route('api.v1.biometric.historical-imports.records', ['import' => $import->id]),
        ];
    }

    private function authorizeImport(User $actor, BiometricHistoricalImport $import): void
    {
        $this->authorizedDevice($actor, (int) $import->device_id);
    }

    /** @param list<array<string, mixed>> $records
     * @return list<array{external_employee_identifier: string, first_occurred_at_utc: string, last_occurred_at_utc: string, effective_from: string, effective_to: string}>
     */
    private function mappingRequirements(BiometricDevice $device, array $records): array
    {
        $observations = [];
        foreach ($records as $record) {
            if ($this->rowError($record, $device) !== null) {
                continue;
            }
            $identifier = (string) $record['employee_identifier'];
            $timezone = (string) ($record['timezone'] ?? $device->source_timezone);
            try {
                $occurredAt = CarbonImmutable::instance($this->timestamps->normalize((string) $record['timestamp'], $timezone));
            } catch (InvalidArgumentException) {
                continue;
            }
            $observations[$identifier][] = $occurredAt;
        }
        if ($observations === []) {
            return [];
        }

        $mappings = BiometricDeviceEmployeeMapping::query()
            ->where('device_id', $device->id)
            ->whereIn('external_employee_identifier', array_keys($observations))
            ->where('status', '!=', 'cancelled')
            ->get(['external_employee_identifier', 'effective_from', 'effective_to'])
            ->groupBy('external_employee_identifier');
        $requirements = [];

        foreach ($observations as $identifier => $dates) {
            $missingFirst = null;
            $missingLast = null;
            foreach ($dates as $date) {
                $covered = $mappings->get($identifier, collect())->contains(
                    fn (BiometricDeviceEmployeeMapping $mapping): bool => $mapping->effective_from->lessThanOrEqualTo($date)
                        && ($mapping->effective_to === null || $mapping->effective_to->greaterThan($date)),
                );
                if (! $covered) {
                    if ($missingFirst === null || $date->lessThan($missingFirst)) {
                        $missingFirst = $date;
                    }
                    if ($missingLast === null || $date->greaterThan($missingLast)) {
                        $missingLast = $date;
                    }
                }
            }
            if ($missingFirst === null || $missingLast === null) {
                continue;
            }

            $first = $missingFirst->utc();
            $last = $missingLast->utc();
            $requirements[] = [
                'external_employee_identifier' => (string) $identifier,
                'first_occurred_at_utc' => $first->toISOString(),
                'last_occurred_at_utc' => $last->toISOString(),
                'effective_from' => $first->startOfSecond()->format('Y-m-d\\TH:i:s\\Z'),
                'effective_to' => $last->startOfSecond()->addSecond()->format('Y-m-d\\TH:i:s\\Z'),
            ];
        }

        return $requirements;
    }

    private function activateWorkspaceForJob(User $actor, int $workspaceRoleId): void
    {
        $roleName = $actor->roles()->whereKey($workspaceRoleId)->where('roles.guard_name', 'web')->value('roles.name');
        if (! is_string($roleName)) {
            throw new AuthorizationException('The active workspace is no longer assigned.');
        }
        $request = app('request');
        $request->attributes->set('workspace.user_id', (int) $actor->id);
        $request->attributes->set('workspace.role_id', $workspaceRoleId);
        $request->attributes->set('workspace.role_name', $roleName);
        $request->attributes->set('workspace.invalidated', false);
    }

    private function persistEncryptedSource(int $importId, string $path, int $expectedBytes, string $expectedHash): void
    {
        $source = @fopen($path, 'rb');
        if ($source === false) {
            throw ServiceUnavailableHttpException(null, 'The attendance backup could not be preserved.');
        }
        $hash = hash_init('sha256');
        $bytes = 0;
        $index = 0;
        $batch = [];
        $chunkBytes = max(16384, min((int) config('biometric-historical-import.chunk_bytes', self::SOURCE_CHUNK_BYTES), 1048576));
        try {
            while (! feof($source)) {
                $chunk = fread($source, $chunkBytes);
                if ($chunk === false) {
                    throw ServiceUnavailableHttpException(null, 'The attendance backup could not be preserved.');
                }
                if ($chunk === '') {
                    break;
                }
                hash_update($hash, $chunk);
                $bytes += strlen($chunk);
                $batch[] = [
                    'historical_import_id' => $importId,
                    'chunk_index' => $index++,
                    'encrypted_payload' => Crypt::encryptString($chunk),
                    'plaintext_bytes' => strlen($chunk),
                ];
                if (count($batch) >= 4) {
                    DB::table('biometric_historical_import_chunks')->insert($batch);
                    $batch = [];
                }
            }
            if ($batch !== []) {
                DB::table('biometric_historical_import_chunks')->insert($batch);
            }
        } finally {
            fclose($source);
        }
        if ($bytes !== $expectedBytes || ! hash_equals($expectedHash, hash_final($hash))) {
            throw ServiceUnavailableHttpException(null, 'The attendance backup integrity check failed.');
        }
    }

    private function assertEncryptedSourceIntegrity(BiometricHistoricalImport $import): void
    {
        $hash = hash_init('sha256');
        $bytes = 0;
        $nextIndex = 0;
        foreach (DB::table('biometric_historical_import_chunks')->where('historical_import_id', $import->id)->orderBy('chunk_index')->cursor() as $row) {
            if ((int) $row->chunk_index !== $nextIndex++) {
                throw ServiceUnavailableHttpException(null, 'The preserved attendance backup is incomplete.');
            }
            try {
                $chunk = Crypt::decryptString((string) $row->encrypted_payload);
            } catch (Throwable) {
                throw ServiceUnavailableHttpException(null, 'The preserved attendance backup failed its integrity check.');
            }
            if (strlen($chunk) !== (int) $row->plaintext_bytes) {
                throw ServiceUnavailableHttpException(null, 'The preserved attendance backup failed its integrity check.');
            }
            hash_update($hash, $chunk);
            $bytes += strlen($chunk);
        }
        if ($bytes !== (int) $import->source_size_bytes || ! hash_equals((string) $import->source_sha256, hash_final($hash))) {
            throw ServiceUnavailableHttpException(null, 'The preserved attendance backup failed its integrity check.');
        }
    }

    private function materializeEncryptedSource(BiometricHistoricalImport $import): string
    {
        $path = tempnam(sys_get_temp_dir(), 'eev-biometric-import-');
        if ($path === false || ! chmod($path, 0600)) {
            if (is_string($path)) {
                @unlink($path);
            }
            throw ServiceUnavailableHttpException(null, 'The attendance backup is unavailable.');
        }
        $output = @fopen($path, 'wb');
        if ($output === false) {
            @unlink($path);
            throw ServiceUnavailableHttpException(null, 'The attendance backup is unavailable.');
        }
        $hash = hash_init('sha256');
        $bytes = 0;
        $nextIndex = 0;
        try {
            foreach (DB::table('biometric_historical_import_chunks')->where('historical_import_id', $import->id)->orderBy('chunk_index')->cursor() as $row) {
                if ((int) $row->chunk_index !== $nextIndex++) {
                    throw ServiceUnavailableHttpException(null, 'The preserved attendance backup is incomplete.');
                }
                try {
                    $chunk = Crypt::decryptString((string) $row->encrypted_payload);
                } catch (Throwable) {
                    throw ServiceUnavailableHttpException(null, 'The preserved attendance backup failed its integrity check.');
                }
                if (strlen($chunk) !== (int) $row->plaintext_bytes || fwrite($output, $chunk) !== strlen($chunk)) {
                    throw ServiceUnavailableHttpException(null, 'The preserved attendance backup failed its integrity check.');
                }
                hash_update($hash, $chunk);
                $bytes += strlen($chunk);
            }
            fclose($output);
            if ($bytes !== (int) $import->source_size_bytes || ! hash_equals((string) $import->source_sha256, hash_final($hash))) {
                throw ServiceUnavailableHttpException(null, 'The preserved attendance backup failed its integrity check.');
            }

            return $path;
        } catch (Throwable $exception) {
            if (is_resource($output)) {
                fclose($output);
            }
            @unlink($path);
            throw $exception;
        }
    }

    private function releaseHistoricalImportAfterFailure(int $importId, string $token, string $safeCode): void
    {
        DB::table('biometric_historical_imports')->where('id', $importId)->where('processing_token', $token)
            ->where('status', 'processing')->update([
                'status' => 'failed', 'processing_token' => null, 'processing_lease_until' => null,
                'last_error_code' => $safeCode, 'updated_at' => now('UTC'),
            ]);
    }

    private function safeHistoricalFailureCode(Throwable $exception): string
    {
        if ($exception instanceof QueryException) {
            return 'database_operation_failed';
        }
        if ($exception instanceof AuthorizationException) {
            return 'authorization_revoked';
        }

        return 'processing_failed';
    }

    /** @return array{batch_id: int, preview_key: string, expires_at: string, rows_seen: int, rows_valid: int, rows_invalid: int, preview_rows: list<array{row_number: int, timestamp: ?string, timezone: ?string, event_type: ?string, employee_identifier_present: bool, error_code: ?string}>, preview_truncated: bool, row_errors: list<array{row_number: int, error_code: string}>, row_errors_truncated: bool} */
    public function preview(User $actor, int $deviceId, UploadedFile $file): array
    {
        $device = $this->authorizedDevice($actor, $deviceId);
        $this->scanUploadedBackup($file);
        $records = $this->normalizeRows($this->parser->parse($file));
        $errors = [];
        $previewRows = [];

        foreach ($records as $offset => $record) {
            $errorCode = $this->rowError($record, $device);
            $rowNumber = (int) ($record['__file_row_number'] ?? $offset + 2);
            $previewRows[] = [
                'row_number' => $rowNumber,
                'timestamp' => is_string($record['timestamp'] ?? null) ? $record['timestamp'] : null,
                'timezone' => is_string($record['timezone'] ?? null) ? $record['timezone'] : $device->source_timezone,
                'event_type' => is_string($record['event_type'] ?? null) ? $record['event_type'] : null,
                'employee_identifier_present' => is_string($record['employee_identifier'] ?? null) && $record['employee_identifier'] !== '',
                'error_code' => $errorCode,
            ];
            if ($errorCode !== null) {
                $errors[] = [
                    'row_number' => $rowNumber,
                    'error_code' => $errorCode,
                ];
            }
        }

        $previewKey = bin2hex(random_bytes(32));
        $batch = $this->ingestion->queueManualPreview($actor, $deviceId, $previewKey, $records);
        $expiresAt = $batch->created_at->addMinutes(self::PREVIEW_TTL_MINUTES);

        return [
            'batch_id' => (int) $batch->getKey(),
            'preview_key' => $previewKey,
            'expires_at' => $expiresAt->toISOString(),
            'rows_seen' => count($records),
            'rows_valid' => count($records) - count($errors),
            'rows_invalid' => count($errors),
            'preview_rows' => array_slice($previewRows, 0, 20),
            'preview_truncated' => count($previewRows) > 20,
            'row_errors' => array_slice($errors, 0, 100),
            'row_errors_truncated' => count($errors) > 100,
        ];
    }

    public function confirm(User $actor, int $deviceId, string $previewKey, UploadedFile $file): BiometricIngestionBatch
    {
        if (preg_match('/\A[a-f0-9]{64}\z/', $previewKey) !== 1) {
            throw ValidationException::withMessages(['preview_key' => 'A valid import preview is required.']);
        }

        $this->authorizedDevice($actor, $deviceId);
        $this->scanUploadedBackup($file);
        $records = $this->normalizeRows($this->parser->parse($file));

        return $this->ingestion->confirmManualPreview($actor, $deviceId, $previewKey, $records);
    }

    private function scanUploadedBackup(UploadedFile $file, bool $historical = false): void
    {
        $path = $file->getRealPath();
        if (! $file->isValid() || ! is_string($path) || $path === '') {
            throw ValidationException::withMessages(['file' => 'The attendance file is invalid.']);
        }

        if ($historical) {
            $this->scanHistoricalBackup($path);

            return;
        }

        $this->scanner->assertClean($path);
    }

    private function scanHistoricalBackup(string $path): void
    {
        $maxFileBytes = max(1, min((int) config('biometric-historical-import.max_file_bytes', 6 * 1024 * 1024), 6 * 1024 * 1024));
        $size = is_file($path) ? filesize($path) : false;
        if (! is_int($size) || $size < 1 || $size > $maxFileBytes) {
            throw ValidationException::withMessages(['file' => 'The attendance backup is invalid or exceeds the configured size limit.']);
        }

        if (config('employee-documents.skip_scanner', false)) {
            throw new ServiceUnavailableHttpException(null, 'Secure document scanning is required for attendance imports.');
        }

        $this->scanner->assertClean($path);
    }

    private function authorizedDevice(User $actor, int $deviceId): BiometricDevice
    {
        $device = BiometricDevice::query()->whereKey($deviceId)->firstOrFail();
        $currentActor = $this->authorization->activeActor($actor);
        $this->authorization->assertDeviceScope($currentActor, 'attendance.import', $device);

        return $device;
    }

    /** @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function normalizeRows(array $rows): array
    {
        foreach ($rows as &$row) {
            foreach (['timezone', 'event_type', 'source_record_id'] as $optionalField) {
                if (isset($row[$optionalField]) && is_string($row[$optionalField]) && trim($row[$optionalField]) === '') {
                    $row[$optionalField] = null;
                }
            }
        }
        unset($row);

        return $rows;
    }

    /** @param array<string, mixed> $record */
    private function rowError(array $record, BiometricDevice $device): ?string
    {
        if (isset($record['__file_error'])) {
            return is_string($record['__file_error']) ? $record['__file_error'] : 'invalid_file_row';
        }

        $identifier = $record['employee_identifier'] ?? null;
        if (! is_string($identifier) || $identifier === '' || strlen($identifier) > 128
            || trim($identifier) !== $identifier || preg_match('/\A[ -~]+\z/', $identifier) !== 1) {
            return 'invalid_employee_identifier';
        }

        $timestamp = $record['timestamp'] ?? null;
        if (! is_string($timestamp) || $timestamp === '' || strlen($timestamp) > 64
            || preg_match('/\A[ -~]+\z/', $timestamp) !== 1) {
            return 'invalid_timestamp_value';
        }

        $timezone = $record['timezone'] ?? $device->source_timezone;
        if (! is_string($timezone) || ! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            return 'invalid_timezone_value';
        }

        $sourceId = $record['source_record_id'] ?? null;
        if ($sourceId !== null && (! is_string($sourceId) || $sourceId === '' || strlen($sourceId) > 191
            || trim($sourceId) !== $sourceId || preg_match('/\A[ -~]+\z/', $sourceId) !== 1)) {
            return 'invalid_source_record_identifier';
        }

        $eventType = $record['event_type'] ?? null;
        if ($eventType !== null && (! is_string($eventType) || $eventType === '' || strlen($eventType) > 32
            || trim($eventType) !== $eventType || preg_match('/\A[ -~]+\z/', $eventType) !== 1)) {
            return 'invalid_event_type';
        }

        try {
            $this->timestamps->normalize($timestamp, $timezone);
        } catch (InvalidArgumentException) {
            return 'invalid_source_timestamp';
        }

        return null;
    }
}
