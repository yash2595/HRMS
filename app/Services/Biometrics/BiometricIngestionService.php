<?php

namespace App\Services\Biometrics;

use App\Models\BiometricAttendancePunch;
use App\Models\BiometricDevice;
use App\Models\BiometricDeviceEmployeeMapping;
use App\Models\BiometricHistoricalImport;
use App\Models\BiometricIngestionBatch;
use App\Models\BiometricIngestionRecord;
use App\Models\Office;
use App\Models\User;
use App\Services\Employees\EmployeeOfficeAssignmentResolver;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class BiometricIngestionService
{
    private const MAX_RECORDS_PER_BATCH = 500;

    private const MAX_RETRIES = 5;

    private const FILE_ROW_ERRORS = [
        'unexpected_column_count',
        'invalid_text_encoding',
        'formula_cell_not_supported',
        'invalid_cell_reference',
        'text_only_cells_required',
    ];

    public function __construct(
        private readonly BiometricAuthorizationService $authorization,
        private readonly BiometricTimestampNormalizer $timestamps,
        private readonly EmployeeOfficeAssignmentResolver $officeAssignments,
        private readonly BiometricAttendanceSessionSyncService $attendanceSync,
    ) {}

    public function ingestManualBatch(User $actor, int $deviceId, string $idempotencyKey, array $records): BiometricIngestionBatch
    {
        return $this->ingest('manual_import', $deviceId, $idempotencyKey, $records, $actor, null, null);
    }

    /** @param list<array<string, mixed>> $records Parsed rows from the guarded attendance file parser. */
    public function confirmManualPreview(User $actor, int $deviceId, string $idempotencyKey, array $records): BiometricIngestionBatch
    {
        return $this->ingest('manual_import', $deviceId, $idempotencyKey, $records, $actor, null, null, true, true);
    }

    /** @param list<array<string, mixed>> $records */
    public function ingestHistoricalImportBatch(
        User $actor,
        int $deviceId,
        int $historicalImportId,
        string $processingToken,
        int $startingOffset,
        int $nextSourceRow,
        array $records,
    ): BiometricIngestionBatch {
        $first = (int) ($records[0]['__file_row_number'] ?? 2);
        $last = (int) ($records[array_key_last($records)]['__file_row_number'] ?? ($first + count($records) - 1));
        $idempotencyKey = hash('sha256', implode(':', ['historical-import', $historicalImportId, $startingOffset, $first, $last]));

        return $this->ingest(
            'manual_import', $deviceId, $idempotencyKey, $records, $actor, null, null,
            true, false, $historicalImportId, $processingToken, $startingOffset, $nextSourceRow,
        );
    }

    public function queueManualPreview(User $actor, int $deviceId, string $idempotencyKey, array $records): BiometricIngestionBatch
    {
        Validator::make(['idempotency_key' => $idempotencyKey], [
            'idempotency_key' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/'],
        ])->validate();
        if (! array_is_list($records) || count($records) > self::MAX_RECORDS_PER_BATCH) {
            throw ValidationException::withMessages(['records' => 'A batch must be a list of no more than 500 records.']);
        }

        $requestFingerprint = $this->requestFingerprint('manual_import', $records, null, null);

        return DB::transaction(function () use ($actor, $deviceId, $idempotencyKey, $records, $requestFingerprint): BiometricIngestionBatch {
            $device = BiometricDevice::query()->whereKey($deviceId)->lockForUpdate()->firstOrFail();
            $this->assertDeviceReady($device);
            $currentActor = $this->authorization->activeActor($actor);
            $this->authorization->assertDeviceScope($currentActor, 'attendance.import', $device);
            if (BiometricIngestionBatch::query()->where('device_id', $device->id)->where('idempotency_key', $idempotencyKey)->exists()) {
                throw ValidationException::withMessages(['preview_key' => 'The import preview key is already in use.']);
            }

            try {
                return BiometricIngestionBatch::query()->create([
                    'device_id' => $device->id,
                    'issued_by_user_id' => $currentActor->id,
                    'source' => 'manual_import',
                    'idempotency_key' => $idempotencyKey,
                    'request_fingerprint' => $requestFingerprint,
                    'status' => 'queued',
                    'records_seen' => count($records),
                ]);
            } catch (QueryException $exception) {
                if ($exception->getCode() !== '23000') {
                    throw $exception;
                }

                throw ValidationException::withMessages(['preview_key' => 'The import preview key is already in use.']);
            }
        }, 3);
    }

    public function batches(User $actor, int $deviceId, int $perPage = 20): LengthAwarePaginator
    {
        $device = BiometricDevice::query()->whereKey($deviceId)->firstOrFail();
        $currentActor = $this->authorization->activeActor($actor);
        $this->authorization->assertDeviceScope($currentActor, 'attendance.import', $device);

        return BiometricIngestionBatch::query()->where('device_id', $device->id)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(max(1, min($perPage, 100)));
    }

    public function batch(User $actor, int $batchId): BiometricIngestionBatch
    {
        $batch = BiometricIngestionBatch::query()->with(['records' => fn (Builder $records) => $records->orderBy('row_number')])
            ->whereKey($batchId)->firstOrFail();
        $device = BiometricDevice::query()->whereKey($batch->device_id)->firstOrFail();
        $currentActor = $this->authorization->activeActor($actor);
        $this->authorization->assertDeviceScope($currentActor, 'attendance.import', $device);

        return $batch;
    }

    /** Process an agent batch; HTTP callers must pass through biometric device authentication middleware. */
    public function ingestAutomaticBatch(int $deviceId, string $idempotencyKey, array $records, ?string $checkpointBefore = null, ?string $checkpointAfter = null): BiometricIngestionBatch
    {
        Validator::make([
            'checkpoint_before' => $checkpointBefore,
            'checkpoint_after' => $checkpointAfter,
        ], [
            'checkpoint_before' => ['nullable', 'string', 'max:512', 'regex:/\A[ -~]+\z/'],
            'checkpoint_after' => ['nullable', 'string', 'max:512', 'regex:/\A[ -~]+\z/'],
        ])->validate();

        return $this->ingest('automatic_sync', $deviceId, $idempotencyKey, $records, null, $checkpointBefore, $checkpointAfter);
    }

    private function ingest(string $source, int $deviceId, string $idempotencyKey, array $records, ?User $actor, ?string $checkpointBefore, ?string $checkpointAfter, bool $parsedUpload = false, bool $requireQueuedPreview = false, ?int $historicalImportId = null, ?string $processingToken = null, ?int $startingOffset = null, ?int $nextSourceRow = null): BiometricIngestionBatch
    {
        Validator::make(['idempotency_key' => $idempotencyKey], [
            'idempotency_key' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/'],
        ])->validate();

        if (! array_is_list($records) || count($records) > self::MAX_RECORDS_PER_BATCH) {
            throw ValidationException::withMessages(['records' => 'A batch must be a list of no more than 500 records.']);
        }

        $requestFingerprint = $this->requestFingerprint($source, $records, $checkpointBefore, $checkpointAfter);
        [$batchId, $shouldProcess] = $this->beginBatch(
            $source,
            $deviceId,
            $idempotencyKey,
            $requestFingerprint,
            count($records),
            $actor,
            $checkpointBefore,
            $checkpointAfter,
            $requireQueuedPreview,
            $historicalImportId,
        );

        if (! $shouldProcess) {
            return BiometricIngestionBatch::query()->findOrFail($batchId);
        }

        $this->attendanceSync->resetIngestionMemoization();

        try {
            DB::transaction(function () use ($batchId, $deviceId, $source, $records, $actor, $parsedUpload, $historicalImportId, $processingToken, $startingOffset, $nextSourceRow): void {
                $device = BiometricDevice::query()->whereKey($deviceId)->lockForUpdate()->firstOrFail();
                $batch = BiometricIngestionBatch::query()->whereKey($batchId)->lockForUpdate()->firstOrFail();

                if ($batch->status !== 'processing') {
                    return;
                }
                if ($device->status !== 'active' || $device->archived_at !== null || ! $this->officeIsActive($device->office_id)) {
                    throw new AuthorizationException('The biometric device is unavailable.');
                }

                $currentActor = null;
                if ($source === 'manual_import') {
                    $currentActor = $this->authorization->activeActor($actor);
                    $this->authorization->assertDeviceScope($currentActor, 'attendance.import', $device);
                }

                $historicalImport = null;
                if ($historicalImportId !== null) {
                    $historicalImport = BiometricHistoricalImport::query()->whereKey($historicalImportId)->lockForUpdate()->firstOrFail();
                    if ($historicalImport->status !== 'processing'
                        || ! is_string($processingToken)
                        || ! hash_equals((string) $historicalImport->processing_token, $processingToken)
                        || (int) $historicalImport->records_processed !== $startingOffset) {
                        throw new \RuntimeException('Historical import lease or checkpoint is no longer current.');
                    }
                }

                $counts = [
                    'accepted' => 0,
                    'unmapped' => 0,
                    'duplicate' => 0,
                    'ambiguous_duplicate' => 0,
                    'rejected' => 0,
                ];
                $mappingCache = [];
                $officeAssignmentCache = [];
                $pendingPunches = [];
                $pendingRecords = [];
                $duplicateLookup = $historicalImportId !== null
                    ? $this->preloadHistoricalDuplicateLookups($device, $records)
                    : null;

                foreach ($records as $offset => $input) {
                    $this->processRecord(
                        $batch,
                        $device,
                        $input,
                        $offset + 1,
                        $currentActor,
                        $counts,
                        $parsedUpload,
                        $mappingCache,
                        $officeAssignmentCache,
                        $historicalImportId !== null,
                        $duplicateLookup,
                        $pendingPunches,
                        $pendingRecords,
                    );
                }

                $recordIdByRowNumber = [];
                if ($historicalImportId !== null) {
                    $recordIdByRowNumber = $this->persistHistoricalRecords($batch, $pendingRecords);
                    $this->persistHistoricalPunches($pendingPunches, $recordIdByRowNumber);
                }

                $now = CarbonImmutable::now('UTC');
                $batch->records_seen = count($records);
                $batch->records_accepted = $counts['accepted'];
                $batch->records_unmapped = $counts['unmapped'];
                $batch->records_duplicate = $counts['duplicate'];
                $batch->records_ambiguous = $counts['ambiguous_duplicate'];
                $batch->records_rejected = $counts['rejected'];
                $batch->status = $counts['rejected'] > 0 ? 'completed_with_errors' : 'completed';
                $batch->last_error_code = $counts['rejected'] > 0 ? 'records_rejected' : null;
                $batch->completed_at = $now;
                $batch->retry_after = null;
                $batch->save();

                if ($historicalImport !== null) {
                    $historicalImport->records_processed = (int) $startingOffset + count($records);
                    $historicalImport->records_accepted += $counts['accepted'];
                    $historicalImport->records_duplicate += $counts['duplicate'];
                    $historicalImport->records_unmapped += $counts['unmapped'];
                    $historicalImport->records_ambiguous += $counts['ambiguous_duplicate'];
                    $historicalImport->records_rejected += $counts['rejected'];
                    $historicalImport->next_source_row = $nextSourceRow;
                    $historicalImport->processing_lease_until = $now->addSeconds((int) config('biometric-historical-import.processing_lease_seconds', 900));
                    if ($historicalImport->records_processed >= $historicalImport->total_records) {
                        $hasIssues = $historicalImport->records_rejected > 0
                            || $historicalImport->records_unmapped > 0
                            || $historicalImport->records_ambiguous > 0;
                        $historicalImport->status = $hasIssues ? 'completed_with_errors' : 'completed';
                        $historicalImport->completed_at = $now;
                        $historicalImport->processing_token = null;
                        $historicalImport->processing_lease_until = null;
                    }
                    $historicalImport->save();
                }

                if ($source === 'automatic_sync') {
                    $device->last_seen_at = $now;
                    $device->last_synced_at = $now;
                    $device->save();
                }
            }, 3);
        } catch (Throwable $exception) {
            $this->markBatchFailed($batchId, $this->safeFailureCode($exception));

            if ($exception instanceof AuthorizationException) {
                throw $exception;
            }
            if (app()->environment('testing')) {
                throw $exception;
            }

            return BiometricIngestionBatch::query()->findOrFail($batchId);
        }

        return BiometricIngestionBatch::query()->findOrFail($batchId);
    }

    private function beginBatch(
        string $source,
        int $deviceId,
        string $idempotencyKey,
        string $requestFingerprint,
        int $recordCount,
        ?User $actor,
        ?string $checkpointBefore,
        ?string $checkpointAfter,
        bool $requireQueuedPreview,
        ?int $historicalImportId = null,
    ): array {
        return DB::transaction(function () use ($source, $deviceId, $idempotencyKey, $requestFingerprint, $recordCount, $actor, $checkpointBefore, $checkpointAfter, $requireQueuedPreview, $historicalImportId): array {
            $device = BiometricDevice::query()->whereKey($deviceId)->lockForUpdate()->firstOrFail();
            $this->assertDeviceReady($device);

            $currentActor = null;
            if ($source === 'manual_import') {
                $currentActor = $this->authorization->activeActor($actor);
                $this->authorization->assertDeviceScope($currentActor, 'attendance.import', $device);
            }

            $batch = BiometricIngestionBatch::query()
                ->where('device_id', $device->id)
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($batch !== null) {
                if ($batch->source !== $source || (int) ($batch->historical_import_id ?? 0) !== (int) ($historicalImportId ?? 0)
                    || ! hash_equals($batch->request_fingerprint, $requestFingerprint)) {
                    throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key was already used for a different request.']);
                }
                if ($source === 'manual_import' && (int) $batch->issued_by_user_id !== (int) $currentActor->id) {
                    throw new AuthorizationException('The batch is outside the acting account scope.');
                }
                if ($requireQueuedPreview && $batch->status === 'queued' && $batch->source !== 'manual_import') {
                    throw ValidationException::withMessages(['preview_key' => 'A valid import preview is required before confirmation.']);
                }
                if ($batch->status === 'queued' && $batch->source === 'manual_import'
                    && $batch->created_at->lessThan(CarbonImmutable::now('UTC')->subMinutes(20))) {
                    $expiredAt = CarbonImmutable::now('UTC');
                    $batch->status = 'cancelled';
                    $batch->started_at = $expiredAt;
                    $batch->completed_at = $expiredAt;
                    $batch->last_error_code = 'preview_expired';
                    $batch->save();

                    return [$batch->id, false];
                }
                if (in_array($batch->status, ['completed', 'completed_with_errors', 'processing', 'cancelled'], true)) {
                    return [$batch->id, false];
                }
                if ($batch->status === 'failed') {
                    if ($batch->retry_count >= self::MAX_RETRIES || ($batch->retry_after !== null && $batch->retry_after->isFuture())) {
                        return [$batch->id, false];
                    }

                    $batch->status = 'processing';
                    $batch->started_at = CarbonImmutable::now('UTC');
                    $batch->completed_at = null;
                    $batch->retry_after = null;
                    $batch->last_error_code = null;
                    $batch->save();

                    return [$batch->id, true];
                }

                $batch->status = 'processing';
                $batch->started_at = CarbonImmutable::now('UTC');
                $batch->save();

                return [$batch->id, true];
            }

            if ($requireQueuedPreview) {
                throw ValidationException::withMessages(['preview_key' => 'A valid import preview is required before confirmation.']);
            }

            try {
                $batch = BiometricIngestionBatch::query()->create([
                    'device_id' => $device->id,
                    'issued_by_user_id' => $currentActor?->id,
                    'historical_import_id' => $historicalImportId,
                    'source' => $source,
                    'idempotency_key' => $idempotencyKey,
                    'request_fingerprint' => $requestFingerprint,
                    'status' => 'processing',
                    'records_seen' => $recordCount,
                    'checkpoint_before' => $checkpointBefore,
                    'checkpoint_after' => $checkpointAfter,
                    'started_at' => CarbonImmutable::now('UTC'),
                ]);
            } catch (QueryException $exception) {
                if ($exception->getCode() !== '23000') {
                    throw $exception;
                }

                throw ValidationException::withMessages(['idempotency_key' => 'A batch with this key is already being processed.']);
            }

            return [$batch->id, true];
        }, 3);
    }

    /** @param list<array<string, mixed>> $records
     * @return array{source_ids: array<string, array{event_fingerprint: ?string, ingestion_record_id: ?int, record_row_number: ?int, punch_id: ?int, punch_row_number: ?int}|null>, fingerprints: array<string, array{ingestion_record_id: ?int, record_row_number: ?int, punch_id: ?int, punch_row_number: ?int}|null>}
     */
    private function preloadHistoricalDuplicateLookups(BiometricDevice $device, array $records): array
    {
        $sourceIds = [];
        $fingerprints = [];

        foreach ($records as $input) {
            if (! is_array($input)) {
                continue;
            }
            unset($input['__file_row_number'], $input['__file_error']);
            $data = $this->validatedEventFields($input, $device);
            if ($data['error'] !== null) {
                continue;
            }
            if ($data['source_record_id'] !== null) {
                $sourceIds[$data['source_record_id']] = true;

                continue;
            }

            try {
                $this->timestamps->normalize($data['original_timestamp'], $data['source_timezone']);
                $fingerprints[hash('sha256', implode("\0", [
                    $data['external_employee_identifier'],
                    $data['original_timestamp'],
                    $data['source_timezone'],
                    $data['source_event_type'] ?? '',
                ]))] = true;
            } catch (\InvalidArgumentException) {
                // The regular validation path records invalid timestamps per row.
            }
        }

        $sourceLookup = array_fill_keys(array_keys($sourceIds), null);
        if ($sourceIds !== []) {
            $existingSourceRecords = BiometricAttendancePunch::query()
                ->join('biometric_ingestion_records', 'biometric_ingestion_records.id', '=', 'biometric_attendance_punches.ingestion_record_id')
                ->where('biometric_attendance_punches.device_id', $device->id)
                ->whereIn('biometric_attendance_punches.source_record_id', array_keys($sourceIds))
                ->lockForUpdate()
                ->select([
                    'biometric_attendance_punches.source_record_id',
                    'biometric_attendance_punches.id as punch_id',
                    'biometric_attendance_punches.ingestion_record_id',
                    'biometric_ingestion_records.event_fingerprint',
                ])->get();

            foreach ($existingSourceRecords as $existing) {
                $sourceLookup[$existing->source_record_id] ??= [
                    'event_fingerprint' => $existing->event_fingerprint,
                    'ingestion_record_id' => (int) $existing->ingestion_record_id,
                    'record_row_number' => null,
                    'punch_id' => (int) $existing->punch_id,
                    'punch_row_number' => null,
                ];
            }
        }

        $fingerprintLookup = array_fill_keys(array_keys($fingerprints), null);
        if ($fingerprints !== []) {
            $existingFingerprints = BiometricAttendancePunch::query()
                ->join('biometric_ingestion_records', 'biometric_ingestion_records.id', '=', 'biometric_attendance_punches.ingestion_record_id')
                ->where('biometric_attendance_punches.device_id', $device->id)
                ->whereNull('biometric_attendance_punches.source_record_id')
                ->whereIn('biometric_ingestion_records.event_fingerprint', array_keys($fingerprints))
                ->orderBy('biometric_attendance_punches.id')
                ->lockForUpdate()
                ->select([
                    'biometric_ingestion_records.event_fingerprint',
                    'biometric_attendance_punches.id as punch_id',
                    'biometric_attendance_punches.ingestion_record_id',
                ])->get();

            foreach ($existingFingerprints as $existing) {
                $fingerprintLookup[$existing->event_fingerprint] ??= [
                    'ingestion_record_id' => (int) $existing->ingestion_record_id,
                    'punch_id' => (int) $existing->punch_id,
                    'punch_row_number' => null,
                ];
            }
        }

        return ['source_ids' => $sourceLookup, 'fingerprints' => $fingerprintLookup];
    }

    private function processRecord(
        BiometricIngestionBatch $batch,
        BiometricDevice $device,
        mixed $input,
        int $rowNumber,
        ?User $actor,
        array &$counts,
        bool $parsedUpload,
        array &$mappingCache,
        array &$officeAssignmentCache,
        bool $historical = false,
        ?array &$duplicateLookup = null,
        array &$pendingPunches = [],
        array &$pendingRecords = [],
    ): void {
        $fileError = null;
        if ($parsedUpload && is_array($input)) {
            $sourceRow = filter_var($input['__file_row_number'] ?? null, FILTER_VALIDATE_INT);
            if ($sourceRow !== false && $sourceRow !== null && $sourceRow >= 2 && $sourceRow <= 1_048_576) {
                $rowNumber = $sourceRow;
            }
            $candidateError = $input['__file_error'] ?? null;
            if (is_string($candidateError) && in_array($candidateError, self::FILE_ROW_ERRORS, true)) {
                $fileError = $candidateError;
            }
            unset($input['__file_row_number'], $input['__file_error']);
        }
        $data = $fileError === null
            ? $this->validatedEventFields($input, $device)
            : [
                'source_record_id' => null,
                'external_employee_identifier' => null,
                'original_timestamp' => null,
                'source_timezone' => null,
                'source_event_type' => null,
                'error' => $fileError,
            ];
        $result = 'rejected';
        $safeError = $data['error'];
        $occurredAt = null;
        $employee = null;
        $mapping = null;
        $duplicateOfRecordId = null;
        $duplicateOfRecordRowNumber = null;
        $possibleDuplicatePunch = null;
        $possibleDuplicatePunchId = null;
        $possibleDuplicatePunchRowNumber = null;
        $fingerprint = null;

        if ($safeError === null) {
            try {
                $occurredAt = CarbonImmutable::instance($this->timestamps->normalize($data['original_timestamp'], $data['source_timezone']));
                $fingerprint = hash('sha256', implode("\0", [
                    $data['external_employee_identifier'],
                    $data['original_timestamp'],
                    $data['source_timezone'],
                    $data['source_event_type'] ?? '',
                ]));
            } catch (\InvalidArgumentException $exception) {
                $safeError = 'invalid_source_timestamp';
            }
        }

        if ($safeError === null && $data['source_record_id'] !== null) {
            $existingIdentity = null;
            if ($historical && is_array($duplicateLookup) && array_key_exists($data['source_record_id'], $duplicateLookup['source_ids'])) {
                $existingIdentity = $duplicateLookup['source_ids'][$data['source_record_id']];
            } else {
                $existing = BiometricAttendancePunch::query()->with('ingestionRecord')
                    ->where('device_id', $device->id)->where('source_record_id', $data['source_record_id'])
                    ->lockForUpdate()->first();
                if ($existing !== null) {
                    $existingIdentity = [
                        'event_fingerprint' => $existing->ingestionRecord?->event_fingerprint,
                        'ingestion_record_id' => $existing->ingestion_record_id,
                        'punch_id' => $existing->id,
                    ];
                }
            }

            if ($existingIdentity !== null) {
                if (hash_equals((string) $existingIdentity['event_fingerprint'], (string) $fingerprint)) {
                    $result = 'duplicate';
                    $duplicateOfRecordId = $existingIdentity['ingestion_record_id'];
                    $duplicateOfRecordRowNumber = $existingIdentity['record_row_number'] ?? null;
                } else {
                    $safeError = 'source_identifier_conflict';
                }
            }
        }

        if ($safeError === null && $result !== 'duplicate') {
            [$employee, $mapping, $mappingError] = $this->resolveMapping(
                $device,
                $data['external_employee_identifier'],
                $data['source_timezone'],
                $occurredAt,
                $mappingCache,
                $officeAssignmentCache,
            );
            if ($mappingError !== null) {
                $safeError = $mappingError;
            } elseif ($employee === null || $mapping === null) {
                $result = 'unmapped';
            } elseif ($actor !== null) {
                try {
                    $this->authorization->assertEmployeeScope($actor, 'attendance.import', $device, $employee, $occurredAt);
                    $result = 'accepted';
                } catch (AuthorizationException) {
                    $employee = null;
                    $mapping = null;
                    $safeError = 'outside_authorized_scope';
                }
            } else {
                $result = 'accepted';
            }

            if ($safeError === null && $data['source_record_id'] === null) {
                $possibleDuplicateIdentity = null;
                if ($historical && is_array($duplicateLookup) && array_key_exists($fingerprint, $duplicateLookup['fingerprints'])) {
                    $possibleDuplicateIdentity = $duplicateLookup['fingerprints'][$fingerprint];
                } else {
                    $possibleDuplicatePunch = BiometricAttendancePunch::query()
                        ->join('biometric_ingestion_records', 'biometric_ingestion_records.id', '=', 'biometric_attendance_punches.ingestion_record_id')
                        ->where('biometric_attendance_punches.device_id', $device->id)
                        ->whereNull('biometric_attendance_punches.source_record_id')
                        ->where('biometric_ingestion_records.event_fingerprint', $fingerprint)
                        ->orderBy('biometric_attendance_punches.id')
                        ->lockForUpdate()
                        ->select('biometric_attendance_punches.id', 'biometric_attendance_punches.ingestion_record_id')
                        ->first();
                    if ($possibleDuplicatePunch !== null) {
                        $possibleDuplicateIdentity = [
                            'punch_id' => $possibleDuplicatePunch->id,
                            'ingestion_record_id' => $possibleDuplicatePunch->ingestion_record_id,
                        ];
                    }
                }

                if ($possibleDuplicateIdentity !== null) {
                    $result = 'ambiguous_duplicate';
                    $duplicateOfRecordId = $possibleDuplicateIdentity['ingestion_record_id'];
                    $duplicateOfRecordRowNumber = $possibleDuplicateIdentity['record_row_number'] ?? null;
                    $possibleDuplicatePunchId = $possibleDuplicateIdentity['punch_id'];
                    $possibleDuplicatePunchRowNumber = $possibleDuplicateIdentity['punch_row_number'] ?? null;
                }
            }
        }

        if ($safeError !== null) {
            $result = 'rejected';
            $employee = null;
            $mapping = null;
        }

        $recordData = [
            'batch_id' => $batch->id,
            'device_id' => $device->id,
            'row_number' => $rowNumber,
            'source_record_id' => $data['source_record_id'],
            'external_employee_identifier' => $data['external_employee_identifier'],
            'original_timestamp' => $data['original_timestamp'],
            'source_timezone' => $data['source_timezone'],
            'occurred_at_utc' => $occurredAt?->format('Y-m-d H:i:s.u'),
            'source_event_type' => $data['source_event_type'],
            'event_fingerprint' => $fingerprint,
            'employee_id' => $employee?->id,
            'mapping_id' => $mapping?->id,
            'result' => $result,
            'duplicate_of_record_id' => $duplicateOfRecordId,
            'safe_error_code' => $safeError,
            'created_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
        ];
        if ($historical) {
            $recordData['_source_row_number'] = $rowNumber;
            $recordData['_duplicate_of_row_number'] = $duplicateOfRecordRowNumber;
            $pendingRecords[] = $recordData;
            $recordId = null;
        } else {
            $record = BiometricIngestionRecord::query()->create($recordData);
            $recordId = $record->id;
        }

        if (in_array($result, ['accepted', 'unmapped', 'ambiguous_duplicate'], true)) {
            $punchData = [
                'ingestion_record_id' => $recordId,
                'device_id' => $device->id,
                'employee_id' => $employee?->id,
                'mapping_id' => $mapping?->id,
                'source_record_id' => $data['source_record_id'],
                'occurred_at_utc' => $occurredAt?->format('Y-m-d H:i:s.u'),
                'classification' => $result,
                'possible_duplicate_of_punch_id' => $possibleDuplicatePunchId ?? $possibleDuplicatePunch?->id,
                'created_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
            ];
            if ($historical) {
                $punchData['_source_row_number'] = $rowNumber;
                $punchData['_possible_duplicate_of_row_number'] = $possibleDuplicatePunchRowNumber;
                $pendingPunches[] = $punchData;
                $punch = null;
            } else {
                $punch = BiometricAttendancePunch::query()->forceCreate($punchData);
            }

            if ($historical && is_array($duplicateLookup) && $fingerprint !== null) {
                $identity = [
                    'event_fingerprint' => $fingerprint,
                    'ingestion_record_id' => $recordId,
                    'record_row_number' => $historical ? $rowNumber : null,
                    'punch_id' => $punch?->id,
                    'punch_row_number' => $rowNumber,
                ];
                if ($data['source_record_id'] !== null) {
                    $duplicateLookup['source_ids'][$data['source_record_id']] = $identity;
                } else {
                    $duplicateLookup['fingerprints'][$fingerprint] ??= $identity;
                }
            }

            if (! $historical && $result === 'accepted' && $employee !== null && $occurredAt !== null) {
                $this->attendanceSync->syncAcceptedPunch(
                    $punch,
                    $device,
                    $employee,
                    $occurredAt,
                    $data['source_event_type'],
                );
            } elseif (! $historical && $result === 'ambiguous_duplicate' && $employee !== null && $occurredAt !== null) {
                $this->attendanceSync->refreshAfterSourceChange($employee, $occurredAt);
            }
        }

        $counts[$result]++;
    }

    /** @param list<array<string, mixed>> $pendingRecords
     * @return array<int, int> source row number to inserted record ID
     */
    private function persistHistoricalRecords(BiometricIngestionBatch $batch, array $pendingRecords): array
    {
        if ($pendingRecords === []) {
            return [];
        }

        $recordRows = [];
        $recordRowNumbers = [];
        foreach ($pendingRecords as $record) {
            $rowNumber = (int) $record['_source_row_number'];
            $duplicateRowNumber = $record['_duplicate_of_row_number'];
            unset($record['_source_row_number'], $record['_duplicate_of_row_number']);
            $recordRows[] = $record;
            $recordRowNumbers[$rowNumber] = $duplicateRowNumber === null ? null : (int) $duplicateRowNumber;
        }

        DB::table('biometric_ingestion_records')->insert($recordRows);
        $recordIdByRowNumber = DB::table('biometric_ingestion_records')
            ->where('batch_id', $batch->id)
            ->whereIn('row_number', array_keys($recordRowNumbers))
            ->pluck('id', 'row_number')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if (count($recordIdByRowNumber) !== count($recordRows)) {
            throw new \RuntimeException('A historical source row was not durably recorded.');
        }

        $duplicateReferences = [];
        foreach ($recordRowNumbers as $rowNumber => $duplicateRowNumber) {
            if ($duplicateRowNumber === null) {
                continue;
            }
            $recordId = $recordIdByRowNumber[$rowNumber] ?? null;
            $duplicateId = $recordIdByRowNumber[$duplicateRowNumber] ?? null;
            if ($recordId === null || $duplicateId === null) {
                throw new \RuntimeException('A historical duplicate could not be linked to its preserved source row.');
            }
            $duplicateReferences[] = ['id' => $recordId, 'duplicate_of_record_id' => $duplicateId];
        }
        if ($duplicateReferences !== []) {
            $cases = [];
            $bindings = [];
            $recordIds = [];
            foreach ($duplicateReferences as $reference) {
                $cases[] = 'WHEN ? THEN ?';
                $bindings[] = $reference['id'];
                $bindings[] = $reference['duplicate_of_record_id'];
                $recordIds[] = $reference['id'];
            }
            $idPlaceholders = implode(', ', array_fill(0, count($recordIds), '?'));
            $bindings = [...$bindings, ...$recordIds];
            DB::update(
                'UPDATE biometric_ingestion_records SET duplicate_of_record_id = CASE id '.implode(' ', $cases).' ELSE duplicate_of_record_id END WHERE id IN ('.$idPlaceholders.')',
                $bindings,
            );
        }

        return $recordIdByRowNumber;
    }

    /** @param list<array<string, mixed>> $pendingPunches
     * @param  array<int, int>  $recordIdByRowNumber
     */
    private function persistHistoricalPunches(array $pendingPunches, array $recordIdByRowNumber): void
    {
        if ($pendingPunches === []) {
            return;
        }

        $basePunches = [];
        $deferredPunches = [];
        $rowNumberByRecordId = [];
        foreach ($pendingPunches as $punch) {
            $rowNumber = (int) $punch['_source_row_number'];
            $recordId = $recordIdByRowNumber[$rowNumber] ?? null;
            if ($recordId === null) {
                throw new \RuntimeException('A historical punch has no preserved ingestion record.');
            }
            $punch['ingestion_record_id'] = $recordId;
            $rowNumberByRecordId[(int) $punch['ingestion_record_id']] = $rowNumber;
            $duplicateRowNumber = $punch['_possible_duplicate_of_row_number'];
            unset($punch['_source_row_number'], $punch['_possible_duplicate_of_row_number']);
            if ($duplicateRowNumber === null) {
                $basePunches[] = $punch;
            } else {
                $deferredPunches[] = [$punch, (int) $duplicateRowNumber];
            }
        }

        if ($basePunches !== []) {
            DB::table('biometric_attendance_punches')->insert($basePunches);
        }

        $punchIdByRowNumber = [];
        if ($basePunches !== []) {
            $punchRows = DB::table('biometric_attendance_punches')
                ->whereIn('ingestion_record_id', array_keys($rowNumberByRecordId))
                ->get(['id', 'ingestion_record_id']);
            foreach ($punchRows as $punchRow) {
                $rowNumber = $rowNumberByRecordId[(int) $punchRow->ingestion_record_id] ?? null;
                if ($rowNumber !== null) {
                    $punchIdByRowNumber[$rowNumber] = (int) $punchRow->id;
                }
            }
        }

        $resolvedDeferredPunches = [];
        foreach ($deferredPunches as [$punch, $duplicateRowNumber]) {
            $duplicatePunchId = $punchIdByRowNumber[$duplicateRowNumber] ?? null;
            if ($duplicatePunchId === null) {
                throw new \RuntimeException('A historical ambiguous punch could not be linked to its preserved source.');
            }
            $punch['possible_duplicate_of_punch_id'] = $duplicatePunchId;
            $resolvedDeferredPunches[] = $punch;
        }

        if ($resolvedDeferredPunches !== []) {
            DB::table('biometric_attendance_punches')->insert($resolvedDeferredPunches);
        }
    }

    private function validatedEventFields(mixed $input, BiometricDevice $device): array
    {
        $empty = [
            'source_record_id' => null,
            'external_employee_identifier' => null,
            'original_timestamp' => null,
            'source_timezone' => null,
            'source_event_type' => null,
            'error' => 'invalid_record_shape',
        ];

        if (! is_array($input)) {
            return $empty;
        }

        $allowed = ['source_record_id', 'employee_identifier', 'timestamp', 'timezone', 'event_type'];
        $unknownFields = array_diff(array_keys($input), $allowed);
        $data = [
            'source_record_id' => $this->validAsciiField($input['source_record_id'] ?? null, 191, false),
            'external_employee_identifier' => $this->validAsciiField($input['employee_identifier'] ?? null, 128, true),
            'original_timestamp' => $this->validTextField($input['timestamp'] ?? null, 64, true),
            'source_timezone' => $this->validTextField($input['timezone'] ?? $device->source_timezone, 64, true),
            'source_event_type' => $this->validAsciiField($input['event_type'] ?? null, 32, false),
            'error' => null,
        ];

        if ($unknownFields !== []) {
            $data['error'] = 'unexpected_record_fields';
        } elseif ($data['external_employee_identifier'] === null) {
            $data['error'] = 'invalid_employee_identifier';
        } elseif ($data['original_timestamp'] === null) {
            $data['error'] = 'invalid_timestamp_value';
        } elseif ($data['source_timezone'] === null) {
            $data['error'] = 'invalid_timezone_value';
        } elseif (isset($input['source_record_id']) && $input['source_record_id'] !== null && $data['source_record_id'] === null) {
            $data['error'] = 'invalid_source_record_identifier';
        } elseif (isset($input['event_type']) && $input['event_type'] !== null && $data['source_event_type'] === null) {
            $data['error'] = 'invalid_event_type';
        }

        return $data;
    }

    private function validAsciiField(mixed $value, int $maxLength, bool $required): ?string
    {
        if ($value === null && ! $required) {
            return null;
        }

        if (! is_string($value) || $value === '' || strlen($value) > $maxLength
            || trim($value) !== $value || preg_match('/\A[ -~]+\z/', $value) !== 1) {
            return null;
        }

        return $value;
    }

    private function validTextField(mixed $value, int $maxLength, bool $required): ?string
    {
        if ($value === null && ! $required) {
            return null;
        }

        if (! is_string($value) || $value === '' || strlen($value) > $maxLength
            || preg_match('/\A[\x20-\x7E]+\z/', $value) !== 1) {
            return null;
        }

        return $value;
    }

    private function resolveMapping(
        BiometricDevice $device,
        string $externalIdentifier,
        string $sourceTimezone,
        CarbonImmutable $occurredAt,
        array &$mappingCache,
        array &$officeAssignmentCache,
    ): array {
        $cacheKey = (int) $device->id.'|'.$externalIdentifier;
        if (! array_key_exists($cacheKey, $mappingCache)) {
            $mappingCache[$cacheKey] = BiometricDeviceEmployeeMapping::query()
                ->with('employee.designation')
                ->where('device_id', $device->id)
                ->where('external_employee_identifier', $externalIdentifier)
                ->where('status', '!=', 'cancelled')
                ->orderBy('id')
                ->get();
        }

        $mappings = $mappingCache[$cacheKey]
            ->filter(fn (BiometricDeviceEmployeeMapping $mapping): bool => $mapping->effective_from->lessThanOrEqualTo($occurredAt)
                && ($mapping->effective_to === null || $mapping->effective_to->greaterThan($occurredAt)))
            ->values();

        if ($mappings->count() > 1) {
            return [null, null, 'conflicting_employee_mappings'];
        }
        if ($mappings->isEmpty()) {
            return [null, null, null];
        }

        $mapping = $mappings->first();
        $employee = $mapping->employee;
        if ($employee === null || $this->officeAssignments->officeIdAt($employee, $occurredAt, $officeAssignmentCache) !== (int) $device->office_id) {
            return [null, null, 'mapping_employee_scope_conflict'];
        }

        $sourceDate = $occurredAt->setTimezone(new DateTimeZone($sourceTimezone))->toDateString();
        if ($sourceDate < $employee->employment_started_at->toDateString()
            || ($employee->employment_ended_at !== null && $sourceDate > $employee->employment_ended_at->toDateString())
            || ($employee->archived_at !== null && $occurredAt->greaterThan($employee->archived_at))) {
            return [null, null, null];
        }

        return [$employee, $mapping, null];
    }

    private function requestFingerprint(string $source, array $records, ?string $checkpointBefore, ?string $checkpointAfter): string
    {
        try {
            $encoded = json_encode([$source, $records, $checkpointBefore, $checkpointAfter], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\JsonException) {
            throw ValidationException::withMessages(['records' => 'The batch payload is invalid.']);
        }

        if (strlen($encoded) > 1048576) {
            throw ValidationException::withMessages(['records' => 'The batch payload exceeds the supported size.']);
        }

        return hash('sha256', $encoded);
    }

    private function safeFailureCode(Throwable $exception): string
    {
        if ($exception instanceof QueryException) {
            $sqlState = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $exception->getCode()));

            return $sqlState === '' ? 'database_operation_failed' : 'database_'.$sqlState;
        }
        if ($exception instanceof AuthorizationException) {
            return 'authorization_revoked';
        }

        $classParts = explode('\\', $exception::class);
        $class = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', end($classParts)));

        return 'failure_'.$class;
    }

    private function markBatchFailed(int $batchId, string $safeErrorCode): void
    {
        try {
            DB::transaction(function () use ($batchId, $safeErrorCode): void {
                $batch = BiometricIngestionBatch::query()->whereKey($batchId)->lockForUpdate()->first();
                if ($batch === null || $batch->status !== 'processing') {
                    return;
                }

                $attempt = min((int) $batch->retry_count + 1, self::MAX_RETRIES);
                $delaySeconds = min(60 * (2 ** max(0, $attempt - 1)), 3600);
                $batch->status = 'failed';
                $batch->retry_count = $attempt;
                $batch->retry_after = CarbonImmutable::now('UTC')->addSeconds($delaySeconds);
                $batch->completed_at = CarbonImmutable::now('UTC');
                $batch->last_error_code = $safeErrorCode;
                $batch->save();
            }, 3);
        } catch (Throwable) {
            // The original failure is returned through the batch state when the database is available.
        }
    }

    private function assertDeviceReady(BiometricDevice $device): void
    {
        if ($device->status !== 'active' || $device->archived_at !== null || ! $this->officeIsActive($device->office_id)) {
            throw ValidationException::withMessages(['device' => 'An active biometric device and office are required.']);
        }
    }

    private function officeIsActive(int $officeId): bool
    {
        return Office::query()->whereKey($officeId)->where('status', 'active')->exists();
    }
}
