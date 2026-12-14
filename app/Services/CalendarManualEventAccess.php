<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Workflow\Authorization\TransactionActorEligibility;
use App\Models\CalendarAuthority;
use App\Models\CalendarEvent;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;

/**
 * Server-authoritative access boundary for manual Calendar events and
 * scoped, revocable Calendar management designations.
 *
 * Source-generated events (Work Requests, approved leave, municipal meetings,
 * HR onboarding, contract expiry, and credential/development expiry) are never
 * mutable through manual Calendar operations.
 */
final class CalendarManualEventAccess
{
    public function __construct(
        private readonly TransactionActorEligibility $eligibility,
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
     *     can_delegate_municipality:bool
     * }
     */
    public function abilities(User $claimed): array
    {
        $enabled = $this->isEnabled();
        $current = $this->resolveSessionActor($claimed);

        if (! $enabled || $current === null) {
            return [
                'enabled' => $enabled,
                'personal' => false,
                'office' => false,
                'municipality' => false,
                'can_delegate_office' => false,
                'can_delegate_municipality' => false,
            ];
        }

        $authorities = $this->activeAuthorityFlags($current['user_id'], $current['office_id']);

        return [
            'enabled' => true,
            'personal' => true,
            'office' => $current['role'] === 'department_head' || $authorities['department_manager'],
            'municipality' => $authorities['municipality_publisher'],
            'can_delegate_office' => $current['role'] === 'department_head',
            'can_delegate_municipality' => in_array($current['role'], ['system_admin', 'mayor_approver'], true),
        ];
    }

    /**
     * @return array{department_manager:bool,municipality_publisher:bool}
     */
    public function activeAuthorityFlags(int $userId, int $officeId): array
    {
        $rows = CalendarAuthority::query()
            ->active()
            ->where('user_id', $userId)
            ->get(['authority_type', 'department_id']);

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

    /**
     * @param  array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string}  $current
     * @param  array{department_manager:bool,municipality_publisher:bool}  $flags
     */
    public function canManageEvent(array $current, CalendarEvent $event, array $flags): bool
    {
        if (! $this->isEnabled() || ! $this->isManualEvent($event) || $event->status !== 'scheduled') {
            return false;
        }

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
     * @return array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string,user:User}
     */
    public function authorizeCreate(User $claimed, string $scope): array
    {
        $this->assertEnabled();
        $current = $this->requireSessionActor($claimed);
        $flags = $this->activeAuthorityFlags($current['user_id'], $current['office_id']);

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
    public function authorizeMutation(User $claimed, CalendarEvent $event): array
    {
        $this->assertEnabled();
        $current = $this->requireSessionActor($claimed);
        $flags = $this->activeAuthorityFlags($current['user_id'], $current['office_id']);

        if (! $this->canManageEvent($current, $event, $flags)) {
            throw new AuthorizationException('Calendar event cannot be modified.');
        }

        return $current;
    }

    /**
     * @return array{
     *     actor:array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string,user:User},
     *     target:array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string},
     *     department_id:?int
     * }
     */
    public function authorizeGrant(User $claimed, string $authorityType, int $targetUserId): array
    {
        $this->assertEnabled();
        $actor = $this->requireSessionActor($claimed);

        if ($authorityType === CalendarAuthority::TYPE_DEPARTMENT_MANAGER) {
            if ($actor['role'] !== 'department_head') {
                throw new AuthorizationException('Only the current department head may designate office calendar managers.');
            }
        } elseif ($authorityType === CalendarAuthority::TYPE_MUNICIPALITY_PUBLISHER) {
            if (! in_array($actor['role'], ['system_admin', 'mayor_approver'], true)) {
                throw new AuthorizationException('Only authorized municipal governance administrators may designate municipal calendar publishers.');
            }
        } else {
            throw new AuthorizationException('Unsupported calendar authority type.');
        }

        $targetUser = User::query()->find($targetUserId);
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
        ];
    }

    /**
     * @return array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string,user:User}
     */
    public function authorizeRevoke(User $claimed, CalendarAuthority $authority): array
    {
        $this->assertEnabled();
        $actor = $this->requireSessionActor($claimed);

        if ($authority->revoked_at !== null) {
            throw new AuthorizationException('Calendar authority is already revoked.');
        }

        if ($authority->authority_type === CalendarAuthority::TYPE_DEPARTMENT_MANAGER) {
            if ($actor['role'] !== 'department_head' || (int) $authority->department_id !== $actor['office_id']) {
                throw new AuthorizationException('You are not authorized to revoke this office calendar designation.');
            }

            return $actor;
        }

        if ($authority->authority_type === CalendarAuthority::TYPE_MUNICIPALITY_PUBLISHER) {
            if (! in_array($actor['role'], ['system_admin', 'mayor_approver'], true) || $authority->department_id !== null) {
                throw new AuthorizationException('You are not authorized to revoke this municipal calendar publisher designation.');
            }

            return $actor;
        }

        throw new AuthorizationException('Unsupported calendar authority type.');
    }

    /**
     * Return scoped delegation management data strictly for the scopes the
     * current actor is authorized to administer.
     *
     * @return array{
     *     office_managers:list<array<string,mixed>>,
     *     office_candidates:list<array<string,mixed>>,
     *     municipal_publishers:list<array<string,mixed>>,
     *     municipal_candidates:list<array<string,mixed>>
     * }
     */
    public function delegationWorkspace(User $claimed): array
    {
        $empty = [
            'office_managers' => [],
            'office_candidates' => [],
            'municipal_publishers' => [],
            'municipal_candidates' => [],
        ];

        if (! $this->isEnabled()) {
            return $empty;
        }

        $current = $this->resolveSessionActor($claimed);
        if ($current === null) {
            return $empty;
        }

        $canDelegateOffice = $current['role'] === 'department_head';
        $canDelegateMunicipality = in_array($current['role'], ['system_admin', 'mayor_approver'], true);

        if (! $canDelegateOffice && ! $canDelegateMunicipality) {
            return $empty;
        }

        $officeManagers = [];
        $officeCandidates = [];
        if ($canDelegateOffice) {
            $activeOffice = CalendarAuthority::query()
                ->active()
                ->with(['user:id,name,email,is_active,account_status', 'user.employee:id,user_id,department_id,employment_status,separation_date,position_title'])
                ->where('authority_type', CalendarAuthority::TYPE_DEPARTMENT_MANAGER)
                ->where('department_id', $current['office_id'])
                ->orderBy('granted_at')
                ->get();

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
        }

        $municipalPublishers = [];
        $municipalCandidates = [];
        if ($canDelegateMunicipality) {
            $activeMunicipal = CalendarAuthority::query()
                ->active()
                ->with(['user:id,name,email,is_active,account_status', 'user.employee.department:id,code,name,short_name,is_active'])
                ->where('authority_type', CalendarAuthority::TYPE_MUNICIPALITY_PUBLISHER)
                ->whereNull('department_id')
                ->orderBy('granted_at')
                ->get();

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
                $municipalPublishers[] = [
                    'id' => $grant->id,
                    'user_id' => (int) $grant->user_id,
                    'name' => $grant->user?->name ?? 'Former User',
                    'department' => $emp?->department?->short_name ?? $emp?->department?->name,
                    'granted_at' => $grant->granted_at?->setTimezone((string) config('app.timezone', 'Asia/Manila'))->toIso8601String(),
                    'is_currently_eligible' => $stillEligible,
                ];
            }

            $municipalCandidates = Employee::query()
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
        }

        return [
            'office_managers' => $officeManagers,
            'office_candidates' => $officeCandidates,
            'municipal_publishers' => $municipalPublishers,
            'municipal_candidates' => $municipalCandidates,
        ];
    }

    private function assertEnabled(): void
    {
        if (! $this->isEnabled()) {
            throw new AuthorizationException('Manual calendar management is currently disabled.');
        }
    }

    /**
     * @return array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string,user:User}|null
     */
    private function resolveSessionActor(User $claimed): ?array
    {
        if ($claimed->getKey() === null) {
            return null;
        }

        if (Auth::id() !== null && (int) Auth::id() !== (int) $claimed->getKey()) {
            return null;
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
    private function requireSessionActor(User $claimed): array
    {
        $resolved = $this->resolveSessionActor($claimed);
        if ($resolved === null) {
            throw new AuthorizationException('Your current municipal account is not eligible for calendar management.');
        }

        return $resolved;
    }
}
