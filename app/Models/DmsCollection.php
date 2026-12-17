<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class DmsCollection extends Model
{
    public const SCOPE_DEPARTMENT = 'department';

    public const SCOPE_MUNICIPAL = 'municipal';

    protected $table = 'dms_collections';

    protected $fillable = [
        'public_id',
        'scope_type',
        'department_id',
        'name',
        'normalized_name',
        'description',
        'default_confidentiality',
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
        static::creating(static function (self $collection): void {
            if (! $collection->public_id) {
                $collection->public_id = (string) Str::uuid();
            }
            $collection->normalized_name = Str::lower(trim($collection->name));
        });

        static::updating(static function (self $collection): void {
            if ($collection->isDirty('name')) {
                $collection->normalized_name = Str::lower(trim($collection->name));
            }
        });
    }

    protected function casts(): array
    {
        return [
            'archived_at' => 'datetime',
            'restored_at' => 'datetime',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function folders(): HasMany
    {
        return $this->hasMany(DmsFolder::class, 'collection_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(DmsDocument::class, 'collection_id');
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
