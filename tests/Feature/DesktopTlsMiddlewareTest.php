<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireDesktopTls;
use Illuminate\Http\Request;
use Tests\TestCase;

class DesktopTlsMiddlewareTest extends TestCase
{
    public function test_http_is_allowed_only_for_explicit_local_loopback_review_requests(): void
    {
        config(['app.env' => 'local', 'desktop.allow_loopback_http' => true]);
        $middleware = new RequireDesktopTls;

        foreach ([
            ['http://127.0.0.1/api/v1/desktop/heartbeat', '127.0.0.1'],
            ['http://localhost/api/v1/desktop/heartbeat', '127.0.0.1'],
            ['http://[::1]/api/v1/desktop/heartbeat', '::1'],
        ] as [$url, $peer]) {
            $request = Request::create($url, 'POST', [], [], [], ['REMOTE_ADDR' => $peer]);
            $response = $middleware->handle($request, static fn () => response()->noContent());
            $this->assertSame(204, $response->getStatusCode());
        }
    }

    public function test_http_remains_blocked_for_remote_peers_non_loopback_hosts_and_non_local_environments(): void
    {
        config(['app.env' => 'local', 'desktop.allow_loopback_http' => true]);
        $middleware = new RequireDesktopTls;

        foreach ([
            ['http://127.0.0.1/api/v1/desktop/heartbeat', '192.0.2.10'],
            ['http://hrms.example.test/api/v1/desktop/heartbeat', '127.0.0.1'],
        ] as [$url, $peer]) {
            $request = Request::create($url, 'POST', [], [], [], ['REMOTE_ADDR' => $peer]);
            $response = $middleware->handle($request, static fn () => response()->noContent());
            $this->assertSame(426, $response->getStatusCode());
        }

        config(['app.env' => 'production']);
        $request = Request::create('http://127.0.0.1/api/v1/desktop/heartbeat', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $response = $middleware->handle($request, static fn () => response()->noContent());
        $this->assertSame(426, $response->getStatusCode());
    }

    public function test_https_is_still_accepted_when_loopback_review_mode_is_disabled(): void
    {
        config(['app.env' => 'production', 'desktop.allow_loopback_http' => false]);
        $request = Request::create('https://hrms.example.test/api/v1/desktop/heartbeat', 'POST');
        $response = (new RequireDesktopTls)->handle($request, static fn () => response()->noContent());

        $this->assertSame(204, $response->getStatusCode());
    }
}
