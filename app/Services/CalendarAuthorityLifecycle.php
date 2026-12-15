<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CalendarAuthority;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Enforces the Engineer-approved delegated Calendar authority lifecycle:
 * transfer, separation, employment ineligibility, unlinking, account
 * suspension/deactivation, or office deactivation permanently revokes active
 * delegated designations across both municipal and departmental scopes while
 * retaining history. Returning or reinstated personnel never automatically
 * regain prior grants.
 */
final class CalendarAuthorityLifecycle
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
        return $this->runFailClosed(function () use ($userId, $reason): int {
            $active = CalendarAuthority::query()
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
            $departmentUserIds = Employee::query()
                ->where('department_id', $departmentId)
                ->whereNotNull('user_id')
                ->pluck('user_id')
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            // Revoke both office-scoped designations for this department and
            // municipal-scoped designations held by personnel assigned to it.
            $active = CalendarAuthority::query()
                ->active()
                ->where(function ($query) use ($departmentId, $departmentUserIds): void {
                    $query->where(function ($office) use ($departmentId): void {
                        $office->where('authority_type', CalendarAuthority::TYPE_DEPARTMENT_MANAGER)
                            ->where('department_id', $departmentId);
                    });

                    if ($departmentUserIds !== []) {
                        $query->orWhereIn('user_id', $departmentUserIds);
                    }
                })
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            return $this->revokeGrants($active, $reason);
        });
    }

    /**
     * @param  Collection<int, CalendarAuthority>  $active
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
                'calendar.authority.revoked',
                "Automatically revoked {$grant->authority_type} authority from user #{$grant->user_id} due to {$reason}.",
                'allowed',
                'calendar_authority',
                $grant->id,
            );
        }

        return $active->count();
    }

    /**
     * Execute invalidation inside a transaction (or savepoint when nested) and
     * fail closed on any database/audit error. Only tolerates an absent
     * calendar_authorities table during pre-Calendar legacy migration runs.
     *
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
