<?php

namespace App\Http\Responses;

use App\Models\User;
use App\Services\Desktop\DesktopSessionHandoffService;
use App\Services\Employees\AuthenticationSecurityAudit;
use App\Services\Employees\InitialOrganizationSetupService;
use App\Services\Employees\LoginLocationPolicy;
use App\Services\Employees\SystemAccessSessionService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\LoginResponse;

class AuthenticationLoginResponse implements LoginResponse
{
    public function toResponse($request): JsonResponse
    {
        $user = $request->user('web');

        $desktopCompanion = null;
        if ($user instanceof User) {
            if ($user->two_factor_confirmed_at !== null) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json(['message' => 'Authentication is temporarily unavailable.'], 503);
            }

            $mode = $request->session()->pull('auth.login_mode_pending');
            $request->session()->forget('auth.login_location_captured_at');
            $policyLocationStatus = $request->session()->pull('auth.login_policy_location_status');
            $location = $request->session()->pull('auth.login_location_payload');
            $setupUserId = (int) $request->session()->pull('auth.initial_organization_setup_pending', 0);
            $initialSetup = $setupUserId === (int) $user->getKey()
                && app(InitialOrganizationSetupService::class)->mayStart($user);
            $temporaryGeofenceBypass = $mode === 'temporary_geofence_exempt'
                && ! $initialSetup && $user->employee !== null
                && app(LoginLocationPolicy::class)->temporaryGeofenceBypassActive();
            if (! in_array($mode, ['location', 'wfh_exempt', 'admin_exempt', 'temporary_geofence_exempt', 'policy_no_location'], true)
                || ($mode === 'policy_no_location' && ($user->employee === null || ! is_string($policyLocationStatus)))
                || ($mode === 'admin_exempt' && ! $user->hasRole('Admin', 'web'))
                || ($mode === 'temporary_geofence_exempt' && ! $temporaryGeofenceBypass)) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json(['message' => 'Authentication is temporarily unavailable.'], 503);
            }
            if ($setupUserId !== 0 && ! $initialSetup) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json(['message' => 'Authentication is temporarily unavailable.'], 503);
            }

            $exempt = $mode === 'wfh_exempt';
            $adminExempt = $mode === 'admin_exempt';
            if ($initialSetup && ($exempt || $temporaryGeofenceBypass || (! $adminExempt && ! is_array($location)))) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json(['message' => 'A fresh location is required for initial organization setup.'], 428);
            }

            if (in_array($mode, ['location', 'wfh_exempt', 'policy_no_location'], true) && ! $initialSetup) {
                try {
                    $policyLocationStatus = match ($mode) {
                        'location' => is_array($location)
                            ? app(\App\Services\Employees\OfficeGeofenceService::class)
                                ->classify($user->employee, $location, CarbonImmutable::now('UTC'))['location_status']
                            : 'UNVERIFIABLE',
                        'wfh_exempt' => 'UNVERIFIABLE',
                        default => $policyLocationStatus,
                    };
                    $policyInput = app(\App\Services\Attendance\AttendancePolicyContextResolver::class)
                        ->forLogin($user->employee, CarbonImmutable::now('UTC'), $policyLocationStatus);
                    $decision = app(\App\Services\Attendance\AttendancePolicyDecisionService::class)
                        ->evaluateAndRecord($policyInput, (int) $user->employee->getKey(), 'login');
                } catch (\Throwable) {
                    Auth::guard('web')->logout();
                    $request->session()->invalidate();
                    $request->session()->regenerateToken();

                    return response()->json(['message' => 'Authentication is temporarily unavailable.'], 503);
                }
                if (! $decision['allowed']) {
                    Auth::guard('web')->logout();
                    $request->session()->invalidate();
                    $request->session()->regenerateToken();

                    return response()->json([
                        'code' => 'attendance_policy_denied',
                        'reason' => $decision['count_reason'],
                        'required_action' => $decision['required_action'],
                        'message' => 'Your shift or approval changed during sign-in. Check the attendance guidance and try again.',
                    ], 422)->header('Cache-Control', 'no-store, private');
                }
            }

            try {
                DB::transaction(function () use ($user, $request, $location, $exempt, $adminExempt, $temporaryGeofenceBypass, $initialSetup): void {
                    app(SystemAccessSessionService::class)->recordLogin($user, $request, $initialSetup ? null : (is_array($location) ? $location : null));
                    $action = $initialSetup ? 'auth.initial_organization_setup' : ($exempt ? 'auth.wfh_exemption_used' : ($adminExempt ? 'auth.admin_location_exemption_used' : ($temporaryGeofenceBypass ? 'auth.temporary_geofence_bypass_used' : 'auth.location_login')));
                    app(AuthenticationSecurityAudit::class)->record($user, $action);
                    if ($initialSetup && $adminExempt) {
                        app(AuthenticationSecurityAudit::class)->record($user, 'auth.admin_location_exemption_used');
                    }
                }, 3);
            } catch (\Throwable) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json(['message' => 'Authentication is temporarily unavailable.'], 503);
            }

            if ($exempt) {
                $request->session()->put('auth.wfh_exempt', $user->id);
            } else {
                $request->session()->forget('auth.wfh_exempt');
            }
            if ($initialSetup) {
                app(InitialOrganizationSetupService::class)->markPending($request, $user);
            } else {
                app(InitialOrganizationSetupService::class)->clear($request);
            }
            $request->session()->forget(['auth.field_duty_id', 'auth.field_duty_pending']);

            User::query()
                ->whereKey($user->getKey())
                ->where('account_status', 'active')
                ->update(['last_login_at' => CarbonImmutable::now('UTC')]);

            if (! $initialSetup) {
                try {
                    $desktopCompanion = app(DesktopSessionHandoffService::class)->issueForAuthenticatedSession($user, $request);
                } catch (\Throwable) {
                    // Desktop discovery is optional and must never change a successful login response.
                }
            }
        }

        $response = ['message' => 'Authenticated.'];
        if ($desktopCompanion !== null) {
            $response['desktop_companion'] = $desktopCompanion;
        }

        return response()->json($response)->header('Cache-Control', 'no-store, private');
    }
}
