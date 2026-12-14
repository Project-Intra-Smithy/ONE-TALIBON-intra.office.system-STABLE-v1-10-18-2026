<?php

namespace App\Domain\Workflow;

use App\Models\WorkflowTransaction;

class WorkflowDefinitionResolver
{
    public function resolve(WorkflowTransaction|string|null $subject = null, ?string $currentStatus = null): WorkflowDefinition
    {
        $transactionType = $subject instanceof WorkflowTransaction
            ? $subject->transaction_type
            : $subject;
        $status = $subject instanceof WorkflowTransaction
            ? (string) $subject->status
            : $currentStatus;

        $definition = config('workflow.default', []);

        if ($transactionType) {
            $definition = array_replace_recursive(
                $definition,
                config("workflow.types.{$transactionType}", []),
            );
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
