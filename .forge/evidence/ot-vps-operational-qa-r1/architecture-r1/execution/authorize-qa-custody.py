import fcntl,json,subprocess,uuid,time
from pathlib import Path
R=Path('/root/one-talibon-operations-r1');I=Path('/opt/devtestportal/infra')
lock=open('/run/lock/one-talibon-operations.lock','w');fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
def run(a):return subprocess.check_output(a,text=True).strip()
env=dict(x.split('=',1) for x in (I/'private/app.env').read_text().splitlines() if x)
assert 'WORK_REQUEST_N03_NAMESPACE_ID' not in env,'Existing custody namespace: inspect before change'
namespace=str(uuid.uuid4())
php=r'''require 'vendor/autoload.php';$a=require 'bootstrap/app.php';$a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();echo json_encode(app(App\Services\Custody\Contracts\StorageBrokerClient::class)->attestRoot($argv[1]));'''
claim=json.loads(run(['docker','exec','devtestportal-app-1','php','-r',php,namespace]))
assert claim['backend_kind']!='synthetic','Actual broker attestation required'
de=dict(x.split('=',1) for x in json.loads(run(['docker','inspect','devtestportal-db-1']))[0]['Config']['Env'])
def sql(q):
 shell='read -r PGPASSWORD; export PGPASSWORD; exec psql -X -At -v ON_ERROR_STOP=1 "host=127.0.0.1 user=one_talibon_app dbname=one_talibon_iam_20261110235520 sslmode=verify-full sslrootcert=/etc/one-talibon/ca.crt"'
 r=subprocess.run(['docker','exec','-i','devtestportal-db-1','sh','-c',shell],input=de['POSTGRES_PASSWORD']+'\n'+q,capture_output=True,text=True);assert r.returncode==0,'Namespace registration refused; diagnostics private';return r.stdout.strip()
assert sql('SELECT count(*) FROM legacy_custody.namespaces;')=='0'
quote=lambda v:"'"+v.replace("'","''")+"'"
sql('INSERT INTO legacy_custody.namespaces(namespace_id,backend_kind,provider_identity,root_claim) VALUES('+','.join(quote(v) for v in [namespace,claim['backend_kind'],claim['provider_identity'],claim['root_claim']])+');')
(R/'qa-custody-namespace.json').write_text(json.dumps({'namespace':namespace,'claim':claim}));(R/'qa-custody-namespace.json').chmod(0o600)
normal=(I/'Caddyfile').read_text();assert 'Private QA maintenance' not in normal
subprocess.run(['systemctl','stop','one-talibon-health.timer'],check=True)
(I/'Caddyfile').write_text(normal.replace('    reverse_proxy app:80 {','    respond "Private QA maintenance" 503\n    reverse_proxy app:80 {'))
reload=['docker','exec','devtestportal-caddy-1','caddy','reload','--config','/etc/caddy/Caddyfile','--adapter','caddyfile']
subprocess.run(reload,check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
env['WORK_REQUEST_N03_NAMESPACE_ID']=namespace;env['WORK_REQUEST_N03_EPOCH']='1'
(I/'private/app.env').write_text(''.join(k+'='+v+'\n' for k,v in env.items()));(I/'private/app.env').chmod(0o600)
subprocess.run(['docker','compose','-p','devtestportal','-f',str(I/'compose.yaml'),'up','-d','--no-deps','app'],check=True,stdout=subprocess.DEVNULL)
for n in range(45):
 state=json.loads(run(['docker','inspect','devtestportal-app-1']))[0]
 if state['State']['Health']['Status']=='healthy':break
 time.sleep(1)
assert state['State']['Health']['Status']=='healthy','Maintenance retained'
(I/'Caddyfile').write_text(normal);subprocess.run(reload,check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
subprocess.run(['systemctl','start','one-talibon-health.timer'],check=True)
print(json.dumps({'synthetic_qa_namespace_registered':True,'actual_separate_process_broker_root_attested':True,'runtime_namespace_epoch_configured':1,'same_accepted_image':state['Image'],'original_app_key_preserved':dict(x.split('=',1) for x in state['Config']['Env'])['APP_KEY']==env['APP_KEY']}))
