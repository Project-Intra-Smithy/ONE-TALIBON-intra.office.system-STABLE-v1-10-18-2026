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
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('authority_type', 32)->index();
            $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignId('granted_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('granted_at');
            $table->string('authorization_reference', 255)->nullable();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('revoked_at')->nullable();
            $table->string('revocation_reason', 255)->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestampsTz();

            $table->index(['user_id', 'authority_type', 'revoked_at'], 'calendar_authorities_user_active_idx');
            $table->index(['department_id', 'authority_type', 'revoked_at'], 'calendar_authorities_dept_active_idx');
        });

        Schema::table('calendar_events', function (Blueprint $table): void {
            $table->unsignedInteger('revision')->default(1)->after('status');
            $table->foreignId('updated_by_user_id')->nullable()->after('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('cancelled_by_user_id')->nullable()->after('updated_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('cancelled_at')->nullable()->after('cancelled_by_user_id');
            $table->timestampTz('archived_at')->nullable()->index()->after('cancelled_at');
            $table->foreignId('archived_by_user_id')->nullable()->after('archived_at')->constrained('users')->restrictOnDelete();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                ALTER TABLE public.calendar_authorities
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
                ALTER TABLE public.calendar_authorities
                    ADD CONSTRAINT calendar_authorities_revocation_chronology_chk
                    CHECK (revoked_at IS NULL OR revoked_at >= granted_at)
            SQL);

            DB::statement(<<<'SQL'
                ALTER TABLE public.calendar_authorities
                    ADD CONSTRAINT calendar_authorities_revocation_attribution_chk
                    CHECK (revoked_at IS NOT NULL OR (revoked_by_user_id IS NULL AND revocation_reason IS NULL))
            SQL);

            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION public.calendar_authorities_terminal_revocation_guard() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
                BEGIN
                    IF OLD.revoked_at IS NOT NULL THEN
                        RAISE EXCEPTION 'Revoked calendar authority records are terminal and cannot be reactivated or modified'
                            USING ERRCODE = '23514';
                    END IF;
                    IF NEW.revoked_at IS NULL THEN
                        RAISE EXCEPTION 'Active calendar authority updates must record a terminal revocation timestamp'
                            USING ERRCODE = '23514';
                    END IF;
                    RETURN NEW;
                END;
                $$;

                REVOKE ALL ON FUNCTION public.calendar_authorities_terminal_revocation_guard() FROM PUBLIC;

                CREATE TRIGGER calendar_authorities_terminal_revocation_trigger
                BEFORE UPDATE ON public.calendar_authorities
                FOR EACH ROW EXECUTE FUNCTION public.calendar_authorities_terminal_revocation_guard();
            SQL);

            DB::statement(<<<'SQL'
                ALTER TABLE public.calendar_events
                    ADD CONSTRAINT calendar_events_revision_positive_chk
                    CHECK (revision >= 1)
            SQL);

            DB::statement(<<<'SQL'
                CREATE UNIQUE INDEX calendar_authorities_active_unique_idx
                ON public.calendar_authorities (user_id, authority_type, COALESCE(department_id, 0))
                WHERE revoked_at IS NULL
            SQL);

            DB::statement(<<<'SQL'
                DO $$
                BEGIN
                    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'kirion_g1b_app') THEN
                        REVOKE ALL ON TABLE public.calendar_authorities FROM PUBLIC, kirion_g1b_app;
                        GRANT SELECT, INSERT ON TABLE public.calendar_authorities TO kirion_g1b_app;
                        GRANT UPDATE (revoked_by_user_id, revoked_at, revocation_reason, updated_at) ON TABLE public.calendar_authorities TO kirion_g1b_app;
                        GRANT USAGE, SELECT ON SEQUENCE public.calendar_authorities_id_seq TO kirion_g1b_app;
                    END IF;
                END $$;
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS calendar_authorities_terminal_revocation_trigger ON public.calendar_authorities');
            DB::statement('DROP FUNCTION IF EXISTS public.calendar_authorities_terminal_revocation_guard()');
            DB::statement('DROP INDEX IF EXISTS public.calendar_authorities_active_unique_idx');
            DB::statement('ALTER TABLE public.calendar_events DROP CONSTRAINT IF EXISTS calendar_events_revision_positive_chk');
        }

        Schema::table('calendar_events', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('archived_by_user_id');
            $table->dropIndex(['archived_at']);
            $table->dropColumn('archived_at');
            $table->dropConstrainedForeignId('cancelled_by_user_id');
            $table->dropConstrainedForeignId('updated_by_user_id');
            $table->dropColumn(['cancelled_at', 'revision']);
        });

        Schema::dropIfExists('calendar_authorities');
    }
};
