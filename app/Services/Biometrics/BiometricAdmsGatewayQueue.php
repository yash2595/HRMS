<?php

namespace App\Services\Biometrics;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class BiometricAdmsGatewayQueue
{
    /** @param list<array<string, mixed>> $records */
    public function enqueue(string $serialNumber, array $records): int
    {
        if ($serialNumber === '' || ! array_is_list($records)) {
            throw new RuntimeException('The ADMS batch is invalid.');
        }

        $persisted = 0;
        foreach (array_chunk($records, max(1, (int) config('biometric-adms-gateway.records_per_batch', 500))) as $batch) {
            $this->persistBatch($serialNumber, $batch);
            $persisted += count($batch);
        }

        return $persisted;
    }

    /** @return list<string> Absolute queue paths, ordered by durable file creation time. */
    public function pendingFiles(): array
    {
        $files = glob($this->directory().DIRECTORY_SEPARATOR.'*.queue') ?: [];
        usort($files, static fn (string $left, string $right): int => (filemtime($left) ?: 0) <=> (filemtime($right) ?: 0));

        return $files;
    }

    public function forwardLockPath(): string
    {
        return $this->directory().DIRECTORY_SEPARATOR.'.forward.lock';
    }

    /** @return array{serial_number: string, idempotency_key: string, records: list<array<string, mixed>>, queued_at: string} */
    public function readEntry(string $path): array
    {
        $filename = basename($path);
        if (preg_match('/\A[a-f0-9]{64}\.queue\z/', $filename) !== 1
            || dirname($path) !== $this->directory()) {
            throw new RuntimeException('The local queue entry is invalid.');
        }

        try {
            $contents = file_get_contents($path);
            if (! is_string($contents) || $contents === '') {
                throw new RuntimeException;
            }
            $decoded = json_decode(Crypt::decryptString($contents), true, 64, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new RuntimeException('The encrypted local queue entry could not be verified.');
        }

        if (! is_array($decoded)
            || ($decoded['version'] ?? null) !== 1
            || ! is_string($decoded['serial_number'] ?? null)
            || ! is_string($decoded['idempotency_key'] ?? null)
            || ! is_string($decoded['queued_at'] ?? null)
            || ! is_array($decoded['records'] ?? null)
            || ! array_is_list($decoded['records'])
            || ! hash_equals(substr($filename, 0, 64), $decoded['idempotency_key'])
            || $this->batchKey($decoded['serial_number'], $decoded['records']) !== $decoded['idempotency_key']) {
            throw new RuntimeException('The encrypted local queue entry failed integrity validation.');
        }

        return $decoded;
    }

    public function remove(string $path): bool
    {
        if (dirname($path) !== $this->directory() || preg_match('/\A[a-f0-9]{64}\.queue\z/', basename($path)) !== 1) {
            throw new RuntimeException('The local queue entry is invalid.');
        }

        return ! is_file($path) || unlink($path);
    }

    /** @return array{pending_batches: int, queued_bytes: int, oldest_queued_at: ?string} */
    public function status(): array
    {
        $files = $this->pendingFiles();
        $bytes = 0;
        foreach ($files as $path) {
            $bytes += (int) (filesize($path) ?: 0);
        }

        return [
            'pending_batches' => count($files),
            'queued_bytes' => $bytes,
            'oldest_queued_at' => $files === [] ? null : gmdate(DATE_ATOM, filemtime($files[0]) ?: time()),
        ];
    }

    private function persistBatch(string $serialNumber, array $records): void
    {
        $key = $this->batchKey($serialNumber, $records);
        $target = $this->directory().DIRECTORY_SEPARATOR.$key.'.queue';
        $lock = fopen($this->directory().DIRECTORY_SEPARATOR.'.queue.lock', 'c+b');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new RuntimeException('The local queue is temporarily unavailable.');
        }

        $temporary = $target.'.'.bin2hex(random_bytes(8)).'.tmp';
        try {
            if (is_file($target)) {
                $existing = $this->readEntry($target);
                if (! hash_equals($key, $existing['idempotency_key'])) {
                    throw new RuntimeException('The local queue entry conflicts with this batch.');
                }

                return;
            }

            $payload = json_encode([
                'version' => 1,
                'serial_number' => $serialNumber,
                'idempotency_key' => $key,
                'records' => $records,
                'queued_at' => gmdate(DATE_ATOM),
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $encrypted = Crypt::encryptString($payload);
            $handle = fopen($temporary, 'xb');
            if ($handle === false) {
                throw new RuntimeException('The encrypted local queue could not be written.');
            }

            try {
                $offset = 0;
                $length = strlen($encrypted);
                while ($offset < $length) {
                    $written = fwrite($handle, substr($encrypted, $offset));
                    if ($written === false || $written === 0) {
                        throw new RuntimeException('The encrypted local queue could not be written.');
                    }
                    $offset += $written;
                }
                if (! fflush($handle) || ! function_exists('fsync') || ! fsync($handle)) {
                    throw new RuntimeException('The encrypted local queue could not be made durable.');
                }
            } finally {
                fclose($handle);
            }

            if (DIRECTORY_SEPARATOR !== '\\') {
                @chmod($temporary, 0600);
            }
            if (! rename($temporary, $target)) {
                throw new RuntimeException('The encrypted local queue could not be finalized.');
            }
            if (DIRECTORY_SEPARATOR !== '\\') {
                @chmod($target, 0600);
            }
        } catch (Throwable $exception) {
            if (is_file($temporary)) {
                unlink($temporary);
            }
            throw $exception;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param list<array<string, mixed>> $records */
    private function batchKey(string $serialNumber, array $records): string
    {
        return hash('sha256', "adms-gateway-v1\0".$serialNumber."\0".json_encode($records, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function directory(): string
    {
        $diskName = (string) config('biometric-adms-gateway.queue_disk', 'biometric_private');
        $relativeDirectory = (string) config('biometric-adms-gateway.queue_directory', 'adms-queue');
        if ($relativeDirectory !== 'adms-queue') {
            throw new RuntimeException('The gateway queue path is invalid.');
        }

        $disk = Storage::disk($diskName);
        $disk->makeDirectory($relativeDirectory);
        $path = $disk->path($relativeDirectory);
        if (! is_dir($path) || ! is_writable($path)) {
            throw new RuntimeException('The private gateway queue directory is unavailable.');
        }
        if (DIRECTORY_SEPARATOR !== '\\') {
            @chmod($path, 0700);
        }

        return rtrim($path, DIRECTORY_SEPARATOR);
    }
}
