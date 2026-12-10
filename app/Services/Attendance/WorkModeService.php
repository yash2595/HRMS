<?php

namespace App\Services\Attendance;

use App\Models\AttendanceBreakSession;
use App\Models\AttendanceDay;
use App\Models\AttendanceSession;
use App\Models\AttendanceWorkModeInterval;
use App\Models\DesktopActivityInterval;
use App\Models\Employee;
use App\Models\User;
use App\Services\Desktop\DesktopSessionHandoffService;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class WorkModeService
{
    public function __construct(
        private readonly AttendanceAuthorization $attendance,
        private readonly EmployeeScopedAuthorization $authorization,
        private readonly OrganizationAudit $audit,
        private readonly WorkModeSummaryCalculator $summaryCalculator,
        private readonly AttendanceScheduleContextResolver $scheduleContext,
        private readonly DesktopSessionHandoffService $desktopHandoffs,
    ) {}

    public function assertSystemWorkCanStart(User $actor, Request $request): void
    {
        $this->attendance->ownEmployee($actor, 'attendance.sessions.manage-own');
        $this->desktopHandoffs->assertDesktopReadyForSystemWork($actor, $request, 'system_work_start');
    }

    /** @param array{mode: string, non_system_category?: string|null, description?: string|null} $data */
    public function switch(User $actor, int $sessionId, array $data): AttendanceWorkModeInterval
    {
        $mode = (string) ($data['mode'] ?? '');
        $category = isset($data['non_system_category']) ? trim((string) $data['non_system_category']) : null;
        $description = isset($data['description']) ? trim((string) $data['description']) : null;
        if ($mode === 'SYSTEM_WORK') {
            if ($category !== null || $description !== null) {
                throw ValidationException::withMessages(['mode' => 'System work cannot carry a non-system category or description.']);
            }
        } elseif ($mode === 'NON_SYSTEM_WORK') {
            if (! in_array($category, config('work_modes.non_system_categories', []), true)
                || $description === null || mb_strlen($description) < 3 || mb_strlen($description) > 500) {
                throw ValidationException::withMessages(['description' => 'A supported category and a brief non-system work description are required.']);
            }
        } else {
            throw ValidationException::withMessages(['mode' => 'A supported work mode is required.']);
        }
        $employee = $this->attendance->ownEmployee($actor, 'attendance.sessions.manage-own');

        return DB::transaction(function () use ($actor, $employee, $sessionId, $mode, $category, $description): AttendanceWorkModeInterval {
            $lockedEmployee = Employee::query()->whereKey($employee->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($lockedEmployee->status === 'active' && $lockedEmployee->archived_at === null
                && $lockedEmployee->employment_ended_at === null
                && $this->authorization->hasPermission($actor, 'attendance.sessions.manage-own'), 403);
            $identity = AttendanceSession::query()->whereKey($sessionId)->where('employee_id', $employee->getKey())->firstOrFail();
            $day = AttendanceDay::query()->whereKey($identity->attendance_day_id)->lockForUpdate()->firstOrFail();
            $session = AttendanceSession::query()->whereKey($sessionId)->where('employee_id', $employee->getKey())
                ->lockForUpdate()->firstOrFail();
            if ($session->status !== 'active' || $session->check_in_at_utc === null || $session->check_out_at_utc !== null
                || in_array($day->status, ['finalized', 'void'], true)) {
                throw new ConflictHttpException('Work mode can change only during an open attendance session.');
            }
            if (AttendanceBreakSession::query()->where('attendance_session_id', $sessionId)->where('status', 'active')->exists()) {
                throw new ConflictHttpException('End the active break before choosing a work mode.');
            }
            $now = CarbonImmutable::now('UTC');
            $current = AttendanceWorkModeInterval::query()->where('attendance_session_id', $sessionId)
                ->whereNull('ended_at_utc')->lockForUpdate()->first();
            if ($current !== null && $current->mode === $mode) {
                throw new ConflictHttpException('The requested work mode is already active.');
            }
            if ($current !== null) {
                $this->closeActiveForSession($session, $actor, 'switched', $now);
            }
            $latestEnd = AttendanceWorkModeInterval::query()->where('attendance_session_id', $sessionId)
                ->orderByDesc('started_at_utc')->value('ended_at_utc');
            if ($now->lessThanOrEqualTo($session->check_in_at_utc)
                || ($latestEnd !== null && $now->lessThan(CarbonImmutable::parse($latestEnd)->utc()))) {
                throw new ConflictHttpException('The work-mode timeline has conflicting boundaries.');
            }
            $interval = new AttendanceWorkModeInterval;
            $interval->forceFill([
                'attendance_day_id' => $day->getKey(),
                'attendance_session_id' => $session->getKey(),
                'employee_id' => $employee->getKey(),
                'started_by_user_id' => $actor->getKey(),
                'mode' => $mode,
                'non_system_category' => $category,
                'description' => $description,
                'started_at_utc' => $now->format('Y-m-d H:i:s.u'),
            ])->save();
            $this->audit->record($actor, 'attendance.work_mode.started', 'attendance_work_mode_interval', (int) $interval->getKey(), null,
                ['attendance_session_id' => (int) $session->getKey(), 'mode' => $mode, 'category' => $category]);

            return $interval;
        }, 3);
    }

    public function current(User $actor, int $sessionId): ?AttendanceWorkModeInterval
    {
        $employee = $this->attendance->ownEmployee($actor, 'attendance.sessions.manage-own');
        AttendanceSession::query()->whereKey($sessionId)->where('employee_id', $employee->getKey())->firstOrFail();
        $this->closeStaleSystemWorkOnHeartbeatLoss($sessionId, (int) $employee->getKey(), $actor);

        return AttendanceWorkModeInterval::query()->where('attendance_session_id', $sessionId)
            ->whereNull('ended_at_utc')->first();
    }

    public function closeAllStaleSystemWorkOnHeartbeatLoss(): int
    {
        $closed = 0;
        $openIntervals = AttendanceWorkModeInterval::query()
            ->with('employee.user')
            ->where('mode', 'SYSTEM_WORK')
            ->whereNull('ended_at_utc')
            ->get();

        foreach ($openIntervals as $interval) {
            if ($this->closeStaleSystemWorkOnHeartbeatLoss(
                (int) $interval->attendance_session_id,
                (int) $interval->employee_id,
                $interval->employee?->user,
            )) {
                $closed++;
            }
        }

        return $closed;
    }

    public function closeStaleSystemWorkOnHeartbeatLoss(int $sessionId, int $employeeId, ?User $actor = null): bool
    {
        $open = AttendanceWorkModeInterval::query()
            ->where('attendance_session_id', $sessionId)
            ->where('employee_id', $employeeId)
            ->where('mode', 'SYSTEM_WORK')
            ->whereNull('ended_at_utc')
            ->first();
        if ($open === null) {
            return false;
        }

        $now = CarbonImmutable::now('UTC');
        $maxAge = $this->desktopHandoffs->heartbeatMaxAgeSeconds();
        $grace = max(0, (int) config('desktop.mid_session_heartbeat_grace_seconds', 180));
        $countGrace = (bool) config('desktop.count_grace_period_as_tracked', false);
        $latestRaw = Schema::hasTable('desktop_devices')
            ? DB::table('desktop_devices')
                ->where('employee_id', $employeeId)
                ->where('status', 'active')
                ->max('last_heartbeat_at_utc')
            : null;
        $latestHb = $latestRaw ? CarbonImmutable::parse((string) $latestRaw, 'UTC') : null;
        $staleDeadline = $latestHb?->addSeconds($maxAge + $grace);
        if ($staleDeadline !== null && $staleDeadline->greaterThan($now)) {
            return false;
        }

        return DB::transaction(function () use ($open, $actor, $latestHb, $grace, $countGrace, $now): bool {
            $locked = AttendanceWorkModeInterval::query()->whereKey($open->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->ended_at_utc !== null) {
                return false;
            }
            $startedAt = CarbonImmutable::parse($locked->started_at_utc, 'UTC');
            $pauseAt = $latestHb
                ? ($countGrace ? $latestHb->addSeconds($grace) : $latestHb)
                : $startedAt;
            if ($pauseAt->lessThan($startedAt)) {
                $pauseAt = $startedAt;
            }
            if ($pauseAt->greaterThan($now)) {
                $pauseAt = $now;
            }
            $locked->forceFill([
                'ended_at_utc' => $pauseAt->format('Y-m-d H:i:s.u'),
                'ended_reason' => 'heartbeat_lost',
            ])->save();

            if ($actor !== null) {
                $this->audit->record($actor, 'attendance.work_mode.paused_heartbeat_lost', 'attendance_work_mode_interval', (int) $locked->getKey(),
                    ['ended_at_utc' => null],
                    ['ended_at_utc' => $pauseAt->toIso8601String(), 'ended_reason' => 'heartbeat_lost']);
            }

            return true;
        }, 3);
    }

    public function resumeAfterBreak(User $actor, ?Request $request, AttendanceSession $session, CarbonImmutable $now): ?AttendanceWorkModeInterval
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Work-mode resumption must share the attendance transaction.');
        }

        $current = AttendanceWorkModeInterval::query()->where('attendance_session_id', $session->getKey())
            ->whereNull('ended_at_utc')->lockForUpdate()->first();
        if ($current !== null) {
            return null;
        }

        $previous = AttendanceWorkModeInterval::query()->where('attendance_session_id', $session->getKey())
            ->orderByDesc('started_at_utc')->orderByDesc('id')->lockForUpdate()->first();
        if ($previous === null || $previous->ended_reason !== 'break_started') {
            return null;
        }

        // Never resume System Work without the same live desktop/browser binding
        // required when an employee starts it manually.
        if ($previous->mode === 'SYSTEM_WORK' && ($request === null || ! $this->desktopHandoffs->hasLiveDesktopBoundToBrowserSession($actor, $request))) {
            return null;
        }

        if ($now->lessThanOrEqualTo($previous->ended_at_utc) || $now->lessThanOrEqualTo($session->check_in_at_utc)) {
            throw new ConflictHttpException('The server time must follow the break and previous work-mode interval.');
        }

        $interval = new AttendanceWorkModeInterval;
        $interval->forceFill([
            'attendance_day_id' => $session->attendance_day_id,
            'attendance_session_id' => $session->getKey(),
            'employee_id' => $session->employee_id,
            'started_by_user_id' => $actor->getKey(),
            'mode' => $previous->mode,
            'non_system_category' => $previous->non_system_category,
            'description' => $previous->description,
            'started_at_utc' => $now->format('Y-m-d H:i:s.u'),
        ])->save();

        $this->audit->record($actor, 'attendance.work_mode.started', 'attendance_work_mode_interval', (int) $interval->getKey(), null, [
            'attendance_session_id' => (int) $session->getKey(),
            'mode' => $interval->mode,
            'category' => $interval->non_system_category,
            'resumed_after_break' => true,
        ]);

        return $interval;
    }

    public function history(User $actor, int $employeeId, ?int $sessionId, int $perPage): LengthAwarePaginator
    {
        $employee = Employee::query()->whereKey($employeeId)->firstOrFail();
        $this->attendance->assertCanViewEmployee($actor, $employee);

        return AttendanceWorkModeInterval::query()->where('employee_id', $employeeId)
            ->when($sessionId !== null, fn ($query) => $query->where('attendance_session_id', $sessionId))
            ->orderByDesc('started_at_utc')->orderByDesc('id')->paginate(min(max($perPage, 1), 100));
    }

    /** @return array<string, mixed> */
    public function dailySummary(User $actor, int $employeeId, string $workDate): array
    {
        $employee = Employee::query()->whereKey($employeeId)->firstOrFail();
        $this->attendance->assertCanViewActivityEmployee($actor, $employee);
        $day = AttendanceDay::query()->where('employee_id', $employeeId)->whereDate('work_date', $workDate)->first();
        $sessions = $day === null ? collect() : AttendanceSession::query()
            ->where('attendance_day_id', $day->getKey())->where('status', 'active')
            ->whereNotNull('check_in_at_utc')->whereNotNull('check_out_at_utc')->get(['id', 'check_in_at_utc', 'check_out_at_utc']);
        $ids = $sessions->pluck('id')->all();
        $breaks = $ids === [] ? collect() : AttendanceBreakSession::query()
            ->whereIn('attendance_session_id', $ids)->where('status', 'ended')->get(['started_at_utc', 'ended_at_utc']);
        $intervals = $ids === [] ? collect() : AttendanceWorkModeInterval::query()
            ->whereIn('attendance_session_id', $ids)->whereNotNull('ended_at_utc')
            ->get(['mode', 'started_at_utc', 'ended_at_utc']);
        $activity = $ids === [] ? collect() : DesktopActivityInterval::query()
            ->whereIn('attendance_session_id', $ids)
            ->addSelect(['policy_countable' => DB::table('attendance_policy_decisions as decisions')
                ->select('countable')->whereColumn('decisions.desktop_activity_interval_id', 'desktop_activity_intervals.id')
                ->orderByDesc('evaluated_at_utc')->orderByDesc('id')->limit(1)])
            ->get(['activity_state', 'connectivity_state', 'started_at_utc', 'ended_at_utc']);
        $sessionRanges = $sessions->map(fn ($row) => ['started_at_utc' => $row->check_in_at_utc, 'ended_at_utc' => $row->check_out_at_utc])->all();
        $breakRanges = $breaks->map(fn ($row) => ['started_at_utc' => $row->started_at_utc, 'ended_at_utc' => $row->ended_at_utc])->all();
        $modeRanges = $intervals->map(fn ($row) => ['mode' => $row->mode, 'started_at_utc' => $row->started_at_utc, 'ended_at_utc' => $row->ended_at_utc])->all();
        $totals = $this->summaryCalculator->calculate(
            $sessionRanges,
            $breakRanges,
            $modeRanges,
        );
        $schedule = $day === null ? null : $this->scheduleContext->forDay($day);
        $approvedMinutes = $day === null ? 0 : (int) DB::table('overtime_requests')
            ->where('attendance_day_id', $day->getKey())->where('status', 'approved')->sum('approved_minutes');
        $workSummaryStatus = $day === null ? null : DB::table('attendance_work_summaries')
            ->where('attendance_day_id', $day->getKey())->value('status');
        $activityTotals = $this->summaryCalculator->calculateActivity(
            $sessionRanges,
            $breakRanges,
            $modeRanges,
            $activity->map(fn ($row) => [
                'activity_state' => $row->activity_state,
                'connection_state' => $row->connectivity_state,
                'policy_countable' => $row->policy_countable !== null && (bool) $row->policy_countable,
                'started_at_utc' => $row->started_at_utc,
                'ended_at_utc' => $row->ended_at_utc,
            ])->all(),
            is_string($schedule['start_at_utc'] ?? null) ? $schedule['start_at_utc'] : null,
            is_string($schedule['end_at_utc'] ?? null) ? $schedule['end_at_utc'] : null,
            $approvedMinutes,
        );

        $nowUtc = CarbonImmutable::now('UTC');
        $liveSessions = $day === null ? collect() : AttendanceSession::query()
            ->where('attendance_day_id', $day->getKey())->where('status', 'active')
            ->whereNotNull('check_in_at_utc')
            ->get(['id', 'check_in_at_utc', 'check_out_at_utc']);
        $liveIds = $liveSessions->pluck('id')->all();
        $liveSessionRanges = $liveSessions->map(fn ($row) => [
            'started_at_utc' => $row->check_in_at_utc,
            'ended_at_utc' => $row->check_out_at_utc ?? $nowUtc,
        ])->filter(fn ($r) => CarbonImmutable::parse($r['ended_at_utc'])->gt(CarbonImmutable::parse($r['started_at_utc'])))->values()->all();
        $liveBreaks = $liveIds === [] ? collect() : AttendanceBreakSession::query()
            ->whereIn('attendance_session_id', $liveIds)->whereIn('status', ['active', 'ended'])->get(['started_at_utc', 'ended_at_utc']);
        $liveModes = $liveIds === [] ? collect() : AttendanceWorkModeInterval::query()
            ->whereIn('attendance_session_id', $liveIds)->get(['mode', 'started_at_utc', 'ended_at_utc']);
        $liveIntervalRows = $liveIds === [] ? collect() : DesktopActivityInterval::query()
            ->whereIn('attendance_session_id', $liveIds)
            ->addSelect(['policy_countable' => DB::table('attendance_policy_decisions as decisions')
                ->select('countable')->whereColumn('decisions.desktop_activity_interval_id', 'desktop_activity_intervals.id')
                ->orderByDesc('evaluated_at_utc')->orderByDesc('id')->limit(1)])
            ->get(['activity_state', 'connectivity_state', 'started_at_utc', 'ended_at_utc']);
        $liveActivityTotals = $liveSessionRanges === [] ? [
            'gross_recorded_seconds' => 0, 'net_recorded_seconds' => 0, 'break_seconds' => 0,
            'system_work_seconds' => 0, 'system_active_seconds' => 0, 'system_idle_seconds' => 0,
            'offline_seconds' => 0, 'declared_non_system_seconds' => 0, 'unknown_or_unverified_seconds' => 0,
        ] : $this->summaryCalculator->calculateActivity(
            $liveSessionRanges,
            $liveBreaks->map(fn ($r) => ['started_at_utc' => $r->started_at_utc, 'ended_at_utc' => $r->ended_at_utc ?? $nowUtc])
                ->filter(fn ($r) => CarbonImmutable::parse($r['ended_at_utc'])->gt(CarbonImmutable::parse($r['started_at_utc'])))->values()->all(),
            $liveModes->map(fn ($r) => ['mode' => $r->mode, 'started_at_utc' => $r->started_at_utc, 'ended_at_utc' => $r->ended_at_utc ?? $nowUtc])
                ->filter(fn ($r) => CarbonImmutable::parse($r['ended_at_utc'])->gt(CarbonImmutable::parse($r['started_at_utc'])))->values()->all(),
            $liveIntervalRows->map(fn ($r) => [
                'activity_state' => $r->activity_state,
                'connection_state' => $r->connectivity_state,
                'policy_countable' => $r->policy_countable !== null && (bool) $r->policy_countable,
                'started_at_utc' => $r->started_at_utc,
                'ended_at_utc' => $r->ended_at_utc,
            ])->all(),
            is_string($schedule['start_at_utc'] ?? null) ? $schedule['start_at_utc'] : null,
            is_string($schedule['end_at_utc'] ?? null) ? $schedule['end_at_utc'] : null,
            $approvedMinutes,
        );
        $liveActiveSec = (int) ($liveActivityTotals['system_active_seconds'] ?? 0);
        $liveIdleSec = (int) ($liveActivityTotals['system_idle_seconds'] ?? 0);
        $liveProductivityPct = ($liveActiveSec + $liveIdleSec) > 0
            ? (int) round(($liveActiveSec / ($liveActiveSec + $liveIdleSec)) * 100)
            : null;

        return [
            'employee_id' => $employeeId,
            'attendance_day_id' => $day?->getKey(),
            'work_date' => $workDate,
            'work_timezone' => $day?->work_timezone,
            'completed_session_count' => $sessions->count(),
            'classification' => $totals,
            'activity' => $activityTotals,
            'live_activity' => $liveActivityTotals + [
                'productivity_percent' => $liveProductivityPct,
                'synced_interval_count' => $liveIntervalRows->count(),
                'active_session_open' => $liveSessions->contains(fn ($s) => $s->check_out_at_utc === null),
            ],
            'work_summary_status' => $workSummaryStatus ?? 'not_ready',
            'pending_summary_exception' => $workSummaryStatus === 'pending',
        ];
    }

    public function activityReport(User $actor, int $employeeId, string $fromDate, string $toDate, int $perPage): LengthAwarePaginator
    {
        $employee = Employee::query()->whereKey($employeeId)->firstOrFail();
        $this->attendance->assertCanViewActivityEmployee($actor, $employee);
        $page = AttendanceDay::query()->where('employee_id', $employeeId)
            ->whereBetween('work_date', [$fromDate, $toDate])
            ->with(['employee', 'shift'])
            ->orderByDesc('work_date')->paginate(min(max($perPage, 1), 31));
        $days = $page->getCollection();
        if ($days->isEmpty()) {
            return $page;
        }

        $dayIds = $days->pluck('id')->all();
        $sessions = AttendanceSession::query()->whereIn('attendance_day_id', $dayIds)
            ->where('status', 'active')->whereNotNull('check_in_at_utc')->whereNotNull('check_out_at_utc')
            ->get(['id', 'attendance_day_id', 'check_in_at_utc', 'check_out_at_utc'])->groupBy('attendance_day_id');
        $sessionIds = $sessions->flatten()->pluck('id')->all();
        $breaks = $sessionIds === [] ? collect() : AttendanceBreakSession::query()
            ->whereIn('attendance_session_id', $sessionIds)->where('status', 'ended')
            ->get(['attendance_session_id', 'started_at_utc', 'ended_at_utc'])->groupBy('attendance_session_id');
        $modes = $sessionIds === [] ? collect() : AttendanceWorkModeInterval::query()
            ->whereIn('attendance_session_id', $sessionIds)->whereNotNull('ended_at_utc')
            ->get(['attendance_session_id', 'mode', 'started_at_utc', 'ended_at_utc'])->groupBy('attendance_session_id');
        $computer = $sessionIds === [] ? collect() : DesktopActivityInterval::query()
            ->whereIn('attendance_session_id', $sessionIds)
            ->addSelect(['policy_countable' => DB::table('attendance_policy_decisions as decisions')
                ->select('countable')->whereColumn('decisions.desktop_activity_interval_id', 'desktop_activity_intervals.id')
                ->orderByDesc('evaluated_at_utc')->orderByDesc('id')->limit(1)])
            ->get(['attendance_session_id', 'activity_state', 'connectivity_state', 'started_at_utc', 'ended_at_utc'])->groupBy('attendance_session_id');
        $approved = DB::table('overtime_requests')->whereIn('attendance_day_id', $dayIds)->where('status', 'approved')
            ->groupBy('attendance_day_id')->select('attendance_day_id')->selectRaw('SUM(approved_minutes) AS minutes')
            ->pluck('minutes', 'attendance_day_id');
        $workSummaryStatuses = DB::table('attendance_work_summaries')->whereIn('attendance_day_id', $dayIds)
            ->pluck('status', 'attendance_day_id');

        $page->setCollection($days->map(function (AttendanceDay $day) use ($employeeId, $sessions, $breaks, $modes, $computer, $approved, $workSummaryStatuses): array {
            $daySessions = $sessions->get($day->getKey(), collect());
            $sessionRanges = $daySessions->map(fn (AttendanceSession $session): array => [
                'started_at_utc' => $session->check_in_at_utc, 'ended_at_utc' => $session->check_out_at_utc,
            ])->all();
            $sessionIds = $daySessions->pluck('id');
            $dayBreaks = $sessionIds->flatMap(fn ($id) => $breaks->get($id, collect()));
            $breakRanges = $dayBreaks->map(fn (AttendanceBreakSession $break): array => [
                'started_at_utc' => $break->started_at_utc, 'ended_at_utc' => $break->ended_at_utc,
            ])->all();
            $dayModes = $sessionIds->flatMap(fn ($id) => $modes->get($id, collect()));
            $modeRanges = $dayModes->map(fn (AttendanceWorkModeInterval $mode): array => [
                'mode' => $mode->mode, 'started_at_utc' => $mode->started_at_utc, 'ended_at_utc' => $mode->ended_at_utc,
            ])->all();
            $activityRanges = $sessionIds->flatMap(fn ($id) => $computer->get($id, collect()))
                ->map(fn (DesktopActivityInterval $interval): array => [
                    'activity_state' => $interval->activity_state,
                    'connection_state' => $interval->connectivity_state,
                    'policy_countable' => $interval->policy_countable !== null && (bool) $interval->policy_countable,
                    'started_at_utc' => $interval->started_at_utc,
                    'ended_at_utc' => $interval->ended_at_utc,
                ])->all();
            $schedule = $this->scheduleContext->forDay($day);
            $status = $workSummaryStatuses->get($day->getKey());

            return [
                'employee_id' => $employeeId,
                'attendance_day_id' => (int) $day->getKey(),
                'work_date' => $day->work_date->toDateString(),
                'work_timezone' => $day->work_timezone,
                'completed_session_count' => $daySessions->count(),
                'classification' => $this->summaryCalculator->calculate($sessionRanges, $breakRanges, $modeRanges),
                'activity' => $this->summaryCalculator->calculateActivity(
                    $sessionRanges, $breakRanges, $modeRanges, $activityRanges,
                    is_string($schedule['start_at_utc'] ?? null) ? $schedule['start_at_utc'] : null,
                    is_string($schedule['end_at_utc'] ?? null) ? $schedule['end_at_utc'] : null,
                    (int) ($approved->get($day->getKey()) ?? 0),
                ),
                'work_summary_status' => $status ?? 'not_ready',
                'pending_summary_exception' => $status === 'pending',
            ];
        }));

        return $page;
    }

    public function closeActiveForSession(AttendanceSession $session, ?User $actor, string $reason, CarbonImmutable $now): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Work-mode closure must share the attendance transaction.');
        }
        if (! in_array($reason, ['switched', 'break_started', 'session_ended', 'logout', 'access_revoked', 'account_inactive', 'wfh_expired'], true)) {
            throw new LogicException('Unsupported work-mode closure reason.');
        }
        $interval = AttendanceWorkModeInterval::query()->where('attendance_session_id', $session->getKey())
            ->whereNull('ended_at_utc')->lockForUpdate()->first();
        if ($interval === null) {
            return;
        }
        if ($now->lessThanOrEqualTo($interval->started_at_utc)) {
            throw new ConflictHttpException('The server time must follow the work-mode start.');
        }
        $endedByUserId = in_array($reason, ['account_inactive', 'wfh_expired'], true)
            ? null
            : $actor?->getKey();
        $interval->forceFill([
            'ended_at_utc' => $now->format('Y-m-d H:i:s.u'),
            'ended_by_user_id' => $endedByUserId,
            'ended_reason' => $reason,
        ])->save();
        if ($actor !== null) {
            $this->audit->record($actor, 'attendance.work_mode.ended', 'attendance_work_mode_interval', (int) $interval->getKey(),
                ['mode' => $interval->mode], ['mode' => $interval->mode, 'reason' => $reason]);
        }
    }

    public function closeForUser(User $actor, string $reason): void
    {
        if (! in_array($reason, ['logout', 'access_revoked', 'account_inactive'], true)) {
            throw new LogicException('Unsupported access closure reason.');
        }
        if (! Schema::hasTable('attendance_work_mode_intervals')) {
            return;
        }
        DB::transaction(function () use ($actor, $reason): void {
            $employee = Employee::query()->where('user_id', $actor->getKey())->lockForUpdate()->first();
            if ($employee === null) {
                return;
            }
            $sessions = AttendanceSession::query()->where('employee_id', $employee->getKey())
                ->where('status', 'active')->whereNotNull('check_in_at_utc')->whereNull('check_out_at_utc')
                ->orderBy('attendance_day_id')->orderBy('id')->get(['id', 'attendance_day_id']);
            $now = CarbonImmutable::now('UTC');
            foreach ($sessions as $candidate) {
                AttendanceDay::query()->whereKey($candidate->attendance_day_id)->lockForUpdate()->firstOrFail();
                $session = AttendanceSession::query()->whereKey($candidate->getKey())->lockForUpdate()->firstOrFail();
                $this->closeActiveForSession($session, $actor, $reason, $now);
            }
        }, 3);
    }
}
