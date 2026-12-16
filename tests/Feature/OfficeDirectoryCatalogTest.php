<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Services\AuthenticationAssurance;
use App\Services\DirectoryOfficeEnrollment;
use App\Services\OfficeDirectoryCatalog;
use App\Services\WorkRequestCreationOptions;
use Database\Seeders\MunicipalityStructureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OfficeDirectoryCatalogTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, int> */
    private const GROUP_COUNTS = [
        'Planning' => 2,
        'Executive' => 2,
        'Legislative' => 2,
        'Infrastructure' => 2,
        'Finance' => 4,
        'Administration' => 4,
        'Social' => 9,
        'Economic' => 8,
        'Environment' => 2,
        'Education' => 1,
        'Transport' => 1,
        'National Agency' => 1,
        'Community' => 1,
        'Community Partners' => 2,
    ];

    public function test_every_directory_office_has_a_unique_backing_code_separate_from_system_administration(): void
    {
        $raw = config('office_directory.entries');
        $this->assertCount(41, $raw);
        $this->assertCount(14, config('office_directory.groups'));
        $this->assertSame(array_keys(self::GROUP_COUNTS), config('office_directory.groups'));
        $this->assertSame(self::GROUP_COUNTS, array_count_values(array_column($raw, 'group')));
        $this->assertSame(array_map(static fn (int $n): string => sprintf('FOCAL-%03d', $n), range(1, 41)), array_column($raw, 'key'));
        $this->assertCount(41, array_unique(array_column($raw, 'name')));
        $this->assertCount(41, array_unique(array_column($raw, 'key')));
        $this->assertCount(41, array_unique(array_column($raw, 'backendCode')));
        $this->assertNotContains(null, array_column($raw, 'backendCode'));
        $this->assertNotContains('ADMIN', array_column($raw, 'backendCode'));
        foreach ($raw as $item) {
            foreach (['name', 'shortName', 'responsibility'] as $field) {
                $this->assertNotSame('', $item[$field]);
            }
        }
        $this->assertSame('MUNICIPAL_ADMIN', $raw[4]['backendCode']);
        $this->assertSame('Municipal Zoning Administration Office', $raw[40]['name']);
        $this->assertSame('ZONING', $raw[40]['backendCode']);
        $this->assertSame('6747de783d3b548be0a7c49968a2f71a68430e4987eb6dfc6970f773a5317b53', hash('sha256', json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)));
    }

    public function test_missing_department_rows_never_delete_directory_cards_or_create_phantom_routing(): void
    {
        $result = app(OfficeDirectoryCatalog::class)->props();
        $this->assertCount(41, $result['directoryEntries']);
        $this->assertCount(14, $result['directoryGroups']);
        foreach ($result['directoryEntries'] as $entry) {
            $this->assertNull($entry['backingDepartmentCode']);
            $this->assertNull($entry['recordsHref']);
            $this->assertFalse($entry['routable']);
        }
        $this->assertSame(0, Department::query()->count());
    }

    public function test_enrollment_is_repeatable_and_keeps_system_administration_separate(): void
    {
        $admin = $this->department('ADMIN', true, true);
        $admin->update(['name' => 'Office of the Municipal Administrator']);
        $operator = $this->human('system_admin', $admin);
        $planning = $this->department('MPDO', false, false);
        $zoning = $this->department('ZONING', false, false);

        app(DirectoryOfficeEnrollment::class)->apply();
        app(DirectoryOfficeEnrollment::class)->apply();

        $this->assertSame(42, Department::query()->count());
        $this->assertSame($admin->id, Department::query()->where('code', 'ADMIN')->value('id'));
        $this->assertSame('System Administration', $admin->fresh()->name);
        $this->assertSame($admin->id, $operator->fresh('employee')->employee->department_id);
        $this->assertSame('system_admin', $operator->fresh()->role);
        $this->assertSame(1, User::query()->count());
        $this->assertSame(1, Employee::query()->count());
        $this->assertSame($planning->id, Department::query()->where('code', 'MPDO')->value('id'));
        $this->assertTrue($planning->fresh()->is_active);
        $this->assertTrue($planning->fresh()->is_routable);
        $this->assertSame($zoning->id, Department::query()->where('code', 'ZONING')->value('id'));
        $this->assertSame('Municipal Zoning Administration Office', $zoning->fresh()->name);

        $entries = collect(app(OfficeDirectoryCatalog::class)->props()['directoryEntries'])->keyBy('key');
        $this->assertSame('MUNICIPAL_ADMIN', $entries['FOCAL-005']['backingDepartmentCode']);
        $this->assertSame('ZONING', $entries['FOCAL-041']['backingDepartmentCode']);
        foreach ($entries as $entry) {
            $this->assertTrue($entry['routable']);
            $this->assertNull($entry['recordsHref']);
        }

        $this->assertEqualsCanonicalizing(
            array_column(config('office_directory.entries'), 'backendCode'),
            Department::query()->activeRoutable()->where('code', '!=', 'ADMIN')->pluck('code')->all(),
        );

        $requester = $this->human('department_staff', $planning);
        $destinations = app(WorkRequestCreationOptions::class)->for($requester)['departments']->pluck('code')->all();
        $this->assertContains('MUNICIPAL_ADMIN', $destinations);
        $this->assertContains('ZONING', $destinations);
        $this->assertNotContains('MPDO', $destinations);
    }

    public function test_fresh_seed_and_existing_enrollment_converge_on_office_classification(): void
    {
        $this->seed(MunicipalityStructureSeeder::class);
        $codes = array_column(config('office_directory.entries'), 'backendCode');
        $seeded = Department::query()->whereIn('code', $codes)->get()->keyBy('code');
        $this->assertSame('System Administration', Department::query()->where('code', 'ADMIN')->value('name'));
        $this->assertSame('executive_office', $seeded['MUNICIPAL_ADMIN']->office_type);

        $seededClassification = $seeded->map(fn (Department $office): array => [$office->branch, $office->office_type])->all();
        Department::query()->where('code', 'MUNICIPAL_ADMIN')->update(['office_type' => 'department']);
        Department::query()->where('code', 'VICE_MAYOR')->update(['branch' => 'executive']);

        app(DirectoryOfficeEnrollment::class)->apply();
        foreach ($seededClassification as $code => $classification) {
            $office = Department::query()->where('code', $code)->firstOrFail();
            $this->assertSame($classification, [$office->branch, $office->office_type], $code);
            $this->assertSame($seeded[$code]->id, $office->id);
        }
        $this->assertSame('department', Department::query()->where('code', 'ZONING')->value('office_type'));
        $this->assertSame('legislative_office', Department::query()->where('code', 'SB_SECRETARY')->value('office_type'));
    }

    public function test_operator_command_preview_and_testing_guard_do_not_enroll_offices(): void
    {
        $this->department('ADMIN', true, true);

        $this->artisan('portal:enroll-directory-offices')->assertExitCode(0);
        $this->artisan('portal:enroll-directory-offices', ['--apply' => true])->assertExitCode(1);

        $this->assertSame(['ADMIN'], Department::query()->pluck('code')->all());
    }

    public function test_exact_active_routable_department_code_is_the_only_mapping_source(): void
    {
        $routable = $this->department('MPDO', true, true);
        $inactive = $this->department('MAYOR', false, true);
        $disabled = $this->department('ENG', true, false);
        $before = Department::query()->orderBy('id')->pluck('code', 'id')->all();
        $result = collect(app(OfficeDirectoryCatalog::class)->props()['directoryEntries'])->keyBy('key');

        $this->assertSame($routable->code, $result['FOCAL-001']['backingDepartmentCode']);
        $this->assertTrue($result['FOCAL-001']['routable']);
        $this->assertSame($inactive->code, $result['FOCAL-002']['backingDepartmentCode']);
        $this->assertFalse($result['FOCAL-002']['routable']);
        $this->assertSame($disabled->code, $result['FOCAL-006']['backingDepartmentCode']);
        $this->assertFalse($result['FOCAL-006']['routable']);

        foreach (['FOCAL-003', 'FOCAL-025', 'FOCAL-037', 'FOCAL-039', 'FOCAL-040'] as $key) {
            $this->assertNull($result[$key]['backingDepartmentCode']);
            $this->assertFalse($result[$key]['routable']);
            $this->assertNull($result[$key]['recordsHref']);
        }
        $this->assertSame($before, Department::query()->orderBy('id')->pluck('code', 'id')->all());
        $this->assertSame(3, Department::query()->count());
    }

    public function test_employee_directory_view_preserves_existing_index_and_operational_summary(): void
    {
        $office = $this->department('MPDO', true, true);
        $actor = $this->human('department_staff', $office);
        $this->actingAs($actor)->get('/departments?view=directory')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Departments/Index')
                ->has('directoryEntries', 41)
                ->has('directoryGroups', 14)
                ->has('departments', 1)
                ->where('summary.offices', 1)
                ->missing('staffWorkload')
                ->missing('recentActivity')
                ->missing('metrics'));
    }

    public function test_head_default_still_workspace_but_explicit_directory_never_contains_workload(): void
    {
        $office = $this->department('MPDO', true, true);
        $head = $this->human('department_head', $office);
        $this->asAssured($head)->get('/departments')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Departments/Workspace'));

        $this->asAssured($head)->get('/departments?view=directory')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Departments/Index')
                ->has('directoryEntries', 41)
                ->missing('staffWorkload')
                ->missing('recentActivity')
                ->missing('metrics')
                ->missing('oldestUnresolved'));
    }

    public function test_assured_system_admin_cannot_acquire_head_workload_from_query_view(): void
    {
        $office = $this->department('MPDO', true, true);
        $admin = $this->human('system_admin', $office);
        $response = $this->asAssured($admin)->get('/departments?view=directory')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Departments/Index')
                ->has('directoryEntries', 41)
                ->missing('staffWorkload')
                ->missing('recentActivity'));
        $this->assertStringNotContainsString('PRIVATE-HOME-ADDRESS-SENTINEL', $response->getContent());
        $this->assertStringNotContainsString('PRIVATE-GSIS-SENTINEL', $response->getContent());
    }

    public function test_anonymous_request_cannot_read_directory_under_existing_middleware(): void
    {
        $this->get('/departments?view=directory')->assertRedirect(route('login'));
    }

    public function test_inactive_account_is_redirected_before_directory_projection(): void
    {
        $office = $this->department('MPDO', true, true);
        $actor = $this->human('department_staff', $office);
        $actor->forceFill(['is_active' => false])->save();

        $this->actingAs($actor)->get('/departments?view=directory')
            ->assertRedirect(route('login'));
    }

    public function test_mfa_pending_privileged_account_is_redirected_before_directory_projection(): void
    {
        $office = $this->department('MPDO', true, true);
        $admin = $this->human('system_admin', $office);
        $admin->forceFill([
            'mfa_secret' => 'local-test-only-mfa-secret',
            'mfa_confirmed_at' => now(),
            'mfa_version' => 1,
        ])->save();

        auth()->guard('web')->login($admin);
        $this->withSession(['auth_session_version' => (int) $admin->session_version]);
        $this->get('/departments?view=directory')
            ->assertRedirect(route('mfa.challenge'));
    }

    public function test_unknown_view_and_untrusted_catalog_key_cannot_create_departments(): void
    {
        $office = $this->department('MPDO', true, true);
        $actor = $this->human('department_staff', $office);
        $before = Department::query()->orderBy('id')->pluck('code', 'id')->all();

        $this->actingAs($actor)->get('/departments?view=FOCAL-039&receiver=FOCAL-040')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Departments/Index')
                ->has('directoryEntries', 41));
        $this->assertSame($before, Department::query()->orderBy('id')->pluck('code', 'id')->all());
    }

    private function department(string $code, bool $active, bool $routable): Department
    {
        return Department::query()->create([
            'code' => $code,
            'name' => 'Synthetic Department '.$code,
            'short_name' => $code,
            'branch' => 'executive',
            'office_type' => 'department',
            'sort_order' => 10,
            'is_active' => $active,
            'is_routable' => $routable,
        ]);
    }

    private function human(string $role, Department $department): User
    {
        $user = User::query()->create([
            'name' => 'Catalog Test Actor',
            'email' => 'catalog-'.$role.'@example.test',
            'password' => 'password',
            'role' => $role,
            'is_active' => true,
        ]);
        Employee::query()->create([
            'employee_number' => 'CAT-'.strtoupper($role),
            'full_name' => $user->name,
            'work_email' => $user->email,
            'user_id' => $user->id,
            'department_id' => $department->id,
            'position_title' => 'Synthetic Test Officer',
            'employment_status' => 'active',
        ]);

        return $user->fresh('employee.department');
    }

    private function asAssured(User $user): static
    {
        $user->forceFill([
            'mfa_secret' => 'r17-local-synthetic-only',
            'mfa_confirmed_at' => now(),
            'mfa_version' => 1,
        ])->save();

        return $this->actingAs($user)->withSession([
            AuthenticationAssurance::SESSION_USER_KEY => $user->id,
            AuthenticationAssurance::SESSION_VERSION_KEY => 1,
            AuthenticationAssurance::SESSION_VERIFIED_AT_KEY => now()->getTimestamp(),
        ]);
    }
}
