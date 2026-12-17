<?php

declare(strict_types=1);

namespace App\Domain\Workflow\Authorization;

use App\Models\Employee;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Single authoritative active-recipient eligibility check for Work Request
 * direct assignment and reassignment across both Eloquent and custody paths.
 *
 * A recipient is eligible only when:
 * - their department is active and routable,
 * - their employee record belongs to that department, is active, and has null separation_date,
 * - their linked portal user account is active, account_status = 'active', and not suspended.
 */
final class WorkRequestRecipientEligibility
{
    /**
     * @param  array<int, int>|int  $departmentIds
     */
    public function eligibleEmployeesQuery(array|int $departmentIds): Builder
    {
        $ids = is_array($departmentIds) ? array_values(array_unique(array_map('intval', $departmentIds))) : [(int) $departmentIds];

        return Employee::query()
            ->whereIn('department_id', $ids === [] ? [-1] : $ids)
            ->where('employment_status', 'active')
            ->whereNull('separation_date')
            ->whereNotNull('user_id')
            ->whereHas('department', static fn (Builder $dept) => $dept
                ->where('is_active', true)
                ->where('is_routable', true))
            ->whereHas('user', static fn (Builder $user) => $user
                ->where('is_active', true)
                ->where('account_status', 'active')
                ->whereNull('suspended_at'));
    }

    public function findEligibleEmployee(int $employeeId, int $departmentId): ?Employee
    {
        return $this->eligibleEmployeesQuery($departmentId)
            ->whereKey($employeeId)
            ->first();
    }

    public function isEligibleEmployee(int $employeeId, int $departmentId): bool
    {
        return $this->eligibleEmployeesQuery($departmentId)
            ->whereKey($employeeId)
            ->exists();
    }

    public function isEligibleEmployeeOnConnection(
        ConnectionInterface $connection,
        int $employeeId,
        int $departmentId,
    ): bool {
        return $connection->table('employees')
            ->join('departments', 'departments.id', '=', 'employees.department_id')
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->where('employees.id', $employeeId)
            ->where('employees.department_id', $departmentId)
            ->where('employees.employment_status', 'active')
            ->whereNull('employees.separation_date')
            ->where('departments.is_active', true)
            ->where('departments.is_routable', true)
            ->where('users.is_active', true)
            ->where('users.account_status', 'active')
            ->whereNull('users.suspended_at')
            ->limit(1)
            ->value('employees.id') !== null;
    }
}
