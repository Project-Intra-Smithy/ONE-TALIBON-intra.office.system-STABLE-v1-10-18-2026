<?php

namespace Tests\Feature;

use App\Http\Middleware\SecurityHeaders;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityHeadersCspTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_emits_defensive_csp_with_exact_bootstrap_hash_and_no_unsafe_inline_scripts(): void
    {
        $response = $this->get('/login');
        $response->assertOk();

        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertNotSame('', $csp);
        $this->assertStringContainsString("default-src 'self'", $csp);
        $this->assertStringContainsString("object-src 'none'", $csp);
        $this->assertStringContainsString("frame-ancestors 'self'", $csp);
        $this->assertStringContainsString("base-uri 'self'", $csp);
        $this->assertStringContainsString("form-action 'self'", $csp);
        $this->assertStringContainsString("frame-src 'self' blob:", $csp);
        $this->assertStringContainsString("img-src 'self' data: blob:", $csp);

        $hash = SecurityHeaders::appearanceBootstrapScriptHash();
        $this->assertMatchesRegularExpression("/^'sha256-[A-Za-z0-9+\/=]+'$/", $hash);
        $this->assertStringContainsString("script-src 'self' {$hash}", $csp);

        preg_match('/script-src\s+([^;]+)/', $csp, $scriptDirective);
        $this->assertNotEmpty($scriptDirective[1] ?? '');
        $this->assertStringNotContainsString("'unsafe-inline'", $scriptDirective[1]);
        $this->assertStringNotContainsString("'unsafe-eval'", $scriptDirective[1]);

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_authenticated_dashboard_emits_defensive_csp(): void
    {
        $office = Department::query()->create([
            'code' => 'MPDO',
            'name' => 'Municipal Planning and Development Office',
            'short_name' => 'Planning',
            'branch' => 'executive',
            'office_type' => 'department',
            'is_active' => true,
            'is_routable' => true,
        ]);
        $user = User::query()->create([
            'name' => 'CSP Test Head',
            'username' => 'csp_test_head',
            'email' => 'csp_test_head@talibon.local',
            'password' => 'CspTestPass!2026',
            'role' => 'department_head',
            'is_active' => true,
            'account_status' => 'active',
        ]);
        Employee::query()->create([
            'user_id' => $user->id,
            'department_id' => $office->id,
            'employee_number' => 'CSP-TEST-001',
            'full_name' => 'CSP Test Head',
            'position_title' => 'Department Head',
            'employment_status' => 'active',
        ]);

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertOk();
        $this->assertStringContainsString("object-src 'none'", (string) $response->headers->get('Content-Security-Policy'));
    }
}
