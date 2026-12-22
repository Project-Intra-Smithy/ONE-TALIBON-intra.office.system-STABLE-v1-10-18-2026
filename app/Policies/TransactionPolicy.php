<?php

namespace App\Policies;

use App\Domain\Workflow\Authorization\TransactionAccessDecider;
use App\Domain\Workflow\Authorization\TransactionAuthorizationContextFactory;
use App\Models\User;
use App\Models\WorkflowTransaction;

final readonly class TransactionPolicy
{
    public function __construct(
        private TransactionAuthorizationContextFactory $contexts,
        private TransactionAccessDecider $access,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->allows($user, TransactionAccessDecider::VIEW_ANY);
    }

    public function view(User $user, WorkflowTransaction $transaction): bool
    {
        return $this->allows($user, TransactionAccessDecider::VIEW, $transaction);
    }

    public function create(User $user): bool
    {
        return $this->allows($user, TransactionAccessDecider::CREATE);
    }

    public function transition(User $user, WorkflowTransaction $transaction): bool
    {
        return $this->allows($user, TransactionAccessDecider::TRANSITION, $transaction);
    }

    public function close(User $user, WorkflowTransaction $transaction): bool
    {
        return $this->allows($user, TransactionAccessDecider::CLOSE, $transaction);
    }

    public function submitOutput(User $user, WorkflowTransaction $transaction): bool
    {
        return $this->allows($user, TransactionAccessDecider::SUBMIT_OUTPUT, $transaction);
    }

    public function returnForRevision(User $user, WorkflowTransaction $transaction): bool
    {
        return $this->allows($user, TransactionAccessDecider::RETURN_FOR_REVISION, $transaction);
    }

    public function assign(User $user, WorkflowTransaction $transaction): bool
    {
        return $this->allows($user, TransactionAccessDecider::ASSIGN, $transaction);
    }

    public function acknowledge(User $user, WorkflowTransaction $transaction): bool
    {
        return $this->allows($user, TransactionAccessDecider::ACKNOWLEDGE, $transaction);
    }

    public function mayorDecision(User $user, WorkflowTransaction $transaction): bool
    {
        return $this->allows($user, TransactionAccessDecider::MAYOR_DECISION, $transaction);
    }

    public function recordNote(User $user, WorkflowTransaction $transaction): bool
    {
        return $this->allows($user, TransactionAccessDecider::RECORD_NOTE, $transaction);
    }

    public function recommend(User $user, WorkflowTransaction $transaction): bool
    {
        return $this->allows($user, TransactionAccessDecider::RECOMMEND, $transaction);
    }

    public function recordReviewEntry(User $user, WorkflowTransaction $transaction): bool
    {
        return $this->allows($user, TransactionAccessDecider::RECORD_REVIEW_ENTRY, $transaction);
    }

    public function cancel(User $user, WorkflowTransaction $transaction): bool
    {
        return $this->allows($user, TransactionAccessDecider::CANCEL, $transaction);
    }

    private function allows(
        User $user,
        string $action,
        ?WorkflowTransaction $transaction = null,
    ): bool {
        return $this->access->allows(
            $this->contexts->make($user, $action, $transaction),
        );
    }
}
