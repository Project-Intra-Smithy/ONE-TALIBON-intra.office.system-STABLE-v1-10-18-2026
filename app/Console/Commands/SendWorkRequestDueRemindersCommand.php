<?php

namespace App\Console\Commands;

use App\Domain\Workflow\WorkflowDefinitionResolver;
use App\Models\Department;
use App\Models\User;
use App\Models\WorkflowTransaction;
use App\Services\PlatformNotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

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
        $terminalStatuses = array_values((array) config('workflow.default.terminal_statuses', ['approved', 'disapproved', 'closed']));

        $candidates = WorkflowTransaction::query()
            ->whereNotIn('status', $terminalStatuses)
            ->whereNotNull('due_at')
            ->where('due_at', '<=', $dueSoonEnabled ? $dueSoonEnd : $now)
            ->with([
                'currentDepartment:id,code,name,short_name,is_active,is_routable',
                'assignedEmployee.user',
            ])
            ->orderBy('id')
            ->get();

        $dueSoonCount = 0;
        $overdueCount = 0;

        foreach ($candidates as $transaction) {
            if ($definitions->resolve($transaction)->isTerminal($transaction->status)) {
                continue;
            }
            $dueAt = CarbonImmutable::instance($transaction->due_at)->setTimezone($timezone);
            $isOverdue = $dueAt->lt($now);
            if ($isOverdue && ! $overdueEnabled) {
                continue;
            }
            if (! $isOverdue && ! $dueSoonEnabled) {
                continue;
            }
            $dueDateLabel = $dueAt->format('M j, Y');

            $payload = $isOverdue
                ? [
                    'event_key' => sprintf('work-request-reminder-overdue-%d-%s', $transaction->id, $todayKey),
                    'department_id' => $transaction->current_department_id,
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
                    'department_id' => $transaction->current_department_id,
                    'source_domain' => 'transaction',
                    'source_type' => WorkflowTransaction::class,
                    'source_id' => $transaction->id,
                    'priority' => 'high',
                    'title' => 'Work request due soon',
                    'message' => sprintf('%s · %s · target completion %s.', $transaction->reference_no, $transaction->title, $dueDateLabel),
                    'action_url' => '/transactions/'.$transaction->id,
                ];

            $delivered = 0;
            $assignedUser = $transaction->assignedEmployee?->user;
            if ($assignedUser !== null) {
                $record = $notifications->notifyUser($assignedUser, $payload);
                if ($record !== null) {
                    if ($record->wasRecentlyCreated) {
                        $delivered = 1;
                    }
                } elseif ($transaction->currentDepartment !== null) {
                    $delivered = $this->notifyDepartmentFresh($notifications, $transaction->currentDepartment, $payload, $unassignedAudience);
                }
            } elseif ($transaction->currentDepartment !== null) {
                $delivered = $this->notifyDepartmentFresh($notifications, $transaction->currentDepartment, $payload, $unassignedAudience);
            }

            if ($isOverdue) {
                $overdueCount += $delivered;
            } else {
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

    /** @param array<string, mixed> $payload */
    private function notifyDepartmentFresh(
        PlatformNotificationService $notifications,
        Department $department,
        array $payload,
        string $audience,
    ): int {
        if (! $department->is_active || ! $department->is_routable || $audience === 'none') {
            return 0;
        }

        $recipients = User::query()
            ->where('is_active', true)
            ->where('account_status', 'active')
            ->whereNull('suspended_at')
            ->when($audience === 'department_heads', fn ($query) => $query->where('role', 'department_head'))
            ->whereHas('employee', fn ($query) => $query
                ->where('department_id', $department->id)
                ->where('employment_status', 'active')
                ->whereNull('separation_date'))
            ->with('employee:id,user_id,department_id')
            ->get();

        $created = 0;
        foreach ($recipients as $recipient) {
            $record = $notifications->notifyUser($recipient, [...$payload, 'department_id' => $department->id]);
            if ($record?->wasRecentlyCreated) {
                $created++;
            }
        }

        return $created;
    }
}
