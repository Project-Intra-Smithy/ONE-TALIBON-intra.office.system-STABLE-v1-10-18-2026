<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreWorkRequestRequest;
use App\Http\Requests\TransactionIndexRequest;
use App\Http\Requests\TransitionWorkRequestRequest;
use App\Models\Department;
use App\Models\WorkflowTransaction;
use App\Services\DocumentEvidenceQuery;
use App\Services\TransactionEvidenceService;
use App\Services\TransactionLiveQuery;
use App\Services\TransactionSlipPresenter;
use App\Services\TransactionVisibilityQuery;
use App\Services\WorkQueueQuery;
use App\Services\WorkRequestCreationOptions;
use App\Services\WorkRequestValidationDelegateService;
use App\Support\ValidatedListReturn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

class TransactionController extends Controller
{
    public function index(
        TransactionIndexRequest $request,
        WorkQueueQuery $queue,
        WorkRequestCreationOptions $creationOptions,
        WorkRequestValidationDelegateService $validationDelegates,
    ): Response {
        $this->authorize('viewAny', WorkflowTransaction::class);

        $workspace = $queue->workspace($request->user(), $request->validated());
        $workspace['originDeliveryQueueAvailable'] = $request->user()->isRole('department_head')
            && Schema::hasTable('ops009_origin_delivery_exceptions')
            && Schema::hasTable('ops009_origin_delivery_exception_actions');

        $workspace['creationOptions'] = $request->user()->can('create', WorkflowTransaction::class)
            ? $creationOptions->for($request->user())
            : null;
        $workspace['validationDelegates'] = $validationDelegates->workspace($request->user());

        return Inertia::render('Transactions/Index', $workspace);
    }

    public function create(Request $request, WorkRequestCreationOptions $creationOptions): Response
    {
        return Inertia::render('Transactions/Create', $creationOptions->for($request->user()));
    }

    public function store(StoreWorkRequestRequest $request, TransactionEvidenceService $evidence): RedirectResponse
    {
        $data = $request->validated();
        unset($data['evidence']);

        $transaction = $evidence->create($request->user(), $data, $this->evidenceFiles($request));

        return redirect()->route('transactions.show', $transaction)->with('success', "{$transaction->reference_no} was routed successfully.");
    }

    public function show(
        Request $request,
        WorkflowTransaction $transaction,
        TransactionLiveQuery $live,
        DocumentEvidenceQuery $evidence,
        TransactionVisibilityQuery $visibility,
        TransactionSlipPresenter $slipPresenter,
    ): Response {
        $this->authorize('view', $transaction);

        $transaction->load([
            'originDepartment:id,code,name,short_name',
            'currentDepartment:id,code,name,short_name',
            'creator:id,name,email',
            'creator.employee:id,user_id,position_title,department_id',
            'assignedEmployee:id,employee_number,full_name,department_id,position_title',
            'assignmentAcknowledgedBy:id,name',
            'outputSubmittedBy:id,name',
            'correspondenceRecord:id,public_id,external_reference_no,municipal_reference_no,sender_name,sender_organization,sender_contact,received_at,receiving_department_id,workflow_transaction_id',
            'correspondenceRecord.receivingDepartment:id,code,name,short_name',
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

        $mutable = $live->snapshot(
            $request->user(),
            $transaction,
            includeEvents: false,
        );

        // Navigation context is never authority; only a short, same-path validated list URL can return.
        $candidate = $request->query('return_to');
        $returnTo = is_string($candidate) && strlen($candidate) <= 2048
            ? ValidatedListReturn::validate($candidate, '/transactions')
            : '/transactions';

        $evidencePayload = $evidence->forTransaction($transaction);

        return Inertia::render('Transactions/Show', [
            'transaction' => array_merge($transaction->toArray(), [
                'request_mode' => $mutable['transaction']['request_mode'],
                'assignment_sequence' => $mutable['transaction']['assignment_sequence'],
                'assignment_acknowledged_at' => $mutable['transaction']['assignment_acknowledged_at'],
                'assignment_acknowledged_by' => $mutable['transaction']['assignment_acknowledged_by'],
                'is_assignment_acknowledged' => $mutable['transaction']['is_assignment_acknowledged'],
                'output_submitted_by_user_id' => $mutable['transaction']['output_submitted_by_user_id'],
                'output_submitted_by' => $mutable['transaction']['output_submitted_by'],
                'pending_alternate_validator' => $mutable['transaction']['pending_alternate_validator'],
            ]),
            'drras' => $slipPresenter->present($request->user(), $transaction, $evidencePayload),
            'returnTo' => $returnTo,
            'departments' => Department::query()
                ->activeRoutable()
                ->orderBy('branch')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'code', 'name', 'short_name', 'branch', 'office_type']),
            'assignableEmployees' => $mutable['assignableEmployees'],
            'accountability' => $mutable['accountability'],
            'closureStatus' => $mutable['closureStatus'],
            'transactionPermissions' => $mutable['permissions'],
            'allowedActions' => $mutable['allowedActions'],
            'evidence' => $evidencePayload,
            'relatedWork' => $this->relatedWork($request, $transaction, $visibility),
        ]);
    }

    public function transition(
        TransitionWorkRequestRequest $request,
        WorkflowTransaction $transaction,
        TransactionEvidenceService $evidence,
    ): RedirectResponse {
        $returnContext = ValidatedListReturn::fromRequest($request, '/transactions', ['/records', '/correspondence']);
        $data = $request->validated();

        unset($data['evidence']);
        $updated = $evidence->transition(
            $request->user(),
            $transaction,
            $data['action'],
            $data['target_department_id'] ?? null,
            $data['assigned_employee_id'] ?? null,
            $data['remarks'] ?? null,
            $this->evidenceFiles($request),
            isset($data['expected_assignment_sequence']) ? (int) $data['expected_assignment_sequence'] : null,
        );

        if (! $request->user()->can('view', $updated)) {
            return redirect()->to($returnContext->target())->with(
                'success',
                'Transaction workflow updated. Accountability moved to the receiving office.',
            );
        }

        return redirect()
            ->route('transactions.show', $returnContext->routeParameters(['transaction' => $updated]))
            ->with('success', 'Transaction workflow updated.');
    }

    /** @return array<int, array{label:string,detail:string,meta:string,href:string}> */
    private function relatedWork(
        Request $request,
        WorkflowTransaction $transaction,
        TransactionVisibilityQuery $visibility,
    ): array {
        return $visibility->scope($request->user())
            ->where('id', '!=', $transaction->id)
            ->where(function (Builder $related) use ($transaction): void {
                $related->where('current_department_id', $transaction->current_department_id)
                    ->orWhere('origin_department_id', $transaction->origin_department_id)
                    ->orWhere('transaction_type', $transaction->transaction_type);
            })
            ->select([
                'id', 'reference_no', 'title', 'status', 'transaction_type',
                'current_department_id', 'origin_department_id', 'updated_at',
            ])
            ->with('currentDepartment:id,code,name,short_name')
            ->orderByRaw('CASE WHEN current_department_id = ? THEN 0 ELSE 1 END', [$transaction->current_department_id])
            ->orderByDesc('updated_at')
            ->limit(4)
            ->get()
            ->map(fn (WorkflowTransaction $item): array => [
                'label' => $item->reference_no,
                'detail' => $item->title,
                'meta' => str_replace('_', ' ', $item->status).' · '.($item->currentDepartment?->short_name ?? $item->currentDepartment?->name ?? 'Office pending'),
                'href' => route('transactions.show', $item, false),
            ])
            ->all();
    }

    /** @return array<int, UploadedFile> */
    private function evidenceFiles(Request $request): array
    {
        $files = $request->file('evidence', []);

        if ($files === null) {
            return [];
        }

        return is_array($files) ? array_values($files) : [$files];
    }
}
