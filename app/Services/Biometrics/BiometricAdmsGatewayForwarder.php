<?php

namespace App\Services\Biometrics;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class BiometricAdmsGatewayForwarder
{
    public function __construct(private readonly BiometricAdmsGatewayQueue $queue) {}

    /** @return array{forwarded_batches: int, pending_batches: int, blocked: bool} */
    public function forwardPending(): array
    {
        if (! config('biometric-adms-gateway.enabled')) {
            return ['forwarded_batches' => 0, 'pending_batches' => 0, 'blocked' => false];
        }

        [$endpoint, $token] = $this->validatedConfiguration();
        $lockPath = $this->queue->forwardLockPath();
        $lock = fopen($lockPath, 'c+b');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }

            return [
                'forwarded_batches' => 0,
                'pending_batches' => $this->queue->status()['pending_batches'],
                'blocked' => false,
            ];
        }

        $forwarded = 0;
        $blocked = false;
        try {
            $limit = max(1, min((int) config('biometric-adms-gateway.max_batches_per_run', 20), 60));
            foreach (array_slice($this->queue->pendingFiles(), 0, $limit) as $path) {
                try {
                    $entry = $this->queue->readEntry($path);
                    $response = Http::withToken($token)
                        ->acceptJson()
                        ->withHeader('Idempotency-Key', $entry['idempotency_key'])
                        ->withOptions(['verify' => true, 'allow_redirects' => false])
                        ->connectTimeout(max(1, (int) config('biometric-adms-gateway.connect_timeout_seconds', 5)))
                        ->timeout(max(1, (int) config('biometric-adms-gateway.request_timeout_seconds', 15)))
                        ->post($endpoint, ['records' => $entry['records']]);

                    if (! $this->responseAccountsForEveryRecord($response->status(), $response->json('data'), count($entry['records']))) {
                        Log::warning('Biometric gateway batch was not confirmed by the HRMS API.', [
                            'batch_key' => $entry['idempotency_key'],
                            'http_status' => $response->status(),
                        ]);
                        $blocked = true;
                        break;
                    }

                    if (! $this->queue->remove($path)) {
                        Log::warning('Biometric gateway confirmed a batch but could not remove its local queue copy.', [
                            'batch_key' => $entry['idempotency_key'],
                        ]);
                        $blocked = true;
                        break;
                    }

                    $forwarded++;
                } catch (ConnectionException) {
                    Log::notice('Biometric gateway could not reach the HRMS API; the encrypted batch remains queued.');
                    $blocked = true;
                    break;
                } catch (Throwable $exception) {
                    Log::warning('Biometric gateway batch remains queued after a forwarding error.', [
                        'exception_type' => $exception::class,
                    ]);
                    $blocked = true;
                    break;
                }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return [
            'forwarded_batches' => $forwarded,
            'pending_batches' => $this->queue->status()['pending_batches'],
            'blocked' => $blocked,
        ];
    }

    private function responseAccountsForEveryRecord(int $httpStatus, mixed $data, int $recordCount): bool
    {
        if ($httpStatus < 200 || $httpStatus >= 300 || ! is_array($data)
            || ! in_array($data['status'] ?? null, ['completed', 'completed_with_errors'], true)
            || (int) ($data['records_seen'] ?? -1) !== $recordCount) {
            return false;
        }

        $accounted = 0;
        foreach (['records_accepted', 'records_unmapped', 'records_duplicate', 'records_ambiguous', 'records_rejected'] as $field) {
            if (! is_int($data[$field] ?? null) || $data[$field] < 0) {
                return false;
            }
            $accounted += $data[$field];
        }

        return $accounted === $recordCount;
    }

    /** @return array{string, string} */
    private function validatedConfiguration(): array
    {
        $endpoint = (string) config('biometric-adms-gateway.api_endpoint', '');
        $token = (string) config('biometric-adms-gateway.api_token', '');
        $parts = parse_url($endpoint);
        if (! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || ! is_string($parts['host'] ?? null)
            || array_key_exists('user', $parts)
            || array_key_exists('pass', $parts)
            || array_key_exists('query', $parts)
            || array_key_exists('fragment', $parts)
            || rtrim((string) ($parts['path'] ?? ''), '/') !== '/api/v1/device-ingestion/biometric/batches'
            || $token === ''
            || strlen($token) > 512
            || preg_match('/\s/', $token) === 1) {
            throw new RuntimeException('Secure biometric gateway API configuration is incomplete or invalid.');
        }

        return [$endpoint, $token];
    }
}
