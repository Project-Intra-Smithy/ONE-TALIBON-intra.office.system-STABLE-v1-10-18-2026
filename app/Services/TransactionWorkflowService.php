<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Authorization\AuthorizationContext;
use App\Domain\Custody\ProducedSourceEvent;
use App\Domain\Custody\VerifiedCommandActor;
use App\Domain\Workflow\Authorization\TransactionAccessDecider;
use App\Domain\Workflow\Authorization\TransactionCapabilities;
use App\Domain\Workflow\Authorization\WorkRequestRecipientEligibility;
use App\Domain\Workflow\Events\WorkflowTransactionCreated;
use App\Domain\Workflow\Events\WorkflowTransactionTransitioned;
use App\Domain\Workflow\ResolvedWorkflowTransition;
use App\Domain\Workflow\SlaResolver;
use App\Domain\Workflow\WorkflowDefinition;
use App\Domain\Workflow\WorkflowDefinitionResolver;
use App\Domain\Workflow\WorkflowDestinationResolver;
use App\Domain\Workflow\WorkflowTransitionRule;
use App\Models\Department;
use App\Models\Employee;
use App\Models\TransactionEvent;
use App\Models\User;
use App\Models\WorkflowTransaction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;

class TransactionWorkflowService
{
    public function __construct(
        private readonly WorkflowDefinitionResolver $definitions,
        private readonly WorkflowDestinationResolver $destinations,
        private readonly SlaResolver $sla,
        private readonly ?AuditLogger $audit = null,
        private readonly ?TransactionCapabilities $capabilities = null,
        private readonly ?TransactionAccessDecider $access = null,
        private readonly ?WorkRequestRecipientEligibility $recipients = null,
    ) {}

    public function create(User $actor, array $data): WorkflowTransaction
    {
        return $this->createWithEvent($actor, $data)['transaction'];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{transaction: WorkflowTransaction, event: TransactionEvent}
     */
    public function createWithEvent(User $actor, array $data): array
    {
        Gate::forUser($actor)->authorize('create', WorkflowTransaction::class);
        $originDepartmentId = $this->originDepartmentId($actor);
        $targetDepartment = $this->receivingDepartment(
            (int) $data['target_department_id'],
            $originDepartmentId,
            (string) ($data['transaction_type'] ?? 'internal_request'),
        );

        return DB::transaction(
            fn (): array => $this->createWithinTransactionWithEvent(
                $actor,
                $data,
                $originDepartmentId,
                $targetDepartment,
            ),
        );
    }

    public function createWithinExistingTransaction(User $actor, array $data): WorkflowTransaction
    {
        Gate::forUser($actor)->authorize('create', WorkflowTransaction::class);

        if (DB::connection()->transactionLevel() < 1) {
            throw new LogicException('Workflow creation through this boundary requires an existing database transaction.');
        }

        $originDepartmentId = $this->originDepartmentId($actor);
        $targetDepartment = $this->receivingDepartment(
            (int) $data['target_department_id'],
            $originDepartmentId,
            (string) ($data['transaction_type'] ?? 'internal_request'),
        );

        return $this->createWithinTransactionWithEvent(
            $actor,
            $data,
            $originDepartmentId,
            $targetDepartment,
        )['transaction'];
    }

    public function transition(
        User $actor,
        WorkflowTransaction $transaction,
        string $action,
        ?int $targetDepartmentId = null,
        ?int $assignedEmployeeId = null,
        ?string $remarks = null,
        ?int $expectedAssignmentSequence = null,
    ): WorkflowTransaction {
        return $this->transitionWithEvent(
            $actor,
            $transaction,
            $action,
            $targetDepartmentId,
            $assignedEmployeeId,
            $remarks,
            $expectedAssignmentSequence,
        )['transaction'];
    }

    /**
     * @return array{transaction: WorkflowTransaction, event: TransactionEvent}
     */
    public function transitionWithEvent(
        User $actor,
        WorkflowTransaction $transaction,
        string $action,
        ?int $targetDepartmentId = null,
        ?int $assignedEmployeeId = null,
        ?string $remarks = null,
        ?int $expectedAssignmentSequence = null,
    ): array {
        // A normal Eloquent transaction has neither the N03 command receipt nor
        // the same-transaction origin-delivery guarantee. Never close through it.
        if ($action === 'close') {
            throw ValidationException::withMessages([
                'action' => 'Work Request completion requires the verified N03 custody path.',
            ]);
        }

        $this->authorizeTransition($actor, $transaction, $action);

        return DB::transaction(
            fn (): array => $this->transitionWithinTransactionWithEvent(
                $actor,
                $transaction,
                $action,
                $targetDepartmentId,
                $assignedEmployeeId,
                $remarks,
                $expectedAssignmentSequence,
            ),
        );
    }

    /**
     * Create a transaction and its initial submitted event strictly on an active custody connection.
     *
     * @param  array<string, mixed>  $data
     */
    public function createWithEventOnConnection(
        ConnectionInterface $connection,
        VerifiedCommandActor $actor,
        array $data,
        string $correlationId,
    ): ProducedSourceEvent {
        if ($connection->transactionLevel() < 1) {
            throw new LogicException('Transaction custody creation requires an active database transaction.');
        }

        if (! $actor->officeRoutable) {
            throw ValidationException::withMessages([
                'department' => 'An active routable employee office is required.',
            ]);
        }

        $targetDepartmentId = (int) ($data['target_department_id'] ?? 0);
        $isSameOffice = $targetDepartmentId === $actor->officeId;
        if ($targetDepartmentId <= 0 || ($isSameOffice && ! (bool) config('workflow.intra_office_direct.enabled', true))) {
            throw ValidationException::withMessages([
                'target_department_id' => 'Select a different receiving office.',
            ]);
        }
        if ($isSameOffice && (string) ($data['transaction_type'] ?? '') !== 'internal_request') {
            throw ValidationException::withMessages([
                'target_department_id' => 'Select a different receiving office.',
            ]);
        }

        $targetExists = $connection->table('departments')
            ->where('id', $targetDepartmentId)
            ->where('is_active', true)
            ->where('is_routable', true)
            ->limit(1)
            ->value('id') !== null;

        if (! $targetExists) {
            throw ValidationException::withMessages([
                'target_department_id' => 'Select an active routable receiving office.',
            ]);
        }

        $assignedEmployeeId = isset($data['assigned_employee_id']) && $data['assigned_employee_id'] !== null
            ? (int) $data['assigned_employee_id']
            : null;
        if ($isSameOffice) {
            if ($assignedEmployeeId === null) {
                throw ValidationException::withMessages([
                    'assigned_employee_id' => 'Select an eligible colleague in your department.',
                ]);
            }
            if ($assignedEmployeeId === $actor->employeeId) {
                throw ValidationException::withMessages([
                    'assigned_employee_id' => 'You cannot assign a same-department work request to yourself.',
                ]);
            }
        }
        if ($assignedEmployeeId !== null) {
            $employeeExists = ($this->recipients ?? app(WorkRequestRecipientEligibility::class))
                ->isEligibleEmployeeOnConnection($connection, $assignedEmployeeId, $targetDepartmentId);
            if (! $employeeExists) {
                throw ValidationException::withMessages([
                    'assigned_employee_id' => 'Select an active, eligible employee from the receiving office.',
                ]);
            }
        }

        $requestMode = $isSameOffice
            ? WorkflowTransaction::MODE_INTRA_OFFICE_DIRECT
            : WorkflowTransaction::MODE_INTER_OFFICE;
        $definition = $this->definitions->resolve((string) $data['transaction_type'], null, $requestMode);
        $initialStatus = $definition->initialStatus();
        $now = now();
        $timestamp = $now->format('Y-m-d H:i:sP');
        [$dueAt, $deadlineMode] = $this->resolveDeadline($data);

        $insertPayload = [
            'transaction_type' => (string) $data['transaction_type'],
            'request_category' => $data['request_category'] ?? null,
            'request_type' => $data['request_type'] ?? null,
            'action_required' => $data['action_required'] ?? null,
            'title' => (string) $data['title'],
            'description' => $data['description'] ?? null,
            'priority' => (string) $data['priority'],
            'origin_department_id' => $actor->officeId,
            'current_department_id' => $targetDepartmentId,
            'created_by_user_id' => $actor->userId,
            'assigned_employee_id' => $assignedEmployeeId,
            'status' => $initialStatus,
            'received_at' => $timestamp,
            'due_at' => $dueAt?->format('Y-m-d H:i:sP'),
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ];
        if ($requestMode !== WorkflowTransaction::MODE_INTER_OFFICE) {
            $insertPayload['request_mode'] = $requestMode;
        }
        if ($assignedEmployeeId !== null) {
            $insertPayload['assignment_sequence'] = 1;
        }
        $hasDrrasInsert = (bool) ($connection->selectOne(
            "SELECT has_column_privilege(current_user, 'public.transactions', 'routing_direction', 'INSERT') AS ok",
        )?->ok ?? false);
        if ($hasDrrasInsert) {
            $insertPayload['routing_direction'] = $this->resolveRoutingDirection($data);
            $insertPayload['deadline_mode'] = $deadlineMode;
        }

        $transactionId = (int) $connection->table('transactions')->insertGetId($insertPayload);

        $referenceNo = sprintf('TAL-%s-%06d', $now->format('Y'), $transactionId);
        $connection->table('transactions')
            ->where('id', $transactionId)
            ->update([
                'reference_no' => $referenceNo,
                'updated_at' => $timestamp,
            ]);

        $eventId = (int) $connection->table('transaction_events')->insertGetId([
            'transaction_id' => $transactionId,
            'actor_user_id' => $actor->userId,
            'from_department_id' => $actor->officeId,
            'to_department_id' => $targetDepartmentId,
            'from_assigned_employee_id' => null,
            'to_assigned_employee_id' => $assignedEmployeeId,
            'action' => 'submitted',
            'previous_status' => 'draft',
            'new_status' => $initialStatus,
            'remarks' => isset($data['remarks']) && is_string($data['remarks']) ? $data['remarks'] : null,
            'created_at' => $timestamp,
        ]);

        ($this->audit ?? app(AuditLogger::class))->recordOnConnection(
            connection: $connection,
            actorUserId: $actor->userId,
            actorDepartmentId: $actor->officeId,
            action: 'transaction.created',
            summary: "Created and routed {$referenceNo}.",
            correlationId: $correlationId,
            entityType: WorkflowTransaction::class,
            entityId: $transactionId,
            createdAt: $now,
        );

        return new ProducedSourceEvent(
            sourceKind: 'transaction',
            sourceId: $transactionId,
            eventId: $eventId,
            eventAction: 'submitted',
            actorUserId: $actor->userId,
            officeId: $actor->officeId,
            correlationId: $correlationId,
        );
    }

    /**
     * Transition a transaction and record its event strictly on an active custody connection.
     */
    public function transitionWithEventOnConnection(
        ConnectionInterface $connection,
        VerifiedCommandActor $actor,
        int $transactionId,
        string $action,
        string $correlationId,
        ?int $targetDepartmentId = null,
        ?int $assignedEmployeeId = null,
        ?string $remarks = null,
    ): ProducedSourceEvent {
        if ($connection->transactionLevel() < 1) {
            throw new LogicException('Transaction custody transition requires an active database transaction.');
        }

        $hasCycle2Select = (bool) ($connection->selectOne(
            "SELECT has_column_privilege(current_user, 'public.transactions', 'request_mode', 'SELECT') AS ok",
        )?->ok ?? false);

        $selectColumns = [
            'id',
            'reference_no',
            'transaction_type',
            'action_required',
            'origin_department_id',
            'current_department_id',
            'assigned_employee_id',
            'status',
            'received_at',
            'completed_at',
        ];
        if ($hasCycle2Select) {
            $selectColumns = array_merge($selectColumns, [
                'request_mode',
                'assignment_sequence',
                'assignment_acknowledged_at',
                'assignment_acknowledged_by_user_id',
                'assignment_acknowledged_sequence',
                'output_submitted_by_user_id',
            ]);
        }

        $locked = $connection->table('transactions')
            ->select($selectColumns)
            ->where('id', $transactionId)
            ->lockForUpdate()
            ->first();

        if ($locked === null) {
            throw (new ModelNotFoundException)->setModel(WorkflowTransaction::class, [$transactionId]);
        }

        if (! $hasCycle2Select) {
            $meta = DB::connection()->table('transactions')
                ->select([
                    'request_mode',
                    'assignment_sequence',
                    'assignment_acknowledged_at',
                    'assignment_acknowledged_by_user_id',
                    'assignment_acknowledged_sequence',
                    'output_submitted_by_user_id',
                ])
                ->where('id', $transactionId)
                ->first();
            $locked->request_mode = $meta->request_mode ?? WorkflowTransaction::MODE_INTER_OFFICE;
            $locked->assignment_sequence = (int) ($meta->assignment_sequence ?? 0);
            $locked->assignment_acknowledged_at = $meta->assignment_acknowledged_at ?? null;
            $locked->assignment_acknowledged_by_user_id = $meta->assignment_acknowledged_by_user_id ?? null;
            $locked->assignment_acknowledged_sequence = $meta->assignment_acknowledged_sequence ?? null;
            $locked->output_submitted_by_user_id = $meta->output_submitted_by_user_id ?? null;
        }

        $currentDepartment = $connection->table('departments')
            ->select(['id', 'code'])
            ->where('id', (int) $locked->current_department_id)
            ->first();

        if ($action === 'close') {
            $actor = VerifiedCommandActor::verifyOnConnection(
                $connection,
                $actor->userId,
                $actor->officeId,
                $actor->sessionVersion,
                $actor->role,
            );
        }

        $this->authorizeTransitionOnConnection(
            $connection,
            $actor,
            $locked,
            $currentDepartment !== null ? (string) $currentDepartment->code : null,
            $action,
        );

        $requestMode = (string) ($locked->request_mode ?: WorkflowTransaction::MODE_INTER_OFFICE);
        $definition = $this->definitions->resolve((string) $locked->transaction_type, (string) $locked->status, $requestMode);
        $currentStatus = (string) $locked->status;
        if ($definition->isTerminal($currentStatus)) {
            throw ValidationException::withMessages([
                'action' => 'This transaction is already in a terminal state.',
            ]);
        }

        $rule = $definition->transition($action);
        if (! $rule->allowsFrom($currentStatus)) {
            throw ValidationException::withMessages([
                'action' => "The [{$action}] action is not valid from status [{$currentStatus}].",
            ]);
        }

        $fromDepartmentId = (int) $locked->current_department_id;
        $previousAssignment = $locked->assigned_employee_id !== null ? (int) $locked->assigned_employee_id : null;
        if ($action === 'return_for_revision' && $requestMode !== WorkflowTransaction::MODE_INTRA_OFFICE_DIRECT) {
            $latestOutputFrom = $connection->table('transaction_events')
                ->where('transaction_id', $transactionId)
                ->where('action', 'submit_output')
                ->orderByDesc('id')
                ->limit(1)
                ->value('from_department_id');
            $targetDepartmentId = $this->resolveAuthoritativeRevisionTargetDepartment(
                $latestOutputFrom !== null ? (int) $latestOutputFrom : null,
                $targetDepartmentId,
                $fromDepartmentId,
            );
        }
        $assignment = $this->resolveAssignmentOnConnection(
            $connection,
            $rule,
            $fromDepartmentId,
            $assignedEmployeeId,
            $previousAssignment,
        );
        $toDepartmentId = $this->resolveDestinationOnConnection(
            $connection,
            $rule,
            $fromDepartmentId,
            (int) $locked->origin_department_id,
            $targetDepartmentId,
        );
        $remarks = $this->validateCompletionRemarks($action, $remarks);
        $eventRemarks = $this->eventRemarksOnConnection($connection, $rule, $assignment, $previousAssignment, $action, $remarks);
        $newStatus = $rule->status ?? $currentStatus;

        $now = now();
        $timestamp = $now->format('Y-m-d H:i:sP');

        $assignmentSequence = (int) $locked->assignment_sequence;
        $ackAt = $locked->assignment_acknowledged_at;
        $ackBy = $locked->assignment_acknowledged_by_user_id;
        $ackSeq = $locked->assignment_acknowledged_sequence;
        $outputSubmitter = $locked->output_submitted_by_user_id;

        if ($rule->requiresAssignment) {
            $assignmentSequence += 1;
            $ackAt = null;
            $ackBy = null;
            $ackSeq = null;
        } elseif ($rule->clearAssignment) {
            $ackAt = null;
            $ackBy = null;
            $ackSeq = null;
        } elseif ($action === 'acknowledge') {
            $ackAt = $timestamp;
            $ackBy = $actor->userId;
            $ackSeq = $assignmentSequence;
        }

        if ($action === 'submit_output') {
            $outputSubmitter = $actor->userId;
        } elseif ($action === 'return_for_revision') {
            $outputSubmitter = null;
        }

        $hasCycle2Update = (bool) ($connection->selectOne(
            "SELECT has_column_privilege(current_user, 'public.transactions', 'assignment_sequence', 'UPDATE') AS ok",
        )?->ok ?? false);

        $updatePayload = [
            'current_department_id' => $toDepartmentId,
            'assigned_employee_id' => $assignment,
            'status' => $newStatus,
            'received_at' => $rule->refreshReceivedAt ? $timestamp : $locked->received_at,
            'completed_at' => $rule->completes ? $timestamp : $locked->completed_at,
            'updated_at' => $timestamp,
        ];
        if ($hasCycle2Update
            && ($rule->requiresAssignment || $rule->clearAssignment || in_array($action, ['acknowledge', 'submit_output', 'return_for_revision'], true))) {
            $updatePayload['assignment_sequence'] = $assignmentSequence;
            $updatePayload['assignment_acknowledged_at'] = $ackAt;
            $updatePayload['assignment_acknowledged_by_user_id'] = $ackBy;
            $updatePayload['assignment_acknowledged_sequence'] = $ackSeq;
            $updatePayload['output_submitted_by_user_id'] = $outputSubmitter;
        }

        $connection->table('transactions')
            ->where('id', $transactionId)
            ->update($updatePayload);

        $eventId = (int) $connection->table('transaction_events')->insertGetId([
            'transaction_id' => $transactionId,
            'actor_user_id' => $actor->userId,
            'from_department_id' => $fromDepartmentId,
            'to_department_id' => $toDepartmentId,
            'from_assigned_employee_id' => $previousAssignment,
            'to_assigned_employee_id' => $assignment,
            'action' => $action,
            'previous_status' => $currentStatus,
            'new_status' => $newStatus,
            'remarks' => $eventRemarks,
            'created_at' => $timestamp,
        ]);

        $auditId = ($this->audit ?? app(AuditLogger::class))->recordOnConnection(
            connection: $connection,
            actorUserId: $actor->userId,
            actorDepartmentId: $actor->officeId,
            action: 'transaction.'.$action,
            summary: sprintf(
                '%s changed from %s to %s.',
                (string) $locked->reference_no,
                $currentStatus,
                $newStatus,
            ),
            correlationId: $correlationId,
            entityType: WorkflowTransaction::class,
            entityId: $transactionId,
            createdAt: $now,
        );

        return new ProducedSourceEvent(
            sourceKind: 'transaction',
            sourceId: $transactionId,
            eventId: $eventId,
            eventAction: $action,
            actorUserId: $actor->userId,
            officeId: $actor->officeId,
            correlationId: $correlationId,
            auditId: $action === 'close' ? $auditId : null,
        );
    }

    private function authorizeTransitionOnConnection(
        ConnectionInterface $connection,
        VerifiedCommandActor $actor,
        object $lockedTransaction,
        ?string $resourceOfficeCode,
        string $action,
    ): void {
        $capabilities = ($this->capabilities ?? app(TransactionCapabilities::class))->resolve([$actor->role]);
        $access = $this->access ?? app(TransactionAccessDecider::class);

        $actorIsValidationDelegate = false;
        $delegateForOrigin = in_array($action, ['close', 'return_for_revision', 'cancel'], true)
            && (int) $lockedTransaction->origin_department_id === $actor->officeId;
        $delegateForCurrent = $action === 'recommend'
            && (int) $lockedTransaction->current_department_id === $actor->officeId;
        if ($delegateForOrigin || $delegateForCurrent) {
            $canReadDelegates = (bool) ($connection->selectOne(
                "SELECT has_table_privilege(current_user, 'public.work_request_validation_delegates', 'SELECT') AS ok",
            )?->ok ?? false);
            $delegateConnection = $canReadDelegates ? $connection : DB::connection();
            $actorIsValidationDelegate = $delegateConnection->table('work_request_validation_delegates')
                ->where('department_id', $actor->officeId)
                ->where('user_id', $actor->userId)
                ->whereNull('revoked_at')
                ->limit(1)
                ->value('id') !== null;
        }

        $outputSubmittedByUserId = $lockedTransaction->output_submitted_by_user_id !== null
            ? (int) $lockedTransaction->output_submitted_by_user_id
            : null;
        if ($outputSubmittedByUserId === null && (string) $lockedTransaction->status === 'for_acceptance') {
            $latestSubmitter = $connection->table('transaction_events')
                ->where('transaction_id', (int) $lockedTransaction->id)
                ->where('action', 'submit_output')
                ->orderByDesc('id')
                ->limit(1)
                ->value('actor_user_id');
            $outputSubmittedByUserId = $latestSubmitter !== null ? (int) $latestSubmitter : null;
        }

        $buildContext = static fn (string $requestedAction): AuthorizationContext => new AuthorizationContext(
            actorUserId: $actor->userId,
            actorEmployeeId: $actor->employeeId,
            actorActive: true,
            actorRoles: [$actor->role],
            capabilities: $capabilities,
            actorOfficeId: $actor->officeId,
            actorOfficeCode: $actor->officeCode,
            delegatedOfficeIds: [],
            resourceOfficeId: (int) $lockedTransaction->current_department_id,
            resourceOfficeCode: $resourceOfficeCode,
            resourceOriginOfficeId: (int) $lockedTransaction->origin_department_id,
            resourceAssignedEmployeeId: $lockedTransaction->assigned_employee_id !== null
                ? (int) $lockedTransaction->assigned_employee_id
                : null,
            classification: null,
            workflowState: (string) $lockedTransaction->status,
            requestedAction: $requestedAction,
            actionRequired: $lockedTransaction->action_required,
            requestMode: (string) ($lockedTransaction->request_mode ?: WorkflowTransaction::MODE_INTER_OFFICE),
            assignmentSequence: (int) $lockedTransaction->assignment_sequence,
            assignmentAcknowledgedSequence: $lockedTransaction->assignment_acknowledged_sequence !== null
                ? (int) $lockedTransaction->assignment_acknowledged_sequence
                : null,
            outputSubmittedByUserId: $outputSubmittedByUserId,
            actorIsValidationDelegate: $actorIsValidationDelegate,
            resourceCreatedByUserId: isset($lockedTransaction->created_by_user_id)
                ? (int) $lockedTransaction->created_by_user_id
                : null,
        );

        $allowed = match ($action) {
            'close' => $access->allows($buildContext(TransactionAccessDecider::CLOSE)),
            'submit_output' => $access->allows($buildContext(TransactionAccessDecider::SUBMIT_OUTPUT)),
            'return_for_revision' => $access->allows($buildContext(TransactionAccessDecider::RETURN_FOR_REVISION)),
            'assign' => $access->allows($buildContext(TransactionAccessDecider::ASSIGN)),
            'acknowledge' => $access->allows($buildContext(TransactionAccessDecider::ACKNOWLEDGE)),
            'record_note' => $access->allows($buildContext(TransactionAccessDecider::RECORD_NOTE)),
            'recommend' => $access->allows($buildContext(TransactionAccessDecider::RECOMMEND)),
            'cancel' => $access->allows($buildContext(TransactionAccessDecider::CANCEL)),
            'approve', 'disapprove' => $access->allows($buildContext(TransactionAccessDecider::MAYOR_DECISION)),
            'request_information' => $access->allows($buildContext(TransactionAccessDecider::MAYOR_DECISION))
                || $access->allows($buildContext(TransactionAccessDecider::TRANSITION)),
            default => $access->allows($buildContext(TransactionAccessDecider::TRANSITION)),
        };

        if (! $allowed) {
            throw new AuthorizationException("You are not authorized to perform [{$action}] on this transaction.");
        }
    }

    private function resolveDestinationOnConnection(
        ConnectionInterface $connection,
        WorkflowTransitionRule $rule,
        int $currentDepartmentId,
        int $originDepartmentId,
        ?int $targetDepartmentId,
    ): int {
        return match ($rule->destination) {
            WorkflowTransitionRule::DESTINATION_CURRENT => $currentDepartmentId,
            WorkflowTransitionRule::DESTINATION_ORIGIN => $originDepartmentId,
            WorkflowTransitionRule::DESTINATION_TARGET => $this->resolveTargetDepartmentOnConnection(
                $connection,
                $currentDepartmentId,
                $targetDepartmentId,
            ),
            WorkflowTransitionRule::DESTINATION_OFFICE => $this->resolveOfficeByCodeOnConnection(
                $connection,
                $rule->officeCode,
            ),
            default => throw new LogicException("Unknown workflow destination mode [{$rule->destination}]."),
        };
    }

    private function resolveTargetDepartmentOnConnection(
        ConnectionInterface $connection,
        int $currentDepartmentId,
        ?int $targetDepartmentId,
    ): int {
        if (! $targetDepartmentId || $targetDepartmentId === $currentDepartmentId) {
            throw ValidationException::withMessages([
                'target_department_id' => 'Choose a different receiving office.',
            ]);
        }

        $exists = $connection->table('departments')
            ->where('id', $targetDepartmentId)
            ->where('is_active', true)
            ->where('is_routable', true)
            ->limit(1)
            ->value('id') !== null;

        if (! $exists) {
            throw ValidationException::withMessages([
                'target_department_id' => 'Choose an active routable receiving office.',
            ]);
        }

        return $targetDepartmentId;
    }

    private function resolveOfficeByCodeOnConnection(
        ConnectionInterface $connection,
        ?string $officeCode,
    ): int {
        if (! $officeCode) {
            throw new LogicException('Workflow office destination requires an office code.');
        }

        $office = $connection->table('departments')
            ->select(['id'])
            ->where('code', $officeCode)
            ->where('is_active', true)
            ->where('is_routable', true)
            ->first();

        if ($office === null) {
            throw (new ModelNotFoundException)->setModel(Department::class, [$officeCode]);
        }

        return (int) $office->id;
    }

    private function resolveAssignmentOnConnection(
        ConnectionInterface $connection,
        WorkflowTransitionRule $rule,
        int $departmentId,
        ?int $assignedEmployeeId,
        ?int $currentAssignmentId,
    ): ?int {
        if (! $rule->requiresAssignment) {
            return $rule->clearAssignment ? null : $currentAssignmentId;
        }

        if (! $assignedEmployeeId) {
            throw ValidationException::withMessages([
                'assigned_employee_id' => 'Choose an employee from the current office.',
            ]);
        }

        if ($currentAssignmentId !== null && $assignedEmployeeId === $currentAssignmentId) {
            throw ValidationException::withMessages([
                'assigned_employee_id' => 'This employee is already assigned to the work request.',
            ]);
        }

        if (! ($this->recipients ?? app(WorkRequestRecipientEligibility::class))
            ->isEligibleEmployeeOnConnection($connection, $assignedEmployeeId, $departmentId)) {
            throw ValidationException::withMessages([
                'assigned_employee_id' => 'Choose an active, eligible employee from the current office.',
            ]);
        }

        return $assignedEmployeeId;
    }

    private function eventRemarksOnConnection(
        ConnectionInterface $connection,
        WorkflowTransitionRule $rule,
        ?int $assignmentId,
        ?int $previousAssignmentId,
        string $action,
        ?string $remarks,
    ): ?string {
        if ($action === 'acknowledge') {
            return $remarks !== null && trim($remarks) !== '' ? trim($remarks) : 'Assignment acknowledged.';
        }

        if (! $rule->requiresAssignment || ! $assignmentId) {
            return $remarks;
        }

        $employee = $connection->table('employees')
            ->select(['full_name'])
            ->where('id', $assignmentId)
            ->first();

        if ($employee === null) {
            throw (new ModelNotFoundException)->setModel(Employee::class, [$assignmentId]);
        }

        if ($previousAssignmentId !== null && $previousAssignmentId !== $assignmentId) {
            $previous = $connection->table('employees')
                ->select(['full_name'])
                ->where('id', $previousAssignmentId)
                ->first();
            $fromLabel = $previous?->full_name ?? "Employee #{$previousAssignmentId}";

            return trim(($remarks ? $remarks.' ' : '')."Reassigned from {$fromLabel} to {$employee->full_name}.");
        }

        return trim(($remarks ? $remarks.' ' : '')."Assigned to {$employee->full_name}.");
    }

    private function resolveAuthoritativeRevisionTargetDepartment(
        ?int $latestSubmittingDepartmentId,
        ?int $requestedTargetDepartmentId,
        int $currentDepartmentId,
    ): int {
        if ($latestSubmittingDepartmentId === null || $latestSubmittingDepartmentId === $currentDepartmentId) {
            throw ValidationException::withMessages([
                'target_department_id' => 'Unable to determine the submitting receiving office for revision.',
            ]);
        }

        if ($requestedTargetDepartmentId !== null && $requestedTargetDepartmentId !== $latestSubmittingDepartmentId) {
            throw ValidationException::withMessages([
                'target_department_id' => 'Revisions must be returned to the submitting receiving office.',
            ]);
        }

        return $latestSubmittingDepartmentId;
    }

    private function validateCompletionRemarks(string $action, ?string $remarks): ?string
    {
        if (! in_array($action, ['close', 'submit_output', 'return_for_revision', 'cancel', 'record_note', 'recommend'], true)) {
            return $remarks;
        }

        $outcome = trim($remarks ?? '');
        if ($outcome === '' || mb_strlen($outcome) > 2000) {
            $message = match ($action) {
                'submit_output' => 'Enter an output summary of 1 to 2000 characters.',
                'return_for_revision' => 'Enter a revision reason of 1 to 2000 characters.',
                'cancel' => 'Enter a cancellation reason of 1 to 2000 characters.',
                'record_note' => 'Enter an operational status or hold note of 1 to 2000 characters.',
                'recommend' => 'Enter a recommendation or endorsement remark of 1 to 2000 characters.',
                default => 'Enter a completion outcome of 1 to 2000 characters.',
            };

            throw ValidationException::withMessages([
                'remarks' => $message,
            ]);
        }

        return $outcome;
    }

    private function authorizeTransition(
        User $actor,
        WorkflowTransaction $transaction,
        string $action,
    ): void {
        $ability = match ($action) {
            'close' => 'close',
            'submit_output' => 'submitOutput',
            'return_for_revision' => 'returnForRevision',
            'assign' => 'assign',
            'acknowledge' => 'acknowledge',
            'record_note' => 'recordNote',
            'recommend' => 'recommend',
            'cancel' => 'cancel',
            'approve', 'disapprove' => 'mayorDecision',
            'request_information' => Gate::forUser($actor)->allows('mayorDecision', $transaction)
                ? 'mayorDecision'
                : 'transition',
            default => 'transition',
        };

        Gate::forUser($actor)->authorize($ability, $transaction);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{transaction: WorkflowTransaction, event: TransactionEvent}
     */
    private function createWithinTransactionWithEvent(
        User $actor,
        array $data,
        int $originDepartmentId,
        Department $targetDepartment,
    ): array {
        $requestMode = (int) $targetDepartment->id === $originDepartmentId
            ? WorkflowTransaction::MODE_INTRA_OFFICE_DIRECT
            : WorkflowTransaction::MODE_INTER_OFFICE;
        $definition = $this->definitions->resolve($data['transaction_type'], null, $requestMode);
        $transaction = $this->persistTransaction(
            $actor,
            $data,
            $definition,
            $originDepartmentId,
            $targetDepartment,
            $requestMode,
        );
        $event = $this->recordCreatedEvent(
            $transaction,
            $actor,
            $originDepartmentId,
            (int) $targetDepartment->id,
            $data['remarks'] ?? null,
        );

        event(new WorkflowTransactionCreated(
            transactionId: $transaction->id,
            transactionEventId: $event->id,
            actorUserId: $actor->id,
        ));

        return [
            'transaction' => $this->freshTransaction($transaction),
            'event' => $event,
        ];
    }

    /**
     * @return array{transaction: WorkflowTransaction, event: TransactionEvent}
     */
    private function transitionWithinTransactionWithEvent(
        User $actor,
        WorkflowTransaction $transaction,
        string $action,
        ?int $targetDepartmentId,
        ?int $assignedEmployeeId,
        ?string $remarks,
        ?int $expectedAssignmentSequence = null,
    ): array {
        // Defense in depth for callers already inside a legacy DB transaction.
        if ($action === 'close') {
            throw ValidationException::withMessages([
                'action' => 'Work Request completion requires the verified N03 custody path.',
            ]);
        }

        $locked = WorkflowTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
        $this->authorizeTransition($actor, $locked, $action);

        if ($expectedAssignmentSequence !== null && (int) $locked->assignment_sequence !== $expectedAssignmentSequence) {
            abort(409, 'This work request assignment changed while your page was open. Refresh and try again.');
        }

        $definition = $this->definitions->resolve($locked);
        $this->assertMutable($locked, $definition);

        $rule = $definition->transition($action);
        if (! $rule->allowsFrom($locked->status)) {
            throw ValidationException::withMessages([
                'action' => "The [{$action}] action is not valid from status [{$locked->status}].",
            ]);
        }

        $remarks = $this->validateCompletionRemarks($action, $remarks);
        if ($action === 'return_for_revision' && ! $locked->isIntraOfficeDirect()) {
            $latestOutputFrom = TransactionEvent::query()
                ->where('transaction_id', $locked->id)
                ->where('action', 'submit_output')
                ->latest('id')
                ->value('from_department_id');
            $targetDepartmentId = $this->resolveAuthoritativeRevisionTargetDepartment(
                $latestOutputFrom !== null ? (int) $latestOutputFrom : null,
                $targetDepartmentId,
                (int) $locked->current_department_id,
            );
        }
        $resolved = $this->resolveTransition(
            $locked,
            $rule,
            $action,
            $targetDepartmentId,
            $assignedEmployeeId,
            $remarks,
        );

        $this->applyTransition($locked, $actor, $action, $rule, $resolved);
        $event = $this->recordTransitionEvent($locked, $actor, $action, $resolved);

        event(new WorkflowTransactionTransitioned(
            transactionId: $locked->id,
            transactionEventId: $event->id,
            actorUserId: $actor->id,
            action: $action,
            assignmentEmployeeId: $resolved->assignmentEmployeeId,
        ));

        return [
            'transaction' => $this->freshTransaction($locked),
            'event' => $event,
        ];
    }

    private function persistTransaction(
        User $actor,
        array $data,
        WorkflowDefinition $definition,
        int $originDepartmentId,
        Department $targetDepartment,
        string $requestMode = WorkflowTransaction::MODE_INTER_OFFICE,
    ): WorkflowTransaction {
        $assignedEmployeeId = $this->initialAssignmentId(
            isset($data['assigned_employee_id']) ? (int) $data['assigned_employee_id'] : null,
            (int) $targetDepartment->id,
            $requestMode === WorkflowTransaction::MODE_INTRA_OFFICE_DIRECT,
            $actor->employee?->id ? (int) $actor->employee->id : null,
        );

        [$dueAt, $deadlineMode] = $this->resolveDeadline($data);
        $routingDirection = $this->resolveRoutingDirection($data);
        $routingPurposes = isset($data['routing_purposes']) && is_array($data['routing_purposes']) && $data['routing_purposes'] !== []
            ? array_values(array_unique($data['routing_purposes']))
            : null;
        $documentReceivedAt = ! empty($data['document_received_at'])
            ? Carbon::parse($data['document_received_at'])
            : null;

        $transaction = WorkflowTransaction::query()->create([
            'transaction_type' => $data['transaction_type'],
            'request_mode' => $requestMode,
            'routing_direction' => $routingDirection,
            'deadline_mode' => $deadlineMode,
            'source_document_no' => $data['source_document_no'] ?? null,
            'document_received_at' => $documentReceivedAt,
            'received_date_note' => $data['received_date_note'] ?? null,
            'external_sender_name' => $data['external_sender_name'] ?? null,
            'external_sender_organization' => $data['external_sender_organization'] ?? null,
            'external_sender_contact' => $data['external_sender_contact'] ?? null,
            'physical_attachments_note' => $data['physical_attachments_note'] ?? null,
            'routing_purposes' => $routingPurposes,
            'routing_purpose_other' => $data['routing_purpose_other'] ?? null,
            'request_category' => $data['request_category'] ?? null,
            'request_type' => $data['request_type'] ?? null,
            'action_required' => $data['action_required'] ?? null,
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'priority' => $data['priority'],
            'origin_department_id' => $originDepartmentId,
            'current_department_id' => $targetDepartment->id,
            'created_by_user_id' => $actor->id,
            'assigned_employee_id' => $assignedEmployeeId,
            'assignment_sequence' => $assignedEmployeeId !== null ? 1 : 0,
            'status' => $definition->initialStatus(),
            'received_at' => now(),
            'due_at' => $dueAt,
        ]);

        $transaction->update([
            'reference_no' => sprintf('TAL-%s-%06d', now()->format('Y'), $transaction->id),
        ]);

        return $transaction;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: ?Carbon, 1: string}
     */
    private function resolveDeadline(array $data): array
    {
        $noDeadline = filter_var($data['no_deadline'] ?? false, FILTER_VALIDATE_BOOL);
        if ($noDeadline) {
            $direction = $this->resolveRoutingDirection($data);
            $actionRequired = isset($data['action_required']) ? (string) $data['action_required'] : null;
            $informationalActions = (array) config('work_requests.informational_actions', ['For Information', 'For Filing / Record']);
            $eligible = $direction === WorkflowTransaction::DIRECTION_INCOMING
                || ($actionRequired !== null && in_array($actionRequired, $informationalActions, true));

            if (! $eligible) {
                throw ValidationException::withMessages([
                    'no_deadline' => 'No deadline specified is only available for incoming or informational transactions.',
                ]);
            }

            if (! empty($data['due_at'])) {
                throw ValidationException::withMessages([
                    'due_at' => 'Clear the target completion date when selecting No deadline specified.',
                ]);
            }

            return [null, WorkflowTransaction::DEADLINE_NONE];
        }

        if (! empty($data['due_at'])) {
            return [$this->sla->resolve((string) $data['priority'], $data['due_at']), WorkflowTransaction::DEADLINE_EXPLICIT];
        }

        return [$this->sla->resolve((string) $data['priority'], null), WorkflowTransaction::DEADLINE_SLA_DEFAULT];
    }

    /** @param array<string, mixed> $data */
    private function resolveRoutingDirection(array $data): ?string
    {
        if (isset($data['routing_direction']) && is_string($data['routing_direction']) && trim($data['routing_direction']) !== '') {
            return strtolower(trim($data['routing_direction']));
        }

        return (string) ($data['transaction_type'] ?? '') === 'internal_request'
            ? WorkflowTransaction::DIRECTION_INTERNAL
            : null;
    }

    private function initialAssignmentId(
        ?int $assignedEmployeeId,
        int $departmentId,
        bool $isIntraOfficeDirect = false,
        ?int $actorEmployeeId = null,
    ): ?int {
        if (! $assignedEmployeeId) {
            if ($isIntraOfficeDirect) {
                throw ValidationException::withMessages([
                    'assigned_employee_id' => 'Select an eligible colleague in your department.',
                ]);
            }

            return null;
        }

        if ($isIntraOfficeDirect && $actorEmployeeId !== null && $assignedEmployeeId === $actorEmployeeId) {
            throw ValidationException::withMessages([
                'assigned_employee_id' => 'You cannot assign a same-department work request to yourself.',
            ]);
        }

        $employee = ($this->recipients ?? app(WorkRequestRecipientEligibility::class))
            ->findEligibleEmployee($assignedEmployeeId, $departmentId);

        if (! $employee) {
            throw ValidationException::withMessages([
                'assigned_employee_id' => 'Select an active, eligible employee from the receiving office.',
            ]);
        }

        return (int) $employee->id;
    }

    private function resolveTransition(
        WorkflowTransaction $transaction,
        WorkflowTransitionRule $rule,
        string $action,
        ?int $targetDepartmentId,
        ?int $assignedEmployeeId,
        ?string $remarks,
    ): ResolvedWorkflowTransition {
        $fromDepartmentId = (int) $transaction->current_department_id;
        $previousAssignment = $transaction->assigned_employee_id !== null ? (int) $transaction->assigned_employee_id : null;
        $assignment = $this->resolveAssignment(
            $rule,
            $fromDepartmentId,
            $assignedEmployeeId,
            $previousAssignment,
        );

        return new ResolvedWorkflowTransition(
            previousStatus: $transaction->status,
            newStatus: $rule->status ?? $transaction->status,
            fromDepartmentId: $fromDepartmentId,
            toDepartmentId: $this->destinations->resolve($rule, $transaction, $targetDepartmentId),
            previousAssignmentEmployeeId: $previousAssignment,
            assignmentEmployeeId: $assignment,
            remarks: $this->eventRemarks($rule, $action, $assignment, $previousAssignment, $remarks),
        );
    }

    private function applyTransition(
        WorkflowTransaction $transaction,
        User $actor,
        string $action,
        WorkflowTransitionRule $rule,
        ResolvedWorkflowTransition $resolved,
    ): void {
        $assignmentSequence = (int) $transaction->assignment_sequence;
        $ackAt = $transaction->assignment_acknowledged_at;
        $ackBy = $transaction->assignment_acknowledged_by_user_id;
        $ackSeq = $transaction->assignment_acknowledged_sequence;
        $outputSubmitter = $transaction->output_submitted_by_user_id;

        if ($rule->requiresAssignment) {
            $assignmentSequence += 1;
            $ackAt = null;
            $ackBy = null;
            $ackSeq = null;
        } elseif ($rule->clearAssignment) {
            $ackAt = null;
            $ackBy = null;
            $ackSeq = null;
        } elseif ($action === 'acknowledge') {
            $ackAt = now();
            $ackBy = $actor->id;
            $ackSeq = $assignmentSequence;
        }

        if ($action === 'submit_output') {
            $outputSubmitter = $actor->id;
        } elseif ($action === 'return_for_revision') {
            $outputSubmitter = null;
        }

        $transaction->update([
            'current_department_id' => $resolved->toDepartmentId,
            'assigned_employee_id' => $resolved->assignmentEmployeeId,
            'assignment_sequence' => $assignmentSequence,
            'assignment_acknowledged_at' => $ackAt,
            'assignment_acknowledged_by_user_id' => $ackBy,
            'assignment_acknowledged_sequence' => $ackSeq,
            'output_submitted_by_user_id' => $outputSubmitter,
            'status' => $resolved->newStatus,
            'received_at' => $rule->refreshReceivedAt ? now() : $transaction->received_at,
            'completed_at' => $rule->completes ? now() : $transaction->completed_at,
        ]);
    }

    private function originDepartmentId(User $actor): int
    {
        $originDepartmentId = $actor->employee?->department_id;

        if (! $originDepartmentId || ! Department::query()->activeRoutable()->whereKey($originDepartmentId)->exists()) {
            throw ValidationException::withMessages([
                'department' => 'An active routable employee office is required.',
            ]);
        }

        return (int) $originDepartmentId;
    }

    private function receivingDepartment(
        int $targetDepartmentId,
        int $originDepartmentId,
        string $transactionType = 'internal_request',
    ): Department {
        if ($targetDepartmentId === $originDepartmentId) {
            if (! (bool) config('workflow.intra_office_direct.enabled', true)) {
                throw ValidationException::withMessages([
                    'target_department_id' => 'Select a different receiving office.',
                ]);
            }

            if ($transactionType !== 'internal_request') {
                throw ValidationException::withMessages([
                    'target_department_id' => 'Select a different receiving office.',
                ]);
            }
        }

        $targetDepartment = Department::query()->activeRoutable()->whereKey($targetDepartmentId)->first();
        if (! $targetDepartment) {
            throw ValidationException::withMessages([
                'target_department_id' => 'Select an active routable receiving office.',
            ]);
        }

        return $targetDepartment;
    }

    private function assertMutable(
        WorkflowTransaction $transaction,
        WorkflowDefinition $definition,
    ): void {
        if ($definition->isTerminal($transaction->status)) {
            throw ValidationException::withMessages([
                'action' => 'This transaction is already in a terminal state.',
            ]);
        }
    }

    private function resolveAssignment(
        WorkflowTransitionRule $rule,
        int $departmentId,
        ?int $assignedEmployeeId,
        ?int $currentAssignmentId,
    ): ?int {
        if (! $rule->requiresAssignment) {
            return $rule->clearAssignment ? null : $currentAssignmentId;
        }

        if (! $assignedEmployeeId) {
            throw ValidationException::withMessages([
                'assigned_employee_id' => 'Choose an employee from the current office.',
            ]);
        }

        if ($currentAssignmentId !== null && $assignedEmployeeId === $currentAssignmentId) {
            throw ValidationException::withMessages([
                'assigned_employee_id' => 'This employee is already assigned to the work request.',
            ]);
        }

        $employee = ($this->recipients ?? app(WorkRequestRecipientEligibility::class))
            ->findEligibleEmployee($assignedEmployeeId, $departmentId);

        if (! $employee) {
            throw ValidationException::withMessages([
                'assigned_employee_id' => 'Choose an active, eligible employee from the current office.',
            ]);
        }

        return (int) $employee->id;
    }

    private function eventRemarks(
        WorkflowTransitionRule $rule,
        string $action,
        ?int $assignmentId,
        ?int $previousAssignmentId,
        ?string $remarks,
    ): ?string {
        if ($action === 'acknowledge') {
            return $remarks !== null && trim($remarks) !== '' ? trim($remarks) : 'Assignment acknowledged.';
        }

        if (! $rule->requiresAssignment || ! $assignmentId) {
            return $remarks;
        }

        $employee = Employee::query()->findOrFail($assignmentId);
        if ($previousAssignmentId !== null && $previousAssignmentId !== $assignmentId) {
            $previous = Employee::query()->find($previousAssignmentId);
            $fromLabel = $previous?->full_name ?? "Employee #{$previousAssignmentId}";

            return trim(($remarks ? $remarks.' ' : '')."Reassigned from {$fromLabel} to {$employee->full_name}.");
        }

        return trim(($remarks ? $remarks.' ' : '')."Assigned to {$employee->full_name}.");
    }

    private function recordCreatedEvent(
        WorkflowTransaction $transaction,
        User $actor,
        int $fromDepartmentId,
        int $toDepartmentId,
        ?string $remarks,
    ): TransactionEvent {
        return $this->recordEvent(
            $transaction,
            $actor,
            'submitted',
            'draft',
            $transaction->status,
            $fromDepartmentId,
            $toDepartmentId,
            null,
            $transaction->assigned_employee_id,
            $remarks,
        );
    }

    private function recordTransitionEvent(
        WorkflowTransaction $transaction,
        User $actor,
        string $action,
        ResolvedWorkflowTransition $resolved,
    ): TransactionEvent {
        return $this->recordEvent(
            $transaction,
            $actor,
            $action,
            $resolved->previousStatus,
            $resolved->newStatus,
            $resolved->fromDepartmentId,
            $resolved->toDepartmentId,
            $resolved->previousAssignmentEmployeeId,
            $resolved->assignmentEmployeeId,
            $resolved->remarks,
        );
    }

    private function recordEvent(
        WorkflowTransaction $transaction,
        User $actor,
        string $action,
        string $previousStatus,
        string $newStatus,
        int $fromDepartmentId,
        int $toDepartmentId,
        ?int $fromAssignedEmployeeId,
        ?int $toAssignedEmployeeId,
        ?string $remarks,
    ): TransactionEvent {
        return TransactionEvent::query()->create([
            'transaction_id' => $transaction->id,
            'actor_user_id' => $actor->id,
            'from_department_id' => $fromDepartmentId,
            'to_department_id' => $toDepartmentId,
            'from_assigned_employee_id' => $fromAssignedEmployeeId,
            'to_assigned_employee_id' => $toAssignedEmployeeId,
            'action' => $action,
            'previous_status' => $previousStatus,
            'new_status' => $newStatus,
            'remarks' => $remarks,
            'created_at' => now(),
        ]);
    }

    private function freshTransaction(WorkflowTransaction $transaction): WorkflowTransaction
    {
        return $transaction->fresh([
            'originDepartment',
            'currentDepartment',
            'creator',
            'assignedEmployee',
        ]);
    }
}
