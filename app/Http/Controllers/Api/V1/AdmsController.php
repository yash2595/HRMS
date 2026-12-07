<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BiometricDevice;
use App\Services\Biometrics\BiometricIngestionService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AdmsController extends Controller
{
    public function handshake(Request $request): Response
    {
        $sn = trim((string) $request->query('SN', ''));
        $device = $this->findActiveDevice($sn);
        if ($device === null) {
            return response("UNKNOWN DEVICE\n", 404, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $device->forceFill(['last_seen_at' => CarbonImmutable::now('UTC')])->save();

        $body = implode("\r\n", [
            "GET OPTION FROM: {$device->serial_number}",
            'Stamp=0',
            'OpStamp=0',
            'PhotoStamp=0',
            'ErrorDelay=30',
            'Delay=10',
            'TransTimes=00:00;14:05',
            'TransInterval=1',
            'TransFlag=TransData AttLog OpLog',
            'TimeZone=330',
            'Realtime=1',
            'Encrypt=0',
            'OK',
        ])."\r\n";

        return response($body, 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public function cdata(Request $request, BiometricIngestionService $ingestion): Response
    {
        $sn = trim((string) $request->query('SN', ''));
        $device = $this->findActiveDevice($sn);
        if ($device === null) {
            return response("UNKNOWN DEVICE\n", 404, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $now = CarbonImmutable::now('UTC');
        $device->forceFill(['last_seen_at' => $now])->save();

        $table = strtoupper(trim((string) $request->query('table', 'ATTLOG')));
        if ($table !== 'ATTLOG') {
            return response("OK\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $rawBody = (string) $request->getContent();
        $lines = preg_split('/\r\n|\r|\n/', trim($rawBody)) ?: [];
        $records = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            $parts = explode("\t", $trimmed);
            $pin = trim((string) ($parts[0] ?? ''));
            $timestamp = trim((string) ($parts[1] ?? ''));
            $statusCode = trim((string) ($parts[2] ?? '0'));

            if ($pin === '' || $timestamp === '') {
                continue;
            }

            $eventType = match ($statusCode) {
                '0', '4' => 'check_in',
                '1', '5' => 'check_out',
                '2' => 'break_out',
                '3' => 'break_in',
                default => 'punch',
            };

            $records[] = [
                'source_record_id' => substr("adms:{$pin}:{$timestamp}:{$statusCode}", 0, 191),
                'employee_identifier' => $pin,
                'timestamp' => $timestamp,
                'timezone' => $device->source_timezone ?: config('app.business_timezone', 'Asia/Kolkata'),
                'event_type' => $eventType,
            ];
        }

        if ($records === []) {
            return response("OK: 0\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        foreach (array_chunk($records, 500) as $chunkIndex => $chunk) {
            $idempotencyKey = hash('sha256', "{$sn}|{$table}|{$chunkIndex}|{$rawBody}");
            $ingestion->ingestAutomaticBatch((int) $device->getKey(), $idempotencyKey, $chunk);
        }

        $device->forceFill(['last_synced_at' => $now])->save();

        return response('OK: '.count($records)."\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public function getrequest(Request $request): Response
    {
        $sn = trim((string) $request->query('SN', ''));
        $device = $this->findActiveDevice($sn);
        if ($device !== null) {
            $device->forceFill(['last_seen_at' => CarbonImmutable::now('UTC')])->save();
        }

        return response("OK\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public function devicecmd(Request $request): Response
    {
        $sn = trim((string) $request->query('SN', ''));
        $device = $this->findActiveDevice($sn);
        if ($device !== null) {
            $device->forceFill(['last_seen_at' => CarbonImmutable::now('UTC')])->save();
        }

        return response("OK\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    private function findActiveDevice(string $serialNumber): ?BiometricDevice
    {
        if ($serialNumber === '' || strlen($serialNumber) > 128) {
            return null;
        }

        return BiometricDevice::query()
            ->where('serial_number', $serialNumber)
            ->where('status', 'active')
            ->whereNull('archived_at')
            ->first();
    }
}
