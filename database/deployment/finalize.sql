-- Every persistent bootstrap runs under a maintenance window and one transaction.
DO $owners$
DECLARE obj record;
BEGIN
 FOR obj IN SELECT schemaname,tablename FROM pg_tables WHERE schemaname IN ('public','legacy_custody') LOOP
  EXECUTE format('ALTER TABLE %I.%I OWNER TO kirion_g1b_owner',obj.schemaname,obj.tablename);
 END LOOP;
 FOR obj IN SELECT schemaname,sequencename FROM pg_sequences WHERE schemaname IN ('public','legacy_custody') LOOP
  EXECUTE format('ALTER SEQUENCE %I.%I OWNER TO kirion_g1b_owner',obj.schemaname,obj.sequencename);
 END LOOP;
 FOR obj IN SELECT p.oid::regprocedure AS signature FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace
  WHERE n.nspname IN ('public','legacy_custody') AND p.prorettype='trigger'::regtype LOOP
  EXECUTE format('ALTER FUNCTION %s OWNER TO kirion_g1b_owner',obj.signature);
 END LOOP;
END $owners$;
REVOKE ALL ON SCHEMA public FROM PUBLIC;
REVOKE ALL ON public.migrations FROM PUBLIC,kirion_g1b_app,kirion_g1b_custody,n03_stage,n03_command,n03_reconcile,n03_reader;
REVOKE UPDATE,DELETE,TRUNCATE ON public.audit_logs FROM PUBLIC,kirion_g1b_app;
REVOKE ALL ON TABLE public.calendar_authorities FROM PUBLIC,kirion_g1b_app,kirion_g1b_custody,n03_stage,n03_command,n03_reconcile,n03_reader;
GRANT SELECT,INSERT ON TABLE public.calendar_authorities TO kirion_g1b_app;
GRANT UPDATE (revoked_by_user_id,revoked_at,revocation_reason,updated_at) ON TABLE public.calendar_authorities TO kirion_g1b_app;
GRANT USAGE,SELECT ON SEQUENCE public.calendar_authorities_id_seq TO kirion_g1b_app;
REVOKE ALL ON TABLE public.dms_collections,public.dms_custodians,public.dms_folders,public.dms_documents,public.dms_document_versions,public.dms_storage_operations FROM PUBLIC,kirion_g1b_app,kirion_g1b_custody,n03_stage,n03_command,n03_reconcile,n03_reader;
GRANT SELECT,INSERT,UPDATE ON TABLE public.dms_collections TO kirion_g1b_app;
GRANT USAGE,SELECT ON SEQUENCE public.dms_collections_id_seq TO kirion_g1b_app;
GRANT SELECT,INSERT ON TABLE public.dms_custodians TO kirion_g1b_app;
GRANT UPDATE (revoked_by_user_id,revoked_at,revocation_reason,updated_at) ON TABLE public.dms_custodians TO kirion_g1b_app;
GRANT USAGE,SELECT ON SEQUENCE public.dms_custodians_id_seq TO kirion_g1b_app;
GRANT SELECT,INSERT,UPDATE ON TABLE public.dms_folders TO kirion_g1b_app;
GRANT USAGE,SELECT ON SEQUENCE public.dms_folders_id_seq TO kirion_g1b_app;
GRANT SELECT,INSERT,UPDATE ON TABLE public.dms_documents TO kirion_g1b_app;
GRANT USAGE,SELECT ON SEQUENCE public.dms_documents_id_seq TO kirion_g1b_app;
GRANT SELECT,INSERT ON TABLE public.dms_document_versions TO kirion_g1b_app;
GRANT USAGE,SELECT ON SEQUENCE public.dms_document_versions_id_seq TO kirion_g1b_app;
GRANT SELECT,INSERT ON TABLE public.dms_storage_operations TO kirion_g1b_app;
GRANT UPDATE (dms_document_id,target_version_number,checksum_sha256,size_bytes,status,failure_reason,finalized_at) ON TABLE public.dms_storage_operations TO kirion_g1b_app;
REVOKE ALL ON TABLE public.work_request_validation_delegates FROM PUBLIC,kirion_g1b_app,kirion_g1b_custody,n03_stage,n03_command,n03_reconcile,n03_reader;
GRANT SELECT,INSERT ON TABLE public.work_request_validation_delegates TO kirion_g1b_app;
GRANT UPDATE (revoked_by_user_id,revoked_at,revocation_reason,updated_at) ON TABLE public.work_request_validation_delegates TO kirion_g1b_app;
GRANT USAGE,SELECT ON SEQUENCE public.work_request_validation_delegates_id_seq TO kirion_g1b_app;
GRANT SELECT (id,department_id,user_id,revoked_at) ON TABLE public.work_request_validation_delegates TO n03_command;
GRANT SELECT (request_mode,assignment_sequence,assignment_acknowledged_at,assignment_acknowledged_by_user_id,assignment_acknowledged_sequence,output_submitted_by_user_id,routing_direction,deadline_mode) ON TABLE public.transactions TO n03_command;
GRANT INSERT (request_mode,assignment_sequence,routing_direction,deadline_mode) ON TABLE public.transactions TO n03_command;
GRANT UPDATE (assignment_sequence,assignment_acknowledged_at,assignment_acknowledged_by_user_id,assignment_acknowledged_sequence,output_submitted_by_user_id) ON TABLE public.transactions TO n03_command;
REVOKE ALL ON TABLE public.transaction_review_entries FROM PUBLIC,kirion_g1b_app,kirion_g1b_custody,n03_stage,n03_command,n03_reconcile,n03_reader;
GRANT SELECT,INSERT ON TABLE public.transaction_review_entries TO kirion_g1b_app;
GRANT USAGE,SELECT ON SEQUENCE public.transaction_review_entries_id_seq TO kirion_g1b_app;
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
ALTER FUNCTION public.ops009_verify_close_audit() OWNER TO kirion_g1b_owner;
REVOKE ALL ON FUNCTION public.ops009_verify_close_audit() FROM PUBLIC;
DO $functions$
DECLARE obj record;
BEGIN
 FOR obj IN SELECT p.oid::regprocedure AS signature FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace
 WHERE n.nspname IN ('public','legacy_custody') AND p.prorettype='trigger'::regtype LOOP
  EXECUTE format('REVOKE ALL ON FUNCTION %s FROM PUBLIC',obj.signature);
 END LOOP;
END $functions$;
DO $verify$
BEGIN
 IF (SELECT count(*) FROM pg_roles WHERE rolname IN
 ('kirion_g1b_owner','kirion_g1b_migrator','kirion_g1b_app','kirion_g1b_custody','kirion_g1b_repair','n03_stage','n03_command','n03_reconcile','n03_reader'))<>9
 OR EXISTS(SELECT 1 FROM pg_roles WHERE rolname IN ('kirion_g1b_owner','kirion_g1b_repair') AND rolcanlogin)
 OR EXISTS(SELECT 1 FROM pg_roles WHERE rolname IN ('kirion_g1b_migrator','kirion_g1b_app','kirion_g1b_custody','n03_stage','n03_command','n03_reconcile','n03_reader') AND NOT rolcanlogin)
 OR NOT pg_has_role('kirion_g1b_migrator','kirion_g1b_owner','MEMBER')
 OR has_column_privilege('n03_reader','public.users','password','SELECT')
 OR has_column_privilege('n03_reader','public.users','mfa_secret','SELECT')
 OR has_column_privilege('n03_command','public.users','password','SELECT')
 OR EXISTS(SELECT 1 FROM pg_roles WHERE rolname IN
 ('kirion_g1b_owner','kirion_g1b_migrator','kirion_g1b_app','kirion_g1b_custody','kirion_g1b_repair','n03_stage','n03_command','n03_reconcile','n03_reader')
 AND (rolsuper OR rolcreatedb OR rolcreaterole OR rolreplication OR rolbypassrls OR rolinherit))
 OR EXISTS(SELECT 1 FROM pg_auth_members m JOIN pg_roles r ON r.oid=m.member
 WHERE r.rolname IN ('kirion_g1b_app','kirion_g1b_custody','n03_stage','n03_command','n03_reconcile','n03_reader'))
 OR has_table_privilege('kirion_g1b_app','public.audit_logs','UPDATE')
 OR has_table_privilege('kirion_g1b_app','public.calendar_authorities','DELETE')
 OR has_table_privilege('kirion_g1b_app','public.calendar_authorities','TRUNCATE')
 OR has_column_privilege('kirion_g1b_app','public.calendar_authorities','user_id','UPDATE')
 OR has_column_privilege('kirion_g1b_app','public.calendar_authorities','authorization_reference','UPDATE')
 OR has_table_privilege('kirion_g1b_app','public.dms_collections','DELETE')
 OR has_table_privilege('kirion_g1b_app','public.dms_collections','TRUNCATE')
 OR has_table_privilege('kirion_g1b_app','public.dms_custodians','DELETE')
 OR has_table_privilege('kirion_g1b_app','public.dms_custodians','TRUNCATE')
 OR has_column_privilege('kirion_g1b_app','public.dms_custodians','user_id','UPDATE')
 OR has_column_privilege('kirion_g1b_app','public.dms_custodians','authorization_reference','UPDATE')
 OR has_table_privilege('kirion_g1b_app','public.dms_folders','DELETE')
 OR has_table_privilege('kirion_g1b_app','public.dms_folders','TRUNCATE')
 OR has_table_privilege('kirion_g1b_app','public.dms_documents','DELETE')
 OR has_table_privilege('kirion_g1b_app','public.dms_documents','TRUNCATE')
 OR has_table_privilege('kirion_g1b_app','public.dms_document_versions','UPDATE')
 OR has_table_privilege('kirion_g1b_app','public.dms_document_versions','DELETE')
 OR has_table_privilege('kirion_g1b_app','public.dms_document_versions','TRUNCATE')
 OR has_table_privilege('kirion_g1b_app','public.dms_storage_operations','DELETE')
 OR has_table_privilege('kirion_g1b_app','public.dms_storage_operations','TRUNCATE')
 OR has_column_privilege('kirion_g1b_app','public.dms_storage_operations','storage_path','UPDATE')
 OR has_table_privilege('kirion_g1b_app','public.work_request_validation_delegates','DELETE')
 OR has_table_privilege('kirion_g1b_app','public.work_request_validation_delegates','TRUNCATE')
 OR has_column_privilege('kirion_g1b_app','public.work_request_validation_delegates','user_id','UPDATE')
 OR has_column_privilege('kirion_g1b_app','public.work_request_validation_delegates','department_id','UPDATE')
 OR has_table_privilege('n03_command','public.work_request_validation_delegates','INSERT')
 OR has_table_privilege('n03_command','public.work_request_validation_delegates','UPDATE')
 OR has_table_privilege('n03_command','public.work_request_validation_delegates','DELETE')
 OR has_table_privilege('kirion_g1b_app','public.transaction_review_entries','UPDATE')
 OR has_table_privilege('kirion_g1b_app','public.transaction_review_entries','DELETE')
 OR has_table_privilege('kirion_g1b_app','public.transaction_review_entries','TRUNCATE')
 OR has_table_privilege('n03_command','public.transaction_review_entries','INSERT')
 OR has_table_privilege('n03_command','public.transaction_review_entries','UPDATE')
 OR has_table_privilege('n03_command','public.transaction_review_entries','DELETE')
 OR has_table_privilege('kirion_g1b_app','legacy_custody.operations','INSERT')
 OR has_table_privilege('n03_reader','public.users','UPDATE')
 OR has_table_privilege('n03_stage','public.audit_logs','UPDATE')
 OR has_table_privilege('kirion_g1b_app','public.plan_custody_generations','SELECT') THEN
 RAISE EXCEPTION 'Persistent role lattice verification failed';
 END IF;
END $verify$;
