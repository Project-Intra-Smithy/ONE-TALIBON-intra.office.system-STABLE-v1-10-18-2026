<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CorrespondenceRecord;
use App\Models\Department;
use App\Models\TransactionEvent;
use App\Models\TransactionReviewEntry;
use App\Models\User;
use App\Models\WorkflowTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Authoritative read-side DRRAS (Document Routing, Review and Action Slip)
 * presentation contract for ONE TALIBON transactions.
 *
 * Derives institutional header, identification, descriptive routing purposes,
 * executed custody-hop routing table, structured technical review entries, and
 * attributable sign-off disposition strictly from persisted records without
 * fabricating timestamps, signatures, or approvals.
 */
final class TransactionSlipPresenter
{
    private const CUSTODY_MOVING_ACTIONS = [
        'submitted',
        'forward',
        'send_to_mayor',
        'return_origin',
        'request_information',
        'submit_output',
        'return_for_revision',
    ];

    private const TERMINAL_ACTIONS = [
        'close',
        'approve',
        'disapprove',
        'cancel',
    ];

    public function __construct(
        private readonly CorrespondenceAccessDecider $correspondenceAccess,
    ) {}

    /**
     * @param  array{record:array<int,array<string,mixed>>,events:array<string,array<int,array<string,mixed>>>}  $evidence
     * @return array<string, mixed>
     */
    public function present(User $actor, WorkflowTransaction $transaction, array $evidence): array
    {
        $transaction->loadMissing([
            'originDepartment:id,code,name,short_name',
            'currentDepartment:id,code,name,short_name',
            'creator:id,name',
            'creator.employee:id,user_id,position_title,department_id',
            'assignedEmployee:id,employee_number,full_name,department_id,position_title',
            'events.actor:id,name',
            'events.actor.employee:id,user_id,position_title,department_id',
            'events.actor.employee.department:id,code,name,short_name',
            'events.fromDepartment:id,code,name,short_name',
            'events.toDepartment:id,code,name,short_name',
            'events.toAssignedEmployee:id,full_name,position_title',
            'reviewEntries.actor:id,name',
            'reviewEntries.department:id,code,name,short_name',
            'reviewEntries.document:id,public_id,title,original_name',
        ]);

        // Query linked correspondence separately with full authorization metadata
        // and gate strictly through CorrespondenceAccessDecider::canView() so
        // confidential/restricted sender PII or references never leak to actors
        // who only hold WorkflowTransaction visibility.
        $rawCorrespondence = $transaction->correspondenceRecord()
            ->with('receivingDepartment:id,code,name,short_name')
            ->first([
                'id',
                'public_id',
                'classification',
                'lifecycle_state',
                'external_reference_no',
                'municipal_reference_no',
                'sender_name',
                'sender_organization',
                'sender_contact',
                'received_at',
                'receiving_department_id',
                'workflow_transaction_id',
            ]);

        $correspondence = ($rawCorrespondence !== null && $this->correspondenceAccess->canView($actor, $rawCorrespondence))
            ? $rawCorrespondence
            : null;
        $direction = $transaction->routing_direction;
        $responsibleOffice = $this->resolveHeaderOffice($transaction, $correspondence, $direction);

        $priorityLabels = (array) config('work_requests.priority_labels', [
            'normal' => 'Routine',
            'high' => 'Urgent',
            'urgent' => 'Immediate',
        ]);
        $directionLabels = (array) config('work_requests.directions', [
            'incoming' => 'Incoming',
            'internal' => 'Internal',
            'outgoing' => 'Outgoing',
        ]);
        $purposeOptions = (array) config('work_requests.routing_purposes', []);

        $uniqueEvidence = $this->uniqueEvidenceList($evidence);
        $allowedDocPublicIds = array_column($uniqueEvidence, 'publicId');

        $systemReference = (string) $transaction->reference_no;
        $sourceDocNo = $transaction->source_document_no
            ?: $correspondence?->municipal_reference_no
            ?: $correspondence?->external_reference_no;
        $documentNo = $sourceDocNo ?: $systemReference;

        if ($transaction->document_received_at !== null) {
            $dateReceived = $transaction->document_received_at;
            $dateReceivedHasTime = $this->hasExplicitTimeOfDay($dateReceived);
        } elseif ($correspondence?->received_at !== null) {
            $dateReceived = $correspondence->received_at;
            $dateReceivedHasTime = $this->hasExplicitTimeOfDay($dateReceived);
        } else {
            $dateReceived = $transaction->created_at;
            $dateReceivedHasTime = $dateReceived !== null;
        }
        $dateReceivedNote = $transaction->received_date_note
            ?: ($correspondence !== null ? 'Recorded on linked incoming correspondence' : null);

        [$senderLabel, $senderIsExternal, $contactInfo] = $this->resolveSenderAndContact($transaction, $correspondence);

        $routingRows = $this->buildRoutingRows(
            $transaction,
            $correspondence,
            $senderLabel,
            $senderIsExternal,
            $evidence['events'],
        );

        $reviewEntries = $transaction->reviewEntries;
        $findings = $reviewEntries
            ->where('entry_type', TransactionReviewEntry::TYPE_FINDING)
            ->values()
            ->map(fn (TransactionReviewEntry $entry): array => $this->formatReviewEntry($entry, $allowedDocPublicIds))
            ->all();
        $recommendations = $reviewEntries
            ->where('entry_type', TransactionReviewEntry::TYPE_RECOMMENDATION)
            ->values()
            ->map(fn (TransactionReviewEntry $entry): array => $this->formatReviewEntry($entry, $allowedDocPublicIds))
            ->all();

        $disposition = $this->buildDisposition($transaction, $reviewEntries);

        return [
            'institutionalHeader' => [
                'republic' => 'Republic of the Philippines',
                'province' => 'PROVINCE OF BOHOL',
                'municipality' => 'MUNICIPALITY OF TALIBON',
                'officeName' => $responsibleOffice?->name ?? 'Office of the Municipality of Talibon',
                'officeShortName' => $responsibleOffice?->short_name ?? $responsibleOffice?->name,
                'officeCode' => $responsibleOffice?->code,
                'documentTitle' => 'DOCUMENT ROUTING, REVIEW AND ACTION SLIP',
            ],
            'identification' => [
                'systemReference' => $systemReference,
                'documentNo' => $documentNo,
                'sourceDocumentNo' => $sourceDocNo,
                'hasDistinctSourceDocumentNo' => $sourceDocNo !== null && $sourceDocNo !== $systemReference,
                'dateReceived' => $dateReceived?->toIso8601String(),
                'dateReceivedHasTime' => $dateReceivedHasTime,
                'dateReceivedNote' => $dateReceivedNote,
                'senderLabel' => $senderLabel,
                'senderIsExternal' => $senderIsExternal,
                'contactInfo' => $contactInfo,
                'subject' => (string) $transaction->title,
                'description' => $transaction->description,
                'digitalAttachmentCount' => count($uniqueEvidence),
                'physicalAttachmentsNote' => $transaction->physical_attachments_note,
                'addresseeOffice' => $transaction->currentDepartment?->name ?? 'Unassigned',
                'addresseeShortName' => $transaction->currentDepartment?->short_name ?? $transaction->currentDepartment?->name,
                'addresseeCode' => $transaction->currentDepartment?->code,
                'assignedTo' => $transaction->assignedEmployee ? [
                    'name' => $transaction->assignedEmployee->full_name,
                    'position' => $transaction->assignedEmployee->position_title,
                ] : null,
                'dueAt' => $transaction->due_at?->toIso8601String(),
                'deadlineMode' => $transaction->deadline_mode,
                'dueStatusText' => $this->dueStatusText($transaction),
                'priority' => [
                    'value' => (string) $transaction->priority,
                    'label' => $priorityLabels[$transaction->priority] ?? ucfirst((string) $transaction->priority),
                ],
                'classification' => [
                    'value' => $direction,
                    'label' => $direction !== null ? ($directionLabels[$direction] ?? ucfirst($direction)) : 'Not recorded',
                ],
            ],
            'routingPurposes' => [
                'executableAction' => $transaction->action_required,
                'selected' => is_array($transaction->routing_purposes) ? array_values($transaction->routing_purposes) : [],
                'otherText' => $transaction->routing_purpose_other,
                'options' => collect($purposeOptions)
                    ->map(static fn (string $label, string $key): array => ['key' => $key, 'label' => $label])
                    ->values()
                    ->all(),
            ],
            'routingRows' => $routingRows,
            'technicalReview' => [
                'findings' => $findings,
                'recommendations' => $recommendations,
                'hasEntries' => $findings !== [] || $recommendations !== [],
                'linkableDocuments' => array_map(static fn (array $item): array => [
                    'publicId' => $item['publicId'],
                    'name' => $item['name'],
                ], $uniqueEvidence),
            ],
            'disposition' => $disposition,
        ];
    }

    private function resolveHeaderOffice(
        WorkflowTransaction $transaction,
        ?CorrespondenceRecord $correspondence,
        ?string $direction,
    ): ?Department {
        if ($direction === WorkflowTransaction::DIRECTION_INCOMING) {
            return $correspondence?->receivingDepartment
                ?? $transaction->currentDepartment
                ?? $transaction->originDepartment;
        }

        return $transaction->originDepartment ?? $transaction->currentDepartment;
    }

    /** @return array{0: string, 1: bool, 2: ?string} */
    private function resolveSenderAndContact(
        WorkflowTransaction $transaction,
        ?CorrespondenceRecord $correspondence,
    ): array {
        if ($correspondence !== null) {
            $senderParts = array_filter([
                $correspondence->sender_organization,
                $correspondence->sender_name,
            ], static fn (?string $v): bool => $v !== null && trim($v) !== '');
            $senderLabel = $senderParts !== [] ? implode(' — ', $senderParts) : ($transaction->originDepartment?->name ?? 'External Sender');

            return [$senderLabel, true, $this->formatCorrespondenceContact($correspondence->sender_contact)];
        }

        $externalParts = array_filter([
            $transaction->external_sender_organization,
            $transaction->external_sender_name,
        ], static fn (?string $v): bool => $v !== null && trim($v) !== '');

        if ($externalParts !== []) {
            return [implode(' — ', $externalParts), true, $transaction->external_sender_contact];
        }

        $originOffice = $transaction->originDepartment?->name ?? 'Municipal Office';
        $creatorName = $transaction->creator?->name;

        return [
            $creatorName ? "{$originOffice} ({$creatorName})" : $originOffice,
            false,
            null,
        ];
    }

    private function formatCorrespondenceContact(mixed $contact): ?string
    {
        if (is_string($contact) && trim($contact) !== '') {
            return trim($contact);
        }

        if (! is_array($contact)) {
            return null;
        }

        $parts = [];
        foreach (['phone', 'mobile', 'telephone', 'contact_number', 'email'] as $key) {
            if (isset($contact[$key]) && is_string($contact[$key]) && trim($contact[$key]) !== '') {
                $parts[] = trim($contact[$key]);
            }
        }
        if ($parts === []) {
            foreach ($contact as $value) {
                if (is_string($value) && trim($value) !== '') {
                    $parts[] = trim($value);
                }
            }
        }

        return $parts !== [] ? implode(' / ', array_unique($parts)) : null;
    }

    /**
     * Build authoritative executed custody-hop rows from transaction_events.
     * Never fabricates receipt/release timestamps or inserts planned hops.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $eventEvidence
     * @return array<int, array<string, mixed>>
     */
    private function buildRoutingRows(
        WorkflowTransaction $transaction,
        ?CorrespondenceRecord $correspondence,
        string $senderLabel,
        bool $senderIsExternal,
        array $eventEvidence,
    ): array {
        $events = $transaction->events->sortBy([
            ['created_at', 'asc'],
            ['id', 'asc'],
        ])->values();

        if ($events->isEmpty()) {
            return [];
        }

        $rows = [];
        $activeRowIndex = null;

        foreach ($events as $index => $event) {
            $action = (string) $event->action;
            $isCustodyMove = in_array($action, self::CUSTODY_MOVING_ACTIONS, true);
            $isTerminal = in_array($action, self::TERMINAL_ACTIONS, true);
            $actor = $event->actor;
            $actorName = $actor?->name ?? 'System';
            $actorInitials = $this->initials($actorName);
            $actorPosition = $actor?->employee?->position_title;
            $docsCount = count($eventEvidence[(string) $event->id] ?? []);

            if ($isCustodyMove || $activeRowIndex === null) {
                // Close previous open custody hop's released timestamp truthfully
                // only when this new custody-moving event leaves the previous office.
                if ($activeRowIndex !== null && $rows[$activeRowIndex]['releasedAt'] === null) {
                    $rows[$activeRowIndex]['releasedAt'] = $event->created_at?->toIso8601String();
                }

                $isInitialIncoming = $index === 0
                    && $action === 'submitted'
                    && $senderIsExternal;

                $fromLabel = $isInitialIncoming
                    ? $senderLabel
                    : ($event->fromDepartment?->short_name ?? $event->fromDepartment?->name ?? 'Origin');

                $toOffice = $event->toDepartment?->short_name ?? $event->toDepartment?->name ?? 'Receiving Office';
                $toAssignee = $event->toAssignedEmployee?->full_name;
                $toLabel = $toAssignee ? "{$toOffice} ({$toAssignee})" : $toOffice;

                if ($isInitialIncoming && $transaction->document_received_at !== null) {
                    $receivedAt = $transaction->document_received_at;
                    $receivedAtHasTime = $this->hasExplicitTimeOfDay($receivedAt);
                } elseif ($isInitialIncoming && $correspondence?->received_at !== null) {
                    $receivedAt = $correspondence->received_at;
                    $receivedAtHasTime = $this->hasExplicitTimeOfDay($receivedAt);
                } else {
                    $receivedAt = $event->created_at;
                    $receivedAtHasTime = $receivedAt !== null;
                }

                $rows[] = [
                    'id' => (int) $event->id,
                    'from' => $fromLabel,
                    'receivedAt' => $receivedAt?->toIso8601String(),
                    'receivedAtHasTime' => $receivedAtHasTime,
                    'to' => $toLabel,
                    'releasedAt' => $isTerminal ? $event->created_at?->toIso8601String() : null,
                    'action' => $action,
                    'status' => $event->new_status,
                    'remarks' => $event->remarks,
                    'actorName' => $actorName,
                    'actorInitials' => $actorInitials,
                    'actorPosition' => $actorPosition,
                    'evidenceCount' => $docsCount,
                    'inOfficeActions' => [],
                ];
                $activeRowIndex = count($rows) - 1;

                continue;
            }

            // In-office non-custody action (assign, acknowledge, mark_review, recommend, record_note)
            // or terminal action (close, approve, disapprove, cancel) within the current office hop.
            $rows[$activeRowIndex]['inOfficeActions'][] = [
                'id' => (int) $event->id,
                'action' => $action,
                'status' => $event->new_status,
                'remarks' => $event->remarks,
                'actorName' => $actorName,
                'actorInitials' => $actorInitials,
                'actorPosition' => $actorPosition,
                'occurredAt' => $event->created_at?->toIso8601String(),
                'evidenceCount' => $docsCount,
            ];

            if ($isTerminal) {
                $rows[$activeRowIndex]['releasedAt'] = $event->created_at?->toIso8601String();
                $rows[$activeRowIndex]['status'] = $event->new_status;
            }
        }

        return $rows;
    }

    /**
     * @param  Collection<int, TransactionReviewEntry>  $reviewEntries
     * @return array<string, mixed>
     */
    private function buildDisposition(WorkflowTransaction $transaction, Collection $reviewEntries): array
    {
        $events = $transaction->events->sortBy([
            ['created_at', 'asc'],
            ['id', 'asc'],
        ])->values();

        $prepared = $transaction->creator ? [
            'name' => $transaction->creator->name,
            'position' => $transaction->creator->employee?->position_title,
            'office' => $transaction->originDepartment?->short_name ?? $transaction->originDepartment?->name,
            'recordedAt' => $transaction->created_at?->toIso8601String(),
            'actionLabel' => 'Prepared / Filed',
        ] : null;

        // Reviewed by: latest attributable review activity (mark_review, submit_output, or technical review entry)
        $latestReviewEvent = $events
            ->filter(static fn (TransactionEvent $e): bool => in_array($e->action, ['mark_review', 'submit_output'], true))
            ->last();
        $latestReviewEntry = $reviewEntries->sortBy([
            ['created_at', 'asc'],
            ['id', 'asc'],
        ])->last();

        $reviewed = null;
        if ($latestReviewEntry instanceof TransactionReviewEntry
            && (! $latestReviewEvent instanceof TransactionEvent
                || ($latestReviewEntry->created_at && $latestReviewEvent->created_at
                    && $latestReviewEntry->created_at->gte($latestReviewEvent->created_at)))) {
            $reviewed = [
                'name' => $latestReviewEntry->actor?->name ?? 'Unknown',
                'position' => $latestReviewEntry->actor_position_title,
                'office' => $latestReviewEntry->department?->short_name ?? $latestReviewEntry->department?->name,
                'recordedAt' => $latestReviewEntry->created_at?->toIso8601String(),
                'actionLabel' => 'Technical Review',
            ];
        } elseif ($latestReviewEvent instanceof TransactionEvent) {
            $reviewed = $this->actorAttributionFromEvent(
                $latestReviewEvent,
                $latestReviewEvent->action === 'submit_output' ? 'Submitted Output' : 'Reviewed',
            );
        }

        // Decision C: Recommended By ONLY from explicit authorized `recommend` events (NEVER inferred from forwarding).
        $latestRecommend = $events
            ->filter(static fn (TransactionEvent $e): bool => $e->action === 'recommend')
            ->last();
        $recommended = $latestRecommend instanceof TransactionEvent
            ? array_merge($this->actorAttributionFromEvent($latestRecommend, 'Recommended / Endorsed'), [
                'remarks' => $latestRecommend->remarks,
            ])
            : null;

        // Decision D: Approved / Disapproved / Noted / Completed strictly from actual terminal state & action.
        $status = (string) $transaction->status;
        $approvedChecked = $status === 'approved';
        $disapprovedChecked = $status === 'disapproved';
        $notedChecked = $status === 'closed' && $transaction->isInformationalAction();

        $dispositionLabel = match (true) {
            $approvedChecked => 'Approved',
            $disapprovedChecked => 'Disapproved',
            $notedChecked => 'Noted (Closed)',
            $status === 'closed' => 'Completed & Closed',
            $status === 'cancelled' => 'Cancelled / Withdrawn',
            default => 'Pending',
        };

        $terminalEvent = $events
            ->filter(static fn (TransactionEvent $e): bool => in_array($e->action, self::TERMINAL_ACTIONS, true))
            ->last();
        $decidedBy = $terminalEvent instanceof TransactionEvent
            ? array_merge($this->actorAttributionFromEvent($terminalEvent, $dispositionLabel), [
                'remarks' => $terminalEvent->remarks,
            ])
            : null;

        return [
            'prepared' => $prepared,
            'reviewed' => $reviewed,
            'recommended' => $recommended,
            'actionApproval' => [
                'approvedChecked' => $approvedChecked,
                'disapprovedChecked' => $disapprovedChecked,
                'notedChecked' => $notedChecked,
                'dispositionLabel' => $dispositionLabel,
                'decidedBy' => $decidedBy,
            ],
            'electronicAttributionNotice' => 'Authenticated ONE TALIBON portal attribution. This record reflects verified portal actions and is not a certified PKI digital signature.',
        ];
    }

    /** @return array<string, mixed> */
    private function actorAttributionFromEvent(TransactionEvent $event, string $actionLabel): array
    {
        return [
            'name' => $event->actor?->name ?? 'System',
            'position' => $event->actor?->employee?->position_title,
            'office' => $event->actor?->employee?->department?->short_name
                ?? $event->actor?->employee?->department?->name
                ?? $event->fromDepartment?->short_name
                ?? $event->fromDepartment?->name,
            'recordedAt' => $event->created_at?->toIso8601String(),
            'actionLabel' => $actionLabel,
        ];
    }

    /**
     * @param  array<int, string>  $allowedDocPublicIds
     * @return array<string, mixed>
     */
    private function formatReviewEntry(TransactionReviewEntry $entry, array $allowedDocPublicIds): array
    {
        $doc = $entry->document;
        $docAllowed = $doc !== null && in_array((string) $doc->public_id, $allowedDocPublicIds, true);

        return [
            'id' => (int) $entry->id,
            'entryType' => (string) $entry->entry_type,
            'entryNumber' => (int) $entry->entry_number,
            'content' => (string) $entry->content,
            'proposedNextTarget' => $entry->proposed_next_target,
            'actorName' => $entry->actor?->name ?? 'Unknown',
            'actorPosition' => $entry->actor_position_title,
            'departmentName' => $entry->department?->short_name ?? $entry->department?->name,
            'createdAt' => $entry->created_at?->toIso8601String(),
            'document' => $docAllowed ? [
                'publicId' => (string) $doc->public_id,
                'name' => $doc->original_name ?: $doc->title,
            ] : null,
        ];
    }

    private function dueStatusText(WorkflowTransaction $transaction): string
    {
        if ($transaction->due_at !== null) {
            return match ($transaction->deadline_mode) {
                WorkflowTransaction::DEADLINE_EXPLICIT => 'Explicitly set',
                WorkflowTransaction::DEADLINE_SLA_DEFAULT => 'Standard SLA default',
                default => 'Recorded deadline',
            };
        }

        return $transaction->deadline_mode === WorkflowTransaction::DEADLINE_NONE
            ? 'Not indicated (No deadline specified)'
            : 'Not recorded';
    }

    /**
     * @param  array{record:array<int,array<string,mixed>>,events:array<string,array<int,array<string,mixed>>>}  $evidence
     * @return array<int, array<string, mixed>>
     */
    private function uniqueEvidenceList(array $evidence): array
    {
        $seen = [];
        $list = [];
        foreach ($evidence['record'] as $item) {
            $id = (string) ($item['publicId'] ?? '');
            if ($id !== '' && ! isset($seen[$id])) {
                $seen[$id] = true;
                $list[] = $item;
            }
        }
        foreach ($evidence['events'] as $items) {
            foreach ($items as $item) {
                $id = (string) ($item['publicId'] ?? '');
                if ($id !== '' && ! isset($seen[$id])) {
                    $seen[$id] = true;
                    $list[] = $item;
                }
            }
        }

        return $list;
    }

    private function hasExplicitTimeOfDay(?Carbon $timestamp): bool
    {
        if ($timestamp === null) {
            return false;
        }

        return $timestamp->copy()->timezone('Asia/Manila')->format('H:i:s') !== '00:00:00';
    }

    private function initials(string $name): string
    {
        $words = preg_split('/\s+/', trim($name)) ?: [];
        $letters = [];
        foreach ($words as $word) {
            $clean = preg_replace('/[^A-Za-z]/', '', $word);
            if ($clean !== null && $clean !== '') {
                $letters[] = strtoupper($clean[0]);
            }
            if (count($letters) === 3) {
                break;
            }
        }

        return $letters !== [] ? implode('', $letters) : 'SY';
    }
}
