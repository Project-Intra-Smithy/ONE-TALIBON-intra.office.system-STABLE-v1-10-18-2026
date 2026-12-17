<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class DmsDocument extends Model
{
    protected $table = 'dms_documents';

    protected $fillable = [
        'public_id',
        'collection_id',
        'folder_id',
        'owner_department_id',
        'title',
        'description',
        'document_type_code',
        'functional_classification_code',
        'confidentiality',
        'external_reference',
        'thematic_tags',
        'current_version_number',
        'current_version_id',
        'created_by_user_id',
        'updated_by_user_id',
        'archived_at',
        'archived_by_user_id',
        'archive_reason',
        'restored_at',
        'restored_by_user_id',
    ];

    protected static function booted(): void
    {
        static::creating(static function (self $document): void {
            if (! $document->public_id) {
                $document->public_id = (string) Str::uuid();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'thematic_tags' => 'array',
            'current_version_number' => 'integer',
            'current_version_id' => 'integer',
            'archived_at' => 'datetime',
            'restored_at' => 'datetime',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    public function collection(): BelongsTo
    {
        return $this->belongsTo(DmsCollection::class, 'collection_id');
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(DmsFolder::class, 'folder_id');
    }

    public function ownerDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'owner_department_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(DmsDocumentVersion::class, 'dms_document_id')->orderByDesc('version_number');
    }

    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(DmsDocumentVersion::class, 'current_version_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function archivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by_user_id');
    }
}
