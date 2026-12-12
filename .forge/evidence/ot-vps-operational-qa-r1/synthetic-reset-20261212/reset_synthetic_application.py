"""Bounded owner-directed maintenance reset. Defaults to read-only planning."""
import fcntl,hashlib,json,os,secrets,shutil,subprocess,sys,time,uuid
from pathlib import Path
from synthetic_reset_sql import reset_sql,quote_literal

ROOT=Path('/root/one-talibon-operations-r1');INFRA=Path('/opt/devtestportal/infra')
EXPECTED_IMAGE='sha256:15b4edf592a47e861b58d165c6f0392aa6b5af8b9a03594afd2192662fc06f44'
DATABASE='one_talibon_iam_20261110235520'
def run(args,**kwargs):return subprocess.check_output(args,text=True,**kwargs).strip()
def inspect(name):return json.loads(run(['docker','inspect',name]))[0]
app=inspect('devtestportal-app-1');db=inspect('devtestportal-db-1')
assert app['Image']==EXPECTED_IMAGE,'Running release changed'
env=dict(x.split('=',1) for x in app['Config']['Env']);denv=dict(x.split('=',1) for x in db['Config']['Env'])
assert env['DB_DATABASE']==DATABASE and env['APP_ENV']=='staging' and env['APP_DEBUG']=='false'
assert env['LEGACY_CUSTODY_BROKER_ROOT']=='/srv/one-talibon-custody/broker'
assert env['LEGACY_CUSTODY_WATERMARK_STORE']=='/srv/one-talibon-custody/authority/watermark.ndjson'
assert env['LEGACY_CUSTODY_AUTHORITY_FENCE_PATH']=='/srv/one-talibon-custody/authority/fence.json'
def sql(query):
 shell='read -r PGPASSWORD; export PGPASSWORD; exec psql -X -At -v ON_ERROR_STOP=1 "host=127.0.0.1 user=one_talibon_app dbname='+DATABASE+' sslmode=verify-full sslrootcert=/etc/one-talibon/ca.crt"'
 r=subprocess.run(['docker','exec','-i','devtestportal-db-1','sh','-c',shell],input=denv['POSTGRES_PASSWORD']+'\n'+query,capture_output=True,text=True)
 if r.returncode:raise RuntimeError('Scoped database operation failed; private diagnostics retained in memory only: '+r.stderr.split('ERROR:',1)[-1].splitlines()[0][:200])
 return r.stdout.strip()
def php(code,values=None):
 pre="require 'vendor/autoload.php';$a=require 'bootstrap/app.php';$a->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();"
 r=subprocess.run(['docker','exec','-i','devtestportal-app-1','php','-r',pre+code],input=json.dumps(values or {}),capture_output=True,text=True)
 if r.returncode:raise RuntimeError('Private application maintenance step failed; raw diagnostics withheld')
 return json.loads(r.stdout)
tables=sql("SELECT n.nspname||'.'||c.relname FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE c.relkind='r' AND n.nspname IN ('public','legacy_custody') AND NOT(n.nspname='public' AND c.relname='migrations') ORDER BY 1;").splitlines()
assert len(tables)>70 and {'public.users','public.employees','public.departments','legacy_custody.namespaces'}<=set(tables)
assert sql('SELECT count(*) FROM migrations;')=='68' and sql('SELECT count(*) FROM deployment_control.installations;')=='1'
assert sql("SELECT count(*) FROM users WHERE id=1 AND username='kirjane_system_admin' AND role='system_admin';")=='1'
assert sql("SELECT count(*) FROM pg_stat_activity WHERE datname=current_database() AND backend_type='client backend' AND state='active' AND pid<>pg_backend_pid();")=='0'
registry=sql('SELECT md5(string_agg(to_jsonb(i)::text,\'\')) FROM deployment_control.installations i;')
ledger=sql('SELECT md5(string_agg(migration,\'|\' ORDER BY migration)) FROM migrations;')
fingerprint_query="""SELECT md5(string_agg(x,'|' ORDER BY x)) FROM (
 SELECT 'trigger:'||n.nspname||'.'||c.relname||':'||t.tgname||':'||t.tgenabled::text||':'||pg_get_triggerdef(t.oid) AS x FROM pg_trigger t JOIN pg_class c ON c.oid=t.tgrelid JOIN pg_namespace n ON n.oid=c.relnamespace WHERE NOT t.tgisinternal AND n.nspname IN ('public','legacy_custody','deployment_control')
 UNION ALL SELECT 'constraint:'||conrelid::text||':'||conname||':'||pg_get_constraintdef(oid) FROM pg_constraint WHERE connamespace IN (SELECT oid FROM pg_namespace WHERE nspname IN ('public','legacy_custody','deployment_control'))
 UNION ALL SELECT 'routine:'||p.oid::text||':'||pg_get_functiondef(p.oid) FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace WHERE n.nspname IN ('public','legacy_custody','deployment_control') AND p.prokind IN ('f','p')
 UNION ALL SELECT 'acl:'||n.nspname||'.'||c.relname||':'||c.relowner::text||':'||coalesce(c.relacl::text,'') FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname IN ('public','legacy_custody','deployment_control')
 ) s;"""
fingerprint=sql(fingerprint_query)
storage=next(m for m in app['Mounts'] if m['Destination']=='/var/www/html/storage')
assert storage.get('Name')=='devtestportal_iam_storage' and storage['Type']=='volume'
storage_root=Path(storage['Source']).resolve();assert str(storage_root).startswith('/var/lib/docker/volumes/') and storage_root.name=='_data'
custody_root=Path('/var/lib/one-talibon/custody');assert custody_root.resolve()==custody_root and not custody_root.is_symlink()
cleanup=[storage_root/'app',storage_root/'framework/sessions',storage_root/'framework/views',storage_root/'framework/cache/data',storage_root/'logs',custody_root]
for p in cleanup:
 assert p.resolve()==p and not p.is_symlink() and p not in [Path('/'),storage_root]
 for child in p.rglob('*') if p.exists() else []:
  assert not child.is_symlink(),'Symlink requires explicit separate classification before reset'
  assert child.resolve().is_relative_to(p)
normal=(INFRA/'Caddyfile').read_text();assert '    reverse_proxy app:80 {' in normal and 'Private QA maintenance' not in normal
receipt={'status':'READ_ONLY_RESET_PLAN','image':EXPECTED_IMAGE,'database_exact_match':True,'application_tables_to_reset':len(tables),'permanent_registry_and_68_ledger_retained':True,'old_administrator_will_be_replaced':True,'linked_storage_roots_classified':True,'unrelated_databases_and_services_out_of_scope':True}
if '--execute' not in sys.argv:
 print(json.dumps(receipt));raise SystemExit(0)
assert sys.argv[1:]==['--execute'],'Unknown reset flags'
lock=open('/run/lock/one-talibon-operations.lock','w');fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
receipt_path=ROOT/'synthetic-reset-execution.json'
assert not receipt_path.exists(),'A reset execution already exists; inspect it, never repeat blindly'
password=secrets.token_urlsafe(27)+'!7aA';namespace=str(uuid.uuid4())
credential={'url':'https://devtestportal.talibonbohol.com/login','username':'sysadmin','password':password,'mfa':'New account; enroll your authenticator on first sign-in.'}
private=ROOT/'fresh-admin-access-20261212.json';private.write_text(json.dumps(credential));private.chmod(0o600)
password_hash=php("$v=json_decode(stream_get_contents(STDIN),true);echo json_encode(['hash'=>Illuminate\\Support\\Facades\\Hash::make($v['password'])]);",{'password':password})['hash']
assert password_hash.startswith(('$2y$','$argon2'))
def phase(name):
 receipt['status']=name;receipt_path.write_text(json.dumps(receipt,indent=2)+'\n');receipt_path.chmod(0o600)
def reload_proxy():subprocess.run(['docker','exec','devtestportal-caddy-1','caddy','reload','--config','/etc/caddy/Caddyfile','--adapter','caddyfile'],check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
phase('MAINTENANCE_STARTING')
subprocess.run(['systemctl','stop','one-talibon-health.timer'],check=True)
(INFRA/'Caddyfile').write_text(normal.replace('    reverse_proxy app:80 {','    respond "Private QA maintenance" 503\n    reverse_proxy app:80 {'));reload_proxy()
assert run(['curl','-sS','-o','/dev/null','-w','%{http_code}','--resolve','devtestportal.talibonbohol.com:443:127.0.0.1','https://devtestportal.talibonbohol.com/login'])=='503'
subprocess.run(['docker','stop','--time','30','devtestportal-app-1'],check=True,stdout=subprocess.DEVNULL)
assert sql("SELECT count(*) FROM pg_stat_activity WHERE datname=current_database() AND backend_type='client backend' AND pid<>pg_backend_pid();")=='0'
phase('WRITERS_STOPPED_RESET_COMMITTING')
sql(reset_sql(DATABASE,tables,password_hash))
assert sql(fingerprint_query)==fingerprint,'Permanent database security/constraint definitions changed'
assert sql('SELECT md5(string_agg(to_jsonb(i)::text,\'\')) FROM deployment_control.installations i;')==registry
assert sql('SELECT md5(string_agg(migration,\'|\' ORDER BY migration)) FROM migrations;')==ledger
phase('DATABASE_RESET_COMMITTED_OLD_ACCOUNTS_REMOVED')
for p in cleanup:
 p.mkdir(parents=True,exist_ok=True)
 for child in list(p.iterdir()):
  assert not child.is_symlink() and child.resolve().is_relative_to(p)
  if child.is_dir():shutil.rmtree(child)
  else:child.unlink()
 os.chown(p,33,33);p.chmod(0o750)
for p in [storage_root/'app/private',storage_root/'app/core-documents',storage_root/'app/plan-custody-quarantine',storage_root/'app/public',custody_root/'broker',custody_root/'authority']:
 p.mkdir(parents=True,exist_ok=True);os.chown(p,33,33);p.chmod(0o750)
envpath=INFRA/'private/app.env';persisted=dict(x.split('=',1) for x in envpath.read_text().splitlines() if x)
assert persisted['APP_KEY']==env['APP_KEY']
persisted['WORK_REQUEST_N03_NAMESPACE_ID']=namespace;persisted['WORK_REQUEST_N03_EPOCH']='1'
envpath.write_text(''.join(k+'='+v+'\n' for k,v in persisted.items()));envpath.chmod(0o600)
phase('PRIVATE_STORAGE_RESET_STARTING_SAME_IMAGE')
subprocess.run(['docker','compose','-p','devtestportal','-f',str(INFRA/'compose.yaml'),'up','-d','--no-deps','app'],check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
for n in range(45):
 app=inspect('devtestportal-app-1')
 if app['State']['Health']['Status']=='healthy':break
 time.sleep(1)
assert app['Image']==EXPECTED_IMAGE and app['State']['Health']['Status']=='healthy'
claim=php("$v=json_decode(stream_get_contents(STDIN),true);echo json_encode(app(App\\Services\\Custody\\Contracts\\StorageBrokerClient::class)->attestRoot($v['namespace']));",{'namespace':namespace})
assert claim['backend_kind']!='synthetic'
sql('INSERT INTO legacy_custody.namespaces(namespace_id,backend_kind,provider_identity,root_claim) VALUES('+','.join(quote_literal(v) for v in [namespace,claim['backend_kind'],claim['provider_identity'],claim['root_claim']])+');')
genesis=php(r'''$v=json_decode(stream_get_contents(STDIN),true);$ns=$v['namespace'];$anchor=hash('sha256','owner-authorized-empty-reset:'.$ns);$w=app(App\Services\Custody\ExternalWatermarkAuthority::class);$seq=$w->beginPendingCheckpoint($ns,1,'EPOCH_ADVANCE',$anchor);Illuminate\Support\Facades\DB::connection('n03_command')->transaction(fn($c)=>$c->table('legacy_custody.watermark_checkpoints')->insert(['checkpoint_seq'=>$seq,'namespace_id'=>$ns,'epoch'=>1,'event_kind'=>'EPOCH_ADVANCE','state_anchor_digest'=>$anchor,'actor_user_id'=>null]));$w->sealCheckpoint($seq,$ns,1,'EPOCH_ADVANCE',$anchor);$w->verifyAgainstDatabase($ns,1,$seq,$anchor);echo json_encode(['fresh_genesis_verified'=>true]);''',{'namespace':namespace})
assert genesis['fresh_genesis_verified']
checks=php(r'''$v=json_decode(stream_get_contents(STDIN),true);$u=App\Models\User::sole();echo json_encode(['user_count'=>App\Models\User::count(),'username'=>$u->username,'password_matches'=>Illuminate\Support\Facades\Hash::check($v['password'],$u->password),'new_mfa_required'=>$u->mfa_confirmed_at===null&&$u->mfa_secret===null,'employee_count'=>App\Models\Employee::count(),'office_count'=>App\Models\Department::count()]);''',{'password':password})
assert checks=={'user_count':1,'username':'sysadmin','password_matches':True,'new_mfa_required':True,'employee_count':1,'office_count':1}
for table in tables:
 if table not in ['public.users','public.employees','public.departments','public.initial_admin_bootstraps','legacy_custody.namespaces','legacy_custody.watermark_checkpoints']:
  assert sql('SELECT count(*) FROM '+'.'.join('"'+p+'"' for p in table.split('.'))+';')=='0','Unexpected remaining data in '+table
assert sql(fingerprint_query)==fingerprint
(INFRA/'Caddyfile').write_text(normal);reload_proxy()
assert run(['curl','-sS','-o','/dev/null','-w','%{http_code}','--resolve','devtestportal.talibonbohol.com:443:127.0.0.1','https://devtestportal.talibonbohol.com/login'])=='200'
subprocess.run(['systemctl','start','one-talibon-health.timer'],check=True);subprocess.run(['systemctl','start','one-talibon-health.service'],check=True)
receipt.update({'old_records_and_accounts_removed':True,'fresh_administrator':checks,'empty_operational_tables_verified':True,'permanent_security_contract_unchanged':True,'fresh_custody_genesis_verified':True,'app_key_and_image_preserved':True,'https_login':200,'private_credentials_retained':True})
phase('RESET_COMPLETE_PENDING_EXTERNAL_LOGIN_VERIFICATION')
print(json.dumps(receipt))
