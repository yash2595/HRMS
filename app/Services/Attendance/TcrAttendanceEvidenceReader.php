<?php

namespace App\Services\Attendance;

use Illuminate\Support\Facades\DB;

/**
 * Read-only integration seam for Developer 2's TCR module.
 *
 * The module contract is: latest employee/work-date report with status
 * submitted|pending|missing, its report id and submission time. This adapter never changes TCR.
 */
class TcrAttendanceEvidenceReader
{
    /** @return array{status: 'submitted'|'pending'|'missing', report_id: int|null, approved_minutes: int|null, submitted_at_utc: string|null} */
    public function forEmployeeOnWorkDate(int $employeeId, string $workDate): array
    {
        $report = DB::table('daily_tcr_reports')
            ->where('employee_id', $employeeId)
            ->where('work_date', $workDate)
            ->orderByDesc('version')
            ->orderByDesc('id')
            ->first(['id', 'status', 'submitted_at_utc']);

        if ($report === null) {
            return ['status' => 'missing', 'report_id' => null, 'approved_minutes' => null, 'submitted_at_utc' => null];
        }

        $approvedMinutes = in_array($report->status, ['approved', 'locked'], true)
            ? (int) DB::table('tcr_entries')->where('daily_tcr_report_id', $report->id)->sum('duration_minutes')
            : null;

        return [
            'status' => in_array($report->status, ['submitted', 'approved', 'locked'], true) ? 'submitted' : 'pending',
            'report_id' => (int) $report->id,
            'approved_minutes' => $approvedMinutes,
            'submitted_at_utc' => $report->submitted_at_utc,
        ];
    }
}
