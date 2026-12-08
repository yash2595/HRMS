<?php

namespace App\Support;

final class SmtpConfiguration
{
    public static function scheme(?string $scheme, ?string $legacyEncryption, int $port): ?string
    {
        $port = max(0, $port);
        $candidates = [$scheme, $legacyEncryption];

        foreach ($candidates as $candidate) {
            $value = strtolower(trim((string) $candidate));
            if ($value === '' || in_array($value, ['null', 'none'], true)) {
                continue;
            }

            if ($port === 465 || in_array($value, ['ssl', 'smtps', 'ssl/tls'], true)) {
                return 'smtps';
            }
            if (in_array($value, ['smtp', 'tls', 'starttls'], true)) {
                return 'smtp';
            }
        }

        return $port === 465 ? 'smtps' : null;
    }

    public static function senderAddress(?string $configuredAddress, ?string $smtpUsername): string
    {
        $configuredAddress = trim((string) $configuredAddress);
        $smtpUsername = trim((string) $smtpUsername);

        if ($configuredAddress === '' || in_array(strtolower($configuredAddress), [
            'hello@example.com',
            'mail@example.com',
            'your-email@example.com',
        ], true)) {
            return $smtpUsername !== '' ? $smtpUsername : 'hello@example.com';
        }

        return $configuredAddress;
    }
}
