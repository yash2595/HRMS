<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireDesktopTls
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isSecure()) {
            $allowLoopback = config('desktop.allow_loopback_http') === true
                && in_array($request->getHost(), ['127.0.0.1', 'localhost', '::1'], true);
            if (! $allowLoopback) {
                return response()->json(['message' => 'A verified HTTPS connection is required.'], 426)
                    ->header('Cache-Control', 'no-store, private');
            }
        }

        return $next($request);
    }
}
