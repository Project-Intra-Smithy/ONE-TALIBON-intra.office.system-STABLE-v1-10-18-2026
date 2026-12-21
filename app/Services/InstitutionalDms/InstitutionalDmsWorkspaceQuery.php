<?php

declare(strict_types=1);

namespace App\Services\InstitutionalDms;

use App\Models\AuditLog;
use App\Models\Department;
use App\Models\DmsCollection;
use App\Models\DmsCustodian;
use App\Models\DmsDocument;
use App\Models\DmsFolder;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Authorized read-model query for the Managed Files workspace inside Document Center.
 */
final class InstitutionalDmsWorkspaceQuery
{
    public function __construct(
        private readonly InstitutionalDmsAccess $access,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function workspace(User $claimed, array $filters): array
    {
        $abilities = $this->access->abilities($claimed);
        $actor = $this->access->resolveEligibleActor($claimed);
        $includeArchived = filter_var($filters['include_archived'] ?? false, FILTER_VALIDATE_BOOL);
        $viewMode = ($filters['managed_view'] ?? 'list') === 'grid' ? 'grid' : 'list';
        $search = trim((string) ($filters['managed_search'] ?? ''));
        $confidentiality = trim((string) ($filters['managed_confidentiality'] ?? ''));
        $documentType = trim((string) ($filters['managed_document_type'] ?? ''));
        $classification = trim((string) ($filters['managed_classification'] ?? ''));

        $collections = $this->visibleCollections($claimed, $actor, $includeArchived);
        $requestedScope = isset($filters['managed_scope']) && in_array($filters['managed_scope'], [DmsCollection::SCOPE_DEPARTMENT, DmsCollection::SCOPE_MUNICIPAL], true)
            ? (string) $filters['managed_scope']
            : null;
        $selectedCollectionPublicId = isset($filters['collection']) && is_string($filters['collection'])
            ? $filters['collection']
            : null;

        /** @var DmsCollection|null $defaultDepartmentCollection */
        $defaultDepartmentCollection = $collections->first(
            static fn (DmsCollection $c): bool => $c->scope_type === DmsCollection::SCOPE_DEPARTMENT && $c->archived_at === null,
        ) ?? $collections->first(
            static fn (DmsCollection $c): bool => $c->scope_type === DmsCollection::SCOPE_DEPARTMENT,
        );

        /** @var DmsCollection|null $defaultMunicipalCollection */
        $defaultMunicipalCollection = $collections->first(
            static fn (DmsCollection $c): bool => $c->scope_type === DmsCollection::SCOPE_MUNICIPAL && $c->archived_at === null,
        ) ?? $collections->first(
            static fn (DmsCollection $c): bool => $c->scope_type === DmsCollection::SCOPE_MUNICIPAL,
        );

        /** @var DmsCollection|null $selectedCollection */
        if ($selectedCollectionPublicId !== null) {
            $selectedCollection = $collections->firstWhere('public_id', $selectedCollectionPublicId);
        } elseif ($requestedScope === DmsCollection::SCOPE_DEPARTMENT) {
            $selectedCollection = $defaultDepartmentCollection;
        } elseif ($requestedScope === DmsCollection::SCOPE_MUNICIPAL) {
            $selectedCollection = $defaultMunicipalCollection;
        } else {
            $selectedCollection = $defaultDepartmentCollection ?? $defaultMunicipalCollection ?? $collections->first();
        }

        $activeScope = $selectedCollection?->scope_type
            ?? $requestedScope
            ?? ($actor !== null ? DmsCollection::SCOPE_DEPARTMENT : DmsCollection::SCOPE_MUNICIPAL);

        $actorDepartment = null;
        if ($actor !== null && isset($actor['office_id'])) {
            $dept = Department::query()->find($actor['office_id'], ['id', 'code', 'name', 'short_name']);
            if ($dept !== null) {
                $actorDepartment = [
                    'id' => (int) $dept->id,
                    'code' => (string) $dept->code,
                    'name' => (string) $dept->name,
                    'shortName' => $dept->short_name,
                ];
            }
        }

        $canManageSelected = $selectedCollection !== null
            && $this->access->canManageCollection($claimed, $selectedCollection);
        $canViewArchivedInSelected = $selectedCollection !== null
            && $this->access->canManageCollection($claimed, $selectedCollection, ignoreFeatureFlag: true);

        $allFoldersInCollection = collect();
        $selectedFolder = null;
        $breadcrumbs = [];
        $childFolders = [];
        $documents = [];
        $selectedDocumentPayload = null;

        if ($selectedCollection !== null) {
            $folderQuery = DmsFolder::query()
                ->where('collection_id', $selectedCollection->id)
                ->orderBy('depth')
                ->orderBy('name');

            if (! ($includeArchived && $canViewArchivedInSelected)) {
                $folderQuery->whereNull('archived_at');
            }

            $allFoldersInCollection = $folderQuery->get();

            $selectedFolderPublicId = isset($filters['folder']) && is_string($filters['folder'])
                ? $filters['folder']
                : null;
            if ($selectedFolderPublicId !== null) {
                $selectedFolder = $allFoldersInCollection->firstWhere('public_id', $selectedFolderPublicId);
            }

            $breadcrumbs = $this->buildBreadcrumbs($allFoldersInCollection, $selectedFolder);

            $childFolders = $allFoldersInCollection
                ->filter(static fn (DmsFolder $f): bool => $selectedFolder === null
                    ? $f->parent_folder_id === null
                    : (int) $f->parent_folder_id === (int) $selectedFolder->id)
                ->values()
                ->map(static fn (DmsFolder $f): array => [
                    'id' => (int) $f->id,
                    'publicId' => (string) $f->public_id,
                    'parentFolderId' => $f->parent_folder_id !== null ? (int) $f->parent_folder_id : null,
                    'name' => (string) $f->name,
                    'depth' => (int) $f->depth,
                    'archivedAt' => $f->archived_at?->toIso8601String(),
                    'archiveReason' => $f->archive_reason,
                    'updatedAt' => $f->updated_at?->toIso8601String(),
                ])
                ->all();

            $docQuery = DmsDocument::query()
                ->with(['currentVersion:id,public_id,dms_document_id,version_number,original_name,mime_type,extension,size_bytes,checksum_sha256,created_at', 'folder:id,public_id,name,archived_at', 'createdBy:id,name', 'ownerDepartment:id,code,name'])
                ->where('collection_id', $selectedCollection->id);

            if (! ($includeArchived && $canViewArchivedInSelected)) {
                $docQuery->whereNull('archived_at');
                $docQuery->where(function ($q): void {
                    $q->whereNull('folder_id')
                        ->orWhereHas('folder', fn ($fq) => $fq->whereNull('archived_at'));
                });
            }

            if (! $canViewArchivedInSelected) {
                $docQuery->whereIn('confidentiality', ['public', 'internal']);
            }

            // When searching with no folder filter or inside a folder, narrow to current folder unless search is active across collection.
            if ($search === '') {
                if ($selectedFolder === null) {
                    $docQuery->whereNull('folder_id');
                } else {
                    $docQuery->where('folder_id', $selectedFolder->id);
                }
            } else {
                if ($selectedFolder !== null) {
                    $subtreeIds = $this->descendantIds($allFoldersInCollection, (int) $selectedFolder->id);
                    $docQuery->whereIn('folder_id', $subtreeIds);
                }
                $pattern = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
                $docQuery->where(function ($q) use ($pattern): void {
                    $q->where('title', 'ilike', $pattern)
                        ->orWhere('description', 'ilike', $pattern)
                        ->orWhere('external_reference', 'ilike', $pattern)
                        ->orWhereRaw('thematic_tags::text ilike ?', [$pattern]);
                });
            }

            if ($confidentiality !== '' && in_array($confidentiality, (array) config('institutional_dms.confidentialities', []), true)) {
                $docQuery->where('confidentiality', $confidentiality);
            }

            if ($documentType !== '') {
                $docQuery->where('document_type_code', $documentType);
            }

            if ($classification !== '') {
                $docQuery->where('functional_classification_code', $classification);
            }

            $docModels = $docQuery
                ->orderByDesc('updated_at')
                ->limit(100)
                ->get();

            $selectedScopeType = (string) $selectedCollection->scope_type;
            $selectedOfficeLabel = $selectedCollection->department?->code ?: $selectedCollection->department?->name;

            $documents = $docModels->map(static fn (DmsDocument $doc): array => [
                'id' => (int) $doc->id,
                'publicId' => (string) $doc->public_id,
                'collectionId' => (int) $doc->collection_id,
                'collectionScopeType' => $selectedScopeType,
                'folderId' => $doc->folder_id !== null ? (int) $doc->folder_id : null,
                'folderName' => $doc->folder?->name,
                'title' => (string) $doc->title,
                'description' => $doc->description,
                'documentTypeCode' => $doc->document_type_code,
                'functionalClassificationCode' => $doc->functional_classification_code,
                'confidentiality' => (string) $doc->confidentiality,
                'effectiveAudience' => InstitutionalDmsAccess::describeEffectiveAudience(
                    $selectedScopeType,
                    (string) $doc->confidentiality,
                    $doc->ownerDepartment?->code ?: $doc->ownerDepartment?->name ?: $selectedOfficeLabel,
                ),
                'externalReference' => $doc->external_reference,
                'thematicTags' => is_array($doc->thematic_tags) ? $doc->thematic_tags : [],
                'currentVersionNumber' => (int) $doc->current_version_number,
                'ownerDepartment' => $doc->ownerDepartment ? [
                    'id' => (int) $doc->ownerDepartment->id,
                    'code' => $doc->ownerDepartment->code,
                    'name' => $doc->ownerDepartment->name,
                ] : null,
                'createdByName' => $doc->createdBy?->name,
                'archivedAt' => $doc->archived_at?->toIso8601String(),
                'archiveReason' => $doc->archive_reason,
                'updatedAt' => $doc->updated_at?->toIso8601String(),
                'currentVersion' => $doc->currentVersion ? [
                    'publicId' => (string) $doc->currentVersion->public_id,
                    'versionNumber' => (int) $doc->currentVersion->version_number,
                    'originalName' => (string) $doc->currentVersion->original_name,
                    'mimeType' => (string) $doc->currentVersion->mime_type,
                    'extension' => (string) $doc->currentVersion->extension,
                    'sizeBytes' => (int) $doc->currentVersion->size_bytes,
                    'checksumSha256' => (string) $doc->currentVersion->checksum_sha256,
                    'createdAt' => $doc->currentVersion->created_at?->toIso8601String(),
                    'downloadUrl' => route('documents.managed.versions.download', ['version' => $doc->currentVersion->public_id]),
                    'previewUrl' => InstitutionalDmsStorageService::isPreviewableMime($doc->currentVersion->mime_type)
                        ? route('documents.managed.versions.preview', ['version' => $doc->currentVersion->public_id])
                        : null,
                ] : null,
            ])->values()->all();

            $selectedDocPublicId = isset($filters['managed_document']) && is_string($filters['managed_document'])
                ? $filters['managed_document']
                : null;
            if ($selectedDocPublicId !== null) {
                $candidateDoc = DmsDocument::query()
                    ->with(['collection.department:id,code,name', 'folder', 'ownerDepartment:id,code,name', 'createdBy:id,name', 'archivedBy:id,name', 'versions.uploadedBy:id,name'])
                    ->where('public_id', $selectedDocPublicId)
                    ->where('collection_id', $selectedCollection->id)
                    ->first();

                if ($candidateDoc !== null && $this->access->canViewDocument($claimed, $candidateDoc)) {
                    $selectedDocumentPayload = $this->presentSelectedDocument($candidateDoc);
                }
            }
        }

        $custodiansPayload = $this->custodiansPayload($claimed, $actor, $abilities);

        return [
            'enabled' => $abilities['enabled'],
            'abilities' => $abilities,
            'actorDepartment' => $actorDepartment,
            'activeScope' => $activeScope,
            'defaultCollections' => [
                'department' => $defaultDepartmentCollection?->public_id,
                'municipal' => $defaultMunicipalCollection?->public_id,
            ],
            'collections' => $collections->map(fn (DmsCollection $c): array => [
                'id' => (int) $c->id,
                'publicId' => (string) $c->public_id,
                'scopeType' => (string) $c->scope_type,
                'departmentId' => $c->department_id !== null ? (int) $c->department_id : null,
                'departmentName' => $c->department?->name,
                'departmentCode' => $c->department?->code,
                'name' => (string) $c->name,
                'description' => $c->description,
                'defaultConfidentiality' => (string) $c->default_confidentiality,
                'archivedAt' => $c->archived_at?->toIso8601String(),
                'archiveReason' => $c->archive_reason,
                'canManage' => $this->access->canManageCollection($claimed, $c),
                'canViewArchived' => $this->access->canManageCollection($claimed, $c, ignoreFeatureFlag: true),
            ])->values()->all(),
            'selectedCollection' => $selectedCollection ? [
                'id' => (int) $selectedCollection->id,
                'publicId' => (string) $selectedCollection->public_id,
                'scopeType' => (string) $selectedCollection->scope_type,
                'departmentName' => $selectedCollection->department?->name,
                'departmentCode' => $selectedCollection->department?->code,
                'name' => (string) $selectedCollection->name,
                'description' => $selectedCollection->description,
                'defaultConfidentiality' => (string) $selectedCollection->default_confidentiality,
                'archivedAt' => $selectedCollection->archived_at?->toIso8601String(),
                'canManage' => $canManageSelected,
                'canViewArchived' => $canViewArchivedInSelected,
            ] : null,
            'selectedFolder' => $selectedFolder ? [
                'id' => (int) $selectedFolder->id,
                'publicId' => (string) $selectedFolder->public_id,
                'parentFolderId' => $selectedFolder->parent_folder_id !== null ? (int) $selectedFolder->parent_folder_id : null,
                'name' => (string) $selectedFolder->name,
                'depth' => (int) $selectedFolder->depth,
                'archivedAt' => $selectedFolder->archived_at?->toIso8601String(),
            ] : null,
            'breadcrumbs' => $breadcrumbs,
            'folders' => $childFolders,
            'allFolders' => $allFoldersInCollection->map(static fn (DmsFolder $f): array => [
                'id' => (int) $f->id,
                'publicId' => (string) $f->public_id,
                'parentFolderId' => $f->parent_folder_id !== null ? (int) $f->parent_folder_id : null,
                'name' => (string) $f->name,
                'depth' => (int) $f->depth,
                'archivedAt' => $f->archived_at?->toIso8601String(),
            ])->values()->all(),
            'documents' => $documents,
            'selectedDocument' => $selectedDocumentPayload,
            'custodians' => $custodiansPayload['records'],
            'custodianCandidates' => $custodiansPayload['candidates'],
            'filters' => [
                'managed_scope' => $activeScope,
                'collection' => $selectedCollection?->public_id,
                'folder' => $selectedFolder?->public_id,
                'managed_search' => $search,
                'managed_view' => $viewMode,
                'managed_confidentiality' => $confidentiality,
                'managed_document_type' => $documentType,
                'managed_classification' => $classification,
                'include_archived' => $includeArchived && $canViewArchivedInSelected,
                'managed_document' => $selectedDocumentPayload['publicId'] ?? null,
            ],
            'vocabularies' => [
                'confidentialities' => (array) config('institutional_dms.confidentialities', []),
                'documentTypes' => (array) config('institutional_dms.document_types', []),
                'functionalClassifications' => (array) config('institutional_dms.functional_classifications', []),
                'allowedExtensions' => (array) config('institutional_dms.allowed_extensions', []),
                'maxUploadMb' => (int) config('institutional_dms.max_upload_mb', 15),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function emptyWorkspace(User $claimed, array $filters): array
    {
        return [
            'enabled' => $this->access->isEnabled(),
            'abilities' => [
                'enabled' => $this->access->isEnabled(),
                'eligible' => false,
                'can_create_department_collection' => false,
                'can_create_municipal_collection' => false,
                'can_designate_department_custodian' => false,
                'can_designate_municipal_custodian' => false,
                'office_id' => null,
                'office_code' => null,
            ],
            'actorDepartment' => null,
            'activeScope' => null,
            'defaultCollections' => [
                'department' => null,
                'municipal' => null,
            ],
            'collections' => [],
            'selectedCollection' => null,
            'selectedFolder' => null,
            'breadcrumbs' => [],
            'folders' => [],
            'allFolders' => [],
            'documents' => [],
            'selectedDocument' => null,
            'custodians' => [],
            'custodianCandidates' => ['department' => [], 'municipal' => []],
            'filters' => [
                'collection' => null,
                'folder' => null,
                'managed_search' => (string) ($filters['managed_search'] ?? ''),
                'managed_view' => ($filters['managed_view'] ?? 'list') === 'grid' ? 'grid' : 'list',
                'managed_confidentiality' => (string) ($filters['managed_confidentiality'] ?? ''),
                'managed_document_type' => (string) ($filters['managed_document_type'] ?? ''),
                'managed_classification' => (string) ($filters['managed_classification'] ?? ''),
                'include_archived' => false,
                'managed_document' => null,
            ],
            'vocabularies' => [
                'confidentialities' => (array) config('institutional_dms.confidentialities', []),
                'documentTypes' => (array) config('institutional_dms.document_types', []),
                'functionalClassifications' => (array) config('institutional_dms.functional_classifications', []),
                'allowedExtensions' => (array) config('institutional_dms.allowed_extensions', []),
                'maxUploadMb' => (int) config('institutional_dms.max_upload_mb', 15),
            ],
        ];
    }

    /**
     * @param  array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string,user:User}|null  $actor
     * @return Collection<int, DmsCollection>
     */
    private function visibleCollections(User $claimed, ?array $actor, bool $includeArchived): Collection
    {
        if ($actor === null) {
            return collect();
        }

        $query = DmsCollection::query()
            ->with('department:id,code,name')
            ->where(function ($q) use ($actor): void {
                $q->where('scope_type', DmsCollection::SCOPE_MUNICIPAL)
                    ->orWhere(function ($dept) use ($actor): void {
                        $dept->where('scope_type', DmsCollection::SCOPE_DEPARTMENT)
                            ->where('department_id', $actor['office_id']);
                    });
            })
            ->orderBy('scope_type')
            ->orderBy('name');

        if (! $includeArchived) {
            $query->whereNull('archived_at');
        }

        return $query->get()
            ->filter(fn (DmsCollection $c): bool => $this->access->canViewCollection($claimed, $c))
            ->values();
    }

    /**
     * @param  Collection<int, DmsFolder>  $folders
     * @return array<int, array{id:int,publicId:string,name:string}>
     */
    private function buildBreadcrumbs(Collection $folders, ?DmsFolder $current): array
    {
        if ($current === null) {
            return [];
        }

        $byId = $folders->keyBy('id');
        $trail = [];
        $cursor = $current;
        $guard = 0;

        while ($cursor !== null && $guard < 20) {
            array_unshift($trail, [
                'id' => (int) $cursor->id,
                'publicId' => (string) $cursor->public_id,
                'name' => (string) $cursor->name,
            ]);
            $cursor = $cursor->parent_folder_id !== null ? $byId->get($cursor->parent_folder_id) : null;
            $guard++;
        }

        return $trail;
    }

    /**
     * @param  Collection<int, DmsFolder>  $folders
     * @return array<int, int>
     */
    private function descendantIds(Collection $folders, int $rootId): array
    {
        $ids = [$rootId];
        $queue = [$rootId];

        while ($queue !== []) {
            $parentId = array_shift($queue);
            foreach ($folders as $folder) {
                if ((int) $folder->parent_folder_id === $parentId) {
                    $ids[] = (int) $folder->id;
                    $queue[] = (int) $folder->id;
                }
            }
        }

        return $ids;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentSelectedDocument(DmsDocument $document): array
    {
        $auditHistory = AuditLog::query()
            ->with('actor:id,name')
            ->where('entity_type', 'dms_document')
            ->where('entity_id', $document->id)
            ->orderByDesc('created_at')
            ->limit(25)
            ->get()
            ->map(static fn (AuditLog $log): array => [
                'id' => (int) $log->id,
                'action' => (string) $log->action,
                'description' => (string) $log->summary,
                'actorName' => $log->actor?->name ?? 'System',
                'createdAt' => $log->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $scopeType = (string) ($document->collection?->scope_type ?? DmsCollection::SCOPE_DEPARTMENT);
        $officeLabel = $document->ownerDepartment?->code
            ?: $document->ownerDepartment?->name
            ?: $document->collection?->department?->code
            ?: $document->collection?->department?->name;

        return [
            'id' => (int) $document->id,
            'publicId' => (string) $document->public_id,
            'collectionId' => (int) $document->collection_id,
            'collectionScopeType' => $scopeType,
            'folderId' => $document->folder_id !== null ? (int) $document->folder_id : null,
            'folderName' => $document->folder?->name,
            'title' => (string) $document->title,
            'description' => $document->description,
            'documentTypeCode' => $document->document_type_code,
            'functionalClassificationCode' => $document->functional_classification_code,
            'confidentiality' => (string) $document->confidentiality,
            'effectiveAudience' => InstitutionalDmsAccess::describeEffectiveAudience(
                $scopeType,
                (string) $document->confidentiality,
                $officeLabel,
            ),
            'externalReference' => $document->external_reference,
            'thematicTags' => is_array($document->thematic_tags) ? $document->thematic_tags : [],
            'currentVersionNumber' => (int) $document->current_version_number,
            'ownerDepartment' => $document->ownerDepartment ? [
                'id' => (int) $document->ownerDepartment->id,
                'code' => $document->ownerDepartment->code,
                'name' => $document->ownerDepartment->name,
            ] : null,
            'createdByName' => $document->createdBy?->name,
            'archivedAt' => $document->archived_at?->toIso8601String(),
            'archivedByName' => $document->archivedBy?->name,
            'archiveReason' => $document->archive_reason,
            'createdAt' => $document->created_at?->toIso8601String(),
            'updatedAt' => $document->updated_at?->toIso8601String(),
            'versions' => $document->versions->map(static fn ($v): array => [
                'id' => (int) $v->id,
                'publicId' => (string) $v->public_id,
                'versionNumber' => (int) $v->version_number,
                'originalName' => (string) $v->original_name,
                'mimeType' => (string) $v->mime_type,
                'extension' => (string) $v->extension,
                'sizeBytes' => (int) $v->size_bytes,
                'checksumSha256' => (string) $v->checksum_sha256,
                'changeSummary' => $v->change_summary,
                'uploadedByName' => $v->uploadedBy?->name,
                'createdAt' => $v->created_at?->toIso8601String(),
                'downloadUrl' => route('documents.managed.versions.download', ['version' => $v->public_id]),
                'previewUrl' => InstitutionalDmsStorageService::isPreviewableMime($v->mime_type)
                    ? route('documents.managed.versions.preview', ['version' => $v->public_id])
                    : null,
            ])->values()->all(),
            'auditHistory' => $auditHistory,
        ];
    }

    /**
     * @param  array{user_id:int,employee_id:int,office_id:int,office_code:?string,role:?string,user:User}|null  $actor
     * @param  array<string, mixed>  $abilities
     * @return array{records:array<int,array<string,mixed>>,candidates:array{department:array<int,array<string,mixed>>,municipal:array<int,array<string,mixed>>}}
     */
    private function custodiansPayload(User $claimed, ?array $actor, array $abilities): array
    {
        $canDept = (bool) ($abilities['can_designate_department_custodian'] ?? false);
        $canMuni = (bool) ($abilities['can_designate_municipal_custodian'] ?? false);

        if (! $canDept && ! $canMuni) {
            return [
                'records' => [],
                'candidates' => ['department' => [], 'municipal' => []],
            ];
        }

        $query = DmsCustodian::query()
            ->with(['user:id,name,email', 'department:id,code,name', 'collection:id,public_id,name', 'grantedBy:id,name', 'revokedBy:id,name'])
            ->where(function ($q) use ($canDept, $canMuni, $actor): void {
                if ($canDept && $actor !== null) {
                    $q->orWhere(function ($dept) use ($actor): void {
                        $dept->where('scope_type', DmsCustodian::SCOPE_DEPARTMENT)
                            ->where('department_id', $actor['office_id']);
                    });
                }
                if ($canMuni) {
                    $q->orWhere('scope_type', DmsCustodian::SCOPE_MUNICIPAL);
                }
            })
            ->orderByRaw('revoked_at IS NOT NULL')
            ->orderByDesc('granted_at')
            ->limit(50);

        $records = $query->get()->map(static fn (DmsCustodian $c): array => [
            'id' => (int) $c->id,
            'userId' => (int) $c->user_id,
            'userName' => $c->user?->name,
            'userEmail' => $c->user?->email,
            'scopeType' => (string) $c->scope_type,
            'departmentCode' => $c->department?->code,
            'collectionName' => $c->collection?->name,
            'authorizationReference' => $c->authorization_reference,
            'grantedByName' => $c->grantedBy?->name,
            'grantedAt' => $c->granted_at?->toIso8601String(),
            'revokedAt' => $c->revoked_at?->toIso8601String(),
            'revokedByName' => $c->revokedBy?->name,
            'revocationReason' => $c->revocation_reason,
            'notes' => $c->notes,
        ])->values()->all();

        return [
            'records' => $records,
            'candidates' => [
                'department' => $canDept && $actor !== null
                    ? $this->access->eligibleDepartmentCandidates($actor['office_id'], $actor['user_id'])
                    : [],
                'municipal' => $canMuni
                    ? $this->access->eligibleMunicipalCandidates()
                    : [],
            ],
        ];
    }
}
