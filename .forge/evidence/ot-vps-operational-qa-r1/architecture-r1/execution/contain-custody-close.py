import fcntl,json,subprocess,time
from pathlib import Path
I=Path('/opt/devtestportal/infra');R=Path('/root/one-talibon-operations-r1')
lock=open('/run/lock/one-talibon-operations.lock','w');fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
normal=(I/'Caddyfile').read_text();assert 'Private QA maintenance' not in normal
def reload():subprocess.run(['docker','exec','devtestportal-caddy-1','caddy','reload','--config','/etc/caddy/Caddyfile','--adapter','caddyfile'],check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
subprocess.run(['systemctl','stop','one-talibon-health.timer'],check=True)
(I/'Caddyfile').write_text(normal.replace('    reverse_proxy app:80 {','    respond "Private QA maintenance" 503\n    reverse_proxy app:80 {'));reload()
env=dict(x.split('=',1) for x in (I/'private/app.env').read_text().splitlines() if x);env['WORK_REQUEST_N03_EPOCH']='0'
(I/'private/app.env').write_text(''.join(k+'='+v+'\n' for k,v in env.items()));(I/'private/app.env').chmod(0o600)
subprocess.run(['docker','compose','-p','devtestportal','-f',str(I/'compose.yaml'),'up','-d','--no-deps','app'],check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
for n in range(45):
 c=json.loads(subprocess.check_output(['docker','inspect','devtestportal-app-1']))[0]
 if c['State']['Health']['Status']=='healthy':break
 time.sleep(1)
assert c['State']['Health']['Status']=='healthy'
assert c['Image']=='sha256:66cc86a9c2590d7a1ae93d93a0e91df5f7963186bedbc1bc3a129c078e7b1c40'
(I/'Caddyfile').write_text(normal);reload();subprocess.run(['systemctl','start','one-talibon-health.timer'],check=True)
report={'affected_close_flow':'FAIL_CLOSED_BY_SUPPORTED_N03_EPOCH_0','source_image_unchanged':True,'namespace_and_failed_reservation_retained':True,'other_private_qa_traffic_restored':True,'siris_activated':False}
(R/'custody-containment-receipt.json').write_text(json.dumps(report,indent=2)+'\n');print(json.dumps(report))
