import json
from pathlib import Path
import subprocess
import time
ROOT=Path('/root/one-talibon-operations-r1');INFRA=Path('/opt/devtestportal/infra')
IMAGE='sha256:66cc86a9c2590d7a1ae93d93a0e91df5f7963186bedbc1bc3a129c078e7b1c40'
def run(args):return subprocess.check_output(args,text=True).strip()
def inspect(name):return json.loads(run(['docker','inspect',name]))[0]
env=dict(x.split('=',1) for x in (INFRA/'private/app.env').read_text().splitlines() if x);key=env['APP_KEY']
apache='''ServerName localhost
<Directory /var/www/html/public>
    AllowOverride None
    Require all granted
    Options -Indexes -MultiViews
    FallbackResource /index.php
</Directory>
'''
(INFRA/'apache.conf').write_text(apache);(INFRA/'apache.conf').chmod(0o644)
compose=json.loads((INFRA/'compose.yaml').read_text());service=compose['services']['app']
assert service['image']==IMAGE
service['volumes']=[v for v in service['volumes'] if v['target']!='/etc/apache2/conf-enabled/one-talibon.conf']
service['volumes'].append({'type':'bind','source':str(INFRA/'apache.conf'),'target':'/etc/apache2/conf-enabled/one-talibon.conf','read_only':True})
(INFRA/'compose.yaml').write_text(json.dumps(compose,indent=2)+'\n')
cmd=['docker','compose','-p','devtestportal','-f',str(INFRA/'compose.yaml')]
subprocess.run([*cmd,'config','--quiet'],check=True);subprocess.run([*cmd,'up','-d','--no-deps','app'],check=True)
for retry in range(45):
    state=inspect('devtestportal-app-1')
    if state['State'].get('Health',{}).get('Status')=='healthy':break
    time.sleep(1)
assert state['State']['Health']['Status']=='healthy','Accepted runtime unhealthy; maintenance retained'
subprocess.run(['docker','exec','devtestportal-app-1','apache2ctl','-t'],check=True)
assert state['Image']==IMAGE and state['Config']['User']=='33:33' and state['HostConfig']['ReadonlyRootfs']
assert dict(x.split('=',1) for x in state['Config']['Env'])['APP_KEY']==key
php=r'''try {require 'vendor/autoload.php';$a=require 'bootstrap/app.php';$a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();$out=[];foreach(['pgsql','n03_stage','n03_command','n03_reconcile','n03_reader'] as $name){$c=Illuminate\Support\Facades\DB::connection($name);$out[$name]=(array)$c->selectOne('SELECT current_user AS role,ssl FROM pg_stat_ssl WHERE pid=pg_backend_pid()');}$u=App\Models\User::findOrFail(1);$out['admin']=['active'=>$u->is_active&&$u->role==='system_admin','mfa_confirmed'=>$u->mfa_confirmed_at!==null,'links_preserved'=>$u->employee?->id===1&&$u->employee?->department_id===2];$out['uid']=posix_geteuid();$out['debug']=config('app.debug');$out['secure_cookie']=config('session.secure');$out['mail']=config('mail.default');$out['queue']=config('queue.default');$out['manifest_sha256']=hash_file('sha256',public_path('build/manifest.json'));echo json_encode($out);}catch(Throwable $e){fwrite(STDERR,'Runtime check refused ['.get_class($e).']');exit(1);}'''
checks=json.loads(run(['docker','exec','devtestportal-app-1','php','-r',php]))
for name,role in [('pgsql','kirion_g1b_app'),('n03_stage','n03_stage'),('n03_command','n03_command'),('n03_reconcile','n03_reconcile'),('n03_reader','n03_reader')]:assert checks[name]=={'role':role,'ssl':True}
assert all(checks['admin'].values()) and checks['uid']==33 and checks['debug'] is False and checks['secure_cookie'] is True
assert checks['manifest_sha256']=='d5ea58086953f6e9dee07cafc65fc7dddb1cdd5e7ca48c52278a260394217c0e'
normal=(ROOT/'maintenance-normal-Caddyfile').read_text();(INFRA/'Caddyfile').write_text(normal)
subprocess.run(['docker','exec','devtestportal-caddy-1','caddy','reload','--config','/etc/caddy/Caddyfile','--adapter','caddyfile'],check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
assert run(['curl','-sS','-o','/dev/null','-w','%{http_code}','--resolve','devtestportal.talibonbohol.com:443:127.0.0.1','https://devtestportal.talibonbohol.com/login'])=='200'
subprocess.run(['systemctl','start','one-talibon-health.timer'],check=True);subprocess.run(['systemctl','start','one-talibon-health.service'],check=True)
report={'status':'ACCEPTED_RUNTIME_DEPLOYED','source_sha':'51b9b948c8d0df6ab24513bdc80883de673f1199','tree_sha':'8c1947a05665e14fcaa774ac8b7a391ea0b7c21d','image':IMAGE,'package_sha256':'a51604a649bc87dabb38279037e225965cc5bd6e828eecc4fc196646f5c196ea','runtime_checks':checks,'https_login':200,'health_timer_active':True,'apache_fallback_resource_configured_outside_frozen_source':True,'legacy_release_symlink_is_historical_only':True,'infrastructure_compose_is_active_release_authority':True}
(ROOT/'deployment-runtime-receipt.json').write_text(json.dumps(report,indent=2)+'\n');print(json.dumps(report))
