<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\TransactionReviewEntry;
use App\Models\WorkflowTransaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTransactionReviewEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        $transaction = $this->route('transaction');
        $user = $this->user();

        if (! $transaction instanceof WorkflowTransaction || ! $user) {
            return false;
        }

        return $user->can('recordReviewEntry', $transaction);
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'entry_type' => $this->filled('entry_type')
                ? strtolower(trim((string) $this->input('entry_type')))
                : null,
            'content' => $this->filled('content')
                ? trim((string) $this->input('content'))
                : null,
            'proposed_next_target' => $this->filled('proposed_next_target')
                ? trim((string) $this->input('proposed_next_target'))
                : null,
            'document_public_id' => $this->filled('document_public_id')
                ? trim((string) $this->input('document_public_id'))
                : null,
        ]);
    }

    public function rules(): array
    {
        return [
            'entry_type' => ['required', Rule::in([
                TransactionReviewEntry::TYPE_FINDING,
                TransactionReviewEntry::TYPE_RECOMMENDATION,
            ])],
            'content' => ['required', 'string', 'min:3', 'max:3000'],
            'proposed_next_target' => ['nullable', 'string', 'max:160'],
            'document_public_id' => ['nullable', 'uuid'],
        ];
    }
}
