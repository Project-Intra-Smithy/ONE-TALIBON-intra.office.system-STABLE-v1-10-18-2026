<?php

namespace App\Domain\Workflow;

use App\Models\WorkflowTransaction;

class WorkflowDefinitionResolver
{
    public function resolve(
        WorkflowTransaction|string|null $subject = null,
        ?string $currentStatus = null,
        ?string $requestMode = null,
    ): WorkflowDefinition {
        $transactionType = $subject instanceof WorkflowTransaction
            ? $subject->transaction_type
            : $subject;
        $status = $subject instanceof WorkflowTransaction
            ? (string) $subject->status
            : $currentStatus;
        $mode = $subject instanceof WorkflowTransaction
            ? (string) ($subject->request_mode ?: WorkflowTransaction::MODE_INTER_OFFICE)
            : ($requestMode ?: WorkflowTransaction::MODE_INTER_OFFICE);

        $definition = config('workflow.default', []);

        if ($transactionType) {
            $definition = array_replace_recursive(
                $definition,
                config("workflow.types.{$transactionType}", []),
            );
        }

        // Cycle 2 bounded same-department colleague request lifecycle: strictly
        // scoped inside the originating office (no forward/send_to_mayor/return_origin
        // bypass). Remains reconcilable for in-flight rows even after feature reversal.
        if ($mode === WorkflowTransaction::MODE_INTRA_OFFICE_DIRECT) {
            $definition['transitions'] = [
                'acknowledge' => [
                    'allowed_from' => ['submitted', 'for_review', 'returned'],
                    'destination' => 'current',
                ],
                'assign' => [
                    'allowed_from' => ['submitted', 'for_review', 'returned'],
                    'destination' => 'current',
                    'requires_assignment' => true,
                ],
                'mark_review' => [
                    'status' => 'for_review',
                    'allowed_from' => ['submitted', 'returned'],
                    'destination' => 'current',
                ],
                'record_note' => [
                    'destination' => 'current',
                ],
                'recommend' => [
                    'allowed_from' => ['submitted', 'for_review', 'returned'],
                    'destination' => 'current',
                ],
                'submit_output' => [
                    'status' => 'for_acceptance',
                    'allowed_from' => ['for_review'],
                    'destination' => 'current',
                    'clear_assignment' => false,
                    'refresh_received_at' => true,
                ],
                'return_for_revision' => [
                    'status' => 'returned',
                    'allowed_from' => ['for_acceptance'],
                    'destination' => 'current',
                    'clear_assignment' => false,
                    'refresh_received_at' => true,
                ],
                'close' => [
                    'status' => 'closed',
                    'allowed_from' => ['for_acceptance'],
                    'destination' => 'current',
                    'completes' => true,
                ],
                'cancel' => [
                    'status' => 'cancelled',
                    'allowed_from' => ['submitted', 'for_review', 'returned', 'for_acceptance'],
                    'destination' => 'current',
                    'clear_assignment' => true,
                ],
            ];

            return WorkflowDefinition::fromArray($definition);
        }

        // Cycle 2 assignment-bound acknowledgment for internal_request Work Requests
        // (both inter-office and same-department direct modes), preserving the exact
        // default vocabulary for non-Work-Request transaction types like funding_request.
        if ($transactionType === 'internal_request') {
            $definition = array_replace_recursive($definition, [
                'transitions' => [
                    'acknowledge' => [
                        'allowed_from' => ['submitted', 'for_review', 'returned', 'information_requested'],
                        'destination' => 'current',
                    ],
                ],
            ]);
        }

        // Provisional UAT0 D01 policy overlay for ordinary internal_request work requests:
        // active when WORK_REQUEST_ORIGIN_ACCEPTANCE_ENABLED=true OR for already in-flight
        // `for_acceptance` transactions so reversal never orphans pending acceptances.
        if ($transactionType === 'internal_request'
            && ((bool) config('workflow.origin_acceptance.enabled', false) || $status === 'for_acceptance')) {
            $definition = array_replace_recursive($definition, [
                'transitions' => [
                    'close' => [
                        'status' => 'closed',
                        'allowed_from' => ['for_review', 'for_acceptance'],
                        'destination' => 'current',
                        'completes' => true,
                    ],
                    'submit_output' => [
                        'status' => 'for_acceptance',
                        'allowed_from' => ['for_review'],
                        'destination' => 'origin',
                        'clear_assignment' => true,
                        'refresh_received_at' => true,
                    ],
                    'return_for_revision' => [
                        'status' => 'returned',
                        'allowed_from' => ['for_acceptance'],
                        'destination' => 'target',
                        'clear_assignment' => true,
                        'refresh_received_at' => true,
                    ],
                ],
            ]);
        }

        return WorkflowDefinition::fromArray($definition);
    }
}
