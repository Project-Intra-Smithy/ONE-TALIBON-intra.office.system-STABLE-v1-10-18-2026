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
        $isPgsql = DB::getDriverName() === 'pgsql';

        Schema::table('transactions', function (Blueprint $table) use ($isPgsql): void {
            $table->string('routing_direction', 16)->nullable()->index();
            $table->string('deadline_mode', 16)->nullable();
            $table->string('source_document_no', 80)->nullable()->index();
            $table->timestampTz('document_received_at')->nullable();
            $table->string('received_date_note', 120)->nullable();
            $table->string('external_sender_name', 180)->nullable();
            $table->string('external_sender_organization', 180)->nullable();
            $table->string('external_sender_contact', 180)->nullable();
            $table->string('physical_attachments_note', 160)->nullable();
            if ($isPgsql) {
                $table->jsonb('routing_purposes')->nullable();
            } else {
                $table->json('routing_purposes')->nullable();
            }
            $table->string('routing_purpose_other', 160)->nullable();
        });

        // Truthful historical backfill: only classify records whose routing direction
        // is established by authoritative existing relationships. Records whose
        // historical direction cannot be proven remain NULL (displayed truthfully as
        // unspecified rather than fabricated as Internal).
        if (Schema::hasTable('correspondence_records')) {
            DB::statement(<<<'SQL'
                UPDATE transactions
                SET routing_direction = 'incoming'
                WHERE routing_direction IS NULL
                  AND EXISTS (
                      SELECT 1
                      FROM correspondence_records cr
                      WHERE cr.workflow_transaction_id = transactions.id
                  )
            SQL);
        }

        DB::table('transactions')
            ->whereNull('routing_direction')
            ->where('transaction_type', 'internal_request')
            ->update(['routing_direction' => 'internal']);

        Schema::create('transaction_review_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('transaction_id')->constrained('transactions')->cascadeOnDelete();
            $table->string('entry_type', 24);
            $table->unsignedInteger('entry_number');
            $table->text('content');
            $table->string('proposed_next_target', 160)->nullable();
            $table->foreignId('document_id')->nullable()->constrained('documents')->restrictOnDelete();
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('department_id')->constrained('departments')->restrictOnDelete();
            $table->string('actor_position_title', 160)->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['transaction_id', 'entry_type', 'entry_number'], 'tx_review_entries_tx_type_num_uidx');
            $table->index(['transaction_id', 'created_at'], 'tx_review_entries_tx_created_idx');
        });

        if ($isPgsql) {
            DB::unprepared(<<<'SQL'
                ALTER TABLE public.transactions
                    ADD CONSTRAINT transactions_routing_direction_chk
                    CHECK (routing_direction IS NULL OR routing_direction IN ('incoming', 'internal', 'outgoing'));

                ALTER TABLE public.transactions
                    ADD CONSTRAINT transactions_deadline_mode_chk
                    CHECK (deadline_mode IS NULL OR deadline_mode IN ('sla_default', 'explicit', 'none'));

                ALTER TABLE public.transactions
                    ADD CONSTRAINT transactions_deadline_none_due_chk
                    CHECK (deadline_mode IS DISTINCT FROM 'none' OR due_at IS NULL);

                ALTER TABLE public.transactions
                    ADD CONSTRAINT transactions_purpose_other_chk
                    CHECK (routing_purpose_other IS NULL OR btrim(routing_purpose_other) <> '');

                ALTER TABLE public.transaction_review_entries
                    ADD CONSTRAINT tx_review_entries_type_chk
                    CHECK (entry_type IN ('finding', 'recommendation'));

                ALTER TABLE public.transaction_review_entries
                    ADD CONSTRAINT tx_review_entries_num_pos_chk
                    CHECK (entry_number >= 1);

                ALTER TABLE public.transaction_review_entries
                    ADD CONSTRAINT tx_review_entries_content_nonempty_chk
                    CHECK (btrim(content) <> '');

                CREATE OR REPLACE FUNCTION public.transaction_review_entries_append_only_guard()
                RETURNS trigger
                LANGUAGE plpgsql
                SET search_path = pg_catalog
                AS $$
                BEGIN
                    RAISE EXCEPTION 'Transaction technical review entries are append-only and immutable'
                        USING ERRCODE = '23514';
                END;
                $$;

                CREATE TRIGGER transaction_review_entries_append_only_trigger
                    BEFORE UPDATE OR DELETE ON public.transaction_review_entries
                    FOR EACH ROW
                    EXECUTE FUNCTION public.transaction_review_entries_append_only_guard();

                DO $drras_grants$
                BEGIN
                    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'kirion_g1b_owner') THEN
                        ALTER TABLE public.transaction_review_entries OWNER TO kirion_g1b_owner;
                        ALTER SEQUENCE public.transaction_review_entries_id_seq OWNER TO kirion_g1b_owner;
                        ALTER FUNCTION public.transaction_review_entries_append_only_guard() OWNER TO kirion_g1b_owner;
                    END IF;

                    REVOKE ALL ON FUNCTION public.transaction_review_entries_append_only_guard() FROM PUBLIC;
                    REVOKE ALL ON TABLE public.transaction_review_entries FROM PUBLIC;

                    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'kirion_g1b_app') THEN
                        GRANT SELECT, INSERT ON TABLE public.transaction_review_entries TO kirion_g1b_app;
                        GRANT USAGE, SELECT ON SEQUENCE public.transaction_review_entries_id_seq TO kirion_g1b_app;
                    END IF;

                    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'n03_command') THEN
                        GRANT SELECT (
                            routing_direction,
                            deadline_mode
                        ) ON TABLE public.transactions TO n03_command;
                        GRANT INSERT (
                            routing_direction,
                            deadline_mode
                        ) ON TABLE public.transactions TO n03_command;
                    END IF;
                END $drras_grants$;
                SQL);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('DRRAS institutional transaction standardization migration is forward-only; restore pre-upgrade backup to roll back.');
    }
};
