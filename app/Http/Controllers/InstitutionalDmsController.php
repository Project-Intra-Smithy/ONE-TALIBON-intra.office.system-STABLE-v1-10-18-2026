<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\DmsCollection;
use App\Models\DmsCustodian;
use App\Models\DmsDocument;
use App\Models\DmsDocumentVersion;
use App\Models\DmsFolder;
use App\Services\AuditLogger;
use App\Services\InstitutionalDms\InstitutionalDmsAccess;
use App\Services\InstitutionalDms\InstitutionalDmsService;
use App\Services\InstitutionalDms\InstitutionalDmsStorageService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

final class InstitutionalDmsController extends Controller
{
    public function __construct(
        private readonly InstitutionalDmsService $dms,
        private readonly InstitutionalDmsAccess $access,
        private readonly InstitutionalDmsStorageService $storage,
        private readonly AuditLogger $audit,
    ) {}

    public function storeCollection(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'scope_type' => ['required', Rule::in([DmsCollection::SCOPE_DEPARTMENT, DmsCollection::SCOPE_MUNICIPAL])],
            'name' => ['required', 'string', 'min:2', 'max:160'],
            'description' => ['nullable', 'string', 'max:500'],
            'default_confidentiality' => ['nullable', Rule::in((array) config('institutional_dms.confidentialities', []))],
        ]);

        $collection = $this->dms->createCollection($request->user(), $data);

        return redirect()->route('document-center.index', [
            'mode' => 'managed',
            'collection' => $collection->public_id,
        ])->with('success', 'Institutional collection created.');
    }

    public function archiveCollection(Request $request, string $collection): RedirectResponse
    {
        $model = $this->findCollectionOrFail($collection);
        $data = $request->validate([
            'archive_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $this->dms->archiveCollection($request->user(), $model, $data['archive_reason'] ?? null);

        return redirect()->route('document-center.index', [
            'mode' => 'managed',
            'include_archived' => '1',
        ])->with('success', 'Institutional collection archived.');
    }

    public function restoreCollection(Request $request, string $collection): RedirectResponse
    {
        $model = $this->findCollectionOrFail($collection);
        $restored = $this->dms->restoreCollection($request->user(), $model);

        return redirect()->route('document-center.index', [
            'mode' => 'managed',
            'collection' => $restored->public_id,
        ])->with('success', 'Institutional collection restored.');
    }

    public function storeWorkspaceFolder(Request $request, string $scope): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:160'],
            'parent_folder_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $collection = $this->dms->ensureDefaultCollection($request->user(), $scope);
        $folder = $this->dms->createFolder($request->user(), $collection, $data);

        return redirect()->route('document-center.index', [
            'mode' => 'managed',
            'managed_scope' => $scope,
            'collection' => $collection->public_id,
            'folder' => $folder->public_id,
        ])->with('success', 'Folder created.');
    }

    public function storeFolder(Request $request, string $collection): RedirectResponse
    {
        $model = $this->findCollectionOrFail($collection);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:160'],
            'parent_folder_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $folder = $this->dms->createFolder($request->user(), $model, $data);

        return redirect()->route('document-center.index', [
            'mode' => 'managed',
            'collection' => $model->public_id,
            'folder' => $folder->public_id,
        ])->with('success', 'Folder created.');
    }

    public function renameFolder(Request $request, string $folder): RedirectResponse
    {
        $model = $this->findFolderOrFail($folder);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:160'],
        ]);

        $updated = $this->dms->renameFolder($request->user(), $model, (string) $data['name']);
        $updated->loadMissing('collection');

        return redirect()->route('document-center.index', [
            'mode' => 'managed',
            'collection' => $updated->collection->public_id,
            'folder' => $updated->public_id,
        ])->with('success', 'Folder renamed.');
    }

    public function moveFolder(Request $request, string $folder): RedirectResponse
    {
        $model = $this->findFolderOrFail($folder);
        $data = $request->validate([
            'parent_folder_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $targetParentId = isset($data['parent_folder_id']) && $data['parent_folder_id'] !== null
            ? (int) $data['parent_folder_id']
            : null;

        $moved = $this->dms->moveFolder($request->user(), $model, $targetParentId);
        $moved->loadMissing('collection');

        return redirect()->route('document-center.index', [
            'mode' => 'managed',
            'collection' => $moved->collection->public_id,
            'folder' => $moved->public_id,
        ])->with('success', 'Folder moved.');
    }

    public function archiveFolder(Request $request, string $folder): RedirectResponse
    {
        $model = $this->findFolderOrFail($folder);
        $data = $request->validate([
            'archive_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $archived = $this->dms->archiveFolder($request->user(), $model, $data['archive_reason'] ?? null);
        $archived->loadMissing('collection');

        return redirect()->route('document-center.index', [
            'mode' => 'managed',
            'collection' => $archived->collection->public_id,
            'include_archived' => '1',
        ])->with('success', 'Folder archived.');
    }

    public function restoreFolder(Request $request, string $folder): RedirectResponse
    {
        $model = $this->findFolderOrFail($folder);
        $restored = $this->dms->restoreFolder($request->user(), $model);
        $restored->loadMissing('collection');

        return redirect()->route('document-center.index', [
            'mode' => 'managed',
            'collection' => $restored->collection->public_id,
            'folder' => $restored->public_id,
        ])->with('success', 'Folder restored.');
    }

    public function storeWorkspaceDocument(Request $request, string $scope): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'folder_id' => ['nullable', 'integer', 'min:1'],
            'document_type_code' => ['nullable', Rule::in(array_keys((array) config('institutional_dms.document_types', [])))],
            'functional_classification_code' => ['nullable', Rule::in(array_keys((array) config('institutional_dms.functional_classifications', [])))],
            'confidentiality' => ['nullable', Rule::in((array) config('institutional_dms.confidentialities', []))],
            'external_reference' => ['nullable', 'string', 'max:120'],
            'thematic_tags' => ['nullable', 'array', 'max:10'],
            'thematic_tags.*' => ['string', 'max:48'],
            'change_summary' => ['nullable', 'string', 'max:500'],
            'file' => ['required', 'file'],
        ]);

        $collection = $this->dms->ensureDefaultCollection($request->user(), $scope);
        $document = $this->dms->createDocument($request->user(), $collection, $request->file('file'), $data);
        $document->loadMissing('folder');

        return redirect()->route('document-center.index', array_filter([
            'mode' => 'managed',
            'managed_scope' => $scope,
            'collection' => $collection->public_id,
            'folder' => $document->folder?->public_id,
            'managed_document' => $document->public_id,
        ]))->with('success', 'Document uploaded.');
    }

    public function storeDocument(Request $request, string $collection): RedirectResponse
    {
        $model = $this->findCollectionOrFail($collection);
        $data = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'folder_id' => ['nullable', 'integer', 'min:1'],
            'document_type_code' => ['nullable', Rule::in(array_keys((array) config('institutional_dms.document_types', [])))],
            'functional_classification_code' => ['nullable', Rule::in(array_keys((array) config('institutional_dms.functional_classifications', [])))],
            'confidentiality' => ['nullable', Rule::in((array) config('institutional_dms.confidentialities', []))],
            'external_reference' => ['nullable', 'string', 'max:120'],
            'thematic_tags' => ['nullable', 'array', 'max:10'],
            'thematic_tags.*' => ['string', 'max:48'],
            'change_summary' => ['nullable', 'string', 'max:500'],
            'file' => ['required', 'file'],
        ]);

        $document = $this->dms->createDocument($request->user(), $model, $request->file('file'), $data);
        $document->loadMissing('folder');

        return redirect()->route('document-center.index', array_filter([
            'mode' => 'managed',
            'collection' => $model->public_id,
            'folder' => $document->folder?->public_id,
            'managed_document' => $document->public_id,
        ]))->with('success', 'Managed document uploaded (v1).');
    }

    public function updateDocument(Request $request, string $document): RedirectResponse
    {
        $model = $this->findDocumentOrFail($document);
        $data = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'document_type_code' => ['nullable', Rule::in(array_keys((array) config('institutional_dms.document_types', [])))],
            'functional_classification_code' => ['nullable', Rule::in(array_keys((array) config('institutional_dms.functional_classifications', [])))],
            'confidentiality' => ['nullable', Rule::in((array) config('institutional_dms.confidentialities', []))],
            'external_reference' => ['nullable', 'string', 'max:120'],
            'thematic_tags' => ['nullable', 'array', 'max:10'],
            'thematic_tags.*' => ['string', 'max:48'],
        ]);

        $updated = $this->dms->updateDocumentMetadata($request->user(), $model, $data);
        $updated->loadMissing(['collection', 'folder']);

        return redirect()->route('document-center.index', array_filter([
            'mode' => 'managed',
            'collection' => $updated->collection->public_id,
            'folder' => $updated->folder?->public_id,
            'managed_document' => $updated->public_id,
        ]))->with('success', 'Document metadata updated.');
    }

    public function moveDocument(Request $request, string $document): RedirectResponse
    {
        $model = $this->findDocumentOrFail($document);
        $data = $request->validate([
            'folder_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $targetFolderId = isset($data['folder_id']) && $data['folder_id'] !== null
            ? (int) $data['folder_id']
            : null;

        $moved = $this->dms->moveDocument($request->user(), $model, $targetFolderId);
        $moved->loadMissing(['collection', 'folder']);

        return redirect()->route('document-center.index', array_filter([
            'mode' => 'managed',
            'collection' => $moved->collection->public_id,
            'folder' => $moved->folder?->public_id,
            'managed_document' => $moved->public_id,
        ]))->with('success', 'Document moved.');
    }

    public function storeVersion(Request $request, string $document): RedirectResponse
    {
        $model = $this->findDocumentOrFail($document);
        $data = $request->validate([
            'change_summary' => ['nullable', 'string', 'max:500'],
            'file' => ['required', 'file'],
        ]);

        $version = $this->dms->addVersion($request->user(), $model, $request->file('file'), $data['change_summary'] ?? null);
        $model->loadMissing(['collection', 'folder']);

        return redirect()->route('document-center.index', array_filter([
            'mode' => 'managed',
            'collection' => $model->collection->public_id,
            'folder' => $model->folder?->public_id,
            'managed_document' => $model->public_id,
        ]))->with('success', "Uploaded immutable version v{$version->version_number}.");
    }

    public function archiveDocument(Request $request, string $document): RedirectResponse
    {
        $model = $this->findDocumentOrFail($document);
        $data = $request->validate([
            'archive_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $archived = $this->dms->archiveDocument($request->user(), $model, $data['archive_reason'] ?? null);
        $archived->loadMissing(['collection', 'folder']);

        return redirect()->route('document-center.index', array_filter([
            'mode' => 'managed',
            'collection' => $archived->collection->public_id,
            'folder' => $archived->folder?->public_id,
            'include_archived' => '1',
        ]))->with('success', 'Managed document archived.');
    }

    public function restoreDocument(Request $request, string $document): RedirectResponse
    {
        $model = $this->findDocumentOrFail($document);
        $restored = $this->dms->restoreDocument($request->user(), $model);
        $restored->loadMissing(['collection', 'folder']);

        return redirect()->route('document-center.index', array_filter([
            'mode' => 'managed',
            'collection' => $restored->collection->public_id,
            'folder' => $restored->folder?->public_id,
            'managed_document' => $restored->public_id,
        ]))->with('success', 'Managed document restored.');
    }

    public function downloadVersion(Request $request, string $version): Response
    {
        $actor = $request->user();
        $record = Str::isUuid($version)
            ? DmsDocumentVersion::query()->where('public_id', $version)->first()
            : null;

        if (! $record instanceof DmsDocumentVersion || ! $this->access->canDownloadVersion($actor, $record)) {
            $this->audit->record(
                $actor,
                'dms.document.download',
                'Denied institutional managed document version download.',
                'denied',
                'dms_document_version',
                $record?->id,
            );
            abort(404);
        }

        $response = $this->storage->verifiedDownloadResponse($record);

        $this->audit->record(
            $actor,
            'dms.document.download',
            "Downloaded institutional managed document version v{$record->version_number}.",
            'allowed',
            'dms_document',
            $record->dms_document_id,
        );

        return $response;
    }

    public function previewVersion(Request $request, string $version): Response
    {
        $actor = $request->user();
        $record = Str::isUuid($version)
            ? DmsDocumentVersion::query()->where('public_id', $version)->first()
            : null;

        if (! $record instanceof DmsDocumentVersion
            || ! InstitutionalDmsStorageService::isPreviewableMime($record->mime_type)
            || ! $this->access->canDownloadVersion($actor, $record)) {
            $this->audit->record(
                $actor,
                'dms.document.preview',
                'Denied institutional managed document version preview.',
                'denied',
                'dms_document_version',
                $record?->id,
            );
            abort(404);
        }

        $response = $this->storage->verifiedPreviewResponse($record);

        $this->audit->record(
            $actor,
            'dms.document.preview',
            "Previewed institutional managed document version v{$record->version_number}.",
            'allowed',
            'dms_document',
            $record->dms_document_id,
        );

        return $response;
    }

    public function storeCustodian(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'scope_type' => ['required', Rule::in([DmsCustodian::SCOPE_DEPARTMENT, DmsCustodian::SCOPE_MUNICIPAL])],
            'user_id' => ['required', 'integer', 'min:1'],
            'collection_id' => ['nullable', 'integer', 'min:1'],
            'authorization_reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $this->dms->grantCustodian($request->user(), $data);

        return redirect()->route('document-center.index', [
            'mode' => 'managed',
        ])->with('success', 'Institutional DMS custodian designated.');
    }

    public function revokeCustodian(Request $request, DmsCustodian $custodian): RedirectResponse
    {
        $data = $request->validate([
            'revocation_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $this->dms->revokeCustodian($request->user(), $custodian, $data['revocation_reason'] ?? null);

        return redirect()->route('document-center.index', [
            'mode' => 'managed',
        ])->with('success', 'Institutional DMS custodian revoked.');
    }

    private function findCollectionOrFail(string $publicId): DmsCollection
    {
        if (! Str::isUuid($publicId)) {
            abort(404);
        }

        return DmsCollection::query()->where('public_id', $publicId)->firstOrFail();
    }

    private function findFolderOrFail(string $publicId): DmsFolder
    {
        if (! Str::isUuid($publicId)) {
            abort(404);
        }

        return DmsFolder::query()->where('public_id', $publicId)->firstOrFail();
    }

    private function findDocumentOrFail(string $publicId): DmsDocument
    {
        if (! Str::isUuid($publicId)) {
            abort(404);
        }

        return DmsDocument::query()->where('public_id', $publicId)->firstOrFail();
    }
}
