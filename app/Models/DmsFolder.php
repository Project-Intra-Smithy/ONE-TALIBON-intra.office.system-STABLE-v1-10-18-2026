<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class DmsFolder extends Model
{
    protected $table = 'dms_folders';

    protected $fillable = [
        'public_id',
        'collection_id',
        'parent_folder_id',
        'name',
        'normalized_name',
        'depth',
        'version_lock',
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
        static::creating(static function (self $folder): void {
            if (! $folder->public_id) {
                $folder->public_id = (string) Str::uuid();
            }
            $folder->normalized_name = Str::lower(trim($folder->name));
        });

        static::updating(static function (self $folder): void {
            if ($folder->isDirty('name')) {
                $folder->normalized_name = Str::lower(trim($folder->name));
            }
        });
    }

    protected function casts(): array
    {
        return [
            'depth' => 'integer',
            'version_lock' => 'integer',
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

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_folder_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_folder_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(DmsDocument::class, 'folder_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
