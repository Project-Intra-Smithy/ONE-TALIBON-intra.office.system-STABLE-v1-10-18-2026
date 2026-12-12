<?php

declare(strict_types=1);

namespace Tests\Feature\WorkRequests;

use App\Models\PlatformNotification;
use App\Models\User;
use App\Services\TransactionEvidenceService;
use App\Services\TransactionWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class WorkRequestOperationalUxNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_return_origin_and_request_information_emit_distinct_office_notification_titles(): void
    {
        $this->seed();

        $originHead = User::query()->where('email', 'planning@talibon.demo')->firstOrFail();
        $receivingHead = User::query()->where('email', 'engineering@talibon.demo')->firstOrFail();
        $workflow = app(TransactionWorkflowService::class);

        $transaction = $workflow->create($originHead, [
            'transaction_type' => 'internal_request',
            'title' => 'Notification copy distinction check',
            'priority' => 'high',
            'target_department_id' => $receivingHead->employee->department_id,
            'action_required' => 'For Information',
        ]);

        $createdNotif = PlatformNotification::query()
            ->where('user_id', $receivingHead->id)
            ->where('source_id', $transaction->id)
            ->latest('id')
            ->firstOrFail();
        $this->assertSame('New transaction received', $createdNotif->title);

        $transaction = $workflow->transition($receivingHead, $transaction, 'mark_review');
        $transaction = $workflow->transition(
            $receivingHead,
            $transaction,
            'return_origin',
            remarks: 'Clarify stationing details.',
        );

        $returnedNotif = PlatformNotification::query()
            ->where('user_id', $originHead->id)
            ->where('source_id', $transaction->id)
            ->latest('id')
            ->firstOrFail();
        $this->assertSame('Transaction returned to your office', $returnedNotif->title);

        $transaction = $workflow->transition(
            $originHead,
            $transaction,
            'forward',
            targetDepartmentId: $receivingHead->employee->department_id,
            remarks: 'Stationing details attached.',
        );

        $forwardedNotif = PlatformNotification::query()
            ->where('user_id', $receivingHead->id)
            ->where('source_id', $transaction->id)
            ->latest('id')
            ->firstOrFail();
        $this->assertSame('Transaction routed to your office', $forwardedNotif->title);

        $transaction = $workflow->transition($receivingHead, $transaction, 'mark_review');
        $workflow->transition(
            $receivingHead,
            $transaction,
            'request_information',
            remarks: 'Supply drainage cross-section.',
        );

        $infoNotif = PlatformNotification::query()
            ->where('user_id', $originHead->id)
            ->where('source_id', $transaction->id)
            ->latest('id')
            ->firstOrFail();
        $this->assertSame('Information requested on transaction', $infoNotif->title);
    }

    public function test_live_poll_stays_lightweight_while_authorized_inertia_partial_reload_returns_new_event_evidence(): void
    {
        Storage::fake('local');
        $this->seed();

        $originHead = User::query()->where('email', 'planning@talibon.demo')->firstOrFail();
        $receivingHead = User::query()->where('email', 'engineering@talibon.demo')->firstOrFail();
        $outsider = User::query()->where('email', 'budget@talibon.demo')->firstOrFail();
        $evidenceService = app(TransactionEvidenceService::class);

        $transaction = $evidenceService->create($originHead, [
            'transaction_type' => 'internal_request',
            'title' => 'Live partial evidence reload verification',
            'priority' => 'normal',
            'target_department_id' => $receivingHead->employee->department_id,
            'action_required' => 'For Information',
        ], []);

        $firstEventId = (int) $transaction->events()->latest('id')->value('id');
        $pdf = UploadedFile::fake()->createWithContent('return-notes.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
        $transaction = $evidenceService->transition(
            $receivingHead,
            $transaction,
            'return_origin',
            null,
            null,
            'Returning with PDF attachment.',
            [$pdf],
        );
        $returnEventId = (int) $transaction->events()->latest('id')->value('id');

        // /live returns new event IDs without bloating JSON with evidence metadata
        $this->actingAs($originHead)
            ->getJson("/transactions/{$transaction->id}/live?after_event_id={$firstEventId}")
            ->assertOk()
            ->assertJsonCount(1, 'events')
            ->assertJsonPath('events.0.id', $returnEventId)
            ->assertJsonMissingPath('evidence')
            ->assertJsonMissingPath('documents');

        // Authorized Inertia partial reload for `only: ['evidence']` returns the newly attached event PDF
        $this->actingAs($originHead)
            ->get("/transactions/{$transaction->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Transactions/Show')
                ->reloadOnly('evidence', fn (Assert $reload) => $reload
                    ->has("evidence.events.{$returnEventId}", 1)
                    ->where("evidence.events.{$returnEventId}.0.name", 'return-notes.pdf')
                )
            );

        // Unauthorized outsider cannot access either /live or /transactions/{id} partial evidence reload
        $this->actingAs($outsider)
            ->getJson("/transactions/{$transaction->id}/live?after_event_id={$firstEventId}")
            ->assertForbidden();
        $this->actingAs($outsider)
            ->get("/transactions/{$transaction->id}")
            ->assertForbidden();
    }

    public function test_default_transactions_overview_surfaces_incoming_unassigned_office_work_to_receiving_head(): void
    {
        $this->seed();

        $originHead = User::query()->where('email', 'planning@talibon.demo')->firstOrFail();
        $receivingHead = User::query()->where('email', 'engineering@talibon.demo')->firstOrFail();

        $transaction = app(TransactionWorkflowService::class)->create($originHead, [
            'transaction_type' => 'internal_request',
            'title' => 'Incoming unassigned office visibility check',
            'priority' => 'high',
            'target_department_id' => $receivingHead->employee->department_id,
            'action_required' => 'For Information',
        ]);

        $this->actingAs($receivingHead)
            ->get('/transactions')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Transactions/Index')
                ->where('filters.view', 'overview')
                ->where('overview.previews.office_queue.0.reference', $transaction->reference_no)
            );
    }
}
