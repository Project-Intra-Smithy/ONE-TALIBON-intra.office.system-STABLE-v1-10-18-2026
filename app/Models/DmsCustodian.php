<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DmsCustodian extends Model
{
    public const SCOPE_DEPARTMENT = 'department';

    public const SCOPE_MUNICIPAL = 'municipal';

    protected $table = 'dms_custodians';

    protected $fillable = [
        'user_id',
        'scope_type',
        'department_id',
        'collection_id',
        'granted_by_user_id',
        'granted_at',
        'authorization_reference',
        'revoked_by_user_id',
        'revoked_at',
        'revocation_reason',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'granted_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function collection(): BelongsTo
    {
        return $this->belongsTo(DmsCollection::class, 'collection_id');
    }

    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by_user_id');
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by_user_id');
    }
}
