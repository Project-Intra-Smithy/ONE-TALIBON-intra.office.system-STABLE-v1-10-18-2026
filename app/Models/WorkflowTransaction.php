<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class WorkflowTransaction extends Model
{
    use HasFactory;

    public const MODE_INTER_OFFICE = 'inter_office';

    public const MODE_INTRA_OFFICE_DIRECT = 'intra_office_direct';

    public const DIRECTION_INCOMING = 'incoming';

    public const DIRECTION_INTERNAL = 'internal';

    public const DIRECTION_OUTGOING = 'outgoing';

    public const DEADLINE_SLA_DEFAULT = 'sla_default';

    public const DEADLINE_EXPLICIT = 'explicit';

    public const DEADLINE_NONE = 'none';

    protected $table = 'transactions';

    protected $fillable = [
        'reference_no',
        'transaction_type',
        'request_mode',
        'routing_direction',
        'deadline_mode',
        'source_document_no',
        'document_received_at',
        'received_date_note',
        'external_sender_name',
        'external_sender_organization',
        'external_sender_contact',
        'physical_attachments_note',
        'routing_purposes',
        'routing_purpose_other',
        'request_category',
        'request_type',
        'action_required',
        'title',
        'description',
        'priority',
        'origin_department_id',
        'current_department_id',
        'created_by_user_id',
        'assigned_to_user_id',
        'assigned_employee_id',
        'assignment_sequence',
        'assignment_acknowledged_at',
        'assignment_acknowledged_by_user_id',
        'assignment_acknowledged_sequence',
        'output_submitted_by_user_id',
        'status',
        'received_at',
        'due_at',
        'completed_at',
        'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'assignment_sequence' => 'integer',
            'assignment_acknowledged_sequence' => 'integer',
            'assignment_acknowledged_at' => 'datetime',
            'document_received_at' => 'datetime',
            'routing_purposes' => 'array',
            'received_at' => 'datetime',
            'due_at' => 'datetime',
            'completed_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function scopeForOffice(Builder $query, int $departmentId): Builder
    {
        return $query->where('current_department_id', $departmentId);
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->whereNotIn('status', $this->terminalStatuses());
    }

    public function scopeCompleted(Builder $query): Builder
    {
        return $query->whereIn('status', $this->terminalStatuses());
    }

    public function scopeAssignedTo(Builder $query, int $employeeId): Builder
    {
        return $query->where('assigned_employee_id', $employeeId);
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, $this->terminalStatuses(), true);
    }

    public function isAssigned(): bool
    {
        return $this->assigned_employee_id !== null;
    }

    public function isIntraOfficeDirect(): bool
    {
        return ($this->request_mode ?: self::MODE_INTER_OFFICE) === self::MODE_INTRA_OFFICE_DIRECT;
    }

    public function isCurrentAssignmentAcknowledged(): bool
    {
        return $this->assigned_employee_id !== null
            && (int) $this->assignment_sequence > 0
            && (int) $this->assignment_acknowledged_sequence === (int) $this->assignment_sequence
            && $this->assignment_acknowledged_at !== null;
    }

    public function assignmentAcknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignment_acknowledged_by_user_id');
    }

    public function outputSubmittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'output_submitted_by_user_id');
    }

    public function originDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'origin_department_id');
    }

    public function currentDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'current_department_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    public function assignedEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'assigned_employee_id');
    }

    /** @return array<int, string> */
    private function terminalStatuses(): array
    {
        return array_values(config('workflow.default.terminal_statuses', [
            'approved',
            'disapproved',
            'closed',
        ]));
    }

    public function isInformationalAction(): bool
    {
        return in_array(
            $this->action_required,
            (array) config('work_requests.informational_actions', ['For Information', 'For Filing / Record']),
            true,
        );
    }

    public function correspondenceRecord(): HasOne
    {
        return $this->hasOne(CorrespondenceRecord::class, 'workflow_transaction_id');
    }

    public function reviewEntries(): HasMany
    {
        return $this->hasMany(TransactionReviewEntry::class, 'transaction_id')
            ->orderBy('entry_type')
            ->orderBy('entry_number');
    }

    public function events(): HasMany
    {
        return $this->hasMany(TransactionEvent::class, 'transaction_id')->orderBy('created_at');
    }
}
