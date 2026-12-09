<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AttendanceWorkModeInterval;
use App\Models\Employee;
use App\Models\User;
use App\Services\Attendance\WorkModeService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WorkModeController extends Controller
{
    public function current(Request $request, string $session, WorkModeService $modes): JsonResponse
    {
        $interval = $modes->current($this->actor($request), (int) $session);

        return response()->json(['data' => $interval === null ? null : $this->payload($interval)]);
    }

    public function switch(Request $request, string $session, WorkModeService $modes): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', 'in:SYSTEM_WORK,NON_SYSTEM_WORK'],
            'non_system_category' => ['required_if:mode,NON_SYSTEM_WORK', 'prohibited_if:mode,SYSTEM_WORK', 'string', 'max:64'],
            'description' => ['required_if:mode,NON_SYSTEM_WORK', 'prohibited_if:mode,SYSTEM_WORK', 'string', 'min:3', 'max:500'],
            'started_at_utc' => ['prohibited'],
            'ended_at_utc' => ['prohibited'],
            'employee_id' => ['prohibited'],
        ]);
        $actor = $this->actor($request);
        if ($data['mode'] === 'SYSTEM_WORK') {
            $modes->assertSystemWorkCanStart($actor, $request);
        }
        $interval = $modes->switch($actor, (int) $session, $data);

        return response()->json(['data' => $this->payload($interval)], 201);
    }

    public function ownHistory(Request $request, WorkModeService $modes): JsonResponse
    {
        $actor = $this->actor($request);
        $employee = Employee::query()->where('user_id', $actor->getKey())->firstOrFail();

        return $this->page($modes->history($actor, (int) $employee->getKey(), $this->sessionFilter($request), $this->perPage($request)));
    }

    public function employeeHistory(Request $request, string $employee, WorkModeService $modes): JsonResponse
    {
        return $this->page($modes->history($this->actor($request), (int) $employee, $this->sessionFilter($request), $this->perPage($request)));
    }

    public function ownSummary(Request $request, string $date, WorkModeService $modes): JsonResponse
    {
        $this->validateDate($request, $date);
        $actor = $this->actor($request);
        $employee = Employee::query()->where('user_id', $actor->getKey())->firstOrFail();

        return response()->json(['data' => $modes->dailySummary($actor, (int) $employee->getKey(), $date)]);
    }

    public function employeeSummary(Request $request, string $employee, string $date, WorkModeService $modes): JsonResponse
    {
        $this->validateDate($request, $date);

        return response()->json(['data' => $modes->dailySummary($this->actor($request), (int) $employee, $date)]);
    }

    public function ownActivityReport(Request $request, WorkModeService $modes): JsonResponse
    {
        $actor = $this->actor($request);
        $employee = Employee::query()->where('user_id', $actor->getKey())->firstOrFail();
        [$from, $to, $perPage] = $this->reportFilters($request);

        return $this->activityPage($modes->activityReport($actor, (int) $employee->getKey(), $from, $to, $perPage));
    }

    public function employeeActivityReport(Request $request, string $employee, WorkModeService $modes): JsonResponse
    {
        [$from, $to, $perPage] = $this->reportFilters($request);

        return $this->activityPage($modes->activityReport($this->actor($request), (int) $employee, $from, $to, $perPage));
    }

    public function employeeActivityExport(Request $request, string $employee, WorkModeService $modes): StreamedResponse
    {
        [$from, $to] = $this->reportFilters($request, 31);
        $page = $modes->activityReport($this->actor($request), (int) $employee, $from, $to, 31);
        if ($page->total() > 31) {
            throw ValidationException::withMessages(['to' => 'Export is limited to 31 attendance days.']);
        }

        return response()->streamDownload(function () use ($page): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['work_date', 'gross_recorded_seconds', 'net_recorded_seconds', 'break_seconds', 'system_active_seconds', 'system_idle_seconds', 'declared_non_system_seconds', 'unknown_or_unverified_seconds', 'recorded_outside_schedule_seconds', 'approved_overtime_seconds', 'work_summary_status']);
            foreach ($page->items() as $row) {
                $activity = $row['activity'];
                fputcsv($output, [
                    $row['work_date'], $activity['gross_recorded_seconds'], $activity['net_recorded_seconds'], $activity['break_seconds'],
                    $activity['system_active_seconds'], $activity['system_idle_seconds'], $activity['declared_non_system_seconds'],
                    $activity['unknown_or_unverified_seconds'], $activity['recorded_outside_schedule_seconds'], $activity['approved_overtime_seconds'],
                    $row['work_summary_status'],
                ]);
            }
            fclose($output);
        }, 'attendance-activity.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{string, string, int} */
    private function reportFilters(Request $request, int $maximumDays = 93): array
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:31'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $data['from'], 'UTC');
        $to = CarbonImmutable::createFromFormat('!Y-m-d', $data['to'], 'UTC');
        if ($from === false || $to === false || $from->greaterThan($to) || $from->diffInDays($to) >= $maximumDays) {
            throw ValidationException::withMessages(['to' => "Choose a valid date range of at most {$maximumDays} days."]);
        }

        return [$data['from'], $data['to'], (int) ($data['per_page'] ?? 20)];
    }

    private function activityPage(LengthAwarePaginator $page): JsonResponse
    {
        return response()->json([
            'data' => $page->items(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }

    private function sessionFilter(Request $request): ?int
    {
        $data = $request->validate(['attendance_session_id' => ['sometimes', 'integer', 'min:1']]);

        return isset($data['attendance_session_id']) ? (int) $data['attendance_session_id'] : null;
    }

    private function perPage(Request $request): int
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        return (int) ($data['per_page'] ?? 20);
    }

    public function blockedAttempts(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->can('attendance.reports.view.all') || $actor->can('attendance.discrepancies.view.all'), 403);
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = DB::table('audit_logs')
            ->where('action', 'attendance.system_work.blocked')
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 20));

        return response()->json([
            'data' => $page->items(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function invalidSystemWorkCheckins(Request $request): JsonResponse|StreamedResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->can('attendance.reports.view.all') || $actor->can('attendance.discrepancies.view.all'), 403);
        $data = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'format' => ['sometimes', 'string', 'in:json,csv'],
            'include_legacy' => ['sometimes', 'boolean'],
        ]);

        $deployedRaw = config('desktop.invalid_checkins_feature_deployed_at');
        $cutoff = is_string($deployedRaw) && trim($deployedRaw) !== ''
            ? CarbonImmutable::parse($deployedRaw, 'UTC')
            : null;
        $includeLegacy = $request->boolean('include_legacy');

        $query = DB::table('attendance_work_mode_intervals as wmi')
            ->join('employees as e', 'e.id', '=', 'wmi.employee_id')
            ->join('attendance_sessions as s', 's.id', '=', 'wmi.attendance_session_id')
            ->where('wmi.mode', 'SYSTEM_WORK')
            ->when($cutoff !== null && ! $includeLegacy, function ($q) use ($cutoff): void {
                $q->where('s.check_in_at_utc', '>=', $cutoff->format('Y-m-d H:i:s.u'));
            })
            ->whereNotExists(function ($q): void {
                $q->selectRaw('1')->from('desktop_session_handoffs as h')
                    ->whereColumn('h.employee_id', 'wmi.employee_id')
                    ->where('h.status', 'consumed');
            })
            ->select([
                'wmi.id as interval_id', 'wmi.attendance_session_id', 'wmi.employee_id',
                'e.employee_number', 'e.full_name', 's.check_in_at_utc', 's.work_mode',
                'wmi.started_at_utc', 'wmi.ended_at_utc', 'wmi.ended_reason',
            ])
            ->orderByDesc('wmi.id');

        if (($data['format'] ?? 'json') === 'csv') {
            $rows = $query->get();

            return response()->streamDownload(function () use ($rows): void {
                $out = fopen('php://output', 'w');
                if ($out === false) {
                    return;
                }
                fputcsv($out, [
                    'interval_id', 'attendance_session_id', 'employee_id', 'employee_number',
                    'full_name', 'check_in_at_utc', 'work_mode', 'started_at_utc',
                    'ended_at_utc', 'ended_reason', 'flag_status',
                ]);
                foreach ($rows as $row) {
                    fputcsv($out, [
                        $row->interval_id,
                        $row->attendance_session_id,
                        $row->employee_id,
                        $row->employee_number,
                        $row->full_name,
                        $row->check_in_at_utc,
                        $row->work_mode,
                        $row->started_at_utc,
                        $row->ended_at_utc,
                        $row->ended_reason,
                        'flagged_no_desktop_binding',
                    ]);
                }
                fclose($out);
            }, 'invalid-system-work-checkins.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $page = $query->paginate((int) ($data['per_page'] ?? 50));

        return response()->json([
            'data' => [
                'count' => $page->total(),
                'feature_deployed_at_utc' => $cutoff?->toIso8601String(),
                'include_legacy' => $includeLegacy,
                'flagged_only' => true,
                'items' => $page->items(),
            ],
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    private function validateDate(Request $request, string $date): void
    {
        validator(['work_date' => $date], ['work_date' => ['required', 'date_format:Y-m-d']])->validate();
    }

    /** @return array<string, mixed> */
    private function payload(AttendanceWorkModeInterval $interval): array
    {
        return [
            'id' => (int) $interval->getKey(),
            'employee_id' => (int) $interval->employee_id,
            'attendance_day_id' => (int) $interval->attendance_day_id,
            'attendance_session_id' => (int) $interval->attendance_session_id,
            'mode' => $interval->mode,
            'non_system_category' => $interval->non_system_category,
            'description' => $interval->description,
            'started_at_utc' => $interval->started_at_utc->utc()->toIso8601String(),
            'ended_at_utc' => $interval->ended_at_utc?->utc()->toIso8601String(),
            'ended_reason' => $interval->ended_reason,
        ];
    }

    private function page(LengthAwarePaginator $page): JsonResponse
    {
        return response()->json([
            'data' => $page->getCollection()->map(fn (AttendanceWorkModeInterval $interval): array => $this->payload($interval))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }
}
