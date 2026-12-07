<?php

namespace App\Services\Desktop;

use App\Models\DesktopDevice;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class DesktopPresenceService
{
    public function __construct(private readonly EmployeeScopedAuthorization $authorization) {}

    public function forActor(User $actor, int $perPage = 50): LengthAwarePaginator
    {
        if ($this->authorization->hasPermission($actor, 'desktop.presence.view.all')) {
            $employees = $this->authorization->employees($actor, 'desktop.presence.view.all', ['organization']);
        } elseif ($this->authorization->hasPermission($actor, 'desktop.presence.view.department')) {
            $employees = $this->authorization->employees($actor, 'desktop.presence.view.department', ['self', 'direct_reports', 'indirect_reports']);
        } elseif ($this->authorization->hasPermission($actor, 'desktop.presence.view.team')) {
            $employees = $this->authorization->employees($actor, 'desktop.presence.view.team', ['self', 'shared_teams']);
        } else {
            $employees = $this->authorization->employees($actor, 'desktop.presence.view-own', ['self']);
        }

        $now = CarbonImmutable::now('UTC');

        return DesktopDevice::query()
            ->with('employee:id,user_id', 'employee.user:id,name')
            ->whereIn('employee_id', $employees->select('employees.id'))
            ->where('status', 'active')
            ->orderByRaw('last_heartbeat_at_utc IS NULL')
            ->orderByDesc('last_heartbeat_at_utc')
            ->orderBy('id')
            ->paginate(min(max($perPage, 1), 100))
            ->through(static function (DesktopDevice $device) use ($now): array {
                $connectionState = $device->last_heartbeat_at_utc === null
                    ? 'unknown'
                    : ($device->last_heartbeat_at_utc->greaterThanOrEqualTo($now->subSeconds((int) config('desktop.presence_online_seconds', 180))) ? 'online' : 'offline');

                $workState = 'unknown';
                if ($connectionState === 'online') {
                    $workState = $device->last_work_state === 'system_work'
                        ? ($device->last_activity_state === 'system_active' ? 'system_active' : ($device->last_activity_state === 'system_idle' ? 'system_idle' : 'unknown'))
                        : (string) $device->last_work_state;
                }

                return [
                    'employee_id' => (int) $device->employee_id,
                    'employee_name' => $device->employee?->user?->name ?? 'Employee',
                    'device_id' => (int) $device->getKey(),
                    'device_name' => $device->device_name,
                    'connection_state' => $connectionState,
                    'work_state' => $workState,
                    'last_heartbeat_at_utc' => $device->last_heartbeat_at_utc?->format('Y-m-d\TH:i:s.u\Z'),
                ];
            });
    }
}
