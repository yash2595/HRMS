<?php

return [
    'api_base_url' => env('EEV_API_BASE_URL'),
    'allow_loopback_http' => env('EEV_DESKTOP_ALLOW_LOOPBACK_HTTP', false) === true
        || env('EEV_DESKTOP_ALLOW_LOOPBACK_HTTP', false) === 'true',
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
    'system_work_required_heartbeat_max_age_seconds' => (int) env('DESKTOP_HEARTBEAT_FRESHNESS_SECONDS', 90),
    'mid_session_heartbeat_grace_seconds' => (int) env('DESKTOP_MID_SESSION_HEARTBEAT_GRACE_SECONDS', 180),
    'count_grace_period_as_tracked' => (bool) env('DESKTOP_COUNT_GRACE_AS_TRACKED', false),
    'invalid_checkins_feature_deployed_at' => env('SYSTEM_WORK_ENFORCEMENT_DEPLOYED_AT'),
    'presence_online_seconds' => 45,
    'allow_loopback_http' => filter_var(env('DESKTOP_ALLOW_LOOPBACK_HTTP', false), FILTER_VALIDATE_BOOL),
    'session_handoff_ttl_seconds' => 90,
    'session_pulse_interval_seconds' => 60,
    'maximum_browser_session_hours' => (int) env('DESKTOP_MAXIMUM_BROWSER_SESSION_HOURS', 12),
];
