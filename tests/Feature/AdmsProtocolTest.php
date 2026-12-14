<?php

namespace Tests\Feature;

use App\Models\BiometricDevice;
use App\Models\BiometricIngestionBatch;
use App\Services\Biometrics\BiometricIngestionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class AdmsProtocolTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('biometric_devices', function (Blueprint $table): void {
            $table->id();
            $table->string('serial_number', 120)->nullable();
            $table->string('source_timezone', 64);
            $table->string('status', 20);
            $table->dateTime('last_seen_at', 6)->nullable();
            $table->dateTime('last_synced_at', 6)->nullable();
            $table->dateTime('archived_at', 6)->nullable();
            $table->timestamps(6);
        });

        Schema::create('biometric_ingestion_batches', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('device_id');
            $table->string('status', 32);
            $table->string('checkpoint_after', 512)->nullable();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('biometric_ingestion_batches');
        Schema::dropIfExists('biometric_devices');

        parent::tearDown();
    }

    public function test_handshake_returns_the_highest_durably_saved_adms_stamp(): void
    {
        $device = $this->activeDevice();
        DB::table('biometric_ingestion_batches')->insert([
            ['device_id' => $device->id, 'status' => 'completed', 'checkpoint_after' => 'adms:42'],
            ['device_id' => $device->id, 'status' => 'completed_with_errors', 'checkpoint_after' => 'adms:105'],
            ['device_id' => $device->id, 'status' => 'completed', 'checkpoint_after' => 'agent:999'],
            ['device_id' => $device->id, 'status' => 'failed', 'checkpoint_after' => 'adms:120'],
        ]);

        $response = $this->get('/iclock/cdata?SN=DEMO-K45-001&options=all');

        $response->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=utf-8');

        $this->assertSame(
            "GET OPTION FROM: DEMO-K45-001\r\nStamp=105\r\nTransFlag=TransData AttLog\r\nOK\r\n",
            $response->getContent(),
        );
        $this->assertStringNotContainsString('OpLog', $response->getContent());
        $this->assertDoesNotMatchRegularExpression('/\b(?:CLEAR|DELETE|RESET|REBOOT|FIRMWARE|SET USER|SET OPTION)\b/i', $response->getContent());
    }

    public function test_public_serial_only_receiver_fails_closed_outside_local_and_test_environments(): void
    {
        $this->activeDevice();
        app()->detectEnvironment(static fn (): string => 'production');

        $this->get('/iclock/cdata?SN=DEMO-K45-001&options=all')
            ->assertNotFound()
            ->assertSeeText('UNKNOWN DEVICE');

        $this->call('POST', '/iclock/cdata?SN=DEMO-K45-001&table=ATTLOG', [], [], [], [
            'CONTENT_TYPE' => 'text/plain',
        ], "1001\t2026-12-11 09:00:00\t0\r\n")
            ->assertNotFound()
            ->assertSeeText('UNKNOWN DEVICE');
    }

    public function test_unknown_device_is_not_acknowledged_by_heartbeat_or_command_result_routes(): void
    {
        $this->get('/iclock/getrequest?SN=UNKNOWN-DEVICE')
            ->assertNotFound()
            ->assertSeeText('UNKNOWN DEVICE');

        $this->post('/iclock/devicecmd?SN=UNKNOWN-DEVICE')
            ->assertNotFound()
            ->assertSeeText('UNKNOWN DEVICE');
    }

    public function test_command_poll_routes_return_only_the_fixed_empty_ack_and_ignore_injected_command_text(): void
    {
        $this->activeDevice();

        $this->get('/iclock/getrequest?SN=DEMO-K45-001&command=CLEAR%20LOG')
            ->assertOk()
            ->assertContent("OK\n");

        $this->call('POST', '/iclock/devicecmd?SN=DEMO-K45-001', [], [], [], [
            'CONTENT_TYPE' => 'text/plain',
        ], "CLEAR LOG\r\nDELETE USER 1001\r\n")
            ->assertOk()
            ->assertContent("OK\n");
    }

    public function test_duplicate_active_serial_numbers_fail_closed_instead_of_selecting_an_arbitrary_device(): void
    {
        $this->activeDevice();
        $this->activeDevice();

        $this->get('/iclock/cdata?SN=DEMO-K45-001&options=all')
            ->assertNotFound()
            ->assertSeeText('UNKNOWN DEVICE');
    }

    public function test_attlog_malformed_rows_are_forwarded_for_audited_rejection_and_stamp_is_saved_after_processing(): void
    {
        $device = $this->activeDevice();
        $payload = "1001\t2026-12-10 09:00:00\t0\t1\r\n\tbad\t\r\n";

        $ingestion = $this->mock(BiometricIngestionService::class);
        $ingestion->shouldReceive('ingestAutomaticBatch')
            ->once()
            ->withArgs(function (int $deviceId, string $key, array $records, ?string $before, ?string $after) use ($device, $payload): bool {
                $this->assertSame((int) $device->id, $deviceId);
                $this->assertSame(2, count($records));
                $this->assertSame('1001', $records[0]['employee_identifier']);
                $this->assertSame('', $records[1]['employee_identifier']);
                $this->assertSame('', $records[1]['event_type']);
                $this->assertNull($before);
                $this->assertSame('adms:77', $after);

                return hash_equals(hash('sha256', 'DEMO-K45-001|ATTLOG|0|'.$payload), $key);
            })
            ->andReturn(new BiometricIngestionBatch(['status' => 'completed']));

        $this->call('POST', '/iclock/cdata?SN=DEMO-K45-001&table=ATTLOG&Stamp=77', [], [], [], [
            'CONTENT_TYPE' => 'text/plain',
        ], $payload)
            ->assertOk()
            ->assertSeeText('OK: 2');
    }

    public function test_failed_persistence_returns_a_retryable_plain_text_error_without_leaking_exception_details(): void
    {
        $this->activeDevice();
        $this->mock(BiometricIngestionService::class)
            ->shouldReceive('ingestAutomaticBatch')
            ->once()
            ->andThrow(new RuntimeException('private employee payload must not be returned'));

        $this->call('POST', '/iclock/cdata?SN=DEMO-K45-001&table=ATTLOG&Stamp=77', [], [], [], [
            'CONTENT_TYPE' => 'text/plain',
        ], "1001\t2026-12-10 09:00:00\t0\t1\r\n")
            ->assertStatus(500)
            ->assertSeeText('ERROR')
            ->assertDontSeeText('private employee payload');
    }

    public function test_failed_or_in_progress_ingestion_is_not_acknowledged_to_the_device(): void
    {
        $device = $this->activeDevice();
        $this->mock(BiometricIngestionService::class)
            ->shouldReceive('ingestAutomaticBatch')
            ->once()
            ->andReturn(new BiometricIngestionBatch(['status' => 'failed']));

        $this->call('POST', '/iclock/cdata?SN=DEMO-K45-001&table=ATTLOG&Stamp=77', [], [], [], [
            'CONTENT_TYPE' => 'text/plain',
        ], "1001\t2026-12-11 09:00:00\t0\r\n")
            ->assertStatus(503)
            ->assertContent("ERROR\n");

        $this->assertNull(DB::table('biometric_devices')->where('id', $device->id)->value('last_synced_at'));
    }

    public function test_unsupported_adms_tables_are_not_acknowledged_or_ingested(): void
    {
        $device = $this->activeDevice();
        $this->mock(BiometricIngestionService::class)
            ->shouldNotReceive('ingestAutomaticBatch');

        $this->call('POST', '/iclock/cdata?SN=DEMO-K45-001&table=OPLOG', [], [], [], [
            'CONTENT_TYPE' => 'text/plain',
        ], "synthetic unsupported payload\r\n")
            ->assertStatus(503)
            ->assertContent("ERROR\n");

        $this->assertNull(DB::table('biometric_devices')->where('id', $device->id)->value('last_synced_at'));
    }

    public function test_historical_payload_of_15465_synthetic_rows_is_chunked_and_acknowledged_only_after_all_chunks_complete(): void
    {
        $this->activeDevice();
        $lines = [];
        for ($row = 1; $row <= 15_465; $row++) {
            $lines[] = sprintf("SYNTH-%05d\t2026-12-11 09:00:00\t0", $row);
        }
        $payload = implode("\r\n", $lines)."\r\n";
        $call = 0;

        $this->mock(BiometricIngestionService::class)
            ->shouldReceive('ingestAutomaticBatch')
            ->times(31)
            ->andReturnUsing(function (int $deviceId, string $key, array $records, ?string $before, ?string $after) use (&$call): BiometricIngestionBatch {
                $call++;
                $this->assertSame(1, $deviceId);
                $this->assertCount($call < 31 ? 500 : 465, $records);
                $this->assertNull($before);
                $this->assertSame($call === 31 ? 'adms:20261211091500' : null, $after);

                return new BiometricIngestionBatch(['status' => 'completed']);
            });

        $this->call('POST', '/iclock/cdata?SN=DEMO-K45-001&table=ATTLOG&Stamp=20261211091500', [], [], [], [
            'CONTENT_TYPE' => 'text/plain',
        ], $payload)
            ->assertOk()
            ->assertContent("OK: 15465\n");

        $this->assertSame(31, $call);
    }

    public function test_aspx_protocol_paths_are_supported_through_the_same_handlers(): void
    {
        $this->activeDevice();

        $this->get('/iclock/cdata.aspx?SN=DEMO-K45-001')
            ->assertOk()
            ->assertSeeText('GET OPTION FROM: DEMO-K45-001');

        $this->call('POST', '/iclock/cdata.aspx?SN=DEMO-K45-001&table=ATTLOG', [], [], [], [
            'CONTENT_TYPE' => 'text/plain',
        ], '')
            ->assertOk()
            ->assertSeeText('OK: 0');

        $this->get('/iclock/getrequest.aspx?SN=DEMO-K45-001')
            ->assertOk()
            ->assertContent("OK\n");
        $this->call('POST', '/iclock/devicecmd.aspx?SN=DEMO-K45-001', [], [], [], [
            'CONTENT_TYPE' => 'text/plain',
        ], "CLEAR DATA\r\n")
            ->assertOk()
            ->assertContent("OK\n");
    }

    public function test_each_adms_endpoint_has_a_request_rate_limit(): void
    {
        foreach (['adms.handshake', 'adms.cdata', 'adms.getrequest', 'adms.devicecmd', 'adms.handshake.aspx', 'adms.cdata.aspx', 'adms.getrequest.aspx', 'adms.devicecmd.aspx'] as $routeName) {
            $route = Route::getRoutes()->getByName($routeName);

            $this->assertNotNull($route);
            $this->assertContains('throttle:300,1', $route->gatherMiddleware());
        }
    }

    private function activeDevice(): BiometricDevice
    {
        return BiometricDevice::query()->forceCreate([
            'serial_number' => 'DEMO-K45-001',
            'source_timezone' => 'Asia/Kolkata',
            'status' => 'active',
            'archived_at' => null,
        ]);
    }
}
