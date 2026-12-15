<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = true;

    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            $table->string('request_mode', 32)->default('inter_office');
            $table->unsignedInteger('assignment_sequence')->default(0);
            $table->timestampTz('assignment_acknowledged_at')->nullable();
            $table->foreignId('assignment_acknowledged_by_user_id')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();
            $table->unsignedInteger('assignment_acknowledged_sequence')->nullable();
            $table->foreignId('output_submitted_by_user_id')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();
            $table->index(['request_mode', 'current_department_id', 'status'], 'transactions_mode_dept_status_idx');
        });

        // Backfill assignment_sequence = 1 for already-assigned pre-existing rows so
        // assignment-bound acknowledgment works deterministically on upgraded data.
        DB::table('transactions')
            ->whereNotNull('assigned_employee_id')
            ->where('assignment_sequence', 0)
            ->update(['assignment_sequence' => 1]);

        Schema::create('work_request_validation_delegates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('department_id')->constrained('departments')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('granted_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('granted_at');
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('revoked_at')->nullable();
            $table->string('revocation_reason', 120)->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestampsTz();

            $table->index(['department_id', 'revoked_at'], 'wr_val_delegates_dept_active_idx');
            $table->index(['user_id', 'revoked_at'], 'wr_val_delegates_user_active_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE public.transactions
                    ADD CONSTRAINT transactions_request_mode_chk
                    CHECK (request_mode IN ('inter_office', 'intra_office_direct'));

                ALTER TABLE public.transactions
                    ADD CONSTRAINT transactions_assignment_sequence_nonneg_chk
                    CHECK (assignment_sequence >= 0);

                ALTER TABLE public.transactions
                    ADD CONSTRAINT transactions_ack_sequence_nonneg_chk
                    CHECK (assignment_acknowledged_sequence IS NULL OR assignment_acknowledged_sequence >= 1);

                CREATE UNIQUE INDEX wr_val_delegates_dept_user_active_uidx
                    ON public.work_request_validation_delegates (department_id, user_id)
                    WHERE revoked_at IS NULL;

                CREATE OR REPLACE FUNCTION public.wr_val_delegates_terminal_revocation_guard()
                RETURNS trigger
                LANGUAGE plpgsql
                SET search_path = pg_catalog
                AS $$
                BEGIN
                    IF OLD.revoked_at IS NOT NULL THEN
                        RAISE EXCEPTION 'Revoked work request validation delegate records are terminal and immutable'
                            USING ERRCODE = '23514';
                    END IF;

                    IF NEW.department_id IS DISTINCT FROM OLD.department_id
                        OR NEW.user_id IS DISTINCT FROM OLD.user_id
                        OR NEW.granted_by_user_id IS DISTINCT FROM OLD.granted_by_user_id
                        OR NEW.granted_at IS DISTINCT FROM OLD.granted_at
                        OR NEW.notes IS DISTINCT FROM OLD.notes
                        OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
                        RAISE EXCEPTION 'Work request validation delegate grant attribution is immutable; create a new designation'
                            USING ERRCODE = '23514';
                    END IF;

                    IF NEW.revoked_at IS NULL THEN
                        RAISE EXCEPTION 'Work request validation delegate updates are limited to terminal revocation'
                            USING ERRCODE = '23514';
                    END IF;

                    RETURN NEW;
                END;
                $$;

                CREATE TRIGGER wr_val_delegates_terminal_revocation_trigger
                    BEFORE UPDATE ON public.work_request_validation_delegates
                    FOR EACH ROW
                    EXECUTE FUNCTION public.wr_val_delegates_terminal_revocation_guard();

                DO $wr_grants$
                BEGIN
                    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'kirion_g1b_owner') THEN
                        ALTER TABLE public.work_request_validation_delegates OWNER TO kirion_g1b_owner;
                        ALTER SEQUENCE public.work_request_validation_delegates_id_seq OWNER TO kirion_g1b_owner;
                        ALTER FUNCTION public.wr_val_delegates_terminal_revocation_guard() OWNER TO kirion_g1b_owner;
                    END IF;

                    REVOKE ALL ON FUNCTION public.wr_val_delegates_terminal_revocation_guard() FROM PUBLIC;
                    REVOKE ALL ON TABLE public.work_request_validation_delegates FROM PUBLIC;

                    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'kirion_g1b_app') THEN
                        GRANT SELECT, INSERT ON TABLE public.work_request_validation_delegates TO kirion_g1b_app;
                        GRANT UPDATE (revoked_by_user_id, revoked_at, revocation_reason, updated_at)
                            ON TABLE public.work_request_validation_delegates TO kirion_g1b_app;
                        GRANT USAGE, SELECT ON SEQUENCE public.work_request_validation_delegates_id_seq TO kirion_g1b_app;
                    END IF;

                    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'n03_command') THEN
                        GRANT SELECT (
                            request_mode,
                            assignment_sequence,
                            assignment_acknowledged_at,
                            assignment_acknowledged_by_user_id,
                            assignment_acknowledged_sequence,
                            output_submitted_by_user_id
                        ) ON TABLE public.transactions TO n03_command;
                        GRANT INSERT (
                            request_mode,
                            assignment_sequence
                        ) ON TABLE public.transactions TO n03_command;
                        GRANT UPDATE (
                            assignment_sequence,
                            assignment_acknowledged_at,
                            assignment_acknowledged_by_user_id,
                            assignment_acknowledged_sequence,
                            output_submitted_by_user_id
                        ) ON TABLE public.transactions TO n03_command;
                        GRANT SELECT (id, department_id, user_id, revoked_at)
                            ON TABLE public.work_request_validation_delegates TO n03_command;
                    END IF;

                    -- Extend OPS009 close audit provenance when present (chronological migrate & 69->70 upgrade).
                    -- Fresh 0->70 persistent installs also apply this identical definition in finalize.sql.
                    IF to_regprocedure('public.ops009_verify_close_audit()') IS NOT NULL THEN
                        CREATE OR REPLACE FUNCTION public.ops009_verify_close_audit() RETURNS trigger
                        LANGUAGE plpgsql VOLATILE SECURITY INVOKER SET search_path=pg_catalog AS $guard$
                        DECLARE matches integer;
                        BEGIN
                            IF current_user <> 'n03_command' OR session_user <> 'n03_command' THEN
                                RETURN NULL; -- Ordinary Eloquent audit remains unaffected.
                            END IF;
                            IF TG_OP <> 'INSERT'
                               OR NEW.custody_operation_id IS NOT NULL
                               OR NEW.outcome IS DISTINCT FROM 'allowed'
                               OR NEW.integration_client_id IS NOT NULL THEN
                                RAISE EXCEPTION 'OPS009 close audit provenance rejected noncanonical row' USING ERRCODE='23514';
                            END IF;

                            SELECT count(*) INTO matches
                            FROM public.ops009_close_audit_bindings b
                            JOIN legacy_custody.operations o ON o.operation_id=b.operation_id
                            JOIN legacy_custody.operation_gates g ON g.operation_id=o.operation_id
                            JOIN legacy_custody.command_results cr ON cr.operation_id=o.operation_id
                            JOIN legacy_custody.terminal_receipts tr ON tr.operation_id=o.operation_id
                            JOIN public.transaction_events ev ON ev.id=b.transaction_event_id
                            JOIN public.transactions tx ON tx.id=b.transaction_id
                            JOIN public.users u ON u.id=o.actor_user_id
                            JOIN public.employees emp ON emp.user_id=o.actor_user_id
                            JOIN public.departments dep ON dep.id=o.office_id
                            WHERE b.audit_id=NEW.id
                              AND b.transaction_id=NEW.entity_id
                              AND NEW.entity_type='App\Models\WorkflowTransaction'
                              AND NEW.action='transaction.close'
                              AND NEW.actor_user_id=o.actor_user_id
                              AND NEW.actor_department_id=o.office_id
                              AND NEW.correlation_id=o.correlation_id
                              AND o.command_kind='transaction_transition'
                              AND o.command_action='close'
                              AND g.state='OPEN' AND g.fence_no=1
                              AND cr.fence_no=1
                              AND cr.source_kind='transaction'
                              AND cr.source_id=b.transaction_id
                              AND cr.transaction_event_id=b.transaction_event_id
                              AND cr.event_action='close'
                              AND cr.actor_user_id=o.actor_user_id
                              AND cr.office_id=o.office_id
                              AND cr.correlation_id=o.correlation_id
                              AND tr.outcome='COMMITTED'
                              AND tr.fence_no=1
                              AND tr.actor_user_id=o.actor_user_id
                              AND tr.manifest_digest=o.manifest_digest
                              AND tr.service_identity=o.service_identity
                              AND tr.evidence_ref='n03-g2b:transaction:'||b.transaction_id::text||':'||b.transaction_event_id::text
                              AND ev.transaction_id=b.transaction_id
                              AND ev.actor_user_id=o.actor_user_id
                              AND ev.action='close'
                              AND ev.from_department_id=o.office_id
                              AND ev.to_department_id=o.office_id
                              AND ev.new_status=tx.status
                              AND tx.status='closed'
                              AND tx.completed_at IS NOT NULL
                              AND tx.current_department_id=o.office_id
                              AND (
                                  tx.output_submitted_by_user_id IS NULL
                                  OR tx.output_submitted_by_user_id <> o.actor_user_id
                              )
                              AND (
                                  u.role='department_head'
                                  OR EXISTS (
                                      SELECT 1
                                        FROM public.work_request_validation_delegates d
                                       WHERE d.department_id=o.office_id
                                         AND d.user_id=o.actor_user_id
                                         AND d.revoked_at IS NULL
                                  )
                              )
                              AND u.is_active AND u.account_status='active' AND u.suspended_at IS NULL
                              AND emp.department_id=o.office_id AND emp.employment_status='active' AND emp.separation_date IS NULL
                              AND dep.is_active AND dep.is_routable;
                            IF matches <> 1 THEN
                                RAISE EXCEPTION 'OPS009 close audit event-operation-receipt provenance invalid' USING ERRCODE='23514';
                            END IF;
                            RETURN NULL;
                        END $guard$;

                        IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'kirion_g1b_owner') THEN
                            ALTER FUNCTION public.ops009_verify_close_audit() OWNER TO kirion_g1b_owner;
                        END IF;
                        REVOKE ALL ON FUNCTION public.ops009_verify_close_audit() FROM PUBLIC;
                    END IF;
                END $wr_grants$;
                SQL);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Work request assignment and validation schema migration is forward-only; use non-destructive feature reversal.');
    }
};
