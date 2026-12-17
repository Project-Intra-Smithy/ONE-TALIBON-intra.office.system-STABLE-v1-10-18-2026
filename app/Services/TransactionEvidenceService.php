<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Models\WorkflowTransaction;
use App\Services\Custody\WorkRequestN03CloseService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

final class TransactionEvidenceService
{
    public function __construct(
        private readonly TransactionWorkflowService $workflow,
        private readonly DocumentAttachmentService $attachments,
        private readonly WorkRequestN03CloseService $n03Close,
        private readonly WorkRequestCalendarProjectionReconciler $calendarReconciler,
    ) {}

    /** @param array<string, mixed> $data @param array<int, \Illuminate\Http\UploadedFile> $files */
    public function create(User $actor, array $data, array $files): WorkflowTransaction
    {
        if ($files === []) {
            return $this->workflow->create($actor, $data);
        }

        $this->attachments->assertValidUploads($files);
        $attached = [];

        try {
            return DB::transaction(function () use ($actor, $data, $files, &$attached): WorkflowTransaction {
                ['transaction' => $transaction, 'event' => $event] = $this->workflow->createWithEvent($actor, $data);

                $attached = $this->attachments->attach($actor, $files, [
                    ['model' => $transaction, 'relationship' => 'supporting_document'],
                    ['model' => $event, 'relationship' => 'route_evidence'],
                ]);

                return $transaction;
            });
        } catch (Throwable $exception) {
            $this->attachments->cleanupDocuments($attached);
            throw $exception;
        }
    }

    /** @param array<int, UploadedFile> $files */
    public function transition(
        User $actor,
        WorkflowTransaction $transaction,
        string $action,
        ?int $targetDepartmentId,
        ?int $assignedEmployeeId,
        ?string $remarks,
        array $files,
        ?int $expectedAssignmentSequence = null,
    ): WorkflowTransaction {
        // Closing a Work Request is exclusively N03-backed, regardless of
        // whether the user uploads supporting evidence with the action.
        if ($action === 'close') {
            $closed = $this->n03Close->close($actor, $transaction, $remarks, $files);
            $this->calendarReconciler->syncAfterClosure($closed);

            return $closed;
        }

        if ($files === []) {
            return $this->workflow->transition(
                $actor,
                $transaction,
                $action,
                $targetDepartmentId,
                $assignedEmployeeId,
                $remarks,
                $expectedAssignmentSequence,
            );
        }

        $this->attachments->assertValidUploads($files);
        $attached = [];

        try {
            return DB::transaction(function () use (
                $actor,
                $transaction,
                $action,
                $targetDepartmentId,
                $assignedEmployeeId,
                $remarks,
                $expectedAssignmentSequence,
                $files,
                &$attached,
            ): WorkflowTransaction {
                ['transaction' => $updated, 'event' => $event] = $this->workflow->transitionWithEvent(
                    $actor,
                    $transaction,
                    $action,
                    $targetDepartmentId,
                    $assignedEmployeeId,
                    $remarks,
                    $expectedAssignmentSequence,
                );

                $attached = $this->attachments->attach($actor, $files, [[
                    'model' => $event,
                    'relationship' => $this->relationshipForAction($action),
                ]]);

                return $updated;
            });
        } catch (Throwable $exception) {
            $this->attachments->cleanupDocuments($attached);
            throw $exception;
        }
    }

    private function relationshipForAction(string $action): string
    {
        return in_array($action, [
            'forward',
            'send_to_mayor',
            'return_origin',
            'request_information',
            'submit_output',
            'return_for_revision',
        ], true) ? 'route_evidence' : 'action_evidence';
    }
}
