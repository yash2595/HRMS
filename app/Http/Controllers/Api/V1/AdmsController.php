<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BiometricDevice;
use App\Models\BiometricIngestionBatch;
use App\Services\Biometrics\BiometricAdmsGatewayQueue;
use App\Services\Biometrics\BiometricIngestionService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

class AdmsController extends Controller
{
    public function handshake(Request $request): Response
    {
        try {
            return $this->receiveHandshake($request);
        } catch (Throwable $exception) {
            return $this->protocolFailure('ADMS handshake failed.', $exception);
        }
    }

    private function receiveHandshake(Request $request): Response
    {
        $sn = trim((string) $request->query('SN', ''));
        if (config('biometric-adms-gateway.enabled')) {
            return $this->gatewayHandshake($request, $sn);
        }

        $device = $this->findActiveDevice($sn);
        if ($device === null) {
            return $this->unknownDeviceResponse();
        }

        $device->forceFill(['last_seen_at' => CarbonImmutable::now('UTC')])->save();

        $body = implode("\r\n", [
            "GET OPTION FROM: {$device->serial_number}",
            'Stamp='.$this->latestAdmsStamp($device),
            'TransFlag=TransData AttLog',
            'OK',
        ])."\r\n";

        return response($body, 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public function cdata(Request $request, BiometricAdmsGatewayQueue $gatewayQueue): Response
    {
        try {
            return $this->receiveCdata($request, $gatewayQueue);
        } catch (Throwable $exception) {
            return $this->protocolFailure('ADMS attendance payload was not acknowledged.', $exception);
        }
    }

    private function receiveCdata(Request $request, BiometricAdmsGatewayQueue $gatewayQueue): Response
    {
        $sn = trim((string) $request->query('SN', ''));
        if (config('biometric-adms-gateway.enabled')) {
            return $this->receiveGatewayCdata($request, $gatewayQueue, $sn);
        }

        $device = $this->findActiveDevice($sn);
        if ($device === null) {
            return $this->unknownDeviceResponse();
        }

        $now = CarbonImmutable::now('UTC');
        $device->forceFill(['last_seen_at' => $now])->save();

        $table = strtoupper(trim((string) $request->query('table', 'ATTLOG')));
        if ($table !== 'ATTLOG') {
            return response("ERROR\n", 503, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        return $this->ingestAttendancePayload($request, $device, app(BiometricIngestionService::class), $sn, $table, $now);
    }

    public function getrequest(Request $request): Response
    {
        try {
            return $this->receiveGetRequest($request);
        } catch (Throwable $exception) {
            return $this->protocolFailure('ADMS command poll failed.', $exception);
        }
    }

    private function receiveGetRequest(Request $request): Response
    {
        $sn = trim((string) $request->query('SN', ''));
        if (config('biometric-adms-gateway.enabled')) {
            return $this->gatewayRequestAllowed($request, $sn) ? $this->emptyCommandResponse() : $this->unknownDeviceResponse();
        }

        $device = $this->findActiveDevice($sn);
        if ($device === null) {
            return $this->unknownDeviceResponse();
        }

        $device->forceFill(['last_seen_at' => CarbonImmutable::now('UTC')])->save();

        return $this->emptyCommandResponse();
    }

    public function devicecmd(Request $request): Response
    {
        try {
            return $this->receiveDeviceCommandResult($request);
        } catch (Throwable $exception) {
            return $this->protocolFailure('ADMS command result was not acknowledged.', $exception);
        }
    }

    private function receiveDeviceCommandResult(Request $request): Response
    {
        $sn = trim((string) $request->query('SN', ''));
        if (config('biometric-adms-gateway.enabled')) {
            return $this->gatewayRequestAllowed($request, $sn) ? $this->emptyCommandResponse() : $this->unknownDeviceResponse();
        }

        $device = $this->findActiveDevice($sn);
        if ($device === null) {
            return $this->unknownDeviceResponse();
        }

        $device->forceFill(['last_seen_at' => CarbonImmutable::now('UTC')])->save();

        return $this->emptyCommandResponse();
    }

    private function ingestAttendancePayload(Request $request, BiometricDevice $device, BiometricIngestionService $ingestion, string $serialNumber, string $table, CarbonImmutable $now): Response
    {
        $rawBody = (string) $request->getContent();
        $records = $this->parseAttendancePayload($rawBody, $device->source_timezone ?: config('app.business_timezone', 'Asia/Kolkata'));

        if ($records === []) {
            return response("OK: 0\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $chunks = array_chunk($records, 500);
        $lastChunkIndex = count($chunks) - 1;
        $stamp = $request->query('Stamp');
        $checkpointAfter = is_string($stamp) && preg_match('/\A\d{1,20}\z/', $stamp) === 1
            ? 'adms:'.$stamp
            : null;

        foreach ($chunks as $chunkIndex => $chunk) {
            $idempotencyKey = hash('sha256', "{$serialNumber}|{$table}|{$chunkIndex}|{$rawBody}");
            $batch = $ingestion->ingestAutomaticBatch(
                (int) $device->getKey(),
                $idempotencyKey,
                $chunk,
                null,
                $chunkIndex === $lastChunkIndex ? $checkpointAfter : null,
            );

            if (! in_array($batch->status, ['completed', 'completed_with_errors'], true)) {
                return response("ERROR\n", 503, ['Content-Type' => 'text/plain; charset=utf-8']);
            }
        }

        $device->forceFill(['last_synced_at' => $now])->save();

        return response('OK: '.count($records)."\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    private function gatewayHandshake(Request $request, string $serialNumber): Response
    {
        if (! $this->gatewayRequestAllowed($request, $serialNumber)) {
            return $this->unknownDeviceResponse();
        }

        $stamp = config('biometric-adms-gateway.handshake_stamp');
        if (! is_string($stamp) || preg_match('/\A\d{1,20}\z/', $stamp) !== 1) {
            return response("ERROR\n", 503, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $body = implode("\r\n", [
            "GET OPTION FROM: {$serialNumber}",
            'Stamp='.$stamp,
            'TransFlag=TransData AttLog',
            'OK',
        ])."\r\n";

        return response($body, 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    private function receiveGatewayCdata(Request $request, BiometricAdmsGatewayQueue $queue, string $serialNumber): Response
    {
        if (! $this->gatewayRequestAllowed($request, $serialNumber)) {
            return $this->unknownDeviceResponse();
        }

        if (strtoupper(trim((string) $request->query('table', 'ATTLOG'))) !== 'ATTLOG') {
            return response("ERROR\n", 503, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $rawBody = (string) $request->getContent();
        if (strlen($rawBody) > (int) config('biometric-adms-gateway.max_payload_bytes', 52_428_800)) {
            return response("ERROR\n", 413, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        try {
            $records = $this->parseAttendancePayload(
                $rawBody,
                (string) config('biometric-adms-gateway.source_timezone', 'Asia/Kolkata'),
                (int) config('biometric-adms-gateway.max_records_per_payload', 20_000),
            );
        } catch (\LengthException) {
            return response("ERROR\n", 413, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        if ($records === []) {
            return response("OK: 0\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $persisted = $queue->enqueue($serialNumber, $records);
        if ($persisted !== count($records)) {
            return response("ERROR\n", 503, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        return response('OK: '.count($records)."\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /** @return list<array<string, string|null>> */
    private function parseAttendancePayload(string $rawBody, string $timezone, ?int $maxRecords = null): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $rawBody) ?: [];
        $records = [];

        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }

            $parts = explode("\t", $line);
            if ($maxRecords !== null && count($records) >= $maxRecords) {
                throw new \LengthException('The ADMS payload exceeds the configured record limit.');
            }
            $pin = trim((string) ($parts[0] ?? ''));
            $timestamp = trim((string) ($parts[1] ?? ''));
            $statusCode = trim((string) ($parts[2] ?? ''));
            $eventType = match ($statusCode) {
                '0', '4' => 'check_in',
                '1', '5' => 'check_out',
                '2' => 'break_out',
                '3' => 'break_in',
                default => '',
            };

            $records[] = [
                'source_record_id' => $pin !== '' && $timestamp !== ''
                    ? substr("adms:{$pin}:{$timestamp}:{$statusCode}", 0, 191)
                    : null,
                'employee_identifier' => $pin,
                'timestamp' => $timestamp,
                'timezone' => $timezone,
                'event_type' => $eventType,
            ];
        }

        return $records;
    }

    private function gatewayRequestAllowed(Request $request, string $serialNumber): bool
    {
        $configuredSerial = (string) config('biometric-adms-gateway.serial_number', '');
        $sourceIp = (string) $request->server->get('REMOTE_ADDR', '');
        $allowedIps = config('biometric-adms-gateway.allowed_source_ips', []);
        if (! config('biometric-adms-gateway.enabled')
            || $configuredSerial === ''
            || $serialNumber === ''
            || strlen($configuredSerial) > 128
            || strlen($serialNumber) > 128
            || preg_match('/\A[ -~]{1,128}\z/', $configuredSerial) !== 1
            || ! hash_equals($configuredSerial, $serialNumber)
            || filter_var($sourceIp, FILTER_VALIDATE_IP) === false
            || ! is_array($allowedIps)
            || $allowedIps === []) {
            return false;
        }

        foreach ($allowedIps as $allowedIp) {
            if (! is_string($allowedIp) || filter_var($allowedIp, FILTER_VALIDATE_IP) === false) {
                return false;
            }
        }

        return in_array($sourceIp, $allowedIps, true);
    }

    private function emptyCommandResponse(): Response
    {
        return response("OK\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    private function latestAdmsStamp(BiometricDevice $device): string
    {
        $stamp = BiometricIngestionBatch::query()
            ->where('device_id', $device->getKey())
            ->whereIn('status', ['completed', 'completed_with_errors'])
            ->where('checkpoint_after', 'like', 'adms:%')
            ->selectRaw('MAX(CAST(SUBSTRING(checkpoint_after, 6) AS DECIMAL(20, 0))) AS latest_stamp')
            ->value('latest_stamp');

        if (is_int($stamp) && $stamp >= 0) {
            return (string) $stamp;
        }

        return is_string($stamp) && ctype_digit($stamp) ? $stamp : '0';
    }

    private function unknownDeviceResponse(): Response
    {
        return response("UNKNOWN DEVICE\n", 404, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    private function protocolFailure(string $message, Throwable $exception): Response
    {
        Log::warning($message, ['exception_type' => $exception::class]);

        return response("ERROR\n", 500, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    private function findActiveDevice(string $serialNumber): ?BiometricDevice
    {
        if (! app()->environment('local', 'testing') || $serialNumber === '' || strlen($serialNumber) > 128) {
            return null;
        }

        $devices = BiometricDevice::query()
            ->where('serial_number', $serialNumber)
            ->where('status', 'active')
            ->whereNull('archived_at')
            ->limit(2)
            ->get();

        return $devices->count() === 1 ? $devices->first() : null;
    }
}
