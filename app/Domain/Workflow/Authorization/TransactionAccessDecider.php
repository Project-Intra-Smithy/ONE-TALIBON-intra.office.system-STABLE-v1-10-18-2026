<?php

namespace App\Domain\Workflow\Authorization;

use App\Domain\Authorization\AuthorizationContext;

final class TransactionAccessDecider
{
    public const VIEW_ANY = 'view_any';

    public const VIEW = 'view';

    public const CREATE = 'create';

    public const TRANSITION = 'transition';

    public const CLOSE = 'close';

    public const SUBMIT_OUTPUT = 'submit_output';

    public const RETURN_FOR_REVISION = 'return_for_revision';

    public const ASSIGN = 'assign';

    public const ACKNOWLEDGE = 'acknowledge';

    public const MAYOR_DECISION = 'mayor_decision';

    public function allows(AuthorizationContext $context): bool
    {
        // Actor eligibility is mandatory before *every* ability, including
        // privileged shortcuts for transitions and municipal-wide visibility.
        if (! $context->actorActive || ! $context->actorHasEmployee()) {
            return false;
        }

        return match ($context->requestedAction) {
            self::VIEW_ANY => $this->canEnterTransactionArea($context),
            self::VIEW => $this->canView($context),
            self::CREATE => $this->canEnterTransactionArea($context),
            self::TRANSITION => $this->canTransition($context),
            self::CLOSE => $this->canClose($context),
            self::SUBMIT_OUTPUT => $this->canSubmitOutput($context),
            self::RETURN_FOR_REVISION => $this->canReturnForRevision($context),
            self::ASSIGN => $this->canAssign($context),
            self::ACKNOWLEDGE => $this->canAcknowledge($context),
            self::MAYOR_DECISION => $this->canMayorDecision($context),
            default => false,
        };
    }

    private function canEnterTransactionArea(AuthorizationContext $context): bool
    {
        return $context->actorActive && $context->actorHasEmployee();
    }

    private function canView(AuthorizationContext $context): bool
    {
        return $context->can(TransactionCapabilities::VIEW_ALL)
            || $context->isActorOriginOffice()
            || $context->hasResourceOfficeAuthority();
    }

    private function canTransition(AuthorizationContext $context): bool
    {
        if ($context->workflowState === 'for_acceptance') {
            return false;
        }

        if ($context->isIntraOfficeDirect()) {
            return $context->can(TransactionCapabilities::TRANSITION)
                && $context->isActorResourceOffice()
                && ($context->isActorAssigned() || $context->hasRole('department_head'));
        }

        return $context->can(TransactionCapabilities::TRANSITION)
            && $context->hasResourceOfficeAuthority();
    }

    private function canClose(AuthorizationContext $context): bool
    {
        if (! $context->isActorResourceOffice()
            || $context->resourceOriginOfficeId === null
            || $context->resourceOfficeCode === null
            || in_array($context->resourceOfficeCode, config('workflow.executive_attention_office_codes', []), true)) {
            return false;
        }

        // Rule D / AR-03: an output submitter can never approve or close their own output.
        if ($context->isActorOutputSubmitter()) {
            return false;
        }

        if ($context->isIntraOfficeDirect()) {
            return $context->workflowState === 'for_acceptance'
                && $context->isActorOriginOffice()
                && $this->hasOriginValidationAuthority($context);
        }

        if ($context->actionRequired !== 'For Information') {
            return false;
        }

        // D01: authorized originating-office head or designated same-office alternate
        // validates & closes in-flight `for_acceptance` items via N03 custody
        // (remains explicitly reconcilable even if WORK_REQUEST_ORIGIN_ACCEPTANCE_ENABLED is reversed).
        if ($context->workflowState === 'for_acceptance') {
            return $context->isActorOriginOffice()
                && $this->hasOriginValidationAuthority($context);
        }

        if ($context->workflowState === 'for_review') {
            if ((bool) config('workflow.origin_acceptance.enabled', false)) {
                return false;
            }

            return $context->hasRole('department_head')
                && $context->can(TransactionCapabilities::CLOSE)
                && ! $context->isActorOriginOffice();
        }

        return false;
    }

    private function canSubmitOutput(AuthorizationContext $context): bool
    {
        if ($context->workflowState !== 'for_review'
            || $context->resourceOriginOfficeId === null
            || $context->resourceOfficeCode === null
            || in_array($context->resourceOfficeCode, config('workflow.executive_attention_office_codes', []), true)) {
            return false;
        }

        if ($context->isIntraOfficeDirect()) {
            return $context->can(TransactionCapabilities::TRANSITION)
                && $context->isActorResourceOffice()
                && ($context->isActorAssigned() || $context->hasRole('department_head'));
        }

        return (bool) config('workflow.origin_acceptance.enabled', false)
            && $context->can(TransactionCapabilities::TRANSITION)
            && $context->hasResourceOfficeAuthority()
            && ! $context->isActorOriginOffice()
            && $context->actionRequired === 'For Information';
    }

    private function canReturnForRevision(AuthorizationContext $context): bool
    {
        if ($context->workflowState !== 'for_acceptance'
            || ! $context->isActorResourceOffice()
            || ! $context->isActorOriginOffice()
            || $context->resourceOfficeCode === null
            || in_array($context->resourceOfficeCode, config('workflow.executive_attention_office_codes', []), true)
            || $context->isActorOutputSubmitter()) {
            return false;
        }

        if (! $context->isIntraOfficeDirect() && $context->actionRequired !== 'For Information') {
            return false;
        }

        return $this->hasOriginValidationAuthority($context);
    }

    private function canAssign(AuthorizationContext $context): bool
    {
        if ($context->workflowState === 'for_acceptance') {
            return false;
        }

        if ($context->isIntraOfficeDirect()) {
            return $context->hasRole('department_head')
                && $context->can(TransactionCapabilities::ASSIGN)
                && $context->isActorResourceOffice();
        }

        return $context->can(TransactionCapabilities::ASSIGN)
            && $context->hasResourceOfficeAuthority();
    }

    private function canAcknowledge(AuthorizationContext $context): bool
    {
        if ($context->workflowState === 'for_acceptance'
            || in_array($context->workflowState, config('workflow.default.terminal_statuses', ['approved', 'disapproved', 'closed']), true)) {
            return false;
        }

        return $context->isActorResourceOffice()
            && $context->isActorAssigned()
            && $context->assignmentSequence > 0
            && ! $context->isCurrentAssignmentAcknowledged();
    }

    private function canMayorDecision(AuthorizationContext $context): bool
    {
        if ($context->isIntraOfficeDirect()) {
            return false;
        }

        return $context->can(TransactionCapabilities::MAYOR_DECISION)
            && $context->actorOfficeCode === 'MAYOR'
            && $context->resourceOfficeCode === 'MAYOR';
    }

    private function hasOriginValidationAuthority(AuthorizationContext $context): bool
    {
        if ($context->hasRole('department_head') && $context->can(TransactionCapabilities::CLOSE)) {
            return true;
        }

        return $context->actorIsValidationDelegate;
    }
}
