<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Employee;
use App\Models\StaffActivationInvitation;
use App\Models\User;
use App\Models\WorkflowTransaction;
use App\Services\StaffActivationService;
use Database\Seeders\MunicipalityStructureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class MayorAccountLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Municipal-Mayor-2026!';

    private const RECOVERED_PASSWORD = 'Mayor-Recovered-2026!';

    public function test_operator_provisions_activates_enrolls_mfa_and_recovers_mayor_account_while_preserving_other_invitations(): void
    {
        $this->seed(MunicipalityStructureSeeder::class);

        $adminOffice = Department::query()->where('code', 'ADMIN')->firstOrFail();
        $mayorOffice = Department::query()->where('code', 'MAYOR')->firstOrFail();
        $engOffice = Department::query()->where('code', 'ENG')->firstOrFail();

        $admin = $this->createActiveAdmin($adminOffice, 'sysadmin');

        $mayorEmployee = Employee::query()->create([
            'employee_number' => null,
            'full_name' => 'Synthetic Municipal Mayor',
            'work_email' => 'mayor.synthetic@example.test',
            'user_id' => null,
            'department_id' => $mayorOffice->id,
            'position_title' => 'Municipal Mayor',
            'employment_status' => 'active',
        ]);

        // Existing pending department-head invitation must remain valid throughout Mayor lifecycle operations.
        $headEmployee = Employee::query()->create([
            'employee_number' => null,
            'full_name' => 'Synthetic Engineering Head',
            'work_email' => 'eng.head@example.test',
            'user_id' => null,
            'department_id' => $engOffice->id,
            'position_title' => 'Municipal Engineer',
            'employment_status' => 'active',
        ]);
        $headIssued = app(StaffActivationService::class)->issue($this->iamActorRequest($admin), $admin, [
            'employee_id' => $headEmployee->id,
            'username' => 'synthetic.enghead',
            'contact_email' => 'eng.head@example.test',
            'role' => 'department_head',
        ]);

        // Provision Mayor via supported operator CLI, reusing existing employee profile without creating another.
        $this->artisan('portal:mayor-account', [
            'action' => 'provision',
            '--operator' => 'sysadmin',
            '--employee-id' => (string) $mayorEmployee->id,
            '--username' => 'synthetic.mayor',
            '--contact-email' => 'mayor.synthetic@example.test',
        ])->expectsConfirmation("Provision executive Mayor account 'synthetic.mayor' for employee #{$mayorEmployee->id}?", 'yes')
            ->assertSuccessful();

        $mayorEmployee->refresh();
        $mayorUser = $mayorEmployee->user()->firstOrFail();
        $this->assertSame(3, Employee::query()->count());
        $this->assertSame('mayor_approver', $mayorUser->role);
        $this->assertSame('synthetic.mayor', $mayorUser->username);
        $this->assertSame('mayor.synthetic@example.test', $mayorUser->email);
        $this->assertSame('pending', $mayorUser->account_status);
        $this->assertFalse($mayorUser->is_active);
        $this->assertSame($mayorOffice->id, $mayorEmployee->department_id);

        $firstInvite = StaffActivationInvitation::query()
            ->where('user_id', $mayorUser->id)
            ->whereNull('consumed_at')
            ->whereNull('revoked_at')
            ->sole();
        $this->assertNotNull($firstInvite->disclosed_at);
        $this->assertSame('mayor_approver', $firstInvite->role);
        $this->assertSame($mayorOffice->id, $firstInvite->department_id);

        // Re-issuing while still pending revokes prior invitation and preserves identity/office/role.
        $reissued = app(StaffActivationService::class)->issueMayor(
            $admin,
            $mayorEmployee->id,
            'synthetic.mayor',
            'mayor.synthetic@example.test',
        );
        app(StaffActivationService::class)->markOperatorDisclosed($admin, $reissued['invitation']);
        $this->assertNotNull($firstInvite->fresh()->revoked_at);
        $this->assertSame($mayorUser->id, $reissued['invitation']->user_id);

        // Activation via /activate-account creates personal password and forces MFA enrollment.
        $this->post('/activate-account', [
            'code' => $reissued['code'],
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertRedirect(route('mfa.enroll'));

        $mayorUser->refresh();
        $this->assertTrue($mayorUser->is_active);
        $this->assertSame('active', $mayorUser->account_status);
        $this->assertTrue(Hash::check(self::PASSWORD, $mayorUser->password));
        $this->assertNotNull($reissued['invitation']->fresh()->consumed_at);

        // Complete TOTP MFA enrollment in the authenticated session.
        $this->get('/security/mfa/enroll')->assertOk();
        $secret = $mayorUser->fresh()->mfa_secret;
        $this->assertNotEmpty($secret);
        $otp = app(Google2FA::class)->getCurrentOtp($secret);
        $this->post('/security/mfa/enroll', ['code' => $otp])->assertRedirect(route('mfa.recovery.show'));
        $this->assertNotNull($mayorUser->fresh()->mfa_confirmed_at);

        // Verify executive dashboard, Mayor's Office workspace, audit visibility, approval authority, and absence of system_admin privileges.
        $this->get('/dashboard')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('experience.key', 'executive_oversight')
            ->where('experience.department.code', 'MAYOR'));
        $this->get('/mayor-office')->assertOk();
        $this->get('/audit')->assertOk();
        $this->get('/reports')->assertOk();
        $this->get('/admin')->assertForbidden();
        $this->post('/admin/employees', [
            'full_name' => 'Denied Mayor Registration',
            'department_id' => $mayorOffice->id,
            'position_title' => 'Staff',
        ])->assertForbidden();
        $this->post('/admin/accounts', [
            'employee_id' => $headEmployee->id,
            'username' => 'denied.mayor.create',
            'role' => 'employee',
        ])->assertForbidden();

        $transaction = WorkflowTransaction::query()->create([
            'reference_no' => 'TAL-MAYOR-TEST-001',
            'title' => 'Synthetic Executive Decision Test',
            'transaction_type' => 'funding_request',
            'priority' => 'normal',
            'status' => 'for_approval',
            'origin_department_id' => $engOffice->id,
            'current_department_id' => $mayorOffice->id,
            'created_by_user_id' => $admin->id,
        ]);
        $this->assertTrue($mayorUser->fresh()->can('mayorDecision', $transaction));
        $this->assertFalse($mayorUser->fresh()->can('transition', $transaction));

        // Existing department-head invitation remains uninvalidated and redeemable.
        $activatedHead = app(StaffActivationService::class)->redeem($headIssued['code'], self::PASSWORD);
        $this->assertTrue($activatedHead->is_active);
        $this->assertSame('department_head', $activatedHead->role);

        // Controlled recovery via operator CLI invalidates password, MFA, and sessions, then issues a new key.
        $oldMfaVersion = (int) $mayorUser->fresh()->mfa_version;
        $oldSessionVersion = (int) $mayorUser->fresh()->session_version;
        $this->post('/logout');

        $this->artisan('portal:mayor-account', [
            'action' => 'recover',
            '--operator' => 'sysadmin',
            '--user' => 'synthetic.mayor',
        ])->expectsConfirmation("Start controlled recovery for Mayor account 'synthetic.mayor' (invalidates password, sessions, and MFA)?", 'yes')
            ->assertSuccessful();

        $pendingMayor = $mayorUser->fresh();
        $this->assertFalse($pendingMayor->is_active);
        $this->assertSame('pending', $pendingMayor->account_status);
        $this->assertNull($pendingMayor->mfa_secret);
        $this->assertNull($pendingMayor->mfa_confirmed_at);
        $this->assertGreaterThan($oldMfaVersion, (int) $pendingMayor->mfa_version);
        $this->assertGreaterThan($oldSessionVersion, (int) $pendingMayor->session_version);

        // Re-verify recovery via service return value for exact code redemption.
        $pendingMayor->forceFill([
            'is_active' => true,
            'account_status' => 'active',
            'mfa_secret' => 'JBSWY3DPEHPK3PXP',
            'mfa_confirmed_at' => now(),
        ])->save();
        $recovery = app(StaffActivationService::class)->recoverMayor($admin, $pendingMayor->fresh());
        $this->post('/activate-account', [
            'code' => $recovery['code'],
            'password' => self::RECOVERED_PASSWORD,
            'password_confirmation' => self::RECOVERED_PASSWORD,
        ])->assertRedirect(route('mfa.enroll'));

        $recoveredMayor = $mayorUser->fresh();
        $this->assertTrue($recoveredMayor->is_active);
        $this->assertSame('mayor_approver', $recoveredMayor->role);
        $this->assertTrue(Hash::check(self::RECOVERED_PASSWORD, $recoveredMayor->password));
        $this->assertGreaterThan(0, AuditLog::query()->where('action', 'identity.account.recovery_started')->where('entity_id', $mayorUser->id)->count());
    }

    public function test_unauthorized_mayor_role_assignments_and_non_mayor_offices_are_rejected(): void
    {
        $this->seed(MunicipalityStructureSeeder::class);

        $adminOffice = Department::query()->where('code', 'ADMIN')->firstOrFail();
        $mayorOffice = Department::query()->where('code', 'MAYOR')->firstOrFail();
        $engOffice = Department::query()->where('code', 'ENG')->firstOrFail();

        $admin = $this->createActiveAdmin($adminOffice, 'sysadmin');
        $ordinaryActor = User::query()->create([
            'name' => 'Ordinary Staff',
            'username' => 'ordinary.actor',
            'role' => 'department_head',
            'is_active' => true,
            'account_status' => 'active',
            'password' => self::PASSWORD,
        ]);
        Employee::query()->create([
            'employee_number' => null,
            'full_name' => 'Ordinary Staff',
            'user_id' => $ordinaryActor->id,
            'department_id' => $engOffice->id,
            'position_title' => 'Engineer',
            'employment_status' => 'active',
        ]);

        $engEmployee = Employee::query()->create([
            'employee_number' => null,
            'full_name' => 'Wrong Office Candidate',
            'user_id' => null,
            'department_id' => $engOffice->id,
            'position_title' => 'Engineer',
            'employment_status' => 'active',
        ]);

        $mayorEmployee = Employee::query()->create([
            'employee_number' => null,
            'full_name' => 'Mayor Candidate',
            'user_id' => null,
            'department_id' => $mayorOffice->id,
            'position_title' => 'Municipal Mayor',
            'employment_status' => 'active',
        ]);

        $service = app(StaffActivationService::class);

        // 1. Ordinary onboarding still rejects mayor_approver.
        try {
            $service->issue($this->iamActorRequest($admin), $admin, [
                'employee_id' => $mayorEmployee->id,
                'username' => 'blocked.mayor',
                'role' => 'mayor_approver',
            ]);
            $this->fail('Ordinary onboarding accepted mayor_approver.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('role', $exception->errors());
        }

        // 2. Non-system_admin operator cannot provision Mayor.
        try {
            $service->issueMayor($ordinaryActor, $mayorEmployee->id, 'denied.mayor');
            $this->fail('Non-admin operator provisioned Mayor.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
            $this->assertDatabaseMissing('users', ['username' => 'denied.mayor']);
        }

        // 3. Employee outside MAYOR office cannot receive mayor_approver.
        try {
            $service->issueMayor($admin, $engEmployee->id, 'wrong.office.mayor');
            $this->fail('Non-MAYOR office employee received mayor_approver.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('employee_id', $exception->errors());
        }
        $this->artisan('portal:mayor-account', [
            'action' => 'provision',
            '--operator' => 'sysadmin',
            '--employee-id' => (string) $engEmployee->id,
            '--username' => 'wrong.office.mayor',
        ])->assertFailed();

        // 4. Declining CLI confirmation leaves database untouched.
        $this->artisan('portal:mayor-account', [
            'action' => 'provision',
            '--operator' => 'sysadmin',
            '--employee-id' => (string) $mayorEmployee->id,
            '--username' => 'declined.mayor',
        ])->expectsConfirmation("Provision executive Mayor account 'declined.mayor' for employee #{$mayorEmployee->id}?", 'no')
            ->assertFailed();
        $this->assertDatabaseMissing('users', ['username' => 'declined.mayor']);

        // 5. Provision legitimate Mayor; verify duplicate Mayor is blocked and tampered office/role fails redemption.
        $issued = $service->issueMayor($admin, $mayorEmployee->id, 'valid.mayor');
        $mayorUser = $mayorEmployee->fresh()->user;

        $secondMayorEmployee = Employee::query()->create([
            'employee_number' => null,
            'full_name' => 'Duplicate Mayor Candidate',
            'user_id' => null,
            'department_id' => $mayorOffice->id,
            'position_title' => 'Municipal Mayor',
            'employment_status' => 'active',
        ]);
        try {
            $service->issueMayor($admin, $secondMayorEmployee->id, 'duplicate.mayor');
            $this->fail('Duplicate active/pending Mayor approver was permitted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('account', $exception->errors());
        }

        // Tampering role to system_admin or moving employee out of MAYOR fails redeem() without activating.
        $mayorUser->forceFill(['role' => 'system_admin'])->save();
        try {
            $service->redeem($issued['code'], self::PASSWORD);
            $this->fail('Tampered system_admin invitation redeemed.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('code', $exception->errors());
        }
        $mayorUser->forceFill(['role' => 'mayor_approver'])->save();

        $mayorEmployee->update(['department_id' => $engOffice->id]);
        try {
            $service->redeem($issued['code'], self::PASSWORD);
            $this->fail('Out-of-MAYOR-office mayor_approver invitation redeemed.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('code', $exception->errors());
        }
        $mayorEmployee->update(['department_id' => $mayorOffice->id]);

        // Ordinary recovery endpoint still refuses active mayor_approver, and non-admin cannot recover Mayor.
        $service->redeem($issued['code'], self::PASSWORD);
        $this->actingAs($admin)
            ->post("/admin/accounts/{$mayorUser->id}/recovery")
            ->assertForbidden();

        try {
            $service->recoverMayor($ordinaryActor, $mayorUser->fresh());
            $this->fail('Non-admin operator recovered Mayor.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    private function createActiveAdmin(Department $office, string $username): User
    {
        $admin = User::query()->create([
            'name' => 'System Administrator',
            'username' => $username,
            'email' => null,
            'password' => self::PASSWORD,
            'role' => 'system_admin',
            'is_active' => true,
            'account_status' => 'active',
        ]);
        Employee::query()->create([
            'employee_number' => null,
            'full_name' => 'System Administrator',
            'user_id' => $admin->id,
            'department_id' => $office->id,
            'position_title' => 'System Administrator',
            'employment_status' => 'active',
        ]);
        $this->configureIamAdministrator($admin);

        return $admin;
    }
}
