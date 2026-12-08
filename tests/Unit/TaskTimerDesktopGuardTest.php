<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\V1\TaskTimeController;
use App\Models\DesktopDevice;
use App\Models\User;
use App\Services\Attendance\WorkModeService;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class TaskTimerDesktopGuardTest extends TestCase
{
    public function test_browser_task_timer_start_requires_live_desktop_authorization(): void
    {
        $actor = new User;
        $request = Request::create('/');
        $workModes = new class extends WorkModeService
        {
            public bool $called = false;

            public function __construct() {}

            public function assertSystemWorkCanStart(User $actor, Request $request): void
            {
                $this->called = true;
            }
        };

        $this->guardMethod()->invoke(new TaskTimeController, $request, $actor, $workModes);

        $this->assertTrue($workModes->called);
    }

    public function test_running_desktop_task_timer_can_start_without_browser_presence_lookup(): void
    {
        $actor = new User;
        $request = Request::create('/');
        $request->attributes->set('desktop.device', new DesktopDevice);
        $workModes = new class extends WorkModeService
        {
            public bool $called = false;

            public function __construct() {}

            public function assertSystemWorkCanStart(User $actor, Request $request): void
            {
                $this->called = true;
            }
        };

        $this->guardMethod()->invoke(new TaskTimeController, $request, $actor, $workModes);

        $this->assertFalse($workModes->called);
    }

    private function guardMethod(): ReflectionMethod
    {
        $method = new ReflectionMethod(TaskTimeController::class, 'assertDesktopPresentForBrowserStart');
        $method->setAccessible(true);

        return $method;
    }
}
