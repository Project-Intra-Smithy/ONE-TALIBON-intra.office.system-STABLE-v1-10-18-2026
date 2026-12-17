<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Workflow\Authorization\WorkRequestRecipientEligibility;
use App\Models\Department;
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

        return [
            'departments' => $departments,
            'assignableEmployees' => $assignableEmployees,
            'actorDepartmentId' => $departmentId,
            'actorEmployeeId' => $actorEmployeeId,
            'intraOfficeDirectEnabled' => $intraOfficeEnabled,
            'requestCategories' => config('work_requests.categories', []),
            'actionOptions' => config('work_requests.actions', []),
        ];
    }
}
