<?php

declare(strict_types=1);

namespace Tests\Feature\WorkRequests;

use App\Domain\Correspondence\CorrespondenceClassification;
use App\Domain\Correspondence\CorrespondenceLifecycleState;
use App\Models\CalendarEvent;
use App\Models\CorrespondenceRecord;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentLink;
use App\Models\Employee;
use App\Models\TransactionEvent;
use App\Models\TransactionReviewEntry;
use App\Models\User;
use App\Models\WorkflowTransaction;
use App\Models\WorkRequestValidationDelegate;
use App\Services\CalendarService;
use App\Services\DocumentEvidenceQuery;
use App\Services\Reports\ReportValuePresenter;
use App\Services\TransactionLiveQuery;
use App\Services\TransactionSlipPresenter;
use App\Services\TransactionWorkflowService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

final class TransactionDrrasStandardizationTest extends TestCase
{
    use RefreshDatabase;

    private function presentDrras(User $actor, WorkflowTransaction $tx): array
    {
        $evidence = app(DocumentEvidenceQuery::class)->forTransaction($tx);

        return app(TransactionSlipPresenter::class)->present($actor, $tx, $evidence);
    }

    public function test_decision_a_priority_display_labels_preserve_machine_values_and_5_3_1_day_sla(): void
    {
        $this->seed();
        $origin = User::query()->where('email', 'engineering@talibon.demo')->firstOrFail();
        $targetDept = User::query()->where('email', 'planning@talibon.demo')->firstOrFail()->employee->department_id;
        $workflow = app(TransactionWorkflowService::class);

        $cases = [
            'normal' => ['label' => 'Routine', 'days' => 5],
            'high' => ['label' => 'Urgent', 'days' => 3],
            'urgent' => ['label' => 'Immediate', 'days' => 1],
        ];

        $reportPresenter = app(ReportValuePresenter::class);

        foreach ($cases as $machine => $expected) {
            $before = now();
            $tx = $workflow->create($origin, [
                'transaction_type' => 'internal_request',
                'title' => "DRRAS SLA check {$machine}",
                'priority' => $machine,
                'target_department_id' => $targetDept,
                'action_required' => 'For Appropriate Action',
            ]);

            $this->assertSame($machine, $tx->priority);
            $this->assertSame(WorkflowTransaction::DEADLINE_SLA_DEFAULT, $tx->deadline_mode);
            $this->assertNotNull($tx->due_at);
            $this->assertSame(
                $before->copy()->addDays($expected['days'])->endOfDay()->toDateTimeString(),
                $tx->due_at->toDateTimeString()
            );

            $drras = $this->presentDrras($origin, $tx->fresh());
            $this->assertSame($machine, $drras['identification']['priority']['value']);
            $this->assertSame($expected['label'], $drras['identification']['priority']['label']);
            $this->assertSame($expected['label'], $reportPresenter->priorityLabel($machine));
        }
    }

    public function test_decision_b_optional_deadlines_rules_and_calendar_suppression(): void
    {
        $this->seed();
        $origin = User::query()->where('email', 'engineering@talibon.demo')->firstOrFail();
        $targetDept = User::query()->where('email', 'planning@talibon.demo')->firstOrFail()->employee->department_id;

        // 1. Actionable internal work request CANNOT opt out of deadline.
        $this->actingAs($origin)->post('/transactions', [
            'transaction_type' => 'internal_request',
            'routing_direction' => 'internal',
            'title' => 'Actionable internal request cannot omit deadline',
            'priority' => 'normal',
            'target_department_id' => $targetDept,
            'action_required' => 'For Appropriate Action',
            'no_deadline' => true,
        ])->assertSessionHasErrors('no_deadline');

        // 2. Incoming request CANNOT combine no_deadline with explicit due_at.
        $this->actingAs($origin)->post('/transactions', [
            'transaction_type' => 'document_review',
            'routing_direction' => 'incoming',
            'title' => 'Conflicting deadline inputs',
            'priority' => 'normal',
            'target_department_id' => $targetDept,
            'action_required' => 'For Review',
            'no_deadline' => true,
            'due_at' => now()->addDays(4)->toDateString(),
        ])->assertSessionHasErrors('due_at');

        // 3. Incoming request WITH explicit no_deadline succeeds with due_at=null and ZERO Calendar projection.
        $this->actingAs($origin)->post('/transactions', [
            'transaction_type' => 'document_review',
            'routing_direction' => 'incoming',
            'source_document_no' => 'MPZCO-2026-0729-02',
            'external_sender_name' => 'Balamban Concrete Aggregates & Construction Co., Inc.',
            'external_sender_contact' => '0981-665-1655 / bcacci97@gmail.com',
            'physical_attachments_note' => 'Various (application package)',
            'received_date_note' => 'per request letter',
            'document_received_at' => '2026-07-27 09:00:00',
            'title' => 'New Quarry Permit Application - Lots 10767, 16145',
            'priority' => 'normal',
            'target_department_id' => $targetDept,
            'action_required' => 'For Review',
            'routing_purposes' => ['for_review_evaluation', 'for_comments_recommendation', 'for_appropriate_action', 'for_coordination'],
            'no_deadline' => true,
        ])->assertRedirect();

        $incoming = WorkflowTransaction::query()
            ->where('source_document_no', 'MPZCO-2026-0729-02')
            ->firstOrFail();

        $this->assertSame('incoming', $incoming->routing_direction);
        $this->assertSame(WorkflowTransaction::DEADLINE_NONE, $incoming->deadline_mode);
        $this->assertNull($incoming->due_at);
        $this->assertSame(
            ['for_review_evaluation', 'for_comments_recommendation', 'for_appropriate_action', 'for_coordination'],
            $incoming->routing_purposes
        );
        $this->assertSame(
            0,
            CalendarEvent::query()->where('source_domain', 'transaction')->where('source_id', $incoming->id)->count()
        );

        $drras = $this->presentDrras($origin, $incoming);
        $this->assertSame('Not indicated (No deadline specified)', $drras['identification']['dueStatusText']);
        $this->assertSame('none', $drras['identification']['deadlineMode']);
        $this->assertSame('MPZCO-2026-0729-02', $drras['identification']['documentNo']);
        $this->assertTrue($drras['identification']['hasDistinctSourceDocumentNo']);

        $live = app(TransactionLiveQuery::class)->snapshot($origin, $incoming);
        $this->assertSame('no_deadline', $live['accountability']['dueState']);

        // Calendar sync explicitly skips deadline-free transaction even if called directly.
        $this->assertNull(app(CalendarService::class)->syncTransactionDue($incoming));
        $this->assertSame(
            0,
            CalendarEvent::query()->where('source_domain', 'transaction')->where('source_id', $incoming->id)->count()
        );

        // 4. Informational internal request WITH explicit no_deadline succeeds.
        $this->actingAs($origin)->post('/transactions', [
            'transaction_type' => 'internal_request',
            'routing_direction' => 'internal',
            'title' => 'FYI Memo Circulation',
            'priority' => 'normal',
            'target_department_id' => $targetDept,
            'action_required' => 'For Information',
            'no_deadline' => true,
        ])->assertRedirect();

        $infoTx = WorkflowTransaction::query()->where('title', 'FYI Memo Circulation')->firstOrFail();
        $this->assertSame(WorkflowTransaction::DEADLINE_NONE, $infoTx->deadline_mode);
        $this->assertNull($infoTx->due_at);

        // 5. Omitting due_at WITHOUT no_deadline does NOT opt out; it sets sla_default and creates Calendar projection.
        $this->actingAs($origin)->post('/transactions', [
            'transaction_type' => 'document_review',
            'routing_direction' => 'incoming',
            'title' => 'Incoming with blank due_at defaults to SLA',
            'priority' => 'high',
            'target_department_id' => $targetDept,
            'action_required' => 'For Review',
        ])->assertRedirect();

        $defaultSlaTx = WorkflowTransaction::query()
            ->where('title', 'Incoming with blank due_at defaults to SLA')
            ->firstOrFail();
        $this->assertSame(WorkflowTransaction::DEADLINE_SLA_DEFAULT, $defaultSlaTx->deadline_mode);
        $this->assertNotNull($defaultSlaTx->due_at);
        $this->assertGreaterThan(
            0,
            CalendarEvent::query()->where('source_domain', 'transaction')->where('source_id', $defaultSlaTx->id)->count()
        );
    }

    public function test_package_2_validation_blocks_external_sender_on_internal_and_requires_other_description(): void
    {
        $this->seed();
        $origin = User::query()->where('email', 'engineering@talibon.demo')->firstOrFail();
        $targetDept = User::query()->where('email', 'planning@talibon.demo')->firstOrFail()->employee->department_id;

        // External sender rejected on internal transactions
        $this->actingAs($origin)->post('/transactions', [
            'transaction_type' => 'internal_request',
            'routing_direction' => 'internal',
            'external_sender_name' => 'Private Applicant',
            'title' => 'Invalid external sender on internal',
            'priority' => 'normal',
            'target_department_id' => $targetDept,
            'action_required' => 'For Appropriate Action',
        ])->assertSessionHasErrors('external_sender_name');

        // Same-office request cannot be incoming/outgoing
        $this->actingAs($origin)->post('/transactions', [
            'transaction_type' => 'internal_request',
            'routing_direction' => 'incoming',
            'title' => 'Same-office incoming rejected',
            'priority' => 'normal',
            'target_department_id' => $origin->employee->department_id,
            'action_required' => 'For Appropriate Action',
        ])->assertSessionHasErrors('routing_direction');

        // Selecting 'other' routing purpose requires non-empty routing_purpose_other
        $this->actingAs($origin)->post('/transactions', [
            'transaction_type' => 'internal_request',
            'routing_direction' => 'internal',
            'title' => 'Missing other description',
            'priority' => 'normal',
            'target_department_id' => $targetDept,
            'action_required' => 'For Appropriate Action',
            'routing_purposes' => ['for_appropriate_action', 'other'],
            'routing_purpose_other' => '   ',
        ])->assertSessionHasErrors('routing_purpose_other');

        // Descriptive 'for_signature_approval' checkbox does NOT override actionable For Appropriate Action workflow or force Mayor routing.
        $this->actingAs($origin)->post('/transactions', [
            'transaction_type' => 'internal_request',
            'routing_direction' => 'internal',
            'title' => 'Descriptive signature checkbox stays ordinary',
            'priority' => 'normal',
            'target_department_id' => $targetDept,
            'action_required' => 'For Appropriate Action',
            'routing_purposes' => ['for_appropriate_action', 'for_signature_approval'],
        ])->assertRedirect();

        $tx = WorkflowTransaction::query()->where('title', 'Descriptive signature checkbox stays ordinary')->firstOrFail();
        $this->assertSame('For Appropriate Action', $tx->action_required);
        $this->assertSame($targetDept, $tx->current_department_id);
        $this->assertSame('submitted', $tx->status);
    }

    public function test_package_3_append_only_technical_review_entries_security_and_immutability(): void
    {
        $this->seed();
        Storage::fake('local');

        $origin = User::query()->where('email', 'engineering@talibon.demo')->firstOrFail();
        $planningHead = User::query()->where('email', 'planning@talibon.demo')->firstOrFail();
        $admin = User::query()->where('email', 'admin@talibon.demo')->firstOrFail();
        $unrelated = $this->createUnrelatedOfficeUser('TREASURY');

        $workflow = app(TransactionWorkflowService::class);
        $tx = $workflow->create($origin, [
            'transaction_type' => 'document_review',
            'routing_direction' => 'incoming',
            'title' => 'Technical Review Test Application',
            'priority' => 'normal',
            'target_department_id' => $planningHead->employee->department_id,
            'action_required' => 'For Review',
            'no_deadline' => true,
        ]);

        // Unrelated office user is denied 403
        $this->actingAs($unrelated)->post("/transactions/{$tx->id}/review-entries", [
            'entry_type' => 'finding',
            'content' => 'Unauthorized cross-office finding.',
        ])->assertForbidden();

        // System admin is technical-only and denied 403
        $this->actingAs($admin)->post("/transactions/{$tx->id}/review-entries", [
            'entry_type' => 'finding',
            'content' => 'System admin cannot author municipal review findings.',
        ])->assertForbidden();

        // Create a foreign document NOT linked to this transaction to verify IDOR protection
        $foreignDoc = Document::query()->create([
            'public_id' => (string) Str::uuid(),
            'title' => 'Unrelated Office Document',
            'document_type' => 'supporting_document',
            'classification' => 'internal',
            'mime_type' => 'application/pdf',
            'size_bytes' => 128,
            'storage_disk' => 'local',
            'storage_path' => 'documents/foreign.pdf',
            'checksum_sha256' => hash('sha256', 'foreign'),
            'owner_department_id' => $unrelated->employee->department_id,
            'uploaded_by_user_id' => $unrelated->id,
        ]);

        $this->actingAs($planningHead)->post("/transactions/{$tx->id}/review-entries", [
            'entry_type' => 'finding',
            'content' => 'Attempt to attach foreign document public ID.',
            'document_public_id' => $foreignDoc->public_id,
        ])->assertSessionHasErrors('document_public_id');

        // Link a legitimate supporting document to this transaction
        $linkedDoc = Document::query()->create([
            'public_id' => (string) Str::uuid(),
            'title' => 'CENRO Certification',
            'document_type' => 'supporting_document',
            'classification' => 'internal',
            'mime_type' => 'application/pdf',
            'size_bytes' => 256,
            'storage_disk' => 'local',
            'storage_path' => 'documents/cenro.pdf',
            'checksum_sha256' => hash('sha256', 'cenro'),
            'owner_department_id' => $planningHead->employee->department_id,
            'uploaded_by_user_id' => $planningHead->id,
        ]);
        DocumentLink::query()->create([
            'document_id' => $linkedDoc->id,
            'linkable_type' => WorkflowTransaction::class,
            'linkable_id' => $tx->id,
            'relationship' => 'supporting_document',
            'created_by_user_id' => $planningHead->id,
        ]);

        // Record sequential findings and a recommendation with proposed next target
        $this->actingAs($planningHead)->post("/transactions/{$tx->id}/review-entries", [
            'entry_type' => 'finding',
            'content' => '1st finding: Lot 10767 area discrepancy verified.',
            'document_public_id' => $linkedDoc->public_id,
        ])->assertRedirect();

        $this->actingAs($planningHead)->post("/transactions/{$tx->id}/review-entries", [
            'entry_type' => 'finding',
            'content' => '2nd finding: Supplementary ownership verification required.',
        ])->assertRedirect();

        $this->actingAs($planningHead)->post("/transactions/{$tx->id}/review-entries", [
            'entry_type' => 'recommendation',
            'content' => 'Require corrected consolidated survey plan before endorsement.',
            'proposed_next_target' => 'Sangguniang Bayan',
        ])->assertRedirect();

        $findings = TransactionReviewEntry::query()
            ->where('transaction_id', $tx->id)
            ->where('entry_type', TransactionReviewEntry::TYPE_FINDING)
            ->orderBy('entry_number')
            ->get();
        $recommendations = TransactionReviewEntry::query()
            ->where('transaction_id', $tx->id)
            ->where('entry_type', TransactionReviewEntry::TYPE_RECOMMENDATION)
            ->orderBy('entry_number')
            ->get();

        $this->assertCount(2, $findings);
        $this->assertSame([1, 2], $findings->pluck('entry_number')->all());
        $this->assertSame($linkedDoc->id, $findings[0]->document_id);
        $this->assertCount(1, $recommendations);
        $this->assertSame(1, $recommendations[0]->entry_number);
        $this->assertSame('Sangguniang Bayan', $recommendations[0]->proposed_next_target);

        // Audit log recorded
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => WorkflowTransaction::class,
            'entity_id' => $tx->id,
            'action' => 'transaction.review_entry_recorded',
        ]);

        // Eloquent append-only guard blocks update & delete
        $entry = $findings[0];
        $eloquentBlocked = false;
        try {
            $entry->update(['content' => 'Tampered finding']);
        } catch (LogicException) {
            $eloquentBlocked = true;
        }
        $this->assertTrue($eloquentBlocked, 'Eloquent guard must reject update on TransactionReviewEntry.');

        // Also prove PostgreSQL trigger blocks raw SQL UPDATE and DELETE (using savepoint so RefreshDatabase rollback stays clean)
        if (DB::getDriverName() === 'pgsql') {
            $updateFailed = false;
            try {
                DB::transaction(static function () use ($entry): void {
                    DB::table('transaction_review_entries')
                        ->where('id', $entry->id)
                        ->update(['content' => 'SQL tamper attempt']);
                });
            } catch (QueryException) {
                $updateFailed = true;
            }
            $this->assertTrue($updateFailed, 'PG16 append-only trigger must reject SQL UPDATE on transaction_review_entries.');

            $deleteFailed = false;
            try {
                DB::transaction(static function () use ($entry): void {
                    DB::table('transaction_review_entries')
                        ->where('id', $entry->id)
                        ->delete();
                });
            } catch (QueryException) {
                $deleteFailed = true;
            }
            $this->assertTrue($deleteFailed, 'PG16 append-only trigger must reject SQL DELETE on transaction_review_entries.');
        }
    }

    public function test_decision_c_explicit_non_terminal_recommend_action_and_forwarding_separation(): void
    {
        $this->seed();
        $origin = User::query()->where('email', 'engineering@talibon.demo')->firstOrFail();
        $planningHead = User::query()->where('email', 'planning@talibon.demo')->firstOrFail();
        $admin = User::query()->where('email', 'admin@talibon.demo')->firstOrFail();

        $planningStaff = $this->createOfficeStaff($planningHead->employee->department_id, 'Planner II');

        $workflow = app(TransactionWorkflowService::class);
        $tx = $workflow->create($origin, [
            'transaction_type' => 'document_review',
            'routing_direction' => 'incoming',
            'title' => 'Quarry Endorsement Test',
            'priority' => 'normal',
            'target_department_id' => $planningHead->employee->department_id,
            'action_required' => 'For Approval',
        ]);

        $tx = $workflow->transition($planningHead, $tx, 'mark_review', remarks: 'Received for evaluation.');

        // Ordinary staff (non-delegate) cannot record endorsement
        $this->actingAs($planningStaff)->post("/transactions/{$tx->id}/transition", [
            'action' => 'recommend',
            'remarks' => 'Unauthorized staff endorsement.',
        ])->assertForbidden();

        // System admin cannot record endorsement
        $this->actingAs($admin)->post("/transactions/{$tx->id}/transition", [
            'action' => 'recommend',
            'remarks' => 'Admin cannot endorse.',
        ])->assertForbidden();

        // Remarks are required for recommend
        $this->actingAs($planningHead)->post("/transactions/{$tx->id}/transition", [
            'action' => 'recommend',
            'remarks' => '   ',
        ])->assertSessionHasErrors('remarks');

        // Active validation delegate CAN record endorsement
        WorkRequestValidationDelegate::query()->create([
            'department_id' => $planningHead->employee->department_id,
            'user_id' => $planningStaff->id,
            'granted_by_user_id' => $planningHead->id,
            'granted_at' => now(),
            'notes' => 'Authorized technical reviewer',
        ]);

        $this->actingAs($planningStaff)->post("/transactions/{$tx->id}/transition", [
            'action' => 'recommend',
            'remarks' => 'Recommended for favorable consideration subject to regulatory clearances.',
        ])->assertRedirect();

        $tx->refresh();
        // Non-terminal: status remains for_review and current office unchanged!
        $this->assertSame('for_review', $tx->status);
        $this->assertSame($planningHead->employee->department_id, $tx->current_department_id);
        $this->assertNull($tx->completed_at);

        // Verify DRRAS presenter populates recommended sign-off cleanly
        $drras = $this->presentDrras($planningHead, $tx);
        $this->assertNotNull($drras['disposition']['recommended']);
        $this->assertSame($planningStaff->name, $drras['disposition']['recommended']['name']);
        $this->assertSame('Planner II', $drras['disposition']['recommended']['position']);
        $this->assertStringContainsString('not a certified PKI digital signature', $drras['disposition']['electronicAttributionNotice']);

        // Separately prove forwarding alone does NOT populate recommended!
        $txForwarded = $workflow->create($origin, [
            'transaction_type' => 'internal_request',
            'title' => 'Plain forward is not endorsement',
            'priority' => 'normal',
            'target_department_id' => $planningHead->employee->department_id,
            'action_required' => 'For Appropriate Action',
        ]);
        $txForwarded = $workflow->transition($planningHead, $txForwarded, 'forward', targetDepartmentId: $origin->employee->department_id, remarks: 'Routed back for update.');
        $drrasForwarded = $this->presentDrras($origin, $txForwarded);
        $this->assertNull($drrasForwarded['disposition']['recommended']);

        // Verify multi-hop routing table tracks actual Date/Time Received and Date/Time Released with ZERO fabrication
        $rows = $drrasForwarded['routingRows'];
        $this->assertCount(2, $rows);
        $this->assertNotNull($rows[0]['receivedAt']);
        $this->assertNotNull($rows[0]['releasedAt']);
        $this->assertNotNull($rows[1]['receivedAt']);
        $this->assertNull($rows[1]['releasedAt']); // Still held at receiving office!
    }

    public function test_decision_d_and_e_noted_disposition_and_mayor_approval_distinction(): void
    {
        $this->seed();
        $origin = User::query()->where('email', 'engineering@talibon.demo')->firstOrFail();
        $planningHead = User::query()->where('email', 'planning@talibon.demo')->firstOrFail();
        $mayor = User::query()->where('email', 'mayor@talibon.demo')->firstOrFail();
        $workflow = app(TransactionWorkflowService::class);

        // 1. Informational transaction closed -> Noted checked, Approved/Disapproved unchecked.
        $infoTx = $workflow->create($origin, [
            'transaction_type' => 'internal_request',
            'title' => 'Informational circular for filing',
            'priority' => 'normal',
            'target_department_id' => $planningHead->employee->department_id,
            'action_required' => 'For Information',
            'no_deadline' => true,
        ]);
        $infoTx->forceFill(['status' => 'closed', 'completed_at' => now()])->save();
        TransactionEvent::query()->create([
            'transaction_id' => $infoTx->id,
            'actor_user_id' => $planningHead->id,
            'action' => 'close',
            'from_department_id' => $planningHead->employee->department_id,
            'to_department_id' => $planningHead->employee->department_id,
            'previous_status' => 'for_review',
            'new_status' => 'closed',
            'remarks' => 'Noted and filed for office reference.',
        ]);

        $infoDrras = $this->presentDrras($planningHead, $infoTx->fresh());
        $this->assertTrue($infoDrras['disposition']['actionApproval']['notedChecked']);
        $this->assertFalse($infoDrras['disposition']['actionApproval']['approvedChecked']);
        $this->assertFalse($infoDrras['disposition']['actionApproval']['disapprovedChecked']);
        $this->assertSame('Noted (Closed)', $infoDrras['disposition']['actionApproval']['dispositionLabel']);

        // 2. Actionable transaction closed -> Noted MUST remain unchecked!
        $actionTx = $workflow->create($origin, [
            'transaction_type' => 'internal_request',
            'title' => 'Actionable engineering work closed',
            'priority' => 'normal',
            'target_department_id' => $planningHead->employee->department_id,
            'action_required' => 'For Appropriate Action',
        ]);
        $actionTx->forceFill(['status' => 'closed', 'completed_at' => now()])->save();
        TransactionEvent::query()->create([
            'transaction_id' => $actionTx->id,
            'actor_user_id' => $planningHead->id,
            'action' => 'close',
            'from_department_id' => $planningHead->employee->department_id,
            'to_department_id' => $planningHead->employee->department_id,
            'previous_status' => 'for_review',
            'new_status' => 'closed',
            'remarks' => 'Deliverable completed and closed.',
        ]);

        $actionDrras = $this->presentDrras($planningHead, $actionTx->fresh());
        $this->assertFalse($actionDrras['disposition']['actionApproval']['notedChecked']);
        $this->assertFalse($actionDrras['disposition']['actionApproval']['approvedChecked']);
        $this->assertFalse($actionDrras['disposition']['actionApproval']['disapprovedChecked']);
        $this->assertSame('Completed & Closed', $actionDrras['disposition']['actionApproval']['dispositionLabel']);

        // 3. Executive decision by Mayor -> Approved checked cleanly, Disapproved & Noted unchecked.
        $execTx = $workflow->create($origin, [
            'transaction_type' => 'internal_request',
            'title' => 'Executive endorsement for Mayor decision',
            'priority' => 'high',
            'target_department_id' => $planningHead->employee->department_id,
            'action_required' => 'For Approval',
        ]);
        $execTx = $workflow->transition($planningHead, $execTx, 'mark_review', remarks: 'Reviewed prior to executive referral.');
        $execTx = $workflow->transition($planningHead, $execTx, 'send_to_mayor', remarks: 'Endorsed to Office of the Mayor.');
        $execTx = $workflow->transition($mayor, $execTx, 'approve', remarks: 'Approved for implementation.');

        $execDrras = $this->presentDrras($mayor, $execTx->fresh());
        $this->assertTrue($execDrras['disposition']['actionApproval']['approvedChecked']);
        $this->assertFalse($execDrras['disposition']['actionApproval']['disapprovedChecked']);
        $this->assertFalse($execDrras['disposition']['actionApproval']['notedChecked']);
        $this->assertSame('Approved', $execDrras['disposition']['actionApproval']['dispositionLabel']);
        $this->assertNotNull($execDrras['disposition']['actionApproval']['decidedBy']);
        $this->assertSame($mayor->name, $execDrras['disposition']['actionApproval']['decidedBy']['name']);
    }

    public function test_historical_compatibility_and_truthful_null_direction_and_show_live_payload(): void
    {
        $this->seed();
        $origin = User::query()->where('email', 'engineering@talibon.demo')->firstOrFail();
        $planningHead = User::query()->where('email', 'planning@talibon.demo')->firstOrFail();

        // Simulate a historical transaction row created before Migration #73 with NULL routing_direction and NULL deadline_mode
        $legacy = WorkflowTransaction::query()->create([
            'reference_no' => 'TAL-2026-999001',
            'transaction_type' => 'document_review',
            'title' => 'Historical pre-DRRAS transaction',
            'description' => 'Recorded before DRRAS standardization.',
            'priority' => 'normal',
            'status' => 'for_review',
            'origin_department_id' => $origin->employee->department_id,
            'current_department_id' => $planningHead->employee->department_id,
            'created_by_user_id' => $origin->id,
            'action_required' => 'For Review',
            'routing_direction' => null,
            'deadline_mode' => null,
            'due_at' => null,
        ]);

        $drras = $this->presentDrras($planningHead, $legacy);
        $this->assertNull($drras['identification']['classification']['value']);
        $this->assertSame('Not recorded', $drras['identification']['classification']['label']);
        $this->assertSame('Not recorded', $drras['identification']['dueStatusText']);
        $this->assertSame([], $drras['technicalReview']['findings']);
        $this->assertSame([], $drras['technicalReview']['recommendations']);
        $this->assertNull($drras['disposition']['recommended']);
        $this->assertNull($drras['disposition']['actionApproval']['decidedBy']);

        // Live endpoint returns fresh drras payload for authorized viewer
        $this->actingAs($planningHead)
            ->getJson("/transactions/{$legacy->id}/live")
            ->assertOk()
            ->assertJsonPath('drras.identification.documentNo', 'TAL-2026-999001')
            ->assertJsonPath('drras.identification.priority.label', 'Routine')
            ->assertJsonPath('drras.identification.classification.label', 'Not recorded');

        // Unrelated office viewer gets 403 on Show and Live
        $unrelated = $this->createUnrelatedOfficeUser('TREASURY');
        $this->actingAs($unrelated)->get("/transactions/{$legacy->id}")->assertForbidden();
        $this->actingAs($unrelated)->getJson("/transactions/{$legacy->id}/live")->assertForbidden();
    }

    public function test_linked_correspondence_confidentiality_boundary_gates_drras_and_show_payloads(): void
    {
        $this->seed();
        $originHead = User::query()->where('email', 'engineering@talibon.demo')->firstOrFail();
        $planningHead = User::query()->where('email', 'planning@talibon.demo')->firstOrFail();
        $planningDeptId = (int) $planningHead->employee->department_id;

        $planningStaff = $this->createOfficeUserWithRole($planningDeptId, 'department_staff', 'Planning Aide');
        $planningHr = $this->createOfficeUserWithRole($planningDeptId, 'hr_officer', 'Planning HR Liaison');
        $systemAdmin = User::query()->where('role', 'system_admin')->first()
            ?? $this->createOfficeUserWithRole($planningDeptId, 'system_admin', 'System Administrator');

        $workflow = app(TransactionWorkflowService::class);

        // 1. Confidential correspondence linked to a routed transaction (origin ENG -> current MPDO)
        $confTx = $workflow->create($originHead, [
            'transaction_type' => 'document_review',
            'title' => 'Confidential linked matter for planning review',
            'priority' => 'high',
            'target_department_id' => $planningDeptId,
            'action_required' => 'For Review',
            'routing_direction' => WorkflowTransaction::DIRECTION_INCOMING,
        ]);

        CorrespondenceRecord::query()->create([
            'public_id' => (string) Str::uuid(),
            'external_reference_no' => 'CONF-EXT-2026-001',
            'municipal_reference_no' => 'CONF-MUN-2026-001',
            'source' => 'walk_in',
            'channel' => 'counter',
            'sender_name' => 'Protected Informant Alpha',
            'sender_organization' => 'Confidential Legal Counsel LLP',
            'sender_contact' => ['phone' => '0999-888-7777', 'email' => 'secret@counsel.test'],
            'subject' => 'Confidential linked matter for planning review',
            'received_at' => now()->subHours(2),
            'receiving_department_id' => $planningDeptId,
            'classification' => CorrespondenceClassification::Confidential,
            'lifecycle_state' => CorrespondenceLifecycleState::Routed,
            'workflow_transaction_id' => $confTx->id,
        ]);

        $confSecrets = [
            'Protected Informant Alpha',
            'Confidential Legal Counsel LLP',
            'secret@counsel.test',
            '0999-888-7777',
            'CONF-MUN-2026-001',
            'CONF-EXT-2026-001',
            'Recorded on linked incoming correspondence',
        ];

        // Authorized current-office department_head receives gated DRRAS correspondence metadata
        // while raw transaction.correspondence_record is never serialized in Inertia props.
        $headLive = $this->actingAs($planningHead)
            ->getJson("/transactions/{$confTx->id}/live")
            ->assertOk();
        $headLive->assertJsonPath('drras.identification.sourceDocumentNo', 'CONF-MUN-2026-001');
        $this->assertStringContainsString('Protected Informant Alpha', (string) $headLive->json('drras.identification.senderLabel'));
        $this->assertStringContainsString('secret@counsel.test', (string) $headLive->json('drras.identification.contactInfo'));

        $headShow = $this->actingAs($planningHead)->get("/transactions/{$confTx->id}")->assertOk();
        $headPage = $headShow->viewData('page');
        $this->assertArrayNotHasKey('correspondence_record', $headPage['props']['transaction']);
        $this->assertSame('CONF-MUN-2026-001', $headPage['props']['drras']['identification']['sourceDocumentNo']);

        // Unauthorized actors who CAN view the WorkflowTransaction MUST NOT see confidential correspondence metadata:
        // - same-office department_staff
        // - former-office department_head (origin ENG, no longer current office)
        foreach ([$planningStaff, $originHead] as $deniedActor) {
            $showResp = $this->actingAs($deniedActor)->get("/transactions/{$confTx->id}")->assertOk();
            $showPage = $showResp->viewData('page');
            $this->assertArrayNotHasKey('correspondence_record', $showPage['props']['transaction']);
            $showJson = json_encode($showPage['props'], JSON_THROW_ON_ERROR);
            foreach ($confSecrets as $secret) {
                $this->assertStringNotContainsString($secret, $showJson);
            }

            $liveResp = $this->actingAs($deniedActor)->getJson("/transactions/{$confTx->id}/live")->assertOk();
            $liveJson = (string) $liveResp->getContent();
            foreach ($confSecrets as $secret) {
                $this->assertStringNotContainsString($secret, $liveJson);
            }
        }

        // system_admin must also never receive correspondence metadata via presenter or endpoints
        $adminDrrasJson = json_encode($this->presentDrras($systemAdmin, $confTx->fresh()), JSON_THROW_ON_ERROR);
        foreach ($confSecrets as $secret) {
            $this->assertStringNotContainsString($secret, $adminDrrasJson);
        }

        // 2. Restricted correspondence: hr_officer (who has Confidential access) is DENIED; department_head is ALLOWED.
        $restTx = $workflow->create($originHead, [
            'transaction_type' => 'document_review',
            'title' => 'Restricted executive docket',
            'priority' => 'urgent',
            'target_department_id' => $planningDeptId,
            'action_required' => 'For Review',
            'routing_direction' => WorkflowTransaction::DIRECTION_INCOMING,
        ]);

        CorrespondenceRecord::query()->create([
            'public_id' => (string) Str::uuid(),
            'external_reference_no' => 'REST-EXT-2026-009',
            'municipal_reference_no' => 'REST-MUN-2026-009',
            'source' => 'walk_in',
            'channel' => 'counter',
            'sender_name' => 'Restricted Executive Counterparty',
            'sender_organization' => 'Restricted Oversight Bureau',
            'sender_contact' => ['email' => 'restricted@oversight.test'],
            'subject' => 'Restricted executive docket',
            'received_at' => now()->subHour(),
            'receiving_department_id' => $planningDeptId,
            'classification' => CorrespondenceClassification::Restricted,
            'lifecycle_state' => CorrespondenceLifecycleState::Routed,
            'workflow_transaction_id' => $restTx->id,
        ]);

        $restSecrets = [
            'Restricted Executive Counterparty',
            'Restricted Oversight Bureau',
            'restricted@oversight.test',
            'REST-MUN-2026-009',
            'REST-EXT-2026-009',
        ];

        $this->actingAs($planningHead)
            ->getJson("/transactions/{$restTx->id}/live")
            ->assertOk()
            ->assertJsonPath('drras.identification.sourceDocumentNo', 'REST-MUN-2026-009');

        $hrShow = $this->actingAs($planningHr)->get("/transactions/{$restTx->id}")->assertOk();
        $hrShowJson = json_encode($hrShow->viewData('page')['props'], JSON_THROW_ON_ERROR);
        $hrLiveJson = (string) $this->actingAs($planningHr)->getJson("/transactions/{$restTx->id}/live")->assertOk()->getContent();
        foreach ($restSecrets as $secret) {
            $this->assertStringNotContainsString($secret, $hrShowJson);
            $this->assertStringNotContainsString($secret, $hrLiveJson);
        }
    }

    public function test_date_only_document_received_at_omits_fabricated_midnight_time_flag(): void
    {
        $this->seed();
        $origin = User::query()->where('email', 'engineering@talibon.demo')->firstOrFail();
        $planningHead = User::query()->where('email', 'planning@talibon.demo')->firstOrFail();
        $workflow = app(TransactionWorkflowService::class);

        $dateOnlyTx = $workflow->create($origin, [
            'transaction_type' => 'document_review',
            'title' => 'Incoming filing with date-only receipt date',
            'priority' => 'normal',
            'target_department_id' => $planningHead->employee->department_id,
            'action_required' => 'For Review',
            'routing_direction' => WorkflowTransaction::DIRECTION_INCOMING,
            'document_received_at' => '2026-07-27',
            'external_sender_name' => 'Synthetic Applicant',
            'no_deadline' => true,
        ]);

        $dateOnlyDrras = $this->presentDrras($planningHead, $dateOnlyTx->fresh());
        $this->assertFalse($dateOnlyDrras['identification']['dateReceivedHasTime']);
        $this->assertFalse($dateOnlyDrras['routingRows'][0]['receivedAtHasTime']);

        $timedTx = $workflow->create($origin, [
            'transaction_type' => 'internal_request',
            'title' => 'Internal request with real creation timestamp',
            'priority' => 'normal',
            'target_department_id' => $planningHead->employee->department_id,
            'action_required' => 'For Appropriate Action',
            'routing_direction' => WorkflowTransaction::DIRECTION_INTERNAL,
        ]);

        $timedDrras = $this->presentDrras($planningHead, $timedTx->fresh());
        $this->assertTrue($timedDrras['identification']['dateReceivedHasTime']);
        $this->assertTrue($timedDrras['routingRows'][0]['receivedAtHasTime']);
    }

    private function createUnrelatedOfficeUser(string $deptCode): User
    {
        $dept = Department::query()->where('code', $deptCode)->first()
            ?? Department::query()->create([
                'code' => $deptCode,
                'name' => 'Municipal Treasury Office',
                'short_name' => 'Treasury',
                'branch' => 'executive',
                'is_active' => true,
                'is_routable' => true,
            ]);

        return $this->createOfficeStaff($dept->id, 'Revenue Clerk');
    }

    private function createOfficeStaff(int $departmentId, string $positionTitle): User
    {
        return $this->createOfficeUserWithRole($departmentId, 'employee', $positionTitle);
    }

    private function createOfficeUserWithRole(int $departmentId, string $role, string $positionTitle): User
    {
        $suffix = Str::lower(Str::random(6));
        $user = User::query()->create([
            'name' => "Synthetic Staff {$suffix}",
            'email' => "staff.{$suffix}@talibon.demo",
            'username' => "staff.{$suffix}",
            'password' => 'Password123!',
            'role' => $role,
            'is_active' => true,
            'account_status' => 'active',
        ]);

        Employee::query()->create([
            'user_id' => $user->id,
            'department_id' => $departmentId,
            'employee_number' => 'EMP-'.strtoupper($suffix),
            'first_name' => 'Synthetic',
            'last_name' => "Staff {$suffix}",
            'position_title' => $positionTitle,
            'employment_status' => 'active',
        ]);

        return $user->fresh('employee');
    }
}
