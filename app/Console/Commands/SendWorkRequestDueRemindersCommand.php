<?php

namespace App\Console\Commands;

use App\Domain\Workflow\WorkflowDefinitionResolver;
use App\Models\Department;
use App\Models\User;
use App\Models\WorkflowTransaction;
use App\Services\PlatformNotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final class SendWorkRequestDueRemindersCommand extends Command
{
    protected $signature = 'work-requests:send-due-reminders';

    protected $description = 'Send idempotent in-app due-soon and overdue reminders to currently authorized work-request holders';

    public function handle(
        PlatformNotificationService $notifications,
        WorkflowDefinitionResolver $definitions,
    ): int {
        if (! config('workflow.reminders.enabled', true)) {
            $this->info('Work request reminders are disabled.');

            return self::SUCCESS;
        }

        $dueSoonEnabled = (bool) config('workflow.reminders.due_soon_enabled', true);
        $overdueEnabled = (bool) config('workflow.reminders.overdue_enabled', true);
        if (! $dueSoonEnabled && ! $overdueEnabled) {
            $this->info('Work request reminder windows are disabled.');

            return self::SUCCESS;
        }

        $timezone = (string) config('app.timezone', 'Asia/Manila');
        $now = CarbonImmutable::now($timezone);
        $dueSoonHours = max(1, (int) config('workflow.reminders.due_soon_hours', 24));
        $dueSoonEnd = $now->addHours($dueSoonHours);
        $todayKey = $now->toDateString();
        $unassignedAudience = (string) config('workflow.reminders.unassigned_audience', 'department_all');
        $includeHeadsOnOverdue = (bool) config('workflow.reminders.overdue_include_department_heads', true);
        $terminalStatuses = array_values((array) config('workflow.default.terminal_statuses', ['approved', 'disapproved', 'closed']));

        $candidateIds = WorkflowTransaction::query()
            ->whereNotIn('status', $terminalStatuses)
            ->whereNotNull('due_at')
            ->where('due_at', '<=', $dueSoonEnabled ? $dueSoonEnd : $now)
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $dueSoonCount = 0;
        $overdueCount = 0;

        foreach ($candidateIds as $candidateId) {
            [$kind, $delivered] = $this->deliverForTransaction(
                transactionId: (int) $candidateId,
                notifications: $notifications,
                definitions: $definitions,
                timezone: $timezone,
                now: $now,
                dueSoonEnd: $dueSoonEnd,
                todayKey: $todayKey,
                dueSoonEnabled: $dueSoonEnabled,
                overdueEnabled: $overdueEnabled,
                includeHeadsOnOverdue: $includeHeadsOnOverdue,
                unassignedAudience: $unassignedAudience,
            );

            if ($kind === 'overdue') {
                $overdueCount += $delivered;
            } elseif ($kind === 'due_soon') {
                $dueSoonCount += $delivered;
            }
        }

        $this->info(sprintf(
            'Work request reminders processed (%s): %d due-soon, %d overdue delivered.',
            $timezone,
            $dueSoonCount,
            $overdueCount,
        ));

        return self::SUCCESS;
    }

    /**
     * Re-verify transaction state, office custody, and recipient eligibility
     * under a row lock at delivery time so concurrent reassignments, forwards,
     * closures, or account suspensions cannot leak stale reminders.
     *
     * @return array{0: 'none'|'due_soon'|'overdue', 1: int}
     */
    private function deliverForTransaction(
        int $transactionId,
        PlatformNotificationService $notifications,
        WorkflowDefinitionResolver $definitions,
        string $timezone,
        CarbonImmutable $now,
        CarbonImmutable $dueSoonEnd,
        string $todayKey,
        bool $dueSoonEnabled,
        bool $overdueEnabled,
        bool $includeHeadsOnOverdue,
        string $unassignedAudience,
    ): array {
        return DB::transaction(function () use (
            $transactionId,
            $notifications,
            $definitions,
            $timezone,
            $now,
            $dueSoonEnd,
            $todayKey,
            $dueSoonEnabled,
            $overdueEnabled,
            $includeHeadsOnOverdue,
            $unassignedAudience,
        ): array {
            $transaction = WorkflowTransaction::query()
                ->whereKey($transactionId)
                ->lockForUpdate()
                ->with([
                    'currentDepartment:id,code,name,short_name,is_active,is_routable',
                    'assignedEmployee.user',
                ])
                ->first();

            if ($transaction === null || $transaction->due_at === null) {
                return ['none', 0];
            }

            if ($definitions->resolve($transaction)->isTerminal($transaction->status)) {
                return ['none', 0];
            }

            $department = $transaction->currentDepartment;
            if (! $department instanceof Department || ! $department->is_active || ! $department->is_routable) {
                return ['none', 0];
            }

            $dueAt = CarbonImmutable::instance($transaction->due_at)->setTimezone($timezone);
            $isOverdue = $dueAt->lt($now);
            if ($isOverdue && ! $overdueEnabled) {
                return ['none', 0];
            }
            if (! $isOverdue && (! $dueSoonEnabled || $dueAt->gt($dueSoonEnd))) {
                return ['none', 0];
            }

            $dueDateLabel = $dueAt->format('M j, Y');
            $payload = $isOverdue
                ? [
                    'event_key' => sprintf('work-request-reminder-overdue-%d-%s', $transaction->id, $todayKey),
                    'department_id' => $department->id,
                    'source_domain' => 'transaction',
                    'source_type' => WorkflowTransaction::class,
                    'source_id' => $transaction->id,
                    'priority' => 'action_required',
                    'title' => 'Overdue work request reminder',
                    'message' => sprintf('%s · %s · target completion %s has passed.', $transaction->reference_no, $transaction->title, $dueDateLabel),
                    'action_url' => '/transactions/'.$transaction->id,
                ]
                : [
                    'event_key' => sprintf('work-request-reminder-due-soon-%d-%s', $transaction->id, $dueAt->toDateString()),
                    'department_id' => $department->id,
                    'source_domain' => 'transaction',
                    'source_type' => WorkflowTransaction::class,
                    'source_id' => $transaction->id,
                    'priority' => 'high',
                    'title' => 'Work request due soon',
                    'message' => sprintf('%s · %s · target completion %s.', $transaction->reference_no, $transaction->title, $dueDateLabel),
                    'action_url' => '/transactions/'.$transaction->id,
                ];

            $recipients = $this->resolveEligibleRecipients(
                transaction: $transaction,
                department: $department,
                isOverdue: $isOverdue,
                includeHeadsOnOverdue: $includeHeadsOnOverdue,
                unassignedAudience: $unassignedAudience,
            );

            $delivered = 0;
            foreach ($recipients as $recipient) {
                $record = $notifications->notifyUser($recipient, $payload);
                if ($record?->wasRecentlyCreated) {
                    $delivered++;
                }
            }

            return [$isOverdue ? 'overdue' : 'due_soon', $delivered];
        }, attempts: 3);
    }

    /**
     * Resolve current-office eligible recipients, deduplicated by user ID.
     * D04 overdue audience: eligible assignee PLUS eligible current office head(s).
     *
     * @return array<int, User>
     */
    private function resolveEligibleRecipients(
        WorkflowTransaction $transaction,
        Department $department,
        bool $isOverdue,
        bool $includeHeadsOnOverdue,
        string $unassignedAudience,
    ): array {
        $recipients = [];

        $employee = $transaction->assignedEmployee;
        $assignedUser = $employee?->user;
        if ($employee !== null
            && $assignedUser instanceof User
            && (int) $employee->department_id === (int) $department->id
            && $employee->employment_status === 'active'
            && $employee->separation_date === null
            && $assignedUser->is_active
            && $assignedUser->account_status === 'active'
            && $assignedUser->suspended_at === null) {
            $recipients[(int) $assignedUser->id] = $assignedUser;
        }

        if ($isOverdue && $includeHeadsOnOverdue && ($recipients !== [] || $unassignedAudience !== 'none')) {
            foreach ($this->eligibleDepartmentUsers($department, onlyHeads: true) as $head) {
                $recipients[(int) $head->id] = $head;
            }
        }

        if ($recipients === [] && $unassignedAudience !== 'none') {
            $onlyHeads = $unassignedAudience === 'department_heads';
            foreach ($this->eligibleDepartmentUsers($department, onlyHeads: $onlyHeads) as $member) {
                $recipients[(int) $member->id] = $member;
            }
        }

        return $recipients;
    }

    /** @return Collection<int, User> */
    private function eligibleDepartmentUsers(Department $department, bool $onlyHeads)
    {
        return User::query()
            ->where('is_active', true)
            ->where('account_status', 'active')
            ->whereNull('suspended_at')
            ->when($onlyHeads, fn ($query) => $query->where('role', 'department_head'))
            ->whereHas('employee', fn ($query) => $query
                ->where('department_id', $department->id)
                ->where('employment_status', 'active')
                ->whereNull('separation_date'))
            ->with('employee:id,user_id,department_id')
            ->orderBy('id')
            ->get();
    }
}
