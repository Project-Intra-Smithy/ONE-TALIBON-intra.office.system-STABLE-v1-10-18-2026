<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CalendarAuthority;
use App\Models\CalendarEvent;
use App\Models\Department;
use App\Models\DmsCollection;
use App\Models\DmsCustodian;
use App\Models\DmsDocument;
use App\Models\Employee;
use App\Models\User;
use App\Services\CalendarService;
use App\Services\InstitutionalDms\InstitutionalDmsAccess;
use App\Services\TransactionLiveQuery;
use App\Services\TransactionWorkflowService;
use App\Services\WorkRequestCalendarProjectionReconciler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class OperationalUxSimplificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_package_a_direct_calendar_and_dms_municipal_designations_require_no_external_paperwork(): void
    {
        $this->seed();

        $admin = User::query()->where('email', 'admin@talibon.demo')->firstOrFail();
        $head = User::query()->where('email', 'planning@talibon.demo')->firstOrFail();
        $employee = User::query()->where('email', 'engineering@talibon.demo')->firstOrFail();

        // Non-admin still cannot grant municipal designations
        $this->actingAs($head)->post('/calendar/authorities', [
            'authority_type' => CalendarAuthority::TYPE_MUNICIPALITY_PUBLISHER,
            'user_id' => $employee->id,
        ])->assertForbidden();

        $this->actingAs($head)->post('/documents/managed/custodians', [
            'scope_type' => DmsCustodian::SCOPE_MUNICIPAL,
            'user_id' => $employee->id,
        ])->assertForbidden();

        // Admin grants municipal calendar publisher directly without authorization_reference
        $this->actingAs($admin)->post('/calendar/authorities', [
            'authority_type' => CalendarAuthority::TYPE_MUNICIPALITY_PUBLISHER,
            'user_id' => $employee->id,
            'return_to' => 'calendar',
        ])->assertRedirect('/calendar');

        $calAuth = CalendarAuthority::query()->where('user_id', $employee->id)->sole();
        $this->assertNull($calAuth->authorization_reference);
        $this->assertSame($admin->id, $calAuth->granted_by_user_id);

        // Admin grants municipal DMS custodian directly without authorization_reference
        $this->actingAs($admin)->post('/documents/managed/custodians', [
            'scope_type' => DmsCustodian::SCOPE_MUNICIPAL,
            'user_id' => $employee->id,
        ])->assertRedirect();

        $dmsCust = DmsCustodian::query()->where('user_id', $employee->id)->where('scope_type', DmsCustodian::SCOPE_MUNICIPAL)->sole();
        $this->assertNull($dmsCust->authorization_reference);
        $this->assertSame($admin->id, $dmsCust->granted_by_user_id);
    }

    public function test_package_b_shared_drive_auto_provisions_workspace_and_serves_verified_inline_preview(): void
    {
        Storage::fake('institutional_documents');
        $this->seed();

        $head = User::query()->where('email', 'planning@talibon.demo')->firstOrFail();
        $otherOffice = User::query()->where('email', 'engineering@talibon.demo')->firstOrFail();
        $staff = $this->createStaffInDepartment($head->employee->department, 'mpdo_staff_dms');

        // Ordinary staff cannot auto-provision office workspace
        $this->actingAs($staff)->post('/documents/managed/workspaces/department/folders', [
            'name' => 'Unauthorized Folder',
        ])->assertForbidden();
        $this->assertSame(0, DmsCollection::query()->count());

        // Department head uploads directly into My Office without manually creating a collection first
        $pdfBytes = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n";
        $pdf = UploadedFile::fake()->createWithContent('annual-plan.pdf', $pdfBytes);

        $this->actingAs($head)->post('/documents/managed/workspaces/department/documents', [
            'title' => 'Annual Development Plan',
            'confidentiality' => 'internal',
            'file' => $pdf,
        ])->assertRedirect();

        $collection = DmsCollection::query()->where('scope_type', DmsCollection::SCOPE_DEPARTMENT)->sole();
        $this->assertSame($head->employee->department_id, $collection->department_id);

        $document = DmsDocument::query()->with('currentVersion')->sole();
        $version = $document->currentVersion;
        $this->assertNotNull($version);

        // Same-office staff can preview the verified PDF inline
        $previewResponse = $this->actingAs($staff)
            ->get("/documents/managed/versions/{$version->public_id}/preview");
        $previewResponse->assertOk();
        $this->assertStringContainsString('inline;', (string) $previewResponse->headers->get('Content-Disposition'));
        $this->assertSame('application/pdf', $previewResponse->headers->get('Content-Type'));
        $this->assertSame('nosniff', $previewResponse->headers->get('X-Content-Type-Options'));
        $this->assertSame($version->checksum_sha256, $previewResponse->headers->get('X-Content-SHA256'));

        // Cross-office employee gets masked 404 on private office preview
        $this->actingAs($otherOffice)
            ->get("/documents/managed/versions/{$version->public_id}/preview")
            ->assertNotFound();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'dms.document.preview',
            'outcome' => 'allowed',
            'entity_id' => $document->id,
        ]);
    }

    public function test_package_c_calendar_exposes_global_assignment_only_to_system_admin(): void
    {
        $this->seed();

        $admin = User::query()->where('email', 'admin@talibon.demo')->firstOrFail();
        $head = User::query()->where('email', 'planning@talibon.demo')->firstOrFail();

        $this->actingAs($admin)
            ->get('/calendar')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Calendar/Index')
                ->where('calendarGlobalAssignment.enabled', true));

        $this->actingAs($head)
            ->get('/calendar')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Calendar/Index')
                ->where('calendarGlobalAssignment', null));
    }

    public function test_package_d_and_f_ordinary_action_labels_are_closable_and_closure_status_explains_every_state(): void
    {
        $this->seed();
        config([
            'work_requests.n03_namespace_id' => (string) Str::uuid(),
            'work_requests.n03_epoch' => 1,
            'workflow.origin_acceptance.enabled' => false,
        ]);

        $originHead = User::query()->where('email', 'engineering@talibon.demo')->firstOrFail();
        $receivingHead = User::query()->where('email', 'planning@talibon.demo')->firstOrFail();
        $receivingStaff = $this->createStaffInDepartment($receivingHead->employee->department, 'mpdo_staff_wr');
        $workflow = app(TransactionWorkflowService::class);
        $live = app(TransactionLiveQuery::class);

        // 1. Ordinary operational action ('For Appropriate Action') is now eligible for closure (no longer stuck!)
        $tx = $workflow->create($originHead, [
            'transaction_type' => 'internal_request',
            'title' => 'Drainage repair inspection request',
            'priority' => 'high',
            'target_department_id' => $receivingHead->employee->department_id,
            'action_required' => 'For Appropriate Action',
            'due_at' => now()->subDays(2)->toDateString(),
        ]);

        // In 'submitted' state: closureStatus clearly explains it must be marked For Review first + overdue reassurance
        $submitted = $live->snapshot($receivingHead, $tx);
        $this->assertFalse($submitted['closureStatus']['canCloseNow']);
        $this->assertSame('needs_mark_review', $submitted['closureStatus']['blockCode']);
        $this->assertNotNull($submitted['closureStatus']['overdueNote']);

        // After mark_review: receiving head can close even when overdue; receiving staff sees clear explanation
        $tx = $workflow->transition($receivingHead, $tx, 'mark_review');
        $headReview = $live->snapshot($receivingHead, $tx);
        $this->assertTrue($headReview['closureStatus']['canCloseNow']);
        $this->assertSame('ready_to_close', $headReview['closureStatus']['state']);

        $staffReview = $live->snapshot($receivingStaff, $tx);
        $this->assertFalse($staffReview['closureStatus']['canCloseNow']);
        $this->assertSame('not_validator', $staffReview['closureStatus']['blockCode']);

        // 2. Executive action ('For Approval') remains non-closable directly and explains Mayor routing
        $mayorTx = $workflow->create($originHead, [
            'transaction_type' => 'internal_request',
            'title' => 'Supplemental budget approval',
            'priority' => 'urgent',
            'target_department_id' => $receivingHead->employee->department_id,
            'action_required' => 'For Approval',
        ]);
        $mayorTx = $workflow->transition($receivingHead, $mayorTx, 'mark_review');
        $mayorSnap = $live->snapshot($receivingHead, $mayorTx);
        $this->assertFalse($mayorSnap['closureStatus']['canCloseNow']);
        $this->assertSame('requires_mayor_approval', $mayorSnap['closureStatus']['blockCode']);

        // 3. Unstaffed receiving office (0 active users) explains why request cannot be closed there
        $unstaffedOffice = Department::query()->create([
            'code' => 'UNSTAFFED_TEST',
            'name' => 'Unstaffed Test Office',
            'short_name' => 'UTO',
            'branch' => 'executive',
            'office_type' => 'support_unit',
            'is_active' => true,
            'is_routable' => true,
        ]);
        $stuckTx = $workflow->create($originHead, [
            'transaction_type' => 'internal_request',
            'title' => 'Sent to unstaffed office',
            'priority' => 'normal',
            'target_department_id' => $unstaffedOffice->id,
            'action_required' => 'For Information',
        ]);
        $stuckSnap = $live->snapshot($originHead, $stuckTx);
        $this->assertSame('unstaffed_office', $stuckSnap['closureStatus']['blockCode']);
        $this->assertTrue($stuckSnap['allowedActions']['cancel']['allowed']);
    }

    public function test_package_f_operational_notes_and_origin_cancellation_preserve_integrity_and_calendar_sync(): void
    {
        $this->seed();

        $originHead = User::query()->where('email', 'engineering@talibon.demo')->firstOrFail();
        $receivingHead = User::query()->where('email', 'planning@talibon.demo')->firstOrFail();
        $foreignHead = User::query()->where('email', 'budget@talibon.demo')->firstOrFail();
        $workflow = app(TransactionWorkflowService::class);
        $live = app(TransactionLiveQuery::class);

        $tx = $workflow->create($originHead, [
            'transaction_type' => 'internal_request',
            'title' => 'Duplicate survey coordination',
            'priority' => 'normal',
            'target_department_id' => $receivingHead->employee->department_id,
            'action_required' => 'For Compliance',
            'due_at' => now()->addDays(4)->toDateString(),
        ]);

        // Unrelated third-party office cannot record notes or cancel
        $this->actingAs($foreignHead)->post("/transactions/{$tx->id}/transition", [
            'action' => 'record_note',
            'remarks' => 'Unauthorized note.',
        ])->assertForbidden();

        // Receiving office cannot cancel originating office's request
        $this->actingAs($receivingHead)->post("/transactions/{$tx->id}/transition", [
            'action' => 'cancel',
            'remarks' => 'Receiving office cannot cancel.',
        ])->assertForbidden();

        // Receiving office CAN record a status/hold note without altering status
        $this->actingAs($receivingHead)->post("/transactions/{$tx->id}/transition", [
            'action' => 'record_note',
            'remarks' => 'Waiting for field engineer site measurements before starting review.',
        ])->assertRedirect();

        $tx->refresh();
        $this->assertSame('submitted', $tx->status);
        $this->assertNull($tx->completed_at);

        $snapWithNote = $live->snapshot($originHead, $tx);
        $this->assertSame(
            'Waiting for field engineer site measurements before starting review.',
            $snapWithNote['closureStatus']['latestNote']['remarks'] ?? null,
        );

        // Originating office head can legitimately withdraw/cancel with required reason
        $this->actingAs($originHead)->post("/transactions/{$tx->id}/transition", [
            'action' => 'cancel',
            'remarks' => 'Duplicate request — consolidated under active tracking number.',
        ])->assertRedirect();

        $tx->refresh();
        $this->assertSame('cancelled', $tx->status);
        // Cancellation MUST remain distinguishable from completion (completed_at stays null)
        $this->assertNull($tx->completed_at);

        // Calendar deadline projection MUST exist and be synced to cancelled
        $calEvent = CalendarEvent::query()->where('event_key', "transaction-due-{$tx->id}")->first();
        $this->assertInstanceOf(CalendarEvent::class, $calEvent);
        $this->assertSame('cancelled', $calEvent->status);

        // Terminal cancelled request rejects further notes/transitions
        $this->actingAs($receivingHead)->post("/transactions/{$tx->id}/transition", [
            'action' => 'mark_review',
        ])->assertForbidden();
    }

    public function test_calendar_projection_reconciliation_converges_for_cancelled_and_completed_requests_without_batch_starvation(): void
    {
        $this->seed();

        $originHead = User::query()->where('email', 'engineering@talibon.demo')->firstOrFail();
        $receivingHead = User::query()->where('email', 'planning@talibon.demo')->firstOrFail();
        $workflow = app(TransactionWorkflowService::class);
        $calendar = app(CalendarService::class);
        $reconciler = app(WorkRequestCalendarProjectionReconciler::class);

        // Create 3 earlier-ID cancelled transactions that already have accurate 'cancelled' projections.
        $healthyCancelledIds = [];
        for ($i = 1; $i <= 3; $i++) {
            $tx = $workflow->create($originHead, [
                'transaction_type' => 'internal_request',
                'title' => "Healthy cancelled request {$i}",
                'priority' => 'normal',
                'target_department_id' => $receivingHead->employee->department_id,
                'action_required' => 'For Compliance',
                'due_at' => now()->addDays(2 + $i)->toDateString(),
            ]);
            $tx = $workflow->transition($originHead, $tx, 'cancel', remarks: "Cancelled cleanly #{$i}");
            $event = CalendarEvent::query()->where('event_key', "transaction-due-{$tx->id}")->first();
            $this->assertInstanceOf(CalendarEvent::class, $event);
            $this->assertSame('cancelled', $event->status);
            $this->assertFalse($reconciler->reconcileTransaction($tx->fresh()));
            $healthyCancelledIds[] = $tx->id;
        }

        // Correctly cancelled projections are NOT selected for repair.
        $this->assertSame(
            ['checked' => 0, 'reconciled' => 0, 'failed' => 0],
            $reconciler->reconcilePending(2),
        );

        // Create later-ID genuine drift cases behind the 3 healthy cancelled rows:
        // (a) Cancelled request whose projection drifted to 'completed' with matching department_id.
        $driftedCancelled = $workflow->create($originHead, [
            'transaction_type' => 'internal_request',
            'title' => 'Cancelled request with wrong completed projection',
            'priority' => 'high',
            'target_department_id' => $receivingHead->employee->department_id,
            'action_required' => 'For Endorsement',
            'due_at' => now()->addDays(6)->toDateString(),
        ]);
        $driftedCancelled = $workflow->transition($originHead, $driftedCancelled, 'cancel', remarks: 'Withdrawn after review.');
        DB::table('calendar_events')
            ->where('event_key', "transaction-due-{$driftedCancelled->id}")
            ->update(['status' => 'completed']);

        // (b) Cancelled request whose projection is completely missing.
        $missingCancelled = $workflow->create($originHead, [
            'transaction_type' => 'internal_request',
            'title' => 'Cancelled request with missing projection',
            'priority' => 'normal',
            'target_department_id' => $receivingHead->employee->department_id,
            'action_required' => 'For Information',
            'due_at' => now()->addDays(7)->toDateString(),
        ]);
        $missingCancelled = $workflow->transition($originHead, $missingCancelled, 'cancel', remarks: 'Superseded.');
        CalendarEvent::query()->where('event_key', "transaction-due-{$missingCancelled->id}")->delete();

        // (c) Successfully completed (closed) request whose projection drifted to 'scheduled'.
        $closedTx = $workflow->create($originHead, [
            'transaction_type' => 'internal_request',
            'title' => 'Completed request with drifted scheduled projection',
            'priority' => 'normal',
            'target_department_id' => $receivingHead->employee->department_id,
            'action_required' => 'For Information',
            'due_at' => now()->addDays(8)->toDateString(),
        ]);
        DB::table('transactions')
            ->where('id', $closedTx->id)
            ->update(['status' => 'closed', 'completed_at' => now()]);
        $closedTx->refresh();
        DB::table('calendar_events')
            ->where('event_key', "transaction-due-{$closedTx->id}")
            ->update(['status' => 'scheduled']);

        // (d) Already-accurate completed request must stay untouched as 'completed'.
        $healthyCompleted = $workflow->create($originHead, [
            'transaction_type' => 'internal_request',
            'title' => 'Already accurate completed request',
            'priority' => 'normal',
            'target_department_id' => $receivingHead->employee->department_id,
            'action_required' => 'For Information',
            'due_at' => now()->addDays(9)->toDateString(),
        ]);
        DB::table('transactions')
            ->where('id', $healthyCompleted->id)
            ->update(['status' => 'approved', 'completed_at' => now()]);
        $healthyCompleted->refresh();
        $calendar->syncTransactionDue($healthyCompleted);
        $this->assertSame(
            'completed',
            CalendarEvent::query()->where('event_key', "transaction-due-{$healthyCompleted->id}")->value('status'),
        );

        // Mixed bounded batch (limit = 2) must skip all 3 earlier-ID healthy cancelled rows
        // and immediately repair the first 2 genuinely drifted rows without starvation.
        $firstBatch = $reconciler->reconcilePending(2);
        $this->assertSame(['checked' => 2, 'reconciled' => 2, 'failed' => 0], $firstBatch);

        $this->assertSame(
            'cancelled',
            CalendarEvent::query()->where('event_key', "transaction-due-{$driftedCancelled->id}")->value('status'),
        );
        $this->assertSame(
            'cancelled',
            CalendarEvent::query()->where('event_key', "transaction-due-{$missingCancelled->id}")->value('status'),
        );

        // Next bounded batch repairs the remaining drifted closed request to 'completed'.
        $secondBatch = $reconciler->reconcilePending(2);
        $this->assertSame(['checked' => 1, 'reconciled' => 1, 'failed' => 0], $secondBatch);
        $this->assertSame(
            'completed',
            CalendarEvent::query()->where('event_key', "transaction-due-{$closedTx->id}")->value('status'),
        );
        $this->assertSame(
            'completed',
            CalendarEvent::query()->where('event_key', "transaction-due-{$healthyCompleted->id}")->value('status'),
        );

        // Subsequent run performs zero unnecessary repairs (strict convergence).
        $this->assertSame(
            ['checked' => 0, 'reconciled' => 0, 'failed' => 0],
            $reconciler->reconcilePending(2),
        );
        foreach ($healthyCancelledIds as $id) {
            $this->assertSame(
                'cancelled',
                CalendarEvent::query()->where('event_key', "transaction-due-{$id}")->value('status'),
            );
        }

        // Scheduled Artisan command reports zero drift cleanly.
        $this->assertSame(0, Artisan::call('work-requests:reconcile-calendar-projections', ['--limit' => 2]));
        $this->assertStringContainsString('checked=0 reconciled=0 failed=0', Artisan::output());
    }

    public function test_dms_effective_audience_matches_listing_download_and_preview_across_scopes_and_confidentialities(): void
    {
        Storage::fake('institutional_documents');
        $this->seed();

        $admin = User::query()->where('email', 'admin@talibon.demo')->firstOrFail();
        $mpdoHead = User::query()->where('email', 'planning@talibon.demo')->firstOrFail();
        $mpdoStaff = $this->createStaffInDepartment($mpdoHead->employee->department, 'mpdo_staff_aud');
        $engHead = User::query()->where('email', 'engineering@talibon.demo')->firstOrFail();
        $engStaff = $this->createStaffInDepartment($engHead->employee->department, 'eng_staff_aud');

        // Designate MPDO head as municipal custodian so they can manage both My Office and Municipal Files.
        $this->actingAs($admin)->post('/documents/managed/custodians', [
            'scope_type' => DmsCustodian::SCOPE_MUNICIPAL,
            'user_id' => $mpdoHead->id,
        ])->assertRedirect();

        $pdfBytes = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n";

        // 1. Departmental scope: upload all 4 confidentiality classifications into MPDO drive.
        $deptDocs = [];
        foreach (['public', 'internal', 'restricted', 'confidential'] as $level) {
            $this->actingAs($mpdoHead)->post('/documents/managed/workspaces/department/documents', [
                'title' => "MPDO {$level} brief",
                'confidentiality' => $level,
                'file' => UploadedFile::fake()->createWithContent("mpdo-{$level}.pdf", $pdfBytes),
            ])->assertRedirect();

            $deptDocs[$level] = DmsDocument::query()
                ->with(['currentVersion', 'collection'])
                ->where('title', "MPDO {$level} brief")
                ->sole();
        }
        $deptCollection = $deptDocs['public']->collection;

        // Verify departmental effectiveAudience never overstates cross-office access even for 'public'.
        foreach (['public', 'internal', 'restricted', 'confidential'] as $level) {
            $doc = $deptDocs[$level];
            $version = $doc->currentVersion;
            $this->assertNotNull($version);

            $audience = InstitutionalDmsAccess::describeEffectiveAudience(
                DmsCollection::SCOPE_DEPARTMENT,
                $level,
                'MPDO',
            );
            $this->assertFalse($audience['crossOfficeVisible']);
            $this->assertStringNotContainsString('All Municipal Offices', $audience['badgeLabel']);
            $this->assertStringNotContainsString('All Municipal Offices', $audience['label']);

            $managersOnly = in_array($level, ['restricted', 'confidential'], true);
            $this->assertSame($managersOnly, $audience['managersOnly']);

            // Department head (manager) can preview and download all 4.
            $this->actingAs($mpdoHead)->get("/documents/managed/versions/{$version->public_id}/preview")->assertOk();
            $this->actingAs($mpdoHead)->get("/documents/managed/versions/{$version->public_id}/download")->assertOk();

            // Same-office regular employee can access public & internal, denied on restricted & confidential.
            $expectedStaffStatus = $managersOnly ? 404 : 200;
            $this->actingAs($mpdoStaff)->get("/documents/managed/versions/{$version->public_id}/preview")->assertStatus($expectedStaffStatus);
            $this->actingAs($mpdoStaff)->get("/documents/managed/versions/{$version->public_id}/download")->assertStatus($expectedStaffStatus);

            // Cross-office employee is ALWAYS denied (404) on departmental files, even when classified 'public'.
            $this->actingAs($engStaff)->get("/documents/managed/versions/{$version->public_id}/preview")->assertNotFound();
            $this->actingAs($engStaff)->get("/documents/managed/versions/{$version->public_id}/download")->assertNotFound();
        }

        // Departmental listing matches effectiveAudience for same-office staff (sees public+internal only) & head (sees all 4).
        $this->actingAs($mpdoStaff)
            ->get("/documents?mode=managed&collection={$deptCollection->public_id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('managed.documents', 2)
                ->where('managed.documents.0.effectiveAudience.crossOfficeVisible', false));

        // 2. Municipal scope: upload all 4 confidentiality classifications into Municipal Files.
        $muniDocs = [];
        foreach (['public', 'internal', 'restricted', 'confidential'] as $level) {
            $this->actingAs($mpdoHead)->post('/documents/managed/workspaces/municipal/documents', [
                'title' => "Municipal {$level} circular",
                'confidentiality' => $level,
                'file' => UploadedFile::fake()->createWithContent("muni-{$level}.pdf", $pdfBytes),
            ])->assertRedirect();

            $muniDocs[$level] = DmsDocument::query()
                ->with(['currentVersion', 'collection'])
                ->where('title', "Municipal {$level} circular")
                ->sole();
        }
        $muniCollection = $muniDocs['internal']->collection;

        // Verify municipal effectiveAudience NEVER claims 'My Office Only' for 'internal' and matches actual access!
        foreach (['public', 'internal', 'restricted', 'confidential'] as $level) {
            $doc = $muniDocs[$level];
            $version = $doc->currentVersion;
            $this->assertNotNull($version);

            $audience = InstitutionalDmsAccess::describeEffectiveAudience(
                DmsCollection::SCOPE_MUNICIPAL,
                $level,
                'MPDO',
            );
            $this->assertStringNotContainsString('My Office Only', $audience['badgeLabel']);
            $this->assertStringNotContainsString('My Office Only', $audience['label']);

            $managersOnly = in_array($level, ['restricted', 'confidential'], true);
            $this->assertSame($managersOnly, $audience['managersOnly']);
            $this->assertSame(! $managersOnly, $audience['crossOfficeVisible']);

            // Authorized municipal custodian can preview & download all 4.
            $this->actingAs($mpdoHead)->get("/documents/managed/versions/{$version->public_id}/preview")->assertOk();
            $this->actingAs($mpdoHead)->get("/documents/managed/versions/{$version->public_id}/download")->assertOk();

            // Cross-office employee (ENG staff) AND non-custodian head (ENG head) CAN access public & internal,
            // and are DENIED (404) on restricted & confidential.
            $expectedNonCustodianStatus = $managersOnly ? 404 : 200;
            foreach ([$engStaff, $engHead] as $nonCustodian) {
                $this->actingAs($nonCustodian)->get("/documents/managed/versions/{$version->public_id}/preview")->assertStatus($expectedNonCustodianStatus);
                $this->actingAs($nonCustodian)->get("/documents/managed/versions/{$version->public_id}/download")->assertStatus($expectedNonCustodianStatus);
            }
        }

        // Cross-office listing of municipal collection returns public + internal with accurate crossOfficeVisible=true audience.
        $this->actingAs($engStaff)
            ->get("/documents?mode=managed&collection={$muniCollection->public_id}&managed_document={$muniDocs['internal']->public_id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('managed.documents', 2)
                ->where('managed.selectedDocument.collectionScopeType', 'municipal')
                ->where('managed.selectedDocument.effectiveAudience.badgeLabel', 'All Municipal Offices · Internal')
                ->where('managed.selectedDocument.effectiveAudience.crossOfficeVisible', true));

        // 3. Reclassify municipal 'internal' document to 'restricted' via Edit Details endpoint:
        // cross-office access immediately flips to 404 across listing, preview, and download, and audience updates.
        $internalMuni = $muniDocs['internal'];
        $this->actingAs($mpdoHead)
            ->put("/documents/managed/documents/{$internalMuni->public_id}", [
                'title' => $internalMuni->title,
                'confidentiality' => 'restricted',
            ])
            ->assertRedirect();

        $this->actingAs($engStaff)
            ->get("/documents/managed/versions/{$internalMuni->currentVersion->public_id}/preview")
            ->assertNotFound();
        $this->actingAs($engStaff)
            ->get("/documents/managed/versions/{$internalMuni->currentVersion->public_id}/download")
            ->assertNotFound();
        $this->actingAs($engStaff)
            ->get("/documents?mode=managed&collection={$muniCollection->public_id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('managed.documents', 1));
        $this->actingAs($mpdoHead)
            ->get("/documents?mode=managed&collection={$muniCollection->public_id}&managed_document={$internalMuni->public_id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('managed.selectedDocument.effectiveAudience.badgeLabel', 'Municipal Managers Only · Restricted')
                ->where('managed.selectedDocument.effectiveAudience.managersOnly', true)
                ->where('managed.selectedDocument.effectiveAudience.crossOfficeVisible', false));
    }

    private function createStaffInDepartment(Department $department, string $username): User
    {
        $user = User::query()->create([
            'name' => Str::headline($username),
            'username' => $username,
            'email' => "{$username}@talibon.test",
            'password' => Hash::make('Password!12345'),
            'role' => 'department_staff',
            'is_active' => true,
            'account_status' => 'active',
        ]);

        Employee::query()->create([
            'user_id' => $user->id,
            'department_id' => $department->id,
            'employee_number' => 'EMP-'.strtoupper(Str::random(6)),
            'first_name' => 'Staff',
            'last_name' => Str::studly($username),
            'full_name' => Str::headline($username),
            'position_title' => 'Administrative Aide',
            'employment_status' => 'active',
        ]);

        return $user->fresh('employee.department');
    }
}
