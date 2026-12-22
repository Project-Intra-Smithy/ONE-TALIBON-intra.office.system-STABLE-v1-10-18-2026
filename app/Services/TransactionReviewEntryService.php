<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Document;
use App\Models\TransactionReviewEntry;
use App\Models\User;
use App\Models\WorkflowTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class TransactionReviewEntryService
{
    public function __construct(
        private readonly DocumentEvidenceQuery $evidence,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Append a structured technical finding or recommendation to an active
     * transaction under row-level locking for concurrency-safe numbering.
     *
     * @param  array{entry_type:string, content:string, proposed_next_target?:?string, document_public_id?:?string}  $data
     */
    public function record(User $actor, WorkflowTransaction $transaction, array $data): TransactionReviewEntry
    {
        Gate::forUser($actor)->authorize('recordReviewEntry', $transaction);

        $actor->loadMissing('employee');
        $departmentId = $actor->employee?->department_id ? (int) $actor->employee->department_id : null;
        if ($departmentId === null) {
            throw ValidationException::withMessages([
                'content' => 'An active employee department assignment is required to record technical review entries.',
            ]);
        }

        return DB::transaction(function () use ($actor, $transaction, $data, $departmentId): TransactionReviewEntry {
            $locked = WorkflowTransaction::query()
                ->lockForUpdate()
                ->findOrFail($transaction->id);

            Gate::forUser($actor)->authorize('recordReviewEntry', $locked);

            $terminalStatuses = (array) config('workflow.default.terminal_statuses', [
                'approved', 'disapproved', 'closed', 'cancelled',
            ]);
            if (in_array($locked->status, $terminalStatuses, true)) {
                throw ValidationException::withMessages([
                    'content' => 'Technical review entries cannot be added after a transaction is finalized.',
                ]);
            }

            $entryType = (string) $data['entry_type'];
            $content = trim((string) $data['content']);
            if ($content === '') {
                throw ValidationException::withMessages([
                    'content' => 'Enter substantive review content.',
                ]);
            }

            $proposedNextTarget = $entryType === TransactionReviewEntry::TYPE_RECOMMENDATION
                && isset($data['proposed_next_target'])
                && is_string($data['proposed_next_target'])
                && trim($data['proposed_next_target']) !== ''
                ? trim($data['proposed_next_target'])
                : null;

            $documentId = null;
            if (! empty($data['document_public_id']) && is_string($data['document_public_id'])) {
                $documentId = $this->resolveAuthorizedDocumentId($locked, $data['document_public_id']);
            }

            $nextNumber = ((int) TransactionReviewEntry::query()
                ->where('transaction_id', $locked->id)
                ->where('entry_type', $entryType)
                ->max('entry_number')) + 1;

            $entry = TransactionReviewEntry::query()->create([
                'transaction_id' => $locked->id,
                'entry_type' => $entryType,
                'entry_number' => $nextNumber,
                'content' => $content,
                'proposed_next_target' => $proposedNextTarget,
                'document_id' => $documentId,
                'actor_user_id' => $actor->id,
                'department_id' => $departmentId,
                'actor_position_title' => $actor->employee?->position_title,
                'created_at' => now(),
            ]);

            $label = $entryType === TransactionReviewEntry::TYPE_FINDING ? 'finding' : 'recommendation';
            $this->audit->record(
                $actor,
                'transaction.review_entry_recorded',
                sprintf(
                    'Recorded technical %s #%d on %s.',
                    $label,
                    $nextNumber,
                    (string) $locked->reference_no,
                ),
                entityType: WorkflowTransaction::class,
                entityId: $locked->id,
            );

            return $entry;
        });
    }

    private function resolveAuthorizedDocumentId(WorkflowTransaction $transaction, string $publicId): int
    {
        $visible = $this->evidence->forTransaction($transaction);
        $allowedPublicIds = [];
        foreach ($visible['record'] as $item) {
            if (isset($item['publicId'])) {
                $allowedPublicIds[] = (string) $item['publicId'];
            }
        }
        foreach ($visible['events'] as $items) {
            foreach ($items as $item) {
                if (isset($item['publicId'])) {
                    $allowedPublicIds[] = (string) $item['publicId'];
                }
            }
        }

        if (! in_array($publicId, $allowedPublicIds, true)) {
            throw ValidationException::withMessages([
                'document_public_id' => 'Select a supporting document already attached to this transaction.',
            ]);
        }

        $document = Document::query()->where('public_id', $publicId)->first();
        if (! $document instanceof Document) {
            throw ValidationException::withMessages([
                'document_public_id' => 'The selected supporting document could not be found.',
            ]);
        }

        return (int) $document->id;
    }
}
