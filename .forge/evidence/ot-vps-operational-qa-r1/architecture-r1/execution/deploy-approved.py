import fcntl
import hashlib
import json
from pathlib import Path
import secrets
import subprocess

ROOT=Path('/root/one-talibon-operations-r1')
INFRA=Path('/opt/devtestportal/infra')
SHA='51b9b948c8d0df6ab24513bdc80883de673f1199'
IMAGE='sha256:66cc86a9c2590d7a1ae93d93a0e91df5f7963186bedbc1bc3a129c078e7b1c40'
MANIFEST='a51604a649bc87dabb38279037e225965cc5bd6e828eecc4fc196646f5c196ea'
LAUNCHER='800849047fe4ea4cd5cf26f1308fe7aa42046642dba1ad82d6b081a724e1bef1'
BUILD=ROOT/('linux-package-'+SHA)
lock=open('/run/lock/one-talibon-operations.lock','w');fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
def run(argv,**kw):return subprocess.check_output(argv,text=True,**kw).strip()
def inspect(name):return json.loads(run(['docker','inspect',name]))[0]
assert hashlib.sha256((BUILD/'package-manifest.json').read_bytes()).hexdigest()==MANIFEST
assert hashlib.sha256((BUILD/'verified-install.py').read_bytes()).hexdigest()==LAUNCHER
assert json.loads(run(['docker','image','inspect',IMAGE]))[0]['Id']==IMAGE
assert not (ROOT/'deployment-installation.json').exists(),'Existing install receipt: inspect before any retry'
app=inspect('devtestportal-app-1');db=inspect('devtestportal-db-1')
ae=dict(x.split('=',1) for x in app['Config']['Env']);de=dict(x.split('=',1) for x in db['Config']['Env'])
assert ae['DB_USERNAME']=='ot_devtest_runtime' and ae['DB_DATABASE']=='one_talibon_iam_20261110235520'
assert ae['APP_ENV']=='staging' and len(ae['APP_KEY'])>32
assert db['Image']=='sha256:5264710be20f409750ac6dc4e5706dcef929c87e241605463f0f9aefa932a8d9'
def sql(query):
    shell='read -r PGPASSWORD; export PGPASSWORD; exec psql -X -At -v ON_ERROR_STOP=1 "host=127.0.0.1 user=one_talibon_app dbname=one_talibon_iam_20261110235520 sslmode=verify-full sslrootcert=/etc/one-talibon/ca.crt"'
    r=subprocess.run(['docker','exec','-i','devtestportal-db-1','sh','-c',shell],input=de['POSTGRES_PASSWORD']+'\n'+query,capture_output=True,text=True)
    assert r.returncode==0,'Read-only operational SQL check refused; raw diagnostics withheld'
    return r.stdout.strip()
ledger=sql('SELECT migration FROM migrations ORDER BY migration;').splitlines()
assert len(ledger)==54
assert sql('SELECT system_identifier FROM pg_control_system();')=='7706624208228905003'
assert sql("SELECT count(*) FROM pg_roles WHERE rolname LIKE 'kirion_g1b_%' OR rolname LIKE 'n03_%';")=='0'
assert sql("SELECT count(*) FROM pg_default_acl;")=='2'
assert sql("SELECT count(*) FROM users u JOIN employees e ON e.user_id=u.id WHERE u.id=1 AND u.role='system_admin' AND u.is_active AND u.account_status='active' AND u.mfa_confirmed_at IS NOT NULL AND e.id=1 AND e.department_id=2;")=='1'
fingerprint="SELECT md5(coalesce(string_agg(to_jsonb(t)::text,'|' ORDER BY id),'')) FROM users t; SELECT md5(coalesce(string_agg(to_jsonb(t)::text,'|' ORDER BY id),'')) FROM employees t; SELECT md5(coalesce(string_agg(to_jsonb(t)::text,'|' ORDER BY id),'')) FROM departments t;"
before=sql(fingerprint)
inputs=ROOT/'deploy-inputs';inputs.mkdir(mode=0o700,exist_ok=False)
roles=['kirion_g1b_migrator','kirion_g1b_app','kirion_g1b_custody','n03_stage','n03_command','n03_reconcile','n03_reader']
credentials={r:secrets.token_hex(32) for r in roles}
target={'database':ae['DB_DATABASE'],'host':'db','port':'5432','system_identifier':'7706624208228905003','bootstrap_role':'one_talibon_app',
        'source_sha':SHA,'tree_sha':'8c1947a05665e14fcaa774ac8b7a391ea0b7c21d','package_sha256':MANIFEST,'app_key_sha256':hashlib.sha256(ae['APP_KEY'].encode()).hexdigest(),
        'expected_migrations':ledger,'legacy_owner_roles':['ot_devtest_owner'],'retired_runtime_roles':['ot_devtest_runtime'],
        'restrictive_routine_default_owners':['one_talibon_app','ot_devtest_owner'],'previous_installation':None}
for name,value in [('target.json',target),('credentials.json',credentials)]:
    (inputs/name).write_text(json.dumps(value));(inputs/name).chmod(0o600)
(inputs/'provision.ini').write_bytes((ROOT/'provision.ini').read_bytes());(inputs/'provision.ini').chmod(0o600)
assert hashlib.sha256((inputs/'provision.ini').read_bytes()).hexdigest()=='b2fa05e186b1eed1ea71918454ddcddecf7d85cf8eb8dd90a691c86f4ccaf16b'
env={'APP_ENV':'staging','APP_DEBUG':'false','APP_KEY':ae['APP_KEY'],'DB_CONNECTION':'pgsql','DB_HOST':'db','DB_PORT':'5432','DB_DATABASE':ae['DB_DATABASE'],
     'DB_USERNAME':'one_talibon_app','DB_PASSWORD':de['POSTGRES_PASSWORD'],'DB_SSLMODE':'verify-full','DB_SSLROOTCERT':'/ca.crt'}
envfile=inputs/'bootstrap.env';envfile.write_text(''.join(k+'='+v+'\n' for k,v in env.items()));envfile.chmod(0o600)
outer="import hashlib,sys; p=sys.argv[1]; b=open(p,'rb').read(); assert hashlib.sha256(b).hexdigest()==sys.argv[2]; sys.argv=[p]+sys.argv[3:]; exec(compile(b,p,'exec'),{'__name__':'__main__','__file__':p})"
command=['docker','run','--rm','--network','one-talibon_database','--read-only','--user','0','--env-file',str(envfile),
         '--mount','type=bind,source='+str(BUILD)+',target=/trusted,readonly','--mount','type=bind,source='+str(inputs)+',target=/operator',
         '--mount','type=bind,source=/opt/devtestportal/infra/postgres-ca.crt,target=/ca.crt,readonly','--entrypoint','/usr/bin/python3',IMAGE,
         '-I','-S','-c',outer,'/trusted/verified-install.py',LAUNCHER,'--package','/trusted/package','--manifest','/trusted/package-manifest.json','--sha256',MANIFEST,
         '--target','/operator/target.json','--credentials','/operator/credentials.json','--php','/usr/local/bin/php',
         '--php-sha256','2db184c50f10e4c30095f886bd47517dcf4202346c4f5b21929b1611c85e8abb','--ini','/operator/provision.ini',
         '--ini-sha256','b2fa05e186b1eed1ea71918454ddcddecf7d85cf8eb8dd90a691c86f4ccaf16b']
normal=(INFRA/'Caddyfile').read_text()
assert 'Private QA maintenance' not in normal
(ROOT/'maintenance-normal-Caddyfile').write_text(normal)
maintenance=normal.replace('    reverse_proxy app:80 {','    respond "Private QA maintenance" 503\n    reverse_proxy app:80 {')
subprocess.run(['systemctl','stop','one-talibon-health.timer'],check=True)
(INFRA/'Caddyfile').write_text(maintenance)
subprocess.run(['docker','exec','devtestportal-caddy-1','caddy','reload','--config','/etc/caddy/Caddyfile','--adapter','caddyfile'],check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
assert run(['curl','-sS','-o','/dev/null','-w','%{http_code}','--resolve','devtestportal.talibonbohol.com:443:127.0.0.1','https://devtestportal.talibonbohol.com/login'])=='503'
subprocess.run(['docker','stop','--time','30','devtestportal-app-1'],check=True,stdout=subprocess.DEVNULL)
assert sql("SELECT count(*) FROM pg_stat_activity WHERE datname=current_database() AND pid<>pg_backend_pid() AND backend_type='client backend';")=='0'
def install():
    r=subprocess.run(command,capture_output=True,text=True)
    (ROOT/'deployment-installer-output.txt').write_text(r.stdout+r.stderr)
    assert r.returncode==0,'Authenticated installer refused/rolled back. Maintenance retained; inspect sanitized output.'
    receipt=json.loads(next(line for line in reversed(r.stdout.splitlines()) if line.startswith('{"status"')))
    assert receipt['status']=='INSTALLED' and receipt['migration_count']==68 and receipt['existing_identity_preserved'] and receipt['app_key_preserved']
    return receipt
initial=install()
(ROOT/'deployment-installation.json').write_text(json.dumps(initial,indent=2));(ROOT/'deployment-installation.json').chmod(0o600)
assert sql(fingerprint)==before
target['expected_migrations']=sql('SELECT migration FROM migrations ORDER BY migration;').splitlines()
target['previous_installation']=initial['installation']
(inputs/'target.json').write_text(json.dumps(target))
registered=install()
assert initial['installation']==registered['installation']
assert sql(fingerprint)==before
report={'status':'DATABASE_INSTALLED_MAINTENANCE_HELD','source_sha':SHA,'tree_sha':target['tree_sha'],'package_sha256':MANIFEST,'runtime_image':IMAGE,
        'migration_count':68,'authenticated_installer_initial_and_registered_rerun':'PASS','complete_security_contract_and_retired_role_postconditions':'PASS',
        'all_existing_users_passwords_mfa_employee_office_rows_preserved':True,'app_key_preserved':True,'registry_receipt_retained_privately':True,
        'traffic_maintenance_http':503,'old_application_stopped':True,'next':'Configure least-privilege accepted runtime and broker before traffic'}
(ROOT/'deployment-database-receipt.json').write_text(json.dumps(report,indent=2)+'\n')
print(json.dumps(report))
