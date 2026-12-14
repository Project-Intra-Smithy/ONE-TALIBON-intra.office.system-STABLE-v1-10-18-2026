<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CalendarEvent extends Model
{
    use HasFactory;

    protected $fillable = [
        'event_key',
        'event_type',
        'title',
        'description',
        'scope',
        'department_id',
        'user_id',
        'source_domain',
        'source_type',
        'source_id',
        'priority',
        'starts_at',
        'ends_at',
        'all_day',
        'location',
        'action_url',
        'status',
        'revision',
        'created_by_user_id',
        'updated_by_user_id',
        'cancelled_by_user_id',
        'cancelled_at',
        'archived_at',
        'archived_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'all_day' => 'boolean',
            'revision' => 'integer',
            'cancelled_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
