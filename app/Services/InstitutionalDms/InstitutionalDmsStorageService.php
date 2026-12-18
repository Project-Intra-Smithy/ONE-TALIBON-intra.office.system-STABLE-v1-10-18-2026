<?php

declare(strict_types=1);

namespace App\Services\InstitutionalDms;

use App\Models\DmsDocumentVersion;
use App\Models\DmsStorageOperation;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Isolated private storage service for standalone institutional DMS versions.
 *
 * Uses the dedicated 'institutional_documents' private disk (separate from
 * protected Core Portal 'documents' and 'plan_custody' disks) with:
 * - Write-ahead operation journaling in dms_storage_operations.
 * - Per-operation PostgreSQL session advisory locking across staging, commit,
 *   and rollback so concurrent reconciliation never deletes in-flight bytes.
 * - Pre-commit disk/checksum verification inside the committing DB transaction.
 * - Truthful, non-terminal cleanup failure retention (status stays 'staged'
 *   with finalized_at = null and explicit cleanup_failed reason) so failed
 *   orphan cleanup remains observable and retryable without touching committed
 *   immutable versions.
 */
final class InstitutionalDmsStorageService
{
    public const SECURITY_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'no-referrer',
    ];

    /** @var array<string, bool> */
    private static array $inProcessActiveOperations = [];

    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Deterministic signed 32-bit PostgreSQL advisory lock key pair for an operation UUID.
     *
     * @return array{0:int,1:int}
     */
    public function advisoryLockKeys(string $operationId): array
    {
        $hash = md5('dms_storage_op:'.$operationId, true);
        $parts = unpack('N2', substr($hash, 0, 8));
        $k1 = (int) $parts[1];
        $k2 = (int) $parts[2];

        return [
            $k1 >= 0x80000000 ? $k1 - 0x100000000 : $k1,
            $k2 >= 0x80000000 ? $k2 - 0x100000000 : $k2,
        ];
    }

    /**
     * Validate file type, size, magic bytes, and checksum without persisting bytes.
     *
     * @return array{extension:string,mime:string,checksum:string,size_bytes:int,original_name:string}
     */
    public function inspectUpload(UploadedFile $file, string $field = 'file'): array
    {
        if (! $file->isValid()) {
            throw ValidationException::withMessages([
                $field => 'The uploaded document file is invalid.',
            ]);
        }

        $maxBytes = max(1, (int) config('institutional_dms.max_upload_mb', 15)) * 1024 * 1024;
        $size = (int) $file->getSize();
        if ($size < 1 || $size > $maxBytes) {
            throw ValidationException::withMessages([
                $field => 'The uploaded document exceeds the configured maximum size or is empty.',
            ]);
        }

        $extension = Str::lower($file->getClientOriginalExtension());
        $allowed = config('institutional_dms.allowed_extensions', []);
        if (! is_array($allowed) || ! in_array($extension, $allowed, true)) {
            throw ValidationException::withMessages([
                $field => 'Document files must be PDF, DOCX, JPEG, PNG, or WebP.',
            ]);
        }

        $realPath = $file->getRealPath();
        if (! is_string($realPath) || $realPath === '' || ! is_file($realPath)) {
            throw ValidationException::withMessages([
                $field => 'The uploaded document cannot be inspected.',
            ]);
        }

        $contents = file_get_contents($realPath);
        if (! is_string($contents) || strlen($contents) !== $size) {
            throw ValidationException::withMessages([
                $field => 'The uploaded document contents could not be verified.',
            ]);
        }

        $detectedMime = Str::lower((string) ($file->getMimeType() ?: 'application/octet-stream'));
        $canonicalMime = match ($extension) {
            'pdf' => $this->assertPdf($contents, $detectedMime, $field),
            'docx' => $this->assertDocx($contents, $detectedMime, $field),
            'jpg', 'jpeg' => $this->assertJpeg($contents, $detectedMime, $field),
            'png' => $this->assertPng($contents, $detectedMime, $field),
            'webp' => $this->assertWebp($contents, $detectedMime, $field),
            default => throw ValidationException::withMessages([
                $field => 'Document file type is not supported.',
            ]),
        };

        $checksum = hash('sha256', $contents);

        return [
            'extension' => $extension,
            'mime' => $canonicalMime,
            'checksum' => $checksum,
            'size_bytes' => $size,
            'original_name' => $this->safeOriginalName($file),
        ];
    }

    /**
     * Acquire per-operation coordination lock, record a write-ahead staged
     * operation, and write verified bytes to private institutional storage.
     *
     * Caller MUST invoke releaseStageLock($staged['operation_id']) in a finally
     * block after committing or rolling back the operation.
     *
     * @param  array{extension:string,mime:string,checksum:string,size_bytes:int,original_name:string}  $descriptor
     * @return array{operation_id:string,storage_disk:string,storage_path:string,checksum_sha256:string,size_bytes:int}
     */
    public function stageUpload(
        User $actor,
        UploadedFile $file,
        array $descriptor,
        ?int $dmsDocumentId = null,
        ?int $targetVersionNumber = null,
    ): array {
        $disk = (string) config('institutional_dms.disk', 'institutional_documents');
        $operationId = (string) Str::uuid();
        $storagePath = now()->format('Y/m').'/'.$operationId.'.'.$descriptor['extension'];

        $this->acquireStageLock($operationId);

        try {
            $operation = DmsStorageOperation::query()->create([
                'operation_id' => $operationId,
                'dms_document_id' => $dmsDocumentId,
                'target_version_number' => $targetVersionNumber,
                'storage_disk' => $disk,
                'storage_path' => $storagePath,
                'checksum_sha256' => $descriptor['checksum'],
                'size_bytes' => $descriptor['size_bytes'],
                'status' => DmsStorageOperation::STATUS_STAGED,
                'actor_user_id' => (int) $actor->id,
                'created_at' => now(),
            ]);

            try {
                $stream = fopen((string) $file->getRealPath(), 'rb');
                if ($stream === false) {
                    throw new RuntimeException('Unable to open uploaded document stream.');
                }

                try {
                    $written = Storage::disk($disk)->put($storagePath, $stream);
                } finally {
                    fclose($stream);
                }

                if (! $written) {
                    throw new RuntimeException('Unable to write staged document bytes to private institutional storage.');
                }

                $this->assertStoredBytesMatch($disk, $storagePath, $descriptor['size_bytes'], $descriptor['checksum']);
            } catch (Throwable $exception) {
                $this->rollbackStagedOperation($operation, $exception->getMessage(), $actor);

                throw $exception;
            }
        } catch (Throwable $exception) {
            $this->releaseStageLock($operationId);

            throw $exception;
        }

        return [
            'operation_id' => $operationId,
            'storage_disk' => $disk,
            'storage_path' => $storagePath,
            'checksum_sha256' => $descriptor['checksum'],
            'size_bytes' => $descriptor['size_bytes'],
        ];
    }

    /**
     * Lock the staged operation inside the committing DB transaction and verify
     * it is still staged with matching verified bytes on private storage before
     * any immutable version row is inserted.
     */
    public function assertStagedReadyForCommit(
        string $operationId,
        string $expectedChecksum,
        int $expectedSizeBytes,
    ): DmsStorageOperation {
        $operation = DmsStorageOperation::query()->lockForUpdate()->find($operationId);
        if (! $operation instanceof DmsStorageOperation || $operation->status !== DmsStorageOperation::STATUS_STAGED) {
            throw new RuntimeException('Staged institutional storage operation is no longer eligible for commit.');
        }

        $this->assertStoredBytesMatch(
            $operation->storage_disk,
            $operation->storage_path,
            $expectedSizeBytes,
            $expectedChecksum,
        );

        return $operation;
    }

    public function markCommitted(string $operationId, int $dmsDocumentId, int $versionNumber): void
    {
        $operation = DmsStorageOperation::query()->lockForUpdate()->findOrFail($operationId);
        if ($operation->status !== DmsStorageOperation::STATUS_STAGED) {
            throw new RuntimeException('Cannot finalize non-staged institutional storage operation.');
        }

        $operation->update([
            'dms_document_id' => $dmsDocumentId,
            'target_version_number' => $versionNumber,
            'status' => DmsStorageOperation::STATUS_COMMITTED,
            'failure_reason' => null,
            'finalized_at' => now(),
        ]);
    }

    public function releaseStageLock(string $operationId): void
    {
        unset(self::$inProcessActiveOperations[$operationId]);

        if (DB::getDriverName() === 'pgsql') {
            [$k1, $k2] = $this->advisoryLockKeys($operationId);
            try {
                DB::selectOne('SELECT pg_catalog.pg_advisory_unlock(?, ?)', [$k1, $k2]);
            } catch (Throwable) {
                // Connection already closed or lock already released; safe to ignore.
            }
        }
    }

    /**
     * Roll back an uncommitted staged operation truthfully.
     *
     * - If a committed version already references the storage path, reconciles
     *   to 'committed' without ever touching committed bytes.
     * - If orphan byte deletion or storage inspection fails, preserves status as
     *   non-terminal 'staged' with finalized_at = null and explicit cleanup_failed
     *   reason so reconciliation remains observable and retryable.
     * - Transitions to terminal 'rolled_back' ONLY when disk cleanup is verified.
     *
     * @return bool True when terminal rollback/commit reconciliation completed; false when cleanup failed and remains retryable.
     */
    public function rollbackStagedOperation(
        DmsStorageOperation|string $operation,
        string $reason,
        ?User $actor = null,
    ): bool {
        $operationId = $operation instanceof DmsStorageOperation ? $operation->operation_id : $operation;

        return DB::transaction(function () use ($operationId, $reason, $actor): bool {
            $record = DmsStorageOperation::query()->lockForUpdate()->find($operationId);
            if (! $record instanceof DmsStorageOperation || $record->status !== DmsStorageOperation::STATUS_STAGED) {
                return true;
            }

            // Never remove bytes if any committed immutable version references this storage path.
            $committedVersion = DmsDocumentVersion::query()
                ->where('storage_path', $record->storage_path)
                ->first();

            if ($committedVersion !== null) {
                $record->update([
                    'dms_document_id' => $committedVersion->dms_document_id,
                    'target_version_number' => $committedVersion->version_number,
                    'status' => DmsStorageOperation::STATUS_COMMITTED,
                    'failure_reason' => null,
                    'finalized_at' => now(),
                ]);

                return true;
            }

            $cleanup = $this->verifyAndDeleteUncommittedBytes($record->storage_disk, $record->storage_path);
            $cleanReason = trim($reason) !== '' ? trim($reason) : 'staged_write_failed';

            if (! $cleanup['ok']) {
                $record->update([
                    'failure_reason' => Str::limit(
                        'cleanup_failed: '.$cleanup['state'].': '.$cleanup['error'].' | cause: '.$cleanReason,
                        500,
                        '',
                    ),
                    'finalized_at' => null,
                ]);

                $this->audit->record(
                    $actor,
                    'dms.storage.cleanup_failed',
                    "Failed to clean uncommitted staged bytes for operation {$record->operation_id} ({$cleanup['state']}); operation remains staged for retry.",
                    'failed',
                    'dms_storage_operation',
                    null,
                );

                return false;
            }

            $prefix = $cleanup['state'] === 'deleted'
                ? 'rolled_back_orphan_removed: '
                : 'rolled_back_no_orphan_bytes: ';

            $record->update([
                'status' => DmsStorageOperation::STATUS_ROLLED_BACK,
                'failure_reason' => Str::limit($prefix.$cleanReason, 500, ''),
                'finalized_at' => now(),
            ]);

            $this->audit->record(
                $actor,
                'dms.storage.rolled_back',
                "Rolled back uncommitted institutional DMS storage operation {$record->operation_id} ({$cleanup['state']}).",
                'allowed',
                'dms_storage_operation',
                null,
            );

            return true;
        });
    }

    /**
     * Recover interrupted or previously cleanup-failed 'staged' storage operations
     * with full concurrency coordination against active writes and concurrent
     * reconcilers, without ever mutating committed immutable version bytes.
     *
     * @return array{recovered:int,cleanup_failed:int,preserved_committed:int,skipped_active:int}
     */
    public function recoverStagedOperations(?User $actor = null, int $olderThanSeconds = 0): array
    {
        $cutoff = now()->subSeconds(max(0, $olderThanSeconds));

        $candidateIds = DmsStorageOperation::query()
            ->where('status', DmsStorageOperation::STATUS_STAGED)
            ->where('created_at', '<=', $cutoff)
            ->orderBy('created_at')
            ->pluck('operation_id')
            ->all();

        $recovered = 0;
        $cleanupFailed = 0;
        $preservedCommitted = 0;
        $skippedActive = 0;

        foreach ($candidateIds as $operationId) {
            if (isset(self::$inProcessActiveOperations[$operationId])) {
                $skippedActive++;

                continue;
            }

            $outcome = DB::transaction(function () use ($operationId, $actor): string {
                if (DB::getDriverName() === 'pgsql') {
                    [$k1, $k2] = $this->advisoryLockKeys($operationId);
                    $locked = (bool) DB::selectOne(
                        'SELECT pg_catalog.pg_try_advisory_xact_lock(?, ?) AS locked',
                        [$k1, $k2],
                    )->locked;

                    if (! $locked) {
                        return 'skipped_active';
                    }
                }

                $operation = DmsStorageOperation::query()
                    ->where('operation_id', $operationId)
                    ->where('status', DmsStorageOperation::STATUS_STAGED)
                    ->lock('for update skip locked')
                    ->first();

                if (! $operation instanceof DmsStorageOperation) {
                    return 'skipped_active';
                }

                $committedVersion = DmsDocumentVersion::query()
                    ->where('storage_path', $operation->storage_path)
                    ->first();

                if ($committedVersion !== null) {
                    $operation->update([
                        'dms_document_id' => $committedVersion->dms_document_id,
                        'target_version_number' => $committedVersion->version_number,
                        'status' => DmsStorageOperation::STATUS_COMMITTED,
                        'failure_reason' => null,
                        'finalized_at' => now(),
                    ]);

                    return 'preserved_committed';
                }

                $cleanup = $this->verifyAndDeleteUncommittedBytes($operation->storage_disk, $operation->storage_path);

                if (! $cleanup['ok']) {
                    $operation->update([
                        'failure_reason' => Str::limit(
                            'cleanup_failed: '.$cleanup['state'].': '.$cleanup['error'],
                            500,
                            '',
                        ),
                        'finalized_at' => null,
                    ]);

                    $this->audit->record(
                        $actor,
                        'dms.storage.cleanup_failed',
                        "Recovery failed to verify or remove uncommitted staged bytes for operation {$operation->operation_id} ({$cleanup['state']}); operation remains staged for retry.",
                        'failed',
                        'dms_storage_operation',
                        null,
                    );

                    return 'cleanup_failed';
                }

                $operation->update([
                    'status' => DmsStorageOperation::STATUS_RECOVERED,
                    'failure_reason' => $cleanup['state'] === 'deleted'
                        ? 'interrupted_staged_write_orphan_removed'
                        : 'interrupted_staged_write_no_orphan_bytes',
                    'finalized_at' => now(),
                ]);

                $this->audit->record(
                    $actor,
                    'dms.storage.recovered',
                    "Recovered interrupted institutional DMS storage operation {$operation->operation_id} ({$cleanup['state']}).",
                    'allowed',
                    'dms_storage_operation',
                    null,
                );

                return 'recovered';
            });

            match ($outcome) {
                'recovered' => $recovered++,
                'cleanup_failed' => $cleanupFailed++,
                'preserved_committed' => $preservedCommitted++,
                'skipped_active' => $skippedActive++,
                default => null,
            };
        }

        return [
            'recovered' => $recovered,
            'cleanup_failed' => $cleanupFailed,
            'preserved_committed' => $preservedCommitted,
            'skipped_active' => $skippedActive,
        ];
    }

    private const PREVIEWABLE_MIMES = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    public static function isPreviewableMime(?string $mimeType): bool
    {
        return $mimeType !== null && in_array($mimeType, self::PREVIEWABLE_MIMES, true);
    }

    /**
     * Read and integrity-verify immutable version bytes before serving as an attachment download.
     */
    public function verifiedDownloadResponse(DmsDocumentVersion $version): Response
    {
        return $this->verifiedBytesResponse($version, inline: false);
    }

    /**
     * Read and integrity-verify immutable version bytes before serving an inline preview
     * for browser-safe document types (PDF and verified raster images).
     */
    public function verifiedPreviewResponse(DmsDocumentVersion $version): Response
    {
        if (! self::isPreviewableMime($version->mime_type)) {
            abort(404);
        }

        return $this->verifiedBytesResponse($version, inline: true);
    }

    private function verifiedBytesResponse(DmsDocumentVersion $version, bool $inline): Response
    {
        $disk = Storage::disk($version->storage_disk);
        if (! $disk->exists($version->storage_path)) {
            abort(404);
        }

        $bytes = $disk->get($version->storage_path);
        if (! is_string($bytes)
            || strlen($bytes) !== (int) $version->size_bytes
            || ! hash_equals((string) $version->checksum_sha256, hash('sha256', $bytes))) {
            abort(404);
        }

        $disposition = $inline
            ? $this->inlineDisposition($version->original_name)
            : $this->attachmentDisposition($version->original_name);

        return new Response($bytes, 200, [
            ...self::SECURITY_HEADERS,
            'Content-Type' => $version->mime_type,
            'Content-Disposition' => $disposition,
            'Content-Length' => (string) strlen($bytes),
            'X-Content-SHA256' => $version->checksum_sha256,
        ]);
    }

    private function inlineDisposition(string $originalName): string
    {
        $clean = preg_replace('/[\r\n"\\\\]/', '_', trim($originalName)) ?: 'document';

        return 'inline; filename="'.$clean.'"';
    }

    private function acquireStageLock(string $operationId): void
    {
        if (DB::getDriverName() === 'pgsql') {
            [$k1, $k2] = $this->advisoryLockKeys($operationId);
            $acquired = (bool) DB::selectOne(
                'SELECT pg_catalog.pg_try_advisory_lock(?, ?) AS locked',
                [$k1, $k2],
            )->locked;

            if (! $acquired) {
                throw new RuntimeException('Unable to acquire institutional storage coordination lock.');
            }
        }

        self::$inProcessActiveOperations[$operationId] = true;
    }

    private function assertStoredBytesMatch(string $disk, string $storagePath, int $expectedSize, string $expectedChecksum): void
    {
        $storedBytes = Storage::disk($disk)->get($storagePath);
        if (! is_string($storedBytes)
            || strlen($storedBytes) !== $expectedSize
            || ! hash_equals($expectedChecksum, hash('sha256', $storedBytes))) {
            throw new RuntimeException('Staged institutional document byte verification failed.');
        }
    }

    /**
     * Verify storage presence, delete uncommitted bytes if present, and confirm
     * post-delete absence. Never treats exceptions or residual files as clean.
     *
     * @return array{ok:bool,state:string,error:?string}
     */
    private function verifyAndDeleteUncommittedBytes(string $diskName, string $storagePath): array
    {
        try {
            $disk = Storage::disk($diskName);
            $existsBefore = $disk->exists($storagePath);
        } catch (Throwable $exception) {
            return [
                'ok' => false,
                'state' => 'inspection_failed',
                'error' => $exception->getMessage() ?: get_class($exception),
            ];
        }

        if (! $existsBefore) {
            return [
                'ok' => true,
                'state' => 'absent',
                'error' => null,
            ];
        }

        try {
            $deleted = $disk->delete($storagePath);
        } catch (Throwable $exception) {
            return [
                'ok' => false,
                'state' => 'delete_exception',
                'error' => $exception->getMessage() ?: get_class($exception),
            ];
        }

        if (! $deleted) {
            return [
                'ok' => false,
                'state' => 'delete_returned_false',
                'error' => 'Storage driver reported delete failure for uncommitted staged file.',
            ];
        }

        try {
            $existsAfter = $disk->exists($storagePath);
        } catch (Throwable $exception) {
            return [
                'ok' => false,
                'state' => 'post_delete_verification_failed',
                'error' => $exception->getMessage() ?: get_class($exception),
            ];
        }

        if ($existsAfter) {
            return [
                'ok' => false,
                'state' => 'residual_bytes_present',
                'error' => 'Uncommitted staged file still exists on storage after delete attempt.',
            ];
        }

        return [
            'ok' => true,
            'state' => 'deleted',
            'error' => null,
        ];
    }

    private function attachmentDisposition(string $originalName): string
    {
        $name = basename(str_replace('\\', '/', $originalName));
        $name = preg_replace('/[\p{C}\/%]/u', '_', $name) ?: 'institutional-document';
        $name = Str::limit($name, 180, '');
        $fallback = preg_replace('/[^A-Za-z0-9._-]/', '_', Str::ascii($name)) ?: 'institutional-document';

        return HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name, $fallback);
    }

    private function safeOriginalName(UploadedFile $file): string
    {
        $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $name = trim($name) !== '' ? trim($name) : 'institutional-document';

        return Str::limit($name, 255, '');
    }

    private function assertPdf(string $contents, string $mime, string $field): string
    {
        $this->assertMime($mime, ['application/pdf', 'application/x-pdf', 'application/octet-stream'], $field);
        if (! str_starts_with($contents, '%PDF-')) {
            $this->invalidContent($field);
        }

        return 'application/pdf';
    }

    private function assertDocx(string $contents, string $mime, string $field): string
    {
        $this->assertMime($mime, [
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/zip',
            'application/x-zip-compressed',
            'application/octet-stream',
        ], $field);
        if (! str_starts_with($contents, "PK\x03\x04")
            || ! str_contains($contents, '[Content_Types].xml')
            || ! str_contains($contents, 'word/document.xml')) {
            $this->invalidContent($field);
        }

        return 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    }

    private function assertJpeg(string $contents, string $mime, string $field): string
    {
        $this->assertMime($mime, ['image/jpeg', 'image/pjpeg', 'application/octet-stream'], $field);
        if (substr($contents, 0, 3) !== "\xFF\xD8\xFF") {
            $this->invalidContent($field);
        }

        return 'image/jpeg';
    }

    private function assertPng(string $contents, string $mime, string $field): string
    {
        $this->assertMime($mime, ['image/png', 'application/octet-stream'], $field);
        if (substr($contents, 0, 8) !== "\x89PNG\r\n\x1A\n") {
            $this->invalidContent($field);
        }

        return 'image/png';
    }

    private function assertWebp(string $contents, string $mime, string $field): string
    {
        $this->assertMime($mime, ['image/webp', 'application/octet-stream'], $field);
        if (substr($contents, 0, 4) !== 'RIFF' || substr($contents, 8, 4) !== 'WEBP') {
            $this->invalidContent($field);
        }

        return 'image/webp';
    }

    /** @param array<int, string> $allowed */
    private function assertMime(string $mime, array $allowed, string $field): void
    {
        if (! in_array($mime, $allowed, true)) {
            throw ValidationException::withMessages([
                $field => 'The uploaded document content does not match an allowed file type.',
            ]);
        }
    }

    private function invalidContent(string $field): never
    {
        throw ValidationException::withMessages([
            $field => 'The uploaded document content does not match its declared extension.',
        ]);
    }
}
