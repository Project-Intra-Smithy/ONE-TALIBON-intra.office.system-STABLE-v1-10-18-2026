<?php

declare(strict_types=1);

namespace Tests\Feature\WorkRequests;

use App\Domain\Workflow\WorkflowDefinitionResolver;
use App\Models\CalendarEvent;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkflowTransaction;
use App\Models\WorkRequestValidationDelegate;
use App\Services\CalendarService;
use App\Services\Custody\Broker\BrokerRootAttestation;
use App\Services\Custody\Broker\ProcessStorageBrokerClient;
use App\Services\Custody\Contracts\StorageBrokerClient;
use App\Services\EmployeeLifecycleService;
use App\Services\TransactionWorkflowService;
use App\Services\WorkRequestCalendarProjectionReconciler;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class WorkRequestDirectAssignmentAndValidationTest extends TestCase
{
    /** @var list<int> */
    private array $createdTxIds = [];

    /** @var list<int> */
    private array $createdDelegateIds = [];

    /** @var list<int> */
    private array $createdUserIds = [];

    /** @var list<int> */
    private array $createdEmployeeIds = [];

    /** @var list<int> */
    private array $createdDepartmentIds = [];

    /** @var list<string> */
    private array $createdNamespaces = [];

    protected function tearDown(): void
    {
        try {
            if ($this->createdTxIds !== []) {
                $eventIds = DB::table('transaction_events')
                    ->whereIn('transaction_id', $this->createdTxIds)
                    ->pluck('id')
                    ->all();
                $opIds = DB::table('ops009_close_audit_bindings')
                    ->whereIn('transaction_id', $this->createdTxIds)
                    ->pluck('operation_id')
                    ->all();
                $auditIds = DB::table('ops009_close_audit_bindings')
                    ->whereIn('transaction_id', $this->createdTxIds)
                    ->pluck('audit_id')
                    ->all();

                DB::table('ops009_origin_delivery_exceptions')->whereIn('transaction_id', $this->createdTxIds)->delete();
                DB::table('ops009_close_audit_bindings')->whereIn('transaction_id', $this->createdTxIds)->delete();
                if ($opIds !== []) {
                    DB::table('legacy_custody.operations')->whereIn('operation_id', $opIds)->delete();
                }
                DB::table('calendar_events')
                    ->where('source_domain', 'transaction')
                    ->whereIn('source_id', $this->createdTxIds)
                    ->delete();
                DB::table('platform_notifications')->whereIn('source_id', $this->createdTxIds)->delete();
                DB::table('document_links')->whereIn('linkable_id', $this->createdTxIds)->delete();
                if ($eventIds !== []) {
                    DB::table('document_links')->whereIn('linkable_id', $eventIds)->delete();
                }
                if ($opIds !== []) {
                    DB::table('documents')->whereIn('custody_operation_id', $opIds)->delete();
                }
                DB::table('transactions')->whereIn('id', $this->createdTxIds)->delete();
                if ($auditIds !== []) {
                    DB::table('audit_logs')->whereIn('id', $auditIds)->delete();
                }
            }
            if ($this->createdDelegateIds !== []) {
                DB::table('work_request_validation_delegates')->whereIn('id', $this->createdDelegateIds)->delete();
            }
            if ($this->createdEmployeeIds !== []) {
                DB::table('work_request_validation_delegates')
                    ->whereIn('user_id', $this->createdUserIds)
                    ->delete();
                $movementIds = DB::table('employee_movements')
                    ->whereIn('employee_id', $this->createdEmployeeIds)
                    ->pluck('id')
                    ->all();
                if ($movementIds !== []) {
                    DB::table('employee_movement_tasks')->whereIn('employee_movement_id', $movementIds)->delete();
                    DB::table('employee_movements')->whereIn('id', $movementIds)->delete();
                }
            }
            if ($this->createdNamespaces !== []) {
                DB::table('legacy_custody.namespaces')->whereIn('namespace_id', $this->createdNamespaces)->delete();
            }
            if ($this->createdUserIds !== []) {
                DB::table('audit_logs')->whereIn('actor_user_id', $this->createdUserIds)->delete();
                DB::table('platform_notifications')->whereIn('user_id', $this->createdUserIds)->delete();
            }
            if ($this->createdEmployeeIds !== []) {
                DB::table('employees')->whereIn('id', $this->createdEmployeeIds)->delete();
            }
            if ($this->createdUserIds !== []) {
                DB::table('users')->whereIn('id', $this->createdUserIds)->delete();
            }
            if ($this->createdDepartmentIds !== []) {
                DB::table('departments')->whereIn('id', $this->createdDepartmentIds)->delete();
            }
        } catch (\Throwable) {
            // Best-effort cleanup on disposable PG16 test DB.
        }

        parent::tearDown();
    }

    public function test_direct_recipient_eligibility_rejects_separated_suspended_inactive_and_cross_office_targets(): void
    {
        $mpdo = $this->makeOffice('C2ELMPDO', 'C2 Eligibility Planning', 'Planning');
        $eng = $this->makeOffice('C2ELENG', 'C2 Eligibility Engineering', 'Engineering');

        $requester = $this->makeActor('department_staff', $mpdo, 'C2EL-REQ', 'MPDO Requester');
        $engHead = $this->makeActor('department_head', $eng, 'C2EL-ENG-H', 'ENG Head');
        $engEligible = $this->makeActor('department_staff', $eng, 'C2EL-ENG-OK', 'ENG Eligible');
        $engSeparated = $this->makeActor('department_staff', $eng, 'C2EL-ENG-SEP', 'ENG Separated', separated: true);
        $engSuspended = $this->makeActor('department_staff', $eng, 'C2EL-ENG-SUS', 'ENG Suspended', suspended: true);
        $engInactiveEmp = $this->makeActor('department_staff', $eng, 'C2EL-ENG-INACT', 'ENG Inactive Emp', employmentStatus: 'inactive');

        // Creation options exclude separated, suspended, and inactive employees, and exclude requester self in own office.
        $createPage = $this->actingAs($requester)->get('/transactions/create')->assertOk();
        $assignableIds = collect($createPage->inertiaProps('assignableEmployees'))->pluck('id')->all();
        $this->assertContains($engEligible->employee->id, $assignableIds);
        $this->assertContains($engHead->employee->id, $assignableIds);
        $this->assertNotContains($engSeparated->employee->id, $assignableIds);
        $this->assertNotContains($engSuspended->employee->id, $assignableIds);
        $this->assertNotContains($engInactiveEmp->employee->id, $assignableIds);
        $this->assertNotContains($requester->employee->id, $assignableIds);

        // POST /transactions rejects separated, suspended, inactive, and cross-office assignees.
        foreach ([$engSeparated, $engSuspended, $engInactiveEmp, $requester] as $ineligible) {
            $this->actingAs($requester)
                ->post('/transactions', [
                    'transaction_type' => 'internal_request',
                    'title' => 'Ineligible recipient rejection test',
                    'priority' => 'normal',
                    'target_department_id' => $eng->id,
                    'assigned_employee_id' => $ineligible->employee->id,
                    'action_required' => 'For Information',
                ])
                ->assertSessionHasErrors('assigned_employee_id');
        }

        // Eligible inter-office direct assignment succeeds with assignment_sequence = 1.
        $this->actingAs($requester)
            ->post('/transactions', [
                'transaction_type' => 'internal_request',
                'title' => 'Eligible inter-office direct assignment',
                'priority' => 'high',
                'target_department_id' => $eng->id,
                'assigned_employee_id' => $engEligible->employee->id,
                'action_required' => 'For Information',
            ])
            ->assertRedirect();

        $tx = WorkflowTransaction::query()->latest('id')->firstOrFail();
        $this->createdTxIds[] = (int) $tx->id;
        $this->assertSame(WorkflowTransaction::MODE_INTER_OFFICE, $tx->request_mode);
        $this->assertSame((int) $engEligible->employee->id, (int) $tx->assigned_employee_id);
        $this->assertSame(1, (int) $tx->assignment_sequence);

        // Live assignableEmployees also excludes ineligible staff.
        $live = $this->actingAs($engHead)->getJson("/transactions/{$tx->id}/live")->assertOk()->json();
        $liveIds = collect($live['assignableEmployees'])->pluck('id')->all();
        $this->assertContains($engEligible->employee->id, $liveIds);
        $this->assertNotContains($engSeparated->employee->id, $liveIds);
        $this->assertNotContains($engSuspended->employee->id, $liveIds);
        $this->assertNotContains($engInactiveEmp->employee->id, $liveIds);

        // Reassign transition rejects separated, suspended, inactive, and no-op same employee.
        foreach ([$engSeparated, $engSuspended, $engInactiveEmp, $engEligible] as $badTarget) {
            $this->actingAs($engHead)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'assign',
                    'assigned_employee_id' => $badTarget->employee->id,
                ])
                ->assertSessionHasErrors('assigned_employee_id');
        }
    }

    public function test_same_office_peer_lifecycle_acknowledgment_reassignment_invalidation_and_head_n03_closure(): void
    {
        Storage::fake('local');

        $mpdo = $this->makeOffice('C2PEERMP', 'C2 Peer Planning', 'Planning');
        $eng = $this->makeOffice('C2PEEREN', 'C2 Peer Engineering', 'Engineering');

        $head = $this->makeActor('department_head', $mpdo, 'C2P-HEAD', 'MPDO Head');
        $requester = $this->makeActor('department_staff', $mpdo, 'C2P-REQ', 'MPDO Requester');
        $colleagueA = $this->makeActor('department_staff', $mpdo, 'C2P-COLA', 'MPDO Colleague A');
        $colleagueB = $this->makeActor('department_staff', $mpdo, 'C2P-COLB', 'MPDO Colleague B');
        $outsider = $this->makeActor('department_head', $eng, 'C2P-OUT', 'ENG Outsider');

        [$broker, $vaultBase] = $this->bindRealN03Broker();

        $priorCloseAuditDef = null;
        $appliedPreFinalizeGrants = false;
        $currentDef = DB::selectOne(
            "SELECT pg_get_functiondef(p.oid) AS def FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'public' AND p.proname = 'ops009_verify_close_audit' LIMIT 1",
        )?->def;
        if (is_string($currentDef) && ! str_contains($currentDef, 'work_request_validation_delegates')) {
            $priorCloseAuditDef = $currentDef;
            $finalizeSql = (string) file_get_contents(database_path('deployment/finalize.sql'));
            if (preg_match('/CREATE OR REPLACE FUNCTION public\.ops009_verify_close_audit\(\).*?END \$guard\$;/s', $finalizeSql, $m) === 1) {
                DB::unprepared('GRANT SELECT (id,department_id,user_id,revoked_at) ON TABLE public.work_request_validation_delegates TO n03_command');
                DB::unprepared('GRANT SELECT (request_mode,assignment_sequence,assignment_acknowledged_at,assignment_acknowledged_by_user_id,assignment_acknowledged_sequence,output_submitted_by_user_id) ON TABLE public.transactions TO n03_command');
                DB::unprepared($m[0]);
                $appliedPreFinalizeGrants = true;
            }
        }

        try {
            // Self-assignment and unassigned same-office request are rejected.
            $this->actingAs($requester)
                ->post('/transactions', [
                    'transaction_type' => 'internal_request',
                    'title' => 'Self peer request blocked',
                    'priority' => 'normal',
                    'target_department_id' => $mpdo->id,
                    'assigned_employee_id' => $requester->employee->id,
                    'action_required' => 'For Appropriate Action',
                ])
                ->assertSessionHasErrors('assigned_employee_id');

            $this->actingAs($requester)
                ->post('/transactions', [
                    'transaction_type' => 'internal_request',
                    'title' => 'Unassigned peer request blocked',
                    'priority' => 'normal',
                    'target_department_id' => $mpdo->id,
                    'action_required' => 'For Appropriate Action',
                ])
                ->assertSessionHasErrors('assigned_employee_id');

            // Valid same-department official colleague request succeeds.
            $taskCountBefore = Task::query()->count();
            $this->actingAs($requester)
                ->post('/transactions', [
                    'transaction_type' => 'internal_request',
                    'title' => 'Verify zoning parcel boundary notes',
                    'priority' => 'high',
                    'target_department_id' => $mpdo->id,
                    'assigned_employee_id' => $colleagueA->employee->id,
                    'action_required' => 'For Appropriate Action',
                    'due_at' => now()->addDays(2)->toDateString(),
                ])
                ->assertRedirect();

            // Private Individual Tasks remain completely untouched.
            $this->assertSame($taskCountBefore, Task::query()->count());

            $tx = WorkflowTransaction::query()->latest('id')->firstOrFail();
            $this->createdTxIds[] = (int) $tx->id;
            $this->assertSame(WorkflowTransaction::MODE_INTRA_OFFICE_DIRECT, $tx->request_mode);
            $this->assertSame($mpdo->id, (int) $tx->origin_department_id);
            $this->assertSame($mpdo->id, (int) $tx->current_department_id);
            $this->assertSame(1, (int) $tx->assignment_sequence);

            // Departmental oversight & cross-office privacy.
            $this->actingAs($head)->get("/transactions/{$tx->id}")->assertOk();
            $this->actingAs($colleagueA)->get("/transactions/{$tx->id}")->assertOk();
            $this->actingAs($outsider)->get("/transactions/{$tx->id}")->assertForbidden();
            $this->actingAs($outsider)->getJson("/transactions/{$tx->id}/live")->assertForbidden();

            // Calendar projection created for same-office deadline.
            $this->assertDatabaseHas('calendar_events', [
                'event_key' => 'transaction-due-'.$tx->id,
                'source_domain' => 'transaction',
                'source_id' => $tx->id,
                'department_id' => $mpdo->id,
                'status' => 'scheduled',
            ]);

            // Non-assignees cannot acknowledge; Colleague A acknowledges sequence 1.
            $this->actingAs($head)->post("/transactions/{$tx->id}/transition", ['action' => 'acknowledge'])->assertForbidden();
            $this->actingAs($requester)->post("/transactions/{$tx->id}/transition", ['action' => 'acknowledge'])->assertForbidden();
            $this->actingAs($colleagueB)->post("/transactions/{$tx->id}/transition", ['action' => 'acknowledge'])->assertForbidden();

            $this->actingAs($colleagueA)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'acknowledge',
                    'expected_assignment_sequence' => 1,
                ])
                ->assertRedirect();

            $tx->refresh();
            $this->assertTrue($tx->isCurrentAssignmentAcknowledged());
            $this->assertSame(1, (int) $tx->assignment_acknowledged_sequence);
            $this->assertSame($colleagueA->id, (int) $tx->assignment_acknowledged_by_user_id);

            // Duplicate acknowledgment for same sequence is denied.
            $this->actingAs($colleagueA)
                ->post("/transactions/{$tx->id}/transition", ['action' => 'acknowledge'])
                ->assertForbidden();

            // Non-head colleague cannot reassign; Department Head reassigns A -> B.
            $this->actingAs($requester)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'assign',
                    'assigned_employee_id' => $colleagueB->employee->id,
                ])
                ->assertForbidden();

            $this->actingAs($head)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'assign',
                    'assigned_employee_id' => $colleagueB->employee->id,
                    'expected_assignment_sequence' => 1,
                    'remarks' => 'Balancing office workload.',
                ])
                ->assertRedirect();

            $tx->refresh();
            $this->assertSame((int) $colleagueB->employee->id, (int) $tx->assigned_employee_id);
            $this->assertSame(2, (int) $tx->assignment_sequence);
            $this->assertFalse($tx->isCurrentAssignmentAcknowledged());
            $this->assertNull($tx->assignment_acknowledged_at);

            $reassignEvent = $tx->events()->where('action', 'assign')->latest('id')->firstOrFail();
            $this->assertSame((int) $colleagueA->employee->id, (int) $reassignEvent->from_assigned_employee_id);
            $this->assertSame((int) $colleagueB->employee->id, (int) $reassignEvent->to_assigned_employee_id);

            // Obsolete assignment authority immediately invalidated: former assignee A cannot ack, mark_review, or submit_output.
            $this->actingAs($colleagueA)->post("/transactions/{$tx->id}/transition", ['action' => 'acknowledge'])->assertForbidden();
            $this->actingAs($colleagueA)->post("/transactions/{$tx->id}/transition", ['action' => 'mark_review'])->assertForbidden();

            // Stale expected_assignment_sequence returns 409 Conflict without mutating DB.
            $this->actingAs($colleagueB)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'acknowledge',
                    'expected_assignment_sequence' => 1,
                ])
                ->assertStatus(409);
            $this->assertFalse($tx->fresh()->isCurrentAssignmentAcknowledged());

            // Colleague B acknowledges sequence 2 and moves to for_review.
            $this->actingAs($colleagueB)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'acknowledge',
                    'expected_assignment_sequence' => 2,
                ])
                ->assertRedirect();
            $this->assertTrue($tx->fresh()->isCurrentAssignmentAcknowledged());

            // Intra-office boundedness: forward/send_to_mayor/return_origin are rejected.
            $this->actingAs($colleagueB)
                ->post("/transactions/{$tx->id}/transition", ['action' => 'mark_review'])
                ->assertRedirect();
            $this->actingAs($colleagueB)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'forward',
                    'target_department_id' => $eng->id,
                ])
                ->assertSessionHasErrors('action');
            $this->actingAs($colleagueB)
                ->post("/transactions/{$tx->id}/transition", ['action' => 'send_to_mayor'])
                ->assertSessionHasErrors('action');

            // Former assignee A cannot submit output; Colleague B submits output with PDF.
            $this->actingAs($colleagueA)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'submit_output',
                    'remarks' => 'Obsolete assignee attempt.',
                ])
                ->assertForbidden();

            $pdf = UploadedFile::fake()->createWithContent('zoning-notes-v1.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
            $this->actingAs($colleagueB)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'submit_output',
                    'remarks' => 'Completed parcel verification notes v1.',
                    'evidence' => [$pdf],
                ])
                ->assertRedirect();

            $tx->refresh();
            $this->assertSame('for_acceptance', $tx->status);
            $this->assertSame($colleagueB->id, (int) $tx->output_submitted_by_user_id);

            // Rule D / AR-03: Submitter B and non-delegated requester cannot close or return_for_revision.
            foreach ([$colleagueB, $requester, $colleagueA, $outsider] as $unauthorized) {
                $this->actingAs($unauthorized)
                    ->post("/transactions/{$tx->id}/transition", [
                        'action' => 'close',
                        'remarks' => 'Unauthorized close attempt.',
                    ])
                    ->assertForbidden();
                $this->actingAs($unauthorized)
                    ->post("/transactions/{$tx->id}/transition", [
                        'action' => 'return_for_revision',
                        'remarks' => 'Unauthorized revision attempt.',
                    ])
                    ->assertForbidden();
            }

            // Head returns for revision -> returned in same office, output_submitted_by_user_id cleared.
            $this->actingAs($head)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'return_for_revision',
                    'remarks' => 'Please attach lot bearings summary.',
                ])
                ->assertRedirect();

            $tx->refresh();
            $this->assertSame('returned', $tx->status);
            $this->assertSame($mpdo->id, (int) $tx->current_department_id);
            $this->assertNull($tx->output_submitted_by_user_id);

            // Colleague B resubmits -> Head validates & closes via REAL N03 custody path!
            $this->actingAs($colleagueB)->post("/transactions/{$tx->id}/transition", ['action' => 'mark_review'])->assertRedirect();
            $this->actingAs($colleagueB)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'submit_output',
                    'remarks' => 'Resubmitted with lot bearings summary.',
                ])
                ->assertRedirect();

            $this->actingAs($head)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'close',
                    'remarks' => 'Independently validated and accepted by department head.',
                ])
                ->assertRedirect();

            $tx->refresh();
            $this->assertSame('closed', $tx->status);
            $this->assertNotNull($tx->completed_at);

            $closeEvent = $tx->events()->where('action', 'close')->sole();
            $this->assertSame($head->id, (int) $closeEvent->actor_user_id);
            $binding = DB::table('ops009_close_audit_bindings')
                ->where('transaction_id', $tx->id)
                ->where('transaction_event_id', $closeEvent->id)
                ->sole();
            $this->assertSame(1, DB::table('legacy_custody.terminal_receipts')
                ->where('operation_id', $binding->operation_id)
                ->where('outcome', 'COMMITTED')
                ->count());

            // Origin completion notice delivered to requester in same office.
            $this->assertDatabaseHas('platform_notifications', [
                'user_id' => $requester->id,
                'source_id' => $tx->id,
                'title' => 'Transaction completed',
            ]);

            // Calendar projection marked completed on terminal closure.
            $this->assertSame('completed', CalendarEvent::query()->where('event_key', 'transaction-due-'.$tx->id)->value('status'));
        } finally {
            if ($appliedPreFinalizeGrants && is_string($priorCloseAuditDef)) {
                DB::unprepared($priorCloseAuditDef);
                DB::unprepared('REVOKE SELECT ON TABLE public.work_request_validation_delegates FROM n03_command');
            }
            $this->cleanupN03Broker($vaultBase);
        }
    }

    public function test_head_submitter_cannot_self_approve_holds_safely_pending_and_designated_alternate_closes_via_n03(): void
    {
        $mpdo = $this->makeOffice('C2ALTMP', 'C2 Alternate Planning', 'Planning');
        $eng = $this->makeOffice('C2ALTEN', 'C2 Alternate Engineering', 'Engineering');

        $head = $this->makeActor('department_head', $mpdo, 'C2A-HEAD', 'MPDO Head');
        $requester = $this->makeActor('department_staff', $mpdo, 'C2A-REQ', 'MPDO Requester');
        $alternate = $this->makeActor('department_staff', $mpdo, 'C2A-ALT', 'MPDO Alternate Validator');
        $otherOfficeStaff = $this->makeActor('department_staff', $eng, 'C2A-OTH', 'ENG Staff');

        [$broker, $vaultBase] = $this->bindRealN03Broker();

        $priorCloseAuditDef = null;
        $appliedPreFinalizeGrants = false;
        $currentDef = DB::selectOne(
            "SELECT pg_get_functiondef(p.oid) AS def FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'public' AND p.proname = 'ops009_verify_close_audit' LIMIT 1",
        )?->def;
        if (is_string($currentDef) && ! str_contains($currentDef, 'work_request_validation_delegates')) {
            $priorCloseAuditDef = $currentDef;
            $finalizeSql = (string) file_get_contents(database_path('deployment/finalize.sql'));
            if (preg_match('/CREATE OR REPLACE FUNCTION public\.ops009_verify_close_audit\(\).*?END \$guard\$;/s', $finalizeSql, $m) === 1) {
                DB::unprepared('GRANT SELECT (id,department_id,user_id,revoked_at) ON TABLE public.work_request_validation_delegates TO n03_command');
                DB::unprepared('GRANT SELECT (request_mode,assignment_sequence,assignment_acknowledged_at,assignment_acknowledged_by_user_id,assignment_acknowledged_sequence,output_submitted_by_user_id) ON TABLE public.transactions TO n03_command');
                DB::unprepared($m[0]);
                $appliedPreFinalizeGrants = true;
            }
        }

        try {
            // Requester sends same-office request directly to Department Head.
            $workflow = app(TransactionWorkflowService::class);
            $tx = $workflow->create($requester, [
                'transaction_type' => 'internal_request',
                'title' => 'Department head technical sign-off deliverable',
                'priority' => 'high',
                'target_department_id' => $mpdo->id,
                'assigned_employee_id' => $head->employee->id,
                'action_required' => 'For Review',
            ]);
            $this->createdTxIds[] = (int) $tx->id;

            $tx = $workflow->transition($head, $tx, 'mark_review');
            $tx = $workflow->transition($head, $tx, 'submit_output', remarks: 'Head submitted technical deliverable.');
            $this->assertSame('for_acceptance', $tx->status);
            $this->assertSame($head->id, (int) $tx->output_submitted_by_user_id);

            // 1. Head CANNOT self-approve or self-return; safe pending disposition advertised.
            $this->actingAs($head)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'close',
                    'remarks' => 'Head self-approval attempt must fail.',
                ])
                ->assertForbidden();
            $this->actingAs($head)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'return_for_revision',
                    'remarks' => 'Head self-revision attempt must fail.',
                ])
                ->assertForbidden();

            $livePending = $this->actingAs($head)->getJson("/transactions/{$tx->id}/live")->assertOk()->json();
            $this->assertTrue($livePending['transaction']['pending_alternate_validator']);
            $this->assertFalse($livePending['permissions']['canClose']);

            // 2. Alternate designation authorization negatives: non-head 403, cross-office 403, self 422.
            $this->actingAs($requester)
                ->post('/work-requests/validation-delegates', ['user_id' => $alternate->id])
                ->assertForbidden();
            $this->actingAs($head)
                ->post('/work-requests/validation-delegates', ['user_id' => $otherOfficeStaff->id])
                ->assertForbidden();
            $this->actingAs($head)
                ->post('/work-requests/validation-delegates', ['user_id' => $head->id])
                ->assertSessionHasErrors('user_id');

            // 3. Head designates eligible same-office Alternate Validator.
            $this->actingAs($head)
                ->post('/work-requests/validation-delegates', [
                    'user_id' => $alternate->id,
                    'notes' => 'Synthetic alternate validator for independent review.',
                ])
                ->assertRedirect();

            $delegate = WorkRequestValidationDelegate::query()->latest('id')->firstOrFail();
            $this->createdDelegateIds[] = (int) $delegate->id;

            // Duplicate active designation rejected with 409; delegate cannot delegate onward (403).
            $this->actingAs($head)
                ->post('/work-requests/validation-delegates', ['user_id' => $alternate->id])
                ->assertStatus(409);
            $this->actingAs($alternate)
                ->post('/work-requests/validation-delegates', ['user_id' => $requester->id])
                ->assertForbidden();

            // Live snapshot now reflects available non-submitting alternate validator.
            $liveReady = $this->actingAs($alternate)->getJson("/transactions/{$tx->id}/live")->assertOk()->json();
            $this->assertFalse($liveReady['transaction']['pending_alternate_validator']);
            $this->assertTrue($liveReady['permissions']['canClose']);

            // 4. Designated Alternate Validator closes Head-submitted output via REAL N03 custody!
            $this->actingAs($alternate)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'close',
                    'remarks' => 'Independently verified by designated office alternate.',
                ])
                ->assertRedirect();

            $tx->refresh();
            $this->assertSame('closed', $tx->status);
            $closeEvent = $tx->events()->where('action', 'close')->sole();
            $this->assertSame($alternate->id, (int) $closeEvent->actor_user_id);
            $binding = DB::table('ops009_close_audit_bindings')
                ->where('transaction_id', $tx->id)
                ->where('transaction_event_id', $closeEvent->id)
                ->sole();
            $this->assertSame(1, DB::table('legacy_custody.terminal_receipts')
                ->where('operation_id', $binding->operation_id)
                ->where('outcome', 'COMMITTED')
                ->count());

            // 5. Alternate validator STILL cannot self-approve their own output.
            $altOwnTx = $workflow->create($requester, [
                'transaction_type' => 'internal_request',
                'title' => 'Alternate self-approval must remain blocked',
                'priority' => 'normal',
                'target_department_id' => $mpdo->id,
                'assigned_employee_id' => $alternate->employee->id,
                'action_required' => 'For Review',
            ]);
            $this->createdTxIds[] = (int) $altOwnTx->id;
            $altOwnTx = $workflow->transition($alternate, $altOwnTx, 'mark_review');
            $altOwnTx = $workflow->transition($alternate, $altOwnTx, 'submit_output', remarks: 'Alternate submitted own output.');
            $this->actingAs($alternate)
                ->post("/transactions/{$altOwnTx->id}/transition", [
                    'action' => 'close',
                    'remarks' => 'Alternate self-approval attempt.',
                ])
                ->assertForbidden();

            // 6. Manual revocation immediately removes alternate authority and is terminal at PG16 trigger level.
            $this->actingAs($head)
                ->delete("/work-requests/validation-delegates/{$delegate->id}", ['reason' => 'end_of_oic_term'])
                ->assertRedirect();
            $delegate->refresh();
            $this->assertNotNull($delegate->revoked_at);
            $this->assertSame('end_of_oic_term', $delegate->revocation_reason);

            $threwTrigger = false;
            try {
                DB::table('work_request_validation_delegates')
                    ->where('id', $delegate->id)
                    ->update(['revoked_at' => null]);
            } catch (QueryException $e) {
                $threwTrigger = str_contains($e->getMessage(), 'terminal and immutable');
            }
            $this->assertTrue($threwTrigger, 'PostgreSQL terminal revocation trigger must refuse un-revoking a delegate.');
        } finally {
            if ($appliedPreFinalizeGrants && is_string($priorCloseAuditDef)) {
                DB::unprepared($priorCloseAuditDef);
                DB::unprepared('REVOKE SELECT ON TABLE public.work_request_validation_delegates FROM n03_command');
            }
            $this->cleanupN03Broker($vaultBase);
        }
    }

    public function test_delegate_lifecycle_revocation_on_transfer_and_suspension_and_non_destructive_reversal(): void
    {
        $mpdo = $this->makeOffice('C2REVMP', 'C2 Lifecycle Planning', 'Planning');
        $eng = $this->makeOffice('C2REVEN', 'C2 Lifecycle Engineering', 'Engineering');

        $hrAdmin = $this->makeActor('system_admin', $mpdo, 'C2L-ADM', 'Lifecycle SysAdmin');
        $head = $this->makeActor('department_head', $mpdo, 'C2L-HEAD', 'MPDO Head');
        $requester = $this->makeActor('department_staff', $mpdo, 'C2L-REQ', 'MPDO Requester');
        $staffTransfer = $this->makeActor('department_staff', $mpdo, 'C2L-TRN', 'MPDO Transferring Staff');
        $staffSuspend = $this->makeActor('department_staff', $mpdo, 'C2L-SUS', 'MPDO Suspending Staff');

        // Grant alternate validator to both staff.
        $this->actingAs($head)->post('/work-requests/validation-delegates', ['user_id' => $staffTransfer->id])->assertRedirect();
        $grantTransfer = WorkRequestValidationDelegate::query()->where('user_id', $staffTransfer->id)->latest('id')->firstOrFail();
        $this->createdDelegateIds[] = (int) $grantTransfer->id;

        $this->actingAs($head)->post('/work-requests/validation-delegates', ['user_id' => $staffSuspend->id])->assertRedirect();
        $grantSuspend = WorkRequestValidationDelegate::query()->where('user_id', $staffSuspend->id)->latest('id')->firstOrFail();
        $this->createdDelegateIds[] = (int) $grantSuspend->id;

        // 1. Supported transfer via EmployeeLifecycleService::applyMovement() permanently revokes delegate.
        $this->actingAs($hrAdmin);
        app(EmployeeLifecycleService::class)->applyMovement($hrAdmin, $staffTransfer->employee, [
            'movement_type' => 'transfer',
            'effective_date' => now()->toDateString(),
            'to_department_id' => $eng->id,
            'reason' => 'Synthetic office transfer qualification.',
        ]);

        $grantTransfer->refresh();
        $this->assertNotNull($grantTransfer->revoked_at);
        $this->assertSame('department_transfer', $grantTransfer->revocation_reason);

        // Moving back does NOT restore prior designation.
        app(EmployeeLifecycleService::class)->applyMovement($hrAdmin, $staffTransfer->employee->fresh(), [
            'movement_type' => 'transfer',
            'effective_date' => now()->toDateString(),
            'to_department_id' => $mpdo->id,
            'reason' => 'Synthetic return to prior office.',
        ]);
        $this->assertSame(0, WorkRequestValidationDelegate::query()->active()->where('user_id', $staffTransfer->id)->count());

        // 2. Account suspension permanently revokes delegate; reactivation does NOT restore it.
        $staffSuspend->update([
            'is_active' => false,
            'account_status' => 'suspended',
            'suspended_at' => now(),
        ]);
        $grantSuspend->refresh();
        $this->assertNotNull($grantSuspend->revoked_at);

        $staffSuspend->update([
            'is_active' => true,
            'account_status' => 'active',
            'suspended_at' => null,
        ]);
        $this->assertSame(0, WorkRequestValidationDelegate::query()->active()->where('user_id', $staffSuspend->id)->count());

        // 3. Non-destructive reversal: disable WORK_REQUEST_INTRA_OFFICE_DIRECT_ENABLED while an item is in flight.
        config(['workflow.intra_office_direct.enabled' => true]);
        $workflow = app(TransactionWorkflowService::class);
        $inFlight = $workflow->create($requester, [
            'transaction_type' => 'internal_request',
            'title' => 'In-flight peer request before reversal',
            'priority' => 'normal',
            'target_department_id' => $mpdo->id,
            'assigned_employee_id' => $staffSuspend->employee->id,
            'action_required' => 'For Appropriate Action',
        ]);
        $this->createdTxIds[] = (int) $inFlight->id;

        config(['workflow.intra_office_direct.enabled' => false]);

        // New same-office creation is immediately blocked.
        $this->actingAs($requester)
            ->post('/transactions', [
                'transaction_type' => 'internal_request',
                'title' => 'New peer request must be blocked after reversal',
                'priority' => 'normal',
                'target_department_id' => $mpdo->id,
                'assigned_employee_id' => $staffSuspend->employee->id,
                'action_required' => 'For Appropriate Action',
            ])
            ->assertSessionHasErrors('target_department_id');

        // Existing in-flight same-office item remains readable, acknowledgeable, submittable, and reconcilable!
        $this->actingAs($staffSuspend)->get("/transactions/{$inFlight->id}")->assertOk();
        $this->actingAs($staffSuspend)
            ->post("/transactions/{$inFlight->id}/transition", ['action' => 'acknowledge'])
            ->assertRedirect();
        $this->actingAs($staffSuspend)
            ->post("/transactions/{$inFlight->id}/transition", ['action' => 'mark_review'])
            ->assertRedirect();
        $this->actingAs($staffSuspend)
            ->post("/transactions/{$inFlight->id}/transition", [
                'action' => 'submit_output',
                'remarks' => 'Submitted after feature reversal.',
            ])
            ->assertRedirect();
        $this->assertSame('for_acceptance', $inFlight->fresh()->status);

        $this->actingAs($head)
            ->post("/transactions/{$inFlight->id}/transition", [
                'action' => 'return_for_revision',
                'remarks' => 'Reconciled cleanly after feature reversal.',
            ])
            ->assertRedirect();
        $this->assertSame('returned', $inFlight->fresh()->status);
    }

    public function test_n03_closure_preserves_authoritative_outcome_on_calendar_projection_failure_and_reconciles_idempotently(): void
    {
        $mpdo = $this->makeOffice('WRRECMP', 'Reconciliation Planning Office', 'Planning');
        $head = $this->makeActor('department_head', $mpdo, 'WRR-HEAD', 'Planning Head');
        $requester = $this->makeActor('department_staff', $mpdo, 'WRR-REQ', 'Planning Requester');
        $assignee = $this->makeActor('department_staff', $mpdo, 'WRR-ASN', 'Planning Assignee');

        [$broker, $vaultBase] = $this->bindRealN03Broker();

        $priorCloseAuditDef = null;
        $appliedPreFinalizeGrants = false;
        $currentDef = DB::selectOne(
            "SELECT pg_get_functiondef(p.oid) AS def FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'public' AND p.proname = 'ops009_verify_close_audit' LIMIT 1",
        )?->def;
        if (is_string($currentDef) && ! str_contains($currentDef, 'work_request_validation_delegates')) {
            $priorCloseAuditDef = $currentDef;
            $finalizeSql = (string) file_get_contents(database_path('deployment/finalize.sql'));
            if (preg_match('/CREATE OR REPLACE FUNCTION public\.ops009_verify_close_audit\(\).*?END \$guard\$;/s', $finalizeSql, $m) === 1) {
                DB::unprepared('GRANT SELECT (id,department_id,user_id,revoked_at) ON TABLE public.work_request_validation_delegates TO n03_command');
                DB::unprepared('GRANT SELECT (request_mode,assignment_sequence,assignment_acknowledged_at,assignment_acknowledged_by_user_id,assignment_acknowledged_sequence,output_submitted_by_user_id) ON TABLE public.transactions TO n03_command');
                DB::unprepared($m[0]);
                $appliedPreFinalizeGrants = true;
            }
        }

        try {
            $workflow = app(TransactionWorkflowService::class);
            $tx = $workflow->create($requester, [
                'transaction_type' => 'internal_request',
                'title' => 'Calendar projection outage resilience check',
                'priority' => 'high',
                'target_department_id' => $mpdo->id,
                'assigned_employee_id' => $assignee->employee->id,
                'action_required' => 'For Appropriate Action',
            ]);
            $this->createdTxIds[] = (int) $tx->id;

            $eventKey = 'transaction-due-'.$tx->id;
            $this->assertSame('scheduled', CalendarEvent::query()->where('event_key', $eventKey)->value('status'));

            $tx = $workflow->transition($assignee, $tx, 'mark_review');
            $tx = $workflow->transition($assignee, $tx, 'submit_output', remarks: 'Output submitted before simulated Calendar outage.');

            // 1. Simulate a Calendar projection failure during post-N03-closure sync.
            $failingCalendar = new class(app(WorkflowDefinitionResolver::class)) extends CalendarService
            {
                public int $calls = 0;

                public function syncTransactionDue(WorkflowTransaction $transaction): ?CalendarEvent
                {
                    $this->calls++;
                    throw new RuntimeException('Simulated Calendar projection persistence outage.');
                }
            };
            app()->instance(CalendarService::class, $failingCalendar);

            // Real HTTP N03 close must preserve authoritative closure and return accurate completion outcome (no 500!).
            $this->actingAs($head)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'close',
                    'remarks' => 'Approved despite simulated Calendar projection failure.',
                ])
                ->assertRedirect()
                ->assertSessionHas('success', 'Transaction workflow updated.');

            $this->assertSame(1, $failingCalendar->calls);

            // Authoritative N03 closure & custody receipt committed durably.
            $tx->refresh();
            $this->assertSame('closed', $tx->status);
            $this->assertNotNull($tx->completed_at);
            $closeEvent = $tx->events()->where('action', 'close')->sole();
            $binding = DB::table('ops009_close_audit_bindings')
                ->where('transaction_id', $tx->id)
                ->where('transaction_event_id', $closeEvent->id)
                ->sole();
            $this->assertSame(1, DB::table('legacy_custody.terminal_receipts')
                ->where('operation_id', $binding->operation_id)
                ->where('outcome', 'COMMITTED')
                ->count());

            // Durable drift remains observable in PostgreSQL because the injected projection failed.
            $this->assertSame('scheduled', CalendarEvent::query()->where('event_key', $eventKey)->value('status'));

            // 2. While Calendar persistence is still failing, reconciliation command reports failure honestly without corrupting custody.
            $this->artisan('work-requests:reconcile-calendar-projections')->assertFailed();
            $this->assertSame('scheduled', CalendarEvent::query()->where('event_key', $eventKey)->value('status'));

            // 3. Restore healthy CalendarService -> durable reconciliation heals the drifted projection cleanly!
            app()->forgetInstance(CalendarService::class);
            $this->artisan('work-requests:reconcile-calendar-projections')->assertSuccessful();

            $this->assertSame(1, CalendarEvent::query()->where('event_key', $eventKey)->count());
            $this->assertSame('completed', CalendarEvent::query()->where('event_key', $eventKey)->value('status'));

            // 4. Repeat reconciliation is strictly idempotent (zero drifted rows, zero duplicate records).
            $repeat = app(WorkRequestCalendarProjectionReconciler::class)->reconcilePending();
            $this->assertSame(['checked' => 0, 'reconciled' => 0, 'failed' => 0], $repeat);
            $this->assertFalse(app(WorkRequestCalendarProjectionReconciler::class)->reconcileTransaction($tx->fresh()));
            $this->assertSame(1, CalendarEvent::query()->where('event_key', $eventKey)->count());
            $this->assertSame('completed', CalendarEvent::query()->where('event_key', $eventKey)->value('status'));
        } finally {
            app()->forgetInstance(CalendarService::class);
            if ($appliedPreFinalizeGrants && is_string($priorCloseAuditDef)) {
                DB::unprepared($priorCloseAuditDef);
                DB::unprepared('REVOKE SELECT ON TABLE public.work_request_validation_delegates FROM n03_command');
            }
            $this->cleanupN03Broker($vaultBase);
        }
    }

    /** @return array{0: ProcessStorageBrokerClient, 1: string} */
    private function bindRealN03Broker(): array
    {
        $base = sys_get_temp_dir().'/ot-c2-n03-'.bin2hex(random_bytes(8));
        $vault = $base.'/vault';
        $this->assertTrue(mkdir($vault, 0750, true));

        $broker = new ProcessStorageBrokerClient(
            brokerRoot: $vault,
            hmacKey: hash('sha256', 'c2-n03-'.bin2hex(random_bytes(16))),
            brokerBinary: base_path('bin/legacy-custody-broker'),
            disallowedRoots: BrokerRootAttestation::collectApplicationDisallowedRoots(),
        );
        $namespace = strtolower((string) Str::uuid());
        $rootClaim = $broker->attestRoot($namespace);
        DB::table('legacy_custody.namespaces')->insert([
            'namespace_id' => $namespace,
            'backend_kind' => $rootClaim['backend_kind'],
            'provider_identity' => $rootClaim['provider_identity'],
            'root_claim' => $rootClaim['root_claim'],
        ]);
        $this->createdNamespaces[] = $namespace;

        config([
            'workflow.intra_office_direct.enabled' => true,
            'work_requests.n03_namespace_id' => $namespace,
            'work_requests.n03_epoch' => 1,
        ]);
        app()->instance(StorageBrokerClient::class, $broker);

        return [$broker, $base];
    }

    private function cleanupN03Broker(string $base): void
    {
        app()->forgetInstance(StorageBrokerClient::class);
        if (! is_dir($base)) {
            return;
        }
        $walk = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($walk as $item) {
            if ($item->isDir() && ! $item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($base);
    }

    private function makeOffice(string $codePrefix, string $name, string $shortName): Department
    {
        $suffix = strtoupper(bin2hex(random_bytes(3)));
        $code = substr($codePrefix.'_'.$suffix, 0, 20);
        $dept = Department::query()->create([
            'code' => $code,
            'name' => $name.' '.$suffix,
            'short_name' => $shortName,
            'branch' => 'executive',
            'office_type' => 'department',
            'is_active' => true,
            'is_routable' => true,
        ]);
        $this->createdDepartmentIds[] = (int) $dept->id;

        return $dept;
    }

    private function makeActor(
        string $role,
        Department $office,
        string $empPrefix,
        string $name,
        bool $separated = false,
        bool $suspended = false,
        string $employmentStatus = 'active',
    ): User {
        $suffix = strtolower(bin2hex(random_bytes(3)));
        $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', $empPrefix)).'_'.$suffix;
        $user = User::query()->create([
            'name' => $name,
            'username' => $slug,
            'email' => "{$slug}@talibon.local",
            'password' => 'C2TestPass!2026',
            'role' => $role,
            'is_active' => ! $suspended,
            'account_status' => $suspended ? 'suspended' : 'active',
            'suspended_at' => $suspended ? now() : null,
        ]);
        $emp = Employee::query()->create([
            'user_id' => $user->id,
            'department_id' => $office->id,
            'employee_number' => strtoupper($empPrefix.'-'.$suffix),
            'full_name' => $name,
            'position_title' => 'Synthetic Work Request Actor',
            'employment_status' => $employmentStatus,
            'separation_date' => $separated ? now()->subDay()->toDateString() : null,
        ]);
        $this->createdUserIds[] = (int) $user->id;
        $this->createdEmployeeIds[] = (int) $emp->id;

        return $user->fresh('employee.department');
    }
}
