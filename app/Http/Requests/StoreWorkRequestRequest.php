<?php

namespace App\Http\Requests;

use App\Domain\Workflow\Authorization\WorkRequestRecipientEligibility;
use App\Models\WorkflowTransaction;
use App\Services\CoreEvidenceRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreWorkRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('create', WorkflowTransaction::class);
    }

    protected function prepareForValidation(): void
    {
        $purposes = $this->input('routing_purposes');
        if (is_array($purposes)) {
            $purposes = array_values(array_unique(array_filter(
                array_map(static fn (mixed $v): string => trim((string) $v), $purposes),
                static fn (string $v): bool => $v !== '',
            )));
        }

        $this->merge([
            'transaction_type' => $this->filled('transaction_type')
                ? trim((string) $this->input('transaction_type'))
                : 'internal_request',
            'routing_direction' => $this->filled('routing_direction')
                ? strtolower(trim((string) $this->input('routing_direction')))
                : WorkflowTransaction::DIRECTION_INTERNAL,
            'no_deadline' => filter_var($this->input('no_deadline', false), FILTER_VALIDATE_BOOL),
            'source_document_no' => $this->nullableTrimmed('source_document_no'),
            'document_received_at' => $this->nullableTrimmed('document_received_at'),
            'received_date_note' => $this->nullableTrimmed('received_date_note'),
            'external_sender_name' => $this->nullableTrimmed('external_sender_name'),
            'external_sender_organization' => $this->nullableTrimmed('external_sender_organization'),
            'external_sender_contact' => $this->nullableTrimmed('external_sender_contact'),
            'physical_attachments_note' => $this->nullableTrimmed('physical_attachments_note'),
            'routing_purposes' => is_array($purposes) && $purposes !== [] ? $purposes : null,
            'routing_purpose_other' => $this->nullableTrimmed('routing_purpose_other'),
            'request_category' => $this->nullableTrimmed('request_category'),
            'request_type' => $this->nullableTrimmed('request_type'),
            'action_required' => $this->nullableTrimmed('action_required'),
            'title' => $this->nullableTrimmed('title'),
            'description' => $this->nullableTrimmed('description'),
            'remarks' => $this->nullableTrimmed('remarks'),
        ]);
    }

    public function rules(): array
    {
        $categories = config('work_requests.categories', []);
        $actions = config('work_requests.actions', []);
        $purposeKeys = array_keys((array) config('work_requests.routing_purposes', []));

        return [
            'transaction_type' => ['required', Rule::in(['internal_request', 'project_endorsement', 'document_review', 'funding_request', 'other'])],
            'routing_direction' => ['required', Rule::in([
                WorkflowTransaction::DIRECTION_INCOMING,
                WorkflowTransaction::DIRECTION_INTERNAL,
                WorkflowTransaction::DIRECTION_OUTGOING,
            ])],
            'no_deadline' => ['sometimes', 'boolean'],
            'source_document_no' => ['nullable', 'string', 'max:80'],
            'document_received_at' => ['nullable', 'date'],
            'received_date_note' => ['nullable', 'string', 'max:120'],
            'external_sender_name' => ['nullable', 'string', 'max:180'],
            'external_sender_organization' => ['nullable', 'string', 'max:180'],
            'external_sender_contact' => ['nullable', 'string', 'max:180'],
            'physical_attachments_note' => ['nullable', 'string', 'max:160'],
            'routing_purposes' => ['nullable', 'array', 'max:9'],
            'routing_purposes.*' => ['string', Rule::in($purposeKeys)],
            'routing_purpose_other' => ['nullable', 'string', 'max:160'],
            'request_category' => ['nullable', 'string', Rule::in(array_keys($categories))],
            'request_type' => ['nullable', 'string', 'max:120', 'required_with:request_category'],
            'action_required' => ['nullable', 'string', 'max:80', 'required_with:request_category', Rule::in($actions)],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'priority' => ['required', Rule::in(['normal', 'high', 'urgent'])],
            'target_department_id' => [
                'required',
                'integer',
                Rule::exists('departments', 'id')->where(
                    fn ($query) => $query->where('is_active', true)->where('is_routable', true),
                ),
            ],
            'assigned_employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'due_at' => ['nullable', 'date', 'after_or_equal:today'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            ...CoreEvidenceRules::rules(),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $category = $this->input('request_category');
            if ($category) {
                $allowedTypes = config("work_requests.categories.{$category}", []);

                if (! in_array($this->input('request_type'), $allowedTypes, true)) {
                    $validator->errors()->add(
                        'request_type',
                        'Select a request type available for the chosen category.',
                    );
                }
            }

            $direction = (string) $this->input('routing_direction', WorkflowTransaction::DIRECTION_INTERNAL);
            $actionRequired = $this->input('action_required');
            $noDeadline = (bool) $this->input('no_deadline', false);
            $informationalActions = (array) config('work_requests.informational_actions', ['For Information', 'For Filing / Record']);

            if ($noDeadline) {
                if ($this->filled('due_at')) {
                    $validator->errors()->add(
                        'due_at',
                        'Clear the target completion date when selecting No deadline specified.',
                    );
                }

                $eligibleForNoDeadline = $direction === WorkflowTransaction::DIRECTION_INCOMING
                    || (is_string($actionRequired) && in_array($actionRequired, $informationalActions, true));

                if (! $eligibleForNoDeadline) {
                    $validator->errors()->add(
                        'no_deadline',
                        'No deadline specified is only available for incoming or informational transactions.',
                    );
                }
            }

            $hasExternalSenderFields = $this->filled('external_sender_name')
                || $this->filled('external_sender_organization')
                || $this->filled('external_sender_contact');

            if ($direction === WorkflowTransaction::DIRECTION_INTERNAL && $hasExternalSenderFields) {
                $validator->errors()->add(
                    'external_sender_name',
                    'External sender and contact details apply only to Incoming or Outgoing transactions.',
                );
            }

            $purposes = (array) ($this->input('routing_purposes') ?? []);
            $hasOtherPurpose = in_array('other', $purposes, true);
            if ($hasOtherPurpose && ! $this->filled('routing_purpose_other')) {
                $validator->errors()->add(
                    'routing_purpose_other',
                    'Specify the custom routing purpose when Other is selected.',
                );
            }
            if (! $hasOtherPurpose && $this->filled('routing_purpose_other')) {
                $validator->errors()->add(
                    'routing_purpose_other',
                    'Select Other in Purpose of Routing before entering a custom purpose.',
                );
            }

            $assignedEmployeeId = $this->integer('assigned_employee_id');
            $targetDepartmentId = $this->integer('target_department_id');
            $actorEmployee = $this->user()?->employee;
            $actorDepartmentId = $actorEmployee?->department_id ? (int) $actorEmployee->department_id : null;
            $isSameOffice = $actorDepartmentId !== null && $targetDepartmentId === $actorDepartmentId;

            if ($isSameOffice) {
                if ($direction !== WorkflowTransaction::DIRECTION_INTERNAL) {
                    $validator->errors()->add(
                        'routing_direction',
                        'Same-department colleague requests must use Internal classification.',
                    );
                }

                if (! (bool) config('workflow.intra_office_direct.enabled', true)) {
                    $validator->errors()->add(
                        'target_department_id',
                        'Select a different receiving office.',
                    );

                    return;
                }

                if ((string) $this->input('transaction_type') !== 'internal_request') {
                    $validator->errors()->add(
                        'transaction_type',
                        'Same-department colleague requests must use the internal work request type.',
                    );
                }

                if (! $assignedEmployeeId) {
                    $validator->errors()->add(
                        'assigned_employee_id',
                        'Select an eligible colleague in your department.',
                    );

                    return;
                }

                if ($actorEmployee && $assignedEmployeeId === (int) $actorEmployee->id) {
                    $validator->errors()->add(
                        'assigned_employee_id',
                        'You cannot assign a same-department work request to yourself.',
                    );

                    return;
                }
            }

            if ($assignedEmployeeId && $targetDepartmentId
                && ! app(WorkRequestRecipientEligibility::class)->isEligibleEmployee($assignedEmployeeId, $targetDepartmentId)) {
                $validator->errors()->add(
                    'assigned_employee_id',
                    'Select an active, eligible employee from the receiving office.',
                );
            }
        });
    }

    public function messages(): array
    {
        return [
            'target_department_id.required' => 'Select a receiving office.',
            'priority.in' => 'Select a valid Work Request priority.',
            'due_at.after_or_equal' => 'Target completion cannot be before today.',
        ];
    }

    private function nullableTrimmed(string $key): ?string
    {
        $value = $this->input($key);
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
