"""Disposable network-isolated PG16 regression; contains no live database connection."""
import subprocess,time,uuid
from pathlib import Path
from synthetic_reset_sql import reset_sql
name='synthetic-reset-test-'+uuid.uuid4().hex[:10]
image='sha256:5264710be20f409750ac6dc4e5706dcef929c87e241605463f0f9aefa932a8d9'
def sql(text,ok=True):
 r=subprocess.run(['docker','exec','-i',name,'psql','-h','127.0.0.1','-X','-At','-v','ON_ERROR_STOP=1','-U','postgres','-d','postgres'],input=text,capture_output=True,text=True)
 if ok:assert r.returncode==0,r.stderr[-500:]
 else:assert r.returncode!=0,'Negative unexpectedly succeeded'
 return r.stdout.strip()
try:
 subprocess.run(['docker','run','-d','--name',name,'--network','none','--memory','768m','--cpus','1','--tmpfs','/var/lib/postgresql/data','-e','POSTGRES_HOST_AUTH_METHOD=trust',image],check=True,stdout=subprocess.DEVNULL)
 for n in range(45):
  if subprocess.run(['docker','exec',name,'pg_isready','-h','127.0.0.1','-U','postgres'],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL).returncode==0:break
  time.sleep(1)
 sql('''CREATE SCHEMA legacy_custody; CREATE SCHEMA deployment_control;
 CREATE TABLE deployment_control.installations(id int PRIMARY KEY); INSERT INTO deployment_control.installations VALUES(1);
 CREATE TABLE migrations(id int PRIMARY KEY); INSERT INTO migrations VALUES(68);
 CREATE TABLE departments(id bigserial PRIMARY KEY,code text,name text,short_name text,is_active bool,is_routable bool,branch text,office_type text,created_at timestamptz,updated_at timestamptz);
 CREATE TABLE users(id bigserial PRIMARY KEY,name text,username text,password text,role text,is_active bool,account_status text,mfa_secret text,created_at timestamptz,updated_at timestamptz);
 CREATE TABLE employees(id bigserial PRIMARY KEY,user_id bigint REFERENCES users,department_id bigint REFERENCES departments,full_name text,position_title text,employment_status text,created_at timestamptz,updated_at timestamptz);
 CREATE TABLE initial_admin_bootstraps(id int PRIMARY KEY,user_id bigint REFERENCES users,created_at timestamptz);
 CREATE TABLE planning_ppa_identifiers(id int PRIMARY KEY); CREATE TABLE planning_attachment_reconciliations(id int PRIMARY KEY);
 CREATE FUNCTION deny_truncate() RETURNS trigger LANGUAGE plpgsql AS $$BEGIN RAISE EXCEPTION 'immutable'; END$$;
 CREATE TRIGGER planning_ppa_identifiers_no_truncate BEFORE TRUNCATE ON planning_ppa_identifiers FOR EACH STATEMENT EXECUTE FUNCTION deny_truncate();
 CREATE TRIGGER planning_reconciliation_no_truncate BEFORE TRUNCATE ON planning_attachment_reconciliations FOR EACH STATEMENT EXECUTE FUNCTION deny_truncate();
 ALTER TABLE planning_ppa_identifiers ENABLE ALWAYS TRIGGER planning_ppa_identifiers_no_truncate;
 CREATE TABLE legacy_custody.history(id int PRIMARY KEY,actor_id bigint REFERENCES public.users);
 INSERT INTO users(name,username) VALUES('old','old'); INSERT INTO legacy_custody.history VALUES(1,1);
 INSERT INTO planning_ppa_identifiers VALUES(1); INSERT INTO planning_attachment_reconciliations VALUES(1);
 ''')
 tables=sql("SELECT n.nspname||'.'||c.relname FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE c.relkind='r' AND n.nspname IN ('public','legacy_custody') AND c.relname<>'migrations' ORDER BY 1;").splitlines()
 generated=reset_sql('postgres',tables,'synthetic-not-a-login-hash')
 sql(generated.replace('COMMIT;','SELECT 1/0; COMMIT;'),ok=False)
 assert sql('SELECT username FROM users;')=='old'
 assert sql('SELECT count(*) FROM legacy_custody.history;')=='1'
 sql('TRUNCATE planning_ppa_identifiers;',ok=False)
 sql(reset_sql('wrong_database',tables,'x'),ok=False)
 assert sql('SELECT username FROM users;')=='old'
 sql(generated)
 assert sql('SELECT username FROM users;')=='sysadmin'
 assert sql('SELECT count(*) FROM legacy_custody.history;')=='0'
 assert sql('SELECT id FROM migrations;')=='68'
 assert sql('SELECT count(*) FROM deployment_control.installations;')=='1'
 assert sql("SELECT tgenabled FROM pg_trigger WHERE tgname='planning_ppa_identifiers_no_truncate';")=='A'
 sql('TRUNCATE planning_ppa_identifiers;',ok=False)
 sql('TRUNCATE planning_attachment_reconciliations;',ok=False)
 print('PASS: exact same reset SQL; forced-failure rollback, wrong-target refusal, old identity removal, new identity relationships, empty dependent history, registry/ledger preservation and both restored truncate guards. Disposable PG16 only.')
finally:
 subprocess.run(['docker','rm','-f',name],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
