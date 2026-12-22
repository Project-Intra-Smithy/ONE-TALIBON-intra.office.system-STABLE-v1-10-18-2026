<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Workflow\Authorization\WorkRequestRecipientEligibility;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Models\WorkflowTransaction;
use Illuminate\Support\Facades\Gate;

final class WorkRequestCreationOptions
{
    public function __construct(
        private readonly WorkRequestRecipientEligibility $recipients,
    ) {}

    public function for(User $actor): array
    {
        Gate::forUser($actor)->authorize('create', WorkflowTransaction::class);
        $actor->loadMissing('employee');
        $departmentId = $actor->employee?->department_id ? (int) $actor->employee->department_id : null;
        $actorEmployeeId = $actor->employee?->id ? (int) $actor->employee->id : null;
        $intraOfficeEnabled = (bool) config('workflow.intra_office_direct.enabled', true);

        $departments = Department::query()->activeRoutable()
            ->when(
                $departmentId !== null && ! $intraOfficeEnabled,
                fn ($query) => $query->where('id', '!=', $departmentId),
            )
            ->orderBy('branch')->orderBy('sort_order')->orderBy('name')
            ->get(['id', 'code', 'name', 'short_name', 'branch', 'office_type']);

        $departmentIds = $departments->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $assignableEmployees = $this->recipients
            ->eligibleEmployeesQuery($departmentIds)
            ->when(
                $departmentId !== null && $actorEmployeeId !== null,
                static fn ($query) => $query->where(static function ($scoped) use ($departmentId, $actorEmployeeId): void {
                    $scoped->where('department_id', '!=', $departmentId)
                        ->orWhere('id', '!=', $actorEmployeeId);
                }),
            )
            ->orderBy('department_id')->orderBy('full_name')
            ->get(['id', 'employee_number', 'full_name', 'department_id', 'position_title']);

        if ($departmentId !== null && $intraOfficeEnabled) {
            $hasSameOfficeColleague = $assignableEmployees->contains(
                static fn ($employee): bool => (int) $employee->department_id === $departmentId,
            );

            if (! $hasSameOfficeColleague) {
                $departments = $departments
                    ->reject(static fn ($department): bool => (int) $department->id === $departmentId)
                    ->values();
            }
        }

        // Annotate each receiving office with active staffing counts so employees see
        // an immediate heads-up before routing to an unstaffed or technical-only office.
        $staffCounts = Employee::query()
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->whereIn('employees.department_id', $departmentIds)
            ->where('employees.employment_status', 'active')
            ->whereNull('employees.separation_date')
            ->where('users.is_active', true)
            ->where('users.account_status', 'active')
            ->whereNull('users.suspended_at')
            ->groupBy('employees.department_id')
            ->selectRaw("employees.department_id, count(*) as active_users, sum(case when users.role = 'department_head' then 1 else 0 end) as active_heads")
            ->get()
            ->keyBy('department_id');

        $departments = $departments->map(static function (Department $department) use ($staffCounts): array {
            $counts = $staffCounts->get($department->id);

            return [
                'id' => (int) $department->id,
                'code' => (string) $department->code,
                'name' => (string) $department->name,
                'short_name' => $department->short_name,
                'branch' => $department->branch,
                'office_type' => $department->office_type,
                'active_user_count' => (int) ($counts->active_users ?? 0),
                'active_head_count' => (int) ($counts->active_heads ?? 0),
            ];
        })->values();

        return [
            'departments' => $departments,
            'assignableEmployees' => $assignableEmployees,
            'actorDepartmentId' => $departmentId,
            'actorEmployeeId' => $actorEmployeeId,
            'intraOfficeDirectEnabled' => $intraOfficeEnabled,
            'requestCategories' => config('work_requests.categories', []),
            'actionOptions' => config('work_requests.actions', []),
            'priorityLabels' => config('work_requests.priority_labels', [
                'normal' => 'Routine',
                'high' => 'Urgent',
                'urgent' => 'Immediate',
            ]),
            'directionOptions' => config('work_requests.directions', [
                'incoming' => 'Incoming',
                'internal' => 'Internal',
                'outgoing' => 'Outgoing',
            ]),
            'routingPurposeOptions' => config('work_requests.routing_purposes', []),
            'informationalActions' => config('work_requests.informational_actions', [
                'For Information',
                'For Filing / Record',
            ]),
        ];
    }
}
