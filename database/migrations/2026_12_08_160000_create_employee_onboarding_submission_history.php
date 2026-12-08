<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL commits CREATE TABLE before Laravel records the migration row.
        // A prior interrupted startup can therefore leave the table in place
        // while this migration is still pending. Treat that state as complete.
        if (Schema::hasTable('employee_onboarding_submission_history')) {
            return;
        }

        Schema::create('employee_onboarding_submission_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('employee_onboarding_record_id')->constrained('employee_onboarding_records')->restrictOnDelete();
            $table->unsignedSmallInteger('submission_version');
            $table->enum('status', ['submitted', 'approved', 'correction_required', 'rejected'])->default('submitted');
            $table->dateTime('submitted_at_utc', 6);
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('reviewed_at_utc', 6)->nullable();
            $table->text('review_notes')->nullable();
            $table->json('snapshot');
            $table->timestamps(6);

            $table->unique(['employee_id', 'submission_version'], 'onboarding_submission_employee_version_unique');
            $table->index(['status', 'submitted_at_utc'], 'onboarding_submission_review_queue_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_onboarding_submission_history');
    }
};
