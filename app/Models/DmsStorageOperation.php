<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DmsStorageOperation extends Model
{
    public const UPDATED_AT = null;

    public const STATUS_STAGED = 'staged';

    public const STATUS_COMMITTED = 'committed';

    public const STATUS_ROLLED_BACK = 'rolled_back';

    public const STATUS_RECOVERED = 'recovered';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $primaryKey = 'operation_id';

    protected $table = 'dms_storage_operations';

    protected $fillable = [
        'operation_id',
        'dms_document_id',
        'target_version_number',
        'storage_disk',
        'storage_path',
        'checksum_sha256',
        'size_bytes',
        'status',
        'actor_user_id',
        'failure_reason',
        'created_at',
        'finalized_at',
    ];

    protected function casts(): array
    {
        return [
            'target_version_number' => 'integer',
            'size_bytes' => 'integer',
            'created_at' => 'datetime',
            'finalized_at' => 'datetime',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(DmsDocument::class, 'dms_document_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
