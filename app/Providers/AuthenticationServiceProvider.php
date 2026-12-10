<?php

namespace App\Providers;

use App\Http\Requests\Auth\LoginRequest as SecureLoginRequest;
use App\Http\Responses\AuthenticationLoginResponse;
use App\Http\Responses\AuthenticationLogoutResponse;
use App\Http\Responses\SecureTwoFactorChallenge;
use App\Models\User;
use App\Services\Employees\AuthenticationSecurityAudit;
use App\Services\Employees\InitialOrganizationSetupService;
use App\Services\Employees\LoginLocationDecisionService;
use App\Services\Employees\SystemAccessSessionService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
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

        RateLimiter::for('login-requirements', function (Request $request): Limit {
            return Limit::perMinute(20)->by('login-requirements:'.($request->ip() ?? 'unknown'));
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
            $initialSetup = app(InitialOrganizationSetupService::class)->mayStart($user);
            $location = $request->input('location');
            $decision = app(LoginLocationDecisionService::class)->decide($user, $request, $now, $location, $initialSetup);
            if (! $decision['allowed']) {
                app(LoginRateLimiter::class)->increment($request);
                if ($decision['reason_code'] === 'LOCATION_REQUIRED') {
                    $requirementsToken = \App\Http\Controllers\Auth\LoginRequirementsController::issueFor($request, $user, $initialSetup);
                    throw new HttpResponseException(response()->json([
                        'code' => 'location_required',
                        'message' => $decision['message'],
                        'reason_code' => $decision['reason_code'],
                        'data' => ['requirements_token' => $requirementsToken],
                    ], 428)->header('Cache-Control', 'no-store, private'));
                }

                $code = match ($decision['reason_code']) {
                    'LOCATION_LOW_ACCURACY' => 'location_low_accuracy',
                    'LOCATION_OUTSIDE_BOUNDARY' => 'location_outside_boundary',
                    'SHIFT_NOT_CONFIGURED' => 'shift_not_configured',
                    default => 'location_invalid',
                };
                $status = $decision['reason_code'] === 'SHIFT_NOT_CONFIGURED' ? 503 : 422;
                throw new HttpResponseException(response()->json([
                    'code' => $code,
                    'reason_code' => $decision['reason_code'],
                    'message' => $decision['message'],
                ], $status)->header('Cache-Control', 'no-store, private'));
            }

            $mode = $decision['mode'];
            if ($mode === 'location' && is_array($location)) {
                $request->session()->put('auth.login_location_captured_at', $location['captured_at']);
                $request->session()->put('auth.login_location_payload', [
                    'latitude' => (float) $location['latitude'],
                    'longitude' => (float) $location['longitude'],
                    'accuracy_meters' => (float) $location['accuracy_meters'],
                    'captured_at' => $location['captured_at'],
                ]);
            } else {
                $request->session()->forget(['auth.login_location_captured_at', 'auth.login_location_payload']);
            }

            $request->session()->put('auth.login_mode_pending', $mode);
            if ($initialSetup) {
                $request->session()->put('auth.initial_organization_setup_pending', (int) $user->getKey());
            } else {
                $request->session()->forget('auth.initial_organization_setup_pending');
            }

            return $user;
        });
    }
}
