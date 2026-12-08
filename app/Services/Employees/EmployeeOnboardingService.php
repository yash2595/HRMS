<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class EmployeeOnboardingService
{
    public function record(User $user): ?object
    {
        return DB::table('employee_onboarding_records')
            ->where('employee_id', $user->employee?->id)
            ->orderByDesc('submission_version')->first();
    }

    public function stage(User $user): string
    {
        if ($user->employee?->id === null) {
            return 'not_required';
        }
        $cacheKey = 'onboarding.stage.'.$user->getKey();
        $cacheTtl = app()->isProduction() ? 300 : 30;
        if (! app()->environment('testing')) {
            $cached = Cache::get($cacheKey);
            if (is_string($cached)) {
                return $cached;
            }
        }
        $record = $this->record($user);
        if ($record === null) {
            if (! app()->environment('testing')) {
                Cache::put($cacheKey, 'not_required', $cacheTtl);
            }

            return 'not_required';
        }
        if (in_array($record->status, ['approved', 'completed'], true)) {
            if (! app()->environment('testing')) {
                Cache::put($cacheKey, 'approved', $cacheTtl);
            }

            return 'approved';
        }
        if ($user->email_verified_at === null || $user->must_change_password) {
            return 'password_setup';
        }
        if ($record->status === 'submitted') {
            return 'hr_review';
        }
        if ($record->status === 'rejected') {
            return 'rejected';
        }
        if (in_array($record->status, ['draft', 'correction_required'], true)) {
            return 'profile_pending';
        }
        $now = CarbonImmutable::now('UTC');
        $policies = DB::table('policy_documents')->where('status', 'published')
            ->where('effective_from_utc', '<=', $now)
            ->where(fn ($q) => $q->whereNull('retired_at_utc')->orWhere('retired_at_utc', '>', $now))
            ->pluck('id');
        // Missing published requirements fail closed until HR configures content.
        if ($policies->isEmpty() || DB::table('employee_policy_acceptances')
            ->where('employee_id', $record->employee_id)->whereIn('policy_document_id', $policies)->count() !== $policies->count()) {
            return 'policies_pending';
        }
        $orientationService = app(OnboardingOrientationService::class);
        $requirements = $orientationService->activeRequirements();
        $version = $requirements['version'];
        $duration = $requirements['duration'];
        if ($version === '' || $duration < 1
            || ! DB::table('employee_orientation_video_progress')->where('employee_id', $record->employee_id)
                ->where('content_version', $version)->where('duration_seconds', $duration)
                ->where('tracking_state', 'server_tracked')
                ->where('watched_seconds', '>=', $duration)->whereNotNull('completed_at_utc')->exists()
            || ! $orientationService->isMediaAvailable()) {
            return 'orientation_pending';
        }

        return 'ready_for_review';
    }

    public function resetPassword(User $actor, string $currentPassword, string $newPassword): void
    {
        Validator::make(
            ['current_password' => $currentPassword, 'password' => $newPassword],
            [
                'current_password' => ['required', 'string'],
                'password' => ['required', 'string', 'max:255', Password::min(12)->mixedCase()->letters()->numbers()->symbols()],
            ],
        )->validate();

        DB::transaction(function () use ($actor, $currentPassword, $newPassword): void {
            $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->assertEligible($user);
            if (! Hash::check($currentPassword, $user->password)) {
                throw ValidationException::withMessages(['current_password' => 'The current password is incorrect.']);
            }
            $user->forceFill([
                'password' => Hash::make($newPassword),
                'must_change_password' => false,
                'temporary_password_expires_at' => null,
                'password_changed_at' => CarbonImmutable::now('UTC'),
                'remember_token' => Str::random(60),
            ])->save();
            $user->tokens()->delete();
            app(OrganizationAudit::class)->record($user, 'onboarding.password_reset', 'user', (int) $user->id);
        }, 3);
    }

    public function profileSubmitted(User $actor): void
    {
        $this->mutate($actor, function (object $record) use ($actor): void {
            if (! in_array($record->status, ['draft', 'correction_required'], true)) {
                throw ValidationException::withMessages(['stage' => 'Profile submission is not available at this stage.']);
            }
            app(OnboardingEmploymentClassificationService::class)->validateForProfileSubmission($actor);
            $details = $actor->employee->personalDetails;
            if ($details === null || ! $details->mobile_number) {
                throw ValidationException::withMessages(['profile' => 'Complete the required profile details first.']);
            }
            DB::table('employee_onboarding_records')->where('id', $record->id)
                ->update(['status' => 'in_progress', 'updated_at' => now('UTC')]);
        }, 'onboarding.profile_submitted');
    }

    public function submit(User $actor): void
    {
        $this->mutate($actor, function (object $record) use ($actor): void {
            if ($this->stage($actor) !== 'ready_for_review') {
                throw ValidationException::withMessages(['stage' => 'Complete the required onboarding stages first.']);
            }
            app(OnboardingEmploymentClassificationService::class)->validateForSubmission($actor);
            foreach ($actor->employee->educationRecords()->lockForUpdate()->pluck('id') as $educationId) {
                app(OnboardingEducationService::class)->validateForSubmission($actor, (int) $educationId);
            }
            app(EmployeeDocumentService::class)->assertRequirementsReady(
                Employee::query()->where('user_id', $actor->id)->firstOrFail(),
            );
            $submittedAt = now('UTC');
            DB::table('employee_onboarding_records')->where('id', $record->id)->update([
                'status' => 'submitted', 'submitted_at_utc' => $submittedAt,
                'reviewed_by_user_id' => null, 'reviewed_at_utc' => null, 'review_notes' => null,
                'updated_at' => $submittedAt,
            ]);
            $this->notifyReviewers($actor, (int) $actor->employee->id, $record, $submittedAt);
        }, 'onboarding.submitted');
    }

    public function review(User $actor, int $employeeId, string $decision, ?string $notes): void
    {
        Validator::make(['decision' => $decision, 'notes' => $notes], [
            'decision' => ['required', Rule::in(['approved', 'correction_required', 'rejected'])],
            'notes' => ['nullable', 'string', 'max:2000', 'required_unless:decision,approved'],
        ])->validate();
        DB::transaction(function () use ($actor, $employeeId, $decision, $notes): void {
            $reviewer = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->assertEligible($reviewer);
            Gate::forUser($reviewer)->authorize('provision', Employee::class);
            abort_unless(in_array(app(WorkspaceContext::class)->activeRoleName($reviewer), ['HR', 'Admin'], true), 403);
            abort_if((int) $reviewer->employee?->id === $employeeId, 403);
            abort_unless(app(EmployeeScopedAuthorization::class)->containsEmployee(
                $reviewer, 'employees.provision', $employeeId, ['organization']), 404);
            $target = Employee::query()->whereKey($employeeId)->lockForUpdate()->firstOrFail();
            $targetUser = User::query()->whereKey($target->user_id)->lockForUpdate()->firstOrFail();
            abort_unless($targetUser->canCompleteAuthentication(), 422);
            $record = DB::table('employee_onboarding_records')->where('employee_id', $employeeId)
                ->orderByDesc('submission_version')->lockForUpdate()->first();
            if ($record === null || $record->status !== 'submitted') {
                throw ValidationException::withMessages(['stage' => 'Only submitted onboarding can be reviewed.']);
            }
            // Recheck live requirements before approving; newly published content cannot be bypassed.
            if ($decision === 'approved') {
                DB::table('employee_onboarding_records')->where('id', $record->id)->update(['status' => 'in_progress']);
                if ($this->stage($target->user) !== 'ready_for_review') {
                    throw ValidationException::withMessages(['stage' => 'Current onboarding requirements are incomplete.']);
                }
                app(OnboardingEmploymentClassificationService::class)->validateForReview($target);
                app(OnboardingEducationService::class)->validateForReview($reviewer, $target);
                app(EmployeeDocumentService::class)->assertRequirementsReady($target);
            }
            DB::table('employee_onboarding_records')->where('id', $record->id)->update([
                'status' => $decision, 'reviewed_by_user_id' => $reviewer->id,
                'reviewed_at_utc' => now('UTC'), 'review_notes' => $notes, 'updated_at' => now('UTC'),
            ]);
            app(OrganizationAudit::class)->record($reviewer, 'onboarding.'.$decision, 'employee', $employeeId);
            if (in_array($decision, ['correction_required', 'rejected'], true)) {
                app(NotificationPublisher::class)->publish(
                    (int) $targetUser->id, 'onboarding.'.$decision, 'onboarding', 'employee', $employeeId,
                    'Onboarding review update', 'Your onboarding was reviewed. Sign in to see the requested next steps.',
                    'onboarding-'.$record->submission_version.'-'.$decision,
                );
            }
        }, 3);
    }

    public function reviewQueue(User $actor, int $perPage = 20): LengthAwarePaginator
    {
        $reviewer = User::query()->findOrFail($actor->id);
        $this->assertEligible($reviewer);
        Gate::forUser($reviewer)->authorize('provision', Employee::class);
        abort_unless(in_array(app(WorkspaceContext::class)->activeRoleName($reviewer), ['HR', 'Admin'], true), 403);
        $employeeIds = app(EmployeeScopedAuthorization::class)
            ->employees($reviewer, 'employees.provision', ['organization'])->select('employees.id');

        return DB::table('employee_onboarding_records as onboarding')
            ->join('employees', 'employees.id', '=', 'onboarding.employee_id')
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->whereIn('employees.id', $employeeIds)
            ->where('employees.user_id', '<>', $reviewer->id)
            ->where('users.account_status', 'active')->whereNull('users.deleted_at')
            ->where('onboarding.status', 'submitted')
            ->whereRaw('onboarding.submission_version = (SELECT MAX(current_records.submission_version) FROM employee_onboarding_records AS current_records WHERE current_records.employee_id = onboarding.employee_id)')
            ->orderBy('onboarding.submitted_at_utc')->orderBy('employees.id')
            ->select([
                'employees.id as employee_id', 'employees.employee_number', 'users.name as employee_name',
                'onboarding.submission_version', 'onboarding.submitted_at_utc',
            ])
            ->paginate(min(max($perPage, 1), 100));
    }

    public function reviewDetails(User $actor, int $employeeId): array
    {
        $reviewer = User::query()->with('employee')->findOrFail($actor->getKey());
        $this->assertEligible($reviewer);
        Gate::forUser($reviewer)->authorize('provision', Employee::class);
        abort_unless(in_array(app(WorkspaceContext::class)->activeRoleName($reviewer), ['HR', 'Admin'], true), 403);
        abort_if((int) $reviewer->employee?->id === $employeeId, 403);
        abort_unless(app(EmployeeScopedAuthorization::class)->containsEmployee(
            $reviewer, 'employees.provision', $employeeId, ['organization'],
        ), 404);

        $employee = Employee::query()->with([
            'user:id,name,email,account_status,deleted_at', 'personalDetails', 'addresses',
            'emergencyContacts', 'educationRecords', 'employmentHistory', 'documents',
        ])->whereKey($employeeId)->firstOrFail();
        abort_if($employee->archived_at !== null || $employee->status !== 'active'
            || $employee->user === null || $employee->user->account_status !== 'active'
            || $employee->user->deleted_at !== null, 404);

        $onboarding = DB::table('employee_onboarding_records')->where('employee_id', $employeeId)
            ->orderByDesc('submission_version')->first();
        abort_unless($onboarding !== null && $onboarding->status === 'submitted', 404);

        $documents = $employee->documents->filter(fn ($document): bool => Gate::forUser($reviewer)
            ->allows('download', [$document, $employee]))->map(static fn ($document): array => [
                'id' => (int) $document->id,
                'document_type' => $document->document_type,
                'verification_status' => $document->verification_status,
                'employment_history_id' => $document->employment_history_id === null ? null : (int) $document->employment_history_id,
                'employment_evidence_period' => $document->employment_evidence_period?->toDateString(),
                'size_bytes' => (int) $document->size_bytes,
                'uploaded_at_utc' => $document->uploaded_at_utc,
            ])->values()->all();

        $policyAcceptances = DB::table('employee_policy_acceptances as acceptance')
            ->join('policy_documents as policy', 'policy.id', '=', 'acceptance.policy_document_id')
            ->where('acceptance.employee_id', $employeeId)
            ->orderBy('policy.policy_type')->orderBy('policy.version')
            ->get(['policy.policy_type', 'policy.version', 'acceptance.accepted_at_utc'])
            ->map(static fn ($row): array => [
                'policy_type' => $row->policy_type, 'version' => $row->version,
                'accepted_at_utc' => $row->accepted_at_utc,
            ])->all();

        $orientationVersion = (string) config('onboarding.orientation_version', '');
        $orientation = DB::table('employee_orientation_video_progress')->where('employee_id', $employeeId)
            ->where('content_version', $orientationVersion)->first([
                'content_version', 'duration_seconds', 'watched_seconds', 'completed_at_utc', 'tracking_state',
            ]);

        return [
            'employee' => [
                'id' => (int) $employee->id,
                'employee_number' => $employee->employee_number,
                'name' => $employee->user->name,
                'official_email' => $employee->user->email,
                'joining_date' => $employee->employment_started_at?->toDateString(),
                'employment_category' => $employee->employment_category,
                'declared_experience_years' => $employee->declared_experience_years,
                'declared_experience_months' => $employee->declared_experience_months,
                'previous_employer_count' => $employee->previous_employer_count,
            ],
            'submission' => [
                'version' => (int) $onboarding->submission_version,
                'submitted_at_utc' => $onboarding->submitted_at_utc,
            ],
            'personal_information' => $employee->personalDetails?->only([
                'father_name', 'mother_name', 'date_of_birth', 'gender', 'personal_email', 'mobile_number', 'alternate_number',
            ]),
            'addresses' => $employee->addresses->whereNull('effective_to')->map(static fn ($address): array => $address->only([
                'address_type', 'line_1', 'line_2', 'locality', 'city', 'district', 'state', 'postal_code', 'country_code', 'proof_document_id',
            ]))->values()->all(),
            'emergency_contacts' => $employee->emergencyContacts->whereNull('effective_to')->map(static fn ($contact): array => $contact->only([
                'contact_name', 'relationship', 'phone_number', 'alternate_phone_number', 'is_primary',
            ]))->values()->all(),
            'education_records' => $employee->educationRecords->map(static fn ($record): array => $record->only([
                'id', 'qualification', 'course', 'institution', 'board_or_university', 'passing_year', 'score_type',
                'score_value', 'score_max', 'specialization', 'qualification_status', 'verification_status',
                'certificate_document_id', 'marksheet_document_id',
            ]))->values()->all(),
            'employment_history' => $employee->employmentHistory->map(static fn ($record): array => $record->only([
                'id', 'company_name', 'company_address', 'joined_on', 'left_on', 'designation', 'department',
                'reporting_manager_name', 'experience_kind', 'onboarding_sort_order',
            ]))->values()->all(),
            'documents' => $documents,
            'policy_acceptances' => $policyAcceptances,
            'orientation' => $orientation === null ? null : (array) $orientation,
        ];
    }

    private function notifyReviewers(User $employeeUser, int $employeeId, object $record, \DateTimeInterface $submittedAt): void
    {
        $reviewerIds = User::query()->where('users.account_status', 'active')->whereNull('users.deleted_at')
            ->where('users.id', '<>', $employeeUser->id)
            ->whereHas('roles', static fn ($roles) => $roles
                ->whereIn('name', ['HR', 'Admin'])->where('guard_name', 'web')
                ->whereHas('permissions', static fn ($permissions) => $permissions->where('name', 'employees.provision')))
            ->orderBy('users.id')->pluck('users.id');
        $publisher = app(NotificationPublisher::class);
        $occurrence = 'onboarding-'.$record->submission_version.'-'.$submittedAt->format('YmdHis.u');

        foreach ($reviewerIds as $reviewerId) {
            $publisher->publish(
                (int) $reviewerId, 'onboarding.submitted', 'onboarding', 'employee', $employeeId,
                'Onboarding ready for review', 'An employee submitted onboarding for review. Open Onboarding to review the form and documents.',
                $occurrence, 'employees.provision',
            );
        }
    }

    private function mutate(User $actor, \Closure $operation, string $action): void
    {
        DB::transaction(function () use ($actor, $operation, $action): void {
            $employee = Employee::query()->where('user_id', $actor->id)->lockForUpdate()->firstOrFail();
            $current = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->assertEligible($current);
            $record = DB::table('employee_onboarding_records')->where('employee_id', $employee->getKey())
                ->orderByDesc('submission_version')->lockForUpdate()->first();
            abort_if($record === null, 404);
            $operation($record);
            app(OrganizationAudit::class)->record($current, $action, 'employee', (int) $record->employee_id);
        }, 3);
    }

    private function assertEligible(User $actor): void
    {
        abort_unless($actor->canAuthenticate() || app(MfaSessionVerifier::class)->currentSessionMatches($actor), 403);
    }
}
