<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireDesktopTls
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isSecure() && ! $this->isExplicitLocalLoopbackReviewRequest($request)) {
            return response()->json(['message' => 'A verified HTTPS connection is required.'], 426)
                ->header('Cache-Control', 'no-store, private');
        }

        return $next($request);
    }

    private function isExplicitLocalLoopbackReviewRequest(Request $request): bool
    {
        if (config('app.env') !== 'local' || config('desktop.allow_loopback_http') !== true) {
            return false;
        }

        $host = strtolower(trim($request->getHost(), '[]'));
        if (! in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return false;
        }

        // Use the direct socket peer rather than forwarded headers, which are not
        // trustworthy on an HTTP review connection.
        $peer = $request->server->get('REMOTE_ADDR');
        $packed = is_string($peer) ? @inet_pton($peer) : false;

        return $packed === "\x7f\x00\x00\x01"
            || (is_string($packed) && strlen($packed) === 4 && ord($packed[0]) === 127)
            || $packed === str_repeat("\x00", 15)."\x01";
    }
}
