<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DesktopHeartbeatRequest extends FormRequest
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
            'activity_state' => ['required', 'in:system_active,system_idle,unknown'],
            'client_time_utc' => ['required', 'string', 'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z\z/D'],
            'system_access_session_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
