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

        // 5. Day 2 overdue reminder delivers once to assigned ENG staff, zero to MPDO/suspended, zero duplicates.
        $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));
        $overdueKey = "work-request-reminder-overdue-{$transaction->id}-2026-12-11";
        $overdueRows = PlatformNotification::query()->where('event_key', $overdueKey)->get();
        $this->assertCount(1, $overdueRows);
        $this->assertSame($engStaff->id, $overdueRows->first()->user_id);
        $this->assertSame(0, PlatformNotification::query()->where('user_id', $mpdoHead->id)->where('event_key', $overdueKey)->count());
        $this->assertSame(0, PlatformNotification::query()->where('user_id', $suspendedStaff->id)->where('event_key', $overdueKey)->count());

        $this->assertSame(0, Artisan::call('work-requests:send-due-reminders'));
        $this->assertSame(1, PlatformNotification::query()->where('event_key', $overdueKey)->count());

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
