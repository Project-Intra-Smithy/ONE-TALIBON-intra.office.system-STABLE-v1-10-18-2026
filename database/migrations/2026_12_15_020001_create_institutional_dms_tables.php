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
        Schema::create('dms_collections', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('scope_type', 24)->index();
            $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->string('name', 160);
            $table->string('normalized_name', 160);
            $table->string('description', 500)->nullable();
            $table->string('default_confidentiality', 24)->default('internal');
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('archived_at')->nullable()->index();
            $table->foreignId('archived_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('archive_reason', 255)->nullable();
            $table->timestampTz('restored_at')->nullable();
            $table->foreignId('restored_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();

            $table->index(['scope_type', 'department_id', 'archived_at'], 'dms_collections_scope_dept_arch_idx');
        });

        Schema::create('dms_custodians', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('scope_type', 24)->index();
            $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignId('collection_id')->nullable()->constrained('dms_collections')->restrictOnDelete();
            $table->foreignId('granted_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('granted_at');
            $table->string('authorization_reference', 255)->nullable();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('revoked_at')->nullable();
            $table->string('revocation_reason', 255)->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestampsTz();

            $table->index(['user_id', 'scope_type', 'revoked_at'], 'dms_custodians_user_scope_active_idx');
            $table->index(['department_id', 'scope_type', 'revoked_at'], 'dms_custodians_dept_scope_active_idx');
        });

        Schema::create('dms_folders', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('collection_id')->constrained('dms_collections')->restrictOnDelete();
            $table->foreignId('parent_folder_id')->nullable()->constrained('dms_folders')->restrictOnDelete();
            $table->string('name', 160);
            $table->string('normalized_name', 160);
            $table->unsignedSmallInteger('depth')->default(0);
            $table->unsignedInteger('version_lock')->default(1);
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('archived_at')->nullable()->index();
            $table->foreignId('archived_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('archive_reason', 255)->nullable();
            $table->timestampTz('restored_at')->nullable();
            $table->foreignId('restored_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();

            $table->index(['collection_id', 'parent_folder_id', 'archived_at'], 'dms_folders_col_parent_arch_idx');
        });

        Schema::create('dms_documents', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('collection_id')->constrained('dms_collections')->restrictOnDelete();
            $table->foreignId('folder_id')->nullable()->constrained('dms_folders')->restrictOnDelete();
            $table->foreignId('owner_department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->string('document_type_code', 32)->nullable()->index();
            $table->string('functional_classification_code', 32)->nullable()->index();
            $table->string('confidentiality', 24)->default('internal')->index();
            $table->string('external_reference', 120)->nullable()->index();
            $table->jsonb('thematic_tags')->default('[]');
            $table->unsignedInteger('current_version_number')->default(0);
            $table->unsignedBigInteger('current_version_id')->nullable();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('archived_at')->nullable()->index();
            $table->foreignId('archived_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('archive_reason', 255)->nullable();
            $table->timestampTz('restored_at')->nullable();
            $table->foreignId('restored_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();

            $table->index(['collection_id', 'folder_id', 'archived_at'], 'dms_documents_col_folder_arch_idx');
            $table->index(['owner_department_id', 'confidentiality', 'archived_at'], 'dms_documents_dept_conf_arch_idx');
        });

        Schema::create('dms_document_versions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('dms_document_id')->constrained('dms_documents')->restrictOnDelete();
            $table->unsignedInteger('version_number');
            $table->string('original_name', 255);
            $table->string('mime_type', 160);
            $table->string('extension', 16);
            $table->unsignedBigInteger('size_bytes');
            $table->string('storage_disk', 64);
            $table->string('storage_path', 500)->unique();
            $table->char('checksum_sha256', 64);
            $table->string('change_summary', 500)->nullable();
            $table->foreignId('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['dms_document_id', 'version_number'], 'dms_document_versions_doc_ver_unique');
            $table->index(['dms_document_id', 'created_at'], 'dms_document_versions_doc_created_idx');
        });

        Schema::create('dms_storage_operations', function (Blueprint $table): void {
            $table->uuid('operation_id')->primary();
            $table->foreignId('dms_document_id')->nullable()->constrained('dms_documents')->restrictOnDelete();
            $table->unsignedInteger('target_version_number')->nullable();
            $table->string('storage_disk', 64);
            $table->string('storage_path', 500)->unique();
            $table->char('checksum_sha256', 64)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('status', 24)->index();
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->string('failure_reason', 500)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('finalized_at')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                ALTER TABLE public.dms_collections
                    ADD CONSTRAINT dms_collections_scope_dept_chk
                    CHECK (
                        (scope_type = 'department' AND department_id IS NOT NULL)
                        OR (scope_type = 'municipal' AND department_id IS NULL)
                    ),
                    ADD CONSTRAINT dms_collections_confidentiality_chk
                    CHECK (default_confidentiality IN ('public', 'internal', 'restricted', 'confidential'))
            SQL);

            DB::statement(<<<'SQL'
                CREATE UNIQUE INDEX dms_collections_active_name_unique_idx
                ON public.dms_collections (scope_type, COALESCE(department_id, 0), normalized_name)
                WHERE archived_at IS NULL
            SQL);

            DB::statement(<<<'SQL'
                ALTER TABLE public.dms_custodians
                    ADD CONSTRAINT dms_custodians_scope_chk
                    CHECK (
                        (scope_type = 'department' AND department_id IS NOT NULL)
                        OR (
                            scope_type = 'municipal'
                            AND department_id IS NULL
                            AND authorization_reference IS NOT NULL
                            AND length(btrim(authorization_reference)) >= 3
                        )
                    ),
                    ADD CONSTRAINT dms_custodians_revocation_chronology_chk
                    CHECK (revoked_at IS NULL OR revoked_at >= granted_at),
                    ADD CONSTRAINT dms_custodians_revocation_attribution_chk
                    CHECK (revoked_at IS NOT NULL OR (revoked_by_user_id IS NULL AND revocation_reason IS NULL))
            SQL);

            DB::statement(<<<'SQL'
                CREATE UNIQUE INDEX dms_custodians_active_unique_idx
                ON public.dms_custodians (user_id, scope_type, COALESCE(department_id, 0), COALESCE(collection_id, 0))
                WHERE revoked_at IS NULL
            SQL);

            DB::statement(<<<'SQL'
                ALTER TABLE public.dms_folders
                    ADD CONSTRAINT dms_folders_depth_chk CHECK (depth >= 0 AND depth <= 12),
                    ADD CONSTRAINT dms_folders_version_lock_chk CHECK (version_lock >= 1),
                    ADD CONSTRAINT dms_folders_no_self_parent_chk CHECK (parent_folder_id IS NULL OR parent_folder_id <> id)
            SQL);

            DB::statement(<<<'SQL'
                CREATE UNIQUE INDEX dms_folders_active_sibling_unique_idx
                ON public.dms_folders (collection_id, COALESCE(parent_folder_id, 0), normalized_name)
                WHERE archived_at IS NULL
            SQL);

            DB::statement(<<<'SQL'
                ALTER TABLE public.dms_documents
                    ADD CONSTRAINT dms_documents_confidentiality_chk
                    CHECK (confidentiality IN ('public', 'internal', 'restricted', 'confidential')),
                    ADD CONSTRAINT dms_documents_version_number_chk
                    CHECK (current_version_number >= 0)
            SQL);

            DB::statement(<<<'SQL'
                ALTER TABLE public.dms_document_versions
                    ADD CONSTRAINT dms_document_versions_num_positive_chk CHECK (version_number >= 1),
                    ADD CONSTRAINT dms_document_versions_size_positive_chk CHECK (size_bytes > 0),
                    ADD CONSTRAINT dms_document_versions_sha256_chk CHECK (checksum_sha256 ~ '^[a-f0-9]{64}$')
            SQL);

            DB::statement(<<<'SQL'
                ALTER TABLE public.dms_storage_operations
                    ADD CONSTRAINT dms_storage_operations_status_chk
                    CHECK (status IN ('staged', 'committed', 'rolled_back', 'recovered')),
                    ADD CONSTRAINT dms_storage_operations_sha256_chk
                    CHECK (checksum_sha256 IS NULL OR checksum_sha256 ~ '^[a-f0-9]{64}$')
            SQL);

            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION public.dms_custodians_terminal_revocation_guard() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
                BEGIN
                    IF OLD.revoked_at IS NOT NULL THEN
                        RAISE EXCEPTION 'Revoked institutional custodian records are terminal and cannot be reactivated or modified'
                            USING ERRCODE = '23514';
                    END IF;
                    IF NEW.revoked_at IS NULL THEN
                        RAISE EXCEPTION 'Active institutional custodian updates must record a terminal revocation timestamp'
                            USING ERRCODE = '23514';
                    END IF;
                    IF NEW.user_id <> OLD.user_id
                        OR NEW.scope_type <> OLD.scope_type
                        OR NEW.department_id IS DISTINCT FROM OLD.department_id
                        OR NEW.collection_id IS DISTINCT FROM OLD.collection_id
                        OR NEW.granted_by_user_id <> OLD.granted_by_user_id
                        OR NEW.granted_at <> OLD.granted_at
                        OR NEW.authorization_reference IS DISTINCT FROM OLD.authorization_reference THEN
                        RAISE EXCEPTION 'Immutable institutional custodian grant fields cannot be modified'
                            USING ERRCODE = '23514';
                    END IF;
                    RETURN NEW;
                END;
                $$;

                REVOKE ALL ON FUNCTION public.dms_custodians_terminal_revocation_guard() FROM PUBLIC;

                CREATE TRIGGER dms_custodians_terminal_revocation_trigger
                BEFORE UPDATE ON public.dms_custodians
                FOR EACH ROW EXECUTE FUNCTION public.dms_custodians_terminal_revocation_guard();

                CREATE OR REPLACE FUNCTION public.dms_folders_hierarchy_guard() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
                DECLARE
                    parent_col bigint;
                    parent_depth smallint;
                    cursor_id bigint;
                    hops integer := 0;
                BEGIN
                    IF TG_OP = 'UPDATE' AND NEW.collection_id <> OLD.collection_id THEN
                        RAISE EXCEPTION 'Institutional folders cannot move across collections'
                            USING ERRCODE = '23514';
                    END IF;

                    IF NEW.parent_folder_id IS NULL THEN
                        IF NEW.depth <> 0 THEN
                            RAISE EXCEPTION 'Root institutional folders must have depth 0'
                                USING ERRCODE = '23514';
                        END IF;
                        RETURN NEW;
                    END IF;

                    IF NEW.id IS NOT NULL AND NEW.parent_folder_id = NEW.id THEN
                        RAISE EXCEPTION 'Folder cannot be its own parent'
                            USING ERRCODE = '23514';
                    END IF;

                    SELECT collection_id, depth INTO parent_col, parent_depth
                    FROM public.dms_folders
                    WHERE id = NEW.parent_folder_id;

                    IF parent_col IS NULL THEN
                        RAISE EXCEPTION 'Parent institutional folder does not exist'
                            USING ERRCODE = '23503';
                    END IF;

                    IF parent_col <> NEW.collection_id THEN
                        RAISE EXCEPTION 'Parent institutional folder must belong to the same collection'
                            USING ERRCODE = '23514';
                    END IF;

                    IF NEW.depth <> parent_depth + 1 OR NEW.depth > 12 THEN
                        RAISE EXCEPTION 'Invalid institutional folder depth'
                            USING ERRCODE = '23514';
                    END IF;

                    cursor_id := NEW.parent_folder_id;
                    WHILE cursor_id IS NOT NULL LOOP
                        hops := hops + 1;
                        IF hops > 14 THEN
                            RAISE EXCEPTION 'Institutional folder hierarchy cycle or depth overflow detected'
                                USING ERRCODE = '23514';
                        END IF;
                        IF NEW.id IS NOT NULL AND cursor_id = NEW.id THEN
                            RAISE EXCEPTION 'Institutional folder cycle detected'
                                USING ERRCODE = '23514';
                        END IF;
                        SELECT parent_folder_id INTO cursor_id
                        FROM public.dms_folders
                        WHERE id = cursor_id;
                    END LOOP;

                    RETURN NEW;
                END;
                $$;

                REVOKE ALL ON FUNCTION public.dms_folders_hierarchy_guard() FROM PUBLIC;

                CREATE TRIGGER dms_folders_hierarchy_trigger
                BEFORE INSERT OR UPDATE ON public.dms_folders
                FOR EACH ROW EXECUTE FUNCTION public.dms_folders_hierarchy_guard();

                CREATE OR REPLACE FUNCTION public.dms_documents_collection_folder_guard() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
                DECLARE
                    folder_col bigint;
                BEGIN
                    IF TG_OP = 'UPDATE' THEN
                        IF NEW.collection_id <> OLD.collection_id THEN
                            RAISE EXCEPTION 'Institutional documents cannot be relocated across collections'
                                USING ERRCODE = '23514';
                        END IF;
                        IF NEW.owner_department_id IS DISTINCT FROM OLD.owner_department_id THEN
                            RAISE EXCEPTION 'Institutional document owning department cannot be reassigned'
                                USING ERRCODE = '23514';
                        END IF;
                        IF NEW.public_id <> OLD.public_id THEN
                            RAISE EXCEPTION 'Institutional document public identity is immutable'
                                USING ERRCODE = '23514';
                        END IF;
                    END IF;

                    IF NEW.folder_id IS NOT NULL THEN
                        SELECT collection_id INTO folder_col
                        FROM public.dms_folders
                        WHERE id = NEW.folder_id;

                        IF folder_col IS NULL OR folder_col <> NEW.collection_id THEN
                            RAISE EXCEPTION 'Document folder must belong to the same institutional collection'
                                USING ERRCODE = '23514';
                        END IF;
                    END IF;

                    RETURN NEW;
                END;
                $$;

                REVOKE ALL ON FUNCTION public.dms_documents_collection_folder_guard() FROM PUBLIC;

                CREATE TRIGGER dms_documents_collection_folder_trigger
                BEFORE INSERT OR UPDATE ON public.dms_documents
                FOR EACH ROW EXECUTE FUNCTION public.dms_documents_collection_folder_guard();

                CREATE OR REPLACE FUNCTION public.dms_document_versions_immutable_guard() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
                BEGIN
                    RAISE EXCEPTION 'Institutional document versions are strictly immutable and cannot be modified or deleted'
                        USING ERRCODE = '23514';
                END;
                $$;

                REVOKE ALL ON FUNCTION public.dms_document_versions_immutable_guard() FROM PUBLIC;

                CREATE TRIGGER dms_document_versions_immutable_trigger
                BEFORE UPDATE OR DELETE ON public.dms_document_versions
                FOR EACH ROW EXECUTE FUNCTION public.dms_document_versions_immutable_guard();

                CREATE OR REPLACE FUNCTION public.dms_storage_operations_terminal_guard() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'Institutional storage operation records cannot be deleted'
                            USING ERRCODE = '23514';
                    END IF;
                    IF OLD.status <> 'staged' THEN
                        RAISE EXCEPTION 'Finalized institutional storage operation records are immutable'
                            USING ERRCODE = '23514';
                    END IF;
                    IF NEW.operation_id <> OLD.operation_id
                        OR NEW.storage_disk <> OLD.storage_disk
                        OR NEW.storage_path <> OLD.storage_path
                        OR NEW.actor_user_id <> OLD.actor_user_id THEN
                        RAISE EXCEPTION 'Immutable institutional storage operation fields cannot be modified'
                            USING ERRCODE = '23514';
                    END IF;
                    RETURN NEW;
                END;
                $$;

                REVOKE ALL ON FUNCTION public.dms_storage_operations_terminal_guard() FROM PUBLIC;

                CREATE TRIGGER dms_storage_operations_terminal_trigger
                BEFORE UPDATE OR DELETE ON public.dms_storage_operations
                FOR EACH ROW EXECUTE FUNCTION public.dms_storage_operations_terminal_guard();
            SQL);

            DB::statement(<<<'SQL'
                DO $$
                BEGIN
                    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'kirion_g1b_app') THEN
                        REVOKE ALL ON TABLE
                            public.dms_collections,
                            public.dms_custodians,
                            public.dms_folders,
                            public.dms_documents,
                            public.dms_document_versions,
                            public.dms_storage_operations
                        FROM PUBLIC, kirion_g1b_app;

                        GRANT SELECT, INSERT, UPDATE ON TABLE public.dms_collections TO kirion_g1b_app;
                        GRANT USAGE, SELECT ON SEQUENCE public.dms_collections_id_seq TO kirion_g1b_app;

                        GRANT SELECT, INSERT ON TABLE public.dms_custodians TO kirion_g1b_app;
                        GRANT UPDATE (revoked_by_user_id, revoked_at, revocation_reason, updated_at) ON TABLE public.dms_custodians TO kirion_g1b_app;
                        GRANT USAGE, SELECT ON SEQUENCE public.dms_custodians_id_seq TO kirion_g1b_app;

                        GRANT SELECT, INSERT, UPDATE ON TABLE public.dms_folders TO kirion_g1b_app;
                        GRANT USAGE, SELECT ON SEQUENCE public.dms_folders_id_seq TO kirion_g1b_app;

                        GRANT SELECT, INSERT, UPDATE ON TABLE public.dms_documents TO kirion_g1b_app;
                        GRANT USAGE, SELECT ON SEQUENCE public.dms_documents_id_seq TO kirion_g1b_app;

                        GRANT SELECT, INSERT ON TABLE public.dms_document_versions TO kirion_g1b_app;
                        GRANT USAGE, SELECT ON SEQUENCE public.dms_document_versions_id_seq TO kirion_g1b_app;

                        GRANT SELECT, INSERT ON TABLE public.dms_storage_operations TO kirion_g1b_app;
                        GRANT UPDATE (dms_document_id, target_version_number, checksum_sha256, size_bytes, status, failure_reason, finalized_at) ON TABLE public.dms_storage_operations TO kirion_g1b_app;
                    END IF;
                END $$;
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS dms_storage_operations_terminal_trigger ON public.dms_storage_operations');
            DB::statement('DROP FUNCTION IF EXISTS public.dms_storage_operations_terminal_guard()');
            DB::statement('DROP TRIGGER IF EXISTS dms_document_versions_immutable_trigger ON public.dms_document_versions');
            DB::statement('DROP FUNCTION IF EXISTS public.dms_document_versions_immutable_guard()');
            DB::statement('DROP TRIGGER IF EXISTS dms_documents_collection_folder_trigger ON public.dms_documents');
            DB::statement('DROP FUNCTION IF EXISTS public.dms_documents_collection_folder_guard()');
            DB::statement('DROP TRIGGER IF EXISTS dms_folders_hierarchy_trigger ON public.dms_folders');
            DB::statement('DROP FUNCTION IF EXISTS public.dms_folders_hierarchy_guard()');
            DB::statement('DROP TRIGGER IF EXISTS dms_custodians_terminal_revocation_trigger ON public.dms_custodians');
            DB::statement('DROP FUNCTION IF EXISTS public.dms_custodians_terminal_revocation_guard()');
        }

        Schema::dropIfExists('dms_storage_operations');
        Schema::dropIfExists('dms_document_versions');
        Schema::dropIfExists('dms_documents');
        Schema::dropIfExists('dms_folders');
        Schema::dropIfExists('dms_custodians');
        Schema::dropIfExists('dms_collections');
    }
};
