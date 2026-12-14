<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Employee;
use App\Models\PlatformNotification;
use App\Models\User;
use App\Models\WorkflowTransaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WorkRequestOverdueAndReminderTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_past_due_open_work_request_is_consistent_across_dashboards_queues_reports_and_idempotent_reminders(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 10, 0, 0, 'Asia/Manila'));

        $mpdo = $this->makeOffice('MPDO', 'Municipal Planning and Development Office', 'Planning');
        $eng = $this->makeOffice('ENG', 'Municipal Engineering Office', 'Engineering');

        $mpdoHead = $this->makeActor('department_head', $mpdo, 'OVR-MPDO-1', 'MPDO Head');
        $engHead = $this->makeActor('department_head', $eng, 'OVR-ENG-1', 'ENG Head');
        $engStaff = $this->makeActor('department_staff', $eng, 'OVR-ENG-2', 'ENG Staff');
        $suspendedStaff = $this->makeActor('department_staff', $eng, 'OVR-ENG-3', 'Suspended ENG Staff', suspended: true);

        // Date validation must still reject past due_at on creation.
        $this->actingAsAssured($mpdoHead)
            ->post('/transactions', [
                'transaction_type' => 'internal_request',
                'title' => 'Invalid backdated request',
                'priority' => 'normal',
                'target_department_id' => $eng->id,
                'due_at' => '2026-12-09',
            ])
            ->assertSessionHasErrors('due_at');

        // Create valid request due today (2026-12-10 23:59:59 Asia/Manila) assigned to ENG staff.
        $this->actingAsAssured($mpdoHead)
            ->post('/transactions', [
                'transaction_type' => 'internal_request',
                'title' => 'Overdue Lifecycle Consistency Check',
                'priority' => 'high',
                'target_department_id' => $eng->id,
                'assigned_employee_id' => $engStaff->employee->id,
                'due_at' => '2026-12-10',
            ])
            ->assertRedirect();

        $transaction = WorkflowTransaction::query()->latest('id')->firstOrFail();
        $this->assertSame('2026-12-10 23:59:59', $transaction->due_at->copy()->setTimezone('Asia/Manila')->format('Y-m-d H:i:s'));

        // Day 1: Due soon (within 24h), NOT overdue yet.
        $this->actingAsAssured($engHead)
            ->get("/transactions/{$transaction->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('accountability.dueState', 'due_soon'));

        // Day 1 reminder run delivers one due-soon notification ONLY to assigned ENG staff, idempotently.
        $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));
        $dueSoonRows = PlatformNotification::query()
            ->where('event_key', "work-request-reminder-due-soon-{$transaction->id}-2026-12-10")
            ->get();
        $this->assertCount(1, $dueSoonRows);
        $this->assertSame($engStaff->id, $dueSoonRows->first()->user_id);
        $this->assertSame(0, PlatformNotification::query()->where('user_id', $suspendedStaff->id)->count());

        // Second run on Day 1 creates zero duplicates.
        $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));
        $this->assertSame(1, PlatformNotification::query()
            ->where('event_key', "work-request-reminder-due-soon-{$transaction->id}-2026-12-10")
            ->count());

        // Advance controlled clock past target completion -> Day 2 (2026-12-11 09:00 Asia/Manila).
        Carbon::setTestNow(Carbon::create(2026, 12, 11, 9, 0, 0, 'Asia/Manila'));

        // 1. Transaction detail accountability shows overdue.
        $this->actingAsAssured($engHead)
            ->get("/transactions/{$transaction->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('accountability.dueState', 'overdue'));

        // 2. Personal overdue queue lists the transaction for assigned staff, and office escalations lists it for ENG head.
        $this->actingAsAssured($engStaff)
            ->get('/transactions?view=overdue')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('records.total', 1)
                ->where('records.data.0.reference', $transaction->reference_no));

        $this->actingAsAssured($engHead)
            ->get('/transactions?view=escalations')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('records.total', 1)
                ->where('records.data.0.reference', $transaction->reference_no));

        // 3. ENG Head dashboard Office Overdue = 1 and assigned staff personal Overdue = 1.
        $this->actingAsAssured($engHead)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('officeOverview.metrics.overdue.value', 1));

        $this->actingAsAssured($engStaff)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('metricGroups.0.metrics', function ($metrics): bool {
                $overdue = collect($metrics)->firstWhere('label', 'Overdue');

                return is_array($overdue) && (int) ($overdue['value'] ?? -1) === 1;
            }));

        // 4. Overdue report + CSV + Office Workload report all agree.
        $this->actingAsAssured($engHead)
            ->get('/reports?report=overdue-action-required')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('result.total', 1)
                ->where('result.data.0.reference', $transaction->reference_no));

        $csvResponse = $this->actingAsAssured($engHead)->get('/reports/export/overdue-action-required');
        $csvResponse->assertOk();
        $this->assertStringContainsString($transaction->reference_no, $csvResponse->streamedContent());

        $this->actingAsAssured($engHead)
            ->get('/reports?report=office-workload')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('result.data.0.overdue', 1)
                ->where('result.data.0.active', 1));

        // 5. Day 2 D04 overdue reminder delivers once to eligible assigned ENG staff PLUS eligible ENG head, zero to MPDO/suspended, zero duplicates.
        $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));
        $overdueKey = "work-request-reminder-overdue-{$transaction->id}-2026-12-11";
        $overdueRows = PlatformNotification::query()->where('event_key', $overdueKey)->orderBy('user_id')->get();
        $this->assertCount(2, $overdueRows);
        $this->assertEqualsCanonicalizing([$engStaff->id, $engHead->id], $overdueRows->pluck('user_id')->all());
        $this->assertSame(0, PlatformNotification::query()->where('user_id', $mpdoHead->id)->where('event_key', $overdueKey)->count());
        $this->assertSame(0, PlatformNotification::query()->where('user_id', $suspendedStaff->id)->where('event_key', $overdueKey)->count());

        $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));
        $this->assertSame(2, PlatformNotification::query()->where('event_key', $overdueKey)->count());

        // 6. Verify notification appears in assigned staff's real /notifications/feed.
        $feed = $this->actingAsAssured($engStaff)->getJson('/notifications/feed');
        $feed->assertOk();
        $titles = collect($feed->json('notifications'))->pluck('title')->all();
        $this->assertContains('Overdue work request reminder', $titles);

        // 7. Terminal transaction stops appearing as overdue and produces no new day reminders.
        $transaction->forceFill(['status' => 'closed', 'completed_at' => now()])->save();
        Carbon::setTestNow(Carbon::create(2026, 12, 12, 9, 0, 0, 'Asia/Manila'));
        $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));
        $this->assertSame(0, PlatformNotification::query()
            ->where('event_key', "work-request-reminder-overdue-{$transaction->id}-2026-12-12")
            ->count());

        $this->actingAsAssured($engStaff)
            ->get('/transactions?view=overdue')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('records.total', 0));

        $this->actingAsAssured($engHead)
            ->get('/transactions?view=escalations')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('records.total', 0));
    }

    public function test_reminders_handle_reassignment_forwarding_ineligible_assignee_and_all_terminal_states(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 10, 0, 0, 'Asia/Manila'));

        $mpdo = $this->makeOffice('MPDO', 'Municipal Planning and Development Office', 'Planning');
        $eng = $this->makeOffice('ENG', 'Municipal Engineering Office', 'Engineering');

        $mpdoHead = $this->makeActor('department_head', $mpdo, 'REAS-MPDO-1', 'MPDO Head');
        $engHead = $this->makeActor('department_head', $eng, 'REAS-ENG-1', 'ENG Head');
        $engStaffA = $this->makeActor('department_staff', $eng, 'REAS-ENG-2', 'ENG Staff A');
        $engStaffB = $this->makeActor('department_staff', $eng, 'REAS-ENG-3', 'ENG Staff B');

        $this->actingAsAssured($mpdoHead)
            ->post('/transactions', [
                'transaction_type' => 'internal_request',
                'title' => 'Reassignment Reminder Verification',
                'priority' => 'high',
                'target_department_id' => $eng->id,
                'assigned_employee_id' => $engStaffA->employee->id,
                'due_at' => '2026-12-10',
            ])
            ->assertRedirect();

        $transaction = WorkflowTransaction::query()->latest('id')->firstOrFail();

        // Day 2 morning: ENG Staff A receives overdue reminder once.
        Carbon::setTestNow(Carbon::create(2026, 12, 11, 9, 0, 0, 'Asia/Manila'));
        $day2Key = "work-request-reminder-overdue-{$transaction->id}-2026-12-11";
        $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));
        $this->assertSame(1, PlatformNotification::query()->where('event_key', $day2Key)->where('user_id', $engStaffA->id)->count());
        $this->assertSame(0, PlatformNotification::query()->where('event_key', $day2Key)->where('user_id', $engStaffB->id)->count());

        // Reassign via real transition from ENG Staff A -> ENG Staff B.
        $this->actingAsAssured($engHead)
            ->post("/transactions/{$transaction->id}/transition", [
                'action' => 'assign',
                'assigned_employee_id' => $engStaffB->employee->id,
                'remarks' => 'Reassigning to Staff B.',
            ])
            ->assertRedirect();

        // Next hourly run same day: Staff B receives reminder, Staff A gets no duplicate; repeat run is idempotent.
        $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));
        $this->assertSame(1, PlatformNotification::query()->where('event_key', $day2Key)->where('user_id', $engStaffB->id)->count());
        $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));
        $this->assertSame(1, PlatformNotification::query()->where('event_key', $day2Key)->where('user_id', $engStaffB->id)->count());

        // Day 3: ONLY Staff B receives the new day's reminder (previous assignee Staff A gets zero).
        Carbon::setTestNow(Carbon::create(2026, 12, 12, 9, 0, 0, 'Asia/Manila'));
        $day3Key = "work-request-reminder-overdue-{$transaction->id}-2026-12-12";
        $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));
        $this->assertSame(0, PlatformNotification::query()->where('event_key', $day3Key)->where('user_id', $engStaffA->id)->count());
        $this->assertSame(1, PlatformNotification::query()->where('event_key', $day3Key)->where('user_id', $engStaffB->id)->count());

        // Separated assignee receives zero reminders; active current office safely receives fallback reminder.
        $engStaffB->employee->forceFill(['separation_date' => '2026-12-12'])->save();
        Carbon::setTestNow(Carbon::create(2026, 12, 13, 9, 0, 0, 'Asia/Manila'));
        $day4Key = "work-request-reminder-overdue-{$transaction->id}-2026-12-13";
        $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));
        $this->assertSame(0, PlatformNotification::query()->where('event_key', $day4Key)->where('user_id', $engStaffB->id)->count());
        $this->assertSame(1, PlatformNotification::query()->where('event_key', $day4Key)->where('user_id', $engHead->id)->count());
        $this->assertSame(0, PlatformNotification::query()->where('event_key', $day4Key)->where('user_id', $mpdoHead->id)->count());

        // Forwarding to MPDO clears assignment and scopes reminders strictly to MPDO (zero to ENG).
        $this->actingAsAssured($engHead)
            ->post("/transactions/{$transaction->id}/transition", [
                'action' => 'forward',
                'target_department_id' => $mpdo->id,
                'remarks' => 'Forwarding back to MPDO.',
            ])
            ->assertRedirect();

        Carbon::setTestNow(Carbon::create(2026, 12, 14, 9, 0, 0, 'Asia/Manila'));
        $day5Key = "work-request-reminder-overdue-{$transaction->id}-2026-12-14";
        $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));
        $this->assertSame(1, PlatformNotification::query()->where('event_key', $day5Key)->where('user_id', $mpdoHead->id)->count());
        $this->assertSame(0, PlatformNotification::query()->where('event_key', $day5Key)->where('user_id', $engHead->id)->count());

        // Non-routable current office produces zero reminders.
        $mpdo->forceFill(['is_routable' => false])->save();
        Carbon::setTestNow(Carbon::create(2026, 12, 15, 9, 0, 0, 'Asia/Manila'));
        $day6Key = "work-request-reminder-overdue-{$transaction->id}-2026-12-15";
        $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));
        $this->assertSame(0, PlatformNotification::query()->where('event_key', $day6Key)->count());
        $mpdo->forceFill(['is_routable' => true])->save();

        // All terminal states (approved, disapproved, closed) emit zero future reminders.
        foreach (['approved' => '2026-12-16', 'disapproved' => '2026-12-17', 'closed' => '2026-12-18'] as $status => $date) {
            $transaction->forceFill(['status' => $status, 'completed_at' => now()])->save();
            Carbon::setTestNow(Carbon::parse("{$date} 09:00:00", 'Asia/Manila'));
            $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));
            $this->assertSame(0, PlatformNotification::query()->where('event_key', "work-request-reminder-overdue-{$transaction->id}-{$date}")->count());
        }
    }

    public function test_unapproved_municipal_reminder_policies_remain_configurable(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 10, 0, 0, 'Asia/Manila'));

        $mpdo = $this->makeOffice('MPDO', 'Municipal Planning and Development Office', 'Planning');
        $eng = $this->makeOffice('ENG', 'Municipal Engineering Office', 'Engineering');

        $mpdoHead = $this->makeActor('department_head', $mpdo, 'CFG-MPDO-1', 'MPDO Head');
        $engHead = $this->makeActor('department_head', $eng, 'CFG-ENG-1', 'ENG Head');
        $engStaff = $this->makeActor('department_staff', $eng, 'CFG-ENG-2', 'ENG Staff');

        $this->actingAsAssured($mpdoHead)
            ->post('/transactions', [
                'transaction_type' => 'internal_request',
                'title' => 'Configurable Reminder Policy Check',
                'priority' => 'normal',
                'target_department_id' => $eng->id,
                'due_at' => '2026-12-10',
            ])
            ->assertRedirect();

        $transaction = WorkflowTransaction::query()->latest('id')->firstOrFail();

        // 1. Global disable emits zero reminders.
        config(['workflow.reminders.enabled' => false]);
        $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));
        $this->assertSame(0, PlatformNotification::query()->where('event_key', "work-request-reminder-due-soon-{$transaction->id}-2026-12-10")->count());

        // 2. Due-soon toggle off emits zero due-soon reminders.
        config(['workflow.reminders.enabled' => true, 'workflow.reminders.due_soon_enabled' => false]);
        $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));
        $this->assertSame(0, PlatformNotification::query()->where('event_key', "work-request-reminder-due-soon-{$transaction->id}-2026-12-10")->count());

        // 3. Unassigned audience = department_heads notifies ONLY ENG head, not ENG staff.
        config(['workflow.reminders.due_soon_enabled' => true, 'workflow.reminders.unassigned_audience' => 'department_heads']);
        $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));
        $this->assertSame(1, PlatformNotification::query()->where('event_key', "work-request-reminder-due-soon-{$transaction->id}-2026-12-10")->where('user_id', $engHead->id)->count());
        $this->assertSame(0, PlatformNotification::query()->where('event_key', "work-request-reminder-due-soon-{$transaction->id}-2026-12-10")->where('user_id', $engStaff->id)->count());

        // 4. Overdue toggle off suppresses overdue reminders; unassigned_audience = none suppresses unassigned fan-out.
        Carbon::setTestNow(Carbon::create(2026, 12, 11, 9, 0, 0, 'Asia/Manila'));
        config(['workflow.reminders.overdue_enabled' => false, 'workflow.reminders.unassigned_audience' => 'department_all']);
        $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));
        $this->assertSame(0, PlatformNotification::query()->where('event_key', "work-request-reminder-overdue-{$transaction->id}-2026-12-11")->count());

        config(['workflow.reminders.overdue_enabled' => true, 'workflow.reminders.unassigned_audience' => 'none']);
        $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));
        $this->assertSame(0, PlatformNotification::query()->where('event_key', "work-request-reminder-overdue-{$transaction->id}-2026-12-11")->count());
    }

    public function test_d04_overdue_deduplicates_when_assignee_is_head_blocks_cross_office_leaks_and_reverses_cleanly(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 10, 0, 0, 'Asia/Manila'));

        $mpdo = $this->makeOffice('MPDO', 'Municipal Planning and Development Office', 'Planning');
        $eng = $this->makeOffice('ENG', 'Municipal Engineering Office', 'Engineering');
        $budget = $this->makeOffice('MBO', 'Municipal Budget Office', 'Budget');

        $mpdoHead = $this->makeActor('department_head', $mpdo, 'D04-MPDO-1', 'MPDO Head');
        $engHead = $this->makeActor('department_head', $eng, 'D04-ENG-1', 'ENG Head');
        $engStaff = $this->makeActor('department_staff', $eng, 'D04-ENG-2', 'ENG Staff');
        $budgetHead = $this->makeActor('department_head', $budget, 'D04-MBO-1', 'Budget Head');

        // 1. Overdue item assigned directly to ENG Head -> exactly ONE deduplicated reminder (not 2), zero to MPDO/Budget.
        $this->actingAsAssured($mpdoHead)
            ->post('/transactions', [
                'transaction_type' => 'internal_request',
                'title' => 'D04 Head Assignee Deduplication Check',
                'priority' => 'high',
                'target_department_id' => $eng->id,
                'assigned_employee_id' => $engHead->employee->id,
                'due_at' => '2026-12-10',
            ])
            ->assertRedirect();
        $headTx = WorkflowTransaction::query()->latest('id')->firstOrFail();

        // 2. Overdue item assigned to ENG Staff -> BOTH ENG Staff AND ENG Head receive reminder, zero to MPDO/Budget.
        $this->actingAsAssured($mpdoHead)
            ->post('/transactions', [
                'transaction_type' => 'internal_request',
                'title' => 'D04 Staff Plus Head Audience Check',
                'priority' => 'high',
                'target_department_id' => $eng->id,
                'assigned_employee_id' => $engStaff->employee->id,
                'due_at' => '2026-12-10',
            ])
            ->assertRedirect();
        $staffTx = WorkflowTransaction::query()->latest('id')->firstOrFail();

        Carbon::setTestNow(Carbon::create(2026, 12, 11, 9, 0, 0, 'Asia/Manila'));
        $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));

        $headKey = "work-request-reminder-overdue-{$headTx->id}-2026-12-11";
        $this->assertSame(1, PlatformNotification::query()->where('event_key', $headKey)->count());
        $this->assertSame(1, PlatformNotification::query()->where('event_key', $headKey)->where('user_id', $engHead->id)->count());
        $this->assertSame(0, PlatformNotification::query()->where('event_key', $headKey)->whereIn('user_id', [$mpdoHead->id, $budgetHead->id])->count());

        $staffKey = "work-request-reminder-overdue-{$staffTx->id}-2026-12-11";
        $staffRows = PlatformNotification::query()->where('event_key', $staffKey)->get();
        $this->assertCount(2, $staffRows);
        $this->assertEqualsCanonicalizing([$engStaff->id, $engHead->id], $staffRows->pluck('user_id')->all());
        $this->assertSame(0, PlatformNotification::query()->where('event_key', $staffKey)->whereIn('user_id', [$mpdoHead->id, $budgetHead->id])->count());

        // 3. Reversal toggle: disabling overdue_include_department_heads reverts to assignee-only without erasing prior records.
        Carbon::setTestNow(Carbon::create(2026, 12, 12, 9, 0, 0, 'Asia/Manila'));
        config(['workflow.reminders.overdue_include_department_heads' => false]);
        $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));
        $day3Key = "work-request-reminder-overdue-{$staffTx->id}-2026-12-12";
        $this->assertSame(1, PlatformNotification::query()->where('event_key', $day3Key)->where('user_id', $engStaff->id)->count());
        $this->assertSame(0, PlatformNotification::query()->where('event_key', $day3Key)->where('user_id', $engHead->id)->count());
        $this->assertCount(2, PlatformNotification::query()->where('event_key', $staffKey)->get());

        // 4. Full D04 reversal: disabling reminders stops all future delivery while preserving previously issued notifications.
        Carbon::setTestNow(Carbon::create(2026, 12, 13, 9, 0, 0, 'Asia/Manila'));
        config(['workflow.reminders.enabled' => false]);
        $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));
        $this->assertSame(0, PlatformNotification::query()->where('event_key', "work-request-reminder-overdue-{$staffTx->id}-2026-12-13")->count());
        $this->assertCount(2, PlatformNotification::query()->where('event_key', $staffKey)->get());
    }

    public function test_audit_summary_single_aggregate_query_matches_24h_and_7d_windows(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 12, 12, 0, 0, 'Asia/Manila'));
        $adminOffice = $this->makeOffice('ADMIN', 'System Administration', 'Administrator');
        $admin = $this->makeActor('system_admin', $adminOffice, 'AUD-ADM-1', 'Sys Admin');
        $other = $this->makeActor('department_head', $adminOffice, 'AUD-OTH-1', 'Other Actor');

        AuditLog::query()->create(['actor_user_id' => $admin->id, 'actor_department_id' => $adminOffice->id, 'action' => 'auth.password.succeeded', 'outcome' => 'allowed', 'summary' => 'Recent allowed', 'created_at' => now()->subHours(2)]);
        AuditLog::query()->create(['actor_user_id' => $other->id, 'actor_department_id' => $adminOffice->id, 'action' => 'auth.login.failed', 'outcome' => 'denied', 'summary' => 'Recent denied', 'created_at' => now()->subHours(3)]);
        AuditLog::query()->create(['actor_user_id' => $admin->id, 'actor_department_id' => $adminOffice->id, 'action' => 'transaction.created', 'outcome' => 'allowed', 'summary' => 'Three days ago', 'created_at' => now()->subDays(3)]);
        AuditLog::query()->create(['actor_user_id' => $other->id, 'actor_department_id' => $adminOffice->id, 'action' => 'transaction.close', 'outcome' => 'allowed', 'summary' => 'Ten days ago', 'created_at' => now()->subDays(10)]);

        $this->actingAsAssured($admin)
            ->get('/audit')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.events24h', 2)
                ->where('summary.denied24h', 1)
                ->where('summary.events7d', 3)
                ->where('summary.distinctActors7d', 2));
    }

    private function makeOffice(string $code, string $name, string $shortName): Department
    {
        return Department::query()->create([
            'code' => $code,
            'name' => $name,
            'short_name' => $shortName,
            'branch' => 'executive',
            'office_type' => 'department',
            'is_active' => true,
            'is_routable' => true,
        ]);
    }

    private function makeActor(string $role, Department $office, string $empNo, string $name, bool $suspended = false): User
    {
        $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', $empNo));
        $user = User::query()->create([
            'name' => $name,
            'username' => $slug,
            'email' => "{$slug}@talibon.local",
            'password' => 'OverdueTest!2026',
            'role' => $role,
            'is_active' => ! $suspended,
            'account_status' => $suspended ? 'suspended' : 'active',
            'suspended_at' => $suspended ? now() : null,
        ]);
        Employee::query()->create([
            'user_id' => $user->id,
            'department_id' => $office->id,
            'employee_number' => $empNo,
            'full_name' => $name,
            'position_title' => 'Test Position',
            'employment_status' => 'active',
        ]);

        return $user->fresh('employee.department');
    }

    private function actingAsAssured(User $user): static
    {
        return $this->actingAs($user);
    }
}
