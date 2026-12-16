<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\StaffActivationInvitation;
use App\Models\User;
use App\Services\StaffActivationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ManageMayorAccountCommand extends Command
{
    protected $signature = 'portal:mayor-account
        {action : Lifecycle action: provision or recover}
        {--operator=sysadmin : Active system_admin username authorizing this operation}
        {--employee-id= : Existing active employee ID in MAYOR (required for provision)}
        {--username= : Assigned portal username (required for provision)}
        {--contact-email= : Registered contact email address (optional)}
        {--user= : Existing mayor_approver username or user ID (required for recover)}';

    protected $description = 'Operator-authorized provisioning and controlled recovery for the Municipal Mayor approver account';

    public function handle(StaffActivationService $activation): int
    {
        if (DB::getDriverName() !== 'pgsql' || (! $this->input->isInteractive() && ! app()->environment('testing'))) {
            $this->error('Executive Mayor lifecycle operations require an interactive PostgreSQL maintenance session.');

            return self::FAILURE;
        }

        $action = strtolower(trim((string) $this->argument('action')));
        if (! in_array($action, ['provision', 'recover'], true)) {
            $this->error('Unsupported action. Use provision or recover.');

            return self::FAILURE;
        }

        $operatorUsername = strtolower(trim((string) $this->option('operator')));
        $operator = User::query()
            ->whereRaw('lower(btrim(username)) = ?', [$operatorUsername])
            ->where('role', 'system_admin')
            ->where('is_active', true)
            ->where('account_status', 'active')
            ->first();
        if (! $operator) {
            $this->error('Authorized active system_admin operator not found.');

            return self::FAILURE;
        }

        try {
            if ($action === 'provision') {
                return $this->handleProvision($activation, $operator);
            }

            return $this->handleRecover($activation, $operator);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    private function handleProvision(StaffActivationService $activation, User $operator): int
    {
        $employeeIdRaw = trim((string) $this->option('employee-id'));
        $username = trim((string) $this->option('username'));
        $contactEmail = trim((string) $this->option('contact-email'));

        if (! ctype_digit($employeeIdRaw) || $username === '') {
            $this->error('Provisioning requires --employee-id and --username.');

            return self::FAILURE;
        }

        $employee = Employee::query()->with('department')->find((int) $employeeIdRaw);
        if (! $employee || $employee->department?->code !== 'MAYOR') {
            $this->error('Target employee must exist and belong to the MAYOR office.');

            return self::FAILURE;
        }

        $database = DB::connection()->getDatabaseName();
        $this->line("Database: {$database}; operator: {$operator->username}; employee #{$employee->id} ({$employee->full_name}) -> MAYOR / mayor_approver.");
        if (! $this->confirm("Provision executive Mayor account '{$username}' for employee #{$employee->id}?", false)) {
            return self::FAILURE;
        }

        $issued = $activation->issueMayor($operator, $employee->id, $username, $contactEmail !== '' ? $contactEmail : null);
        $activation->markOperatorDisclosed($operator, $issued['invitation']);

        $this->printCredential($issued);

        return self::SUCCESS;
    }

    private function handleRecover(StaffActivationService $activation, User $operator): int
    {
        $targetInput = trim((string) $this->option('user'));
        if ($targetInput === '') {
            $this->error('Recovery requires --user (username or numeric user ID).');

            return self::FAILURE;
        }

        $subject = ctype_digit($targetInput)
            ? User::query()->find((int) $targetInput)
            : User::query()->whereRaw('lower(btrim(username)) = ?', [strtolower($targetInput)])->first();

        if (! $subject || $subject->role !== 'mayor_approver') {
            $this->error('Target active mayor_approver account not found.');

            return self::FAILURE;
        }

        $database = DB::connection()->getDatabaseName();
        $this->line("Database: {$database}; operator: {$operator->username}; target: {$subject->username} (#{$subject->id}).");
        if (! $this->confirm("Start controlled recovery for Mayor account '{$subject->username}' (invalidates password, sessions, and MFA)?", false)) {
            return self::FAILURE;
        }

        $issued = $activation->recoverMayor($operator, $subject);
        $activation->markOperatorDisclosed($operator, $issued['invitation']);

        $this->printCredential($issued);

        return self::SUCCESS;
    }

    /** @param array{invitation: StaffActivationInvitation, code: string} $issued */
    private function printCredential(array $issued): void
    {
        $invitation = $issued['invitation']->fresh();
        $timezone = (string) config('app.timezone', 'Asia/Manila');
        $expiresAt = $invitation->expires_at->timezone($timezone)->toIso8601String();

        $this->info('Executive Mayor activation credential issued (shown once).');
        $this->line("Username: {$invitation->username}");
        $this->line("Role: {$invitation->role}");
        $this->line('Office: MAYOR');
        $this->line('Activation URL: '.url('/activate-account'));
        $this->line("Expires at: {$expiresAt}");
        $this->line("Enrollment key: {$issued['code']}");
    }
}
