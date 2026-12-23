<?php

declare(strict_types=1);

namespace App\Deployment;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class SecurityCatalog
{
    public static function contract(): array
    {
        $index = json_decode(file_get_contents(database_path('deployment/security-contract.json')), true, 128, JSON_THROW_ON_ERROR);
        if (($index['format'] ?? null) !== 3) {
            throw new RuntimeException('Unsupported canonical policy format.');
        }
        $contract = [];
        foreach ($index['sections'] as $section) {
            $rows = [];
            foreach ($section['parts'] as $part) {
                if (! preg_match('/^security-contract\/[a-z_]+-[0-9]+\.json$/D', $part['file'])) {
                    throw new RuntimeException('Canonical policy path drift.');
                }
                $bytes = file_get_contents(database_path('deployment/'.$part['file']));
                if (! hash_equals($part['sha256'], hash('sha256', $bytes))) {
                    throw new RuntimeException('Canonical policy section digest mismatch.');
                }
                array_push($rows, ...json_decode($bytes, true, 128, JSON_THROW_ON_ERROR));
            }
            if (count($rows) !== $section['rows']) {
                throw new RuntimeException('Canonical policy section inventory mismatch.');
            }
            $contract[$section['name']] = $rows;
        }

        $version = (string) DB::selectOne("SELECT current_setting('server_version_num') AS version")->version;
        if (! array_key_exists($version, $index['runtime_profiles'] ?? [])) {
            throw new RuntimeException('Unqualified PostgreSQL catalog version.');
        }
        foreach ($index['runtime_profiles'][$version] as $part) {
            if (! preg_match('/^security-contract\/[a-z_]+-[0-9]+\.json$/D', $part['file'])) {
                throw new RuntimeException('Canonical runtime profile path drift.');
            }
            $bytes = file_get_contents(database_path('deployment/'.$part['file']));
            if (! hash_equals($part['sha256'], hash('sha256', $bytes))) {
                throw new RuntimeException('Canonical runtime profile digest mismatch.');
            }
            array_push($contract['system_routine_security'], ...json_decode($bytes, true, 128, JSON_THROW_ON_ERROR));
        }
        usort($contract['system_routine_security'], static fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));

        return $contract;
    }

    public const ROLES = ['kirion_g1b_app', 'kirion_g1b_custody', 'kirion_g1b_migrator', 'kirion_g1b_owner', 'kirion_g1b_repair', 'n03_command', 'n03_reader', 'n03_reconcile', 'n03_stage'];

    private const SCHEMAS = "n.nspname !~ '^pg_' AND n.nspname NOT IN ('information_schema')";

    public function snapshot(string $bootstrap): array
    {
        // ACL entries include grantor, grantee, privilege AND grant option, including PUBLIC/defaults.
        $acl = static fn (string $expression): string => "(SELECT coalesce(jsonb_agg(jsonb_build_array(pg_get_userbyid(a.grantor),CASE WHEN a.grantee=0 THEN 'PUBLIC' ELSE pg_get_userbyid(a.grantee) END,a.privilege_type,a.is_grantable) ORDER BY a.grantor::regrole::text,a.grantee::regrole::text,a.privilege_type), '[]'::jsonb) FROM aclexplode(NULLIF($expression,'{}'::aclitem[])) a)";
        $queries = [
            'system_language_security' => 'SELECT l.lanname AS name,pg_get_userbyid(l.lanowner) AS owner,l.lanispl,l.lanpltrusted,l.lanplcallfoid::regprocedure::text AS handler,l.laninline::regprocedure::text AS inline_handler,l.lanvalidator::regprocedure::text AS validator,'.$acl("coalesce(l.lanacl,acldefault('l',l.lanowner))").' AS acl FROM pg_language l',
            'system_extension_security' => 'SELECT e.extname AS name,pg_get_userbyid(e.extowner) AS owner,n.nspname AS schema,e.extrelocatable,e.extversion,e.extconfig,e.extcondition FROM pg_extension e JOIN pg_namespace n ON n.oid=e.extnamespace',
            'system_schema_security' => 'SELECT n.nspname AS name,pg_get_userbyid(n.nspowner) AS owner,'.$acl("coalesce(n.nspacl,acldefault('n',n.nspowner))")." AS acl FROM pg_namespace n WHERE n.nspname IN ('pg_catalog','information_schema')",
            'system_column_acl' => 'SELECT n.nspname||\'.\'||c.relname||\'.\'||a.attname AS name,'.$acl('a.attacl')." AS acl FROM pg_attribute a JOIN pg_class c ON c.oid=a.attrelid JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname IN ('pg_catalog','information_schema') AND a.attnum>0 AND NOT a.attisdropped AND a.attacl IS NOT NULL",
            'system_type_security' => 'SELECT n.nspname||\'.\'||t.typname AS name,pg_get_userbyid(t.typowner) AS owner,'.$acl("coalesce(t.typacl,acldefault('T',t.typowner))")." AS acl FROM pg_type t JOIN pg_namespace n ON n.oid=t.typnamespace WHERE n.nspname IN ('pg_catalog','information_schema')",
            'system_routine_security' => 'SELECT p.oid::regprocedure::text AS name,pg_get_userbyid(p.proowner) AS owner,p.prosrc,p.probin,p.prosecdef,p.proleakproof,p.proconfig,'.$acl("coalesce(p.proacl,acldefault('f',p.proowner))")." AS acl FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace WHERE n.nspname IN ('pg_catalog','information_schema')",
            'system_relation_security' => 'SELECT n.nspname||\'.\'||c.relname AS name,pg_get_userbyid(c.relowner) AS owner,c.relrowsecurity,c.relforcerowsecurity,c.reloptions,'.$acl("coalesce(c.relacl,acldefault(CASE WHEN c.relkind='S' THEN 'S'::\"char\" ELSE 'r'::\"char\" END,c.relowner))")." AS acl,CASE WHEN c.relkind IN ('v','m') THEN pg_get_viewdef(c.oid,true) END AS definition FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname IN ('pg_catalog','information_schema')",
            'system_rewrite_security' => "SELECT n.nspname||'.'||c.relname||'.'||r.rulename AS name,r.ev_type,r.ev_enabled,r.is_instead,pg_get_ruledef(r.oid,true) AS definition FROM pg_rewrite r JOIN pg_class c ON c.oid=r.ev_class JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname IN ('pg_catalog','information_schema')",
            'database' => 'SELECT pg_get_userbyid(d.datdba) AS owner,(SELECT spcname FROM pg_tablespace WHERE oid=d.dattablespace) AS tablespace,'.$acl("coalesce(d.datacl,acldefault('d',d.datdba))").' AS acl FROM pg_database d WHERE datname=current_database()',
            'schemas' => 'SELECT n.nspname AS name,pg_get_userbyid(n.nspowner) AS owner,'.$acl("coalesce(n.nspacl,acldefault('n',n.nspowner))").' AS acl FROM pg_namespace n WHERE '.self::SCHEMAS.' ORDER BY name',
            'relations' => 'SELECT n.nspname||\'.\'||c.relname AS name,c.relkind,c.relpersistence,pg_get_userbyid(c.relowner) AS owner,c.relrowsecurity,c.relforcerowsecurity,c.reloptions,'.$acl("coalesce(c.relacl,acldefault(CASE WHEN c.relkind='S' THEN 'S'::\"char\" ELSE 'r'::\"char\" END,c.relowner))")." AS acl,
                CASE WHEN c.relkind IN ('v','m') THEN pg_get_viewdef(c.oid,true) WHEN c.relkind IN ('i','I') THEN pg_get_indexdef(c.oid) END AS definition
                FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE ".self::SCHEMAS.' ORDER BY name',
            'columns' => 'SELECT n.nspname||\'.\'||c.relname||\'.\'||a.attname AS name,format_type(a.atttypid,a.atttypmod) AS type,a.attnotnull,a.attidentity,a.attgenerated,pg_get_expr(d.adbin,d.adrelid) AS default_expression,'.$acl("coalesce(a.attacl,'{}'::aclitem[])").' AS acl FROM pg_attribute a JOIN pg_class c ON c.oid=a.attrelid JOIN pg_namespace n ON n.oid=c.relnamespace LEFT JOIN pg_attrdef d ON d.adrelid=c.oid AND d.adnum=a.attnum WHERE '.self::SCHEMAS.' AND a.attnum>0 AND NOT a.attisdropped ORDER BY name',
            'routines' => 'SELECT p.oid::regprocedure::text AS name,pg_get_userbyid(p.proowner) AS owner,p.prosecdef,p.proleakproof,p.proconfig,p.provolatile,p.proparallel,pg_get_functiondef(p.oid) AS definition,'.$acl("coalesce(p.proacl,acldefault('f',p.proowner))").' AS acl FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace WHERE '.self::SCHEMAS.' ORDER BY name',
            'types' => 'SELECT n.nspname||\'.\'||t.typname AS name,t.typtype,pg_get_userbyid(t.typowner) AS owner,'.$acl("coalesce(t.typacl,acldefault('T',t.typowner))").' AS acl FROM pg_type t JOIN pg_namespace n ON n.oid=t.typnamespace WHERE '.self::SCHEMAS.' ORDER BY name',
            'constraints' => "SELECT n.nspname||'.'||c.relname||'.'||k.conname AS name,k.convalidated,pg_get_constraintdef(k.oid,true) AS definition FROM pg_constraint k JOIN pg_class c ON c.oid=k.conrelid JOIN pg_namespace n ON n.oid=c.relnamespace WHERE ".self::SCHEMAS.' ORDER BY name',
            'triggers' => "SELECT n.nspname||'.'||c.relname||'.'||t.tgname AS name,t.tgenabled,pg_get_triggerdef(t.oid,true) AS definition FROM pg_trigger t JOIN pg_class c ON c.oid=t.tgrelid JOIN pg_namespace n ON n.oid=c.relnamespace WHERE ".self::SCHEMAS.' AND NOT t.tgisinternal ORDER BY name',
            // RI trigger names contain installation-specific OIDs; bind their semantic identity instead.
            'internal_triggers' => "SELECT n.nspname||'.'||c.relname AS relation,k.conrelid::regclass::text AS constraint_relation,k.conname,t.tgtype,p.oid::regprocedure::text AS function,t.tgenabled,t.tgdeferrable,t.tginitdeferred
                FROM pg_trigger t JOIN pg_class c ON c.oid=t.tgrelid JOIN pg_namespace n ON n.oid=c.relnamespace JOIN pg_constraint k ON k.oid=t.tgconstraint JOIN pg_proc p ON p.oid=t.tgfoid WHERE ".self::SCHEMAS.' AND t.tgisinternal',
            'defaults' => "SELECT pg_get_userbyid(d.defaclrole) AS owner,coalesce(n.nspname,'*') AS schema,d.defaclobjtype,".$acl('d.defaclacl').' AS acl FROM pg_default_acl d LEFT JOIN pg_namespace n ON n.oid=d.defaclnamespace ORDER BY owner,schema,defaclobjtype',
            'policies' => 'SELECT * FROM pg_policies ORDER BY schemaname,tablename,policyname',
            'dependencies' => "SELECT pg_describe_object(d.classid,d.objid,d.objsubid) AS object,pg_describe_object(d.refclassid,d.refobjid,d.refobjsubid) AS reference,d.deptype
                FROM pg_depend d WHERE
                (d.classid='pg_class'::regclass AND d.objid IN (SELECT c.oid FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE ".self::SCHEMAS."))
                OR (d.classid='pg_proc'::regclass AND d.objid IN (SELECT p.oid FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace WHERE ".self::SCHEMAS."))
                OR (d.classid='pg_type'::regclass AND d.objid IN (SELECT t.oid FROM pg_type t JOIN pg_namespace n ON n.oid=t.typnamespace WHERE ".self::SCHEMAS."))
                OR (d.classid='pg_constraint'::regclass AND d.objid IN (SELECT k.oid FROM pg_constraint k JOIN pg_class c ON c.oid=k.conrelid JOIN pg_namespace n ON n.oid=c.relnamespace WHERE ".self::SCHEMAS."))
                OR (d.classid='pg_trigger'::regclass AND d.objid IN (SELECT t.oid FROM pg_trigger t JOIN pg_class c ON c.oid=t.tgrelid JOIN pg_namespace n ON n.oid=c.relnamespace WHERE ".self::SCHEMAS." AND NOT t.tgisinternal))
                OR (d.classid='pg_attrdef'::regclass AND d.objid IN (SELECT a.oid FROM pg_attrdef a JOIN pg_class c ON c.oid=a.adrelid JOIN pg_namespace n ON n.oid=c.relnamespace WHERE ".self::SCHEMAS.'))',
        ];
        $out = [];
        $priorSearchPath = (string) DB::selectOne('SHOW search_path')->search_path;
        DB::selectOne("SELECT set_config('search_path','pg_catalog',false)");
        try {
            foreach ($queries as $name => $query) {
                $out[$name] = array_map(static function ($row): array {
                    $row = (array) $row;
                    foreach (['acl'] as $field) {
                        if (isset($row[$field])) {
                            $row[$field] = json_decode($row[$field], true, 64, JSON_THROW_ON_ERROR);
                            // OID allocation differs across fresh/legacy clusters; normalize sort by names.
                            usort($row[$field], static fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));
                        }
                    }

                    return $row;
                }, DB::select($query));
            }
        } finally {
            DB::selectOne("SELECT set_config('search_path',?,false)", [$priorSearchPath]);
        }
        $roleSql = implode(',', array_map(static fn ($r) => "'".$r."'", self::ROLES));
        $out['roles'] = DB::select("SELECT rolname,rolsuper,rolinherit,rolcreaterole,rolcreatedb,rolcanlogin,rolreplication,rolbypassrls,rolconnlimit,rolvaliduntil::text,
            CASE WHEN rolcanlogin THEN rolpassword LIKE 'SCRAM-SHA-256$%' ELSE rolpassword IS NULL END AS credential_boundary
            FROM pg_authid WHERE rolname IN ($roleSql) ORDER BY rolname");
        $out['memberships'] = DB::select("SELECT r.rolname AS role,m.rolname AS member,pg_get_userbyid(a.grantor) AS grantor,a.admin_option,a.inherit_option,a.set_option FROM pg_auth_members a JOIN pg_roles r ON r.oid=a.roleid JOIN pg_roles m ON m.oid=a.member WHERE r.rolname IN ($roleSql) OR m.rolname IN ($roleSql) ORDER BY role,member");
        $out['startup_settings'] = DB::select("SELECT CASE WHEN s.setdatabase=0 THEN '*' WHEN d.datname=current_database() THEN '@database' ELSE d.datname END AS database,CASE WHEN s.setrole=0 THEN 'PUBLIC' ELSE r.rolname END AS role,s.setconfig
            FROM pg_db_role_setting s LEFT JOIN pg_database d ON d.oid=s.setdatabase LEFT JOIN pg_roles r ON r.oid=s.setrole
            WHERE r.rolname IN ($roleSql) OR d.datname=current_database()");
        // Exhaustive effective access, including grants inherited through PUBLIC and SET ROLE topology.
        $out['effective_relations'] = DB::select("SELECT r.rolname,n.nspname||'.'||c.relname AS name,
            CASE WHEN c.relkind='S' THEN ARRAY(SELECT has_sequence_privilege(r.oid,c.oid,p) FROM unnest(ARRAY['USAGE','SELECT','UPDATE','USAGE WITH GRANT OPTION','SELECT WITH GRANT OPTION','UPDATE WITH GRANT OPTION']) p)
            ELSE ARRAY(SELECT has_table_privilege(r.oid,c.oid,p) FROM unnest(ARRAY['SELECT','INSERT','UPDATE','DELETE','TRUNCATE','REFERENCES','TRIGGER','SELECT WITH GRANT OPTION','INSERT WITH GRANT OPTION','UPDATE WITH GRANT OPTION','DELETE WITH GRANT OPTION','TRUNCATE WITH GRANT OPTION','REFERENCES WITH GRANT OPTION','TRIGGER WITH GRANT OPTION']) p) END AS rights
            FROM pg_roles r CROSS JOIN pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE r.rolname IN ($roleSql) AND ".self::SCHEMAS." AND c.relkind IN ('r','p','v','m','S','f') ORDER BY rolname,name");
        $out['effective_columns'] = DB::select("SELECT r.rolname,n.nspname||'.'||c.relname||'.'||a.attname AS name,
            ARRAY(SELECT has_column_privilege(r.oid,c.oid,a.attnum,p) FROM unnest(ARRAY['SELECT','INSERT','UPDATE','REFERENCES','SELECT WITH GRANT OPTION','INSERT WITH GRANT OPTION','UPDATE WITH GRANT OPTION','REFERENCES WITH GRANT OPTION']) p) AS rights
            FROM pg_roles r CROSS JOIN pg_attribute a JOIN pg_class c ON c.oid=a.attrelid JOIN pg_namespace n ON n.oid=c.relnamespace WHERE r.rolname IN ($roleSql) AND ".self::SCHEMAS." AND c.relkind IN ('r','p','v','m','f') AND a.attnum>0 AND NOT a.attisdropped ORDER BY rolname,name");
        $out['effective_routines'] = DB::select("SELECT r.rolname,p.oid::regprocedure::text AS name,has_function_privilege(r.oid,p.oid,'EXECUTE') AS execute,has_function_privilege(r.oid,p.oid,'EXECUTE WITH GRANT OPTION') AS grantable FROM pg_roles r CROSS JOIN pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace WHERE r.rolname IN ($roleSql) AND ".self::SCHEMAS.' ORDER BY rolname,name');
        $out['effective_schemas'] = DB::select("SELECT r.rolname,n.nspname AS name,ARRAY(SELECT has_schema_privilege(r.oid,n.oid,p) FROM unnest(ARRAY['USAGE','CREATE','USAGE WITH GRANT OPTION','CREATE WITH GRANT OPTION']) p) AS rights FROM pg_roles r CROSS JOIN pg_namespace n WHERE r.rolname IN ($roleSql) AND ".self::SCHEMAS.' ORDER BY rolname,name');
        $out['effective_database'] = DB::select("SELECT r.rolname,ARRAY(SELECT has_database_privilege(r.oid,current_database(),p) FROM unnest(ARRAY['CONNECT','CREATE','TEMPORARY','CONNECT WITH GRANT OPTION','CREATE WITH GRANT OPTION','TEMPORARY WITH GRANT OPTION']) p) AS rights FROM pg_roles r WHERE rolname IN ($roleSql) ORDER BY rolname");
        $out['effective_types'] = DB::select("SELECT r.rolname,n.nspname||'.'||t.typname AS name,has_type_privilege(r.oid,t.oid,'USAGE') AS usage,has_type_privilege(r.oid,t.oid,'USAGE WITH GRANT OPTION') AS grantable FROM pg_roles r CROSS JOIN pg_type t JOIN pg_namespace n ON n.oid=t.typnamespace WHERE r.rolname IN ($roleSql) AND ".self::SCHEMAS);
        // Only the verified offline administrator identity varies between installations.
        $out = json_decode(str_replace(json_encode($bootstrap), '"@bootstrap"', json_encode($out, JSON_THROW_ON_ERROR)), true, 128, JSON_THROW_ON_ERROR);
        foreach ($out as &$rows) {
            foreach ($rows as &$row) {
                if (isset($row['acl'])) {
                    usort($row['acl'], static fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));
                }
            }
            unset($row);
            usort($rows, static fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));
        }

        return $out;
    }

    private const CALENDAR_ADDED_EVENT_COLUMNS = [
        'revision',
        'updated_by_user_id',
        'cancelled_by_user_id',
        'cancelled_at',
        'archived_at',
        'archived_by_user_id',
    ];

    private const CALENDAR_ADDED_EVENT_CONSTRAINTS = [
        'calendar_events_archived_by_user_id_foreign',
        'calendar_events_cancelled_by_user_id_foreign',
        'calendar_events_updated_by_user_id_foreign',
        'calendar_events_revision_positive_chk',
    ];

    private const WORK_REQUEST_ADDED_COLUMNS = [
        'request_mode',
        'assignment_sequence',
        'assignment_acknowledged_at',
        'assignment_acknowledged_by_user_id',
        'assignment_acknowledged_sequence',
        'output_submitted_by_user_id',
    ];

    private const WORK_REQUEST_ADDED_CONSTRAINTS = [
        'transactions_assignment_acknowledged_by_user_id_foreign',
        'transactions_output_submitted_by_user_id_foreign',
        'transactions_request_mode_chk',
        'transactions_assignment_sequence_nonneg_chk',
        'transactions_ack_sequence_nonneg_chk',
    ];

    private const DMS_TABLES = [
        'dms_collections',
        'dms_custodians',
        'dms_folders',
        'dms_documents',
        'dms_document_versions',
        'dms_storage_operations',
    ];

    private const DMS_TRIGGER_FUNCTIONS = [
        'dms_custodians_terminal_revocation_guard()',
        'dms_folders_hierarchy_guard()',
        'dms_documents_collection_folder_guard()',
        'dms_document_versions_immutable_guard()',
        'dms_storage_operations_terminal_guard()',
    ];

    private const DRRAS_ADDED_COLUMNS = [
        'routing_direction',
        'deadline_mode',
        'source_document_no',
        'document_received_at',
        'received_date_note',
        'external_sender_name',
        'external_sender_organization',
        'external_sender_contact',
        'physical_attachments_note',
        'routing_purposes',
        'routing_purpose_other',
    ];

    private const DRRAS_ADDED_INDEXES = [
        'transactions_routing_direction_index',
        'transactions_source_document_no_index',
    ];

    private const DRRAS_ADDED_CONSTRAINTS = [
        'transactions_routing_direction_chk',
        'transactions_deadline_mode_chk',
        'transactions_deadline_none_due_chk',
        'transactions_purpose_other_chk',
    ];

    private const PREDECESSOR_OPS009_CLOSE_AUDIT_DEF = <<<'SQL'
CREATE OR REPLACE FUNCTION public.ops009_verify_close_audit()
 RETURNS trigger
 LANGUAGE plpgsql
 SET search_path TO 'pg_catalog'
AS $function$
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
      AND u.role='department_head' AND u.is_active AND u.account_status='active'
      AND emp.department_id=o.office_id AND emp.employment_status='active'
      AND dep.is_active AND dep.is_routable;
    IF matches <> 1 THEN
        RAISE EXCEPTION 'OPS009 close audit event-operation-receipt provenance invalid' USING ERRCODE='23514';
    END IF;
    RETURN NULL;
END $function$

SQL;

    private const PREDECESSOR_CALENDAR_SCOPE_CHK_DEF = "CHECK (authority_type::text = 'department_manager'::text AND department_id IS NOT NULL OR authority_type::text = 'municipality_publisher'::text AND department_id IS NULL AND authorization_reference IS NOT NULL AND length(btrim(authorization_reference::text)) >= 3)";

    private const PREDECESSOR_DMS_CUSTODIAN_SCOPE_CHK_DEF = "CHECK (scope_type::text = 'department'::text AND department_id IS NOT NULL OR scope_type::text = 'municipal'::text AND department_id IS NULL AND authorization_reference IS NOT NULL AND length(btrim(authorization_reference::text)) >= 3)";

    /** @param array<int, string> $pendingMigrations */
    public static function predecessorContract(array $pendingMigrations = ['2026_12_23_000001_add_drras_transaction_standardization']): array
    {
        $stripCalendar = in_array('2026_12_15_000001_create_calendar_authorities_table', $pendingMigrations, true);
        $stripWorkRequests = in_array('2026_12_15_010001_add_work_request_assignment_and_validation_fields', $pendingMigrations, true);
        $stripDms = in_array('2026_12_15_020001_create_institutional_dms_tables', $pendingMigrations, true);
        $stripDelegationSimplification = in_array('2026_12_19_000001_simplify_operational_delegations_and_work_request_closure', $pendingMigrations, true);
        $stripDrras = in_array('2026_12_23_000001_add_drras_transaction_standardization', $pendingMigrations, true);

        $contract = self::contract();
        foreach ($contract as $section => $rows) {
            $filtered = array_values(array_filter(
                $rows,
                static function (array $row) use ($section, $stripCalendar, $stripWorkRequests, $stripDms, $stripDrras): bool {
                    if ($stripCalendar && self::isCalendarAdditiveRow($section, $row)) {
                        return false;
                    }
                    if ($stripWorkRequests && self::isWorkRequestAdditiveRow($section, $row)) {
                        return false;
                    }
                    if ($stripDms && self::isInstitutionalDmsAdditiveRow($section, $row)) {
                        return false;
                    }
                    if ($stripDrras && self::isDrrasAdditiveRow($section, $row)) {
                        return false;
                    }

                    return true;
                },
            ));

            if ($stripDelegationSimplification && $section === 'constraints') {
                foreach ($filtered as &$row) {
                    if (! $stripCalendar && ($row['name'] ?? '') === 'public.calendar_authorities.calendar_authorities_type_scope_chk') {
                        $row['definition'] = self::PREDECESSOR_CALENDAR_SCOPE_CHK_DEF;
                    }
                    if (! $stripDms && ($row['name'] ?? '') === 'public.dms_custodians.dms_custodians_scope_chk') {
                        $row['definition'] = self::PREDECESSOR_DMS_CUSTODIAN_SCOPE_CHK_DEF;
                    }
                }
                unset($row);
                usort($filtered, static fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));
            }

            if ($stripDelegationSimplification && $section === 'dependencies') {
                if (! $stripCalendar) {
                    $filtered[] = [
                        'object' => 'constraint calendar_authorities_type_scope_chk on table public.calendar_authorities',
                        'reference' => 'column authorization_reference of table public.calendar_authorities',
                        'deptype' => 'a',
                    ];
                    $filtered[] = [
                        'object' => 'constraint calendar_authorities_type_scope_chk on table public.calendar_authorities',
                        'reference' => 'column authorization_reference of table public.calendar_authorities',
                        'deptype' => 'n',
                    ];
                }
                if (! $stripDms) {
                    $filtered[] = [
                        'object' => 'constraint dms_custodians_scope_chk on table public.dms_custodians',
                        'reference' => 'column authorization_reference of table public.dms_custodians',
                        'deptype' => 'a',
                    ];
                    $filtered[] = [
                        'object' => 'constraint dms_custodians_scope_chk on table public.dms_custodians',
                        'reference' => 'column authorization_reference of table public.dms_custodians',
                        'deptype' => 'n',
                    ];
                }
                usort($filtered, static fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));
            }

            if ($stripWorkRequests && $section === 'routines') {
                foreach ($filtered as &$row) {
                    if (($row['name'] ?? '') === 'public.ops009_verify_close_audit()') {
                        $row['definition'] = self::PREDECESSOR_OPS009_CLOSE_AUDIT_DEF;
                    }
                }
                unset($row);
                usort($filtered, static fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));
            }

            $contract[$section] = $filtered;
        }

        return $contract;
    }

    private static function isInstitutionalDmsAdditiveRow(string $section, array $row): bool
    {
        if (in_array($section, ['relations', 'effective_relations', 'columns', 'effective_columns', 'constraints', 'triggers'], true)) {
            $name = (string) ($row['name'] ?? '');
            foreach (self::DMS_TABLES as $table) {
                if (str_starts_with($name, 'public.'.$table)) {
                    return true;
                }
            }

            return false;
        }

        if ($section === 'types' || $section === 'effective_types') {
            $name = (string) ($row['name'] ?? '');
            foreach (self::DMS_TABLES as $table) {
                if ($name === 'public.'.$table || $name === 'public._'.$table) {
                    return true;
                }
            }

            return false;
        }

        if ($section === 'routines' || $section === 'effective_routines') {
            $name = (string) ($row['name'] ?? '');
            foreach (self::DMS_TRIGGER_FUNCTIONS as $fn) {
                if ($name === 'public.'.$fn || $name === $fn) {
                    return true;
                }
            }

            return false;
        }

        if ($section === 'internal_triggers') {
            $rel = (string) ($row['constraint_relation'] ?? '');
            foreach (self::DMS_TABLES as $table) {
                if ($rel === 'public.'.$table) {
                    return true;
                }
            }

            return false;
        }

        if ($section === 'dependencies') {
            $object = (string) ($row['object'] ?? '');
            $reference = (string) ($row['reference'] ?? '');
            foreach (self::DMS_TABLES as $table) {
                if (str_contains($object, $table) || str_contains($reference, $table)) {
                    return true;
                }
            }
            foreach (self::DMS_TRIGGER_FUNCTIONS as $fn) {
                $fnBase = str_replace('()', '', $fn);
                if (str_contains($object, $fnBase) || str_contains($reference, $fnBase)) {
                    return true;
                }
            }

            return false;
        }

        return false;
    }

    private static function isCalendarAdditiveRow(string $section, array $row): bool
    {
        if ($section === 'relations' || $section === 'effective_relations') {
            $name = (string) ($row['name'] ?? '');

            return str_starts_with($name, 'public.calendar_authorities')
                || $name === 'public.calendar_events_archived_at_index';
        }

        if ($section === 'columns' || $section === 'effective_columns') {
            $name = (string) ($row['name'] ?? '');
            if (str_starts_with($name, 'public.calendar_authorities') || str_starts_with($name, 'public.calendar_events_archived_at_index.')) {
                return true;
            }
            foreach (self::CALENDAR_ADDED_EVENT_COLUMNS as $column) {
                if ($name === 'public.calendar_events.'.$column) {
                    return true;
                }
            }

            return false;
        }

        if ($section === 'types' || $section === 'effective_types') {
            return in_array((string) ($row['name'] ?? ''), ['public.calendar_authorities', 'public._calendar_authorities'], true);
        }

        if ($section === 'constraints') {
            $name = (string) ($row['name'] ?? '');
            if (str_starts_with($name, 'public.calendar_authorities.')) {
                return true;
            }
            foreach (self::CALENDAR_ADDED_EVENT_CONSTRAINTS as $constraint) {
                if ($name === 'public.calendar_events.'.$constraint) {
                    return true;
                }
            }

            return false;
        }

        if ($section === 'routines' || $section === 'effective_routines') {
            $name = (string) ($row['name'] ?? '');

            return $name === 'public.calendar_authorities_terminal_revocation_guard()'
                || $name === 'calendar_authorities_terminal_revocation_guard()';
        }

        if ($section === 'triggers') {
            return (string) ($row['name'] ?? '') === 'public.calendar_authorities.calendar_authorities_terminal_revocation_trigger';
        }

        if ($section === 'internal_triggers') {
            return (string) ($row['constraint_relation'] ?? '') === 'public.calendar_authorities'
                || in_array((string) ($row['conname'] ?? ''), self::CALENDAR_ADDED_EVENT_CONSTRAINTS, true);
        }

        if ($section === 'dependencies') {
            $object = (string) ($row['object'] ?? '');
            $reference = (string) ($row['reference'] ?? '');
            if (str_contains($object, 'calendar_authorities') || str_contains($reference, 'calendar_authorities')) {
                return true;
            }
            if (str_contains($object, 'calendar_events_archived_at_index') || str_contains($reference, 'calendar_events_archived_at_index')) {
                return true;
            }
            foreach (self::CALENDAR_ADDED_EVENT_CONSTRAINTS as $constraint) {
                if (str_contains($object, $constraint) || str_contains($reference, $constraint)) {
                    return true;
                }
            }
            if (str_contains($object, 'default value for column revision of table public.calendar_events')) {
                return true;
            }
            foreach (self::CALENDAR_ADDED_EVENT_COLUMNS as $column) {
                $marker = 'column '.$column.' of table public.calendar_events';
                if (str_contains($object, $marker) || str_contains($reference, $marker)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isWorkRequestAdditiveRow(string $section, array $row): bool
    {
        if ($section === 'relations' || $section === 'effective_relations') {
            $name = (string) ($row['name'] ?? '');

            return str_starts_with($name, 'public.work_request_validation_delegates')
                || str_starts_with($name, 'public.wr_val_delegates_')
                || $name === 'public.transactions_mode_dept_status_idx';
        }

        if ($section === 'columns' || $section === 'effective_columns') {
            $name = (string) ($row['name'] ?? '');
            if (str_starts_with($name, 'public.work_request_validation_delegates')
                || str_starts_with($name, 'public.wr_val_delegates_')
                || str_starts_with($name, 'public.transactions_mode_dept_status_idx.')) {
                return true;
            }
            foreach (self::WORK_REQUEST_ADDED_COLUMNS as $column) {
                if ($name === 'public.transactions.'.$column) {
                    return true;
                }
            }

            return false;
        }

        if ($section === 'types' || $section === 'effective_types') {
            return in_array((string) ($row['name'] ?? ''), [
                'public.work_request_validation_delegates',
                'public._work_request_validation_delegates',
            ], true);
        }

        if ($section === 'constraints') {
            $name = (string) ($row['name'] ?? '');
            if (str_starts_with($name, 'public.work_request_validation_delegates.')) {
                return true;
            }
            foreach (self::WORK_REQUEST_ADDED_CONSTRAINTS as $constraint) {
                if ($name === 'public.transactions.'.$constraint) {
                    return true;
                }
            }

            return false;
        }

        if ($section === 'routines' || $section === 'effective_routines') {
            $name = (string) ($row['name'] ?? '');

            return $name === 'public.wr_val_delegates_terminal_revocation_guard()'
                || $name === 'wr_val_delegates_terminal_revocation_guard()';
        }

        if ($section === 'triggers') {
            return (string) ($row['name'] ?? '') === 'public.work_request_validation_delegates.wr_val_delegates_terminal_revocation_trigger';
        }

        if ($section === 'internal_triggers') {
            return (string) ($row['constraint_relation'] ?? '') === 'public.work_request_validation_delegates'
                || in_array((string) ($row['conname'] ?? ''), self::WORK_REQUEST_ADDED_CONSTRAINTS, true);
        }

        if ($section === 'dependencies') {
            $object = (string) ($row['object'] ?? '');
            $reference = (string) ($row['reference'] ?? '');
            if (str_contains($object, 'work_request_validation_delegates')
                || str_contains($reference, 'work_request_validation_delegates')
                || str_contains($object, 'wr_val_delegates_')
                || str_contains($reference, 'wr_val_delegates_')
                || str_contains($object, 'transactions_mode_dept_status_idx')
                || str_contains($reference, 'transactions_mode_dept_status_idx')) {
                return true;
            }
            foreach (self::WORK_REQUEST_ADDED_CONSTRAINTS as $constraint) {
                if (str_contains($object, $constraint) || str_contains($reference, $constraint)) {
                    return true;
                }
            }
            foreach (self::WORK_REQUEST_ADDED_COLUMNS as $column) {
                $marker = 'column '.$column.' of table public.transactions';
                if (str_contains($object, $marker) || str_contains($reference, $marker)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isDrrasAdditiveRow(string $section, array $row): bool
    {
        if ($section === 'relations' || $section === 'effective_relations') {
            $name = (string) ($row['name'] ?? '');
            if (str_starts_with($name, 'public.transaction_review_entries')
                || str_starts_with($name, 'public.tx_review_entries_')) {
                return true;
            }
            foreach (self::DRRAS_ADDED_INDEXES as $index) {
                if ($name === 'public.'.$index) {
                    return true;
                }
            }

            return false;
        }

        if ($section === 'columns' || $section === 'effective_columns') {
            $name = (string) ($row['name'] ?? '');
            if (str_starts_with($name, 'public.transaction_review_entries')
                || str_starts_with($name, 'public.tx_review_entries_')) {
                return true;
            }
            foreach (self::DRRAS_ADDED_INDEXES as $index) {
                if (str_starts_with($name, 'public.'.$index.'.')) {
                    return true;
                }
            }
            foreach (self::DRRAS_ADDED_COLUMNS as $column) {
                if ($name === 'public.transactions.'.$column) {
                    return true;
                }
            }

            return false;
        }

        if ($section === 'types' || $section === 'effective_types') {
            return in_array((string) ($row['name'] ?? ''), [
                'public.transaction_review_entries',
                'public._transaction_review_entries',
            ], true);
        }

        if ($section === 'constraints') {
            $name = (string) ($row['name'] ?? '');
            if (str_starts_with($name, 'public.transaction_review_entries.')) {
                return true;
            }
            foreach (self::DRRAS_ADDED_CONSTRAINTS as $constraint) {
                if ($name === 'public.transactions.'.$constraint) {
                    return true;
                }
            }

            return false;
        }

        if ($section === 'routines' || $section === 'effective_routines') {
            $name = (string) ($row['name'] ?? '');

            return $name === 'public.transaction_review_entries_append_only_guard()'
                || $name === 'transaction_review_entries_append_only_guard()';
        }

        if ($section === 'triggers') {
            return (string) ($row['name'] ?? '') === 'public.transaction_review_entries.transaction_review_entries_append_only_trigger';
        }

        if ($section === 'internal_triggers') {
            return (string) ($row['constraint_relation'] ?? '') === 'public.transaction_review_entries'
                || in_array((string) ($row['conname'] ?? ''), self::DRRAS_ADDED_CONSTRAINTS, true);
        }

        if ($section === 'dependencies') {
            $object = (string) ($row['object'] ?? '');
            $reference = (string) ($row['reference'] ?? '');
            if (str_contains($object, 'transaction_review_entries')
                || str_contains($reference, 'transaction_review_entries')
                || str_contains($object, 'tx_review_entries_')
                || str_contains($reference, 'tx_review_entries_')) {
                return true;
            }
            foreach (self::DRRAS_ADDED_INDEXES as $index) {
                if (str_contains($object, $index) || str_contains($reference, $index)) {
                    return true;
                }
            }
            foreach (self::DRRAS_ADDED_CONSTRAINTS as $constraint) {
                if (str_contains($object, $constraint) || str_contains($reference, $constraint)) {
                    return true;
                }
            }
            foreach (self::DRRAS_ADDED_COLUMNS as $column) {
                $marker = 'column '.$column.' of table public.transactions';
                if (str_contains($object, $marker) || str_contains($reference, $marker)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function verify(string $bootstrap, array $additionalRestrictiveDefaults = []): void
    {
        $this->verifyAgainstContract(self::contract(), $bootstrap, $additionalRestrictiveDefaults);
    }

    /** @param array<int, string> $pendingMigrations */
    public function verifyPredecessor(string $bootstrap, array $additionalRestrictiveDefaults = [], array $pendingMigrations = ['2026_12_23_000001_add_drras_transaction_standardization']): void
    {
        $this->verifyAgainstContract(self::predecessorContract($pendingMigrations), $bootstrap, $additionalRestrictiveDefaults);
    }

    private function verifyAgainstContract(array $expected, string $bootstrap, array $additionalRestrictiveDefaults = []): void
    {
        app(SupportedPg16::class)->verify();
        array_push($expected['defaults'], ...$additionalRestrictiveDefaults);
        usort($expected['defaults'], static fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));
        $actual = $this->snapshot($bootstrap);
        foreach ($expected as $section => $value) {
            if (! array_key_exists($section, $actual) || $actual[$section] !== $value) {
                throw new RuntimeException('Persistent security contract drift: '.$section);
            }
        }
        if (array_keys($actual) !== array_keys($expected)) {
            throw new RuntimeException('Persistent security contract inventory drift.');
        }
    }
}
