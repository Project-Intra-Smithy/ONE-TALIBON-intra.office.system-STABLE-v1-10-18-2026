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
            'originDepartment:id,code,name,short_name',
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
        $canRecordNote = ! $terminal && $actor->can('recordNote', $transaction);
        $canRecommend = ! $terminal && $actor->can('recommend', $transaction);
        $canRecordReviewEntry = ! $terminal && $actor->can('recordReviewEntry', $transaction);
        $canCancel = ! $terminal && $actor->can('cancel', $transaction);

        $permissions = [
            'canTransition' => $canTransition,
            'canMayorDecision' => $canMayorDecision,
            'canClose' => $canClose,
            'canSubmitOutput' => $canSubmitOutput,
            'canReturnForRevision' => $canReturnForRevision,
            'canAssign' => $canAssign,
            'canAcknowledge' => $canAcknowledge,
            'canRecordNote' => $canRecordNote,
            'canRecommend' => $canRecommend,
            'canRecordReviewEntry' => $canRecordReviewEntry,
            'canCancel' => $canCancel,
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
                'record_note' => $canRecordNote,
                'recommend' => $canRecommend,
                'cancel' => $canCancel,
                'approve', 'disapprove' => $canMayorDecision,
                'request_information' => $canMayorDecision || $canTransition,
                default => $canTransition,
            };
            $allowedActions[$action] = [
                'allowed' => $validFromState && $authorized,
                'requiresRemarks' => in_array($action, ['close', 'submit_output', 'return_for_revision', 'request_information', 'record_note', 'recommend', 'cancel'], true),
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

        $accountability = $this->accountability($transaction, $definition);
        $closureStatus = $this->buildClosureStatus(
            actor: $actor,
            transaction: $transaction,
            terminal: $terminal,
            n03Ready: $n03Ready,
            permissions: $permissions,
            allowedActions: $allowedActions,
            pendingAlternateValidator: $pendingAlternateValidator,
            accountability: $accountability,
        );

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
            'accountability' => $accountability,
            'closureStatus' => $closureStatus,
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

    /**
     * Authoritative backend explanation of open/closed state, why closure is or is not
     * currently available to the acting user, who must act next, and what resolves it.
     *
     * @param  array<string, bool>  $permissions
     * @param  array<string, array<string, bool>>  $allowedActions
     * @param  array<string, mixed>  $accountability
     * @return array<string, mixed>
     */
    private function buildClosureStatus(
        User $actor,
        WorkflowTransaction $transaction,
        bool $terminal,
        bool $n03Ready,
        array $permissions,
        array $allowedActions,
        bool $pendingAlternateValidator,
        array $accountability,
    ): array {
        $originOffice = $transaction->originDepartment?->short_name ?: $transaction->originDepartment?->name ?: 'Originating Office';
        $currentOffice = $transaction->currentDepartment?->short_name ?: $transaction->currentDepartment?->name ?: 'Current Office';
        $currentCode = (string) ($transaction->currentDepartment?->code ?? '');
        $status = (string) $transaction->status;
        $actionRequired = $transaction->action_required;
        $isIntraOffice = $transaction->isIntraOfficeDirect();
        $originAcceptanceEnabled = (bool) config('workflow.origin_acceptance.enabled', false);
        $isExecutiveAction = in_array($actionRequired, (array) config('workflow.executive_decision_actions', ['For Approval', 'For Signature']), true);
        $isOrdinaryClosable = $isIntraOffice || in_array($actionRequired, (array) config('workflow.ordinary_closable_actions', ['For Information']), true);
        $outputSubmitted = $status === 'for_acceptance' || $transaction->output_submitted_by_user_id !== null;
        $outputSubmittedBy = $transaction->outputSubmittedBy?->name;

        $latestNoteModel = TransactionEvent::query()
            ->with('actor:id,name')
            ->where('transaction_id', $transaction->id)
            ->whereIn('action', ['record_note', 'recommend', 'return_for_revision', 'request_information', 'submit_output', 'close', 'cancel'])
            ->whereNotNull('remarks')
            ->where('remarks', '!=', '')
            ->latest('id')
            ->first();

        $latestNote = $latestNoteModel ? [
            'action' => (string) $latestNoteModel->action,
            'remarks' => (string) $latestNoteModel->remarks,
            'actorName' => $latestNoteModel->actor?->name ?? 'System',
            'createdAt' => $latestNoteModel->created_at?->toIso8601String(),
        ] : null;

        $overdueMessage = ($accountability['dueState'] ?? null) === 'overdue' && ! $terminal
            ? 'This request is past its target due date, but it can still be reviewed, completed, and closed normally.'
            : null;

        if ($terminal) {
            $isNotedClosure = $status === 'closed' && $transaction->isInformationalAction();
            [$headline, $reason] = match (true) {
                $status === 'approved' => ['Approved and completed', "Final executive approval was recorded by the Mayor's Office."],
                $status === 'disapproved' => ['Disapproved (terminal)', "The Mayor's Office disapproved this request. No further workflow actions are required."],
                $status === 'cancelled' => ['Cancelled / Withdrawn', "This request was cancelled by {$originOffice} and is no longer active."],
                $isNotedClosure => ['Noted and closed', 'This informational transaction has been noted and closed with an immutable completion record.'],
                default => ['Completed and closed', 'This Work Request has been verified and closed with an immutable completion record.'],
            };

            return [
                'state' => $status,
                'isOpen' => false,
                'isClosed' => true,
                'outputSubmitted' => $outputSubmitted || $status === 'closed',
                'outputSubmittedBy' => $outputSubmittedBy,
                'validationPending' => false,
                'canCloseNow' => false,
                'headline' => $headline,
                'reason' => $reason,
                'nextActor' => 'None — request is finalized',
                'recommendedAction' => 'No further action needed. Review the activity log or attached documents below if required.',
                'blockCode' => null,
                'overdueNote' => null,
                'latestNote' => $latestNote,
            ];
        }

        // Check active staffing in current office to detect unstaffed or technical-only offices
        $staffCounts = Employee::query()
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->where('employees.department_id', $transaction->current_department_id)
            ->where('employees.employment_status', 'active')
            ->whereNull('employees.separation_date')
            ->where('users.is_active', true)
            ->where('users.account_status', 'active')
            ->whereNull('users.suspended_at')
            ->selectRaw("count(*) as active_users, sum(case when users.role = 'department_head' then 1 else 0 end) as active_heads")
            ->first();

        $activeUsers = (int) ($staffCounts->active_users ?? 0);
        $activeHeads = (int) ($staffCounts->active_heads ?? 0);

        if ($allowedActions['close']['allowed'] ?? false) {
            return [
                'state' => 'ready_to_close',
                'isOpen' => true,
                'isClosed' => false,
                'outputSubmitted' => $outputSubmitted,
                'outputSubmittedBy' => $outputSubmittedBy,
                'validationPending' => $status === 'for_acceptance',
                'canCloseNow' => true,
                'headline' => $status === 'for_acceptance' ? 'Ready for validation and closure' : 'Ready to close',
                'reason' => $status === 'for_acceptance'
                    ? 'Completed output has been submitted and you are authorized to validate and close this Work Request.'
                    : 'This Work Request is in review and you have authority to record the final outcome and close it.',
                'nextActor' => 'You',
                'recommendedAction' => $status === 'for_acceptance'
                    ? 'Enter your acceptance or closure note below, then click "Accept & Close Work Request" (or "Return for Revision" if edits are needed).'
                    : 'Enter a brief completion outcome note below, then click "Close Work Request".',
                'blockCode' => null,
                'overdueNote' => $overdueMessage,
                'latestNote' => $latestNote,
            ];
        }

        if ($status === 'for_approval' || $currentCode === 'MAYOR') {
            $canMayorAct = (bool) ($permissions['canMayorDecision'] ?? false);

            return [
                'state' => 'awaiting_mayor',
                'isOpen' => true,
                'isClosed' => false,
                'outputSubmitted' => $outputSubmitted,
                'outputSubmittedBy' => $outputSubmittedBy,
                'validationPending' => true,
                'canCloseNow' => false,
                'headline' => $canMayorAct ? "Ready for Mayor's decision" : "Awaiting Mayor's Office decision",
                'reason' => $status === 'for_approval'
                    ? "Requests in the Mayor's Office are finalized using Approve or Disapprove rather than ordinary office closure."
                    : "This request is currently in the Mayor's Office ({$status}). Mayor's Office staff can mark it for review and route it for executive decision or forward it to another office.",
                'nextActor' => $status === 'for_approval' ? 'Municipal Mayor' : "Mayor's Office",
                'recommendedAction' => $canMayorAct
                    ? 'Enter your remarks below and select Approve, Disapprove, or Request Information.'
                    : ($permissions['canTransition']
                        ? 'Click "Mark for Review" and route to "Send to Mayor\'s Office" for executive decision, or forward to the appropriate office.'
                        : "Wait for the Mayor's Office to review or decide on this request. You can record a status note if needed."),
                'blockCode' => 'requires_mayor_approval',
                'overdueNote' => $overdueMessage,
                'latestNote' => $latestNote,
            ];
        }

        if ($activeUsers === 0) {
            return [
                'state' => 'blocked',
                'isOpen' => true,
                'isClosed' => false,
                'outputSubmitted' => $outputSubmitted,
                'outputSubmittedBy' => $outputSubmittedBy,
                'validationPending' => false,
                'canCloseNow' => false,
                'headline' => "Receiving office ({$currentOffice}) has no active user accounts yet",
                'reason' => "{$currentOffice} currently has 0 activated portal accounts, so nobody in that office can open or close this request.",
                'nextActor' => "{$originOffice} (originating office)",
                'recommendedAction' => ($allowedActions['cancel']['allowed'] ?? false)
                    ? 'Withdraw/cancel this request below with a short reason and re-file it to an active receiving office, or record a hold note until accounts are activated.'
                    : "Ask the head of {$originOffice} or the creator to withdraw/cancel this request, or wait until {$currentOffice} activates its accounts.",
                'blockCode' => 'unstaffed_office',
                'overdueNote' => $overdueMessage,
                'latestNote' => $latestNote,
            ];
        }

        if ($currentCode === 'ADMIN' && $activeHeads === 0) {
            return [
                'state' => 'blocked',
                'isOpen' => true,
                'isClosed' => false,
                'outputSubmitted' => $outputSubmitted,
                'outputSubmittedBy' => $outputSubmittedBy,
                'validationPending' => false,
                'canCloseNow' => false,
                'headline' => 'System Administration cannot close operational Work Requests',
                'reason' => 'System Administration holds technical portal access only and has no department head to transition or close operational requests. If you intended the Municipal Administrator\'s Office, re-route to MUNICIPAL_ADMIN.',
                'nextActor' => "{$originOffice} (originating office)",
                'recommendedAction' => ($allowedActions['cancel']['allowed'] ?? false)
                    ? 'Withdraw/cancel this request below with a short note, and submit a new Work Request to Municipal Administrator\'s Office (or the appropriate operational office).'
                    : "Ask the head of {$originOffice} or the creator to withdraw/cancel this request.",
                'blockCode' => 'missing_department_head',
                'overdueNote' => $overdueMessage,
                'latestNote' => $latestNote,
            ];
        }

        if ($status === 'for_acceptance') {
            $isSubmitter = $transaction->output_submitted_by_user_id !== null
                && (int) $transaction->output_submitted_by_user_id === (int) $actor->id;

            if ($pendingAlternateValidator) {
                return [
                    'state' => 'blocked',
                    'isOpen' => true,
                    'isClosed' => false,
                    'outputSubmitted' => true,
                    'outputSubmittedBy' => $outputSubmittedBy,
                    'validationPending' => true,
                    'canCloseNow' => false,
                    'headline' => 'Awaiting alternate validator designation',
                    'reason' => "Output was submitted by {$outputSubmittedBy}, who cannot self-approve their own work. No other eligible validator is currently designated in {$originOffice}.",
                    'nextActor' => "Department Head of {$originOffice}",
                    'recommendedAction' => "Designate an eligible Validation Alternate in {$originOffice} (from the Work Requests page) so they can review and close this request.",
                    'blockCode' => 'missing_alternate_validator',
                    'overdueNote' => $overdueMessage,
                    'latestNote' => $latestNote,
                ];
            }

            if ($isSubmitter) {
                return [
                    'state' => 'awaiting_validation',
                    'isOpen' => true,
                    'isClosed' => false,
                    'outputSubmitted' => true,
                    'outputSubmittedBy' => $outputSubmittedBy,
                    'validationPending' => true,
                    'canCloseNow' => false,
                    'headline' => 'Submitted — awaiting independent validation',
                    'reason' => "You submitted the completed output, so another authorized validator in {$originOffice} must validate and close this Work Request.",
                    'nextActor' => "Department Head or Validation Alternate ({$originOffice})",
                    'recommendedAction' => "Wait for another authorized validator in {$originOffice} to accept and close this request, or record an operational note if extra context is needed.",
                    'blockCode' => 'submitter_cannot_self_validate',
                    'overdueNote' => $overdueMessage,
                    'latestNote' => $latestNote,
                ];
            }

            if (! $n03Ready && $actor->can('close', $transaction)) {
                return [
                    'state' => 'blocked',
                    'isOpen' => true,
                    'isClosed' => false,
                    'outputSubmitted' => true,
                    'outputSubmittedBy' => $outputSubmittedBy,
                    'validationPending' => true,
                    'canCloseNow' => false,
                    'headline' => 'Closure verification service not configured',
                    'reason' => 'You are authorized to close this request, but verified closure custody (N03 namespace/epoch) is not active in this environment.',
                    'nextActor' => 'System Administrator',
                    'recommendedAction' => 'Contact System Administration to verify closure custody configuration.',
                    'blockCode' => 'n03_unconfigured',
                    'overdueNote' => $overdueMessage,
                    'latestNote' => $latestNote,
                ];
            }

            return [
                'state' => 'awaiting_validation',
                'isOpen' => true,
                'isClosed' => false,
                'outputSubmitted' => true,
                'outputSubmittedBy' => $outputSubmittedBy,
                'validationPending' => true,
                'canCloseNow' => false,
                'headline' => "Awaiting validation by {$originOffice}",
                'reason' => "Completed output has been submitted. The head or a designated validation alternate of {$originOffice} must accept and close it or return it for revision.",
                'nextActor' => "Department Head or Validation Alternate ({$originOffice})",
                'recommendedAction' => "Wait for {$originOffice} to validate and close this request.",
                'blockCode' => 'not_validator',
                'overdueNote' => $overdueMessage,
                'latestNote' => $latestNote,
            ];
        }

        if ($allowedActions['submit_output']['allowed'] ?? false) {
            return [
                'state' => 'ready_to_submit_output',
                'isOpen' => true,
                'isClosed' => false,
                'outputSubmitted' => false,
                'outputSubmittedBy' => null,
                'validationPending' => false,
                'canCloseNow' => false,
                'headline' => 'In Review — submit completed output for validation',
                'reason' => $isIntraOffice
                    ? "This same-office assignment closes after completed output is submitted and validated by {$originOffice}."
                    : "This request uses originating-office acceptance: submit your completed output so {$originOffice} can validate and close it.",
                'nextActor' => $transaction->assignedEmployee?->full_name ?: $currentOffice,
                'recommendedAction' => 'Enter a summary of the completed work below (and attach supporting files if any), then click "Submit Completed Output".',
                'blockCode' => 'needs_output_submission',
                'overdueNote' => $overdueMessage,
                'latestNote' => $latestNote,
            ];
        }

        if (in_array($status, ['submitted', 'returned', 'information_requested'], true)) {
            $canStart = (bool) ($allowedActions['mark_review']['allowed'] ?? false);

            return [
                'state' => 'awaiting_review',
                'isOpen' => true,
                'isClosed' => false,
                'outputSubmitted' => false,
                'outputSubmittedBy' => null,
                'validationPending' => false,
                'canCloseNow' => false,
                'headline' => $status === 'information_requested'
                    ? "Waiting for requested information from {$currentOffice}"
                    : ($status === 'returned'
                        ? "Returned to {$currentOffice} for revision"
                        : "Waiting to start review in {$currentOffice}"),
                'reason' => $canStart
                    ? 'Work Requests cannot be closed directly from Submitted/Returned status — start review first so the work is actively tracked.'
                    : "This request is currently with {$currentOffice} and has not been marked In Review yet.",
                'nextActor' => $transaction->assignedEmployee?->full_name
                    ? "{$transaction->assignedEmployee->full_name} ({$currentOffice})"
                    : $currentOffice,
                'recommendedAction' => $canStart
                    ? 'Click "Mark for Review" below to begin working on this request. Once in review, you can complete and close it (or route it onward).'
                    : "Wait for {$currentOffice} to pick up and review this request, or record an operational note below if you have an update.",
                'blockCode' => 'needs_mark_review',
                'overdueNote' => $overdueMessage,
                'latestNote' => $latestNote,
            ];
        }

        // status === 'for_review' and actor cannot close or submit_output directly
        if ($isExecutiveAction) {
            return [
                'state' => 'awaiting_mayor',
                'isOpen' => true,
                'isClosed' => false,
                'outputSubmitted' => false,
                'outputSubmittedBy' => null,
                'validationPending' => false,
                'canCloseNow' => false,
                'headline' => "Requires Mayor's Office approval ({$actionRequired})",
                'reason' => "Work Requests classified as \"{$actionRequired}\" require executive approval and cannot be closed directly by a department.",
                'nextActor' => $currentOffice,
                'recommendedAction' => ($allowedActions['send_to_mayor']['allowed'] ?? false)
                    ? 'Finish your review remarks and click "Send to Mayor\'s Office" for Approve/Disapprove.'
                    : "Wait for {$currentOffice} to forward this request to the Mayor's Office.",
                'blockCode' => 'requires_mayor_approval',
                'overdueNote' => $overdueMessage,
                'latestNote' => $latestNote,
            ];
        }

        if (! $isOrdinaryClosable) {
            return [
                'state' => 'blocked',
                'isOpen' => true,
                'isClosed' => false,
                'outputSubmitted' => false,
                'outputSubmittedBy' => null,
                'validationPending' => false,
                'canCloseNow' => false,
                'headline' => 'Action classification requires executive routing',
                'reason' => 'This request does not have a standard department-closable action label, so direct closure is restricted.',
                'nextActor' => $currentOffice,
                'recommendedAction' => 'Route to the Mayor\'s Office for decision, return to the originating office, or withdraw/cancel if filed in error.',
                'blockCode' => 'ineligible_action_label',
                'overdueNote' => $overdueMessage,
                'latestNote' => $latestNote,
            ];
        }

        if (! $n03Ready && $actor->can('close', $transaction)) {
            return [
                'state' => 'blocked',
                'isOpen' => true,
                'isClosed' => false,
                'outputSubmitted' => false,
                'outputSubmittedBy' => null,
                'validationPending' => false,
                'canCloseNow' => false,
                'headline' => 'Closure verification service not configured',
                'reason' => 'You are authorized to close this request, but verified closure custody (N03 namespace/epoch) is not active in this environment.',
                'nextActor' => 'System Administrator',
                'recommendedAction' => 'Contact System Administration to verify closure custody configuration.',
                'blockCode' => 'n03_unconfigured',
                'overdueNote' => $overdueMessage,
                'latestNote' => $latestNote,
            ];
        }

        if ((int) ($actor->employee?->department_id ?? 0) === (int) $transaction->current_department_id) {
            if (! $isIntraOffice && (int) $transaction->current_department_id === (int) $transaction->origin_department_id) {
                return [
                    'state' => 'blocked',
                    'isOpen' => true,
                    'isClosed' => false,
                    'outputSubmitted' => false,
                    'outputSubmittedBy' => null,
                    'validationPending' => false,
                    'canCloseNow' => false,
                    'headline' => "Returned to originating office ({$originOffice})",
                    'reason' => 'An inter-office request currently back in its originating office cannot be closed directly by the originator without receiving-office handling.',
                    'nextActor' => $originOffice,
                    'recommendedAction' => 'Forward the request back to the receiving office with your update, or withdraw/cancel it below if it is no longer needed.',
                    'blockCode' => 'origin_holding_inter_office',
                    'overdueNote' => $overdueMessage,
                    'latestNote' => $latestNote,
                ];
            }

            return [
                'state' => 'awaiting_validation',
                'isOpen' => true,
                'isClosed' => false,
                'outputSubmitted' => false,
                'outputSubmittedBy' => null,
                'validationPending' => true,
                'canCloseNow' => false,
                'headline' => "In Review — awaiting {$currentOffice} Head to close",
                'reason' => $originAcceptanceEnabled
                    ? "Submit completed output for {$originOffice} validation once the work is finished."
                    : "Only the Department Head of {$currentOffice} can finalize and close this Work Request directly.",
                'nextActor' => "Department Head of {$currentOffice}",
                'recommendedAction' => 'Record a completion or status note below so your Department Head can review and close the request.',
                'blockCode' => 'not_validator',
                'overdueNote' => $overdueMessage,
                'latestNote' => $latestNote,
            ];
        }

        return [
            'state' => 'awaiting_review',
            'isOpen' => true,
            'isClosed' => false,
            'outputSubmitted' => $outputSubmitted,
            'outputSubmittedBy' => $outputSubmittedBy,
            'validationPending' => false,
            'canCloseNow' => false,
            'headline' => "Currently being worked on by {$currentOffice}",
            'reason' => "{$currentOffice} currently holds responsibility for this Work Request. Your office can follow progress here or record a note.",
            'nextActor' => $transaction->assignedEmployee?->full_name
                ? "{$transaction->assignedEmployee->full_name} ({$currentOffice})"
                : $currentOffice,
            'recommendedAction' => ($allowedActions['cancel']['allowed'] ?? false)
                ? "Wait for {$currentOffice} to complete the request, record a status note, or withdraw/cancel if no longer needed."
                : "Wait for {$currentOffice} to complete the request or record a status note if you have additional context.",
            'blockCode' => 'other_office_custody',
            'overdueNote' => $overdueMessage,
            'latestNote' => $latestNote,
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
                'toAssignedEmployee:id,full_name,position_title',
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
                'to_assigned_employee' => $event->toAssignedEmployee ? [
                    'full_name' => $event->toAssignedEmployee->full_name,
                    'position_title' => $event->toAssignedEmployee->position_title,
                ] : null,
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
        } elseif ($transaction->due_at === null) {
            $dueState = 'no_deadline';
        } elseif ($transaction->due_at->isPast()) {
            $dueState = 'overdue';
        } elseif ($transaction->due_at->lessThanOrEqualTo(now()->addDay())) {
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
