<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use LogicException;

final class DirectoryOfficeEnrollment
{
    public function apply(): void
    {
        $entries = config('office_directory.entries', []);
        $codes = array_column($entries, 'backendCode');

        if (count($entries) !== 41 || in_array(null, $codes, true) || count(array_unique($codes)) !== 41 || in_array('ADMIN', $codes, true)) {
            throw new LogicException('Office enrollment requires 41 unique codes separate from ADMIN.');
        }

        DB::transaction(function () use ($entries): void {
            foreach ($entries as $index => $entry) {
                $code = $entry['backendCode'];
                $existing = DB::table('departments')->where('code', $code)->first(['id']);

                if ($existing !== null) {
                    $updates = [
                        'is_active' => true,
                        'is_routable' => true,
                        'updated_at' => now(),
                    ];
                    if ($code === 'ZONING') {
                        $updates['name'] = $entry['name'];
                    }
                    DB::table('departments')->where('id', $existing->id)->update($updates);

                    continue;
                }

                $branch = match ($entry['group']) {
                    'Legislative' => 'legislative',
                    'National Agency' => 'national_agency',
                    'Community', 'Community Partners' => 'community',
                    default => 'executive',
                };

                DB::table('departments')->insert([
                    'code' => $code,
                    'name' => $entry['name'],
                    'short_name' => $entry['shortName'],
                    'branch' => $branch,
                    'office_type' => 'department',
                    'parent_department_id' => null,
                    'is_active' => true,
                    'is_routable' => true,
                    'sort_order' => ($index + 1) * 10,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }
}
