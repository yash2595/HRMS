<?php

namespace Tests\Feature;

use App\Jobs\ProcessHistoricalAttendanceImport;
use App\Models\BiometricAttendancePunch;
use App\Models\BiometricDevice;
use App\Models\BiometricDeviceEmployeeMapping;
use App\Models\BiometricHistoricalImport;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Office;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use App\Services\Biometrics\BiometricAttendanceFileParser;
use App\Services\Biometrics\BiometricAttendanceImportService;
use App\Services\Biometrics\BiometricAuthorizationService;
use App\Services\Biometrics\BiometricDeviceCredentialService;
use App\Services\Biometrics\BiometricDeviceService;
use App\Services\Biometrics\BiometricIngestionService;
use App\Services\Biometrics\BiometricMappingService;
use App\Services\Biometrics\BiometricTimestampNormalizer;
use App\Services\Employees\DocumentMalwareScanner;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use PDO;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class BiometricFoundationTest extends TestCase
{
    private ?object $testConnection = null;

    private ?string $previousDefaultConnection = null;

    private bool $committedFixture = false;

    private ?int $committedDeviceId = null;

    private array $committedIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $settings = [
            'host' => getenv('ORG_TEST_DB_HOST') ?: null,
            'port' => getenv('ORG_TEST_DB_PORT') ?: null,
            'database' => getenv('ORG_TEST_DB_DATABASE') ?: null,
            'username' => getenv('ORG_TEST_DB_USERNAME') ?: null,
            'password' => getenv('ORG_TEST_DB_PASSWORD') ?: null,
            'ssl_ca' => getenv('ORG_TEST_DB_SSL_CA') ?: null,
        ];

        if (in_array(null, $settings, true)) {
            $this->markTestSkipped('A dedicated isolated MySQL test database is required.');
        }

        $this->previousDefaultConnection = config('database.default');
        config([
            'cache.default' => 'array',
            'database.connections.biometric_test' => [
                'driver' => 'mysql',
                'host' => $settings['host'],
                'port' => $settings['port'],
                'database' => $settings['database'],
                'username' => $settings['username'],
                'password' => $settings['password'],
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'prefix_indexes' => true,
                'strict' => true,
                'engine' => 'InnoDB',
                'timezone' => '+00:00',
                'options' => [
                    PDO::MYSQL_ATTR_SSL_CA => $settings['ssl_ca'],
                    PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
                ],
            ],
        ]);

        DB::purge('biometric_test');
        DB::setDefaultConnection('biometric_test');
        $this->testConnection = DB::connection('biometric_test');
        $connectionInfo = $this->testConnection->selectOne('SELECT DATABASE() AS schema_name, CURRENT_USER() AS account_name');

        $this->assertSame($settings['database'], $connectionInfo->schema_name);
        $this->assertNotSame('eev_workforce', $connectionInfo->schema_name);
        $this->assertNotSame('eev_app', explode('@', $connectionInfo->account_name)[0]);
        $cipher = $this->testConnection->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
        $this->assertNotEmpty($cipher->Value ?? null, 'The isolated MySQL test connection must use TLS.');

        foreach ([
            'biometric_devices',
            'biometric_device_employee_mappings',
            'biometric_ingestion_batches',
            'biometric_ingestion_records',
            'biometric_attendance_punches',
            'biometric_historical_imports',
            'biometric_historical_import_chunks',
        ] as $table) {
            $this->assertTrue(Schema::connection('biometric_test')->hasTable($table));
        }

        $metadata = $this->testConnection->select(
            'SELECT table_name, ENGINE AS storage_engine, TABLE_COLLATION AS charset_collation FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN (?, ?, ?, ?, ?, ?, ?)',
            ['biometric_devices', 'biometric_device_employee_mappings', 'biometric_ingestion_batches', 'biometric_ingestion_records', 'biometric_attendance_punches', 'biometric_historical_imports', 'biometric_historical_import_chunks'],
        );
        $this->assertCount(7, $metadata);
        foreach ($metadata as $table) {
            $this->assertSame('InnoDB', $table->storage_engine);
            $this->assertSame('utf8mb4_unicode_ci', $table->charset_collation);
        }

        $grants = $this->testConnection->select('SHOW GRANTS');
        $grantText = implode(' ', array_map(fn ($grant): string => (string) array_values((array) $grant)[0], $grants));
        $this->assertDoesNotMatchRegularExpression('/GRANT\s+(?!USAGE\b)[^;]+\sON\s\*\.\*/i', $grantText);
        $this->assertStringNotContainsString('GRANT OPTION', $grantText);

        foreach (['Employee', 'Team Leader', 'Manager', 'HR', 'Admin'] as $roleName) {
            Role::query()->firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        }
        $this->testConnection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->testConnection !== null && $this->testConnection->transactionLevel() > 0) {
            $this->testConnection->rollBack();
        }

        if ($this->committedFixture && $this->testConnection !== null) {
            $deviceId = $this->committedDeviceId;
            if ($deviceId !== null) {
                $employeeIds = $this->committedIds['employees'] ?? [];
                if ($employeeIds !== []) {
                    $dayIds = $this->testConnection->table('attendance_days')
                        ->whereIn('employee_id', $employeeIds)
                        ->pluck('id')
                        ->all();
                    $sessionIds = $this->testConnection->table('attendance_sessions')
                        ->whereIn('employee_id', $employeeIds)
                        ->pluck('id')
                        ->all();

                    if ($sessionIds !== []) {
                        foreach ([
                            ['desktop_activity_intervals', 'attendance_session_id'],
                            ['employee_task_time_intervals', 'attendance_session_id'],
                            ['attendance_break_sessions', 'attendance_session_id'],
                            ['attendance_location_records', 'attendance_session_id'],
                            ['overtime_request_sessions', 'attendance_session_id'],
                            ['desktop_devices', 'offline_attendance_session_id'],
                            ['attendance_session_work_summaries', 'attendance_session_id'],
                            ['attendance_correction_requests', 'attendance_session_id'],
                            ['attendance_work_mode_intervals', 'attendance_session_id'],
                        ] as [$table, $column]) {
                            if (Schema::connection('biometric_test')->hasTable($table)) {
                                $this->testConnection->table($table)->whereIn($column, $sessionIds)->delete();
                            }
                        }

                        $this->testConnection->table('attendance_sessions')->whereIn('id', $sessionIds)->delete();
                    }

                    if ($dayIds !== []) {
                        foreach ([
                            ['attendance_exceptions', 'attendance_day_id'],
                            ['attendance_reconciliations', 'attendance_day_id'],
                            ['attendance_work_summaries', 'attendance_day_id'],
                            ['overtime_requests', 'attendance_day_id'],
                        ] as [$table, $column]) {
                            if (Schema::connection('biometric_test')->hasTable($table)) {
                                $this->testConnection->table($table)->whereIn($column, $dayIds)->delete();
                            }
                        }

                        $this->testConnection->table('attendance_days')->whereIn('id', $dayIds)->delete();
                    }
                }

                $this->testConnection->delete('DELETE FROM biometric_attendance_punches WHERE device_id = ?', [$deviceId]);
                $this->testConnection->delete('DELETE FROM biometric_ingestion_records WHERE device_id = ? AND duplicate_of_record_id IS NOT NULL', [$deviceId]);
                $this->testConnection->delete('DELETE FROM biometric_ingestion_records WHERE device_id = ?', [$deviceId]);
                $this->testConnection->delete('DELETE FROM biometric_ingestion_batches WHERE device_id = ?', [$deviceId]);
                $this->testConnection->delete('DELETE FROM biometric_device_employee_mappings WHERE device_id = ?', [$deviceId]);
                $this->testConnection->delete('DELETE FROM biometric_devices WHERE id = ?', [$deviceId]);
            }

            foreach (['team_members', 'employees', 'users', 'teams', 'designations', 'offices', 'departments'] as $table) {
                foreach ($this->committedIds[$table] ?? [] as $id) {
                    $this->testConnection->delete("DELETE FROM {$table} WHERE id = ?", [$id]);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        DB::setDefaultConnection($this->previousDefaultConnection ?? 'sqlite');
        DB::purge('biometric_test');

        parent::tearDown();
    }

    public function test_office_scoped_manual_and_automatic_ingestion_is_idempotent_and_preserves_ambiguous_events(): void
    {
        $context = $this->createContext('office');
        $ingestion = app(BiometricIngestionService::class);
        $sourceEvent = [
            'source_record_id' => 'K45-0000001',
            'employee_identifier' => $context['target']->employee_number,
            'timestamp' => '2026-11-29 09:00:00.123456',
            'timezone' => 'Asia/Kolkata',
            'event_type' => '0',
        ];

        $manual = $ingestion->ingestManualBatch($context['actor'], $context['device']->id, hash('sha256', 'manual-one'), [$sourceEvent]);
        $this->assertSame('completed', $manual->status, 'Manual ingestion failed with safe code: '.$manual->last_error_code);
        $this->assertSame(1, $manual->records_accepted);
        $punch = BiometricAttendancePunch::query()->where('device_id', $context['device']->id)->firstOrFail();
        $this->assertSame($context['target']->id, $punch->employee_id);
        $this->assertSame('2026-11-29 03:30:00.123456', $punch->occurred_at_utc->format('Y-m-d H:i:s.u'));

        $replay = $ingestion->ingestManualBatch($context['actor'], $context['device']->id, hash('sha256', 'manual-one'), [$sourceEvent]);
        $this->assertSame($manual->id, $replay->id);
        $this->assertSame(1, BiometricAttendancePunch::query()->where('device_id', $context['device']->id)->count());

        $automaticDuplicate = $ingestion->ingestAutomaticBatch($context['device']->id, hash('sha256', 'automatic-duplicate'), [$sourceEvent]);
        $this->assertSame('completed', $automaticDuplicate->status);
        $this->assertSame(1, $automaticDuplicate->records_duplicate);
        $this->assertSame(1, BiometricAttendancePunch::query()->where('device_id', $context['device']->id)->count());

        $ambiguousEvent = [
            'employee_identifier' => $context['target']->employee_number,
            'timestamp' => '2026-11-29 09:00:00',
            'timezone' => 'Asia/Kolkata',
            'event_type' => '0',
        ];
        $firstWithoutReliableId = $ingestion->ingestManualBatch($context['actor'], $context['device']->id, hash('sha256', 'manual-two'), [$ambiguousEvent]);
        $secondWithoutReliableId = $ingestion->ingestManualBatch($context['actor'], $context['device']->id, hash('sha256', 'manual-three'), [$ambiguousEvent]);

        $this->assertSame(1, $firstWithoutReliableId->records_accepted);
        $this->assertSame(1, $secondWithoutReliableId->records_ambiguous);
        $this->assertSame(3, BiometricAttendancePunch::query()->where('device_id', $context['device']->id)->count());
        $this->assertSame(1, BiometricAttendancePunch::query()->where('device_id', $context['device']->id)->where('classification', 'ambiguous_duplicate')->count());
        $this->assertSame('2026-11-29 09:00:00.123456', $manual->records()->firstOrFail()->original_timestamp);
        $this->assertSame('Asia/Kolkata', $manual->records()->firstOrFail()->source_timezone);

        $unmapped = $ingestion->ingestManualBatch($context['actor'], $context['device']->id, hash('sha256', 'unknown-employee'), [[
            'employee_identifier' => 'UNMAPPED-EMPLOYEE-001',
            'timestamp' => '2026-11-28 08:00:00',
            'timezone' => 'Asia/Kolkata',
        ]]);
        $this->assertSame(1, $unmapped->records_unmapped);
        $unmappedPunch = $unmapped->records()->firstOrFail()->attendancePunch;
        $this->assertSame('unmapped', $unmappedPunch->classification);
        $this->assertNull($unmappedPunch->employee_id);
    }

    public function test_authorized_hr_can_review_and_map_preserved_unmatched_device_punches(): void
    {
        $context = $this->createContext('office');
        $batch = app(BiometricIngestionService::class)->ingestManualBatch(
            $context['actor'],
            $context['device']->id,
            hash('sha256', 'unmatched-device-pin-review'),
            [[
                'source_record_id' => 'UNMAPPED-K45-001',
                'employee_identifier' => 'DEVICE-PIN-001',
                'timestamp' => '2026-11-28 10:00:00',
                'timezone' => 'Asia/Kolkata',
                'event_type' => '0',
            ]],
        );
        $this->assertSame(1, $batch->records_unmapped);
        $sourceRecord = $batch->records()->firstOrFail();
        $originalPunch = $sourceRecord->attendancePunch;
        $this->assertSame('unmapped', $sourceRecord->result);
        $this->assertSame('unmapped', $originalPunch->classification);
        $this->assertNull($originalPunch->employee_id);

        $context['actor']->forceFill(['email_verified_at' => CarbonImmutable::now('UTC')])->save();
        Sanctum::actingAs($context['actor'], [], 'web');
        $unmappedResponse = $this->getJson('/api/v1/biometric/devices/'.$context['device']->id.'/unmapped-identifiers')
            ->assertOk()
            ->assertJsonPath('data.0.external_employee_identifier', 'DEVICE-PIN-001')
            ->assertJsonPath('data.0.unmatched_punch_count', 1)
            ->assertJsonPath('data.0.suggested_effective_from', '2026-11-28 04:30:00')
            ->assertJsonPath('data.0.suggested_effective_to', '2026-11-28 04:30:01');

        DB::table('biometric_device_employee_mappings')
            ->where('device_id', $context['device']->id)
            ->where('employee_id', $context['target']->id)
            ->where('external_employee_identifier', $context['target']->employee_number)
            ->update(['effective_to' => '2026-11-28 00:00:00']);

        app(BiometricMappingService::class)->assign(
            $context['actor'],
            $context['device']->id,
            $context['target']->id,
            'DEVICE-PIN-001',
            '2026-11-28 00:00:00',
            '2026-11-29 00:00:00',
        );

        $this->getJson('/api/v1/biometric/devices/'.$context['device']->id.'/unmapped-identifiers')
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->assertSame('unmapped', $sourceRecord->fresh()->result);
        $this->assertSame('unmapped', $originalPunch->fresh()->classification);
        $this->assertNull($originalPunch->fresh()->employee_id);
    }

    public function test_historical_import_preserves_source_recovers_checkpoint_and_replays_across_batch_boundaries(): void
    {
        $this->mock(DocumentMalwareScanner::class)->shouldReceive('assertClean')->times(5)->andReturnNull();
        Queue::fake();
        config(['biometric-historical-import.batch_size' => 2]);
        $context = $this->createContext('office');
        $employeeIdentifier = $context['target']->employee_number;
        $contents = "employee_identifier,timestamp,timezone,event_type,source_record_id\n"
            .$employeeIdentifier.',2026-11-20 09:00:00,Asia/Kolkata,0,HIST-ID-001'."\n"
            .$employeeIdentifier.',2026-11-20 09:00:00,Asia/Kolkata,0,HIST-ID-001'."\n"
            .$employeeIdentifier.',2026-11-20 10:00:00,Asia/Kolkata,0,'."\n"
            .$employeeIdentifier.',2026-11-20 10:00:00,Asia/Kolkata,0,'."\n"
            .$employeeIdentifier.',2026-11-20 11:00:00,Asia/Kolkata,0,HIST-ID-002'."\n";
        $imports = app(BiometricAttendanceImportService::class);
        $upload = UploadedFile::fake()->createWithContent('approved-attendance-backup.csv', $contents);
        $preview = $imports->uploadHistorical($context['actor'], (int) $context['device']->id, $upload);

        $this->assertSame(5, $preview['total_records']);
        $this->assertSame(0, $preview['rows_invalid']);
        $this->assertSame([], $preview['mapping_requirements']);
        $storedImport = BiometricHistoricalImport::query()->findOrFail($preview['import_id']);
        $this->assertSame(hash('sha256', $contents), $storedImport->source_sha256);
        $encryptedChunks = DB::table('biometric_historical_import_chunks')
            ->where('historical_import_id', $storedImport->id)->orderBy('chunk_index')->get();
        $this->assertNotEmpty($encryptedChunks);
        $restoredSource = '';
        foreach ($encryptedChunks as $chunk) {
            $this->assertStringNotContainsString('HIST-ID-001', (string) $chunk->encrypted_payload);
            $restoredSource .= Crypt::decryptString((string) $chunk->encrypted_payload);
        }
        $this->assertSame($contents, $restoredSource);

        $roleId = (int) $context['actor']->roles()->firstOrFail()->id;
        $queued = $imports->confirmHistorical($context['actor'], (int) $storedImport->id, $roleId);
        $this->assertSame('queued', $queued->status);
        $imports->confirmHistorical($context['actor'], (int) $storedImport->id, $roleId);
        Queue::assertPushed(ProcessHistoricalAttendanceImport::class, 1);

        $calls = 0;
        $actualIngestion = app(BiometricIngestionService::class);
        $failingIngestion = \Mockery::mock($actualIngestion)->makePartial();
        $failingIngestion->shouldReceive('ingestHistoricalImportBatch')->twice()->andReturnUsing(
            function (...$arguments) use (&$calls, $actualIngestion) {
                if (++$calls === 2) {
                    throw new \RuntimeException('Synthetic worker interruption.');
                }

                return $actualIngestion->ingestHistoricalImportBatch(...$arguments);
            },
        );
        $interruptedImports = new BiometricAttendanceImportService(
            app(BiometricAttendanceFileParser::class),
            app(BiometricAuthorizationService::class),
            $failingIngestion,
            app(BiometricTimestampNormalizer::class),
            app(DocumentMalwareScanner::class),
        );

        try {
            $interruptedImports->processHistoricalImport((int) $storedImport->id, $roleId);
            $this->fail('The synthetic second-batch interruption should be rethrown.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic worker interruption.', $exception->getMessage());
        }

        $storedImport->refresh();
        $this->assertSame('failed', $storedImport->status);
        $this->assertSame(2, $storedImport->records_processed);
        $this->assertSame(1, $storedImport->records_accepted);
        $this->assertSame(1, $storedImport->records_duplicate);

        $imports->resumeHistorical($context['actor'], (int) $storedImport->id, $roleId);
        Queue::assertPushed(ProcessHistoricalAttendanceImport::class, 2);
        $imports->processHistoricalImport((int) $storedImport->id, $roleId);

        $completed = $storedImport->refresh();
        $this->assertSame('completed_with_errors', $completed->status);
        $this->assertSame(5, $completed->records_processed);
        $this->assertSame(3, $completed->records_accepted);
        $this->assertSame(1, $completed->records_duplicate);
        $this->assertSame(1, $completed->records_ambiguous);
        $this->assertSame(5, DB::table('biometric_ingestion_records')->whereIn(
            'batch_id', DB::table('biometric_ingestion_batches')->select('id')->where('historical_import_id', $storedImport->id),
        )->count());
        $ambiguousRecord = DB::table('biometric_ingestion_records')
            ->whereIn('batch_id', DB::table('biometric_ingestion_batches')->select('id')->where('historical_import_id', $storedImport->id))
            ->where('result', 'ambiguous_duplicate')->first();
        $this->assertNotNull($ambiguousRecord?->duplicate_of_record_id);
        $ambiguousPunch = DB::table('biometric_attendance_punches')->where('ingestion_record_id', $ambiguousRecord->id)->first();
        $this->assertNotNull($ambiguousPunch?->possible_duplicate_of_punch_id);
        $this->assertSame(0, DB::table('attendance_sessions')->where('employee_id', $context['target']->id)->count());
        $this->assertSame(0, DB::table('attendance_days')->where('employee_id', $context['target']->id)->count());

        $unrelated = $this->createContext('department');
        try {
            $imports->historicalImport($unrelated['actor'], (int) $storedImport->id, false);
            $this->fail('An unrelated office actor must not read another device import.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
        try {
            $imports->historicalSource($unrelated['actor'], (int) $storedImport->id);
            $this->fail('An unrelated office actor must not download the preserved source.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        $this->selectWorkspaceForTest($context['actor'], 'HR');
        config(['biometric-historical-import.batch_size' => 1]);
        $secondPreview = $imports->uploadHistorical(
            $context['actor'],
            (int) $context['device']->id,
            UploadedFile::fake()->createWithContent('same-backup-different-batches.csv', $contents),
        );
        $this->assertSame($storedImport->source_sha256, $secondPreview['source']['sha256']);
        $secondImport = $imports->confirmHistorical($context['actor'], (int) $secondPreview['import_id'], $roleId);
        $imports->processHistoricalImport((int) $secondImport->id, $roleId);
        $secondImport->refresh();
        $this->assertSame('completed_with_errors', $secondImport->status);
        $this->assertSame(3, $secondImport->records_duplicate);
        $this->assertSame(2, $secondImport->records_ambiguous);
        $this->assertSame(6, BiometricAttendancePunch::query()->where('device_id', $context['device']->id)->count());
        $this->assertSame(0, DB::table('attendance_sessions')->where('employee_id', $context['target']->id)->count());
        $this->assertSame(0, DB::table('attendance_days')->where('employee_id', $context['target']->id)->count());
    }

    public function test_expired_completed_backup_source_is_purged_without_deleting_attendance_evidence(): void
    {
        $this->mock(DocumentMalwareScanner::class)->shouldReceive('assertClean')->twice()->andReturnNull();
        Queue::fake();
        $context = $this->createContext('office');
        $contents = "employee_identifier,timestamp,timezone,event_type,source_record_id\n"
            .$context['target']->employee_number.',2026-11-20 09:00:00,Asia/Kolkata,0,RETENTION-ID-001'."\n";
        $imports = app(BiometricAttendanceImportService::class);
        $preview = $imports->uploadHistorical(
            $context['actor'],
            (int) $context['device']->id,
            UploadedFile::fake()->createWithContent('retention-test.csv', $contents),
        );
        $importId = (int) $preview['import_id'];
        $roleId = (int) $context['actor']->roles()->firstOrFail()->id;
        $imports->confirmHistorical($context['actor'], $importId, $roleId);
        $imports->processHistoricalImport($importId, $roleId);

        $import = BiometricHistoricalImport::query()->findOrFail($importId);
        $this->assertSame('completed', $import->status);
        $this->assertGreaterThan(0, DB::table('biometric_historical_import_chunks')->where('historical_import_id', $importId)->count());
        $this->assertSame(1, DB::table('biometric_attendance_punches')->where('device_id', $context['device']->id)->count());

        DB::table('biometric_historical_imports')->where('id', $importId)
            ->update(['source_retention_until' => CarbonImmutable::now('UTC')->subSecond()->format('Y-m-d H:i:s.u')]);
        $this->artisan('biometric:purge-expired-historical-import-sources')->assertExitCode(0);

        $this->assertSame(0, DB::table('biometric_historical_import_chunks')->where('historical_import_id', $importId)->count());
        $this->assertDatabaseHas('biometric_historical_imports', ['id' => $importId, 'status' => 'completed'], 'biometric_test');
        $this->assertSame(1, DB::table('biometric_attendance_punches')->where('device_id', $context['device']->id)->count());

        try {
            $imports->historicalSource($context['actor'], $importId);
            $this->fail('An expired source file must not be downloadable.');
        } catch (HttpException $exception) {
            $this->assertSame(410, $exception->getStatusCode());
        }
    }

    public function test_all_historical_import_api_routes_require_auth_and_scope_each_operation(): void
    {
        $context = $this->createContext('office');
        $context['actor']->forceFill(['email_verified_at' => CarbonImmutable::now('UTC'), 'must_change_password' => false])->save();
        $deviceId = (int) $context['device']->id;
        $importId = 9_999_999;

        $this->postJson("/api/v1/biometric/devices/{$deviceId}/historical-imports")->assertUnauthorized();
        $this->postJson("/api/v1/biometric/historical-imports/{$importId}/confirm")->assertUnauthorized();
        $this->postJson("/api/v1/biometric/historical-imports/{$importId}/resume")->assertUnauthorized();
        $this->getJson("/api/v1/biometric/historical-imports/{$importId}")->assertUnauthorized();
        $this->getJson("/api/v1/biometric/historical-imports/{$importId}/records")->assertUnauthorized();
        $this->get("/api/v1/biometric/historical-imports/{$importId}/source", ['Accept' => 'application/json'])->assertUnauthorized();

        Auth::forgetGuards();
        $this->mock(DocumentMalwareScanner::class)->shouldReceive('assertClean')->once()->andReturnNull();
        Queue::fake();
        $roleId = (int) $context['actor']->roles()->firstOrFail()->id;
        $this->withSession(['auth.active_workspace_role_id' => [
            'user_id' => (int) $context['actor']->id,
            'role_id' => $roleId,
        ]]);
        Sanctum::actingAs($context['actor'], [], 'web');

        $contents = "employee_identifier,timestamp,timezone,event_type,source_record_id\n"
            .$context['target']->employee_number.',2026-11-20 09:00:00,Asia/Kolkata,0,API-HIST-001'."\n";
        $uploadResponse = $this->post("/api/v1/biometric/devices/{$deviceId}/historical-imports", [
            'file' => UploadedFile::fake()->createWithContent('api-attendance.csv', $contents),
        ], ['Accept' => 'application/json'])->assertCreated();
        $importId = (int) $uploadResponse->json('data.import_id');
        $this->assertGreaterThan(0, $importId);

        $this->postJson("/api/v1/biometric/historical-imports/{$importId}/confirm")
            ->assertOk()->assertJsonPath('data.status', 'queued');
        $this->postJson("/api/v1/biometric/historical-imports/{$importId}/resume")
            ->assertOk()->assertJsonPath('data.status', 'queued');
        $this->getJson("/api/v1/biometric/historical-imports/{$importId}")
            ->assertOk()->assertJsonPath('data.total_records', 1);
        $this->getJson("/api/v1/biometric/historical-imports/{$importId}/records")
            ->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.per_page', 50);
        $download = $this->get("/api/v1/biometric/historical-imports/{$importId}/source");
        $download->assertOk();
        $this->assertSame($contents, $download->streamedContent());

        $unrelated = $this->createContext('department');
        $unrelated['actor']->forceFill(['email_verified_at' => CarbonImmutable::now('UTC'), 'must_change_password' => false])->save();
        Auth::forgetGuards();
        $this->withSession(['auth.active_workspace_role_id' => [
            'user_id' => (int) $unrelated['actor']->id,
            'role_id' => (int) $unrelated['actor']->roles()->firstOrFail()->id,
        ]]);
        Sanctum::actingAs($unrelated['actor'], [], 'web');
        $this->getJson("/api/v1/biometric/historical-imports/{$importId}")->assertForbidden();
        $this->get("/api/v1/biometric/historical-imports/{$importId}/source", ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_adms_attlog_route_persists_a_synthetic_punch_and_acknowledges_replays_once(): void
    {
        $context = $this->createContext('office');
        $serial = 'ADMS-TEST-'.$this->suffix();
        $device = app(BiometricDeviceService::class)->updateConfiguration(
            $context['actor'],
            $context['device']->id,
            ['serial_number' => $serial],
        );
        $url = '/iclock/cdata?SN='.$serial.'&table=ATTLOG&Stamp=20261210091500';
        $payload = $context['target']->employee_number."\t2026-12-10 09:15:00\t0\t1\r\n";

        $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'text/plain'], $payload)
            ->assertOk()
            ->assertSeeText('OK: 1');

        $batch = DB::table('biometric_ingestion_batches')->where('device_id', $device->id)->first();
        $this->assertNotNull($batch);
        $this->assertSame('completed', $batch->status);
        $this->assertSame('adms:20261210091500', $batch->checkpoint_after);
        $this->assertSame(1, (int) $batch->records_accepted);

        $record = DB::table('biometric_ingestion_records')->where('batch_id', $batch->id)->first();
        $this->assertNotNull($record);
        $this->assertSame('accepted', $record->result);
        $this->assertSame('check_in', $record->source_event_type);

        $punch = BiometricAttendancePunch::query()->where('device_id', $device->id)->firstOrFail();
        $this->assertSame((int) $context['target']->id, (int) $punch->employee_id);
        $this->assertSame('2026-12-10 03:45:00.000000', $punch->occurred_at_utc->format('Y-m-d H:i:s.u'));

        $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'text/plain'], $payload)
            ->assertOk()
            ->assertSeeText('OK: 1');

        $this->assertSame(1, DB::table('biometric_ingestion_batches')->where('device_id', $device->id)->count());
        $this->assertSame(1, BiometricAttendancePunch::query()->where('device_id', $device->id)->count());
    }

    public function test_malformed_rows_are_audited_with_safe_error_codes_and_no_punch(): void
    {
        $context = $this->createContext('office');
        $batch = app(BiometricIngestionService::class)->ingestManualBatch(
            $context['actor'],
            $context['device']->id,
            hash('sha256', 'malformed-batch'),
            [
                [
                    'employee_identifier' => $context['target']->employee_number,
                    'timestamp' => '2025-03-09 02:30:00',
                    'timezone' => 'America/New_York',
                ],
                [
                    'employee_identifier' => $context['target']->employee_number,
                    'timestamp' => '2026-11-29 09:00:00',
                    'timezone' => 'Asia/Kolkata',
                    'auth_token' => 'must-not-be-persisted',
                ],
            ],
        );

        $this->assertSame('completed_with_errors', $batch->status);
        $this->assertSame(2, $batch->records_rejected);
        $this->assertSame(0, BiometricAttendancePunch::query()->where('device_id', $context['device']->id)->count());
        $this->assertSame(
            ['invalid_source_timestamp', 'unexpected_record_fields'],
            $batch->records()->orderBy('row_number')->pluck('safe_error_code')->all(),
        );
        $this->assertArrayNotHasKey('auth_token', Schema::getColumnListing('biometric_ingestion_records'));
    }

    public function test_file_import_preview_is_scoped_bound_to_the_file_and_idempotently_confirmed(): void
    {
        $this->mock(DocumentMalwareScanner::class)->shouldReceive('assertClean')->times(4)->andReturnNull();
        $context = $this->createContext('office');
        $contents = "employee_identifier,timestamp,timezone,event_type,source_record_id\n"
            .$context['target']->employee_number.',2026-11-29 09:00:00,Asia/Kolkata,0,FILE-IMPORT-001'."\n";
        $file = UploadedFile::fake()->createWithContent('attendance.csv', $contents);
        $imports = app(BiometricAttendanceImportService::class);
        $preview = $imports->preview($context['actor'], $context['device']->id, $file);

        $this->assertSame(1, $preview['rows_valid']);
        $this->assertSame(0, $preview['rows_invalid']);
        $this->assertSame(2, $preview['preview_rows'][0]['row_number']);
        $this->assertTrue($preview['preview_rows'][0]['employee_identifier_present']);
        $this->assertArrayNotHasKey('employee_identifier', $preview['preview_rows'][0]);
        $this->assertArrayNotHasKey('source_record_id', $preview['preview_rows'][0]);

        try {
            $imports->confirm($context['actor'], $context['device']->id, $preview['preview_key'], UploadedFile::fake()->createWithContent('attendance.csv', str_replace('FILE-IMPORT-001', 'FILE-IMPORT-002', $contents)));
            $this->fail('Confirmation must reject a file that differs from the preview.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $batch = $imports->confirm($context['actor'], $context['device']->id, $preview['preview_key'], UploadedFile::fake()->createWithContent('attendance.csv', $contents));
        $this->assertSame('completed', $batch->status);
        $this->assertSame(1, $batch->records_accepted);
        $this->assertSame(2, $batch->records()->firstOrFail()->row_number);

        $replayed = $imports->confirm($context['actor'], $context['device']->id, $preview['preview_key'], UploadedFile::fake()->createWithContent('attendance.csv', $contents));
        $this->assertSame($batch->id, $replayed->id);
        $this->assertSame(1, BiometricAttendancePunch::query()->where('source_record_id', 'FILE-IMPORT-001')->count());
    }

    public function test_manual_file_import_records_safe_errors_and_does_not_create_a_punch_for_invalid_time(): void
    {
        $this->mock(DocumentMalwareScanner::class)->shouldReceive('assertClean')->twice()->andReturnNull();
        $context = $this->createContext('office');
        $contents = "employee_identifier,timestamp,timezone\n"
            .$context['target']->employee_number.',2025-03-09 02:30:00,America/New_York'."\n";
        $imports = app(BiometricAttendanceImportService::class);
        $preview = $imports->preview($context['actor'], $context['device']->id, UploadedFile::fake()->createWithContent('attendance.csv', $contents));

        $this->assertSame(1, $preview['rows_invalid']);
        $this->assertSame('invalid_source_timestamp', $preview['row_errors'][0]['error_code']);

        $batch = $imports->confirm($context['actor'], $context['device']->id, $preview['preview_key'], UploadedFile::fake()->createWithContent('attendance.csv', $contents));
        $record = $batch->records()->firstOrFail();
        $this->assertSame('rejected', $record->result);
        $this->assertSame('invalid_source_timestamp', $record->safe_error_code);
        $this->assertSame($context['target']->employee_number, $record->external_employee_identifier);
        $this->assertSame(0, BiometricAttendancePunch::query()->where('device_id', $context['device']->id)->count());
    }

    public function test_manual_file_import_preview_expires_and_cannot_be_confirmed_later(): void
    {
        $this->mock(DocumentMalwareScanner::class)->shouldReceive('assertClean')->twice()->andReturnNull();
        $context = $this->createContext('office');
        $contents = "employee_identifier,timestamp,timezone\n"
            .$context['target']->employee_number.',2026-11-29 09:00:00,Asia/Kolkata'."\n";
        $imports = app(BiometricAttendanceImportService::class);
        $preview = $imports->preview($context['actor'], $context['device']->id, UploadedFile::fake()->createWithContent('attendance.csv', $contents));
        CarbonImmutable::setTestNow(CarbonImmutable::now('UTC')->addMinutes(21));

        try {
            $expired = $imports->confirm($context['actor'], $context['device']->id, $preview['preview_key'], UploadedFile::fake()->createWithContent('attendance.csv', $contents));
            $this->assertSame('cancelled', $expired->status);
            $this->assertSame('preview_expired', $expired->last_error_code);
            $this->assertSame(0, BiometricAttendancePunch::query()->where('device_id', $context['device']->id)->count());
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_device_ingestion_requires_device_token_and_https_then_revocation_takes_effect(): void
    {
        $context = $this->createContext('office');
        $credentials = app(BiometricDeviceCredentialService::class);
        $issued = $credentials->rotate($context['actor'], $context['device']->id);
        $event = [
            'source_record_id' => 'DEVICE-API-001',
            'employee_identifier' => $context['target']->employee_number,
            'timestamp' => '2026-11-29 09:00:00',
            'timezone' => 'Asia/Kolkata',
        ];

        $this->postJson('/api/v1/device-ingestion/biometric/batches', ['records' => [$event]], [
            'Authorization' => 'Bearer '.$issued['token'],
            'Idempotency-Key' => hash('sha256', 'device-api-call'),
        ])->assertStatus(400);

        $response = $this->postJson('https://localhost/api/v1/device-ingestion/biometric/batches', ['records' => [$event]], [
            'Authorization' => 'Bearer '.$issued['token'],
            'Idempotency-Key' => hash('sha256', 'device-api-call'),
        ]);
        $response->assertOk()->assertJsonPath('data.records_accepted', 1);
        $this->assertStringNotContainsString($context['target']->employee_number, $response->getContent());
        $replay = $this->postJson('https://localhost/api/v1/device-ingestion/biometric/batches', ['records' => [$event]], [
            'Authorization' => 'Bearer '.$issued['token'],
            'Idempotency-Key' => hash('sha256', 'device-api-call'),
        ]);
        $replay->assertOk()->assertJsonPath('data.id', $response->json('data.id'));
        $this->assertSame(1, BiometricAttendancePunch::query()->where('source_record_id', 'DEVICE-API-001')->count());
        $auditStates = DB::table('audit_logs')->where('entity_type', 'biometric_device')->pluck('after_state')->implode(' ');
        $this->assertStringNotContainsString($issued['token'], $auditStates);

        $this->selectWorkspaceForTest($context['actor'], (string) $context['actor']->roles()->firstOrFail()->name);
        $credentials->revoke($context['actor'], $context['device']->id);
        $this->postJson('https://localhost/api/v1/device-ingestion/biometric/batches', ['records' => [$event]], [
            'Authorization' => 'Bearer '.$issued['token'],
            'Idempotency-Key' => hash('sha256', 'device-api-after-revoke'),
        ])->assertUnauthorized();
    }

    public function test_overlapping_mappings_and_cross_office_mapping_are_rejected(): void
    {
        $context = $this->createContext('department');
        $mappingService = app(BiometricMappingService::class);

        try {
            $mappingService->assign($context['actor'], $context['device']->id, $context['target']->id, $context['target']->employee_number, '2026-01-01 00:00:00');
            $this->fail('An overlapping employee/device identifier mapping should be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $otherOffice = Office::query()->create(['code' => $this->code('OFF'), 'name' => 'Other Office']);
        $otherUser = $this->createUser();
        $otherEmployee = Employee::query()->create([
            'user_id' => $otherUser->id,
            'designation_id' => $context['designation']->id,
            'office_id' => $otherOffice->id,
            'employee_number' => $this->code('EMP'),
            'employment_started_at' => '2020-01-01',
        ]);

        $this->expectException(AuthorizationException::class);
        $mappingService->assign($context['actor'], $context['device']->id, $otherEmployee->id, 'OTHER-DEVICE-ID', '2026-01-01 00:00:00');
    }

    public function test_expired_scheduled_mapping_is_ended_before_a_new_assignment(): void
    {
        $context = $this->createContext('office');
        $mappingService = app(BiometricMappingService::class);
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $startsAt = $now->addMinutes(10);
        $endsAt = $now->addMinutes(20);

        $secondEmployee = $this->createEmployee($this->createUser(), $context['designation'], $context['office']);
        $scheduled = $mappingService->assign(
            $context['actor'],
            $context['device']->id,
            $secondEmployee->id,
            'TEMPORARY-DEVICE-ID',
            $startsAt->format('Y-m-d H:i:s'),
            $endsAt->format('Y-m-d H:i:s'),
        );
        $this->assertSame('scheduled', $scheduled->status);

        $thirdEmployee = $this->createEmployee($this->createUser(), $context['designation'], $context['office']);
        CarbonImmutable::setTestNow($endsAt->addMinute());

        try {
            $replacement = $mappingService->assign(
                $context['actor'],
                $context['device']->id,
                $thirdEmployee->id,
                'REPLACEMENT-DEVICE-ID',
                CarbonImmutable::now('UTC')->subMinute()->format('Y-m-d H:i:s'),
            );

            $this->assertSame('active', $replacement->status);
            $this->assertSame('ended', $scheduled->fresh()->status);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_team_permissions_allow_shared_team_scope_and_deny_other_team_employees(): void
    {
        $context = $this->createContext('team');
        try {
            app(BiometricDeviceService::class)->device($context['actor'], $context['device']->id);
            $this->fail('Team-scoped operators must not administer office-level biometric devices.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
        $otherUser = $this->createUser();
        $otherEmployee = Employee::query()->create([
            'user_id' => $otherUser->id,
            'designation_id' => $context['designation']->id,
            'office_id' => $context['office']->id,
            'employee_number' => $this->code('EMP'),
            'employment_started_at' => '2020-01-01',
        ]);

        $mappingService = app(BiometricMappingService::class);
        $this->expectException(AuthorizationException::class);
        $mappingService->assign($context['actor'], $context['device']->id, $otherEmployee->id, 'OUTSIDE-TEAM-ID', '2026-01-01 00:00:00');
    }

    public function test_missing_permission_denies_device_registration_by_default(): void
    {
        $department = Department::query()->create(['code' => $this->code('DEP'), 'name' => 'Unprivileged Department '.$this->suffix()]);
        $designation = Designation::query()->create(['department_id' => $department->id, 'code' => $this->code('DSG'), 'name' => 'Worker']);
        $office = Office::query()->create(['code' => $this->code('OFF'), 'name' => 'Unprivileged Office']);
        $actor = $this->createUser();
        Employee::query()->create([
            'user_id' => $actor->id,
            'designation_id' => $designation->id,
            'office_id' => $office->id,
            'employee_number' => $this->code('EMP'),
            'employment_started_at' => '2020-01-01',
        ]);

        $this->expectException(AuthorizationException::class);
        app(BiometricDeviceService::class)->register($actor, [
            'office_id' => $office->id,
            'code' => $this->code('DEV'),
            'name' => 'Unprivileged device',
            'source_timezone' => 'Asia/Kolkata',
        ]);
    }

    public function test_device_history_uses_scoped_audit_records_without_credentials(): void
    {
        $context = $this->createContext('office');
        $devices = app(BiometricDeviceService::class);
        $devices->updateConfiguration($context['actor'], $context['device']->id, ['name' => 'Renamed test device']);
        $history = $devices->history($context['actor'], $context['device']->id);

        $this->assertSame(2, $history->total());
        $this->assertSame('biometric.device_configuration_updated', $history->items()[0]->action);
        $this->assertSame('biometric.device_registered', $history->items()[1]->action);
        $this->assertStringNotContainsString('token', (string) $history->items()[0]->after_state);
    }

    public function test_concurrent_automatic_batches_cannot_create_duplicate_canonical_source_punches(): void
    {
        $department = Department::query()->create(['code' => $this->code('DEP'), 'name' => 'Concurrent Department '.$this->suffix()]);
        $designation = Designation::query()->create(['department_id' => $department->id, 'code' => $this->code('DSG'), 'name' => 'Concurrent Worker']);
        $office = Office::query()->create(['code' => $this->code('OFF'), 'name' => 'Concurrent Office']);
        $user = $this->createUser();
        $employee = Employee::query()->create([
            'user_id' => $user->id,
            'designation_id' => $designation->id,
            'office_id' => $office->id,
            'employee_number' => $this->code('EMP'),
            'employment_started_at' => '2020-01-01',
        ]);
        $device = BiometricDevice::query()->create([
            'office_id' => $office->id,
            'registered_by_user_id' => $user->id,
            'code' => $this->code('DEV'),
            'name' => 'Concurrent device',
            'source_timezone' => 'Asia/Kolkata',
            'status' => 'active',
        ]);
        BiometricDeviceEmployeeMapping::query()->create([
            'device_id' => $device->id,
            'employee_id' => $employee->id,
            'assigned_by_user_id' => $user->id,
            'external_employee_identifier' => 'CONCURRENT-001',
            'effective_from' => CarbonImmutable::parse('2025-01-01 00:00:00', 'UTC'),
            'status' => 'active',
        ]);

        $this->committedFixture = true;
        $this->committedDeviceId = $device->id;
        $this->committedIds = [
            'employees' => [$employee->id],
            'users' => [$user->id],
            'offices' => [$office->id],
            'designations' => [$designation->id],
            'departments' => [$department->id],
        ];
        $this->testConnection->commit();

        $worker = <<<'PHP'
            putenv('DB_CONNECTION=sqlite');
            $_ENV['DB_CONNECTION'] = 'sqlite';
            $_SERVER['DB_CONNECTION'] = 'sqlite';
            $loader = require 'vendor/autoload.php';
            $namespaceSeparator = chr(92);
            $projectRoot = getcwd();
            spl_autoload_register(function (string $class) use ($namespaceSeparator, $projectRoot): void {
                $prefix = 'App'.$namespaceSeparator;
                if (str_starts_with($class, $prefix)) {
                    $relative = substr($class, strlen($prefix));
                    $path = $projectRoot.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.str_replace($namespaceSeparator, DIRECTORY_SEPARATOR, $relative).'.php';
                    if (is_file($path)) {
                        require $path;
                    }
                }
            }, true, true);
            $app = require 'bootstrap/app.php';
            $app->make('Illuminate'.$namespaceSeparator.'Contracts'.$namespaceSeparator.'Console'.$namespaceSeparator.'Kernel')->bootstrap();
            $connection = config('database.connections.mysql');
            $connection['host'] = getenv('ORG_TEST_DB_HOST');
            $connection['port'] = getenv('ORG_TEST_DB_PORT');
            $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
            $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
            $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
            $connection['options'] = [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
            config(['database.default' => 'biometric_worker', 'database.connections.biometric_worker' => $connection]);
            app('db')->purge('biometric_worker');
            try {
                usleep(random_int(50000, 200000));
                $serviceClass = 'App'.$namespaceSeparator.'Services'.$namespaceSeparator.'Biometrics'.$namespaceSeparator.'BiometricIngestionService';
                if (! class_exists($serviceClass)) {
                    $servicePath = is_string($projectRoot)
                        ? $projectRoot.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'Services'.DIRECTORY_SEPARATOR.'Biometrics'.DIRECTORY_SEPARATOR.'BiometricIngestionService.php'
                        : '';
                    echo 'autoload-failed:source='.(is_file($servicePath) ? '1' : '0');
                    exit(1);
                }
                $batch = app()->make($serviceClass)->ingestAutomaticBatch(
                    (int) getenv('TEST_BIOMETRIC_DEVICE_ID'),
                    getenv('TEST_BIOMETRIC_IDEMPOTENCY_KEY'),
                    [['source_record_id' => 'DEVICE-SHARED-001', 'employee_identifier' => 'CONCURRENT-001', 'timestamp' => '2026-11-29 10:15:00', 'timezone' => 'Asia/Kolkata', 'event_type' => '0']],
                );
                echo $batch->status;
            } catch (Throwable $e) {
                $target = '';
                if ($e instanceof Illuminate\Contracts\Container\BindingResolutionException
                    && preg_match('/Target class \[([A-Za-z0-9_\\\\]+)\]/', $e->getMessage(), $matches) === 1) {
                    $target = ':'.$matches[1];
                }
                echo 'failed:'.get_class($e).$target;
                exit(1);
            }
            PHP;

        $baseEnvironment = getenv();
        $this->assertIsArray($baseEnvironment);
        $processes = [];
        foreach ([hash('sha256', 'concurrent-one'), hash('sha256', 'concurrent-two')] as $key) {
            $processEnvironment = $baseEnvironment;
            $processEnvironment['TEST_BIOMETRIC_DEVICE_ID'] = (string) $device->id;
            $processEnvironment['TEST_BIOMETRIC_IDEMPOTENCY_KEY'] = $key;
            $pipes = [];
            $process = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, getcwd(), $processEnvironment);
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $processes[] = [$process, $pipes];
        }

        $outcomes = [];
        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame('', $stderr, 'A concurrency worker emitted an error.');
            $exitCode = proc_close($process);
            $outcomes[] = trim($stdout);
            $this->assertSame(0, $exitCode, 'A concurrency worker failed with a sanitized outcome: '.trim($stdout));
        }

        $this->assertNotContains('failed', $outcomes);
        $this->assertSame(1, BiometricAttendancePunch::query()->where('source_record_id', 'DEVICE-SHARED-001')->count());
        $this->assertSame(1, DB::table('biometric_ingestion_records')->where('device_id', $device->id)->where('result', 'accepted')->count());
        $this->assertSame(1, DB::table('biometric_ingestion_records')->where('device_id', $device->id)->where('result', 'duplicate')->count());
    }

    private function createContext(string $scope): array
    {
        $department = Department::query()->create(['code' => $this->code('DEP'), 'name' => 'Biometric Department '.$this->suffix()]);
        $designation = Designation::query()->create(['department_id' => $department->id, 'code' => $this->code('DSG'), 'name' => 'Operator']);
        $office = Office::query()->create(['code' => $this->code('OFF'), 'name' => 'Biometric Office']);
        $actor = $this->createUser();
        $targetUser = $this->createUser();
        $actorEmployee = $this->createEmployee($actor, $designation, $office);
        $target = $this->createEmployee($targetUser, $designation, $office);

        if ($scope === 'team') {
            $team = Team::query()->create([
                'department_id' => $department->id,
                'office_id' => $office->id,
                'code' => $this->code('TEM'),
                'name' => 'Biometric team '.$this->suffix(),
            ]);
            foreach ([$actorEmployee, $target] as $employee) {
                TeamMember::query()->create([
                    'employee_id' => $employee->id,
                    'team_id' => $team->id,
                    'effective_from' => CarbonImmutable::now('UTC')->subDay(),
                    'status' => 'active',
                ]);
            }
        }

        $deviceScope = $scope === 'team' ? 'office' : $scope;
        $this->grant($actor, [
            'biometric.devices.manage.'.$deviceScope,
            'biometric.mappings.manage.'.$scope,
            'attendance.import.'.$scope,
        ]);

        $device = app(BiometricDeviceService::class)->register($actor, [
            'office_id' => $office->id,
            'code' => $this->code('DEV'),
            'name' => 'ZKTeco K45 Pro',
            'manufacturer' => 'ZKTeco',
            'model' => 'K45 Pro',
            'source_timezone' => 'Asia/Kolkata',
        ]);
        app(BiometricMappingService::class)->assign(
            $actor,
            $device->id,
            $target->id,
            $target->employee_number,
            '2025-01-01 00:00:00',
        );

        if ($scope === 'team') {
            $actor->roles()->firstOrFail()->revokePermissionTo('biometric.devices.manage.office');
            $this->selectWorkspaceForTest($actor, 'Team Leader');
        }

        return compact('actor', 'actorEmployee', 'target', 'department', 'designation', 'office', 'device');
    }

    private function createUser(): User
    {
        $user = User::query()->create([
            'name' => 'Synthetic biometric test user',
            'email' => 'biometric-'.$this->suffix().'@example.test',
            'password' => bin2hex(random_bytes(16)),
        ]);
        $user->account_status = 'active';
        $user->must_change_password = false;
        $user->save();

        return $user;
    }

    private function createEmployee(User $user, Designation $designation, Office $office): Employee
    {
        return Employee::query()->create([
            'user_id' => $user->id,
            'designation_id' => $designation->id,
            'office_id' => $office->id,
            'employee_number' => $this->code('EMP'),
            'employment_started_at' => '2020-01-01',
        ]);
    }

    private function grant(User $user, array $permissionNames): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permissions = collect($permissionNames)->map(fn (string $name) => Permission::query()->firstOrCreate([
            'name' => $name,
            'guard_name' => 'web',
        ]));
        $workspace = match (true) {
            collect($permissionNames)->contains('biometric.mappings.manage.team') => 'Team Leader',
            collect($permissionNames)->contains('biometric.mappings.manage.department') => 'Manager',
            default => 'HR',
        };
        $role = Role::query()->firstOrCreate(['name' => $workspace, 'guard_name' => 'web']);
        $role->givePermissionTo($permissions);
        $user->assignRole($role);
        $this->selectWorkspaceForTest($user, $workspace);
    }

    private function code(string $prefix): string
    {
        return $prefix.'-'.strtoupper($this->suffix());
    }

    private function suffix(): string
    {
        return bin2hex(random_bytes(4));
    }
}
