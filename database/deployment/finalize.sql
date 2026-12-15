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
 OR has_table_privilege('kirion_g1b_app','legacy_custody.operations','INSERT')
 OR has_table_privilege('n03_reader','public.users','UPDATE')
 OR has_table_privilege('n03_stage','public.audit_logs','UPDATE')
 OR has_table_privilege('kirion_g1b_app','public.plan_custody_generations','SELECT') THEN
 RAISE EXCEPTION 'Persistent role lattice verification failed';
 END IF;
END $verify$;
