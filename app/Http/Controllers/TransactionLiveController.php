<?php

namespace App\Http\Controllers;

use App\Models\WorkflowTransaction;
use App\Services\DocumentEvidenceQuery;
use App\Services\TransactionLiveQuery;
use App\Services\TransactionSlipPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TransactionLiveController extends Controller
{
    public function __invoke(
        Request $request,
        WorkflowTransaction $transaction,
        TransactionLiveQuery $live,
        DocumentEvidenceQuery $evidence,
        TransactionSlipPresenter $slipPresenter,
    ): JsonResponse {
        $this->authorize('view', $transaction);

        $data = $request->validate([
            'after_event_id' => ['nullable', 'integer', 'min:0'],
        ]);

        $snapshot = $live->snapshot(
            $request->user(),
            $transaction,
            isset($data['after_event_id']) ? (int) $data['after_event_id'] : null,
        );
        $snapshot['drras'] = $slipPresenter->present(
            $request->user(),
            $transaction,
            $evidence->forTransaction($transaction),
        );

        return response()->json($snapshot);
    }

    public function evidence(
        WorkflowTransaction $transaction,
        DocumentEvidenceQuery $evidence,
    ): JsonResponse {
        $this->authorize('view', $transaction);

        return response()->json($evidence->forTransaction($transaction));
    }
}
