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
 * protected Core Portal 'documents' and 'plan_custody' disks) with write-ahead
 * operation journaling, byte/checksum verification, automatic rollback cleanup,
 * and interrupted-operation recovery that never mutates committed versions.
 */
final class InstitutionalDmsStorageService
{
    public const SECURITY_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'no-referrer',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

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
     * Record a write-ahead staged operation and write verified bytes to private storage.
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

            $storedBytes = Storage::disk($disk)->get($storagePath);
            if (! is_string($storedBytes)
                || strlen($storedBytes) !== $descriptor['size_bytes']
                || ! hash_equals($descriptor['checksum'], hash('sha256', $storedBytes))) {
                throw new RuntimeException('Staged institutional document byte verification failed.');
            }
        } catch (Throwable $exception) {
            $this->rollbackStagedOperation($operation, $exception->getMessage());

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

    public function markCommitted(string $operationId, int $dmsDocumentId, int $versionNumber): void
    {
        $operation = DmsStorageOperation::query()->lockForUpdate()->findOrFail($operationId);
        $operation->update([
            'dms_document_id' => $dmsDocumentId,
            'target_version_number' => $versionNumber,
            'status' => DmsStorageOperation::STATUS_COMMITTED,
            'finalized_at' => now(),
        ]);
    }

    public function rollbackStagedOperation(DmsStorageOperation|string $operation, string $reason): void
    {
        $record = $operation instanceof DmsStorageOperation
            ? $operation->fresh()
            : DmsStorageOperation::query()->find($operation);

        if (! $record instanceof DmsStorageOperation || $record->status !== DmsStorageOperation::STATUS_STAGED) {
            return;
        }

        // Never remove bytes if any committed immutable version references this storage path.
        $isCommitted = DmsDocumentVersion::query()
            ->where('storage_path', $record->storage_path)
            ->exists();

        if (! $isCommitted) {
            try {
                Storage::disk($record->storage_disk)->delete($record->storage_path);
            } catch (Throwable) {
                // Keep cleanup failure observable via recovery journal; committed state remains consistent.
            }
        }

        $record->update([
            'status' => DmsStorageOperation::STATUS_ROLLED_BACK,
            'failure_reason' => Str::limit(trim($reason) !== '' ? trim($reason) : 'staged_write_failed', 500, ''),
            'finalized_at' => now(),
        ]);
    }

    /**
     * Recover interrupted 'staged' storage operations without ever touching
     * committed immutable version files.
     *
     * @return array{recovered:int,preserved_committed:int}
     */
    public function recoverStagedOperations(?User $actor = null, int $olderThanSeconds = 0): array
    {
        $cutoff = now()->subSeconds(max(0, $olderThanSeconds));

        return DB::transaction(function () use ($actor, $cutoff): array {
            $staged = DmsStorageOperation::query()
                ->where('status', DmsStorageOperation::STATUS_STAGED)
                ->where('created_at', '<=', $cutoff)
                ->orderBy('created_at')
                ->lockForUpdate()
                ->get();

            $recovered = 0;
            $preservedCommitted = 0;

            foreach ($staged as $operation) {
                $committedVersion = DmsDocumentVersion::query()
                    ->where('storage_path', $operation->storage_path)
                    ->first();

                if ($committedVersion !== null) {
                    $operation->update([
                        'dms_document_id' => $committedVersion->dms_document_id,
                        'target_version_number' => $committedVersion->version_number,
                        'status' => DmsStorageOperation::STATUS_COMMITTED,
                        'finalized_at' => now(),
                    ]);
                    $preservedCommitted++;

                    continue;
                }

                $removedBytes = false;
                try {
                    if (Storage::disk($operation->storage_disk)->exists($operation->storage_path)) {
                        $removedBytes = Storage::disk($operation->storage_disk)->delete($operation->storage_path);
                    }
                } catch (Throwable) {
                    $removedBytes = false;
                }

                $operation->update([
                    'status' => DmsStorageOperation::STATUS_RECOVERED,
                    'failure_reason' => $removedBytes
                        ? 'interrupted_staged_write_orphan_removed'
                        : 'interrupted_staged_write_no_orphan_bytes',
                    'finalized_at' => now(),
                ]);

                $this->audit->record(
                    $actor,
                    'dms.storage.recovered',
                    "Recovered interrupted institutional DMS storage operation {$operation->operation_id}.",
                    'allowed',
                    'dms_storage_operation',
                    null,
                );

                $recovered++;
            }

            return [
                'recovered' => $recovered,
                'preserved_committed' => $preservedCommitted,
            ];
        });
    }

    /**
     * Read and integrity-verify immutable version bytes before serving.
     */
    public function verifiedDownloadResponse(DmsDocumentVersion $version): Response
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

        $disposition = $this->attachmentDisposition($version->original_name);

        return new Response($bytes, 200, [
            ...self::SECURITY_HEADERS,
            'Content-Type' => $version->mime_type,
            'Content-Disposition' => $disposition,
            'Content-Length' => (string) strlen($bytes),
            'X-Content-SHA256' => $version->checksum_sha256,
        ]);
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
