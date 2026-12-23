<?php

namespace App\Domain\Workflow\Authorization;

use App\Domain\Authorization\AuthorizationContext;
use App\Models\TransactionEvent;
use App\Models\User;
use App\Models\WorkflowTransaction;
use App\Models\WorkRequestValidationDelegate;

final readonly class TransactionAuthorizationContextFactory
{
    public function __construct(
        private TransactionCapabilities $capabilities,
        private TransactionActorEligibility $eligibility,
    ) {}

    public function make(
        User $user,
        string $requestedAction,
        ?WorkflowTransaction $transaction = null,
    ): AuthorizationContext {
        $actor = $this->eligibility->resolve($user);
        $transaction?->loadMissing('currentDepartment');

        $role = $actor['role'] ?? null;
        $roles = $role ? [$role] : [];

        $actorUserId = (int) $user->id;
        $actorOfficeId = $actor['office_id'] ?? null;
        $actorIsValidationDelegate = false;

        if ($actor !== null
            && $transaction !== null
            && $actorOfficeId !== null) {
            $delegateForOrigin = (int) $transaction->origin_department_id === $actorOfficeId
                && in_array($requestedAction, [
                    TransactionAccessDecider::CLOSE,
                    TransactionAccessDecider::RETURN_FOR_REVISION,
                    TransactionAccessDecider::CANCEL,
                ], true);

            $delegateForCurrent = (int) $transaction->current_department_id === $actorOfficeId
                && $requestedAction === TransactionAccessDecider::RECOMMEND;

            if ($delegateForOrigin || $delegateForCurrent) {
                $actorIsValidationDelegate = WorkRequestValidationDelegate::query()
                    ->active()
                    ->where('department_id', $actorOfficeId)
                    ->where('user_id', $actorUserId)
                    ->exists();
            }
        }

        $outputSubmittedByUserId = $transaction?->output_submitted_by_user_id !== null
            ? (int) $transaction->output_submitted_by_user_id
            : null;

        if ($outputSubmittedByUserId === null
            && $transaction !== null
            && $transaction->status === 'for_acceptance') {
            $latestSubmitter = TransactionEvent::query()
                ->where('transaction_id', $transaction->id)
                ->where('action', 'submit_output')
                ->latest('id')
                ->value('actor_user_id');
            $outputSubmittedByUserId = $latestSubmitter !== null ? (int) $latestSubmitter : null;
        }

        return new AuthorizationContext(
            actorUserId: $actorUserId,
            actorEmployeeId: $actor['employee_id'] ?? null,
            actorActive: $actor !== null,
            actorRoles: $roles,
            capabilities: $this->capabilities->resolve($roles),
            actorOfficeId: $actorOfficeId,
            actorOfficeCode: $actor['office_code'] ?? null,
            delegatedOfficeIds: [],
            resourceOfficeId: $transaction?->current_department_id,
            resourceOfficeCode: $transaction?->currentDepartment?->code,
            resourceOriginOfficeId: $transaction?->origin_department_id,
            resourceAssignedEmployeeId: $transaction?->assigned_employee_id,
            classification: $this->classification($transaction),
            workflowState: $transaction?->status,
            requestedAction: $requestedAction,
            actionRequired: $transaction?->action_required,
            requestMode: $transaction
                ? (string) ($transaction->request_mode ?: WorkflowTransaction::MODE_INTER_OFFICE)
                : WorkflowTransaction::MODE_INTER_OFFICE,
            assignmentSequence: $transaction ? (int) $transaction->assignment_sequence : 0,
            assignmentAcknowledgedSequence: $transaction?->assignment_acknowledged_sequence !== null
                ? (int) $transaction->assignment_acknowledged_sequence
                : null,
            outputSubmittedByUserId: $outputSubmittedByUserId,
            actorIsValidationDelegate: $actorIsValidationDelegate,
            resourceCreatedByUserId: $transaction?->created_by_user_id !== null
                ? (int) $transaction->created_by_user_id
                : null,
        );
    }

    private function classification(?WorkflowTransaction $transaction): ?string
    {
        if (! $transaction) {
            return null;
        }

        $classification = $transaction->getAttribute('classification');

        return is_string($classification) && $classification !== ''
            ? $classification
            : null;
    }
}
