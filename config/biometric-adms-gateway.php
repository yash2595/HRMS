<?php

return [
    'enabled' => (bool) env('BIOMETRIC_ADMS_GATEWAY_ENABLED', false),
    'serial_number' => trim((string) env('BIOMETRIC_ADMS_GATEWAY_SERIAL_NUMBER', '')),
    'allowed_source_ips' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('BIOMETRIC_ADMS_GATEWAY_ALLOWED_SOURCE_IPS', '')),
    ))),
    // Leave blank until firmware-specific Stamp behavior is confirmed and separately approved.
    'handshake_stamp' => env('BIOMETRIC_ADMS_GATEWAY_HANDSHAKE_STAMP'),
    'source_timezone' => env('BIOMETRIC_ADMS_GATEWAY_TIMEZONE', 'Asia/Kolkata'),
    'queue_disk' => 'biometric_private',
    'queue_directory' => 'adms-queue',
    'api_endpoint' => trim((string) env('BIOMETRIC_ADMS_GATEWAY_API_ENDPOINT', '')),
    'api_token' => (string) env('BIOMETRIC_ADMS_GATEWAY_API_TOKEN', ''),
    'max_payload_bytes' => 52_428_800,
    'max_records_per_payload' => 20_000,
    'records_per_batch' => 500,
    'max_batches_per_run' => 20,
    'connect_timeout_seconds' => 5,
    'request_timeout_seconds' => 15,
];
