<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CalendarAuthority;
use App\Models\CalendarEvent;
use App\Models\Department;
use App\Models\Employee;
use App\Models\IntegrationClient;
use App\Models\LeaveRequest;
use App\Models\Meeting;
use App\Models\User;
use App\Models\WorkflowTransaction;
use App\Services\AuditLogger;
use App\Services\CalendarManualEventAccess;
use App\Services\CalendarWorkspaceQueryService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class CalendarManualEventCrudTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_mutate_calendar_events_or_authorities(): void
    {
        $this->post('/calendar/events', $this->payload())->assertRedirect('/login');
        $this->post('/calendar/authorities', [
            'authority_type' => CalendarAuthority::TYPE_DEPARTMENT_MANAGER,
            'user_id' => 1,
        ])->assertRedirect('/login');
        $this->assertDatabaseCount('calendar_events', 0);
        $this->assertDatabaseCount('calendar_authorities', 0);
    }

    public function test_personal_event_crud_privacy_and_confidential_audit(): void
    {
        $office = $this->office();
        $otherOffice = $this->office();
        $owner = $this->actor($office, 'department_staff');
        $colleague = $this->actor($office, 'department_staff');
        $head = $this->actor($office, 'department_head');
        $admin = $this->actor($otherOffice, 'system_admin');
        $mayor = $this->actor($otherOffice, 'mayor_approver');

        $secretTitle = 'Private medical consultation 9981';
        $this->actingAs($owner)->post('/calendar/events', [
            ...$this->payload('personal'),
            'title' => $secretTitle,
            'description' => 'Confidential personal note',
            'location' => 'Clinic Room 4',
        ])->assertRedirect();

        $event = CalendarEvent::query()->sole();
        $this->assertSame('manual_event', $event->event_type);
        $this->assertSame('calendar_manual', $event->source_domain);
        $this->assertSame('personal', $event->scope);
        $this->assertSame(1, $event->revision);
        $this->assertSame($owner->id, $event->user_id);
        $this->assertSame($owner->id, $event->created_by_user_id);
        $this->assertNull($event->department_id);
        $this->assertNull($event->source_id);

        // Scope-first SQL must never expose a personal event even if department_id were populated.
        $event->forceFill(['department_id' => $office->id])->save();
        foreach ([$colleague, $head, $admin, $mayor] as $viewer) {
            $this->actingAs($viewer)
                ->get('/calendar?view=day&date=2026-11-03')
                ->assertOk()
                ->assertDontSee($secretTitle);
        }
        $event->forceFill(['department_id' => null])->save();

        // Owner sees event with can_manage=true; others get 403 on edit/cancel.
        $this->actingAs($owner)
            ->get('/calendar?view=day&date=2026-11-03')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Calendar/Index')
                ->where('events.0.title', $secretTitle)
                ->where('events.0.calendar_bucket', 'personal')
                ->where('events.0.is_manual', true)
                ->where('events.0.can_manage', true)
                ->where('events.0.revision', 1)
                ->where('calendarPermissions.personal', true)
                ->where('calendarPermissions.office', false)
                ->where('calendarPermissions.municipality', false));

        foreach ([$colleague, $head, $admin, $mayor] as $other) {
            $this->actingAs($other)->put('/calendar/events/'.$event->id, [...$this->payload('personal'), 'revision' => 1])->assertForbidden();
            $this->actingAs($other)->delete('/calendar/events/'.$event->id, ['revision' => 1])->assertForbidden();
        }

        // Owner updates (rev 1 -> 2) and cancels non-destructively (rev 2 -> 3).
        $this->actingAs($owner)->put('/calendar/events/'.$event->id, [
            ...$this->payload('personal'),
            'title' => 'Updated private reminder',
            'revision' => 1,
        ])->assertRedirect();
        $this->assertSame('Updated private reminder', $event->fresh()->title);
        $this->assertSame(2, $event->fresh()->revision);
        $this->assertSame($owner->id, $event->fresh()->updated_by_user_id);

        $this->actingAs($owner)->delete('/calendar/events/'.$event->id, ['revision' => 2])->assertRedirect();
        $fresh = $event->fresh();
        $this->assertSame('cancelled', $fresh->status);
        $this->assertSame(3, $fresh->revision);
        $this->assertSame($owner->id, $fresh->cancelled_by_user_id);
        $this->assertNotNull($fresh->cancelled_at);
        $this->assertDatabaseCount('calendar_events', 1);

        // Replay cancellation or editing cancelled event is denied.
        $this->actingAs($owner)->delete('/calendar/events/'.$event->id, ['revision' => 3])->assertForbidden();
        $this->actingAs($owner)->put('/calendar/events/'.$event->id, [...$this->payload('personal'), 'revision' => 3])->assertForbidden();

        // Audit logs record all 3 actions without leaking private title/description/location.
        $logs = AuditLog::query()->where('entity_type', 'calendar_event')->where('entity_id', $event->id)->orderBy('id')->get();
        $this->assertSame(
            ['calendar.manual.created', 'calendar.manual.updated', 'calendar.manual.cancelled'],
            $logs->pluck('action')->all(),
        );
        foreach ($logs as $log) {
            $this->assertStringNotContainsString($secretTitle, $log->summary);
            $this->assertStringNotContainsString('Updated private reminder', $log->summary);
            $this->assertStringNotContainsString('Confidential personal note', $log->summary);
            $this->assertStringNotContainsString('Clinic Room 4', $log->summary);
        }
    }

    public function test_department_head_default_management_same_office_delegation_and_no_onward_delegation(): void
    {
        $officeA = $this->office();
        $officeB = $this->office();
        $headA = $this->actor($officeA, 'department_head');
        $staffA = $this->actor($officeA, 'department_staff');
        $otherStaffA = $this->actor($officeA, 'department_staff');
        $headB = $this->actor($officeB, 'department_head');
        $staffB = $this->actor($officeB, 'department_staff');

        // Undesignated staff cannot create office events or delegate.
        $this->actingAs($staffA)->post('/calendar/events', $this->payload('office'))->assertForbidden();
        $this->actingAs($staffA)->post('/calendar/authorities', [
            'authority_type' => CalendarAuthority::TYPE_DEPARTMENT_MANAGER,
            'user_id' => $otherStaffA->id,
        ])->assertForbidden();

        // Cross-office head cannot assign staff from office A; head A cannot assign self or staff from office B.
        $this->actingAs($headB)->post('/calendar/authorities', [
            'authority_type' => CalendarAuthority::TYPE_DEPARTMENT_MANAGER,
            'user_id' => $staffA->id,
        ])->assertForbidden();
        $this->actingAs($headA)->post('/calendar/authorities', [
            'authority_type' => CalendarAuthority::TYPE_DEPARTMENT_MANAGER,
            'user_id' => $staffB->id,
        ])->assertForbidden();
        $this->actingAs($headA)->post('/calendar/authorities', [
            'authority_type' => CalendarAuthority::TYPE_DEPARTMENT_MANAGER,
            'user_id' => $headA->id,
        ])->assertStatus(422);

        // Head A assigns staff A as department_manager; duplicate grant returns deterministic 422.
        $this->actingAs($headA)->post('/calendar/authorities', [
            'authority_type' => CalendarAuthority::TYPE_DEPARTMENT_MANAGER,
            'user_id' => $staffA->id,
        ])->assertRedirect('/calendar');
        $this->actingAs($headA)->post('/calendar/authorities', [
            'authority_type' => CalendarAuthority::TYPE_DEPARTMENT_MANAGER,
            'user_id' => $staffA->id,
        ])->assertStatus(422);

        $authority = CalendarAuthority::query()->sole();
        $this->assertSame(CalendarAuthority::TYPE_DEPARTMENT_MANAGER, $authority->authority_type);
        $this->assertSame($officeA->id, $authority->department_id);
        $this->assertSame($headA->id, $authority->granted_by_user_id);

        // Designated manager cannot delegate onward.
        $this->actingAs($staffA)->post('/calendar/authorities', [
            'authority_type' => CalendarAuthority::TYPE_DEPARTMENT_MANAGER,
            'user_id' => $otherStaffA->id,
        ])->assertForbidden();

        // Designated manager creates office event; head A updates it; office B cannot see or mutate it.
        $this->actingAs($staffA)->post('/calendar/events', [
            ...$this->payload('office'),
            'title' => 'Office A weekly sync',
        ])->assertRedirect();
        $event = CalendarEvent::query()->sole();

        $this->actingAs($headB)->get('/calendar?view=day&date=2026-11-03')->assertOk()->assertDontSee('Office A weekly sync');
        $this->actingAs($headB)->put('/calendar/events/'.$event->id, [...$this->payload('office'), 'revision' => 1])->assertForbidden();
        $this->actingAs($otherStaffA)->put('/calendar/events/'.$event->id, [...$this->payload('office'), 'revision' => 1])->assertForbidden();

        $this->actingAs($headA)->put('/calendar/events/'.$event->id, [
            ...$this->payload('office'),
            'title' => 'Office A weekly sync (head updated)',
            'revision' => 1,
        ])->assertRedirect();
        $this->assertSame('Office A weekly sync (head updated)', $event->fresh()->title);
        $this->assertSame(2, $event->fresh()->revision);

        // Head B cannot revoke Office A's delegation; Head A revokes it; double revoke returns deterministic 409.
        $this->actingAs($headB)->delete('/calendar/authorities/'.$authority->id)->assertForbidden();
        $this->actingAs($headA)->delete('/calendar/authorities/'.$authority->id)->assertRedirect('/calendar');
        $this->actingAs($headA)->delete('/calendar/authorities/'.$authority->id)->assertStatus(409);

        $authority->refresh();
        $this->assertNotNull($authority->revoked_at);
        $this->assertSame('manual_revocation', $authority->revocation_reason);
        $this->assertSame($headA->id, $authority->revoked_by_user_id);

        // Revoked manager immediately loses authority.
        $this->actingAs($staffA)->post('/calendar/events', $this->payload('office'))->assertForbidden();
        $this->actingAs($staffA)->put('/calendar/events/'.$event->id, [...$this->payload('office'), 'revision' => 2])->assertForbidden();
    }

    public function test_global_calendar_custody_restricted_to_system_admin_with_lgu_reference_and_no_mayor_auto_authority(): void
    {
        $office = $this->office();
        $admin = $this->actor($office, 'system_admin');
        $mayor = $this->actor($office, 'mayor_approver');
        $head = $this->actor($office, 'department_head');
        $publisher = $this->actor($office, 'department_staff');
        $viewer = $this->actor($this->office(), 'department_staff');

        // No role gets automatic municipal publish authority.
        foreach ([$admin, $mayor, $head, $publisher] as $actor) {
            $this->actingAs($actor)->post('/calendar/events', $this->payload('municipality'))->assertForbidden();
        }

        // Neither mayor_approver nor department_head may assign municipal publishers.
        foreach ([$mayor, $head] as $nonAdmin) {
            $this->actingAs($nonAdmin)->post('/calendar/authorities', [
                'authority_type' => CalendarAuthority::TYPE_MUNICIPALITY_PUBLISHER,
                'user_id' => $publisher->id,
                'authorization_reference' => 'EO-2026-01',
            ])->assertForbidden();
        }

        // System admin can designate a municipal publisher directly without external paperwork.
        $otherPublisher = $this->actor($office, 'department_staff');
        $this->actingAs($admin)->post('/calendar/authorities', [
            'authority_type' => CalendarAuthority::TYPE_MUNICIPALITY_PUBLISHER,
            'user_id' => $otherPublisher->id,
            'return_to' => 'calendar',
        ])->assertRedirect('/calendar');

        $directAuthority = CalendarAuthority::query()->where('user_id', $otherPublisher->id)->sole();
        $this->assertNull($directAuthority->authorization_reference);
        $this->actingAs($admin)->delete("/calendar/authorities/{$directAuthority->id}", ['return_to' => 'calendar'])
            ->assertRedirect('/calendar');
        $directAuthority->refresh();
        $this->assertNotNull($directAuthority->revoked_at);

        // Optional / historical LGU authorization references remain preserved when provided.
        $this->actingAs($admin)->post('/calendar/authorities', [
            'authority_type' => CalendarAuthority::TYPE_MUNICIPALITY_PUBLISHER,
            'user_id' => $publisher->id,
            'authorization_reference' => 'EO-2026-14 / Mayor Memo',
            'return_to' => 'admin',
        ])->assertRedirect('/admin');

        $authority = CalendarAuthority::query()->where('user_id', $publisher->id)->sole();
        $this->assertSame('EO-2026-14 / Mayor Memo', $authority->authorization_reference);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'calendar.authority.granted',
            'entity_id' => $authority->id,
        ]);

        // System admin dashboard renders the assigned publisher and reference.
        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Index')
                ->where('calendarGlobalAssignment.enabled', true)
                ->where('calendarGlobalAssignment.publishers.0.user_id', $publisher->id)
                ->where('calendarGlobalAssignment.publishers.0.authorization_reference', 'EO-2026-14 / Mayor Memo'));

        // Publisher creates and edits municipal event; system_admin still cannot publish or edit it.
        $this->actingAs($publisher)->post('/calendar/events', [
            ...$this->payload('municipality'),
            'title' => 'Synthetic Municipal Flag Ceremony',
        ])->assertRedirect();
        $event = CalendarEvent::query()->sole();
        $this->actingAs($admin)->put('/calendar/events/'.$event->id, [...$this->payload('municipality'), 'revision' => 1])->assertForbidden();
        $this->actingAs($viewer)->get('/calendar?view=day&date=2026-11-03')->assertOk()->assertSee('Synthetic Municipal Flag Ceremony');

        // System admin revokes publisher -> immediately loses write access while event stays visible.
        $this->actingAs($admin)->delete('/calendar/authorities/'.$authority->id, ['return_to' => 'admin'])->assertRedirect('/admin');
        $this->actingAs($publisher)->delete('/calendar/events/'.$event->id, ['revision' => 1])->assertForbidden();
        $this->actingAs($viewer)->get('/calendar?view=day&date=2026-11-03')->assertOk()->assertSee('Synthetic Municipal Flag Ceremony');
    }

    public function test_transfer_separation_and_suspension_end_delegations_without_automatic_restoration_on_return(): void
    {
        $officeA = $this->office();
        $officeB = $this->office();
        $admin = $this->actor($officeA, 'system_admin');
        $headA = $this->actor($officeA, 'department_head');
        $delegate = $this->actor($officeA, 'department_staff');
        $publisher = $this->actor($officeA, 'department_staff');

        // Grant both departmental and municipal delegated authorities.
        $this->actingAs($headA)->post('/calendar/authorities', [
            'authority_type' => CalendarAuthority::TYPE_DEPARTMENT_MANAGER,
            'user_id' => $delegate->id,
        ])->assertRedirect();
        $this->actingAs($admin)->post('/calendar/authorities', [
            'authority_type' => CalendarAuthority::TYPE_MUNICIPALITY_PUBLISHER,
            'user_id' => $publisher->id,
            'authorization_reference' => 'OM-2026-22',
        ])->assertRedirect();

        $deptGrant = CalendarAuthority::query()->where('user_id', $delegate->id)->sole();
        $pubGrant = CalendarAuthority::query()->where('user_id', $publisher->id)->sole();

        // 1. Transfer delegate to Office B -> prior grant permanently revoked; returning to Office A does NOT restore it.
        $delegate->employee->update(['department_id' => $officeB->id]);
        $deptGrant->refresh();
        $this->assertNotNull($deptGrant->revoked_at);
        $this->assertSame('department_transfer', $deptGrant->revocation_reason);

        $delegate->employee->update(['department_id' => $officeA->id]);
        $this->actingAs($delegate)->post('/calendar/events', $this->payload('office'))->assertForbidden();

        // Fresh assignment is required and retains the historical revoked grant row.
        $this->actingAs($headA)->post('/calendar/authorities', [
            'authority_type' => CalendarAuthority::TYPE_DEPARTMENT_MANAGER,
            'user_id' => $delegate->id,
        ])->assertRedirect();
        $this->assertSame(2, CalendarAuthority::query()->where('user_id', $delegate->id)->count());
        $this->actingAs($delegate)->post('/calendar/events', $this->payload('office'))->assertRedirect();

        // 2. Suspend & reactivate global publisher -> prior grant permanently revoked; reinstatement does NOT restore it.
        $publisher->update(['account_status' => 'suspended', 'is_active' => false]);
        $pubGrant->refresh();
        $this->assertNotNull($pubGrant->revoked_at);
        $this->assertSame('account_suspended', $pubGrant->revocation_reason);

        $publisher->update(['account_status' => 'active', 'is_active' => true]);
        $this->actingAs($publisher)->post('/calendar/events', $this->payload('municipality'))->assertForbidden();

        // 3. Separation immediately ends remaining active authority and retains history.
        $delegate->employee->update(['separation_date' => '2026-11-01']);
        $this->assertSame(0, CalendarAuthority::query()->active()->where('user_id', $delegate->id)->count());
        $this->assertSame(2, CalendarAuthority::query()->where('user_id', $delegate->id)->count());
    }

    public function test_mandatory_revision_consecutive_edits_and_stale_conflict_handling(): void
    {
        $office = $this->office();
        $head = $this->actor($office, 'department_head');

        // End before start rejected.
        $this->actingAs($head)->post('/calendar/events', [
            ...$this->payload('office'),
            'ends_at' => '2026-11-03T08:00:00+08:00',
        ])->assertStatus(422);

        // All-day event normalizes to Manila day bounds.
        $this->actingAs($head)->post('/calendar/events', [
            ...$this->payload('office'),
            'all_day' => true,
            'starts_at' => '2026-11-05T09:00:00+08:00',
            'ends_at' => '2026-11-06T10:00:00+08:00',
        ])->assertRedirect();
        $event = CalendarEvent::query()->sole();
        $this->assertSame(1, $event->revision);
        $this->assertSame('2026-11-05T00:00:00+08:00', CarbonImmutable::instance($event->starts_at)->setTimezone('Asia/Manila')->toIso8601String());
        $this->assertSame('2026-11-06T23:59:59+08:00', CarbonImmutable::instance($event->ends_at)->setTimezone('Asia/Manila')->toIso8601String());

        // Missing revision on update is rejected (422).
        $this->actingAs($head)->put('/calendar/events/'.$event->id, $this->payload('office'))->assertSessionHasErrors('revision');

        // Consecutive updates advance revision 1 -> 2 -> 3 cleanly.
        $this->actingAs($head)->put('/calendar/events/'.$event->id, [
            ...$this->payload('office'),
            'title' => 'Revision Two Title',
            'revision' => 1,
        ])->assertRedirect();
        $this->assertSame(2, $event->fresh()->revision);

        $this->actingAs($head)->put('/calendar/events/'.$event->id, [
            ...$this->payload('office'),
            'title' => 'Revision Three Title',
            'revision' => 2,
        ])->assertRedirect();
        $this->assertSame(3, $event->fresh()->revision);

        // Stale revision returns 409 Conflict on standard HTTP and conflict validation error on Inertia XHR.
        $this->actingAs($head)->put('/calendar/events/'.$event->id, [
            ...$this->payload('office'),
            'title' => 'Stale Overwrite Attempt',
            'revision' => 2,
        ])->assertStatus(409);
        $this->assertSame('Revision Three Title', $event->fresh()->title);

        $this->actingAs($head)
            ->withHeader('X-Inertia', 'true')
            ->put('/calendar/events/'.$event->id, [
                ...$this->payload('office'),
                'title' => 'Stale Inertia Overwrite',
                'revision' => 2,
            ])
            ->assertSessionHasErrors('conflict');
        $this->assertSame('Revision Three Title', $event->fresh()->title);

        // Scope change on update rejected.
        $this->actingAs($head)->put('/calendar/events/'.$event->id, [
            ...$this->payload('personal'),
            'revision' => 3,
        ])->assertStatus(422);
    }

    public function test_three_scope_history_and_reversible_archive_with_search_filters_and_source_immutability(): void
    {
        $office = $this->office();
        $admin = $this->actor($office, 'system_admin');
        $head = $this->actor($office, 'department_head');
        $staff = $this->actor($office, 'department_staff');
        $outsider = $this->actor($this->office(), 'department_staff');

        $this->actingAs($admin)->post('/calendar/authorities', [
            'authority_type' => CalendarAuthority::TYPE_MUNICIPALITY_PUBLISHER,
            'user_id' => $head->id,
            'authorization_reference' => 'EO-2026-99',
        ])->assertRedirect();

        $pastStart = CarbonImmutable::now('Asia/Manila')->subDays(5)->setTime(9, 0)->toIso8601String();
        $pastEnd = CarbonImmutable::now('Asia/Manila')->subDays(5)->setTime(10, 0)->toIso8601String();
        $futureStart = CarbonImmutable::now('Asia/Manila')->addDays(5)->setTime(9, 0)->toIso8601String();
        $futureEnd = CarbonImmutable::now('Asia/Manila')->addDays(5)->setTime(10, 0)->toIso8601String();

        // Create past personal, past office, past municipal, and future office events.
        $this->actingAs($staff)->post('/calendar/events', [
            ...$this->payload('personal'),
            'title' => 'Staff Past Private Errand',
            'starts_at' => $pastStart,
            'ends_at' => $pastEnd,
        ])->assertRedirect();
        $this->actingAs($head)->post('/calendar/events', [
            ...$this->payload('office'),
            'title' => 'Office Past Audit Prep',
            'starts_at' => $pastStart,
            'ends_at' => $pastEnd,
        ])->assertRedirect();
        $this->actingAs($head)->post('/calendar/events', [
            ...$this->payload('municipality'),
            'title' => 'Municipal Past Town Assembly',
            'starts_at' => $pastStart,
            'ends_at' => $pastEnd,
        ])->assertRedirect();
        $this->actingAs($head)->post('/calendar/events', [
            ...$this->payload('office'),
            'title' => 'Office Future Planning',
            'starts_at' => $futureStart,
            'ends_at' => $futureEnd,
        ])->assertRedirect();

        $pastPersonal = CalendarEvent::query()->where('title', 'Staff Past Private Errand')->sole();
        $pastOffice = CalendarEvent::query()->where('title', 'Office Past Audit Prep')->sole();
        $pastMunicipal = CalendarEvent::query()->where('title', 'Municipal Past Town Assembly')->sole();
        $futureOffice = CalendarEvent::query()->where('title', 'Office Future Planning')->sole();

        // Seed a past generated event (must appear in History read-only, never archivable).
        $pastGenerated = CalendarEvent::query()->create([
            'event_key' => 'gen-past-meeting-1',
            'event_type' => 'municipal_meeting',
            'title' => 'Past Generated SB Session',
            'scope' => 'municipality',
            'source_domain' => 'meetings',
            'source_type' => Meeting::class,
            'source_id' => 77,
            'priority' => 'normal',
            'starts_at' => $pastStart,
            'ends_at' => $pastEnd,
            'all_day' => false,
            'status' => 'scheduled',
            'created_by_user_id' => $head->id,
        ]);

        // Past events auto-appear in History with original status='scheduled' (NOT 'completed').
        $this->actingAs($staff)
            ->get('/calendar?section=history&search=Private')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('section', 'history')
                ->where('historyRecords.items.0.id', $pastPersonal->id)
                ->where('historyRecords.items.0.status', 'scheduled')
                ->where('historyRecords.items.0.is_past', true)
                ->where('historyRecords.items.0.can_archive', true));

        // Privacy on History search: head & outsider MUST NOT see staff's private past event.
        foreach ([$head, $outsider] as $other) {
            $this->actingAs($other)
                ->get('/calendar?section=history&search=Private')
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->has('historyRecords.items', 0));
        }

        // Future scheduled event CANNOT be archived; generated event CANNOT be archived.
        $this->actingAs($head)->post('/calendar/events/'.$futureOffice->id.'/archive', ['revision' => 1])->assertStatus(422);
        $this->actingAs($head)->post('/calendar/events/'.$pastGenerated->id.'/archive', ['revision' => 1])->assertForbidden();

        // Archive all three scopes by their respective authorized managers (non-owners denied).
        $this->actingAs($head)->post('/calendar/events/'.$pastPersonal->id.'/archive', ['revision' => 1])->assertForbidden();
        $this->actingAs($staff)->post('/calendar/events/'.$pastOffice->id.'/archive', ['revision' => 1])->assertForbidden();
        $this->actingAs($staff)->post('/calendar/events/'.$pastPersonal->id.'/archive', ['revision' => 1])->assertRedirect();
        $this->actingAs($head)->post('/calendar/events/'.$pastOffice->id.'/archive', ['revision' => 1])->assertRedirect();
        $this->actingAs($head)->post('/calendar/events/'.$pastMunicipal->id.'/archive', ['revision' => 1])->assertRedirect();

        // Archived events are excluded from active Calendar views and discoverable in Archive.
        $pastDate = CarbonImmutable::parse($pastStart, 'Asia/Manila')->toDateString();
        $this->actingAs($head)
            ->get('/calendar?view=day&date='.$pastDate)
            ->assertOk()
            ->assertDontSee('Office Past Audit Prep')
            ->assertDontSee('Municipal Past Town Assembly')
            ->assertSee('Past Generated SB Session');

        $this->actingAs($head)
            ->get('/calendar?section=archive')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('section', 'archive')
                ->where('archiveRecords.counts.office', 1)
                ->where('archiveRecords.counts.municipality', 1)
                ->where('archiveRecords.counts.personal', 0));

        // Restore preserves original status & dates (never auto-completes or reschedules).
        $this->actingAs($head)->post('/calendar/events/'.$pastOffice->id.'/restore', ['revision' => 2])->assertRedirect();
        $restored = $pastOffice->fresh();
        $this->assertNull($restored->archived_at);
        $this->assertSame('scheduled', $restored->status);
        $this->assertSame(3, $restored->revision);

        // Cancel a future event, archive it, restore it -> stays cancelled!
        $this->actingAs($head)->delete('/calendar/events/'.$futureOffice->id, ['revision' => 1])->assertRedirect();
        $this->actingAs($head)->post('/calendar/events/'.$futureOffice->id.'/archive', ['revision' => 2])->assertRedirect();
        $this->actingAs($head)->post('/calendar/events/'.$futureOffice->id.'/restore', ['revision' => 3])->assertRedirect();
        $this->assertSame('cancelled', $futureOffice->fresh()->status);
        $this->assertNull($futureOffice->fresh()->archived_at);
    }

    public function test_all_six_generated_source_families_are_immutable_and_forged_provenance_is_ignored(): void
    {
        $office = $this->office();
        $head = $this->actor($office, 'department_head');
        $at = CarbonImmutable::parse('2026-11-03 09:00', 'Asia/Manila');

        $generatedSpecs = [
            ['event_type' => 'workflow_deadline', 'source_domain' => 'transaction', 'source_type' => WorkflowTransaction::class, 'source_id' => 101],
            ['event_type' => 'approved_leave', 'source_domain' => 'leave', 'source_type' => LeaveRequest::class, 'source_id' => 102],
            ['event_type' => 'municipal_meeting', 'source_domain' => 'meetings', 'source_type' => Meeting::class, 'source_id' => 103],
            ['event_type' => 'employee_onboarding', 'source_domain' => 'hr_lifecycle', 'source_type' => Employee::class, 'source_id' => 104],
            ['event_type' => 'contract_expiry', 'source_domain' => 'hr_development', 'source_type' => Employee::class, 'source_id' => 105],
            ['event_type' => 'credential_expiry', 'source_domain' => 'hr_development', 'source_type' => Employee::class, 'source_id' => 106],
        ];

        foreach ($generatedSpecs as $idx => $spec) {
            $gen = CalendarEvent::query()->create([
                'event_key' => 'gen-test-'.$idx,
                'event_type' => $spec['event_type'],
                'title' => 'Generated '.$spec['event_type'],
                'scope' => 'department',
                'department_id' => $office->id,
                'user_id' => $head->id,
                'source_domain' => $spec['source_domain'],
                'source_type' => $spec['source_type'],
                'source_id' => $spec['source_id'],
                'priority' => 'normal',
                'starts_at' => $at,
                'all_day' => false,
                'status' => 'scheduled',
                'created_by_user_id' => $head->id,
            ]);

            $this->actingAs($head)->put('/calendar/events/'.$gen->id, [...$this->payload('office'), 'revision' => 1])->assertForbidden();
            $this->actingAs($head)->delete('/calendar/events/'.$gen->id, ['revision' => 1])->assertForbidden();
            $this->actingAs($head)->post('/calendar/events/'.$gen->id.'/archive', ['revision' => 1])->assertForbidden();
            $this->assertSame('scheduled', $gen->fresh()->status);
        }

        // Forged client provenance fields must be ignored.
        $this->actingAs($head)->post('/calendar/events', [
            ...$this->payload('personal'),
            'event_type' => 'workflow_deadline',
            'source_domain' => 'transaction',
            'source_type' => WorkflowTransaction::class,
            'source_id' => 999,
            'department_id' => $office->id,
            'created_by_user_id' => 999999,
            'action_url' => '/transactions/999',
        ])->assertRedirect();

        $created = CalendarEvent::query()->where('source_domain', 'calendar_manual')->sole();
        $this->assertSame('manual_event', $created->event_type);
        $this->assertSame('personal', $created->scope);
        $this->assertNull($created->department_id);
        $this->assertNull($created->source_type);
        $this->assertNull($created->source_id);
        $this->assertNull($created->action_url);
        $this->assertSame($head->id, $created->created_by_user_id);
    }

    public function test_feature_flag_reversal_disables_writes_while_preserving_calendar_history_and_archive_reads(): void
    {
        $office = $this->office();
        $head = $this->actor($office, 'department_head');
        $pastStart = CarbonImmutable::now('Asia/Manila')->subDays(3)->setTime(9, 0)->toIso8601String();
        $pastEnd = CarbonImmutable::now('Asia/Manila')->subDays(3)->setTime(10, 0)->toIso8601String();

        $this->actingAs($head)->post('/calendar/events', [
            ...$this->payload('office'),
            'title' => 'Preserved Office Event',
            'starts_at' => $pastStart,
            'ends_at' => $pastEnd,
        ])->assertRedirect();
        $event = CalendarEvent::query()->sole();
        $this->actingAs($head)->post('/calendar/events/'.$event->id.'/archive', ['revision' => 1])->assertRedirect();

        config(['calendar.manual_management_enabled' => false]);

        // Archived event remains readable in Archive with can_restore=false; all mutations return 403.
        $this->actingAs($head)
            ->get('/calendar?section=archive')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('calendarPermissions.enabled', false)
                ->where('archiveRecords.items.0.title', 'Preserved Office Event')
                ->where('archiveRecords.items.0.can_restore', false));

        $this->actingAs($head)->post('/calendar/events', $this->payload('personal'))->assertForbidden();
        $this->actingAs($head)->put('/calendar/events/'.$event->id, [...$this->payload('office'), 'revision' => 2])->assertForbidden();
        $this->actingAs($head)->delete('/calendar/events/'.$event->id, ['revision' => 2])->assertForbidden();
        $this->actingAs($head)->post('/calendar/events/'.$event->id.'/restore', ['revision' => 2])->assertForbidden();
        $this->assertDatabaseCount('calendar_events', 1);
        $this->assertNotNull($event->fresh()->archived_at);
    }

    public function test_separated_actor_immediately_loses_calendar_access(): void
    {
        $office = $this->office();
        $actor = $this->actor($office, 'department_head');
        $this->actingAs($actor)->post('/calendar/events', $this->payload('personal'))->assertRedirect();
        $event = CalendarEvent::query()->sole();

        $actor->employee->update(['separation_date' => '2026-11-01']);

        $this->actingAs($actor)->post('/calendar/events', $this->payload('personal'))->assertRedirect('/login');
        $this->actingAs($actor)->put('/calendar/events/'.$event->id, [...$this->payload('personal'), 'revision' => 1])->assertRedirect('/login');
        $this->actingAs($actor)->delete('/calendar/events/'.$event->id, ['revision' => 1])->assertRedirect('/login');
        $this->assertSame('scheduled', $event->fresh()->status);

        $workspace = app(CalendarWorkspaceQueryService::class)->workspace($actor, 'day', '2026-11-03');
        $this->assertCount(0, $workspace['events']);
        $access = app(CalendarManualEventAccess::class);
        $this->assertFalse($access->abilities($actor)['personal']);
        $this->expectException(AuthorizationException::class);
        $access->authorizeMutation($actor, $event);
    }

    public function test_explicit_empty_scope_selection_returns_zero_history_and_archive_items_while_default_omission_returns_all(): void
    {
        $office = $this->office();
        $head = $this->actor($office, 'department_head');

        $pastOffice = CalendarEvent::query()->create([
            'event_key' => 'manual-past-filter-'.Str::uuid(),
            'event_type' => 'manual_event',
            'source_domain' => 'calendar_manual',
            'scope' => 'department',
            'department_id' => $office->id,
            'title' => 'Filter Scope Past Office Event',
            'starts_at' => now()->subDays(4),
            'ends_at' => now()->subDays(4)->addHour(),
            'status' => 'scheduled',
            'revision' => 1,
            'created_by_user_id' => $head->id,
            'updated_by_user_id' => $head->id,
        ]);

        $archivedPersonal = CalendarEvent::query()->create([
            'event_key' => 'manual-arch-filter-'.Str::uuid(),
            'event_type' => 'manual_event',
            'source_domain' => 'calendar_manual',
            'scope' => 'personal',
            'user_id' => $head->id,
            'title' => 'Filter Scope Archived Personal Event',
            'starts_at' => now()->subDays(5),
            'ends_at' => now()->subDays(5)->addHour(),
            'status' => 'scheduled',
            'revision' => 2,
            'archived_at' => now()->subDay(),
            'archived_by_user_id' => $head->id,
            'created_by_user_id' => $head->id,
            'updated_by_user_id' => $head->id,
        ]);

        // Omitted scopes defaults to all three scopes.
        $this->actingAs($head)
            ->get('/calendar?section=history')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Calendar/Index')
                ->where('recordFilters.scopes', ['municipality', 'office', 'personal'])
                ->has('historyRecords.items', 1)
                ->where('historyRecords.items.0.title', $pastOffice->title)
            );

        // Explicit scopes=none in History returns zero items and preserves empty scope selection.
        $this->actingAs($head)
            ->get('/calendar?section=history&scopes=none')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Calendar/Index')
                ->where('recordFilters.scopes', [])
                ->has('historyRecords.items', 0)
                ->where('historyRecords.pagination.total', 0)
                ->where('historyRecords.counts.office', 1)
            );

        // Explicit scopes=none and scopes= in Archive return zero items as well.
        foreach (['/calendar?section=archive&scopes=none', '/calendar?section=archive&scopes='] as $url) {
            $this->actingAs($head)
                ->get($url)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Calendar/Index')
                    ->where('recordFilters.scopes', [])
                    ->has('archiveRecords.items', 0)
                    ->where('archiveRecords.pagination.total', 0)
                    ->where('archiveRecords.counts.personal', 1)
                );
        }

        // Single-scope filter persists and shows matching item only.
        $this->actingAs($head)
            ->get('/calendar?section=archive&scopes=personal')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Calendar/Index')
                ->where('recordFilters.scopes', ['personal'])
                ->has('archiveRecords.items', 1)
                ->where('archiveRecords.items.0.title', $archivedPersonal->title)
            );
    }

    public function test_department_deactivation_and_employee_unlinking_permanently_revoke_both_delegated_scopes(): void
    {
        $office = $this->office();
        $head = $this->actor($office, 'department_head');
        $staff = $this->actor($office, 'department_staff');
        $admin = $this->actor($office, 'system_admin');

        // Grant BOTH department_manager and municipality_publisher to staff.
        $this->actingAs($head)
            ->post('/calendar/authorities', [
                'authority_type' => CalendarAuthority::TYPE_DEPARTMENT_MANAGER,
                'user_id' => $staff->id,
            ])
            ->assertRedirect();

        $this->actingAs($admin)
            ->post('/calendar/authorities', [
                'authority_type' => CalendarAuthority::TYPE_MUNICIPALITY_PUBLISHER,
                'user_id' => $staff->id,
                'authorization_reference' => 'EO-2026-44 / Office Deactivation Policy Test',
            ])
            ->assertRedirect();

        $deptGrant = CalendarAuthority::query()->where('user_id', $staff->id)->where('authority_type', CalendarAuthority::TYPE_DEPARTMENT_MANAGER)->sole();
        $muniGrant = CalendarAuthority::query()->where('user_id', $staff->id)->where('authority_type', CalendarAuthority::TYPE_MUNICIPALITY_PUBLISHER)->sole();

        // Deactivating the employee's department permanently revokes BOTH scopes.
        $office->update(['is_active' => false]);

        $deptGrant->refresh();
        $muniGrant->refresh();
        $this->assertNotNull($deptGrant->revoked_at);
        $this->assertSame('department_deactivated', $deptGrant->revocation_reason);
        $this->assertNotNull($muniGrant->revoked_at);
        $this->assertSame('department_deactivated', $muniGrant->revocation_reason);

        // Reactivating the department NEVER restores prior designations.
        $office->update(['is_active' => true]);
        $this->actingAs($staff)->post('/calendar/events', $this->payload('office'))->assertForbidden();
        $this->actingAs($staff)->post('/calendar/events', $this->payload('municipality'))->assertForbidden();

        // Fresh designation works, then unlinking employee.user_id permanently revokes both scopes too.
        $this->actingAs($admin)
            ->post('/calendar/authorities', [
                'authority_type' => CalendarAuthority::TYPE_MUNICIPALITY_PUBLISHER,
                'user_id' => $staff->id,
                'authorization_reference' => 'EO-2026-45 / Fresh Municipal Designation',
            ])
            ->assertRedirect();
        $freshMuni = CalendarAuthority::query()->active()->where('user_id', $staff->id)->where('authority_type', CalendarAuthority::TYPE_MUNICIPALITY_PUBLISHER)->sole();

        $employee = $staff->employee;
        $employee->update(['user_id' => null]);

        $freshMuni->refresh();
        $this->assertNotNull($freshMuni->revoked_at);
        $this->assertSame('employee_unlinked', $freshMuni->revocation_reason);

        // Re-linking the employee does NOT restore the revoked designation.
        $employee->update(['user_id' => $staff->id]);
        $this->actingAs($staff)->post('/calendar/events', $this->payload('municipality'))->assertForbidden();
    }

    public function test_revoked_calendar_authority_is_terminal_at_database_level_and_failed_invalidation_rolls_back_transition(): void
    {
        $officeA = $this->office();
        $officeB = $this->office();
        $headA = $this->actor($officeA, 'department_head');
        $staff = $this->actor($officeA, 'department_staff');
        $admin = $this->actor($officeA, 'system_admin');

        $this->actingAs($admin)
            ->post('/calendar/authorities', [
                'authority_type' => CalendarAuthority::TYPE_MUNICIPALITY_PUBLISHER,
                'user_id' => $staff->id,
                'authorization_reference' => 'EO-2026-50 / Terminal Revocation Test',
            ])
            ->assertRedirect();

        $grant = CalendarAuthority::query()->active()->where('user_id', $staff->id)->sole();

        // Active grant cannot be mutated without recording a terminal revocation timestamp.
        try {
            DB::transaction(function () use ($grant): void {
                DB::table('calendar_authorities')
                    ->where('id', $grant->id)
                    ->update(['updated_at' => now()]);
            });
            $this->fail('Expected terminal revocation trigger to reject non-revocation update.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('terminal revocation', strtolower($e->getMessage()));
        }

        // Terminal revocation succeeds once and preserves attribution.
        $this->actingAs($admin)->delete('/calendar/authorities/'.$grant->id)->assertRedirect();
        $revoked = $grant->fresh();
        $this->assertNotNull($revoked->revoked_at);
        $this->assertSame($admin->id, (int) $revoked->revoked_by_user_id);

        // Attempting to reactivate (revoked_at = NULL) or tamper with revocation attribution is rejected by PostgreSQL.
        foreach ([
            ['revoked_at' => null, 'revoked_by_user_id' => null, 'revocation_reason' => null],
            ['revocation_reason' => 'tampered_reason', 'updated_at' => now()],
        ] as $tamperUpdate) {
            try {
                DB::transaction(function () use ($grant, $tamperUpdate): void {
                    DB::table('calendar_authorities')
                        ->where('id', $grant->id)
                        ->update($tamperUpdate);
                });
                $this->fail('Expected terminal revocation trigger to reject post-revocation mutation.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('terminal', strtolower($e->getMessage()));
            }
        }

        $this->assertSame($admin->id, (int) $grant->fresh()->revoked_by_user_id);
        $this->assertSame('manual_revocation', $grant->fresh()->revocation_reason);

        // Fail-closed transactionality: if invalidation throws during a transfer, the transfer rolls back cleanly.
        $this->actingAs($headA)
            ->post('/calendar/authorities', [
                'authority_type' => CalendarAuthority::TYPE_DEPARTMENT_MANAGER,
                'user_id' => $staff->id,
            ])
            ->assertRedirect();
        $activeOfficeGrant = CalendarAuthority::query()->active()->where('user_id', $staff->id)->sole();

        $failingAudit = new class extends AuditLogger
        {
            public function record(
                ?User $actor,
                string $action,
                string $summary,
                string $outcome = 'allowed',
                ?string $entityType = null,
                ?int $entityId = null,
                ?IntegrationClient $integrationClient = null,
            ): AuditLog {
                throw new \RuntimeException('Simulated audit failure during lifecycle invalidation.');
            }
        };

        $this->app->instance(AuditLogger::class, $failingAudit);

        try {
            DB::transaction(function () use ($staff, $officeB): void {
                $staff->employee->update(['department_id' => $officeB->id]);
            });
            $this->fail('Expected identity transition to fail closed when invalidation fails.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Simulated audit failure', $e->getMessage());
        }

        // Neither the employee transfer nor a partial revocation committed.
        $this->assertSame($officeA->id, (int) $staff->employee->fresh()->department_id);
        $this->assertNull($activeOfficeGrant->fresh()->revoked_at);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $scope = 'personal'): array
    {
        return [
            'scope' => $scope,
            'title' => 'Synthetic calendar event',
            'description' => 'Bounded test description',
            'priority' => 'normal',
            'location' => 'Municipal Annex',
            'starts_at' => '2026-11-03T09:00:00+08:00',
            'ends_at' => '2026-11-03T10:30:00+08:00',
            'all_day' => false,
        ];
    }

    private function office(): Department
    {
        return Department::query()->create([
            'code' => 'CAL-'.Str::upper(Str::random(6)),
            'name' => 'Calendar Office '.Str::random(4),
            'short_name' => 'CO-'.Str::upper(Str::random(3)),
            'branch' => 'executive',
            'office_type' => 'department',
            'sort_order' => 10,
            'is_routable' => true,
            'is_active' => true,
        ]);
    }

    private function actor(Department $department, string $role = 'department_staff'): User
    {
        $user = User::query()->create([
            'name' => 'Calendar Actor '.Str::random(5),
            'email' => Str::lower(Str::random(10)).'@example.test',
            'password' => 'password',
            'role' => $role,
            'is_active' => true,
            'account_status' => 'active',
        ]);

        Employee::query()->create([
            'employee_number' => 'CAL-EMP-'.Str::upper(Str::random(10)),
            'full_name' => $user->name,
            'work_email' => $user->email,
            'user_id' => $user->id,
            'department_id' => $department->id,
            'position_title' => 'Calendar Test Officer',
            'employment_status' => 'active',
        ]);

        return $user->fresh('employee.department');
    }
}
