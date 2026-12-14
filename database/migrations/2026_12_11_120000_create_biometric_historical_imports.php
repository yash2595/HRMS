<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('biometric_historical_imports', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('device_id')->constrained('biometric_devices', 'id', 'bio_hist_device_fk')->restrictOnDelete();
            $table->foreignId('issued_by_user_id')->constrained('users', 'id', 'bio_hist_issuer_fk')->restrictOnDelete();
            $table->string('original_filename', 255);
            $table->enum('source_format', ['csv', 'xlsx']);
            $table->char('source_sha256', 64)->charset('ascii')->collation('ascii_bin');
            $table->unsignedBigInteger('source_size_bytes');
            $table->enum('status', ['uploaded', 'queued', 'processing', 'failed', 'completed', 'completed_with_errors'])->default('uploaded');
            $table->unsignedInteger('total_records')->default(0);
            $table->unsignedInteger('records_processed')->default(0);
            $table->unsignedInteger('records_accepted')->default(0);
            $table->unsignedInteger('records_duplicate')->default(0);
            $table->unsignedInteger('records_unmapped')->default(0);
            $table->unsignedInteger('records_ambiguous')->default(0);
            $table->unsignedInteger('records_rejected')->default(0);
            $table->unsignedInteger('preview_invalid_rows')->default(0);
            $table->longText('encrypted_mapping_requirements')->nullable();
            $table->unsignedInteger('next_source_row')->nullable();
            $table->char('processing_token', 36)->charset('ascii')->collation('ascii_bin')->nullable();
            $table->dateTime('processing_lease_until', 6)->nullable();
            $table->unsignedSmallInteger('retry_count')->default(0);
            $table->string('last_error_code', 64)->nullable();
            $table->dateTime('confirmed_at', 6)->nullable();
            $table->dateTime('started_at', 6)->nullable();
            $table->dateTime('completed_at', 6)->nullable();
            $table->dateTime('source_retention_until', 6)->nullable();
            $table->timestamps(6);

            $table->index(['device_id', 'status', 'created_at'], 'bio_hist_device_status_idx');
            $table->index(['issued_by_user_id', 'created_at'], 'bio_hist_issuer_created_idx');
            $table->index(['status', 'processing_lease_until'], 'bio_hist_lease_idx');
            $table->index(['device_id', 'source_sha256'], 'bio_hist_checksum_idx');
        });

        Schema::create('biometric_historical_import_chunks', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->unsignedBigInteger('historical_import_id');
            $table->unsignedInteger('chunk_index');
            $table->longText('encrypted_payload')->charset('ascii')->collation('ascii_bin');
            $table->unsignedInteger('plaintext_bytes');
            $table->dateTime('created_at', 6)->useCurrent();

            $table->primary(['historical_import_id', 'chunk_index'], 'bio_hist_chunks_pk');
            $table->foreign('historical_import_id', 'bio_hist_chunks_import_fk')
                ->references('id')->on('biometric_historical_imports')->restrictOnDelete();
        });

        Schema::table('biometric_ingestion_batches', function (Blueprint $table): void {
            $table->foreignId('historical_import_id')->nullable()->after('issued_by_user_id')
                ->constrained('biometric_historical_imports', 'id', 'bio_batch_hist_import_fk')->restrictOnDelete();
            $table->index(['historical_import_id', 'status'], 'bio_batch_hist_status_idx');
        });
    }

    public function down(): void
    {
        $hasPreservedImports = Schema::hasTable('biometric_historical_imports')
            && DB::table('biometric_historical_imports')->exists();
        $hasPreservedChunks = Schema::hasTable('biometric_historical_import_chunks')
            && DB::table('biometric_historical_import_chunks')->exists();
        $hasLinkedBatches = Schema::hasTable('biometric_ingestion_batches')
            && Schema::hasColumn('biometric_ingestion_batches', 'historical_import_id')
            && DB::table('biometric_ingestion_batches')->whereNotNull('historical_import_id')->exists();

        if ($hasPreservedImports || $hasPreservedChunks || $hasLinkedBatches) {
            throw new RuntimeException('Export and reconcile historical biometric import evidence and source backups before rolling back this migration.');
        }

        Schema::table('biometric_ingestion_batches', function (Blueprint $table): void {
            $table->dropForeign('bio_batch_hist_import_fk');
            $table->dropIndex('bio_batch_hist_status_idx');
            $table->dropColumn('historical_import_id');
        });
        Schema::dropIfExists('biometric_historical_import_chunks');
        Schema::dropIfExists('biometric_historical_imports');
    }
};
