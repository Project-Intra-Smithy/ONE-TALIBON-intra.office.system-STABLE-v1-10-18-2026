<?php

declare(strict_types=1);

namespace App\Services\InstitutionalDms;

use App\Models\Department;
use App\Models\DmsCollection;
use App\Models\DmsCustodian;
use App\Models\DmsDocument;
use App\Models\DmsDocumentVersion;
use App\Models\DmsFolder;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Transactional domain service for standalone institutional DMS operations.
 *
 * Enforces:
 * - Scoped collection and nested folder consistency under row locks.
 * - Cycle-free folder moves with descendant depth recalculation.
 * - Immutable version creation with write-ahead storage rollback on failure.
 * - Reversible archival and restoration (never permanent deletion).
 * - Folder movement never alters collection ownership or confidentiality.
 */
final class InstitutionalDmsService
{
    public function __construct(
        private readonly InstitutionalDmsAccess $access,
        private readonly InstitutionalDmsStorageService $storage,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Resolve or auto-provision the default shared-drive collection for the given scope
     * on first authorized write, so municipal employees can upload files or create folders
     * directly without manually creating internal collection objects first.
     */
    public function ensureDefaultCollection(User $claimed, string $scopeType): DmsCollection
    {
        try {
            return DB::transaction(function () use ($claimed, $scopeType): DmsCollection {
                $auth = $this->access->authorizeCreateCollection($claimed, $scopeType, lock: true);

                $existing = DmsCollection::query()
                    ->active()
                    ->where('scope_type', $scopeType)
                    ->when(
                        $auth['department_id'] === null,
                        fn ($q) => $q->whereNull('department_id'),
                        fn ($q) => $q->where('department_id', $auth['department_id']),
                    )
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->first();

                if ($existing instanceof DmsCollection) {
                    return $existing;
                }

                if ($scopeType === DmsCollection::SCOPE_DEPARTMENT) {
                    $deptName = Department::query()
                        ->whereKey($auth['department_id'])
                        ->value('name');
                    $name = trim((string) ($deptName ?: 'Office')).' Files';
                    $defaultConfidentiality = 'internal';
                    $description = 'Default shared files workspace for '.($deptName ?: 'this office').'.';
                } else {
                    $name = 'Municipal Files';
                    $defaultConfidentiality = 'public';
                    $description = 'Shared municipal files accessible across Talibon offices.';
                }

                $collection = DmsCollection::query()->create([
                    'scope_type' => $scopeType,
                    'department_id' => $auth['department_id'],
                    'name' => $name,
                    'normalized_name' => Str::lower($name),
                    'description' => $description,
                    'default_confidentiality' => $defaultConfidentiality,
                    'created_by_user_id' => $auth['user_id'],
                    'updated_by_user_id' => $auth['user_id'],
                ]);

                $this->audit->record(
                    $auth['user'],
                    'dms.collection.created',
                    "Initialized default {$collection->scope_type} files workspace '{$collection->name}'.",
                    'allowed',
                    'dms_collection',
                    $collection->id,
                );

                return $collection;
            });
        } catch (UniqueConstraintViolationException) {
            $auth = $this->access->authorizeCreateCollection($claimed, $scopeType);

            return DmsCollection::query()
                ->active()
                ->where('scope_type', $scopeType)
                ->when(
                    $auth['department_id'] === null,
                    fn ($q) => $q->whereNull('department_id'),
                    fn ($q) => $q->where('department_id', $auth['department_id']),
                )
                ->orderBy('id')
                ->firstOrFail();
        }
    }

    /**
     * @param  array{scope_type:string,name:string,description?:?string,default_confidentiality?:string}  $data
     */
    public function createCollection(User $claimed, array $data): DmsCollection
    {
        try {
            return DB::transaction(function () use ($claimed, $data): DmsCollection {
                $auth = $this->access->authorizeCreateCollection($claimed, $data['scope_type'], lock: true);

                $name = trim($data['name']);
                $normalized = Str::lower($name);

                $exists = DmsCollection::query()
                    ->active()
                    ->where('scope_type', $data['scope_type'])
                    ->when(
                        $auth['department_id'] === null,
                        fn ($q) => $q->whereNull('department_id'),
                        fn ($q) => $q->where('department_id', $auth['department_id']),
                    )
                    ->where('normalized_name', $normalized)
                    ->lockForUpdate()
                    ->exists();

                if ($exists) {
                    throw ValidationException::withMessages([
                        'name' => 'An active institutional collection with this name already exists in this scope.',
                    ]);
                }

                $collection = DmsCollection::query()->create([
                    'scope_type' => $data['scope_type'],
                    'department_id' => $auth['department_id'],
                    'name' => $name,
                    'normalized_name' => $normalized,
                    'description' => isset($data['description']) && trim($data['description']) !== '' ? trim($data['description']) : null,
                    'default_confidentiality' => $data['default_confidentiality'] ?? 'internal',
                    'created_by_user_id' => $auth['user_id'],
                    'updated_by_user_id' => $auth['user_id'],
                ]);

                $this->audit->record(
                    $auth['user'],
                    'dms.collection.created',
                    "Created {$collection->scope_type} institutional collection '{$collection->name}'.",
                    'allowed',
                    'dms_collection',
                    $collection->id,
                );

                return $collection;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'name' => 'An active institutional collection with this name already exists in this scope.',
            ]);
        }
    }

    public function archiveCollection(User $claimed, DmsCollection $collection, ?string $reason = null): DmsCollection
    {
        return DB::transaction(function () use ($claimed, $collection, $reason): DmsCollection {
            $locked = DmsCollection::query()->lockForUpdate()->findOrFail($collection->getKey());
            $actor = $this->access->authorizeManageCollection($claimed, $locked, lock: true);

            if ($locked->archived_at !== null) {
                throw ValidationException::withMessages([
                    'collection' => 'This institutional collection is already archived.',
                ]);
            }

            $locked->update([
                'archived_at' => now(),
                'archived_by_user_id' => $actor['user_id'],
                'archive_reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
                'updated_by_user_id' => $actor['user_id'],
            ]);

            $this->audit->record(
                $actor['user'],
                'dms.collection.archived',
                "Archived institutional collection '{$locked->name}'.",
                'allowed',
                'dms_collection',
                $locked->id,
            );

            return $locked->fresh();
        });
    }

    public function restoreCollection(User $claimed, DmsCollection $collection): DmsCollection
    {
        try {
            return DB::transaction(function () use ($claimed, $collection): DmsCollection {
                $locked = DmsCollection::query()->lockForUpdate()->findOrFail($collection->getKey());
                $actor = $this->access->authorizeManageCollection($claimed, $locked, lock: true);

                if ($locked->archived_at === null) {
                    throw ValidationException::withMessages([
                        'collection' => 'This institutional collection is already active.',
                    ]);
                }

                $conflict = DmsCollection::query()
                    ->active()
                    ->where('scope_type', $locked->scope_type)
                    ->when(
                        $locked->department_id === null,
                        fn ($q) => $q->whereNull('department_id'),
                        fn ($q) => $q->where('department_id', $locked->department_id),
                    )
                    ->where('normalized_name', $locked->normalized_name)
                    ->whereKeyNot($locked->id)
                    ->lockForUpdate()
                    ->exists();

                if ($conflict) {
                    throw ValidationException::withMessages([
                        'collection' => 'Another active collection already uses this name in the same scope.',
                    ]);
                }

                $locked->update([
                    'archived_at' => null,
                    'restored_at' => now(),
                    'restored_by_user_id' => $actor['user_id'],
                    'updated_by_user_id' => $actor['user_id'],
                ]);

                $this->audit->record(
                    $actor['user'],
                    'dms.collection.restored',
                    "Restored institutional collection '{$locked->name}'.",
                    'allowed',
                    'dms_collection',
                    $locked->id,
                );

                return $locked->fresh();
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'collection' => 'Another active collection already uses this name in the same scope.',
            ]);
        }
    }

    /**
     * @param  array{name:string,parent_folder_id?:?int}  $data
     */
    public function createFolder(User $claimed, DmsCollection $collection, array $data): DmsFolder
    {
        try {
            return DB::transaction(function () use ($claimed, $collection, $data): DmsFolder {
                $lockedCollection = DmsCollection::query()->lockForUpdate()->findOrFail($collection->getKey());
                $actor = $this->access->authorizeManageCollection($claimed, $lockedCollection, lock: true);

                if ($lockedCollection->archived_at !== null) {
                    throw ValidationException::withMessages([
                        'collection' => 'Cannot create folders inside an archived collection.',
                    ]);
                }

                $parentId = isset($data['parent_folder_id']) && $data['parent_folder_id'] !== null
                    ? (int) $data['parent_folder_id']
                    : null;
                $depth = 0;

                if ($parentId !== null) {
                    $parent = DmsFolder::query()->lockForUpdate()->find($parentId);
                    if (! $parent instanceof DmsFolder || (int) $parent->collection_id !== (int) $lockedCollection->id) {
                        throw ValidationException::withMessages([
                            'parent_folder_id' => 'Parent folder must exist inside the same institutional collection.',
                        ]);
                    }
                    if ($parent->archived_at !== null) {
                        throw ValidationException::withMessages([
                            'parent_folder_id' => 'Cannot create a subfolder inside an archived folder.',
                        ]);
                    }
                    $depth = (int) $parent->depth + 1;
                    $maxDepth = (int) config('institutional_dms.max_folder_depth', 12);
                    if ($depth > $maxDepth) {
                        throw ValidationException::withMessages([
                            'parent_folder_id' => "Folder nesting cannot exceed depth {$maxDepth}.",
                        ]);
                    }
                }

                $name = trim($data['name']);
                $normalized = Str::lower($name);

                $siblingExists = DmsFolder::query()
                    ->active()
                    ->where('collection_id', $lockedCollection->id)
                    ->when(
                        $parentId === null,
                        fn ($q) => $q->whereNull('parent_folder_id'),
                        fn ($q) => $q->where('parent_folder_id', $parentId),
                    )
                    ->where('normalized_name', $normalized)
                    ->lockForUpdate()
                    ->exists();

                if ($siblingExists) {
                    throw ValidationException::withMessages([
                        'name' => 'An active folder with this name already exists in the selected parent folder.',
                    ]);
                }

                $folder = DmsFolder::query()->create([
                    'collection_id' => $lockedCollection->id,
                    'parent_folder_id' => $parentId,
                    'name' => $name,
                    'normalized_name' => $normalized,
                    'depth' => $depth,
                    'version_lock' => 1,
                    'created_by_user_id' => $actor['user_id'],
                    'updated_by_user_id' => $actor['user_id'],
                ]);

                $this->audit->record(
                    $actor['user'],
                    'dms.folder.created',
                    "Created folder '{$folder->name}' in collection '{$lockedCollection->name}'.",
                    'allowed',
                    'dms_folder',
                    $folder->id,
                );

                return $folder;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'name' => 'An active folder with this name already exists in the selected parent folder.',
            ]);
        }
    }

    public function renameFolder(User $claimed, DmsFolder $folder, string $newName): DmsFolder
    {
        try {
            return DB::transaction(function () use ($claimed, $folder, $newName): DmsFolder {
                $locked = DmsFolder::query()->lockForUpdate()->findOrFail($folder->getKey());
                $collection = DmsCollection::query()->lockForUpdate()->findOrFail($locked->collection_id);
                $actor = $this->access->authorizeManageCollection($claimed, $collection, lock: true);

                if ($collection->archived_at !== null || $locked->archived_at !== null) {
                    throw ValidationException::withMessages([
                        'name' => 'Archived folders cannot be renamed until restored.',
                    ]);
                }

                $name = trim($newName);
                $normalized = Str::lower($name);

                $conflict = DmsFolder::query()
                    ->active()
                    ->where('collection_id', $locked->collection_id)
                    ->when(
                        $locked->parent_folder_id === null,
                        fn ($q) => $q->whereNull('parent_folder_id'),
                        fn ($q) => $q->where('parent_folder_id', $locked->parent_folder_id),
                    )
                    ->where('normalized_name', $normalized)
                    ->whereKeyNot($locked->id)
                    ->lockForUpdate()
                    ->exists();

                if ($conflict) {
                    throw ValidationException::withMessages([
                        'name' => 'An active sibling folder already uses this name.',
                    ]);
                }

                $previous = $locked->name;
                $locked->update([
                    'name' => $name,
                    'normalized_name' => $normalized,
                    'version_lock' => (int) $locked->version_lock + 1,
                    'updated_by_user_id' => $actor['user_id'],
                ]);

                $this->audit->record(
                    $actor['user'],
                    'dms.folder.renamed',
                    "Renamed folder '{$previous}' to '{$name}'.",
                    'allowed',
                    'dms_folder',
                    $locked->id,
                );

                return $locked->fresh();
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'name' => 'An active sibling folder already uses this name.',
            ]);
        }
    }

    /**
     * Concurrency-safe folder move within the SAME institutional collection.
     * Locks the entire collection's folder hierarchy in deterministic ID order
     * to prevent cyclic moves and stale depth invariants under concurrency.
     */
    public function moveFolder(User $claimed, DmsFolder $folder, ?int $targetParentFolderId): DmsFolder
    {
        try {
            return DB::transaction(function () use ($claimed, $folder, $targetParentFolderId): DmsFolder {
                // Lock collection first, then all folders in the collection ordered by ID
                // to guarantee deadlock-free serialization of concurrent hierarchy moves.
                $collectionId = (int) DmsFolder::query()->whereKey($folder->getKey())->value('collection_id');
                $collection = DmsCollection::query()->lockForUpdate()->findOrFail($collectionId);
                $actor = $this->access->authorizeManageCollection($claimed, $collection, lock: true);

                if ($collection->archived_at !== null) {
                    throw ValidationException::withMessages([
                        'parent_folder_id' => 'Cannot move folders inside an archived collection.',
                    ]);
                }

                $allFolders = DmsFolder::query()
                    ->where('collection_id', $collection->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                /** @var DmsFolder|null $locked */
                $locked = $allFolders->get($folder->getKey());
                if (! $locked instanceof DmsFolder || $locked->archived_at !== null) {
                    throw ValidationException::withMessages([
                        'parent_folder_id' => 'Archived folders cannot be moved until restored.',
                    ]);
                }

                if ($targetParentFolderId === (int) $locked->id) {
                    throw ValidationException::withMessages([
                        'parent_folder_id' => 'A folder cannot be moved into itself.',
                    ]);
                }

                $newDepth = 0;
                if ($targetParentFolderId !== null) {
                    /** @var DmsFolder|null $targetParent */
                    $targetParent = $allFolders->get($targetParentFolderId);
                    if (! $targetParent instanceof DmsFolder) {
                        throw ValidationException::withMessages([
                            'parent_folder_id' => 'Target parent folder must belong to the same institutional collection.',
                        ]);
                    }
                    if ($targetParent->archived_at !== null) {
                        throw ValidationException::withMessages([
                            'parent_folder_id' => 'Cannot move a folder into an archived folder.',
                        ]);
                    }

                    // Walk upward from target parent to verify no cycle with $locked.
                    $cursor = $targetParent;
                    $hops = 0;
                    while ($cursor !== null) {
                        if ((int) $cursor->id === (int) $locked->id) {
                            throw ValidationException::withMessages([
                                'parent_folder_id' => 'Cannot move a folder into one of its own descendants.',
                            ]);
                        }
                        $hops++;
                        if ($hops > 20) {
                            throw ValidationException::withMessages([
                                'parent_folder_id' => 'Folder hierarchy integrity check failed.',
                            ]);
                        }
                        $cursor = $cursor->parent_folder_id !== null ? $allFolders->get($cursor->parent_folder_id) : null;
                    }

                    $newDepth = (int) $targetParent->depth + 1;
                }

                // Collect descendants in BFS order and validate max depth for entire subtree.
                $descendants = [];
                $queue = [(int) $locked->id];
                $subtreeMaxOffset = 0;
                $depthsById = [(int) $locked->id => $newDepth];

                while ($queue !== []) {
                    $currentId = array_shift($queue);
                    foreach ($allFolders as $candidate) {
                        if ((int) $candidate->parent_folder_id === $currentId) {
                            $childDepth = $depthsById[$currentId] + 1;
                            $depthsById[(int) $candidate->id] = $childDepth;
                            $subtreeMaxOffset = max($subtreeMaxOffset, $childDepth - $newDepth);
                            $descendants[] = $candidate;
                            $queue[] = (int) $candidate->id;
                        }
                    }
                }

                $maxDepth = (int) config('institutional_dms.max_folder_depth', 12);
                if ($newDepth + $subtreeMaxOffset > $maxDepth) {
                    throw ValidationException::withMessages([
                        'parent_folder_id' => "Moving this folder would exceed the maximum nesting depth of {$maxDepth}.",
                    ]);
                }

                $conflict = DmsFolder::query()
                    ->active()
                    ->where('collection_id', $collection->id)
                    ->when(
                        $targetParentFolderId === null,
                        fn ($q) => $q->whereNull('parent_folder_id'),
                        fn ($q) => $q->where('parent_folder_id', $targetParentFolderId),
                    )
                    ->where('normalized_name', $locked->normalized_name)
                    ->whereKeyNot($locked->id)
                    ->exists();

                if ($conflict) {
                    throw ValidationException::withMessages([
                        'parent_folder_id' => 'An active folder with the same name already exists in the destination.',
                    ]);
                }

                $locked->update([
                    'parent_folder_id' => $targetParentFolderId,
                    'depth' => $newDepth,
                    'version_lock' => (int) $locked->version_lock + 1,
                    'updated_by_user_id' => $actor['user_id'],
                ]);

                // Update descendants top-down (BFS order ensures parent depth is always updated before child).
                foreach ($descendants as $descendant) {
                    $descendant->update([
                        'depth' => $depthsById[(int) $descendant->id],
                        'version_lock' => (int) $descendant->version_lock + 1,
                        'updated_by_user_id' => $actor['user_id'],
                    ]);
                }

                $this->audit->record(
                    $actor['user'],
                    'dms.folder.moved',
                    "Moved folder '{$locked->name}' within collection '{$collection->name}'.",
                    'allowed',
                    'dms_folder',
                    $locked->id,
                );

                return $locked->fresh();
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'parent_folder_id' => 'An active folder with the same name already exists in the destination.',
            ]);
        }
    }

    public function archiveFolder(User $claimed, DmsFolder $folder, ?string $reason = null): DmsFolder
    {
        return DB::transaction(function () use ($claimed, $folder, $reason): DmsFolder {
            $locked = DmsFolder::query()->lockForUpdate()->findOrFail($folder->getKey());
            $collection = DmsCollection::query()->lockForUpdate()->findOrFail($locked->collection_id);
            $actor = $this->access->authorizeManageCollection($claimed, $collection, lock: true);

            if ($locked->archived_at !== null) {
                throw ValidationException::withMessages([
                    'folder' => 'This folder is already archived.',
                ]);
            }

            $locked->update([
                'archived_at' => now(),
                'archived_by_user_id' => $actor['user_id'],
                'archive_reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
                'updated_by_user_id' => $actor['user_id'],
            ]);

            $this->audit->record(
                $actor['user'],
                'dms.folder.archived',
                "Archived folder '{$locked->name}' in collection '{$collection->name}'.",
                'allowed',
                'dms_folder',
                $locked->id,
            );

            return $locked->fresh();
        });
    }

    public function restoreFolder(User $claimed, DmsFolder $folder): DmsFolder
    {
        try {
            return DB::transaction(function () use ($claimed, $folder): DmsFolder {
                $locked = DmsFolder::query()->lockForUpdate()->findOrFail($folder->getKey());
                $collection = DmsCollection::query()->lockForUpdate()->findOrFail($locked->collection_id);
                $actor = $this->access->authorizeManageCollection($claimed, $collection, lock: true);

                if ($locked->archived_at === null) {
                    throw ValidationException::withMessages([
                        'folder' => 'This folder is already active.',
                    ]);
                }

                if ($collection->archived_at !== null) {
                    throw ValidationException::withMessages([
                        'folder' => 'Restore the parent collection before restoring this folder.',
                    ]);
                }

                if ($locked->parent_folder_id !== null) {
                    $parent = DmsFolder::query()->lockForUpdate()->find($locked->parent_folder_id);
                    if ($parent !== null && $parent->archived_at !== null) {
                        throw ValidationException::withMessages([
                            'folder' => 'Restore the parent folder before restoring this subfolder.',
                        ]);
                    }
                }

                $conflict = DmsFolder::query()
                    ->active()
                    ->where('collection_id', $locked->collection_id)
                    ->when(
                        $locked->parent_folder_id === null,
                        fn ($q) => $q->whereNull('parent_folder_id'),
                        fn ($q) => $q->where('parent_folder_id', $locked->parent_folder_id),
                    )
                    ->where('normalized_name', $locked->normalized_name)
                    ->whereKeyNot($locked->id)
                    ->lockForUpdate()
                    ->exists();

                if ($conflict) {
                    throw ValidationException::withMessages([
                        'folder' => 'Another active folder with the same name exists in this location.',
                    ]);
                }

                $locked->update([
                    'archived_at' => null,
                    'restored_at' => now(),
                    'restored_by_user_id' => $actor['user_id'],
                    'updated_by_user_id' => $actor['user_id'],
                ]);

                $this->audit->record(
                    $actor['user'],
                    'dms.folder.restored',
                    "Restored folder '{$locked->name}' in collection '{$collection->name}'.",
                    'allowed',
                    'dms_folder',
                    $locked->id,
                );

                return $locked->fresh();
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'folder' => 'Another active folder with the same name exists in this location.',
            ]);
        }
    }

    /**
     * Create a new institutional managed document along with its immutable version 1.
     *
     * @param  array{
     *     title:string,
     *     description?:?string,
     *     folder_id?:?int,
     *     document_type_code?:?string,
     *     functional_classification_code?:?string,
     *     confidentiality?:string,
     *     external_reference?:?string,
     *     thematic_tags?:array<int,string>,
     *     change_summary?:?string
     * }  $data
     */
    public function createDocument(
        User $claimed,
        DmsCollection $collection,
        UploadedFile $file,
        array $data,
    ): DmsDocument {
        $actor = $this->access->authorizeManageCollection($claimed, $collection);
        if ($collection->archived_at !== null) {
            throw ValidationException::withMessages([
                'collection' => 'Cannot upload documents into an archived collection.',
            ]);
        }

        $descriptor = $this->storage->inspectUpload($file, 'file');
        $staged = $this->storage->stageUpload($actor['user'], $file, $descriptor, null, 1);

        try {
            return DB::transaction(function () use ($claimed, $collection, $data, $descriptor, $staged): DmsDocument {
                $this->storage->assertStagedReadyForCommit(
                    $staged['operation_id'],
                    $staged['checksum_sha256'],
                    $staged['size_bytes'],
                );

                $lockedCollection = DmsCollection::query()->lockForUpdate()->findOrFail($collection->getKey());
                $actor = $this->access->authorizeManageCollection($claimed, $lockedCollection, lock: true);

                if ($lockedCollection->archived_at !== null) {
                    throw ValidationException::withMessages([
                        'collection' => 'Cannot upload documents into an archived collection.',
                    ]);
                }

                $folderId = isset($data['folder_id']) && $data['folder_id'] !== null ? (int) $data['folder_id'] : null;
                if ($folderId !== null) {
                    $folder = DmsFolder::query()->lockForUpdate()->find($folderId);
                    if (! $folder instanceof DmsFolder || (int) $folder->collection_id !== (int) $lockedCollection->id) {
                        throw ValidationException::withMessages([
                            'folder_id' => 'Selected folder does not belong to this institutional collection.',
                        ]);
                    }
                    if ($folder->archived_at !== null) {
                        throw ValidationException::withMessages([
                            'folder_id' => 'Cannot place a new document inside an archived folder.',
                        ]);
                    }
                }

                $document = DmsDocument::query()->create([
                    'collection_id' => $lockedCollection->id,
                    'folder_id' => $folderId,
                    'owner_department_id' => $lockedCollection->department_id,
                    'title' => trim($data['title']),
                    'description' => isset($data['description']) && trim($data['description']) !== '' ? trim($data['description']) : null,
                    'document_type_code' => $this->normalizeCode($data['document_type_code'] ?? null),
                    'functional_classification_code' => $this->normalizeCode($data['functional_classification_code'] ?? null),
                    'confidentiality' => $data['confidentiality'] ?? $lockedCollection->default_confidentiality,
                    'external_reference' => isset($data['external_reference']) && trim($data['external_reference']) !== '' ? trim($data['external_reference']) : null,
                    'thematic_tags' => $this->normalizeTags($data['thematic_tags'] ?? []),
                    'current_version_number' => 0,
                    'created_by_user_id' => $actor['user_id'],
                    'updated_by_user_id' => $actor['user_id'],
                ]);

                $version = DmsDocumentVersion::query()->create([
                    'dms_document_id' => $document->id,
                    'version_number' => 1,
                    'original_name' => $descriptor['original_name'],
                    'mime_type' => $descriptor['mime'],
                    'extension' => $descriptor['extension'],
                    'size_bytes' => $staged['size_bytes'],
                    'storage_disk' => $staged['storage_disk'],
                    'storage_path' => $staged['storage_path'],
                    'checksum_sha256' => $staged['checksum_sha256'],
                    'change_summary' => isset($data['change_summary']) && trim($data['change_summary']) !== '' ? trim($data['change_summary']) : 'Initial institutional upload',
                    'uploaded_by_user_id' => $actor['user_id'],
                    'created_at' => now(),
                ]);

                $document->update([
                    'current_version_number' => 1,
                    'current_version_id' => $version->id,
                ]);

                $this->storage->markCommitted($staged['operation_id'], $document->id, 1);

                $this->audit->record(
                    $actor['user'],
                    'dms.document.created',
                    "Created managed document '{$document->title}' (v1, sha256:".substr($version->checksum_sha256, 0, 12).').',
                    'allowed',
                    'dms_document',
                    $document->id,
                );

                return $document->fresh(['currentVersion', 'versions']);
            });
        } catch (Throwable $exception) {
            $this->storage->rollbackStagedOperation($staged['operation_id'], $exception->getMessage(), $actor['user']);

            throw $exception;
        } finally {
            $this->storage->releaseStageLock($staged['operation_id']);
        }
    }

    /**
     * Append a new immutable version to an existing active managed document.
     * Existing versions and stored bytes are never overwritten or deleted.
     */
    public function addVersion(
        User $claimed,
        DmsDocument $document,
        UploadedFile $file,
        ?string $changeSummary = null,
    ): DmsDocumentVersion {
        $document->loadMissing('collection');
        $actor = $this->access->authorizeManageCollection($claimed, $document->collection);

        if ($document->archived_at !== null || $document->collection->archived_at !== null) {
            throw ValidationException::withMessages([
                'file' => 'Cannot upload a new version to an archived document or collection.',
            ]);
        }

        $descriptor = $this->storage->inspectUpload($file, 'file');
        $staged = $this->storage->stageUpload($actor['user'], $file, $descriptor, (int) $document->id, null);

        try {
            return DB::transaction(function () use ($claimed, $document, $descriptor, $staged, $changeSummary): DmsDocumentVersion {
                $this->storage->assertStagedReadyForCommit(
                    $staged['operation_id'],
                    $staged['checksum_sha256'],
                    $staged['size_bytes'],
                );

                $lockedDoc = DmsDocument::query()->lockForUpdate()->findOrFail($document->getKey());
                $lockedCollection = DmsCollection::query()->lockForUpdate()->findOrFail($lockedDoc->collection_id);
                $actor = $this->access->authorizeManageCollection($claimed, $lockedCollection, lock: true);

                if ($lockedDoc->archived_at !== null || $lockedCollection->archived_at !== null) {
                    throw ValidationException::withMessages([
                        'file' => 'Cannot upload a new version to an archived document or collection.',
                    ]);
                }

                $nextVersion = (int) $lockedDoc->current_version_number + 1;

                $version = DmsDocumentVersion::query()->create([
                    'dms_document_id' => $lockedDoc->id,
                    'version_number' => $nextVersion,
                    'original_name' => $descriptor['original_name'],
                    'mime_type' => $descriptor['mime'],
                    'extension' => $descriptor['extension'],
                    'size_bytes' => $staged['size_bytes'],
                    'storage_disk' => $staged['storage_disk'],
                    'storage_path' => $staged['storage_path'],
                    'checksum_sha256' => $staged['checksum_sha256'],
                    'change_summary' => $changeSummary !== null && trim($changeSummary) !== '' ? trim($changeSummary) : null,
                    'uploaded_by_user_id' => $actor['user_id'],
                    'created_at' => now(),
                ]);

                $lockedDoc->update([
                    'current_version_number' => $nextVersion,
                    'current_version_id' => $version->id,
                    'updated_by_user_id' => $actor['user_id'],
                ]);

                $this->storage->markCommitted($staged['operation_id'], $lockedDoc->id, $nextVersion);

                $this->audit->record(
                    $actor['user'],
                    'dms.document.version_uploaded',
                    "Uploaded immutable version v{$nextVersion} for managed document '{$lockedDoc->title}' (sha256:".substr($version->checksum_sha256, 0, 12).').',
                    'allowed',
                    'dms_document',
                    $lockedDoc->id,
                );

                return $version;
            });
        } catch (Throwable $exception) {
            $this->storage->rollbackStagedOperation($staged['operation_id'], $exception->getMessage(), $actor['user']);

            throw $exception;
        } finally {
            $this->storage->releaseStageLock($staged['operation_id']);
        }
    }

    /**
     * Update descriptive/classification metadata without altering collection ownership or stored version bytes.
     *
     * @param  array{
     *     title:string,
     *     description?:?string,
     *     document_type_code?:?string,
     *     functional_classification_code?:?string,
     *     confidentiality?:string,
     *     external_reference?:?string,
     *     thematic_tags?:array<int,string>
     * }  $data
     */
    public function updateDocumentMetadata(User $claimed, DmsDocument $document, array $data): DmsDocument
    {
        return DB::transaction(function () use ($claimed, $document, $data): DmsDocument {
            $lockedDoc = DmsDocument::query()->lockForUpdate()->findOrFail($document->getKey());
            $collection = DmsCollection::query()->lockForUpdate()->findOrFail($lockedDoc->collection_id);
            $actor = $this->access->authorizeManageCollection($claimed, $collection, lock: true);

            if ($lockedDoc->archived_at !== null || $collection->archived_at !== null) {
                throw ValidationException::withMessages([
                    'title' => 'Archived documents must be restored before editing metadata.',
                ]);
            }

            $lockedDoc->update([
                'title' => trim($data['title']),
                'description' => isset($data['description']) && trim($data['description']) !== '' ? trim($data['description']) : null,
                'document_type_code' => $this->normalizeCode($data['document_type_code'] ?? null),
                'functional_classification_code' => $this->normalizeCode($data['functional_classification_code'] ?? null),
                'confidentiality' => $data['confidentiality'] ?? $lockedDoc->confidentiality,
                'external_reference' => isset($data['external_reference']) && trim($data['external_reference']) !== '' ? trim($data['external_reference']) : null,
                'thematic_tags' => $this->normalizeTags($data['thematic_tags'] ?? []),
                'updated_by_user_id' => $actor['user_id'],
            ]);

            $this->audit->record(
                $actor['user'],
                'dms.document.updated',
                "Updated metadata for managed document '{$lockedDoc->title}'.",
                'allowed',
                'dms_document',
                $lockedDoc->id,
            );

            return $lockedDoc->fresh();
        });
    }

    /**
     * Move a document logically between folders inside the SAME collection.
     * Never relocates physical bytes and never changes collection or access authority.
     */
    public function moveDocument(User $claimed, DmsDocument $document, ?int $targetFolderId): DmsDocument
    {
        return DB::transaction(function () use ($claimed, $document, $targetFolderId): DmsDocument {
            $lockedDoc = DmsDocument::query()->lockForUpdate()->findOrFail($document->getKey());
            $collection = DmsCollection::query()->lockForUpdate()->findOrFail($lockedDoc->collection_id);
            $actor = $this->access->authorizeManageCollection($claimed, $collection, lock: true);

            if ($lockedDoc->archived_at !== null || $collection->archived_at !== null) {
                throw ValidationException::withMessages([
                    'folder_id' => 'Archived documents cannot be moved until restored.',
                ]);
            }

            if ($targetFolderId !== null) {
                $targetFolder = DmsFolder::query()->lockForUpdate()->find($targetFolderId);
                if (! $targetFolder instanceof DmsFolder || (int) $targetFolder->collection_id !== (int) $lockedDoc->collection_id) {
                    throw ValidationException::withMessages([
                        'folder_id' => 'Target folder must belong to the same institutional collection.',
                    ]);
                }
                if ($targetFolder->archived_at !== null) {
                    throw ValidationException::withMessages([
                        'folder_id' => 'Cannot move a document into an archived folder.',
                    ]);
                }
            }

            $lockedDoc->update([
                'folder_id' => $targetFolderId,
                'updated_by_user_id' => $actor['user_id'],
            ]);

            $this->audit->record(
                $actor['user'],
                'dms.document.moved',
                "Moved managed document '{$lockedDoc->title}' logically within collection '{$collection->name}'.",
                'allowed',
                'dms_document',
                $lockedDoc->id,
            );

            return $lockedDoc->fresh();
        });
    }

    public function archiveDocument(User $claimed, DmsDocument $document, ?string $reason = null): DmsDocument
    {
        return DB::transaction(function () use ($claimed, $document, $reason): DmsDocument {
            $lockedDoc = DmsDocument::query()->lockForUpdate()->findOrFail($document->getKey());
            $collection = DmsCollection::query()->lockForUpdate()->findOrFail($lockedDoc->collection_id);
            $actor = $this->access->authorizeManageCollection($claimed, $collection, lock: true);

            if ($lockedDoc->archived_at !== null) {
                throw ValidationException::withMessages([
                    'document' => 'This managed document is already archived.',
                ]);
            }

            $lockedDoc->update([
                'archived_at' => now(),
                'archived_by_user_id' => $actor['user_id'],
                'archive_reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
                'updated_by_user_id' => $actor['user_id'],
            ]);

            $this->audit->record(
                $actor['user'],
                'dms.document.archived',
                "Archived managed document '{$lockedDoc->title}'.",
                'allowed',
                'dms_document',
                $lockedDoc->id,
            );

            return $lockedDoc->fresh();
        });
    }

    public function restoreDocument(User $claimed, DmsDocument $document): DmsDocument
    {
        return DB::transaction(function () use ($claimed, $document): DmsDocument {
            $lockedDoc = DmsDocument::query()->lockForUpdate()->findOrFail($document->getKey());
            $collection = DmsCollection::query()->lockForUpdate()->findOrFail($lockedDoc->collection_id);
            $actor = $this->access->authorizeManageCollection($claimed, $collection, lock: true);

            if ($lockedDoc->archived_at === null) {
                throw ValidationException::withMessages([
                    'document' => 'This managed document is already active.',
                ]);
            }

            if ($collection->archived_at !== null) {
                throw ValidationException::withMessages([
                    'document' => 'Restore the owning collection before restoring this document.',
                ]);
            }

            if ($lockedDoc->folder_id !== null) {
                $folder = DmsFolder::query()->lockForUpdate()->find($lockedDoc->folder_id);
                if ($folder !== null && $folder->archived_at !== null) {
                    throw ValidationException::withMessages([
                        'document' => 'Restore the parent folder before restoring this document.',
                    ]);
                }
            }

            $lockedDoc->update([
                'archived_at' => null,
                'restored_at' => now(),
                'restored_by_user_id' => $actor['user_id'],
                'updated_by_user_id' => $actor['user_id'],
            ]);

            $this->audit->record(
                $actor['user'],
                'dms.document.restored',
                "Restored managed document '{$lockedDoc->title}'.",
                'allowed',
                'dms_document',
                $lockedDoc->id,
            );

            return $lockedDoc->fresh();
        });
    }

    /**
     * @param  array{scope_type:string,user_id:int,collection_id?:?int,authorization_reference?:?string,notes?:?string}  $data
     */
    public function grantCustodian(User $claimed, array $data): DmsCustodian
    {
        try {
            return DB::transaction(function () use ($claimed, $data): DmsCustodian {
                $grant = $this->access->authorizeGrantCustodian(
                    $claimed,
                    $data['scope_type'],
                    (int) $data['user_id'],
                    isset($data['collection_id']) && $data['collection_id'] !== null ? (int) $data['collection_id'] : null,
                    $data['authorization_reference'] ?? null,
                );

                $exists = DmsCustodian::query()
                    ->active()
                    ->where('user_id', $grant['target']['user_id'])
                    ->where('scope_type', $data['scope_type'])
                    ->when(
                        $grant['department_id'] === null,
                        fn ($q) => $q->whereNull('department_id'),
                        fn ($q) => $q->where('department_id', $grant['department_id']),
                    )
                    ->when(
                        $grant['collection_id'] === null,
                        fn ($q) => $q->whereNull('collection_id'),
                        fn ($q) => $q->where('collection_id', $grant['collection_id']),
                    )
                    ->lockForUpdate()
                    ->exists();

                if ($exists) {
                    throw ValidationException::withMessages([
                        'user_id' => 'Selected employee already holds this active custodian designation.',
                    ]);
                }

                $custodian = DmsCustodian::query()->create([
                    'user_id' => $grant['target']['user_id'],
                    'scope_type' => $data['scope_type'],
                    'department_id' => $grant['department_id'],
                    'collection_id' => $grant['collection_id'],
                    'granted_by_user_id' => $grant['actor_user_id'],
                    'granted_at' => now(),
                    'authorization_reference' => $grant['authorization_reference'],
                    'notes' => isset($data['notes']) && trim($data['notes']) !== '' ? trim($data['notes']) : null,
                ]);

                $this->audit->record(
                    $grant['actor'],
                    'dms.custodian.granted',
                    "Granted {$custodian->scope_type} institutional DMS custodian designation to user #{$custodian->user_id}.",
                    'allowed',
                    'dms_custodian',
                    $custodian->id,
                );

                return $custodian;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'user_id' => 'Selected employee already holds this active custodian designation.',
            ]);
        }
    }

    public function revokeCustodian(User $claimed, DmsCustodian $custodian, ?string $reason = null): DmsCustodian
    {
        return DB::transaction(function () use ($claimed, $custodian, $reason): DmsCustodian {
            $locked = DmsCustodian::query()->lockForUpdate()->findOrFail($custodian->getKey());
            $auth = $this->access->authorizeRevokeCustodian($claimed, $locked);

            $locked->update([
                'revoked_at' => now(),
                'revoked_by_user_id' => $auth['actor_user_id'],
                'revocation_reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : 'manual_revocation',
            ]);

            $this->audit->record(
                $auth['actor'],
                'dms.custodian.revoked',
                "Revoked {$locked->scope_type} institutional DMS custodian designation from user #{$locked->user_id}.",
                'allowed',
                'dms_custodian',
                $locked->id,
            );

            return $locked->fresh();
        });
    }

    private function normalizeCode(?string $code): ?string
    {
        if ($code === null) {
            return null;
        }

        $trimmed = Str::upper(trim($code));

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param  array<int, string>  $tags
     * @return array<int, string>
     */
    private function normalizeTags(array $tags): array
    {
        $clean = [];
        foreach ($tags as $tag) {
            if (! is_string($tag)) {
                continue;
            }
            $value = Str::limit(trim($tag), 48, '');
            if ($value !== '' && ! in_array($value, $clean, true)) {
                $clean[] = $value;
            }
            if (count($clean) >= 10) {
                break;
            }
        }

        return $clean;
    }
}
