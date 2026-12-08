<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

class VersionedCache
{
    /**
     * Fetch a version counter and payload in one cache round-trip.
     *
     * @return array{hit: bool, version: int, payload: mixed}
     */
    public static function get(string $versionKey, string $dataKey): array
    {
        $values = Cache::many([$versionKey, $dataKey]);
        $version = is_numeric($values[$versionKey] ?? null) ? (int) $values[$versionKey] : 0;
        $entry = $values[$dataKey] ?? null;

        if (is_array($entry) && (int) ($entry['v'] ?? -1) === $version && array_key_exists('p', $entry)) {
            return ['hit' => true, 'version' => $version, 'payload' => $entry['p']];
        }

        return ['hit' => false, 'version' => $version, 'payload' => null];
    }

    public static function put(string $dataKey, int $version, mixed $payload, int $ttlSeconds): void
    {
        Cache::put($dataKey, ['v' => $version, 'p' => $payload], $ttlSeconds);
    }

    public static function bump(string $versionKey): void
    {
        $next = Cache::increment($versionKey);
        if ($next === false || (int) $next < 1) {
            Cache::forever($versionKey, 1);
        }
    }
}
