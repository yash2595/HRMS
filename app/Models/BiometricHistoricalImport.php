<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['device_id', 'issued_by_user_id', 'original_filename', 'source_format', 'source_sha256', 'source_size_bytes', 'status', 'total_records', 'records_processed', 'records_accepted', 'records_duplicate', 'records_unmapped', 'records_ambiguous', 'records_rejected', 'preview_invalid_rows', 'encrypted_mapping_requirements', 'next_source_row', 'processing_token', 'processing_lease_until', 'retry_count', 'last_error_code', 'confirmed_at', 'started_at', 'completed_at', 'source_retention_until'])]
class BiometricHistoricalImport extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'source_size_bytes' => 'integer',
            'total_records' => 'integer',
            'records_processed' => 'integer',
            'records_accepted' => 'integer',
            'records_duplicate' => 'integer',
            'records_unmapped' => 'integer',
            'records_ambiguous' => 'integer',
            'records_rejected' => 'integer',
            'preview_invalid_rows' => 'integer',
            'next_source_row' => 'integer',
            'retry_count' => 'integer',
            'processing_lease_until' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'source_retention_until' => 'immutable_datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(BiometricDevice::class, 'device_id');
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }

    public function batches(): HasMany
    {
        return $this->hasMany(BiometricIngestionBatch::class, 'historical_import_id');
    }
}
