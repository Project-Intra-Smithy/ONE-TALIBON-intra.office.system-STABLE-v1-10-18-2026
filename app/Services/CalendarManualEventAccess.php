<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Workflow\Authorization\TransactionActorEligibility;
use App\Models\CalendarAuthority;
use App\Models\CalendarEvent;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Server-authoritative access boundary for manual Calendar events,
 * reversible archiving, and scoped revocable Calendar designations.
 *
 * - Personal calendar: strictly private and owner-only.
 * - Departmental calendar: current department head automatically manages;
 *   may designate/revoke active same-office employees (no onward delegation).
 * - Global/municipal calendar: restricted strictly to explicitly assigned
 *   municipality_publisher personnel; system_admin acts only as technical
 *   custodian under a documented LGU authorization reference and does not
 *   automatically publish.
 * - Source-generated events (all six families) are never mutable or archivable
 *   through manual Calendar operations.
 */
final class CalendarManualEventAccess
{
    public function __construct(
        private readonly TransactionActorEligibility $eligibility,
        private readonly SystemAdministrationAccess $systemAdmin,
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('calendar.manual_management_enabled', true);
    }

    /**
     * @return array{
     *     enabled:bool,
     *     personal:bool,
     *     office:bool,
     *     municipality:bool,
     *     can_delegate_office:bool,
     *     can_admin_global_assignments:bool
     * }
     */
    public function abilities(User $claimed): array
    {
        $enabled = $this->isEnabled();
        $current = $this->resolveSessionActor($claimed);
        $canAdminGlobal = $enabled && $this->isSystemAdminCustodian($claimed);

        if (! $enabled || $current === null) {
            return [
                'enabled' => $enabled,
                'personal' => false,
                'office' => false,
                'municipality' => false,
                'can_delegate_office' => false,
                'can_admin_global_assignments' => $canAdminGlobal,
            ];
        }

        $authorities = $this->activeAuthorityFlags($current['user_id'], $current['office_id']);

        return [
            'enabled' => true,
            'personal' => true,
            'office' => $current['role'] === 'department_head' || $authorities['department_manager'],
            'municipality' => $authorities['municipality_publisher'],
            'can_delegate_office' => $current['role'] === 'department_head',
            'can_admin_global_assignments' => $canAdminGlobal,
        ];
    }

    /**
     * @return array{department_manager:bool,municipality_publisher:bool}
     */
    public function activeAuthorityFlags(int $userId, int $officeId, bool $lock = false): array
    {
        $query = CalendarAuthority::query()
            ->active()
            ->where('user_id', $userId);

        if ($lock) {
            $query->lockForUpdate();
        }

        $rows = $query->get(['authority_type', 'department_id']);

        $isDepartmentManager = false;
        $isMunicipalityPublisher = false;

        foreach ($rows as $row) {
            if ($row->authority_type === CalendarAuthority::TYPE_DEPARTMENT_MANAGER
                && (int) $row->department_id === $officeId) {
                $isDepartmentManager = true;
            }
            if ($row->authority_type === CalendarAuthority::TYPE_MUNICIPALITY_PUBLISHER
                && $row->department_id === null) {
                $isMunicipalityPublisher = true;
            }
        }

        return [
            'department_manager' => $isDepartmentManager,
            'municipality_publisher' => $isMunicipalityPublisher,
        ];
    }

    public function isManualEvent(CalendarEvent $event): bool
    {
        return $event->event_type === 'manual_event'
            && $event->source_domain === 'calendar_manual'
            && $event->source_type === null
            && $event->source_id === null;
    }

    public function isPastEvent(CalendarEvent $event, ?CarbonImmutable $now = null): bool
    {
        $timezone = (string) config('app.timezone', 'Asia/Manila');
        $reference = ($now ?? CarbonImmutable::now($timezone))->setTimezone($timezone);
        $effectiveEnd = $event->ends_at
            ? CarbonImmutable::instance($event->ends_at)->setTimezone($timezone)
            : CarbonImmutable::instance($event->starts_at)->setTimezone($timezone);

        return $effectiveEnd->lessThan($reference);
    }

    /**
     * @param  array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string}  $current
     * @param  array{department_manager:bool,municipality_publisher:bool}  $flags
     */
    public function hasScopeManagementAuthority(array $current, CalendarEvent $event, array $flags): bool
    {
        if ($event->scope === 'personal') {
            return (int) $event->user_id === $current['user_id']
                && (int) $event->created_by_user_id === $current['user_id']
                && $event->department_id === null;
        }

        if ($event->scope === 'department') {
            return $event->user_id === null
                && (int) $event->department_id === $current['office_id']
                && ($current['role'] === 'department_head' || $flags['department_manager']);
        }

        if ($event->scope === 'municipality') {
            return $event->user_id === null
                && $event->department_id === null
                && $flags['municipality_publisher'];
        }

        return false;
    }

    /**
     * @param  array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string}  $current
     * @param  array{department_manager:bool,municipality_publisher:bool}  $flags
     */
    public function canManageEvent(array $current, CalendarEvent $event, array $flags): bool
    {
        if (! $this->isEnabled() || ! $this->isManualEvent($event) || $event->archived_at !== null || $event->status !== 'scheduled') {
            return false;
        }

        return $this->hasScopeManagementAuthority($current, $event, $flags);
    }

    /**
     * @param  array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string}  $current
     * @param  array{department_manager:bool,municipality_publisher:bool}  $flags
     */
    public function canArchiveEvent(array $current, CalendarEvent $event, array $flags, ?CarbonImmutable $now = null): bool
    {
        if (! $this->isEnabled() || ! $this->isManualEvent($event) || $event->archived_at !== null) {
            return false;
        }

        if (! $this->hasScopeManagementAuthority($current, $event, $flags)) {
            return false;
        }

        return $event->status === 'cancelled' || $this->isPastEvent($event, $now);
    }

    /**
     * @param  array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string}  $current
     * @param  array{department_manager:bool,municipality_publisher:bool}  $flags
     */
    public function canRestoreEvent(array $current, CalendarEvent $event, array $flags): bool
    {
        if (! $this->isEnabled() || ! $this->isManualEvent($event) || $event->archived_at === null) {
            return false;
        }

        return $this->hasScopeManagementAuthority($current, $event, $flags);
    }

    /**
     * Must be invoked inside an active DB transaction so actor eligibility
     * and active authority rows remain locked until commit.
     *
     * @return array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string,user:User}
     */
    public function authorizeCreate(User $claimed, string $scope, bool $lock = false): array
    {
        $this->assertEnabled();
        $current = $this->requireSessionActor($claimed, $lock);
        $flags = $this->activeAuthorityFlags($current['user_id'], $current['office_id'], $lock);

        $allowed = match ($scope) {
            'personal' => true,
            'office' => $current['role'] === 'department_head' || $flags['department_manager'],
            'municipality' => $flags['municipality_publisher'],
            default => false,
        };

        if (! $allowed) {
            throw new AuthorizationException('You are not authorized to create events in this calendar.');
        }

        return $current;
    }

    /**
     * @return array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string,user:User}
     */
    public function authorizeMutation(User $claimed, CalendarEvent $event, bool $lock = false): array
    {
        $this->assertEnabled();
        $current = $this->requireSessionActor($claimed, $lock);
        $flags = $this->activeAuthorityFlags($current['user_id'], $current['office_id'], $lock);

        if (! $this->canManageEvent($current, $event, $flags)) {
            throw new AuthorizationException('Calendar event cannot be modified.');
        }

        return $current;
    }

    /**
     * @return array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string,user:User}
     */
    public function authorizeArchive(User $claimed, CalendarEvent $event, bool $lock = false): array
    {
        $this->assertEnabled();
        $current = $this->requireSessionActor($claimed, $lock);
        $flags = $this->activeAuthorityFlags($current['user_id'], $current['office_id'], $lock);

        if (! $this->isManualEvent($event) || ! $this->hasScopeManagementAuthority($current, $event, $flags)) {
            throw new AuthorizationException('You are not authorized to archive this calendar event.');
        }

        if ($event->archived_at !== null) {
            abort(422, 'Calendar event is already archived.');
        }

        if ($event->status !== 'cancelled' && ! $this->isPastEvent($event)) {
            abort(422, 'Only past or cancelled manual events may be archived.');
        }

        return $current;
    }

    /**
     * @return array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string,user:User}
     */
    public function authorizeRestore(User $claimed, CalendarEvent $event, bool $lock = false): array
    {
        $this->assertEnabled();
        $current = $this->requireSessionActor($claimed, $lock);
        $flags = $this->activeAuthorityFlags($current['user_id'], $current['office_id'], $lock);

        if (! $this->isManualEvent($event) || ! $this->hasScopeManagementAuthority($current, $event, $flags)) {
            throw new AuthorizationException('You are not authorized to restore this calendar event.');
        }

        if ($event->archived_at === null) {
            abort(422, 'Calendar event is not currently archived.');
        }

        return $current;
    }

    /**
     * @return array{
     *     actor:array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string,user:User},
     *     target:array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string},
     *     department_id:?int,
     *     authorization_reference:?string
     * }
     */
    public function authorizeGrant(
        User $claimed,
        string $authorityType,
        int $targetUserId,
        ?string $authorizationReference = null,
        bool $lock = false,
    ): array {
        $this->assertEnabled();

        if ($authorityType === CalendarAuthority::TYPE_DEPARTMENT_MANAGER) {
            $actor = $this->requireSessionActor($claimed, $lock);
            if ($actor['role'] !== 'department_head') {
                throw new AuthorizationException('Only the current department head may assign office calendar managers.');
            }
            $reference = null;
        } elseif ($authorityType === CalendarAuthority::TYPE_MUNICIPALITY_PUBLISHER) {
            $actor = $this->requireSystemAdminCustodian($claimed, $lock);
            $trimmedRef = is_string($authorizationReference) ? trim($authorizationReference) : '';
            if (mb_strlen($trimmedRef) < 3) {
                abort(422, 'A documented LGU authorization reference is required for global calendar assignment.');
            }
            $reference = $trimmedRef;
        } else {
            throw new AuthorizationException('Unsupported calendar authority type.');
        }

        $targetQuery = User::query()->whereKey($targetUserId);
        if ($lock) {
            $targetQuery->lockForUpdate();
        }
        $targetUser = $targetQuery->first();
        if ($lock && $targetUser !== null) {
            $targetEmployee = Employee::query()->where('user_id', $targetUser->id)->lockForUpdate()->first();
            if ($targetEmployee !== null && $targetEmployee->department_id !== null) {
                Department::query()->whereKey($targetEmployee->department_id)->lockForUpdate()->first();
            }
        }
        $target = $targetUser ? $this->eligibility->resolve($targetUser) : null;

        if ($target === null) {
            abort(422, 'Selected employee is not currently eligible for calendar authority.');
        }

        if ($authorityType === CalendarAuthority::TYPE_DEPARTMENT_MANAGER) {
            if ($target['office_id'] !== $actor['office_id']) {
                throw new AuthorizationException('Department calendar managers must belong to your current office.');
            }
            if ($target['user_id'] === $actor['user_id']) {
                abort(422, 'Department heads already hold office calendar management authority.');
            }
        }

        return [
            'actor' => $actor,
            'target' => $target,
            'department_id' => $authorityType === CalendarAuthority::TYPE_DEPARTMENT_MANAGER
                ? $actor['office_id']
                : null,
            'authorization_reference' => $reference,
        ];
    }

    /**
     * @return array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string,user:User}
     */
    public function authorizeRevoke(User $claimed, CalendarAuthority $authority, bool $lock = false): array
    {
        $this->assertEnabled();

        if ($authority->authority_type === CalendarAuthority::TYPE_DEPARTMENT_MANAGER) {
            $actor = $this->requireSessionActor($claimed, $lock);
            if ($actor['role'] !== 'department_head' || (int) $authority->department_id !== $actor['office_id']) {
                throw new AuthorizationException('You are not authorized to revoke this office calendar designation.');
            }
        } elseif ($authority->authority_type === CalendarAuthority::TYPE_MUNICIPALITY_PUBLISHER) {
            $actor = $this->requireSystemAdminCustodian($claimed, $lock);
            if ($authority->department_id !== null) {
                throw new AuthorizationException('You are not authorized to revoke this global calendar assignment.');
            }
        } else {
            throw new AuthorizationException('Unsupported calendar authority type.');
        }

        if ($authority->revoked_at !== null) {
            abort(409, 'Calendar authority has already been revoked.');
        }

        return $actor;
    }

    /**
     * Same-office delegation workspace for the current department head on /calendar.
     *
     * @return array{
     *     office_managers:list<array<string,mixed>>,
     *     office_candidates:list<array<string,mixed>>
     * }
     */
    public function departmentDelegationWorkspace(User $claimed): array
    {
        $empty = [
            'office_managers' => [],
            'office_candidates' => [],
        ];

        if (! $this->isEnabled()) {
            return $empty;
        }

        $current = $this->resolveSessionActor($claimed);
        if ($current === null || $current['role'] !== 'department_head') {
            return $empty;
        }

        $activeOffice = CalendarAuthority::query()
            ->active()
            ->with(['user:id,name,email,is_active,account_status', 'user.employee:id,user_id,department_id,employment_status,separation_date,position_title'])
            ->where('authority_type', CalendarAuthority::TYPE_DEPARTMENT_MANAGER)
            ->where('department_id', $current['office_id'])
            ->orderBy('granted_at')
            ->get();

        $officeManagers = [];
        $activeUserIds = [];
        foreach ($activeOffice as $grant) {
            $emp = $grant->user?->employee;
            $stillEligible = $grant->user !== null
                && $grant->user->is_active
                && $grant->user->account_status === 'active'
                && $emp !== null
                && $emp->employment_status === 'active'
                && $emp->separation_date === null
                && (int) $emp->department_id === $current['office_id'];
            $activeUserIds[] = (int) $grant->user_id;
            $officeManagers[] = [
                'id' => $grant->id,
                'user_id' => (int) $grant->user_id,
                'name' => $grant->user?->name ?? 'Former User',
                'position_title' => $emp?->position_title,
                'granted_at' => $grant->granted_at?->setTimezone((string) config('app.timezone', 'Asia/Manila'))->toIso8601String(),
                'is_currently_eligible' => $stillEligible,
            ];
        }

        $officeCandidates = Employee::query()
            ->with('user:id,name,email,is_active,account_status')
            ->where('department_id', $current['office_id'])
            ->where('employment_status', 'active')
            ->whereNull('separation_date')
            ->whereNotNull('user_id')
            ->where('user_id', '<>', $current['user_id'])
            ->whereHas('user', fn ($q) => $q->where('is_active', true)->where('account_status', 'active'))
            ->orderBy('full_name')
            ->get(['id', 'user_id', 'full_name', 'position_title'])
            ->reject(fn (Employee $emp): bool => in_array((int) $emp->user_id, $activeUserIds, true))
            ->map(fn (Employee $emp): array => [
                'user_id' => (int) $emp->user_id,
                'name' => $emp->full_name,
                'position_title' => $emp->position_title,
            ])
            ->values()
            ->all();

        return [
            'office_managers' => $officeManagers,
            'office_candidates' => $officeCandidates,
        ];
    }

    /**
     * Global Calendar assignment workspace for the System Administration dashboard.
     *
     * @return array{
     *     enabled:bool,
     *     publishers:list<array<string,mixed>>,
     *     candidates:list<array<string,mixed>>
     * }
     */
    public function globalAssignmentWorkspace(User $claimed): array
    {
        $enabled = $this->isEnabled();
        if (! $enabled || ! $this->isSystemAdminCustodian($claimed)) {
            return [
                'enabled' => $enabled,
                'publishers' => [],
                'candidates' => [],
            ];
        }

        $activeMunicipal = CalendarAuthority::query()
            ->active()
            ->with([
                'user:id,name,email,is_active,account_status',
                'user.employee.department:id,code,name,short_name,is_active',
                'grantedBy:id,name',
            ])
            ->where('authority_type', CalendarAuthority::TYPE_MUNICIPALITY_PUBLISHER)
            ->whereNull('department_id')
            ->orderBy('granted_at')
            ->get();

        $publishers = [];
        $activePublisherIds = [];
        foreach ($activeMunicipal as $grant) {
            $emp = $grant->user?->employee;
            $stillEligible = $grant->user !== null
                && $grant->user->is_active
                && $grant->user->account_status === 'active'
                && $emp !== null
                && $emp->employment_status === 'active'
                && $emp->separation_date === null
                && $emp->department !== null
                && $emp->department->is_active;
            $activePublisherIds[] = (int) $grant->user_id;
            $publishers[] = [
                'id' => $grant->id,
                'user_id' => (int) $grant->user_id,
                'name' => $grant->user?->name ?? 'Former User',
                'position_title' => $emp?->position_title,
                'department' => $emp?->department?->short_name ?? $emp?->department?->name,
                'authorization_reference' => $grant->authorization_reference,
                'granted_by' => $grant->grantedBy?->name,
                'granted_at' => $grant->granted_at?->setTimezone((string) config('app.timezone', 'Asia/Manila'))->toIso8601String(),
                'is_currently_eligible' => $stillEligible,
            ];
        }

        $candidates = Employee::query()
            ->with(['user:id,name,email,is_active,account_status', 'department:id,code,name,short_name,is_active'])
            ->where('employment_status', 'active')
            ->whereNull('separation_date')
            ->whereNotNull('user_id')
            ->whereHas('user', fn ($q) => $q->where('is_active', true)->where('account_status', 'active'))
            ->whereHas('department', fn ($q) => $q->where('is_active', true))
            ->orderBy('full_name')
            ->get(['id', 'user_id', 'department_id', 'full_name', 'position_title'])
            ->reject(fn (Employee $emp): bool => in_array((int) $emp->user_id, $activePublisherIds, true))
            ->map(fn (Employee $emp): array => [
                'user_id' => (int) $emp->user_id,
                'name' => $emp->full_name,
                'department' => $emp->department?->short_name ?? $emp->department?->name,
                'position_title' => $emp->position_title,
            ])
            ->values()
            ->all();

        return [
            'enabled' => true,
            'publishers' => $publishers,
            'candidates' => $candidates,
        ];
    }

    private function assertEnabled(): void
    {
        if (! $this->isEnabled()) {
            throw new AuthorizationException('Manual calendar management is currently disabled.');
        }
    }

    private function isSystemAdminCustodian(User $claimed): bool
    {
        try {
            $this->systemAdmin->authorize($claimed);

            return true;
        } catch (AuthorizationException|HttpException) {
            return false;
        }
    }

    /**
     * @return array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string,user:User}
     */
    private function requireSystemAdminCustodian(User $claimed, bool $lock = false): array
    {
        $this->systemAdmin->authorize($claimed);
        if ($claimed->getKey() === null || (Auth::id() !== null && (int) Auth::id() !== (int) $claimed->getKey())) {
            throw new AuthorizationException('System administration session mismatch.');
        }

        $userQuery = User::query()->with('employee.department')->whereKey($claimed->getKey());
        if ($lock) {
            $userQuery->lockForUpdate();
        }
        $freshUser = $userQuery->first();
        if (! $freshUser || ! $freshUser->is_active || $freshUser->account_status !== 'active' || ! $freshUser->isRole('system_admin')) {
            throw new AuthorizationException('System administrator access is required.');
        }

        return [
            'user_id' => (int) $freshUser->id,
            'employee_id' => (int) ($freshUser->employee?->id ?? 0),
            'office_id' => (int) ($freshUser->employee?->department_id ?? 0),
            'office_code' => $freshUser->employee?->department?->code,
            'role' => $freshUser->role,
            'user' => $freshUser,
        ];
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
        if (! $freshUser) {
            return null;
        }

        return [...$resolved, 'user' => $freshUser];
    }

    /**
     * @return array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string,user:User}
     */
    private function requireSessionActor(User $claimed, bool $lock = false): array
    {
        $resolved = $this->resolveSessionActor($claimed, $lock);
        if ($resolved === null) {
            throw new AuthorizationException('Your current municipal account is not eligible for calendar management.');
        }

        return $resolved;
    }
}
