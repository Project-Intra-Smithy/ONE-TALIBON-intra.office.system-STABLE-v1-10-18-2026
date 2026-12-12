<?php

declare(strict_types=1);

namespace Tests\Feature\WorkRequests;

use App\Models\PlatformNotification;
use App\Models\User;
use App\Services\Custody\Broker\BrokerRootAttestation;
use App\Services\Custody\Broker\ProcessStorageBrokerClient;
use App\Services\Custody\Contracts\StorageBrokerClient;
use App\Services\TransactionWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class WorkRequestOriginAcceptanceD01Test extends TestCase
{
    use RefreshDatabase;

    public function test_d01_submit_output_revision_resubmission_and_origin_head_n03_closure_with_strict_rbac(): void
    {
        Storage::fake('local');
        $this->seed();

        $originHead = User::query()->where('email', 'planning@talibon.demo')->firstOrFail();
        $receivingHead = User::query()->where('email', 'engineering@talibon.demo')->firstOrFail();
        $originStaff = User::query()->where('role', '!=', 'department_head')
            ->whereHas('employee', fn ($q) => $q->where('department_id', $originHead->employee->department_id))
            ->first();
        $outsider = User::query()->where('email', 'budget@talibon.demo')->firstOrFail();
        $mayor = User::query()->where('email', 'mayor@talibon.demo')->firstOrFail();
        $admin = User::query()->where('email', 'admin@talibon.demo')->firstOrFail();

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
                'target_department_id' => $receivingHead->employee->department_id,
                'action_required' => 'For Information',
            ]);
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
            $this->assertSame($originHead->employee->department_id, $tx->current_department_id);
            $this->assertDatabaseHas('platform_notifications', [
                'user_id' => $originHead->id,
                'source_id' => $tx->id,
                'title' => 'Output submitted for acceptance',
            ]);

            // 3. Strict RBAC in for_acceptance: receiving head, outsider, admin, mayor, and non-head origin staff are all 403.
            foreach (array_filter([$receivingHead, $outsider, $admin, $mayor, $originStaff]) as $unauthorized) {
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

            // Generic transitions (forward/mark_review) are blocked in for_acceptance.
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
            $this->assertSame($receivingHead->employee->department_id, $tx->current_department_id);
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
        $this->seed();

        $originHead = User::query()->where('email', 'planning@talibon.demo')->firstOrFail();
        $receivingHead = User::query()->where('email', 'engineering@talibon.demo')->firstOrFail();
        $mayor = User::query()->where('email', 'mayor@talibon.demo')->firstOrFail();
        $workflow = app(TransactionWorkflowService::class);

        config(['workflow.origin_acceptance.enabled' => true]);

        // 1. Mayor approval workflow (For Approval) is untouched by D01: submit_output is 403.
        $mayorTx = $workflow->create($originHead, [
            'transaction_type' => 'internal_request',
            'title' => 'Mayor approval scope preservation',
            'priority' => 'normal',
            'target_department_id' => $receivingHead->employee->department_id,
            'action_required' => 'For Approval',
        ]);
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
            'target_department_id' => $receivingHead->employee->department_id,
            'action_required' => 'For Information',
        ]);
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
            'target_department_id' => $receivingHead->employee->department_id,
            'action_required' => 'For Information',
        ]);
        $newItem = $workflow->transition($receivingHead, $newItem, 'mark_review');

        // 3. Reversal: set WORK_REQUEST_ORIGIN_ACCEPTANCE_ENABLED=false.
        config(['workflow.origin_acceptance.enabled' => false]);

        // New `submit_output` transitions are immediately stopped (403).
        $this->actingAs($receivingHead)
            ->post("/transactions/{$newItem->id}/transition", [
                'action' => 'submit_output',
                'remarks' => 'Must be blocked after D01 reversal.',
            ])
            ->assertForbidden();
        $this->assertSame('for_review', $newItem->fresh()->status);

        // Already in-flight `for_acceptance` item remains explicitly reconcilable by origin head (no orphaned record).
        $this->actingAs($originHead)
            ->post("/transactions/{$inFlight->id}/transition", [
                'action' => 'return_for_revision',
                'remarks' => 'Reconciled explicitly after D01 reversal.',
            ])
            ->assertRedirect();
        $this->assertSame('returned', $inFlight->fresh()->status);
        $this->assertSame($receivingHead->employee->department_id, $inFlight->fresh()->current_department_id);
        $this->assertSame(1, PlatformNotification::query()
            ->where('source_id', $inFlight->id)
            ->where('title', 'Returned for revision')
            ->count());
    }
}
