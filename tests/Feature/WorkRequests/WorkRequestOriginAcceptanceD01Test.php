<?php

declare(strict_types=1);

namespace Tests\Feature\WorkRequests;

use App\Domain\Custody\VerifiedCommandActor;
use App\Models\Department;
use App\Models\Employee;
use App\Models\PlatformNotification;
use App\Models\TransactionEvent;
use App\Models\User;
use App\Services\Custody\Broker\BrokerRootAttestation;
use App\Services\Custody\Broker\ProcessStorageBrokerClient;
use App\Services\Custody\Contracts\StorageBrokerClient;
use App\Services\TransactionWorkflowService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class WorkRequestOriginAcceptanceD01Test extends TestCase
{
    /** @var list<int> */
    private array $createdTxIds = [];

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

    public function test_d01_submit_output_revision_resubmission_and_origin_head_n03_closure_with_strict_rbac(): void
    {
        Storage::fake('local');

        $mpdo = $this->makeOffice('D01MPDO', 'D01 Planning Office', 'Planning');
        $eng = $this->makeOffice('D01ENG', 'D01 Engineering Office', 'Engineering');
        $budget = $this->makeOffice('D01MBO', 'D01 Budget Office', 'Budget');
        $mayorOffice = Department::query()->where('code', 'MAYOR')->first()
            ?? $this->makeOffice('MAYOR', 'Office of the Municipal Mayor', 'Mayor');

        $originHead = $this->makeActor('department_head', $mpdo, 'D01-MPDO-H', 'D01 Planning Head');
        $originStaff = $this->makeActor('department_staff', $mpdo, 'D01-MPDO-S', 'D01 Planning Staff');
        $receivingHead = $this->makeActor('department_head', $eng, 'D01-ENG-H', 'D01 Engineering Head');
        $outsider = $this->makeActor('department_head', $budget, 'D01-MBO-H', 'D01 Budget Head');
        $mayor = $this->makeActor('mayor_approver', $mayorOffice, 'D01-MAYOR', 'D01 Mayor');
        $admin = $this->makeActor('system_admin', $mpdo, 'D01-ADMIN', 'D01 Admin');

        $base = sys_get_temp_dir().'/ot-d01-n03-'.bin2hex(random_bytes(8));
        $vault = $base.'/vault';
        $this->assertTrue(mkdir($vault, 0750, true));

        try {
            $broker = new ProcessStorageBrokerClient(
                brokerRoot: $vault,
                hmacKey: hash('sha256', 'd01-n03-'.bin2hex(random_bytes(16))),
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
                'workflow.origin_acceptance.enabled' => true,
                'work_requests.n03_namespace_id' => $namespace,
                'work_requests.n03_epoch' => 1,
            ]);
            app()->instance(StorageBrokerClient::class, $broker);

            $workflow = app(TransactionWorkflowService::class);
            $tx = $workflow->create($originHead, [
                'transaction_type' => 'internal_request',
                'title' => 'D01 originating-office validation lifecycle',
                'priority' => 'high',
                'target_department_id' => $eng->id,
                'action_required' => 'For Information',
            ]);
            $this->createdTxIds[] = (int) $tx->id;
            $tx = $workflow->transition($receivingHead, $tx, 'mark_review');

            // 1. Under D01, receiving-office head CANNOT directly close from for_review.
            $this->actingAs($receivingHead)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'close',
                    'remarks' => 'Attempting direct receiving-office closure under D01.',
                ])
                ->assertForbidden();
            $this->assertSame('for_review', $tx->fresh()->status);

            // 2. Receiving head submits completed output with attached PDF (empty remarks rejected).
            $this->actingAs($receivingHead)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'submit_output',
                    'remarks' => '   ',
                ])
                ->assertSessionHasErrors('remarks');

            $outputPdf = UploadedFile::fake()->createWithContent('engineering-output-v1.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
            $this->actingAs($receivingHead)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'submit_output',
                    'remarks' => 'Submitted drainage assessment v1 for originating-office validation.',
                    'evidence' => [$outputPdf],
                ])
                ->assertRedirect();

            $tx->refresh();
            $this->assertSame('for_acceptance', $tx->status);
            $this->assertSame($mpdo->id, (int) $tx->current_department_id);
            $this->assertDatabaseHas('platform_notifications', [
                'user_id' => $originHead->id,
                'source_id' => $tx->id,
                'title' => 'Output submitted for acceptance',
            ]);

            // 3. Strict RBAC in for_acceptance: receiving head, outsider, admin, mayor, and non-head origin staff are all 403.
            foreach ([$receivingHead, $outsider, $admin, $mayor, $originStaff] as $unauthorized) {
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

            // Generic transitions (mark_review) are blocked in for_acceptance.
            $this->actingAs($originHead)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'mark_review',
                ])
                ->assertForbidden();

            // 4. Originating head returns for revision with required reason -> routes back to receiving office.
            $this->actingAs($originHead)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'return_for_revision',
                    'remarks' => '',
                ])
                ->assertSessionHasErrors('remarks');

            $this->actingAs($originHead)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'return_for_revision',
                    'remarks' => 'Please add outfall culvert cross-section dimensions.',
                ])
                ->assertRedirect();

            $tx->refresh();
            $this->assertSame('returned', $tx->status);
            $this->assertSame($eng->id, (int) $tx->current_department_id);
            $this->assertDatabaseHas('platform_notifications', [
                'user_id' => $receivingHead->id,
                'source_id' => $tx->id,
                'title' => 'Returned for revision',
            ]);

            // 5. Receiving head marks review & resubmits revised output PDF.
            $this->actingAs($receivingHead)
                ->post("/transactions/{$tx->id}/transition", ['action' => 'mark_review'])
                ->assertRedirect();
            $revisedPdf = UploadedFile::fake()->createWithContent('engineering-output-v2.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
            $this->actingAs($receivingHead)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'submit_output',
                    'remarks' => 'Attached revised drainage assessment v2 with culvert dimensions.',
                    'evidence' => [$revisedPdf],
                ])
                ->assertRedirect();
            $this->assertSame('for_acceptance', $tx->fresh()->status);

            // 6. Originating head validates & closes via REAL N03 custody path!
            $this->actingAs($originHead)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'close',
                    'remarks' => 'Output verified and accepted by Planning.',
                ])
                ->assertRedirect();

            $tx->refresh();
            $this->assertSame('closed', $tx->status);
            $this->assertNotNull($tx->completed_at);

            $closeEvent = $tx->events()->where('action', 'close')->sole();
            $this->assertSame($originHead->id, (int) $closeEvent->actor_user_id);
            $binding = DB::table('ops009_close_audit_bindings')
                ->where('transaction_id', $tx->id)
                ->where('transaction_event_id', $closeEvent->id)
                ->sole();
            $this->assertSame(1, DB::table('legacy_custody.terminal_receipts')
                ->where('operation_id', $binding->operation_id)
                ->where('outcome', 'COMMITTED')
                ->count());

            // Continuity of pending output evidence + terminal completion PDF via /transactions/{id}/evidence.
            $evidencePayload = $this->actingAs($originHead)
                ->getJson("/transactions/{$tx->id}/evidence")
                ->assertOk()
                ->json();
            $allNames = collect($evidencePayload['events'] ?? [])->flatten(1)->pluck('name')->all();
            $this->assertContains('engineering-output-v1.pdf', $allNames);
            $this->assertContains('engineering-output-v2.pdf', $allNames);
            $this->assertContains('work-request-completion.pdf', $allNames);

            // 7. Repeated close attempt is denied (403) and adds no duplicate close event or receipt.
            $this->actingAs($originHead)
                ->post("/transactions/{$tx->id}/transition", [
                    'action' => 'close',
                    'remarks' => 'Duplicate close attempt.',
                ])
                ->assertForbidden();
            $this->assertSame(1, $tx->events()->where('action', 'close')->count());
        } finally {
            app()->forgetInstance(StorageBrokerClient::class);
            if (is_dir($base)) {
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
        }
    }

    public function test_d01_preserves_mayor_workflow_and_supports_clean_reversal_with_inflight_reconciliation(): void
    {
        $mpdo = $this->makeOffice('D01RMPDO', 'D01 Rev Planning Office', 'Planning');
        $eng = $this->makeOffice('D01RENG', 'D01 Rev Engineering Office', 'Engineering');
        $mayorOffice = Department::query()->where('code', 'MAYOR')->first()
            ?? $this->makeOffice('MAYOR', 'Office of the Municipal Mayor', 'Mayor');

        $originHead = $this->makeActor('department_head', $mpdo, 'D01R-MPDO-H', 'D01R Planning Head');
        $receivingHead = $this->makeActor('department_head', $eng, 'D01R-ENG-H', 'D01R Engineering Head');
        $mayor = $this->makeActor('mayor_approver', $mayorOffice, 'D01R-MAYOR', 'D01R Mayor');
        $workflow = app(TransactionWorkflowService::class);

        config(['workflow.origin_acceptance.enabled' => true]);

        // 1. Mayor approval workflow (For Approval) is untouched by D01: submit_output is 403.
        $mayorTx = $workflow->create($originHead, [
            'transaction_type' => 'internal_request',
            'title' => 'Mayor approval scope preservation',
            'priority' => 'normal',
            'target_department_id' => $eng->id,
            'action_required' => 'For Approval',
        ]);
        $this->createdTxIds[] = (int) $mayorTx->id;
        $mayorTx = $workflow->transition($receivingHead, $mayorTx, 'mark_review');
        $this->actingAs($receivingHead)
            ->post("/transactions/{$mayorTx->id}/transition", [
                'action' => 'submit_output',
                'remarks' => 'Must not apply to For Approval.',
            ])
            ->assertForbidden();
        $mayorTx = $workflow->transition($receivingHead, $mayorTx, 'send_to_mayor');
        $mayorTx = $workflow->transition($mayor, $mayorTx, 'approve', remarks: 'Approved by synthetic Mayor.');
        $this->assertSame('approved', $mayorTx->status);

        // 2. Create two ordinary requests; move one into in-flight `for_acceptance`, keep one in `for_review`.
        $inFlight = $workflow->create($originHead, [
            'transaction_type' => 'internal_request',
            'title' => 'In-flight acceptance item before D01 reversal',
            'priority' => 'normal',
            'target_department_id' => $eng->id,
            'action_required' => 'For Information',
        ]);
        $this->createdTxIds[] = (int) $inFlight->id;
        $inFlight = $workflow->transition($receivingHead, $inFlight, 'mark_review');
        $this->actingAs($receivingHead)
            ->post("/transactions/{$inFlight->id}/transition", [
                'action' => 'submit_output',
                'remarks' => 'Delivered output before reversal.',
            ])
            ->assertRedirect();
        $this->assertSame('for_acceptance', $inFlight->fresh()->status);

        $newItem = $workflow->create($originHead, [
            'transaction_type' => 'internal_request',
            'title' => 'New item after D01 reversal',
            'priority' => 'normal',
            'target_department_id' => $eng->id,
            'action_required' => 'For Information',
        ]);
        $this->createdTxIds[] = (int) $newItem->id;
        $newItem = $workflow->transition($receivingHead, $newItem, 'mark_review');

        // 3. Reversal: set WORK_REQUEST_ORIGIN_ACCEPTANCE_ENABLED=false.
        config(['workflow.origin_acceptance.enabled' => false]);

        // New `submit_output` transitions are immediately stopped (validation/authorization failure; status unchanged).
        $reversalResp = $this->actingAs($receivingHead)
            ->post("/transactions/{$newItem->id}/transition", [
                'action' => 'submit_output',
                'remarks' => 'Must be blocked after D01 reversal.',
            ]);
        $this->assertTrue(in_array($reversalResp->getStatusCode(), [302, 403, 422], true));
        $this->assertSame('for_review', $newItem->fresh()->status);

        // Already in-flight `for_acceptance` item remains explicitly reconcilable by origin head (no orphaned record).
        $this->actingAs($originHead)
            ->post("/transactions/{$inFlight->id}/transition", [
                'action' => 'return_for_revision',
                'remarks' => 'Reconciled explicitly after D01 reversal.',
            ])
            ->assertRedirect();
        $this->assertSame('returned', $inFlight->fresh()->status);
        $this->assertSame($eng->id, (int) $inFlight->fresh()->current_department_id);
        $this->assertSame(1, PlatformNotification::query()
            ->where('source_id', $inFlight->id)
            ->where('user_id', $receivingHead->id)
            ->where('title', 'Returned for revision')
            ->count());
    }

    public function test_return_for_revision_enforces_authoritative_submitting_office_across_both_persistence_paths(): void
    {
        $mpdo = $this->makeOffice('MPDO', 'Municipal Planning Office', 'Planning');
        $eng = $this->makeOffice('ENG', 'Municipal Engineering Office', 'Engineering');
        $budget = $this->makeOffice('MBO', 'Municipal Budget Office', 'Budget');

        $originHead = $this->makeActor('department_head', $mpdo, 'D01T-MPDO-H', 'D01T Planning Head');
        $engHead = $this->makeActor('department_head', $eng, 'D01T-ENG-H', 'D01T Engineering Head');
        $budgetHead = $this->makeActor('department_head', $budget, 'D01T-MBO-H', 'D01T Budget Head');
        $workflow = app(TransactionWorkflowService::class);

        config(['workflow.origin_acceptance.enabled' => true]);

        // 1. Eloquent / HTTP path: reject tampered third-party or origin target_department_id.
        $tx = $workflow->create($originHead, [
            'transaction_type' => 'internal_request',
            'title' => 'Authoritative revision destination check',
            'priority' => 'normal',
            'target_department_id' => $eng->id,
            'action_required' => 'For Information',
        ]);
        $this->createdTxIds[] = (int) $tx->id;
        $tx = $workflow->transition($engHead, $tx, 'mark_review');
        $tx = $workflow->transition($engHead, $tx, 'submit_output', remarks: 'ENG submitted output.');
        $this->assertSame('for_acceptance', $tx->status);

        $eventCountBefore = TransactionEvent::query()->where('transaction_id', $tx->id)->count();

        $this->actingAs($originHead)
            ->postJson("/transactions/{$tx->id}/transition", [
                'action' => 'return_for_revision',
                'target_department_id' => $budget->id,
                'remarks' => 'Attempted redirect to unrelated office.',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['target_department_id']);

        $this->actingAs($originHead)
            ->postJson("/transactions/{$tx->id}/transition", [
                'action' => 'return_for_revision',
                'target_department_id' => $mpdo->id,
                'remarks' => 'Attempted redirect back to origin office.',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['target_department_id']);

        $this->assertSame('for_acceptance', $tx->fresh()->status);
        $this->assertSame($mpdo->id, (int) $tx->fresh()->current_department_id);
        $this->assertSame($eventCountBefore, TransactionEvent::query()->where('transaction_id', $tx->id)->count());

        // Matching explicit submitting office is accepted and routes strictly to ENG.
        $this->actingAs($originHead)
            ->post("/transactions/{$tx->id}/transition", [
                'action' => 'return_for_revision',
                'target_department_id' => $eng->id,
                'remarks' => 'Returned to submitting ENG office.',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertSame('returned', $tx->fresh()->status);
        $this->assertSame($eng->id, (int) $tx->fresh()->current_department_id);

        // 2. Latest submit_output wins after forwarding (ENG -> MBO -> submit_output):
        // stale ENG target must be rejected, and reversed in-flight reconciliation still enforces MBO.
        $tx = $workflow->transition($engHead, $tx->fresh(), 'forward', targetDepartmentId: $budget->id, remarks: 'Forwarded to Budget.');
        $tx = $workflow->transition($budgetHead, $tx, 'mark_review');
        $tx = $workflow->transition($budgetHead, $tx, 'submit_output', remarks: 'Budget submitted final output.');

        config(['workflow.origin_acceptance.enabled' => false]);

        $this->actingAs($originHead)
            ->postJson("/transactions/{$tx->id}/transition", [
                'action' => 'return_for_revision',
                'target_department_id' => $eng->id,
                'remarks' => 'Stale prior office must be rejected even after reversal.',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['target_department_id']);

        $this->actingAs($originHead)
            ->post("/transactions/{$tx->id}/transition", [
                'action' => 'return_for_revision',
                'remarks' => 'Omitted target resolves to latest submitting Budget office.',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertSame('returned', $tx->fresh()->status);
        $this->assertSame($budget->id, (int) $tx->fresh()->current_department_id);

        // 3. Connection / custody persistence path enforces identical authoritative destination.
        config(['workflow.origin_acceptance.enabled' => true]);
        $connTx = $workflow->create($originHead, [
            'transaction_type' => 'internal_request',
            'title' => 'Connection path authoritative revision check',
            'priority' => 'normal',
            'target_department_id' => $eng->id,
            'action_required' => 'For Information',
        ]);
        $this->createdTxIds[] = (int) $connTx->id;
        $connTx = $workflow->transition($engHead, $connTx, 'mark_review');
        $connTx = $workflow->transition($engHead, $connTx, 'submit_output', remarks: 'ENG submitted output for connection test.');

        $conn = DB::connection();
        $this->be($originHead);

        try {
            $conn->transaction(function () use ($conn, $workflow, $originHead, $mpdo, $connTx, $budget): void {
                $verified = VerifiedCommandActor::verifyOnConnection($conn, (int) $originHead->id, (int) $mpdo->id, expectedRole: 'department_head');
                $workflow->transitionWithEventOnConnection(
                    connection: $conn,
                    actor: $verified,
                    transactionId: (int) $connTx->id,
                    action: 'return_for_revision',
                    correlationId: (string) Str::uuid(),
                    targetDepartmentId: (int) $budget->id,
                    remarks: 'Tampered target on connection path must fail closed.',
                );
            });
            $this->fail('Expected ValidationException for mismatched target_department_id on connection path.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('target_department_id', $e->errors());
        }
        $this->assertSame('for_acceptance', $connTx->fresh()->status);

        $conn->transaction(function () use ($conn, $workflow, $originHead, $mpdo, $connTx): void {
            $verified = VerifiedCommandActor::verifyOnConnection($conn, (int) $originHead->id, (int) $mpdo->id, expectedRole: 'department_head');
            $workflow->transitionWithEventOnConnection(
                connection: $conn,
                actor: $verified,
                transactionId: (int) $connTx->id,
                action: 'return_for_revision',
                correlationId: (string) Str::uuid(),
                targetDepartmentId: null,
                remarks: 'Authoritative connection-path return to ENG.',
            );
        });
        $this->assertSame('returned', $connTx->fresh()->status);
        $this->assertSame($eng->id, (int) $connTx->fresh()->current_department_id);

        // 4. Malformed for_acceptance record with no prior submit_output fails closed on both paths
        // even if the caller supplies a target_department_id.
        $orphanTx = $workflow->create($originHead, [
            'transaction_type' => 'internal_request',
            'title' => 'Malformed for_acceptance without submit_output',
            'priority' => 'normal',
            'target_department_id' => $eng->id,
            'action_required' => 'For Information',
        ]);
        $this->createdTxIds[] = (int) $orphanTx->id;
        DB::table('transactions')->where('id', $orphanTx->id)->update([
            'status' => 'for_acceptance',
            'current_department_id' => $mpdo->id,
        ]);

        try {
            $workflow->transition($originHead, $orphanTx->fresh(), 'return_for_revision', targetDepartmentId: $budget->id, remarks: 'Must fail closed without submit_output.');
            $this->fail('Expected ValidationException when no prior submit_output exists.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('target_department_id', $e->errors());
        }
        $this->assertSame('for_acceptance', $orphanTx->fresh()->status);

        try {
            $conn->transaction(function () use ($conn, $workflow, $originHead, $mpdo, $orphanTx, $budget): void {
                $verified = VerifiedCommandActor::verifyOnConnection($conn, (int) $originHead->id, (int) $mpdo->id, expectedRole: 'department_head');
                $workflow->transitionWithEventOnConnection(
                    connection: $conn,
                    actor: $verified,
                    transactionId: (int) $orphanTx->id,
                    action: 'return_for_revision',
                    correlationId: (string) Str::uuid(),
                    targetDepartmentId: (int) $budget->id,
                    remarks: 'Must fail closed on connection path without submit_output.',
                );
            });
            $this->fail('Expected ValidationException on connection path when no prior submit_output exists.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('target_department_id', $e->errors());
        }
        $this->assertSame('for_acceptance', $orphanTx->fresh()->status);
    }

    private function makeOffice(string $codePrefix, string $name, string $shortName): Department
    {
        $suffix = strtoupper(bin2hex(random_bytes(3)));
        $code = $codePrefix === 'MAYOR' ? 'MAYOR' : substr($codePrefix.'_'.$suffix, 0, 20);
        $dept = Department::query()->create([
            'code' => $code,
            'name' => $name.' '.$suffix,
            'short_name' => $shortName,
            'branch' => 'executive',
            'office_type' => $code === 'MAYOR' ? 'executive' : 'department',
            'is_active' => true,
            'is_routable' => true,
        ]);
        $this->createdDepartmentIds[] = (int) $dept->id;

        return $dept;
    }

    private function makeActor(string $role, Department $office, string $empPrefix, string $name): User
    {
        $suffix = strtolower(bin2hex(random_bytes(3)));
        $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', $empPrefix)).'_'.$suffix;
        $user = User::query()->create([
            'name' => $name,
            'username' => $slug,
            'email' => "{$slug}@talibon.local",
            'password' => 'D01TestPass!2026',
            'role' => $role,
            'is_active' => true,
            'account_status' => 'active',
        ]);
        $emp = Employee::query()->create([
            'user_id' => $user->id,
            'department_id' => $office->id,
            'employee_number' => strtoupper($empPrefix.'-'.$suffix),
            'full_name' => $name,
            'position_title' => 'Synthetic UAT0 Actor',
            'employment_status' => 'active',
        ]);
        $this->createdUserIds[] = (int) $user->id;
        $this->createdEmployeeIds[] = (int) $emp->id;

        return $user->fresh('employee.department');
    }
}
