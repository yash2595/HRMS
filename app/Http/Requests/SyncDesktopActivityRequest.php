<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SyncDesktopActivityRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'idle_threshold_seconds' => ['prohibited'],
            'idleThresholdSeconds' => ['prohibited'],
            'attendance_session_id' => ['required', 'integer', 'min:1'],
            'offline_lease' => ['required', 'array'],
            'offline_lease.lease_id' => ['required', 'uuid'],
            'offline_lease.device_id' => ['required', 'integer', 'min:1'],
            'offline_lease.employee_id' => ['required', 'integer', 'min:1'],
            'offline_lease.system_access_session_id' => ['required', 'integer', 'min:1'],
            'offline_lease.attendance_session_id' => ['required', 'integer', 'min:1'],
            'offline_lease.attendance_day_id' => ['required', 'integer', 'min:1'],
            'offline_lease.work_mode_interval_id' => ['required', 'integer', 'min:1'],
            'offline_lease.issued_at_utc' => ['required', 'string', 'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/D'],
            'offline_lease.expires_at_utc' => ['required', 'string', 'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/D'],
            'offline_lease.signature' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/D'],
            'intervals' => ['required', 'array', 'min:1', 'max:50'],
            'intervals.*.client_event_uuid' => ['required', 'uuid', 'distinct:strict'],
            'intervals.*.activity_state' => ['required', 'in:system_active,system_idle'],
            'intervals.*.idle_threshold_seconds' => ['prohibited'],
            'intervals.*.idleThresholdSeconds' => ['prohibited'],
            'intervals.*.connection_state' => ['sometimes', 'in:connected,offline,unknown'],
            'intervals.*.end_reason' => ['sometimes', 'string', 'max:64', 'regex:/\A[a-z][a-z0-9_]{1,63}\z/D'],
            'intervals.*.started_at_utc' => ['required', 'string', 'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z\z/D'],
            'intervals.*.ended_at_utc' => ['required', 'string', 'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z\z/D'],
        ];
    }
}
