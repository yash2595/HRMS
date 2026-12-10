<?php

use App\Http\Middleware\AuthenticateBiometricDevice;
use App\Http\Middleware\EnsureAccountIsEligible;
use App\Http\Middleware\EnsureWorkspaceContext;
use App\Http\Middleware\ForceJsonApiResponses;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Spatie\Permission\Middleware\PermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->validateCsrfTokens(except: [
            'iclock/cdata',
            'iclock/cdata.aspx',
            'iclock/devicecmd',
            'iclock/devicecmd.aspx',
        ]);
        $middleware->statefulApi();
        $middleware->redirectGuestsTo(fn (Request $request): ?string => $request->is('api/*') || $request->expectsJson() ? null : '/');
        $middleware->api(prepend: [ForceJsonApiResponses::class]);
        $middleware->alias([
            'account.eligible' => EnsureAccountIsEligible::class,
            'workspace.context' => EnsureWorkspaceContext::class,
            'permission' => PermissionMiddleware::class,
            'biometric.device' => AuthenticateBiometricDevice::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, Throwable $exception): bool => $request->is('api/*', 'login', 'logout', 'forgot-password', 'reset-password')
                || $request->expectsJson(),
        );
    })->create();
