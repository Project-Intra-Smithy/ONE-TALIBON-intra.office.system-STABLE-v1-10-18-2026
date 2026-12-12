"""Explicit owner-authorized, transactional application-data reset; no schema drop or CASCADE."""
import re

def quote_literal(value):
    if '\x00' in value:
        raise ValueError('NUL in SQL literal')
    return "'" + value.replace("'", "''") + "'"

def reset_sql(database, expected_tables, password_hash):
    if not re.fullmatch(r'[a-zA-Z0-9_]+', database):
        raise ValueError('Invalid exact database identity')
    if not expected_tables or any(not re.fullmatch(r'(public|legacy_custody)\.[a-z_][a-z0-9_]*', t) for t in expected_tables):
        raise ValueError('Invalid explicit table inventory')
    if 'public.migrations' in expected_tables or any(t.startswith('deployment_control.') for t in expected_tables):
        raise ValueError('Installation metadata must never be erased')
    expected=quote_literal('\n'.join(sorted(expected_tables)))
    return f'''BEGIN;
SET LOCAL lock_timeout='10s';
SET LOCAL statement_timeout='90s';
DO $guard$ BEGIN
 IF current_database()<>{quote_literal(database)} THEN RAISE EXCEPTION 'Wrong reset database'; END IF;
 IF (SELECT string_agg(n.nspname||'.'||c.relname,E'\\n' ORDER BY n.nspname,c.relname)
 FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
 WHERE c.relkind='r' AND n.nspname IN ('public','legacy_custody') AND NOT(n.nspname='public' AND c.relname='migrations'))<>{expected}
 THEN RAISE EXCEPTION 'Reset inventory changed'; END IF;
END $guard$;
CREATE TEMP TABLE reset_guard_state ON COMMIT DROP AS
 SELECT n.nspname,c.relname,t.tgname,t.tgenabled,pg_get_triggerdef(t.oid) AS definition
 FROM pg_trigger t JOIN pg_class c ON c.oid=t.tgrelid JOIN pg_namespace n ON n.oid=c.relnamespace
 WHERE NOT t.tgisinternal AND n.nspname IN ('public','legacy_custody');
DO $reset$ DECLARE r record; tables text; BEGIN
 IF (SELECT count(*) FROM reset_guard_state WHERE definition LIKE '%TRUNCATE%')<>2
 OR EXISTS(SELECT 1 FROM reset_guard_state WHERE definition LIKE '%TRUNCATE%' AND (nspname<>'public' OR tgname NOT IN ('planning_ppa_identifiers_no_truncate','planning_reconciliation_no_truncate')))
 THEN RAISE EXCEPTION 'Unclassified truncate guard'; END IF;
 FOR r IN SELECT * FROM reset_guard_state WHERE definition LIKE '%TRUNCATE%' LOOP
  EXECUTE format('ALTER TABLE %I.%I DISABLE TRIGGER %I',r.nspname,r.relname,r.tgname);
 END LOOP;
 SELECT string_agg(format('%I.%I',n.nspname,c.relname),',' ORDER BY n.nspname,c.relname) INTO tables
 FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
 WHERE c.relkind='r' AND n.nspname IN ('public','legacy_custody') AND NOT(n.nspname='public' AND c.relname='migrations');
 EXECUTE 'TRUNCATE TABLE '||tables||' RESTART IDENTITY';
 FOR r IN SELECT * FROM reset_guard_state WHERE definition LIKE '%TRUNCATE%' LOOP
  EXECUTE format('ALTER TABLE %I.%I %s TRIGGER %I',r.nspname,r.relname,
   CASE r.tgenabled WHEN 'O' THEN 'ENABLE' WHEN 'A' THEN 'ENABLE ALWAYS' WHEN 'R' THEN 'ENABLE REPLICA' ELSE 'DISABLE' END,r.tgname);
 END LOOP;
 IF EXISTS(SELECT 1 FROM reset_guard_state old LEFT JOIN pg_namespace n ON n.nspname=old.nspname
 LEFT JOIN pg_class c ON c.relnamespace=n.oid AND c.relname=old.relname
 LEFT JOIN pg_trigger t ON t.tgrelid=c.oid AND t.tgname=old.tgname
 WHERE t.oid IS NULL OR t.tgenabled<>old.tgenabled OR pg_get_triggerdef(t.oid)<>old.definition)
 THEN RAISE EXCEPTION 'Permanent guard restoration failed'; END IF;
END $reset$;
INSERT INTO departments(code,name,short_name,is_active,is_routable,branch,office_type,created_at,updated_at)
 VALUES('ADMIN','System Administration','Administrator',true,true,'executive','office',now(),now());
INSERT INTO users(name,username,password,role,is_active,account_status,created_at,updated_at)
 VALUES('System Administrator','sysadmin',{quote_literal(password_hash)},'system_admin',true,'active',now(),now());
INSERT INTO employees(user_id,department_id,full_name,position_title,employment_status,created_at,updated_at)
 SELECT u.id,d.id,u.name,'System Administrator','active',now(),now() FROM users u CROSS JOIN departments d;
INSERT INTO initial_admin_bootstraps(id,user_id,created_at) SELECT 1,id,now() FROM users;
DO $post$ BEGIN
 IF (SELECT count(*) FROM users)<>1 OR (SELECT count(*) FROM employees)<>1 OR (SELECT count(*) FROM departments)<>1
 OR NOT EXISTS(SELECT 1 FROM users WHERE username='sysadmin' AND is_active AND role='system_admin' AND mfa_secret IS NULL)
 THEN RAISE EXCEPTION 'Fresh administrator invariant failed'; END IF;
END $post$;
COMMIT;
'''

if __name__=='__main__':
    for bad in ['one;DROP DATABASE other','other.database','']:
        try:reset_sql(bad,['public.users'],'hash')
        except ValueError:pass
        else:raise AssertionError('Unsafe database accepted')
    for tables in [[],['public.migrations'],['deployment_control.installations'],['public.users;DROP']]:
        try:reset_sql('target',tables,'hash')
        except ValueError:pass
        else:raise AssertionError('Unsafe scope accepted')
    sql=reset_sql('target',['public.users','public.employees'],"a'b")
    assert 'CASCADE' not in sql and 'DROP TABLE' not in sql and "'a''b'" in sql
    assert sql.index('Permanent guard restoration')<sql.index('INSERT INTO users')<sql.index('COMMIT;')
    print('Reset SQL scope, quoting, metadata exclusion and restoration-order checks PASS')
