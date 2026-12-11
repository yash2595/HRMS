<?php

return [
    'api_base_url' => env('EEV_API_BASE_URL'),
    // The middleware still limits this opt-in to local app env + loopback host/peer.
    // Preserve the older env name while honoring the documented EEV-specific flag.
    'allow_loopback_http' => filter_var(env('EEV_DESKTOP_ALLOW_LOOPBACK_HTTP', false), FILTER_VALIDATE_BOOL)
        || filter_var(env('DESKTOP_ALLOW_LOOPBACK_HTTP', false), FILTER_VALIDATE_BOOL),
    'enrollment_ttl_minutes' => 5,
    'credential_ttl_days' => 30,
    'offline_authorization_minutes' => 5,
    'maximum_sync_age_hours' => 24,
    'maximum_future_skew_seconds' => 30,
    'maximum_client_clock_skew_seconds' => 120,
    'maximum_interval_seconds' => 300,
    'maximum_batch_intervals' => 50,
    'maximum_batch_bytes' => 65536,
    'heartbeat_seconds' => 15,
    'idle_threshold_seconds' => (int) env('DESKTOP_IDLE_THRESHOLD_SECONDS', 300),
    'system_work_required_heartbeat_max_age_seconds' => (int) env('DESKTOP_HEARTBEAT_FRESHNESS_SECONDS', 90),
    'mid_session_heartbeat_grace_seconds' => (int) env('DESKTOP_MID_SESSION_HEARTBEAT_GRACE_SECONDS', 180),
    'count_grace_period_as_tracked' => (bool) env('DESKTOP_COUNT_GRACE_AS_TRACKED', false),
    // Every new work session requires a healthy paired EEV desktop.
    'require_pairing_for_clock_in' => true,
    'pairing_enforced_after_utc' => env('DESKTOP_PAIRING_ENFORCED_AFTER_UTC'),
    'pairing_employee_allowlist' => array_values(array_filter(array_map(
        'intval', explode(',', (string) env('DESKTOP_PAIRING_EMPLOYEE_ALLOWLIST', '')),
    ), static fn (int $employeeId): bool => $employeeId > 0)),
    'clock_in_exemption_min_reason_length' => (int) env('DESKTOP_CLOCK_IN_EXEMPTION_MIN_REASON_LENGTH', 10),
    'clock_in_exemption_max_days' => (int) env('DESKTOP_CLOCK_IN_EXEMPTION_MAX_DAYS', 30),
    'invalid_checkins_feature_deployed_at' => env('SYSTEM_WORK_ENFORCEMENT_DEPLOYED_AT'),
    'presence_online_seconds' => 45,
    'session_handoff_ttl_seconds' => 90,
    'session_pulse_interval_seconds' => 60,
    'maximum_browser_session_hours' => (int) env('DESKTOP_MAXIMUM_BROWSER_SESSION_HOURS', 12),
];
