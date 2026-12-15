<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class DmsDocumentVersion extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'dms_document_versions';

    protected $fillable = [
        'public_id',
        'dms_document_id',
        'version_number',
        'original_name',
        'mime_type',
        'extension',
        'size_bytes',
        'storage_disk',
        'storage_path',
        'checksum_sha256',
        'change_summary',
        'uploaded_by_user_id',
        'created_at',
    ];

    protected static function booted(): void
    {
        static::creating(static function (self $version): void {
            if (! $version->public_id) {
                $version->public_id = (string) Str::uuid();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'size_bytes' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(DmsDocument::class, 'dms_document_id');
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }
}
