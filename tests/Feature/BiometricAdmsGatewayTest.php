<?php

namespace Tests\Feature;

use App\Services\Biometrics\BiometricAdmsGatewayForwarder;
use App\Services\Biometrics\BiometricAdmsGatewayQueue;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class BiometricAdmsGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->configureGateway();
    }

    public function test_adms_ack_is_returned_only_after_encrypted_attendance_batches_are_persisted(): void
    {
        $payload = "PIN-100\t2026-12-14 09:00:00\t0\r\nPIN-100\t2026-12-14 17:00:00\t1\r\n";
        $response = $this->call('POST', '/iclock/cdata?SN=K45-SYNTHETIC&table=ATTLOG', [], [], [], [
            'CONTENT_TYPE' => 'text/plain',
            'REMOTE_ADDR' => '192.168.29.50',
        ], $payload);

        $response->assertOk()->assertContent("OK: 2\n");
        $files = $this->queueFiles();
        $this->assertCount(1, $files);
        $encrypted = file_get_contents(Storage::disk('biometric_private')->path($files[0]));
        $this->assertIsString($encrypted);
        $this->assertStringNotContainsString('PIN-100', $encrypted);
        $this->assertStringNotContainsString('2026-12-14', $encrypted);
        $entry = app(BiometricAdmsGatewayQueue::class)->readEntry(Storage::disk('biometric_private')->path($files[0]));
        $this->assertCount(2, $entry['records']);
    }

    public function test_queue_write_failure_returns_retryable_error_without_acknowledging_attlog(): void
    {
        $this->mock(BiometricAdmsGatewayQueue::class)
            ->shouldReceive('enqueue')
            ->once()
            ->andThrow(new RuntimeException('synthetic queue failure'));

        $this->call('POST', '/iclock/cdata?SN=K45-SYNTHETIC&table=ATTLOG', [], [], [], [
            'CONTENT_TYPE' => 'text/plain',
            'REMOTE_ADDR' => '192.168.29.50',
        ], "PIN-100\t2026-12-14 09:00:00\t0\r\n")
            ->assertStatus(500)
            ->assertContent("ERROR\n")
            ->assertDontSeeText('synthetic queue failure');
    }

    public function test_gateway_requires_a_configured_stamp_and_returns_only_allowlisted_protocol_responses(): void
    {
        $this->call('GET', '/iclock/cdata?SN=K45-SYNTHETIC', [], [], [], ['REMOTE_ADDR' => '192.168.29.50'])
            ->assertStatus(503)
            ->assertContent("ERROR\n");

        config()->set('biometric-adms-gateway.handshake_stamp', '0');
        $this->call('GET', '/iclock/cdata?SN=K45-SYNTHETIC&command=CLEAR%20LOG', [], [], [], ['REMOTE_ADDR' => '192.168.29.50'])
            ->assertOk()
            ->assertContent("GET OPTION FROM: K45-SYNTHETIC\r\nStamp=0\r\nTransFlag=TransData AttLog\r\nOK\r\n")
            ->assertDontSeeText('CLEAR');

        $this->get('/iclock/getrequest?SN=K45-SYNTHETIC&command=DELETE%20DATA')
            ->assertOk()->assertContent("OK\n");
        $this->post('/iclock/devicecmd?SN=K45-SYNTHETIC')
            ->assertOk()->assertContent("OK\n");
    }

    public function test_gateway_rejects_unlisted_sender_and_non_attendance_protocol_tables(): void
    {
        $this->call('POST', '/iclock/cdata?SN=K45-SYNTHETIC&table=ATTLOG', [], [], [], [
            'CONTENT_TYPE' => 'text/plain',
            'REMOTE_ADDR' => '192.168.29.51',
        ], "PIN-100\t2026-12-14 09:00:00\t0\r\n")
            ->assertNotFound();

        $this->call('POST', '/iclock/cdata?SN=K45-SYNTHETIC&table=USERINFO', [], [], [], [
            'CONTENT_TYPE' => 'text/plain',
            'REMOTE_ADDR' => '192.168.29.50',
        ], "PIN-100\tSensitive member payload\r\n")
            ->assertStatus(503)
            ->assertContent("ERROR\n");
        $this->assertSame([], $this->queueFiles());
    }

    public function test_encrypted_queue_splits_at_the_api_limit_and_deduplicates_replayed_payloads(): void
    {
        $records = [];
        for ($index = 0; $index < 501; $index++) {
            $records[] = $this->record('PIN-'.str_pad((string) $index, 4, '0', STR_PAD_LEFT), '2026-12-14 09:00:00');
        }

        $queue = app(BiometricAdmsGatewayQueue::class);
        $this->assertSame(501, $queue->enqueue('K45-SYNTHETIC', $records));
        $restartedQueue = new BiometricAdmsGatewayQueue;
        $this->assertSame(501, $restartedQueue->enqueue('K45-SYNTHETIC', $records));
        $this->assertCount(2, $this->queueFiles());
        $this->assertSame(2, $restartedQueue->status()['pending_batches']);
    }

    public function test_forwarder_removes_a_batch_only_after_the_api_accounts_for_every_record(): void
    {
        app(BiometricAdmsGatewayQueue::class)->enqueue('K45-SYNTHETIC', [$this->record('PIN-100', '2026-12-14 09:00:00')]);
        Http::fake([
            '*' => Http::response([
                'data' => [
                    'status' => 'completed_with_errors',
                    'records_seen' => 1,
                    'records_accepted' => 0,
                    'records_unmapped' => 0,
                    'records_duplicate' => 0,
                    'records_ambiguous' => 0,
                    'records_rejected' => 1,
                ],
            ], 200),
        ]);

        $result = app(BiometricAdmsGatewayForwarder::class)->forwardPending();

        $this->assertSame(['forwarded_batches' => 1, 'pending_batches' => 0, 'blocked' => false], $result);
        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://hrms.example/api/v1/device-ingestion/biometric/batches'
                && $request->hasHeader('Authorization', 'Bearer test-device-scoped-token')
                && preg_match('/\A[a-f0-9]{64}\z/', (string) $request->header('Idempotency-Key')[0]) === 1
                && count($request['records'] ?? []) === 1;
        });
    }

    public function test_network_failures_and_unaccounted_api_responses_keep_queue_entries(): void
    {
        app(BiometricAdmsGatewayQueue::class)->enqueue('K45-SYNTHETIC', [$this->record('PIN-100', '2026-12-14 09:00:00')]);
        Http::fake(['*' => Http::failedConnection('synthetic offline connection')]);

        $result = app(BiometricAdmsGatewayForwarder::class)->forwardPending();

        $this->assertSame(0, $result['forwarded_batches']);
        $this->assertSame(1, $result['pending_batches']);
        $this->assertTrue($result['blocked']);

        Http::fake(['*' => Http::response(['message' => 'credential revoked'], 401)]);
        $unauthorized = app(BiometricAdmsGatewayForwarder::class)->forwardPending();
        $this->assertSame(0, $unauthorized['forwarded_batches']);
        $this->assertSame(1, $unauthorized['pending_batches']);

        Http::fake(['*' => Http::response(['message' => 'incomplete'], 200)]);
        $unaccounted = app(BiometricAdmsGatewayForwarder::class)->forwardPending();
        $this->assertSame(0, $unaccounted['forwarded_batches']);
        $this->assertSame(1, $unaccounted['pending_batches']);

        config()->set('biometric-adms-gateway.api_endpoint', 'http://hrms.example/api/v1/device-ingestion/biometric/batches');
        $this->expectException(RuntimeException::class);
        app(BiometricAdmsGatewayForwarder::class)->forwardPending();
    }

    private function configureGateway(): void
    {
        config()->set('biometric-adms-gateway.enabled', true);
        config()->set('biometric-adms-gateway.serial_number', 'K45-SYNTHETIC');
        config()->set('biometric-adms-gateway.allowed_source_ips', ['192.168.29.50', '127.0.0.1']);
        config()->set('biometric-adms-gateway.handshake_stamp', null);
        config()->set('biometric-adms-gateway.source_timezone', 'Asia/Kolkata');
        config()->set('biometric-adms-gateway.api_endpoint', 'https://hrms.example/api/v1/device-ingestion/biometric/batches');
        config()->set('biometric-adms-gateway.api_token', 'test-device-scoped-token');
        config()->set('biometric-adms-gateway.records_per_batch', 500);
        config()->set('biometric-adms-gateway.max_batches_per_run', 20);
        Storage::fake('biometric_private');
    }

    private function queueFiles(): array
    {
        return array_values(array_filter(
            Storage::disk('biometric_private')->files('adms-queue'),
            static fn (string $path): bool => str_ends_with($path, '.queue'),
        ));
    }

    private function record(string $pin, string $timestamp): array
    {
        return [
            'source_record_id' => 'adms:'.$pin.':'.$timestamp.':0',
            'employee_identifier' => $pin,
            'timestamp' => $timestamp,
            'timezone' => 'Asia/Kolkata',
            'event_type' => 'check_in',
        ];
    }
}
