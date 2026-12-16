<?php

namespace App\Console\Commands;

use App\Services\DirectoryOfficeEnrollment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class EnrollDirectoryOffices extends Command
{
    protected $signature = 'portal:enroll-directory-offices {--apply : Apply the reviewed 41-office catalog to this database}';

    protected $description = 'Enroll directory offices on an operator-selected database';

    public function handle(DirectoryOfficeEnrollment $enrollment): int
    {
        $codes = array_column(config('office_directory.entries', []), 'backendCode');
        if (count($codes) !== 41 || count(array_unique($codes)) !== 41 || in_array(null, $codes, true) || in_array('ADMIN', $codes, true)) {
            $this->error('The office catalog is not the reviewed 41-office set.');

            return self::FAILURE;
        }

        $database = DB::connection()->getDatabaseName();
        $role = DB::selectOne('SELECT session_user AS role')->role;
        $this->line("Target database: {$database}; session role: {$role}; catalog offices: 41.");
        $adminName = DB::table('departments')->where('code', 'ADMIN')->value('name');
        if ($adminName === 'Office of the Municipal Administrator') {
            $this->line('Legacy ADMIN label will be corrected to System Administration; its identifier and account links remain unchanged.');
        } elseif ($adminName !== null && $adminName !== 'System Administration') {
            $this->warn('ADMIN has a nonstandard label and will be left unchanged for separate review.');
        }

        if (! $this->option('apply')) {
            $this->line('Preview only. Pass --apply with the approved maintenance database credentials.');

            return self::SUCCESS;
        }

        if (DB::getDriverName() !== 'pgsql' || app()->environment('testing') || ! $this->input->isInteractive()) {
            $this->error('Office enrollment requires an interactive PostgreSQL maintenance session.');

            return self::FAILURE;
        }

        if (! $this->confirm("Enroll all 41 offices in {$database} as active and routable?")) {
            return self::FAILURE;
        }

        $enrollment->apply();
        $this->info('Directory offices enrolled. Verify the portal before user onboarding.');

        return self::SUCCESS;
    }
}
