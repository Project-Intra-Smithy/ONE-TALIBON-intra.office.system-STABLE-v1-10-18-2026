<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = true;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Remove mandatory external LGU authorization-reference requirements from
        // ordinary software designations while preserving the nullable
        // authorization_reference column and any historical values.
        DB::statement(<<<'SQL'
            ALTER TABLE public.calendar_authorities
                DROP CONSTRAINT IF EXISTS calendar_authorities_type_scope_chk,
                ADD CONSTRAINT calendar_authorities_type_scope_chk
                CHECK (
                    (authority_type = 'department_manager' AND department_id IS NOT NULL)
                    OR (authority_type = 'municipality_publisher' AND department_id IS NULL)
                )
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE public.dms_custodians
                DROP CONSTRAINT IF EXISTS dms_custodians_scope_chk,
                ADD CONSTRAINT dms_custodians_scope_chk
                CHECK (
                    (scope_type = 'department' AND department_id IS NOT NULL)
                    OR (scope_type = 'municipal' AND department_id IS NULL)
                )
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement(<<<'SQL'
            ALTER TABLE public.calendar_authorities
                DROP CONSTRAINT IF EXISTS calendar_authorities_type_scope_chk,
                ADD CONSTRAINT calendar_authorities_type_scope_chk
                CHECK (
                    (authority_type = 'department_manager' AND department_id IS NOT NULL)
                    OR (
                        authority_type = 'municipality_publisher'
                        AND department_id IS NULL
                        AND authorization_reference IS NOT NULL
                        AND length(btrim(authorization_reference)) >= 3
                    )
                )
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE public.dms_custodians
                DROP CONSTRAINT IF EXISTS dms_custodians_scope_chk,
                ADD CONSTRAINT dms_custodians_scope_chk
                CHECK (
                    (scope_type = 'department' AND department_id IS NOT NULL)
                    OR (
                        scope_type = 'municipal'
                        AND department_id IS NULL
                        AND authorization_reference IS NOT NULL
                        AND length(btrim(authorization_reference)) >= 3
                    )
                )
        SQL);
    }
};
