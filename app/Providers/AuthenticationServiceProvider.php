<?php

namespace App\Providers;

use App\Http\Requests\Auth\LoginRequest as SecureLoginRequest;
use App\Http\Responses\AuthenticationLoginResponse;
use App\Http\Responses\AuthenticationLogoutResponse;
use App\Http\Responses\SecureTwoFactorChallenge;
use App\Models\User;
use App\Services\Employees\AuthenticationSecurityAudit;
use App\Services\Employees\InitialOrganizationSetupService;
use App\Services\Employees\LoginLocationPolicy;
use App\Services\Employees\OfficeGeofenceService;
use App\Services\Employees\SystemAccessSessionService;
use App\Services\Employees\WfhEligibilityResolver;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider as TwoFactorAuthenticationProviderContract;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\LoginRequest as FortifyLoginRequest;
use Laravel\Fortify\LoginRateLimiter;
use Laravel\Fortify\TwoFactorAuthenticationProvider as FortifyTwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;

class AuthenticationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Fortify::ignoreRoutes();
        $this->app->bind(FortifyLoginRequest::class, SecureLoginRequest::class);
        $this->app->singleton(LoginResponseContract::class, AuthenticationLoginResponse::class);
        $this->app->singleton(LogoutResponseContract::class, AuthenticationLogoutResponse::class);
        $this->app->singleton(TwoFactorAuthenticationProviderContract::class, function ($app): FortifyTwoFactorAuthenticationProvider {
            return new FortifyTwoFactorAuthenticationProvider(
                $app->make(Google2FA::class),
                $app->make('cache')->store('mfa'),
            );
        });
    }

    public function boot(): void
    {
        Event::listen(Logout::class, function (Logout $event): void {
            if ($event->user instanceof User) {
                try {
                    app(SystemAccessSessionService::class)->recordLogout($event->user, request());
                } catch (\Throwable) {
                    // Authentication logout must still invalidate the browser session.
                }
            }
        });

        Fortify::redirectUserForTwoFactorAuthenticationUsing(
            fn ($app): SecureTwoFactorChallenge => $app->make(SecureTwoFactorChallenge::class),
        );

        ResetPassword::createUrlUsing(function (User $user, string $token): string {
            $url = rtrim((string) config('app.password_recovery_url'), '/');

            return $url.'?'.http_build_query([
                'token' => $token,
                'email' => $user->getEmailForPasswordReset(),
            ], '', '&', PHP_QUERY_RFC3986);
        });

        RateLimiter::for('login', function (Request $request): array {
            $email = Str::transliterate(Str::lower((string) $request->input('email', '')));
            $ip = $request->ip() ?? 'unknown';

            return [
                Limit::perMinute(5)->by('login:'.$ip.':'.hash('sha256', $email)),
                Limit::perMinute(30)->by('login-ip:'.$ip),
            ];
        });

        RateLimiter::for('two-factor', function (Request $request): Limit {
            $pending = $request->session()->get('auth.mfa.pending', []);
            $challenge = is_array($pending) ? (string) ($pending['challenge_digest'] ?? '') : '';

            return Limit::perMinute(5)->by('mfa:'.($request->ip() ?? 'unknown').':'.hash('sha256', $challenge));
        });

        RateLimiter::for('mfa-sensitive', function (Request $request): Limit {
            $userId = (string) ($request->user()?->getAuthIdentifier() ?? 'guest');

            return Limit::perMinute(10)->by('mfa-settings:'.($request->ip() ?? 'unknown').':'.$userId);
        });

        Fortify::authenticateUsing(function (Request $request): ?User {
            $user = User::query()
                ->with('employee')
                ->where(function ($query) use ($request): void {
                    $identity = trim((string) $request->input(Fortify::username()));
                    if (str_contains($identity, '@')) {
                        $query->where('email', mb_strtolower($identity));
                    } else {
                        $query->whereHas('employee', fn ($employee) => $employee->where('employee_number', $identity));
                    }
                })
                ->first();

            if ($user === null || ! Hash::check((string) $request->input('password'), $user->getAuthPassword())) {
                return null;
            }

            if (! $user->canCompleteAuthentication()) {
                return null;
            }

            $now = CarbonImmutable::now('UTC');
            $adminLocationExempt = $user->hasRole('Admin', 'web');
            $initialSetup = app(InitialOrganizationSetupService::class)->mayStart($user);
            $temporaryGeofenceBypass = ! $adminLocationExempt && ! $initialSetup && $user->employee !== null
                && app(LoginLocationPolicy::class)->temporaryGeofenceBypassActive($now);
            $location = ($adminLocationExempt || $temporaryGeofenceBypass) ? null : $request->input('location');
            $employee = $user->employee;
            $policyLocationStatus = null;
            if (! $adminLocationExempt && ! $temporaryGeofenceBypass && ! $initialSetup && $employee !== null) {
                $locationStatus = 'UNVERIFIABLE';
                $validInsideLocation = null;
                if ($location !== null) {
                    $error = app(LoginLocationPolicy::class)->error($location, $now);
                    if ($error === null) {
                        try {
                            $geofence = app(OfficeGeofenceService::class);
                            $geofence->assertNotReplayed($employee, $location);
                            $locationStatus = $geofence->classify($employee, $location, $now)['location_status'];
                            if ($locationStatus === 'INSIDE') {
                                $validInsideLocation = [
                                    'latitude' => (float) $location['latitude'],
                                    'longitude' => (float) $location['longitude'],
                                    'accuracy_meters' => (float) $location['accuracy_meters'],
                                    'captured_at' => $location['captured_at'],
                                ];
                            }
                        } catch (ValidationException) {
                            $locationStatus = 'UNVERIFIABLE';
                        }
                    }
                }

                try {
                    $policyInput = app(\App\Services\Attendance\AttendancePolicyContextResolver::class)
                        ->forLogin($employee, $now, $locationStatus);
                    $policy = app(\App\Services\Attendance\AttendancePolicyDecisionService::class)
                        ->evaluateAndRecord($policyInput, (int) $employee->getKey(), 'login');
                } catch (\Throwable) {
                    abort(503, 'Authentication is temporarily unavailable.');
                }

                if (! $policy['allowed']) {
                    $reason = (string) ($policy['count_reason'] ?? 'ATTENDANCE_POLICY_DENIED');
                    app(LoginRateLimiter::class)->increment($request);
                    app(AuthenticationSecurityAudit::class)->record($user, 'auth.attendance_policy_denied', $reason);

                    $status = $policy['required_action'] === 'REQUEST_WFH' ? 428 : 422;
                    $message = $policy['required_action'] === 'REQUEST_WFH'
                        ? 'You are outside the office during your shift. Request WFH approval, then try again.'
                        : 'Your sign-in could not be verified against the attendance policy. Check your location and shift, then try again.';

                    throw new HttpResponseException(response()->json([
                        'code' => 'attendance_policy_denied',
                        'reason' => $reason,
                        'required_action' => $policy['required_action'],
                        'message' => $message,
                    ], $status));
                }

                $wfhActive = (bool) ($policyInput['wfh_active'] ?? false);
                $mode = $wfhActive && $validInsideLocation === null
                    ? 'wfh_exempt'
                    : ($validInsideLocation === null ? 'policy_no_location' : 'location');
                $policyLocationStatus = $locationStatus;
                if ($validInsideLocation !== null) {
                    $request->session()->put('auth.login_location_captured_at', $validInsideLocation['captured_at']);
                    $request->session()->put('auth.login_location_payload', $validInsideLocation);
                } else {
                    $request->session()->forget(['auth.login_location_captured_at', 'auth.login_location_payload']);
                }
            } else {
                if ($adminLocationExempt) {
                    $mode = 'admin_exempt';
                } elseif ($temporaryGeofenceBypass) {
                    $mode = 'temporary_geofence_exempt';
                } elseif ($location === null) {
                    try {
                        $exempt = ! $initialSetup && $employee !== null
                            && app(WfhEligibilityResolver::class)->isEligible($employee, $now);
                    } catch (\Throwable) {
                        abort(503, 'Authentication is temporarily unavailable.');
                    }
                    if (! $exempt) {
                        app(LoginRateLimiter::class)->increment($request);
                        app(AuthenticationSecurityAudit::class)->record($user, 'auth.location_rejected', 'missing');

                        throw new HttpResponseException(response()->json([
                            'code' => 'location_required',
                            'message' => 'Location is required to complete sign in.',
                        ], 428));
                    }
                    $mode = 'wfh_exempt';
                } else {
                    $mode = 'location';
                }

                if ($location !== null) {
                    $error = $employee === null ? 'office_assignment' : app(LoginLocationPolicy::class)->error($location, $now);
                    if ($error === null) {
                        try {
                            $geofence = app(OfficeGeofenceService::class);
                            $geofence->assertNotReplayed($employee, $location);
                        } catch (ValidationException) {
                            $error = 'location_replayed';
                        }
                    }
                    if ($error === null) {
                        try {
                            if (! $initialSetup) {
                                $geofence->verify($employee, $location, $now);
                            }
                        } catch (ValidationException) {
                            $error = 'office_geofence';
                        }
                    }
                    if ($error !== null) {
                        app(LoginRateLimiter::class)->increment($request);
                        Log::notice('auth.location_rejected', ['reason' => $error]);
                        app(AuthenticationSecurityAudit::class)->record($user, 'auth.location_rejected', $error);

                        throw new HttpResponseException(response()->json([
                            'code' => 'location_invalid',
                            'message' => 'The submitted location is invalid.',
                        ], 422));
                    }

                    $request->session()->put('auth.login_location_captured_at', $location['captured_at']);
                    $request->session()->put('auth.login_location_payload', [
                        'latitude' => (float) $location['latitude'],
                        'longitude' => (float) $location['longitude'],
                        'accuracy_meters' => (float) $location['accuracy_meters'],
                        'captured_at' => $location['captured_at'],
                    ]);
                }
            }

            $request->session()->put('auth.login_mode_pending', $mode);
            if ($policyLocationStatus !== null) {
                $request->session()->put('auth.login_policy_location_status', $policyLocationStatus);
            } else {
                $request->session()->forget('auth.login_policy_location_status');
            }
            if ($initialSetup) {
                $request->session()->put('auth.initial_organization_setup_pending', (int) $user->getKey());
            } else {
                $request->session()->forget('auth.initial_organization_setup_pending');
            }

            return $user;
        });
    }
}
