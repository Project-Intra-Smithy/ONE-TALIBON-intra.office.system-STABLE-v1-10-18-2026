<?php

declare(strict_types=1);

namespace App\Services\InstitutionalDms;

use App\Domain\Workflow\Authorization\TransactionActorEligibility;
use App\Models\DmsCollection;
use App\Models\DmsCustodian;
use App\Models\DmsDocument;
use App\Models\DmsDocumentVersion;
use App\Models\DmsFolder;
use App\Models\Employee;
use App\Models\User;
use App\Services\SystemAdministrationAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Server-authoritative access boundary for standalone institutional DMS.
 *
 * - Department collections: visible to active members of that department;
 *   managed by current department_head or active designated department custodian.
 * - Municipal collections: non-restricted documents visible to active eligible
 *   employees; managed strictly by explicitly designated municipal custodians.
 * - Restricted/confidential institutional documents: accessible only to
 *   authorized managers (department head / active designated custodian) of the
 *   owning collection. No system_admin blanket bypass.
 * - Folder placement never changes or expands access authority.
 * - Feature disablement halts mutations fail-closed while preserving read and
 *   version download access for authorized personnel.
 */
final class InstitutionalDmsAccess
{
    public function __construct(
        private readonly TransactionActorEligibility $eligibility,
        private readonly SystemAdministrationAccess $systemAdmin,
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('institutional_dms.enabled', true);
    }

    /**
     * Authoritative presentation metadata describing who can actually list,
     * preview, and download a document given its collection scope and
     * confidentiality classification. Mirrors canViewCollection() and
     * canViewDocument() without altering backend authorization rules.
     *
     * @return array{
     *     scopeType:string,
     *     confidentiality:string,
     *     badgeLabel:string,
     *     label:string,
     *     explanation:string,
     *     managersOnly:bool,
     *     crossOfficeVisible:bool
     * }
     */
    public static function describeEffectiveAudience(
        string $scopeType,
        string $confidentiality,
        ?string $officeLabel = null,
    ): array {
        $office = trim((string) $officeLabel) !== '' ? trim((string) $officeLabel) : 'This Office';

        if ($scopeType === DmsCollection::SCOPE_MUNICIPAL) {
            return match ($confidentiality) {
                'public' => [
                    'scopeType' => $scopeType,
                    'confidentiality' => $confidentiality,
                    'badgeLabel' => 'All Municipal Offices · Public',
                    'label' => 'All Municipal Offices — Public Municipal Reference',
                    'explanation' => 'Visible to all active employees across all municipal offices (list, preview, and download).',
                    'managersOnly' => false,
                    'crossOfficeVisible' => true,
                ],
                'internal' => [
                    'scopeType' => $scopeType,
                    'confidentiality' => $confidentiality,
                    'badgeLabel' => 'All Municipal Offices · Internal',
                    'label' => 'All Municipal Offices — Municipal Internal (Cross-Office)',
                    'explanation' => 'Visible to all active LGU employees across all municipal offices, including offices other than your own. Choose Restricted or Confidential to limit access to municipal managers, or upload in My Office to limit to one office.',
                    'managersOnly' => false,
                    'crossOfficeVisible' => true,
                ],
                'restricted' => [
                    'scopeType' => $scopeType,
                    'confidentiality' => $confidentiality,
                    'badgeLabel' => 'Municipal Managers Only · Restricted',
                    'label' => 'Municipal Document Managers Only — Restricted',
                    'explanation' => 'Visible only to designated municipal document managers. Regular employees and non-manager department heads cannot list, preview, or download this file.',
                    'managersOnly' => true,
                    'crossOfficeVisible' => false,
                ],
                'confidential' => [
                    'scopeType' => $scopeType,
                    'confidentiality' => $confidentiality,
                    'badgeLabel' => 'Municipal Managers Only · Confidential',
                    'label' => 'Municipal Document Managers Only — Strictly Confidential',
                    'explanation' => 'Strictly confidential. Visible only to designated municipal document managers. Regular employees and non-manager department heads cannot list, preview, or download this file.',
                    'managersOnly' => true,
                    'crossOfficeVisible' => false,
                ],
                default => [
                    'scopeType' => $scopeType,
                    'confidentiality' => $confidentiality,
                    'badgeLabel' => 'Municipal · '.$confidentiality,
                    'label' => 'Municipal — '.$confidentiality,
                    'explanation' => 'Access follows municipal collection authorization rules.',
                    'managersOnly' => false,
                    'crossOfficeVisible' => true,
                ],
            };
        }

        return match ($confidentiality) {
            'public' => [
                'scopeType' => $scopeType,
                'confidentiality' => $confidentiality,
                'badgeLabel' => $office.' Members · General',
                'label' => $office.' Members — General (Office-Only, Not Shared Across Offices)',
                'explanation' => "Visible to active employees of {$office} only. Employees from other offices cannot list, preview, or download files stored in a departmental drive.",
                'managersOnly' => false,
                'crossOfficeVisible' => false,
            ],
            'internal' => [
                'scopeType' => $scopeType,
                'confidentiality' => $confidentiality,
                'badgeLabel' => $office.' Members · Internal',
                'label' => $office.' Members — Office Internal',
                'explanation' => "Visible to active employees of {$office} only. Employees from other offices cannot list, preview, or download this file.",
                'managersOnly' => false,
                'crossOfficeVisible' => false,
            ],
            'restricted' => [
                'scopeType' => $scopeType,
                'confidentiality' => $confidentiality,
                'badgeLabel' => $office.' Managers Only · Restricted',
                'label' => $office.' Head & Managers Only — Restricted',
                'explanation' => "Visible only to the {$office} head and designated office document managers. Regular office staff and other offices cannot access this file.",
                'managersOnly' => true,
                'crossOfficeVisible' => false,
            ],
            'confidential' => [
                'scopeType' => $scopeType,
                'confidentiality' => $confidentiality,
                'badgeLabel' => $office.' Managers Only · Confidential',
                'label' => $office.' Head & Managers Only — Strictly Confidential',
                'explanation' => "Strictly confidential. Visible only to the {$office} head and designated office document managers. Regular office staff and other offices cannot access this file.",
                'managersOnly' => true,
                'crossOfficeVisible' => false,
            ],
            default => [
                'scopeType' => $scopeType,
                'confidentiality' => $confidentiality,
                'badgeLabel' => $office.' · '.$confidentiality,
                'label' => $office.' — '.$confidentiality,
                'explanation' => "Access follows {$office} collection authorization rules.",
                'managersOnly' => false,
                'crossOfficeVisible' => false,
            ],
        };
    }

    public function requireEnabled(): void
    {
        if (! $this->isEnabled()) {
            throw new HttpException(503, 'Institutional document management mutations are currently paused in read-only mode.');
        }
    }

    /**
     * @return array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string,user:User}|null
     */
    public function resolveEligibleActor(User $claimed): ?array
    {
        $resolved = $this->eligibility->resolve($claimed);
        if ($resolved === null) {
            return null;
        }

        $freshUser = User::query()->find($resolved['user_id']);
        if (! $freshUser instanceof User) {
            return null;
        }

        return [
            ...$resolved,
            'user' => $freshUser,
        ];
    }

    public function isSystemAdminTechnicalCustodian(User $claimed): bool
    {
        if ($claimed->getKey() === null) {
            return false;
        }

        $fresh = User::query()
            ->whereKey($claimed->getKey())
            ->where('is_active', true)
            ->where('account_status', 'active')
            ->first();

        return $fresh instanceof User && $this->systemAdmin->allowed($fresh);
    }

    /**
     * @return array{
     *     enabled:bool,
     *     eligible:bool,
     *     can_create_department_collection:bool,
     *     can_create_municipal_collection:bool,
     *     can_designate_department_custodian:bool,
     *     can_designate_municipal_custodian:bool,
     *     office_id:?int,
     *     office_code:?string
     * }
     */
    public function abilities(User $claimed): array
    {
        $enabled = $this->isEnabled();
        $actor = $this->resolveEligibleActor($claimed);
        $canDesignateMunicipal = $enabled && $this->isSystemAdminTechnicalCustodian($claimed);

        if ($actor === null) {
            return [
                'enabled' => $enabled,
                'eligible' => false,
                'can_create_department_collection' => false,
                'can_create_municipal_collection' => false,
                'can_designate_department_custodian' => false,
                'can_designate_municipal_custodian' => $canDesignateMunicipal,
                'office_id' => null,
                'office_code' => null,
            ];
        }

        $flags = $this->activeGlobalCustodianFlags($actor['user_id'], $actor['office_id']);

        return [
            'enabled' => $enabled,
            'eligible' => true,
            'can_create_department_collection' => $enabled && ($actor['role'] === 'department_head' || $flags['department_wide']),
            'can_create_municipal_collection' => $enabled && $flags['municipal_wide'],
            'can_designate_department_custodian' => $enabled && $actor['role'] === 'department_head',
            'can_designate_municipal_custodian' => $canDesignateMunicipal,
            'office_id' => $actor['office_id'],
            'office_code' => $actor['office_code'],
        ];
    }

    /**
     * @return array{department_wide:bool,municipal_wide:bool,collection_ids:array<int,int>}
     */
    public function activeGlobalCustodianFlags(int $userId, int $officeId, bool $lock = false): array
    {
        $query = DmsCustodian::query()
            ->active()
            ->where('user_id', $userId);

        if ($lock) {
            $query->lockForUpdate();
        }

        $rows = $query->get(['scope_type', 'department_id', 'collection_id']);

        $departmentWide = false;
        $municipalWide = false;
        $collectionIds = [];

        foreach ($rows as $row) {
            if ($row->scope_type === DmsCustodian::SCOPE_DEPARTMENT && (int) $row->department_id === $officeId) {
                if ($row->collection_id === null) {
                    $departmentWide = true;
                } else {
                    $collectionIds[] = (int) $row->collection_id;
                }
            }

            if ($row->scope_type === DmsCustodian::SCOPE_MUNICIPAL && $row->department_id === null) {
                if ($row->collection_id === null) {
                    $municipalWide = true;
                } else {
                    $collectionIds[] = (int) $row->collection_id;
                }
            }
        }

        return [
            'department_wide' => $departmentWide,
            'municipal_wide' => $municipalWide,
            'collection_ids' => array_values(array_unique($collectionIds)),
        ];
    }

    public function canViewCollection(User $claimed, DmsCollection $collection): bool
    {
        $actor = $this->resolveEligibleActor($claimed);
        if ($actor === null) {
            return false;
        }

        $isManager = $this->canManageCollectionForResolved($actor, $collection, ignoreFeatureFlag: true);

        if ($collection->archived_at !== null) {
            return $isManager;
        }

        if ($collection->scope_type === DmsCollection::SCOPE_MUNICIPAL) {
            return true;
        }

        return (int) $collection->department_id === $actor['office_id'];
    }

    public function canManageCollection(User $claimed, DmsCollection $collection, bool $ignoreFeatureFlag = false, bool $lock = false): bool
    {
        if (! $ignoreFeatureFlag && ! $this->isEnabled()) {
            return false;
        }

        $actor = $this->resolveEligibleActor($claimed);
        if ($actor === null) {
            return false;
        }

        return $this->canManageCollectionForResolved($actor, $collection, $ignoreFeatureFlag, $lock);
    }

    /**
     * @param  array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string,user:User}  $actor
     */
    public function canManageCollectionForResolved(array $actor, DmsCollection $collection, bool $ignoreFeatureFlag = false, bool $lock = false): bool
    {
        if (! $ignoreFeatureFlag && ! $this->isEnabled()) {
            return false;
        }

        if ($collection->scope_type === DmsCollection::SCOPE_DEPARTMENT) {
            if ((int) $collection->department_id !== $actor['office_id']) {
                return false;
            }

            if ($actor['role'] === 'department_head') {
                return true;
            }

            $flags = $this->activeGlobalCustodianFlags($actor['user_id'], $actor['office_id'], $lock);

            return $flags['department_wide'] || in_array((int) $collection->id, $flags['collection_ids'], true);
        }

        if ($collection->scope_type === DmsCollection::SCOPE_MUNICIPAL) {
            $flags = $this->activeGlobalCustodianFlags($actor['user_id'], $actor['office_id'], $lock);

            return $flags['municipal_wide'] || in_array((int) $collection->id, $flags['collection_ids'], true);
        }

        return false;
    }

    /**
     * @return array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string,user:User}
     */
    public function authorizeManageCollection(User $claimed, DmsCollection $collection, bool $lock = false): array
    {
        $this->requireEnabled();

        $actor = $this->resolveEligibleActor($claimed);
        if ($actor === null || ! $this->canManageCollectionForResolved($actor, $collection, ignoreFeatureFlag: false, lock: $lock)) {
            throw new AuthorizationException('You are not authorized to manage this institutional collection.');
        }

        return $actor;
    }

    /**
     * @return array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string,user:User,department_id:?int}
     */
    public function authorizeCreateCollection(User $claimed, string $scopeType, bool $lock = false): array
    {
        $this->requireEnabled();

        $actor = $this->resolveEligibleActor($claimed);
        if ($actor === null) {
            throw new AuthorizationException('An active municipal employment profile is required.');
        }

        $flags = $this->activeGlobalCustodianFlags($actor['user_id'], $actor['office_id'], $lock);

        if ($scopeType === DmsCollection::SCOPE_DEPARTMENT) {
            if ($actor['role'] !== 'department_head' && ! $flags['department_wide']) {
                throw new AuthorizationException('Only the department head or a department-wide custodian may create departmental collections.');
            }

            return [
                ...$actor,
                'department_id' => $actor['office_id'],
            ];
        }

        if ($scopeType === DmsCollection::SCOPE_MUNICIPAL) {
            if (! $flags['municipal_wide']) {
                throw new AuthorizationException('Only an active municipal custodian may create municipal collections.');
            }

            return [
                ...$actor,
                'department_id' => null,
            ];
        }

        throw new AuthorizationException('Unsupported institutional collection scope.');
    }

    public function canViewFolder(User $claimed, DmsFolder $folder): bool
    {
        $folder->loadMissing('collection');
        $collection = $folder->collection;
        if (! $collection instanceof DmsCollection) {
            return false;
        }

        if (! $this->canViewCollection($claimed, $collection)) {
            return false;
        }

        if ($folder->archived_at !== null) {
            return $this->canManageCollection($claimed, $collection, ignoreFeatureFlag: true);
        }

        return true;
    }

    public function canViewDocument(User $claimed, DmsDocument $document): bool
    {
        $document->loadMissing(['collection', 'folder']);
        $collection = $document->collection;
        if (! $collection instanceof DmsCollection) {
            return false;
        }

        $actor = $this->resolveEligibleActor($claimed);
        if ($actor === null) {
            return false;
        }

        if (! $this->canViewCollection($claimed, $collection)) {
            return false;
        }

        $isManager = $this->canManageCollectionForResolved($actor, $collection, ignoreFeatureFlag: true);

        if ($document->archived_at !== null || ($document->folder !== null && $document->folder->archived_at !== null)) {
            return $isManager;
        }

        if (in_array($document->confidentiality, ['restricted', 'confidential'], true)) {
            return $isManager;
        }

        return true;
    }

    public function canDownloadVersion(User $claimed, DmsDocumentVersion $version): bool
    {
        $version->loadMissing('document.collection', 'document.folder');
        if (! $version->document instanceof DmsDocument) {
            return false;
        }

        return $this->canViewDocument($claimed, $version->document);
    }

    /**
     * @return array{
     *     actor:User,
     *     actor_user_id:int,
     *     target:array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string,user:User},
     *     department_id:?int,
     *     collection_id:?int,
     *     authorization_reference:?string
     * }
     */
    public function authorizeGrantCustodian(
        User $claimed,
        string $scopeType,
        int $targetUserId,
        ?int $collectionId = null,
        ?string $authorizationReference = null,
    ): array {
        $this->requireEnabled();

        $targetUser = User::query()->find($targetUserId);
        if (! $targetUser instanceof User) {
            throw new AuthorizationException('Selected personnel account is not eligible for custodian designation.');
        }

        $target = $this->resolveEligibleActor($targetUser);
        if ($target === null) {
            throw new AuthorizationException('Selected personnel must have an active account, active employment, and active office.');
        }

        $collection = null;
        if ($collectionId !== null) {
            $collection = DmsCollection::query()->find($collectionId);
            if (! $collection instanceof DmsCollection || $collection->archived_at !== null) {
                throw new AuthorizationException('Selected collection is not available for custodian assignment.');
            }
        }

        if ($scopeType === DmsCustodian::SCOPE_DEPARTMENT) {
            $actor = $this->resolveEligibleActor($claimed);
            if ($actor === null || $actor['role'] !== 'department_head') {
                throw new AuthorizationException('Only an active department head may designate departmental document custodians.');
            }

            if ($target['office_id'] !== $actor['office_id']) {
                throw new AuthorizationException('Departmental custodians must belong to the same active office.');
            }

            if ($target['user_id'] === $actor['user_id']) {
                throw new AuthorizationException('Department heads already hold departmental document management authority.');
            }

            if ($collection !== null && ($collection->scope_type !== DmsCollection::SCOPE_DEPARTMENT || (int) $collection->department_id !== $actor['office_id'])) {
                throw new AuthorizationException('Collection does not belong to your department.');
            }

            return [
                'actor' => $actor['user'],
                'actor_user_id' => $actor['user_id'],
                'target' => $target,
                'department_id' => $actor['office_id'],
                'collection_id' => $collection?->id,
                'authorization_reference' => $authorizationReference !== null && trim($authorizationReference) !== '' ? trim($authorizationReference) : null,
            ];
        }

        if ($scopeType === DmsCustodian::SCOPE_MUNICIPAL) {
            if (! $this->isSystemAdminTechnicalCustodian($claimed)) {
                throw new AuthorizationException('Only an active system administrator may record municipal custodian designations.');
            }

            $trimmedRef = $authorizationReference !== null ? trim($authorizationReference) : '';
            $ref = $trimmedRef !== '' ? $trimmedRef : null;

            if ($collection !== null && $collection->scope_type !== DmsCollection::SCOPE_MUNICIPAL) {
                throw new AuthorizationException('Selected collection is not a municipal collection.');
            }

            $freshAdmin = User::query()->findOrFail($claimed->getKey());

            return [
                'actor' => $freshAdmin,
                'actor_user_id' => (int) $freshAdmin->id,
                'target' => $target,
                'department_id' => null,
                'collection_id' => $collection?->id,
                'authorization_reference' => $ref,
            ];
        }

        throw new AuthorizationException('Unsupported custodian scope.');
    }

    /**
     * @return array{actor:User,actor_user_id:int}
     */
    public function authorizeRevokeCustodian(User $claimed, DmsCustodian $custodian): array
    {
        $this->requireEnabled();

        if ($custodian->revoked_at !== null) {
            throw new AuthorizationException('Custodian designation is already permanently revoked.');
        }

        if ($custodian->scope_type === DmsCustodian::SCOPE_DEPARTMENT) {
            $actor = $this->resolveEligibleActor($claimed);
            if ($actor === null || $actor['role'] !== 'department_head' || (int) $custodian->department_id !== $actor['office_id']) {
                throw new AuthorizationException('Only the owning department head may revoke this departmental custodian.');
            }

            return [
                'actor' => $actor['user'],
                'actor_user_id' => $actor['user_id'],
            ];
        }

        if ($custodian->scope_type === DmsCustodian::SCOPE_MUNICIPAL) {
            if (! $this->isSystemAdminTechnicalCustodian($claimed)) {
                throw new AuthorizationException('Only an active system administrator may revoke a municipal custodian designation.');
            }

            $freshAdmin = User::query()->findOrFail($claimed->getKey());

            return [
                'actor' => $freshAdmin,
                'actor_user_id' => (int) $freshAdmin->id,
            ];
        }

        throw new AuthorizationException('Unsupported custodian scope.');
    }

    /**
     * Eligible active same-office employees for department head designation.
     *
     * @return array<int, array{user_id:int,name:string,email:string,position:?string}>
     */
    public function eligibleDepartmentCandidates(int $departmentId, int $excludeUserId): array
    {
        return Employee::query()
            ->with('user:id,name,email,is_active,account_status')
            ->where('department_id', $departmentId)
            ->where('employment_status', 'active')
            ->whereNull('separation_date')
            ->whereNotNull('user_id')
            ->where('user_id', '<>', $excludeUserId)
            ->orderBy('full_name')
            ->orderBy('id')
            ->get()
            ->filter(static fn (Employee $e): bool => $e->user !== null && $e->user->is_active && $e->user->account_status === 'active')
            ->map(static fn (Employee $e): array => [
                'user_id' => (int) $e->user_id,
                'name' => (string) $e->user->name,
                'email' => (string) $e->user->email,
                'position' => $e->position_title,
            ])
            ->values()
            ->all();
    }

    /**
     * Eligible active municipal employees for municipal custodian designation.
     *
     * @return array<int, array{user_id:int,name:string,email:string,department:?string}>
     */
    public function eligibleMunicipalCandidates(): array
    {
        return Employee::query()
            ->with(['user:id,name,email,is_active,account_status', 'department:id,name,code,is_active'])
            ->where('employment_status', 'active')
            ->whereNull('separation_date')
            ->whereNotNull('user_id')
            ->orderBy('full_name')
            ->orderBy('id')
            ->get()
            ->filter(static fn (Employee $e): bool => $e->user !== null
                && $e->user->is_active
                && $e->user->account_status === 'active'
                && $e->department !== null
                && $e->department->is_active)
            ->map(static fn (Employee $e): array => [
                'user_id' => (int) $e->user_id,
                'name' => (string) $e->user->name,
                'email' => (string) $e->user->email,
                'department' => $e->department->code ?: $e->department->name,
            ])
            ->values()
            ->all();
    }
}
