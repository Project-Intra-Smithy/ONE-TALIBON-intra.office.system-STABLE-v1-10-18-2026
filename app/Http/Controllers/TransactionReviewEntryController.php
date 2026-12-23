<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreTransactionReviewEntryRequest;
use App\Models\TransactionReviewEntry;
use App\Models\WorkflowTransaction;
use App\Services\TransactionReviewEntryService;
use App\Support\ValidatedListReturn;
use Illuminate\Http\RedirectResponse;

class TransactionReviewEntryController extends Controller
{
    public function store(
        StoreTransactionReviewEntryRequest $request,
        WorkflowTransaction $transaction,
        TransactionReviewEntryService $service,
    ): RedirectResponse {
        $returnContext = ValidatedListReturn::fromRequest($request, '/transactions', ['/records', '/correspondence']);
        $entry = $service->record($request->user(), $transaction, $request->validated());

        $label = $entry->entry_type === TransactionReviewEntry::TYPE_FINDING
            ? "Finding #{$entry->entry_number}"
            : "Recommendation #{$entry->entry_number}";

        return redirect()
            ->route('transactions.show', $returnContext->routeParameters(['transaction' => $transaction]))
            ->with('success', "{$label} recorded.");
    }
}
