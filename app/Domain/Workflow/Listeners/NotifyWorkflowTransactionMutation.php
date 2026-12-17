<?php

namespace App\Domain\Workflow\Listeners;

use App\Domain\Workflow\Events\WorkflowTransactionCreated;
use App\Domain\Workflow\Events\WorkflowTransactionTransitioned;
use App\Domain\Workflow\WorkflowDefinitionResolver;
use App\Models\Department;
use App\Models\Employee;
use App\Models\TransactionEvent;
use App\Models\User;
use App\Models\WorkflowTransaction;
use App\Models\WorkRequestValidationDelegate;
use App\Services\PlatformNotificationService;

final readonly class NotifyWorkflowTransactionMutation
{
    public function __construct(
        private PlatformNotificationService $notifications,
        private WorkflowDefinitionResolver $definitions,
    ) {}

    public function handle(
        WorkflowTransactionCreated|WorkflowTransactionTransitioned $domainEvent,
    ): void {
        $transaction = WorkflowTransaction::query()->findOrFail($domainEvent->transactionId);
        $event = TransactionEvent::query()->findOrFail($domainEvent->transactionEventId);

        if ($domainEvent instanceof WorkflowTransactionCreated) {
            $this->handleCreated($transaction, $event);

            return;
        }

        $this->handleTransitioned($domainEvent, $transaction, $event);
    }

    private function handleCreated(
        WorkflowTransaction $transaction,
        TransactionEvent $event,
    ): void {
        $office = $this->activeOffice($transaction->current_department_id);
        if (! $office) {
            return;
        }

        if ($transaction->isIntraOfficeDirect()) {
            if ($transaction->assigned_employee_id) {
                $this->notifyAssignedEmployee($transaction, $event, (int) $transaction->assigned_employee_id);
            }
            $this->notifyDepartmentHeads(
                $office,
                $transaction,
                $event,
                'Same-office work request issued',
                excludeUserIds: array_filter([
                    (int) $transaction->created_by_user_id,
                    (int) ($transaction->assignedEmployee?->user_id ?? 0),
                ]),
            );

            return;
        }

        $this->notifyOffice($office, $transaction, $event, true);
    }

    private function handleTransitioned(
        WorkflowTransactionTransitioned $domainEvent,
        WorkflowTransaction $transaction,
        TransactionEvent $event,
    ): void {
        $rule = $this->definitions->resolve(
            (string) $transaction->transaction_type,
            (string) ($event->previous_status ?: $transaction->status),
            (string) ($transaction->request_mode ?: WorkflowTransaction::MODE_INTER_OFFICE),
        )->transition($domainEvent->action);

        if ($domainEvent->action === 'acknowledge') {
            $this->notifyAssignmentAcknowledged($transaction, $event, $domainEvent->actorUserId);

            return;
        }

        if ($rule->requiresAssignment && $domainEvent->assignmentEmployeeId) {
            $this->notifyAssignedEmployee($transaction, $event, $domainEvent->assignmentEmployeeId);

            return;
        }

        if ($transaction->isIntraOfficeDirect() && $domainEvent->action === 'submit_output') {
            $office = $this->activeOffice($transaction->current_department_id);
            if ($office) {
                $this->notifyNonSubmittingValidators($office, $transaction, $event, $domainEvent->actorUserId);
            }

            return;
        }

        if ($transaction->isIntraOfficeDirect() && $domainEvent->action === 'return_for_revision') {
            if ($transaction->assigned_employee_id) {
                $this->notifyAssignedEmployee(
                    $transaction,
                    $event,
                    (int) $transaction->assigned_employee_id,
                    title: 'Returned for revision',
                );
            }

            return;
        }

        if ($rule->refreshReceivedAt) {
            $office = $this->activeOffice($transaction->current_department_id);
            if ($office) {
                $this->notifyOffice($office, $transaction, $event);
            }

            return;
        }

        if ($rule->completes) {
            $this->notifyOriginDecision($transaction, $event, $domainEvent->action);
        }
    }

    private function notifyAssignedEmployee(
        WorkflowTransaction $transaction,
        TransactionEvent $event,
        int $assignmentId,
        string $title = 'Work assigned to you',
    ): void {
        $assigned = Employee::query()->with('user')->find($assignmentId);
        if (! $assigned?->user
            || ! $assigned->user->is_active
            || $assigned->user->account_status !== 'active'
            || $assigned->user->suspended_at !== null
            || $assigned->employment_status !== 'active'
            || $assigned->separation_date !== null) {
            return;
        }

        $this->notifications->notifyUser($assigned->user, [
            'event_key' => 'transaction-event-'.$event->id,
            'department_id' => $transaction->current_department_id,
            'source_domain' => 'transaction',
            'source_type' => WorkflowTransaction::class,
            'source_id' => $transaction->id,
            'priority' => 'action_required',
            'title' => $title,
            'message' => $transaction->reference_no.' · '.$transaction->title,
            'action_url' => '/transactions/'.$transaction->id,
        ]);
    }

    private function notifyAssignmentAcknowledged(
        WorkflowTransaction $transaction,
        TransactionEvent $event,
        int $actorUserId,
    ): void {
        $creatorId = (int) ($transaction->created_by_user_id ?? 0);
        if ($creatorId <= 0 || $creatorId === $actorUserId) {
            return;
        }

        $creator = User::query()->with('employee')->find($creatorId);
        if (! $creator
            || ! $creator->is_active
            || $creator->account_status !== 'active'
            || $creator->suspended_at !== null
            || ! $creator->employee
            || $creator->employee->employment_status !== 'active'
            || $creator->employee->separation_date !== null
            || ! $creator->can('view', $transaction)) {
            return;
        }

        $this->notifications->notifyUser($creator, [
            'event_key' => 'transaction-event-'.$event->id,
            'department_id' => $creator->employee->department_id,
            'source_domain' => 'transaction',
            'source_type' => WorkflowTransaction::class,
            'source_id' => $transaction->id,
            'priority' => 'info',
            'title' => 'Assignment acknowledged',
            'message' => $transaction->reference_no.' · '.$transaction->title,
            'action_url' => '/transactions/'.$transaction->id,
        ]);
    }

    /** @param array<int, int> $excludeUserIds */
    private function notifyDepartmentHeads(
        Department $office,
        WorkflowTransaction $transaction,
        TransactionEvent $event,
        string $title,
        array $excludeUserIds = [],
    ): void {
        $heads = User::query()
            ->where('role', 'department_head')
            ->where('is_active', true)
            ->where('account_status', 'active')
            ->whereNull('suspended_at')
            ->when($excludeUserIds !== [], static fn ($q) => $q->whereNotIn('id', $excludeUserIds))
            ->whereHas('employee', static fn ($q) => $q
                ->where('department_id', $office->id)
                ->where('employment_status', 'active')
                ->whereNull('separation_date'))
            ->get();

        foreach ($heads as $head) {
            $this->notifications->notifyUser($head, [
                'event_key' => 'transaction-event-'.$event->id,
                'department_id' => $office->id,
                'source_domain' => 'transaction',
                'source_type' => WorkflowTransaction::class,
                'source_id' => $transaction->id,
                'priority' => $this->notificationPriority($transaction->priority),
                'title' => $title,
                'message' => $transaction->reference_no.' · '.$transaction->title,
                'action_url' => '/transactions/'.$transaction->id,
            ]);
        }
    }

    private function notifyNonSubmittingValidators(
        Department $office,
        WorkflowTransaction $transaction,
        TransactionEvent $event,
        int $submitterUserId,
    ): void {
        $this->notifyDepartmentHeads(
            $office,
            $transaction,
            $event,
            'Output submitted for acceptance',
            excludeUserIds: [$submitterUserId],
        );

        $delegateUserIds = WorkRequestValidationDelegate::query()
            ->active()
            ->where('department_id', $office->id)
            ->where('user_id', '!=', $submitterUserId)
            ->pluck('user_id')
            ->all();

        if ($delegateUserIds === []) {
            return;
        }

        $delegates = User::query()
            ->whereIn('id', $delegateUserIds)
            ->where('is_active', true)
            ->where('account_status', 'active')
            ->whereNull('suspended_at')
            ->whereHas('employee', static fn ($q) => $q
                ->where('department_id', $office->id)
                ->where('employment_status', 'active')
                ->whereNull('separation_date'))
            ->get();

        foreach ($delegates as $delegate) {
            $this->notifications->notifyUser($delegate, [
                'event_key' => 'transaction-event-'.$event->id,
                'department_id' => $office->id,
                'source_domain' => 'transaction',
                'source_type' => WorkflowTransaction::class,
                'source_id' => $transaction->id,
                'priority' => 'action_required',
                'title' => 'Output submitted for acceptance',
                'message' => $transaction->reference_no.' · '.$transaction->title,
                'action_url' => '/transactions/'.$transaction->id,
            ]);
        }
    }

    private function notifyOffice(
        Department $office,
        WorkflowTransaction $transaction,
        TransactionEvent $event,
        bool $initialReceipt = false,
    ): void {
        $this->notifications->notifyDepartment($office, [
            'event_key' => 'transaction-event-'.$event->id,
            'source_domain' => 'transaction',
            'source_type' => WorkflowTransaction::class,
            'source_id' => $transaction->id,
            'priority' => $this->notificationPriority($transaction->priority),
            'title' => $this->officeNotificationTitle($office, $initialReceipt, (string) $event->action),
            'message' => $transaction->reference_no.' · '.$transaction->title,
            'action_url' => '/transactions/'.$transaction->id,
        ]);
    }

    private function notifyOriginDecision(
        WorkflowTransaction $transaction,
        TransactionEvent $event,
        string $action,
    ): void {
        // Non-N03 completion events (e.g. Mayor decisions) must never fan out
        // to all employees in the origin office. No unverified designees exist.
        $office = $this->activeOffice($transaction->origin_department_id);
        $recipient = $transaction->created_by_user_id
            ? User::query()->with('employee')->find($transaction->created_by_user_id)
            : null;
        if (! $office || ! $recipient
            || ! $recipient->is_active
            || $recipient->account_status !== 'active'
            || $recipient->suspended_at !== null
            || ! $recipient->employee
            || (int) $recipient->employee->department_id !== (int) $office->id
            || $recipient->employee->employment_status !== 'active'
            || $recipient->employee->separation_date !== null
            || ! $recipient->can('view', $transaction)) {
            return;
        }

        $this->notifications->notifyUser($recipient, [
            'event_key' => 'transaction-event-'.$event->id,
            'department_id' => $office->id,
            'source_domain' => 'transaction',
            'source_type' => WorkflowTransaction::class,
            'source_id' => $transaction->id,
            'priority' => 'action_required',
            'title' => $this->decisionTitle($action),
            'message' => $transaction->reference_no.' · '.$transaction->title,
            'action_url' => '/transactions/'.$transaction->id,
        ]);
    }

    private function activeOffice(?int $officeId): ?Department
    {
        return $officeId
            ? Department::query()->activeRoutable()->find($officeId)
            : null;
    }

    private function officeNotificationTitle(Department $office, bool $initialReceipt, string $action): string
    {
        if (in_array($office->code, config('workflow.executive_attention_office_codes', []), true)) {
            return 'Executive action required';
        }

        if ($initialReceipt) {
            return 'New transaction received';
        }

        return match ($action) {
            'submit_output' => 'Output submitted for acceptance',
            'return_for_revision' => 'Returned for revision',
            'return_origin' => 'Transaction returned to your office',
            'request_information' => 'Information requested on transaction',
            default => 'Transaction routed to your office',
        };
    }

    private function decisionTitle(string $action): string
    {
        return match ($action) {
            'approve' => 'Transaction approved',
            'disapprove' => 'Transaction disapproved',
            default => 'Transaction completed',
        };
    }

    private function notificationPriority(string $priority): string
    {
        return match ($priority) {
            'urgent' => 'urgent',
            'high' => 'action_required',
            default => 'info',
        };
    }
}
