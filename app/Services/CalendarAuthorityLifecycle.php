<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CalendarAuthority;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;

/**
 * Enforces the Engineer-approved delegated Calendar authority lifecycle:
 * transfer, separation, suspension, deactivation, or office deactivation
 * permanently revokes active delegated designations while retaining history.
 * Returning or reinstated personnel never automatically regain prior grants.
 */
final class CalendarAuthorityLifecycle
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public static function register(): void
    {
        Employee::updated(static function (Employee $employee): void {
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
                app(self::class)->revokeActiveForUser((int) $employee->user_id, $reason);
            }
        });

        User::updated(static function (User $user): void {
            $reason = null;
            if ($user->wasChanged('account_status') && $user->account_status !== 'active') {
                $reason = 'account_'.$user->account_status;
            } elseif ($user->wasChanged('is_active') && ! $user->is_active) {
                $reason = 'account_deactivated';
            }

            if ($reason !== null) {
                app(self::class)->revokeActiveForUser((int) $user->getKey(), $reason);
            }
        });

        Department::updated(static function (Department $department): void {
            if ($department->wasChanged('is_active') && ! $department->is_active) {
                app(self::class)->revokeActiveForDepartment((int) $department->getKey(), 'department_deactivated');
            }
        });
    }

    public function revokeActiveForUser(int $userId, string $reason): int
    {
        try {
            $active = CalendarAuthority::query()
                ->active()
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->get();
        } catch (QueryException) {
            // Table may not exist yet during legacy pre-Calendar baseline migrations.
            return 0;
        }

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
                'calendar.authority.revoked',
                "Automatically revoked {$grant->authority_type} authority from user #{$grant->user_id} due to {$reason}.",
                'allowed',
                'calendar_authority',
                $grant->id,
            );
        }

        return $active->count();
    }

    public function revokeActiveForDepartment(int $departmentId, string $reason): int
    {
        try {
            $active = CalendarAuthority::query()
                ->active()
                ->where('authority_type', CalendarAuthority::TYPE_DEPARTMENT_MANAGER)
                ->where('department_id', $departmentId)
                ->lockForUpdate()
                ->get();
        } catch (QueryException) {
            return 0;
        }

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
                'calendar.authority.revoked',
                "Automatically revoked department calendar manager authority from user #{$grant->user_id} due to {$reason}.",
                'allowed',
                'calendar_authority',
                $grant->id,
            );
        }

        return $active->count();
    }
}
