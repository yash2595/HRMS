<?php

return [
    'max_file_bytes' => min((int) env('BIOMETRIC_HISTORICAL_IMPORT_MAX_BYTES', 6291456), 6291456),
    'max_records' => (int) env('BIOMETRIC_HISTORICAL_IMPORT_MAX_RECORDS', 20000),
    'max_scanned_rows' => (int) env('BIOMETRIC_HISTORICAL_IMPORT_MAX_SCANNED_ROWS', 30000),
    'batch_size' => (int) env('BIOMETRIC_HISTORICAL_IMPORT_BATCH_SIZE', 500),
    'chunk_bytes' => (int) env('BIOMETRIC_HISTORICAL_IMPORT_CHUNK_BYTES', 262144),
    'processing_lease_seconds' => (int) env('BIOMETRIC_HISTORICAL_IMPORT_LEASE_SECONDS', 900),
    // Source files are retained indefinitely by default; cleanup is not automatic.
    'source_retention_days' => (int) env('BIOMETRIC_HISTORICAL_IMPORT_RETENTION_DAYS', 0),
];
