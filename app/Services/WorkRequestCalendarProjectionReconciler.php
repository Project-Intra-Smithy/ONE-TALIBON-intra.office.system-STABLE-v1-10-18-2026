<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Workflow\WorkflowDefinitionResolver;
use App\Models\CalendarEvent;
use App\Models\WorkflowTransaction;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reconciles Work Request deadline Calendar projections against authoritative
 * transaction state. Ensures post-N03-closure Calendar failures never mask a
 * committed custody closure and can always be recovered idempotently from
 * durable PostgreSQL state.
 */
final class WorkRequestCalendarProjectionReconciler
{
    public function __construct(
        private readonly CalendarService $calendar,
        private readonly WorkflowDefinitionResolver $definitions,
    ) {}

    /**
     * Best-effort synchronous sync immediately after an authoritative N03
     * closure has already committed. Never throws so the caller always receives
     * the accurate closure outcome; any failure remains durably recoverable via
     * reconcilePending().
     */
    public function syncAfterClosure(WorkflowTransaction $transaction): bool
    {
        try {
            $this->reconcileTransaction($transaction);

            return true;
        } catch (Throwable $exception) {
            Log::warning('Work request N03 closure committed, but Calendar deadline projection sync failed; durable reconciliation required.', [
                'transaction_id' => $transaction->id,
                'reference_no' => $transaction->reference_no,
                'exception_class' => $exception::class,
            ]);

            return false;
        }
    }

    /**
     * Idempotently reconciles one Work Request's deadline Calendar projection.
     * Returns true when a missing or drifted Calendar event was written, or
     * false when no due date exists or the projection is already current.
     */
    public function reconcileTransaction(WorkflowTransaction $transaction): bool
    {
        if (! $transaction->due_at) {
            return false;
        }

        $transaction->loadMissing('assignedEmployee:id,user_id');

        $eventKey = 'transaction-due-'.$transaction->id;
        $terminal = $this->definitions->resolve($transaction)->isTerminal($transaction->status);
        $expectedStatus = $terminal ? 'completed' : 'scheduled';
        $expectedTitle = $transaction->reference_no.' due · '.$transaction->title;
        $expectedUserId = $transaction->assignedEmployee?->user_id !== null
            ? (int) $transaction->assignedEmployee->user_id
            : null;

        $existing = CalendarEvent::query()
            ->where('event_key', $eventKey)
            ->first();

        if ($existing instanceof CalendarEvent && $this->isInSync(
            $existing,
            $transaction,
            $expectedStatus,
            $expectedTitle,
            $expectedUserId,
        )) {
            return false;
        }

        $this->calendar->syncTransactionDue($transaction);

        return true;
    }

    /**
     * Scans durably committed terminal Work Requests with a due date whose
     * Calendar deadline projection is missing or drifted, and reconciles each
     * idempotently without aborting the batch on single-row failures.
     *
     * @return array{checked: int, reconciled: int, failed: int}
     */
    public function reconcilePending(int $limit = 200): array
    {
        $boundedLimit = max(1, min($limit, 1000));
        $terminalStatuses = array_values((array) config('workflow.default.terminal_statuses', [
            'approved',
            'disapproved',
            'closed',
        ]));

        $candidates = WorkflowTransaction::query()
            ->select('transactions.*')
            ->leftJoin('calendar_events', function ($join): void {
                $join->on('calendar_events.event_key', '=', DB::raw("'transaction-due-' || transactions.id::text"));
            })
            ->whereNotNull('transactions.due_at')
            ->whereIn('transactions.status', $terminalStatuses)
            ->where(function ($query): void {
                $query->whereNull('calendar_events.id')
                    ->orWhereRaw("calendar_events.status IS DISTINCT FROM 'completed'")
                    ->orWhereRaw('calendar_events.department_id IS DISTINCT FROM transactions.current_department_id');
            })
            ->orderBy('transactions.id')
            ->limit($boundedLimit)
            ->with('assignedEmployee:id,user_id')
            ->get();

        $checked = 0;
        $reconciled = 0;
        $failed = 0;

        foreach ($candidates as $transaction) {
            $checked++;

            try {
                if ($this->reconcileTransaction($transaction)) {
                    $reconciled++;
                }
            } catch (Throwable $exception) {
                $failed++;
                Log::warning('Work request Calendar deadline projection reconciliation failed for transaction.', [
                    'transaction_id' => $transaction->id,
                    'reference_no' => $transaction->reference_no,
                    'exception_class' => $exception::class,
                ]);
            }
        }

        return [
            'checked' => $checked,
            'reconciled' => $reconciled,
            'failed' => $failed,
        ];
    }

    private function isInSync(
        CalendarEvent $existing,
        WorkflowTransaction $transaction,
        string $expectedStatus,
        string $expectedTitle,
        ?int $expectedUserId,
    ): bool {
        $existingStartsAt = $existing->starts_at instanceof CarbonInterface
            ? $existing->starts_at->getTimestamp()
            : null;
        $transactionDueAt = $transaction->due_at instanceof CarbonInterface
            ? $transaction->due_at->getTimestamp()
            : null;

        return $existing->status === $expectedStatus
            && (int) $existing->department_id === (int) $transaction->current_department_id
            && ($existing->user_id !== null ? (int) $existing->user_id : null) === $expectedUserId
            && $existing->title === $expectedTitle
            && $existing->priority === $transaction->priority
            && $existingStartsAt === $transactionDueAt;
    }
}
