<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_authorities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('authority_type', 32)->index();
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('granted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('granted_at');
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('revoked_at')->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestampsTz();

            $table->index(['user_id', 'authority_type', 'revoked_at'], 'calendar_authorities_user_active_idx');
            $table->index(['department_id', 'authority_type', 'revoked_at'], 'calendar_authorities_dept_active_idx');
        });

        Schema::table('calendar_events', function (Blueprint $table): void {
            $table->foreignId('updated_by_user_id')->nullable()->after('created_by_user_id')->constrained('users')->nullOnDelete();
            $table->foreignId('cancelled_by_user_id')->nullable()->after('updated_by_user_id')->constrained('users')->nullOnDelete();
            $table->timestampTz('cancelled_at')->nullable()->after('cancelled_by_user_id');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                CREATE UNIQUE INDEX calendar_authorities_active_unique_idx
                ON public.calendar_authorities (user_id, authority_type, COALESCE(department_id, 0))
                WHERE revoked_at IS NULL
            SQL);

            DB::statement(<<<'SQL'
                DO $$
                BEGIN
                    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'kirion_g1b_app') THEN
                        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.calendar_authorities TO kirion_g1b_app;
                        GRANT USAGE, SELECT ON SEQUENCE public.calendar_authorities_id_seq TO kirion_g1b_app;
                    END IF;
                END $$;
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS public.calendar_authorities_active_unique_idx');
        }

        Schema::table('calendar_events', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('cancelled_by_user_id');
            $table->dropConstrainedForeignId('updated_by_user_id');
            $table->dropColumn('cancelled_at');
        });

        Schema::dropIfExists('calendar_authorities');
    }
};
