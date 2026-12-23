<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class TransactionReviewEntry extends Model
{
    public const TYPE_FINDING = 'finding';

    public const TYPE_RECOMMENDATION = 'recommendation';

    public $timestamps = false;

    protected $fillable = [
        'transaction_id',
        'entry_type',
        'entry_number',
        'content',
        'proposed_next_target',
        'document_id',
        'actor_user_id',
        'department_id',
        'actor_position_title',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'entry_number' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Transaction technical review entries are append-only and cannot be updated.');
        });

        static::deleting(static function (): never {
            throw new LogicException('Transaction technical review entries are append-only and cannot be deleted.');
        });
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(WorkflowTransaction::class, 'transaction_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id');
    }
}
