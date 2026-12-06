<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\ReportingRelationship;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

class OrganizationChartService
{
    private const MAX_VISIBLE_EMPLOYEES = 5000;

    public function __construct(private readonly EmployeeScopedAuthorization $scope) {}

    /** @return array{data: list<array{employee_id: int, employee_name: string, designation_name: string, reports_to_employee_id: int|null, reports_to_employee_name: string|null}>, meta: array<string, int|string>} */
    public function page(User $actor, int $perPage): array
    {
        Gate::forUser($actor)->authorize('viewOrganizationChart', Employee::class);

        if ($this->scope->hasPermission($actor, 'organization.chart.view')) {
            $permission = 'organization.chart.view';
            $scopes = ['organization'];
            $scopeName = 'organization';
        } else {
            $permission = 'employees.chart.view';
            $scopes = ['self', 'direct_reports', 'indirect_reports'];
            $scopeName = 'reporting_line';
        }

        $employees = $this->scope->employees($actor, $permission, $scopes)
            ->select('employees.id')
            ->orderBy('employees.id');
        $total = (clone $employees)->count();

        if ($total > self::MAX_VISIBLE_EMPLOYEES) {
            abort(413, 'The organization chart exceeds the configured safe result limit.');
        }

        $page = $employees->paginate($perPage);
        $employeeIds = array_map('intval', $page->getCollection()->modelKeys());
        $visibleEmployees = (clone $employees)
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->join('designations', 'designations.id', '=', 'employees.designation_id')
            ->select(['employees.id', 'users.name', 'designations.name as designation_name'])
            ->get()
            ->keyBy(static fn (Employee $employee): int => (int) $employee->getKey());
        $visibleIds = $visibleEmployees->keys()->map(static fn ($id): int => (int) $id)->all();
        $now = CarbonImmutable::now('UTC');

        $relationships = $employeeIds === []
            ? collect()
            : ReportingRelationship::query()
                ->whereIn('employee_id', $employeeIds)
                ->whereIn('reports_to_employee_id', $visibleIds)
                ->where('relationship_type', 'primary')
                ->whereIn('status', ['active', 'scheduled'])
                ->where('effective_from', '<=', $now)
                ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', $now))
                ->orderBy('employee_id')
                ->get(['employee_id', 'reports_to_employee_id']);

        $parentByEmployee = $relationships->mapWithKeys(static fn (ReportingRelationship $relationship): array => [
            (int) $relationship->employee_id => (int) $relationship->reports_to_employee_id,
        ]);
        $data = collect($employeeIds)->map(static function (int $employeeId) use ($visibleEmployees, $parentByEmployee): array {
            $employee = $visibleEmployees->get($employeeId);
            $managerId = $parentByEmployee->get($employeeId);

            return [
                'employee_id' => $employeeId,
                'employee_name' => (string) $employee->name,
                'designation_name' => (string) $employee->designation_name,
                'reports_to_employee_id' => $managerId,
                'reports_to_employee_name' => $managerId === null ? null : $visibleEmployees->get($managerId)?->name,
            ];
        })->all();

        return [
            'data' => $data,
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $total,
                'scope' => $scopeName,
            ],
        ];
    }
}
