<?php

declare(strict_types=1);

namespace App\Services\InstitutionalDms;

use App\Models\Department;
use App\Models\DmsCustodian;
use App\Models\Employee;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Enforces institutional custodian continuity and automatic terminal revocation:
 * transfer, separation, employment ineligibility, unlinking, account
 * suspension/deactivation, or office deactivation permanently revokes active
 * DMS custodian designations while preserving all institutional collections,
 * folders, documents, and immutable versions under institutional ownership.
 */
final class InstitutionalDmsCustodianLifecycle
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
        return $this->runSafely(function () use ($userId, $reason): int {
            $active = DmsCustodian::query()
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
        return $this->runSafely(function () use ($departmentId, $reason): int {
            $departmentUserIds = Employee::query()
                ->where('department_id', $departmentId)
                ->whereNotNull('user_id')
                ->pluck('user_id')
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            $active = DmsCustodian::query()
                ->active()
                ->where(function ($query) use ($departmentId, $departmentUserIds): void {
                    $query->where(function ($office) use ($departmentId): void {
                        $office->where('scope_type', DmsCustodian::SCOPE_DEPARTMENT)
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
     * @param  Collection<int, DmsCustodian>  $active
     */
    private function revokeGrants(Collection $active, string $reason): int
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
                'dms.custodian.revoked',
                "Automatically revoked {$grant->scope_type} institutional DMS custodian designation from user #{$grant->user_id} due to {$reason}.",
                'allowed',
                'dms_custodian',
                $grant->id,
            );
        }

        return $active->count();
    }

    /**
     * @param  callable():int  $callback
     */
    private function runSafely(callable $callback): int
    {
        try {
            if (DB::transactionLevel() > 0) {
                return $callback();
            }

            return DB::transaction($callback);
        } catch (QueryException $exception) {
            if ((string) $exception->getCode() === '42P01') {
                return 0;
            }

            throw $exception;
        }
    }
}
