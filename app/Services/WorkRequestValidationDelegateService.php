<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Workflow\Authorization\TransactionActorEligibility;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Models\WorkRequestValidationDelegate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Simple, department-head-managed same-office alternate validator designation
 * for Work Request output validation (Rule D / AR-03).
 *
 * - Current department head automatically validates colleague-submitted outputs
 *   without needing self-designation.
 * - Head may designate/revoke eligible same-office employees as alternate
 *   validators (for example, to validate outputs submitted by the head).
 * - Delegates cannot designate other delegates onward.
 * - No automatic municipal appointments or system_admin publishing bypass.
 */
final class WorkRequestValidationDelegateService
{
    public function __construct(
        private readonly TransactionActorEligibility $eligibility,
        private readonly AuditLogger $audit,
    ) {}

    public function hasActiveDelegate(int $userId, int $departmentId): bool
    {
        return WorkRequestValidationDelegate::query()
            ->active()
            ->where('department_id', $departmentId)
            ->where('user_id', $userId)
            ->exists();
    }

    /**
     * Check whether the department currently has at least one eligible
     * non-submitting validator (another active department_head or an active
     * eligible WorkRequestValidationDelegate).
     */
    public function hasEligibleNonSubmittingValidator(int $departmentId, ?int $outputSubmittedByUserId): bool
    {
        $headQuery = User::query()
            ->where('role', 'department_head')
            ->where('is_active', true)
            ->where('account_status', 'active')
            ->whereNull('suspended_at')
            ->when($outputSubmittedByUserId !== null, static fn ($q) => $q->where('id', '!=', $outputSubmittedByUserId))
            ->whereHas('employee', static fn ($q) => $q
                ->where('department_id', $departmentId)
                ->where('employment_status', 'active')
                ->whereNull('separation_date'))
            ->whereHas('employee.department', static fn ($q) => $q
                ->where('is_active', true)
                ->where('is_routable', true));

        if ($headQuery->exists()) {
            return true;
        }

        return WorkRequestValidationDelegate::query()
            ->active()
            ->where('department_id', $departmentId)
            ->when($outputSubmittedByUserId !== null, static fn ($q) => $q->where('user_id', '!=', $outputSubmittedByUserId))
            ->whereHas('user', static fn ($q) => $q
                ->where('is_active', true)
                ->where('account_status', 'active')
                ->whereNull('suspended_at'))
            ->whereHas('user.employee', static fn ($q) => $q
                ->where('department_id', $departmentId)
                ->where('employment_status', 'active')
                ->whereNull('separation_date'))
            ->whereHas('department', static fn ($q) => $q
                ->where('is_active', true)
                ->where('is_routable', true))
            ->exists();
    }

    /**
     * Same-office alternate-validator workspace for the current department head.
     *
     * @return array{
     *     can_manage:bool,
     *     delegates:list<array<string,mixed>>,
     *     candidates:list<array<string,mixed>>
     * }
     */
    public function workspace(User $claimed): array
    {
        $empty = [
            'can_manage' => false,
            'delegates' => [],
            'candidates' => [],
        ];

        $current = $this->resolveSessionActor($claimed);
        if ($current === null || $current['role'] !== 'department_head') {
            return $empty;
        }

        $active = WorkRequestValidationDelegate::query()
            ->active()
            ->with([
                'user:id,name,email,is_active,account_status,suspended_at',
                'user.employee:id,user_id,department_id,employment_status,separation_date,position_title',
                'grantedBy:id,name',
            ])
            ->where('department_id', $current['office_id'])
            ->orderBy('granted_at')
            ->get();

        $delegates = [];
        $activeUserIds = [];
        foreach ($active as $grant) {
            $emp = $grant->user?->employee;
            $stillEligible = $grant->user !== null
                && $grant->user->is_active
                && $grant->user->account_status === 'active'
                && $grant->user->suspended_at === null
                && $emp !== null
                && $emp->employment_status === 'active'
                && $emp->separation_date === null
                && (int) $emp->department_id === $current['office_id'];

            $activeUserIds[] = (int) $grant->user_id;
            $delegates[] = [
                'id' => (int) $grant->id,
                'user_id' => (int) $grant->user_id,
                'name' => $grant->user?->name ?? 'Former User',
                'position_title' => $emp?->position_title,
                'granted_by' => $grant->grantedBy?->name,
                'granted_at' => $grant->granted_at?->setTimezone((string) config('app.timezone', 'Asia/Manila'))->toIso8601String(),
                'notes' => $grant->notes,
                'is_currently_eligible' => $stillEligible,
            ];
        }

        $candidates = Employee::query()
            ->with('user:id,name,email,is_active,account_status,suspended_at')
            ->where('department_id', $current['office_id'])
            ->where('employment_status', 'active')
            ->whereNull('separation_date')
            ->whereNotNull('user_id')
            ->where('user_id', '<>', $current['user_id'])
            ->whereHas('user', static fn ($q) => $q
                ->where('is_active', true)
                ->where('account_status', 'active')
                ->whereNull('suspended_at'))
            ->orderBy('full_name')
            ->get(['id', 'user_id', 'full_name', 'position_title'])
            ->reject(static fn (Employee $emp): bool => in_array((int) $emp->user_id, $activeUserIds, true))
            ->map(static fn (Employee $emp): array => [
                'user_id' => (int) $emp->user_id,
                'name' => $emp->full_name,
                'position_title' => $emp->position_title,
            ])
            ->values()
            ->all();

        return [
            'can_manage' => true,
            'delegates' => $delegates,
            'candidates' => $candidates,
        ];
    }

    public function grant(User $claimed, int $targetUserId, ?string $notes = null): WorkRequestValidationDelegate
    {
        return DB::transaction(function () use ($claimed, $targetUserId, $notes): WorkRequestValidationDelegate {
            $actor = $this->requireHeadActor($claimed, lock: true);

            $targetUser = User::query()->whereKey($targetUserId)->lockForUpdate()->first();
            if ($targetUser !== null) {
                $targetEmployee = Employee::query()->where('user_id', $targetUser->id)->lockForUpdate()->first();
                if ($targetEmployee !== null && $targetEmployee->department_id !== null) {
                    Department::query()->whereKey($targetEmployee->department_id)->lockForUpdate()->first();
                }
            }

            $target = $targetUser ? $this->eligibility->resolve($targetUser) : null;
            if ($target === null) {
                throw ValidationException::withMessages([
                    'user_id' => 'Selected employee is not currently eligible for validation delegation.',
                ]);
            }

            if ($target['office_id'] !== $actor['office_id']) {
                throw new AuthorizationException('Alternate validators must belong to your current department.');
            }

            if ($target['user_id'] === $actor['user_id']) {
                throw ValidationException::withMessages([
                    'user_id' => 'Department heads already hold office validation authority.',
                ]);
            }

            if (WorkRequestValidationDelegate::query()
                ->active()
                ->where('department_id', $actor['office_id'])
                ->where('user_id', $target['user_id'])
                ->lockForUpdate()
                ->exists()) {
                abort(409, 'This employee is already designated as an alternate validator for your office.');
            }

            try {
                $grant = WorkRequestValidationDelegate::query()->create([
                    'department_id' => $actor['office_id'],
                    'user_id' => $target['user_id'],
                    'granted_by_user_id' => $actor['user_id'],
                    'granted_at' => now(),
                    'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
                ]);
            } catch (QueryException $e) {
                if ((string) ($e->errorInfo[0] ?? $e->getCode()) === '23505') {
                    abort(409, 'This employee is already designated as an alternate validator for your office.');
                }

                throw $e;
            }

            $this->audit->record(
                $actor['user'],
                'work_request.validation_delegate.granted',
                "Designated user #{$target['user_id']} as alternate Work Request validator for department #{$actor['office_id']}.",
                'allowed',
                'work_request_validation_delegate',
                $grant->id,
            );

            return $grant;
        });
    }

    public function revoke(User $claimed, WorkRequestValidationDelegate $delegate, ?string $reason = null): WorkRequestValidationDelegate
    {
        return DB::transaction(function () use ($claimed, $delegate, $reason): WorkRequestValidationDelegate {
            $actor = $this->requireHeadActor($claimed, lock: true);

            $locked = WorkRequestValidationDelegate::query()
                ->whereKey($delegate->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $locked->department_id !== $actor['office_id']) {
                throw new AuthorizationException('You are not authorized to revoke this alternate validator designation.');
            }

            if ($locked->revoked_at !== null) {
                abort(409, 'Alternate validator designation has already been revoked.');
            }

            $cleanReason = is_string($reason) && trim($reason) !== '' ? trim($reason) : 'manual_revocation';
            $locked->update([
                'revoked_by_user_id' => $actor['user_id'],
                'revoked_at' => now(),
                'revocation_reason' => mb_substr($cleanReason, 0, 120),
            ]);

            $this->audit->record(
                $actor['user'],
                'work_request.validation_delegate.revoked',
                "Revoked alternate Work Request validator authority from user #{$locked->user_id} in department #{$locked->department_id}.",
                'allowed',
                'work_request_validation_delegate',
                $locked->id,
            );

            return $locked->fresh();
        });
    }

    /**
     * @return array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string,user:User}|null
     */
    private function resolveSessionActor(User $claimed, bool $lock = false): ?array
    {
        if ($claimed->getKey() === null) {
            return null;
        }

        if (Auth::id() !== null && (int) Auth::id() !== (int) $claimed->getKey()) {
            return null;
        }

        if ($lock) {
            User::query()->whereKey($claimed->getKey())->lockForUpdate()->first();
            $lockedEmployee = Employee::query()->where('user_id', $claimed->getKey())->lockForUpdate()->first();
            if ($lockedEmployee !== null && $lockedEmployee->department_id !== null) {
                Department::query()->whereKey($lockedEmployee->department_id)->lockForUpdate()->first();
            }
        }

        $resolved = $this->eligibility->resolve($claimed);
        if ($resolved === null) {
            return null;
        }

        $freshUser = User::query()->with('employee.department')->find($resolved['user_id']);
        if (! $freshUser || $freshUser->suspended_at !== null) {
            return null;
        }

        if (! $freshUser->employee?->department?->is_routable) {
            return null;
        }

        return [...$resolved, 'user' => $freshUser];
    }

    /**
     * @return array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string,user:User}
     */
    private function requireHeadActor(User $claimed, bool $lock = false): array
    {
        $actor = $this->resolveSessionActor($claimed, $lock);
        if ($actor === null || $actor['role'] !== 'department_head') {
            throw new AuthorizationException('Only the current department head may manage alternate Work Request validators.');
        }

        return $actor;
    }
}
