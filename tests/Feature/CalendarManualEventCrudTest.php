<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CalendarAuthority;
use App\Models\CalendarEvent;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\Meeting;
use App\Models\User;
use App\Models\WorkflowTransaction;
use App\Services\CalendarManualEventAccess;
use App\Services\CalendarWorkspaceQueryService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        $this->assertSame($owner->id, $event->user_id);
        $this->assertSame($owner->id, $event->created_by_user_id);
        $this->assertNull($event->department_id);
        $this->assertNull($event->source_id);

        // Even if a personal row had department_id set, scope-first SQL must never expose it to others.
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
                ->where('calendarPermissions.personal', true)
                ->where('calendarPermissions.office', false)
                ->where('calendarPermissions.municipality', false));

        foreach ([$colleague, $head, $admin, $mayor] as $other) {
            $this->actingAs($other)->put('/calendar/events/'.$event->id, $this->payload('personal'))->assertForbidden();
            $this->actingAs($other)->delete('/calendar/events/'.$event->id)->assertForbidden();
        }

        // Owner updates and cancels non-destructively.
        $this->actingAs($owner)->put('/calendar/events/'.$event->id, [
            ...$this->payload('personal'),
            'title' => 'Updated private reminder',
            'expected_updated_at' => $event->updated_at?->toIso8601String(),
        ])->assertRedirect();
        $this->assertSame('Updated private reminder', $event->fresh()->title);
        $this->assertSame($owner->id, $event->fresh()->updated_by_user_id);

        $this->actingAs($owner)->delete('/calendar/events/'.$event->id)->assertRedirect();
        $fresh = $event->fresh();
        $this->assertSame('cancelled', $fresh->status);
        $this->assertSame($owner->id, $fresh->cancelled_by_user_id);
        $this->assertNotNull($fresh->cancelled_at);
        $this->assertDatabaseCount('calendar_events', 1);

        // Replay cancellation or editing cancelled event is denied.
        $this->actingAs($owner)->delete('/calendar/events/'.$event->id)->assertForbidden();
        $this->actingAs($owner)->put('/calendar/events/'.$event->id, $this->payload('personal'))->assertForbidden();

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

    public function test_department_head_and_delegated_manager_lifecycle_with_revocation_and_transfer(): void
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

        // Cross-office head cannot designate staff from office A; head A cannot designate self or staff from office B.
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

        // Head A designates staff A as department_manager.
        $this->actingAs($headA)->post('/calendar/authorities', [
            'authority_type' => CalendarAuthority::TYPE_DEPARTMENT_MANAGER,
            'user_id' => $staffA->id,
        ])->assertRedirect();

        $authority = CalendarAuthority::query()->sole();
        $this->assertSame(CalendarAuthority::TYPE_DEPARTMENT_MANAGER, $authority->authority_type);
        $this->assertSame($officeA->id, $authority->department_id);
        $this->assertSame($headA->id, $authority->granted_by_user_id);
        $this->assertNull($authority->revoked_at);

        // Designated manager creates and edits office A event; head A can also edit it; office B cannot see or mutate it.
        $this->actingAs($staffA)->post('/calendar/events', [
            ...$this->payload('office'),
            'title' => 'Office A weekly sync',
        ])->assertRedirect();
        $event = CalendarEvent::query()->sole();
        $this->assertSame('department', $event->scope);
        $this->assertSame($officeA->id, $event->department_id);
        $this->assertNull($event->user_id);

        $this->actingAs($headB)->get('/calendar?view=day&date=2026-11-03')->assertOk()->assertDontSee('Office A weekly sync');
        $this->actingAs($headB)->put('/calendar/events/'.$event->id, $this->payload('office'))->assertForbidden();
        $this->actingAs($otherStaffA)->put('/calendar/events/'.$event->id, $this->payload('office'))->assertForbidden();

        $this->actingAs($headA)->put('/calendar/events/'.$event->id, [
            ...$this->payload('office'),
            'title' => 'Office A weekly sync (head updated)',
        ])->assertRedirect();
        $this->assertSame('Office A weekly sync (head updated)', $event->fresh()->title);

        // Head B cannot revoke Office A's delegation; Head A revokes it non-destructively.
        $this->actingAs($headB)->delete('/calendar/authorities/'.$authority->id)->assertForbidden();
        $this->actingAs($headA)->delete('/calendar/authorities/'.$authority->id)->assertRedirect();

        $authority->refresh();
        $this->assertNotNull($authority->revoked_at);
        $this->assertSame($headA->id, $authority->revoked_by_user_id);

        // Revoked manager immediately loses authority.
        $this->actingAs($staffA)->post('/calendar/events', $this->payload('office'))->assertForbidden();
        $this->actingAs($staffA)->put('/calendar/events/'.$event->id, $this->payload('office'))->assertForbidden();
        $this->actingAs($staffA)->delete('/calendar/events/'.$event->id)->assertForbidden();

        // Transferred head immediately loses authority over old office's events.
        $headA->employee->update(['department_id' => $officeB->id]);
        $this->actingAs($headA)->delete('/calendar/events/'.$event->id)->assertForbidden();
        $this->actingAs($headA)->get('/calendar?view=day&date=2026-11-03')->assertOk()->assertDontSee('Office A weekly sync');
        $this->assertSame('scheduled', $event->fresh()->status);

        // Verify grant & revoke audit entries exist.
        $this->assertDatabaseHas('audit_logs', ['action' => 'calendar.authority.granted', 'entity_id' => $authority->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'calendar.authority.revoked', 'entity_id' => $authority->id]);
    }

    public function test_municipal_calendar_requires_explicit_publisher_designation_and_supports_revocation(): void
    {
        $office = $this->office();
        $admin = $this->actor($office, 'system_admin');
        $head = $this->actor($office, 'department_head');
        $publisher = $this->actor($office, 'department_staff');
        $viewer = $this->actor($this->office(), 'department_staff');

        // No role gets automatic municipal publish authority without explicit designation.
        foreach ([$admin, $head, $publisher] as $actor) {
            $this->actingAs($actor)->post('/calendar/events', $this->payload('municipality'))->assertForbidden();
        }
        $this->assertDatabaseCount('calendar_events', 0);

        // Non-admin head cannot grant municipality_publisher.
        $this->actingAs($head)->post('/calendar/authorities', [
            'authority_type' => CalendarAuthority::TYPE_MUNICIPALITY_PUBLISHER,
            'user_id' => $publisher->id,
        ])->assertForbidden();

        // Authorized governance admin designates publisher.
        $this->actingAs($admin)->post('/calendar/authorities', [
            'authority_type' => CalendarAuthority::TYPE_MUNICIPALITY_PUBLISHER,
            'user_id' => $publisher->id,
        ])->assertRedirect();
        $authority = CalendarAuthority::query()->sole();

        // Publisher creates municipal event; visible across offices; non-publishers cannot edit/cancel.
        $this->actingAs($publisher)->post('/calendar/events', [
            ...$this->payload('municipality'),
            'title' => 'Synthetic Municipal Flag Ceremony',
        ])->assertRedirect();
        $event = CalendarEvent::query()->sole();
        $this->assertSame('municipality', $event->scope);
        $this->assertNull($event->department_id);
        $this->assertNull($event->user_id);

        $this->actingAs($viewer)
            ->get('/calendar?view=day&date=2026-11-03')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('events.0.title', 'Synthetic Municipal Flag Ceremony')
                ->where('events.0.calendar_bucket', 'municipality')
                ->where('events.0.can_manage', false));

        $this->actingAs($admin)->put('/calendar/events/'.$event->id, $this->payload('municipality'))->assertForbidden();
        $this->actingAs($publisher)->put('/calendar/events/'.$event->id, [
            ...$this->payload('municipality'),
            'title' => 'Synthetic Municipal Flag Ceremony (Updated)',
        ])->assertRedirect();
        $this->assertSame('Synthetic Municipal Flag Ceremony (Updated)', $event->fresh()->title);

        // Revoking publisher immediately removes write authority while event remains visible.
        $this->actingAs($admin)->delete('/calendar/authorities/'.$authority->id)->assertRedirect();
        $this->actingAs($publisher)->delete('/calendar/events/'.$event->id)->assertForbidden();
        $this->actingAs($viewer)->get('/calendar?view=day&date=2026-11-03')->assertOk()->assertSee('Synthetic Municipal Flag Ceremony (Updated)');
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

            $this->actingAs($head)->put('/calendar/events/'.$gen->id, $this->payload('office'))->assertForbidden();
            $this->actingAs($head)->delete('/calendar/events/'.$gen->id)->assertForbidden();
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

    public function test_chronology_all_day_scope_immutability_and_optimistic_concurrency(): void
    {
        $office = $this->office();
        $head = $this->actor($office, 'department_head');

        // End before start rejected.
        $this->actingAs($head)->post('/calendar/events', [
            ...$this->payload('office'),
            'ends_at' => '2026-11-03T08:00:00+08:00',
        ])->assertStatus(422);
        $this->assertDatabaseCount('calendar_events', 0);

        // All-day event normalizes to Manila day bounds.
        $this->actingAs($head)->post('/calendar/events', [
            ...$this->payload('office'),
            'all_day' => true,
            'starts_at' => '2026-11-05T09:00:00+08:00',
            'ends_at' => '2026-11-06T10:00:00+08:00',
        ])->assertRedirect();
        $event = CalendarEvent::query()->sole();
        $this->assertTrue($event->all_day);
        $this->assertSame('2026-11-05T00:00:00+08:00', CarbonImmutable::instance($event->starts_at)->setTimezone('Asia/Manila')->toIso8601String());
        $this->assertSame('2026-11-06T23:59:59+08:00', CarbonImmutable::instance($event->ends_at)->setTimezone('Asia/Manila')->toIso8601String());

        // Scope change on update rejected.
        $this->actingAs($head)->put('/calendar/events/'.$event->id, [
            ...$this->payload('personal'),
        ])->assertStatus(422);

        // Stale expected_updated_at rejected with 409 Conflict.
        $staleToken = $event->updated_at->subMinute()->toIso8601String();
        $this->actingAs($head)->put('/calendar/events/'.$event->id, [
            ...$this->payload('office'),
            'title' => 'Stale overwrite attempt',
            'expected_updated_at' => $staleToken,
        ])->assertStatus(409);
        $this->assertNotSame('Stale overwrite attempt', $event->fresh()->title);
    }

    public function test_feature_flag_reversal_disables_writes_while_preserving_existing_events(): void
    {
        $office = $this->office();
        $head = $this->actor($office, 'department_head');

        $this->actingAs($head)->post('/calendar/events', [
            ...$this->payload('office'),
            'title' => 'Preserved Office Event',
        ])->assertRedirect();
        $event = CalendarEvent::query()->sole();

        config(['calendar.manual_management_enabled' => false]);

        // Existing event stays visible read-only; all writes return 403.
        $this->actingAs($head)
            ->get('/calendar?view=day&date=2026-11-03')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('calendarPermissions.enabled', false)
                ->where('calendarPermissions.personal', false)
                ->where('calendarPermissions.office', false)
                ->where('events.0.title', 'Preserved Office Event')
                ->where('events.0.can_manage', false));

        $this->actingAs($head)->post('/calendar/events', $this->payload('personal'))->assertForbidden();
        $this->actingAs($head)->put('/calendar/events/'.$event->id, $this->payload('office'))->assertForbidden();
        $this->actingAs($head)->delete('/calendar/events/'.$event->id)->assertForbidden();
        $this->assertDatabaseCount('calendar_events', 1);
        $this->assertSame('scheduled', $event->fresh()->status);
    }

    public function test_separated_or_suspended_actor_immediately_loses_calendar_access(): void
    {
        $office = $this->office();
        $actor = $this->actor($office, 'department_head');
        $this->actingAs($actor)->post('/calendar/events', $this->payload('personal'))->assertRedirect();
        $event = CalendarEvent::query()->sole();

        $actor->employee->update(['separation_date' => '2026-11-01']);

        // HTTP middleware layer immediately invalidates the separated session.
        $this->actingAs($actor)->post('/calendar/events', $this->payload('personal'))->assertRedirect('/login');
        $this->actingAs($actor)->put('/calendar/events/'.$event->id, $this->payload('personal'))->assertRedirect('/login');
        $this->actingAs($actor)->delete('/calendar/events/'.$event->id)->assertRedirect('/login');
        $this->assertDatabaseCount('calendar_events', 1);
        $this->assertSame('scheduled', $event->fresh()->status);

        // Service layer also independently denies access even without HTTP middleware.
        $workspace = app(CalendarWorkspaceQueryService::class)->workspace($actor, 'day', '2026-11-03');
        $this->assertCount(0, $workspace['events']);
        $access = app(CalendarManualEventAccess::class);
        $this->assertFalse($access->abilities($actor)['personal']);
        $this->expectException(AuthorizationException::class);
        $access->authorizeMutation($actor, $event);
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
