<?php

namespace App\Services;

use App\Domain\Workflow\Authorization\WorkRequestRecipientEligibility;
use App\Domain\Workflow\WorkflowDefinition;
use App\Domain\Workflow\WorkflowDefinitionResolver;
use App\Models\Department;
use App\Models\Employee;
use App\Models\TransactionEvent;
use App\Models\User;
use App\Models\WorkflowTransaction;
use Illuminate\Support\Str;

final class TransactionLiveQuery
{
    public function __construct(
        private readonly WorkflowDefinitionResolver $definitions,
        private readonly WorkRequestRecipientEligibility $recipients,
        private readonly WorkRequestValidationDelegateService $validationDelegates,
    ) {}

    /** @return array<string, mixed> */
    public function snapshot(
        User $actor,
        WorkflowTransaction $transaction,
        ?int $afterEventId = null,
        bool $includeEvents = true,
    ): array {
        $transaction->loadMissing([
            'currentDepartment:id,code,name,short_name',
            'assignedEmployee:id,employee_number,full_name,department_id,position_title',
            'assignmentAcknowledgedBy:id,name',
            'outputSubmittedBy:id,name',
        ]);

        $definition = $this->definitions->resolve($transaction);
        $terminal = $definition->isTerminal($transaction->status);
        // The UI must not advertise a working close button when N03's
        // explicit namespace/epoch are not yet configured or authorized.
        $n03Ready = Str::isUuid((string) config('work_requests.n03_namespace_id', ''))
            && (int) config('work_requests.n03_epoch', 0) > 0;
        $canTransition = ! $terminal && $actor->can('transition', $transaction);
        $canMayorDecision = ! $terminal && $actor->can('mayorDecision', $transaction);
        $canClose = $n03Ready && ! $terminal && $actor->can('close', $transaction);
        $canSubmitOutput = ! $terminal && $actor->can('submitOutput', $transaction);
        $canReturnForRevision = ! $terminal && $actor->can('returnForRevision', $transaction);
        $canAssign = ! $terminal && $actor->can('assign', $transaction);
        $canAcknowledge = ! $terminal && $actor->can('acknowledge', $transaction);

        $permissions = [
            'canTransition' => $canTransition,
            'canMayorDecision' => $canMayorDecision,
            'canClose' => $canClose,
            'canSubmitOutput' => $canSubmitOutput,
            'canReturnForRevision' => $canReturnForRevision,
            'canAssign' => $canAssign,
            'canAcknowledge' => $canAcknowledge,
        ];

        $allowedActions = [];
        foreach ($definition->actions() as $action) {
            $rule = $definition->transition($action);
            $validFromState = $rule->allowsFrom($transaction->status);
            $authorized = match ($action) {
                'close' => $canClose,
                'submit_output' => $canSubmitOutput,
                'return_for_revision' => $canReturnForRevision,
                'assign' => $canAssign,
                'acknowledge' => $canAcknowledge,
                'approve', 'disapprove' => $canMayorDecision,
                'request_information' => $canMayorDecision || $canTransition,
                default => $canTransition,
            };
            $allowedActions[$action] = [
                'allowed' => $validFromState && $authorized,
                'requiresRemarks' => in_array($action, ['close', 'submit_output', 'return_for_revision', 'request_information'], true),
                'requiresTargetDepartment' => $action === 'forward',
                'requiresAssignedEmployee' => $action === 'assign',
            ];
        }

        $pendingAlternateValidator = false;
        if ($transaction->status === 'for_acceptance' && $transaction->origin_department_id !== null) {
            $submitterId = $transaction->output_submitted_by_user_id !== null
                ? (int) $transaction->output_submitted_by_user_id
                : null;
            if ($submitterId === null) {
                $latestSubmitter = TransactionEvent::query()
                    ->where('transaction_id', $transaction->id)
                    ->where('action', 'submit_output')
                    ->latest('id')
                    ->value('actor_user_id');
                $submitterId = $latestSubmitter !== null ? (int) $latestSubmitter : null;
            }
            $pendingAlternateValidator = ! $this->validationDelegates->hasEligibleNonSubmittingValidator(
                (int) $transaction->origin_department_id,
                $submitterId,
            );
        }

        return [
            'transaction' => [
                'status' => $transaction->status,
                'request_mode' => (string) ($transaction->request_mode ?: WorkflowTransaction::MODE_INTER_OFFICE),
                'current_department' => $this->office($transaction->currentDepartment),
                'assigned_employee' => $this->employee($transaction->assignedEmployee),
                'assignment_sequence' => (int) $transaction->assignment_sequence,
                'assignment_acknowledged_at' => $transaction->isCurrentAssignmentAcknowledged()
                    ? $transaction->assignment_acknowledged_at?->toIso8601String()
                    : null,
                'assignment_acknowledged_by' => $transaction->isCurrentAssignmentAcknowledged() && $transaction->assignmentAcknowledgedBy
                    ? ['id' => (int) $transaction->assignmentAcknowledgedBy->id, 'name' => $transaction->assignmentAcknowledgedBy->name]
                    : null,
                'is_assignment_acknowledged' => $transaction->isCurrentAssignmentAcknowledged(),
                'output_submitted_by_user_id' => $transaction->output_submitted_by_user_id !== null
                    ? (int) $transaction->output_submitted_by_user_id
                    : null,
                'output_submitted_by' => $transaction->outputSubmittedBy
                    ? ['id' => (int) $transaction->outputSubmittedBy->id, 'name' => $transaction->outputSubmittedBy->name]
                    : null,
                'pending_alternate_validator' => $pendingAlternateValidator,
                'received_at' => $transaction->received_at?->toIso8601String(),
                'due_at' => $transaction->due_at?->toIso8601String(),
                'completed_at' => $transaction->completed_at?->toIso8601String(),
            ],
            'accountability' => $this->accountability($transaction, $definition),
            'permissions' => $permissions,
            'allowedActions' => $allowedActions,
            'assignableEmployees' => $permissions['canAssign']
                ? $this->assignableEmployees($transaction)
                : [],
            'events' => $includeEvents
                ? $this->eventsAfter($transaction, $afterEventId)
                : [],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function assignableEmployees(WorkflowTransaction $transaction): array
    {
        return $this->recipients
            ->eligibleEmployeesQuery((int) $transaction->current_department_id)
            ->orderBy('full_name')
            ->limit(100)
            ->get(['id', 'employee_number', 'full_name', 'position_title'])
            ->map(fn (Employee $employee): array => [
                'id' => (int) $employee->id,
                'employee_number' => $employee->employee_number,
                'full_name' => $employee->full_name,
                'position_title' => $employee->position_title,
            ])
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function eventsAfter(
        WorkflowTransaction $transaction,
        ?int $afterEventId,
    ): array {
        return TransactionEvent::query()
            ->where('transaction_id', $transaction->id)
            ->when(
                $afterEventId !== null,
                fn ($query) => $query->where('id', '>', $afterEventId),
            )
            ->with([
                'actor:id,name',
                'fromDepartment:id,code,name,short_name',
                'toDepartment:id,code,name,short_name',
            ])
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(50)
            ->get()
            ->map(fn (TransactionEvent $event): array => [
                'id' => (int) $event->id,
                'action' => $event->action,
                'previous_status' => $event->previous_status,
                'new_status' => $event->new_status,
                'remarks' => $event->remarks,
                'created_at' => $event->created_at?->toIso8601String(),
                'actor' => [
                    'name' => $event->actor?->name ?? 'System',
                ],
                'from_department' => $this->office($event->fromDepartment),
                'to_department' => $this->office($event->toDepartment),
            ])
            ->all();
    }

    /** @return array<string, mixed> */
    private function accountability(
        WorkflowTransaction $transaction,
        WorkflowDefinition $definition,
    ): array {
        $dueState = 'on_track';

        if ($definition->isTerminal($transaction->status)) {
            $dueState = 'completed';
        } elseif ($transaction->due_at?->isPast()) {
            $dueState = 'overdue';
        } elseif ($transaction->due_at && $transaction->due_at->lessThanOrEqualTo(now()->addDay())) {
            $dueState = 'due_soon';
        }

        return [
            'dueState' => $dueState,
            'timeInCurrentOffice' => $transaction->received_at
                ? $transaction->received_at->diffForHumans(now(), true)
                : 'Not recorded',
            'receivedAt' => $transaction->received_at?->toIso8601String(),
            'dueAt' => $transaction->due_at?->toIso8601String(),
            'completedAt' => $transaction->completed_at?->toIso8601String(),
        ];
    }

    private function office(?Department $department): ?array
    {
        return $department ? [
            'id' => (int) $department->id,
            'code' => $department->code,
            'name' => $department->name,
            'short_name' => $department->short_name,
        ] : null;
    }

    private function employee(?Employee $employee): ?array
    {
        return $employee ? [
            'id' => (int) $employee->id,
            'employee_number' => $employee->employee_number,
            'full_name' => $employee->full_name,
            'position_title' => $employee->position_title,
        ] : null;
    }
}
