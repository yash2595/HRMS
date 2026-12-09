<?php

namespace App\Services\Attendance;

use App\Models\AttendanceDay;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\NotificationPublisher;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class AttendanceReconciliationService
{
    private const MANAGED_EXCEPTION_CODES = [
        'BIOMETRIC_missing',
        'BIOMETRIC_partial',
        'SYSTEM_LOGIN_LOGOUT_missing',
        'SYSTEM_LOGIN_LOGOUT_partial',
        'WORK_SESSION_missing',
        'WORK_SESSION_partial',
        'TCR_missing',
        'TCR_pending',
    ];

    public function __construct(
        private readonly EmployeeScopedAuthorization $authorization,
        private readonly AttendanceScheduleContextResolver $scheduleContext,
        private readonly TcrAttendanceEvidenceReader $tcrEvidence,
        private readonly OrganizationAudit $audit,
    ) {}

    public function reconcile(User $actor, int $attendanceDayId): object
    {
        abort_unless($this->authorization->hasPermission($actor, 'attendance.reconciliation.run'), 403);
        abort_unless($this->authorization->hasPermission($actor, 'attendance.history.view.all'), 403);

        return DB::transaction(function () use ($actor, $attendanceDayId): object {
            $identity = AttendanceDay::query()->whereKey($attendanceDayId)->firstOrFail();
            if (DB::table('employees')->where('id', $identity->employee_id)->lockForUpdate()->first(['id']) === null) {
                throw new ConflictHttpException('The attendance employee is no longer available.');
            }
            $day = AttendanceDay::query()->whereKey($attendanceDayId)->lockForUpdate()->firstOrFail();

            if (! $this->authorization->containsEmployee(
                $actor,
                'attendance.history.view.all',
                (int) $day->employee_id,
                ['organization'],
            )) {
                throw new ConflictHttpException('The active workspace is not authorized to reconcile this attendance day.');
            }

            $schedule = $this->scheduleContext->forDay($day);
            [$rangeStart, $rangeEnd] = $this->punchRange($day, $schedule);
            $punchQuery = DB::table('biometric_attendance_punches')
                ->where('employee_id', $day->employee_id)
                ->where('occurred_at_utc', '>=', $rangeStart)
                ->where('occurred_at_utc', '<', $rangeEnd);
            $punchCount = (clone $punchQuery)->count();
            $linkedPunchCount = (clone $punchQuery)->whereExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('attendance_sessions')
                    ->where(function ($link): void {
                        $link->whereColumn('attendance_sessions.check_in_punch_id', 'biometric_attendance_punches.id')
                            ->orWhereColumn('attendance_sessions.check_out_punch_id', 'biometric_attendance_punches.id');
                    });
            })->count();

            $biometricStatus = $punchCount === 0
                ? 'missing'
                : ($linkedPunchCount === $punchCount ? 'present' : 'partial');

            $sessions = DB::table('attendance_sessions')
                ->where('attendance_day_id', $day->getKey())
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['check_in_at_utc', 'check_out_at_utc']);
            $workSessionStatus = $sessions->isEmpty()
                ? 'missing'
                : ($sessions->contains(fn (object $session): bool => $session->check_in_at_utc === null || $session->check_out_at_utc === null)
                    ? 'partial'
                    : 'present');
            $systemSessions = DB::table('system_access_sessions')
                ->where('employee_id', $day->employee_id)
                ->where('logged_in_at_utc', '<', $rangeEnd)
                ->where(fn ($query) => $query->whereNull('logged_out_at_utc')->orWhere('logged_out_at_utc', '>=', $rangeStart))
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['logged_out_at_utc', 'status']);
            $systemStatus = $systemSessions->isEmpty()
                ? 'missing'
                : ($systemSessions->contains(fn (object $session): bool => $session->logged_out_at_utc === null)
                    ? 'partial'
                    : 'present');

            $tcr = $this->tcrEvidence->forEmployeeOnWorkDate(
                (int) $day->employee_id,
                $day->work_date->toDateString(),
            );
            $approvedTcr = $tcr['report_id'] !== null
                && DB::table('daily_tcr_reports')->where('id', $tcr['report_id'])
                    ->whereIn('status', ['approved', 'locked'])->exists();

            $workDate = $day->work_date->toDateString();
            $hasApprovedLeave = Schema::hasTable('leave_applications') && DB::table('leave_applications')
                ->where('employee_id', $day->employee_id)
                ->where('status', 'approved')
                ->where('starts_on', '<=', $workDate)
                ->where('ends_on', '>=', $workDate)
                ->exists();
            $isHoliday = Schema::hasTable('holidays') && DB::table('holidays')
                ->where('holiday_date', $workDate)
                ->where('status', 'active')
                ->exists();
            $isWeeklyOff = (bool) ($schedule['is_weekly_off'] ?? false);
            $isAuthorizedAbsenceDay = $hasApprovedLeave || $isHoliday || $isWeeklyOff;

            $hasApprovedWfh = Schema::hasTable('employee_wfh_requests') && DB::table('employee_wfh_requests')
                ->where('employee_id', $day->employee_id)
                ->where('status', 'approved')
                ->whereNull('revoked_at_utc')
                ->where('starts_at_utc', '<', $rangeEnd)
                ->where('ends_at_utc', '>', $rangeStart)
                ->exists();
            $hasApprovedDuty = Schema::hasTable('official_duty_requests')
                && Schema::hasTable('official_duty_intervals')
                && DB::table('official_duty_requests as requests')
                    ->join('official_duty_intervals as intervals', 'intervals.official_duty_request_id', '=', 'requests.id')
                    ->where('requests.employee_id', $day->employee_id)
                    ->where('requests.status', 'approved')
                    ->where('intervals.starts_at_utc', '<', $rangeEnd)
                    ->where('intervals.ends_at_utc', '>', $rangeStart)
                    ->exists();
            $biometricExempt = $isAuthorizedAbsenceDay || $hasApprovedWfh || $hasApprovedDuty;

            $reconciliationId = DB::table('attendance_reconciliations')
                ->where('attendance_day_id', $day->getKey())
                ->value('id');
            $needsBiometricReview = ! $biometricExempt && $biometricStatus !== 'present';
            $needsBiometricPartial = $biometricExempt && $biometricStatus === 'partial';
            $needsSessionReview = ! $isAuthorizedAbsenceDay && ($systemStatus !== 'present' || $workSessionStatus !== 'present');
            $needsTcrReview = ! $isAuthorizedAbsenceDay && ! $approvedTcr;
            $values = [
                'employee_id' => $day->employee_id,
                'daily_tcr_report_id' => $tcr['report_id'],
                'biometric_status' => $biometricStatus,
                'system_session_status' => $systemStatus,
                'tcr_status' => $tcr['status'],
                'result_status' => ($needsBiometricReview || $needsBiometricPartial || $needsSessionReview)
                    ? 'review_required'
                    : ($needsTcrReview ? 'tcr_pending' : 'verified'),
                'rules_version' => 1,
                'reconciled_at_utc' => CarbonImmutable::now('UTC'),
                'updated_at' => CarbonImmutable::now('UTC'),
            ];

            if ($reconciliationId === null) {
                $values['attendance_day_id'] = $day->getKey();
                $values['created_at'] = CarbonImmutable::now('UTC');
                $reconciliationId = DB::table('attendance_reconciliations')->insertGetId($values);
            } else {
                DB::table('attendance_reconciliations')->where('id', $reconciliationId)->update($values);
            }

            $this->recordExceptions($actor, $day, (int) $reconciliationId, $biometricStatus, $systemStatus, $workSessionStatus, $tcr['status'], $isAuthorizedAbsenceDay, $biometricExempt);
            $this->audit->record($actor, 'attendance.reconciled', 'attendance_reconciliation', (int) $reconciliationId, null, [
                'biometric_status' => $biometricStatus,
                'system_session_status' => $systemStatus,
                'work_session_status' => $workSessionStatus,
                'tcr_status' => $tcr['status'],
                'result_status' => $values['result_status'],
            ]);

            return DB::table('attendance_reconciliations')->where('id', $reconciliationId)->first();
        }, 3);
    }

    /** @param array<string, mixed>|null $schedule
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function punchRange(AttendanceDay $day, ?array $schedule): array
    {
        if (is_string($schedule['start_at_utc'] ?? null) && is_string($schedule['end_at_utc'] ?? null)) {
            return [
                CarbonImmutable::parse($schedule['start_at_utc'])->utc(),
                CarbonImmutable::parse($schedule['end_at_utc'])->utc()->addSecond(),
            ];
        }

        $timezone = new \DateTimeZone($day->work_timezone);
        $start = CarbonImmutable::parse($day->work_date->toDateString(), $timezone)->startOfDay();

        return [$start->utc(), $start->addDay()->utc()];
    }

    private function recordExceptions(
        User $actor,
        AttendanceDay $day,
        int $reconciliationId,
        string $biometricStatus,
        string $systemStatus,
        string $workSessionStatus,
        string $tcrStatus,
        bool $isAuthorizedAbsenceDay = false,
        bool $biometricExempt = false,
    ): void {
        $exceptions = [];
        if ($biometricStatus !== 'present' && (! $biometricExempt || $biometricStatus === 'partial')) {
            $exceptions[] = ['code' => 'BIOMETRIC_'.$biometricStatus, 'source' => 'biometric'];
        }
        if (! $isAuthorizedAbsenceDay && $systemStatus !== 'present') {
            $exceptions[] = ['code' => 'SYSTEM_LOGIN_LOGOUT_'.$systemStatus, 'source' => 'system_session'];
        }
        if (! $isAuthorizedAbsenceDay && $workSessionStatus !== 'present') {
            $exceptions[] = ['code' => 'WORK_SESSION_'.$workSessionStatus, 'source' => 'policy'];
        }
        if (! $isAuthorizedAbsenceDay && $tcrStatus !== 'submitted') {
            $exceptions[] = ['code' => 'TCR_'.$tcrStatus, 'source' => 'tcr'];
        }

        $now = CarbonImmutable::now('UTC');
        $currentCodes = array_column($exceptions, 'code');
        $existing = DB::table('attendance_exceptions')
            ->where('attendance_day_id', $day->getKey())
            ->whereIn('exception_code', self::MANAGED_EXCEPTION_CODES)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'exception_code', 'status']);

        foreach ($existing as $record) {
            if (in_array($record->exception_code, $currentCodes, true)) {
                if (in_array($record->status, ['resolved', 'waived'], true)) {
                    DB::table('attendance_exceptions')->where('id', $record->id)->update([
                        'status' => 'open',
                        'resolved_by_user_id' => null,
                        'resolved_at_utc' => null,
                        'resolution_notes' => null,
                        'updated_at' => $now,
                    ]);
                }

                continue;
            }

            if ($record->status === 'open') {
                DB::table('attendance_exceptions')->where('id', $record->id)->update([
                    'status' => 'resolved',
                    'resolved_by_user_id' => $actor->getKey(),
                    'resolved_at_utc' => $now,
                    'resolution_notes' => 'Source evidence changed during a later reconciliation.',
                    'updated_at' => $now,
                ]);
            }
        }

        foreach ($exceptions as $exception) {
            $inserted = DB::table('attendance_exceptions')->insertOrIgnore([
                'attendance_reconciliation_id' => $reconciliationId,
                'attendance_day_id' => $day->getKey(),
                'employee_id' => $day->employee_id,
                'exception_code' => $exception['code'],
                'source' => $exception['source'],
                'severity' => 'warning',
                'status' => 'open',
                'description' => null,
                'raised_at_utc' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            if ($inserted === 1) {
                $exceptionId = DB::table('attendance_exceptions')->where('attendance_day_id', $day->getKey())
                    ->where('exception_code', $exception['code'])->value('id');
                $recipientId = DB::table('employees')->where('id', $day->employee_id)->value('user_id');
                if ($exceptionId !== null && $recipientId !== null) {
                    app(NotificationPublisher::class)->publish((int) $recipientId,
                        'attendance.exception.open', 'attendance_exception', 'attendance_exception', (int) $exceptionId,
                        'Attendance record needs review', 'A work record has a discrepancy to review.');
                }
            }
        }
    }
}
