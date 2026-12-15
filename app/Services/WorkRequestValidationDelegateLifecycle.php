<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Models\WorkRequestValidationDelegate;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Enforces permanent terminal revocation of same-office Work Request alternate
 * validator designations upon transfer, separation, employment ineligibility,
 * unlinking, removal, account suspension/deactivation, or office deactivation.
 *
 * Returning or reinstated personnel never automatically regain prior grants.
 */
final class WorkRequestValidationDelegateLifecycle
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public static function register(): void
    {
        Employee::updated(static function (Employee $employee): void {
            $lifecycle = app(self::class);

            if ($employee->wasChanged('user_id')) {
                $previousUserId = $employee->getOriginal('user_id');
                if ($previousUserId !== null) {
                    $lifecycle->revokeActiveForUser((int) $previousUserId, 'employee_unlinked');
                }
            }

            if ($employee->user_id === null) {
                return;
            }

            $reason = null;
            if ($employee->wasChanged('department_id')) {
                $reason = 'department_transfer';
            } elseif ($employee->wasChanged('separation_date') && $employee->separation_date !== null) {
                $reason = 'employee_separation';
            } elseif ($employee->wasChanged('employment_status') && $employee->employment_status !== 'active') {
                $reason = 'employment_ineligible';
            }

            if ($reason !== null) {
                $lifecycle->revokeActiveForUser((int) $employee->user_id, $reason);
            }
        });

        Employee::deleted(static function (Employee $employee): void {
            $userId = $employee->user_id ?? $employee->getOriginal('user_id');
            if ($userId !== null) {
                app(self::class)->revokeActiveForUser((int) $userId, 'employee_removed');
            }
        });

        User::updated(static function (User $user): void {
            $reason = null;
            if ($user->wasChanged('account_status') && $user->account_status !== 'active') {
                $reason = 'account_'.$user->account_status;
            } elseif ($user->wasChanged('is_active') && ! $user->is_active) {
                $reason = 'account_deactivated';
            } elseif ($user->wasChanged('suspended_at') && $user->suspended_at !== null) {
                $reason = 'account_suspended';
            }

            if ($reason !== null) {
                app(self::class)->revokeActiveForUser((int) $user->getKey(), $reason);
            }
        });

        Department::updated(static function (Department $department): void {
            if (($department->wasChanged('is_active') && ! $department->is_active)
                || ($department->wasChanged('is_routable') && ! $department->is_routable)) {
                app(self::class)->revokeActiveForDepartment((int) $department->getKey(), 'department_deactivated');
            }
        });
    }

    public function revokeActiveForUser(int $userId, string $reason): int
    {
        return $this->runFailClosed(function () use ($userId, $reason): int {
            $active = WorkRequestValidationDelegate::query()
                ->active()
                ->where('user_id', $userId)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            return $this->revokeGrants($active, $reason);
        });
    }

    public function revokeActiveForDepartment(int $departmentId, string $reason): int
    {
        return $this->runFailClosed(function () use ($departmentId, $reason): int {
            $active = WorkRequestValidationDelegate::query()
                ->active()
                ->where('department_id', $departmentId)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            return $this->revokeGrants($active, $reason);
        });
    }

    /**
     * @param  Collection<int, WorkRequestValidationDelegate>  $active
     */
    private function revokeGrants($active, string $reason): int
    {
        if ($active->isEmpty()) {
            return 0;
        }

        $actor = Auth::user();
        $actorUser = $actor instanceof User ? $actor : null;
        $now = now();

        foreach ($active as $grant) {
            $grant->update([
                'revoked_at' => $now,
                'revoked_by_user_id' => $actorUser?->id,
                'revocation_reason' => $reason,
            ]);

            $this->audit->record(
                $actorUser,
                'work_request.validation_delegate.revoked',
                "Automatically revoked Work Request alternate validator authority from user #{$grant->user_id} due to {$reason}.",
                'allowed',
                'work_request_validation_delegate',
                $grant->id,
            );
        }

        return $active->count();
    }

    /**
     * @param  callable():int  $callback
     */
    private function runFailClosed(callable $callback): int
    {
        try {
            return DB::transaction($callback);
        } catch (QueryException $e) {
            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
            if ($sqlState === '42P01' || $sqlState === '42S02') {
                return 0;
            }

            throw $e;
        }
    }
}
