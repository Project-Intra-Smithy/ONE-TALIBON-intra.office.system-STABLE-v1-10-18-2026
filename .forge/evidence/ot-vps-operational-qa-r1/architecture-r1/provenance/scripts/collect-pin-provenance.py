"""Fresh read-only evidence collection; no database, live mounts, builds or secrets."""
import base64
import datetime
import hashlib
import json
from pathlib import Path
import subprocess

ROOT=Path('/root/one-talibon-operations-r1')
SHA='51b9b948c8d0df6ab24513bdc80883de673f1199'
IMAGE='sha256:66cc86a9c2590d7a1ae93d93a0e91df5f7963186bedbc1bc3a129c078e7b1c40'
PACKAGE=ROOT/('linux-package-'+SHA)
MANIFEST='a51604a649bc87dabb38279037e225965cc5bd6e828eecc4fc196646f5c196ea'
LAUNCHER='800849047fe4ea4cd5cf26f1308fe7aa42046642dba1ad82d6b081a724e1bef1'
def run(argv,input=None):
    r=subprocess.run(argv,input=input,capture_output=True)
    assert r.returncode==0,(argv,r.stderr.decode(errors='replace')[-1000:])
    return r.stdout
def sha(b):return hashlib.sha256(b).hexdigest()
files={}
for name,path in {
    'package-manifest.json':PACKAGE/'package-manifest.json',
    'verified-install.py':PACKAGE/'verified-install.py',
    'linux-build-receipt.json':ROOT/'linux-build-receipt.json',
    'release-ready.json':ROOT/'release-ready.json',
    'build-image-pins.txt':ROOT/'build-image-pins.txt',
    'runtime-binary-pins.txt':ROOT/'runtime-binary-pins.txt',
    'runtime-os-packages.txt':ROOT/'runtime-os-packages.txt',
    'provision.ini':ROOT/'provision.ini',
    'Dockerfile':PACKAGE/'Dockerfile',
    'runtime.ini':PACKAGE/'runtime.ini',
    'frontend-manifest.json':PACKAGE/'package/public/build/manifest.json',
    'composer-installed.json':PACKAGE/'package/vendor/composer/installed.json',
    'composer.lock':PACKAGE/'package/composer.lock',
    'package-lock.json':PACKAGE/'package/package-lock.json',
}.items():
    blob=path.read_bytes();files[name]={'sha256':sha(blob),'size':len(blob),'base64':base64.b64encode(blob).decode()}
assert files['package-manifest.json']['sha256']==MANIFEST
assert files['verified-install.py']['sha256']==LAUNCHER
manifest=json.loads(base64.b64decode(files['package-manifest.json']['base64']))
assert manifest['source_sha']==SHA and len(manifest['files'])==7989
git=['git','-C',str(ROOT/'source')]
source={'head':run(git+['rev-parse','HEAD']).decode().strip(),'tree':run(git+['rev-parse','HEAD^{tree}']).decode().strip(),
        'tracked_status':run(git+['status','--porcelain','--untracked-files=no']).decode(),
        'lock_sha256':{n:sha((ROOT/'source'/n).read_bytes()) for n in ['composer.json','composer.lock','package.json','package-lock.json']}}
assert source['head']==SHA and not source['tracked_status']
inventory_code=r'''import hashlib,json,pathlib,sys
p=pathlib.Path('/var/www/html'); out={}; symlinks=[];special=[]
for x in sorted(p.rglob('*')):
 k=x.relative_to(p).as_posix()
 if x.is_symlink():symlinks.append(k)
 elif x.is_file():out[k]=hashlib.sha256(x.read_bytes()).hexdigest()
 elif not x.is_dir():special.append(k)
print(json.dumps({'files':out,'symlinks':symlinks,'special_files':special},sort_keys=True,separators=(',',':')))'''
command=['docker','run','--rm','--network','none','--read-only','--user','0','--security-opt','no-new-privileges:true','--entrypoint','/usr/bin/python3',IMAGE,'-I','-S','-c',inventory_code]
inventory_bytes=run(command); inventory=json.loads(inventory_bytes)
expected=manifest['files'];actual=inventory['files']
comparison={'image':IMAGE,'external_manifest_sha256':MANIFEST,'command':command,'exit_status':0,
    'expected_count':len(expected),'actual_count':len(actual),'missing':sorted(set(expected)-set(actual)),
    'extra':sorted(set(actual)-set(expected)),'mismatched':[k for k in expected.keys()&actual.keys() if expected[k]!=actual[k]],
    'symlinks':inventory['symlinks'],'special_files':inventory['special_files'],'complete_image_inventory_sha256':sha(inventory_bytes),
    'live_mounts':False,'secret_inputs':False,'network':'none','fresh_readonly_check':True}
assert not any(comparison[k] for k in ['missing','extra','mismatched','symlinks','special_files']) and len(actual)==7989,comparison
witness_code=r'''import hashlib,json,pathlib,subprocess
paths=['/usr/local/bin/php','/usr/bin/python3.11','/usr/local/lib/libpq.so.5','/usr/local/etc/php/conf.d/one-talibon-runtime.ini','/var/www/html/public/build/manifest.json']
out={'hashes':{p:hashlib.sha256(pathlib.Path(p).read_bytes()).hexdigest() for p in paths},'python_version':subprocess.check_output(['/usr/bin/python3','--version'],text=True).strip(),'php_version':subprocess.check_output(['/usr/local/bin/php','-r','echo PHP_VERSION;'],text=True).strip(),'ldd_php':subprocess.check_output(['ldd','/usr/local/bin/php'],text=True),'os_packages':subprocess.check_output(['dpkg-query','-W'],text=True),'extensions':json.loads(subprocess.check_output(['/usr/local/bin/php','-r','echo json_encode(get_loaded_extensions());'],text=True))}
print(json.dumps(out,sort_keys=True))'''
witness_command=command[:-1]+[witness_code]
witness=json.loads(run(witness_command))
image_metadata={}
for label,image in [('production',IMAGE),('historical_php_build_executor','sha256:c3b1a3ea74f104ee7cb83d287fbf82773898fa0b65ed4946a92dd72ca3b9b062'),('php_base','php@sha256:4920870fe522bc33b79781364545992d5a2c7f2a80ae06ff3ac657c486f2b8fb'),('pg_transport','postgres@sha256:5264710be20f409750ac6dc4e5706dcef929c87e241605463f0f9aefa932a8d9'),('composer_tool','composer@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365'),('node_tool','node@sha256:be979e5523c76fa4d5ca4ebd3099078f220aa47ec39c48ad5b5df9314debd6eb')]:
    info=json.loads(run(['docker','image','inspect',image]))[0]
    image_metadata[label]={k:info.get(k) for k in ['Id','RepoDigests','Created','Architecture','Os','RootFS']}
    image_metadata[label]['user']=info['Config'].get('User')
    image_metadata[label]['history_no_trunc']=run(['docker','history','--no-trunc','--format','{{json .}}',image]).decode()
tools={}
for label,image,entry,args in [
    ('composer','composer@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365','composer',['--version']),
    ('node','node@sha256:be979e5523c76fa4d5ca4ebd3099078f220aa47ec39c48ad5b5df9314debd6eb','node',['--version']),
    ('npm','node@sha256:be979e5523c76fa4d5ca4ebd3099078f220aa47ec39c48ad5b5df9314debd6eb','npm',['--version']),
    ('historical_php','sha256:c3b1a3ea74f104ee7cb83d287fbf82773898fa0b65ed4946a92dd72ca3b9b062','php',['--version'])]:
    tools[label]=run(['docker','run','--rm','--network','none','--read-only','--entrypoint',entry,image,*args]).decode()
# Exact retained inputs cross stdin into isolated tmpfs only; no host/live mounts/env/secrets.
payload={k:files[k]['base64'] for k in ['package-manifest.json','verified-install.py','provision.ini']}
verify_code=r'''import base64,hashlib,json,os,pathlib,subprocess,sys
data=json.loads(sys.stdin.read());root=pathlib.Path('/private');root.chmod(0o700)
for name,blob in data.items():p=root/name;p.write_bytes(base64.b64decode(blob));p.chmod(0o600)
for name in ['target.json','credentials.json']:(root/name).write_text('{}');(root/name).chmod(0o600)
launcher=root/'verified-install.py';blob=launcher.read_bytes();assert hashlib.sha256(blob).hexdigest()=='800849047fe4ea4cd5cf26f1308fe7aa42046642dba1ad82d6b081a724e1bef1'
outer="import hashlib,sys; p=sys.argv[1]; b=open(p,'rb').read(); assert hashlib.sha256(b).hexdigest()==sys.argv[2]; sys.argv=[p]+sys.argv[3:]; exec(compile(b,p,'exec'),{'__name__':'__main__','__file__':p})"
cmd=['/usr/bin/python3','-I','-S','-c',outer,str(launcher),'800849047fe4ea4cd5cf26f1308fe7aa42046642dba1ad82d6b081a724e1bef1','--package','/trusted/package','--manifest',str(root/'package-manifest.json'),'--sha256','a51604a649bc87dabb38279037e225965cc5bd6e828eecc4fc196646f5c196ea','--target',str(root/'target.json'),'--credentials',str(root/'credentials.json'),'--php','/usr/local/bin/php','--php-sha256','2db184c50f10e4c30095f886bd47517dcf4202346c4f5b21929b1611c85e8abb','--ini',str(root/'provision.ini'),'--ini-sha256','b2fa05e186b1eed1ea71918454ddcddecf7d85cf8eb8dd90a691c86f4ccaf16b','--verify-only']
r=subprocess.run(cmd,capture_output=True,text=True,env={});print(json.dumps({'command':cmd,'stdout':r.stdout,'stderr':r.stderr,'exit_status':r.returncode,'launcher_sha256':hashlib.sha256(blob).hexdigest(),'manifest_sha256':hashlib.sha256((root/'package-manifest.json').read_bytes()).hexdigest(),'ini_sha256':hashlib.sha256((root/'provision.ini').read_bytes()).hexdigest(),'target_and_credentials':'empty synthetic JSON; verify-only returns before DB connection or credential use'}));assert r.returncode==0 and r.stdout.strip()=='VERIFIED_PACKAGE'
'''
verify_command=['docker','run','--rm','-i','--network','none','--read-only','--user','0','--security-opt','no-new-privileges:true','--tmpfs','/private:mode=0700','--mount','type=bind,source='+str(PACKAGE)+',target=/trusted,readonly','--entrypoint','/usr/bin/python3',IMAGE,'-I','-S','-c',verify_code]
verification=json.loads(run(verify_command,json.dumps(payload).encode()))
verification['docker_command']=verify_command
verification['fresh_readonly_check']=True
report={'fresh_collected_utc':datetime.datetime.now(datetime.timezone.utc).isoformat(),'retained_files':files,'source_readonly_attestation':source,'image_inventory_base64':base64.b64encode(inventory_bytes).decode(),'comparison':comparison,'binary_witness':witness,'binary_witness_command':witness_command,'image_metadata':image_metadata,'tool_versions_readonly':tools,'launcher_verification':verification}
print(json.dumps(report,separators=(',',':')))
