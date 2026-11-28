"""Fresh read-only PR84-PIN-01 evidence collection; no database, live mounts, builds, or secrets."""
import base64
import datetime
import hashlib
import json
from pathlib import Path
import subprocess

ROOT = Path('/root/one-talibon-operations-r1')
PR83_SHA = '51b9b948c8d0df6ab24513bdc80883de673f1199'
PR83_MANIFEST = 'a51604a649bc87dabb38279037e225965cc5bd6e828eecc4fc196646f5c196ea'
SHA = '06a0ff154a163a8a8b9c91bc3d52171df92595d2'
TREE = '737203688062c1cee79630180102432bd3542a81'
IMAGE = 'sha256:8fe2f62f91652dac62b6f3272365db3829340698e8b0d449b0d378cb6e81b14e'
PACKAGE = ROOT / ('linux-package-' + SHA)
PR83_PACKAGE = ROOT / ('linux-package-' + PR83_SHA)
MANIFEST = '0d89e4ae421c4a9d38ba36e01f04c5113cf47e9bf4ba2f9281a1a17d871749fd'
LAUNCHER = '800849047fe4ea4cd5cf26f1308fe7aa42046642dba1ad82d6b081a724e1bef1'

def run(argv, input=None):
    r = subprocess.run(argv, input=input, capture_output=True)
    assert r.returncode == 0, (argv, r.stderr.decode(errors='replace')[-1000:])
    return r.stdout

def sha(b):
    return hashlib.sha256(b).hexdigest()

files = {}
for name, path in {
    'package-manifest.json': PACKAGE / 'package-manifest.json',
    'verified-install.py': PACKAGE / 'verified-install.py',
    'linux-build-receipt.json': ROOT / ('linux-build-receipt-' + SHA + '.json'),
    'build-image-pins.txt': ROOT / 'build-image-pins.txt',
    'runtime-image-pin.txt': ROOT / ('runtime-image-pin-' + SHA + '.txt'),
    'runtime-binary-pins.txt': ROOT / ('runtime-binary-pins-' + SHA + '.txt'),
    'runtime-os-packages.txt': ROOT / ('runtime-os-packages-' + SHA + '.txt'),
    'provision.ini': ROOT / 'provision.ini',
    'Dockerfile': PACKAGE / 'Dockerfile',
    'runtime.ini': PACKAGE / 'runtime.ini',
    'frontend-manifest.json': PACKAGE / 'package/public/build/manifest.json',
    'composer-installed.json': PACKAGE / 'package/vendor/composer/installed.json',
    'composer.lock': PACKAGE / 'package/composer.lock',
    'package-lock.json': PACKAGE / 'package/package-lock.json',
    'deployment-hotfix-06a0ff15-receipt.json': ROOT / 'deployment-hotfix-06a0ff15-receipt.json',
    'postflight-hotfix-06a0ff15-receipt.json': ROOT / 'postflight-hotfix-06a0ff15-receipt.json',
    'watermark-genesis-receipt.json': ROOT / 'watermark-genesis-receipt.json',
}.items():
    blob = path.read_bytes()
    files[name] = {'sha256': sha(blob), 'size': len(blob), 'base64': base64.b64encode(blob).decode()}

assert files['package-manifest.json']['sha256'] == MANIFEST
assert files['verified-install.py']['sha256'] == LAUNCHER
manifest = json.loads(base64.b64decode(files['package-manifest.json']['base64']))
assert manifest['source_sha'] == SHA and manifest['tree_sha'] == TREE and len(manifest['files']) == 7989

# Complete 7989-file PR83-vs-hotfix manifest comparison from both retained original manifests
pr83_manifest_bytes = (PR83_PACKAGE / 'package-manifest.json').read_bytes()
assert sha(pr83_manifest_bytes) == PR83_MANIFEST
pr83_manifest = json.loads(pr83_manifest_bytes)
pr83_files = pr83_manifest['files']
hf_files = manifest['files']
pr83_vs_hotfix = {
    'pr83_manifest_sha256': PR83_MANIFEST,
    'pr83_source_sha': pr83_manifest['source_sha'],
    'pr83_tree_sha': pr83_manifest['tree_sha'],
    'pr83_file_count': len(pr83_files),
    'hotfix_manifest_sha256': MANIFEST,
    'hotfix_source_sha': manifest['source_sha'],
    'hotfix_tree_sha': manifest['tree_sha'],
    'hotfix_file_count': len(hf_files),
    'added': sorted(set(hf_files) - set(pr83_files)),
    'removed': sorted(set(pr83_files) - set(hf_files)),
    'changed': [
        {'path': p, 'pr83_sha256': pr83_files[p], 'hotfix_sha256': hf_files[p]}
        for p in sorted(set(pr83_files) & set(hf_files))
        if pr83_files[p] != hf_files[p]
    ],
    'unchanged_count': sum(1 for p in (set(pr83_files) & set(hf_files)) if pr83_files[p] == hf_files[p]),
    'generated_subtrees_unchanged': {
        prefix: {
            'file_count': sum(1 for p in hf_files if p.startswith(prefix)),
            'all_equal_to_pr83': all(pr83_files.get(p) == hf_files[p] for p in hf_files if p.startswith(prefix)),
        }
        for prefix in ['vendor/', 'public/build/', 'bootstrap/cache/', 'database/', 'routes/', 'resources/', 'bin/']
    },
}
assert pr83_vs_hotfix['unchanged_count'] == 7987 and len(pr83_vs_hotfix['changed']) == 2
assert not pr83_vs_hotfix['added'] and not pr83_vs_hotfix['removed']

git = ['git', '-C', str(ROOT / 'source-06a0ff154a16')]
source = {
    'head': run(git + ['rev-parse', 'HEAD']).decode().strip(),
    'tree': run(git + ['rev-parse', 'HEAD^{tree}']).decode().strip(),
    'tracked_status': run(git + ['status', '--porcelain', '--untracked-files=no']).decode(),
    'lock_sha256': {n: sha((ROOT / 'source-06a0ff154a16' / n).read_bytes()) for n in ['composer.json', 'composer.lock', 'package.json', 'package-lock.json']},
}
assert source['head'] == SHA and source['tree'] == TREE and not source['tracked_status']

inventory_code = r'''import hashlib,json,pathlib
p=pathlib.Path('/var/www/html'); out={}; symlinks=[]; special=[]
for x in sorted(p.rglob('*')):
 k=x.relative_to(p).as_posix()
 if x.is_symlink(): symlinks.append(k)
 elif x.is_file(): out[k]=hashlib.sha256(x.read_bytes()).hexdigest()
 elif not x.is_dir(): special.append(k)
print(json.dumps({'files':out,'symlinks':symlinks,'special_files':special},sort_keys=True,separators=(',',':')))'''

command = [
    'docker', 'run', '--rm', '--network', 'none', '--read-only', '--user', '0',
    '--security-opt', 'no-new-privileges:true', '--entrypoint', '/usr/bin/python3',
    IMAGE, '-I', '-S', '-c', inventory_code,
]
inventory_bytes = run(command)
inventory = json.loads(inventory_bytes)
expected = manifest['files']
actual = inventory['files']
comparison = {
    'image': IMAGE,
    'external_manifest_sha256': MANIFEST,
    'command': command,
    'exit_status': 0,
    'expected_count': len(expected),
    'actual_count': len(actual),
    'missing': sorted(set(expected) - set(actual)),
    'extra': sorted(set(actual) - set(expected)),
    'mismatched': sorted(k for k in (expected.keys() & actual.keys()) if expected[k] != actual[k]),
    'symlinks': inventory['symlinks'],
    'special_files': inventory['special_files'],
    'complete_image_inventory_sha256': sha(inventory_bytes),
    'live_mounts': False,
    'secret_inputs': False,
    'network': 'none',
    'fresh_readonly_check': True,
}
assert not any(comparison[k] for k in ['missing', 'extra', 'mismatched', 'symlinks', 'special_files']) and len(actual) == 7989

witness_code = r'''import hashlib,json,pathlib,subprocess
paths=['/usr/local/bin/php','/usr/bin/python3.11','/usr/local/lib/libpq.so.5','/usr/local/etc/php/conf.d/one-talibon-runtime.ini','/var/www/html/public/build/manifest.json']
out={
 'hashes':{p:hashlib.sha256(pathlib.Path(p).read_bytes()).hexdigest() for p in paths},
 'python_version':subprocess.check_output(['/usr/bin/python3','--version'],text=True).strip(),
 'php_version':subprocess.check_output(['/usr/local/bin/php','-r','echo PHP_VERSION;'],text=True).strip(),
 'ldd_php':subprocess.check_output(['ldd','/usr/local/bin/php'],text=True),
 'os_packages':subprocess.check_output(['dpkg-query','-W'],text=True),
 'extensions':json.loads(subprocess.check_output(['/usr/local/bin/php','-r','echo json_encode(get_loaded_extensions());'],text=True)),
}
print(json.dumps(out,sort_keys=True))'''
witness_command = command[:-1] + [witness_code]
witness = json.loads(run(witness_command))

image_metadata = {}
for label, image in [
    ('production_replacement', IMAGE),
    ('previous_pr83', 'sha256:66cc86a9c2590d7a1ae93d93a0e91df5f7963186bedbc1bc3a129c078e7b1c40'),
    ('historical_php_build_executor', 'sha256:c3b1a3ea74f104ee7cb83d287fbf82773898fa0b65ed4946a92dd72ca3b9b062'),
    ('php_base', 'php@sha256:4920870fe522bc33b79781364545992d5a2c7f2a80ae06ff3ac657c486f2b8fb'),
    ('pg_transport', 'postgres@sha256:5264710be20f409750ac6dc4e5706dcef929c87e241605463f0f9aefa932a8d9'),
    ('composer_tool', 'composer@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365'),
    ('node_tool', 'node@sha256:be979e5523c76fa4d5ca4ebd3099078f220aa47ec39c48ad5b5df9314debd6eb'),
]:
    info = json.loads(run(['docker', 'image', 'inspect', image]))[0]
    image_metadata[label] = {k: info.get(k) for k in ['Id', 'RepoDigests', 'Created', 'Architecture', 'Os', 'RootFS']}
    image_metadata[label]['user'] = info['Config'].get('User')
    image_metadata[label]['history_no_trunc'] = run(['docker', 'history', '--no-trunc', '--format', '{{json .}}', image]).decode()

tools = {}
for label, image, entry, args in [
    ('composer', 'composer@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365', 'composer', ['--version']),
    ('node', 'node@sha256:be979e5523c76fa4d5ca4ebd3099078f220aa47ec39c48ad5b5df9314debd6eb', 'node', ['--version']),
    ('npm', 'node@sha256:be979e5523c76fa4d5ca4ebd3099078f220aa47ec39c48ad5b5df9314debd6eb', 'npm', ['--version']),
    ('historical_php', 'sha256:c3b1a3ea74f104ee7cb83d287fbf82773898fa0b65ed4946a92dd72ca3b9b062', 'php', ['--version']),
]:
    tools[label] = run(['docker', 'run', '--rm', '--network', 'none', '--read-only', '--entrypoint', entry, image, *args]).decode()

payload = {k: files[k]['base64'] for k in ['package-manifest.json', 'verified-install.py', 'provision.ini']}
verify_code = r'''import base64,hashlib,json,pathlib,subprocess,sys
data=json.loads(sys.stdin.read()); root=pathlib.Path('/private'); root.chmod(0o700)
for name,blob in data.items(): p=root/name; p.write_bytes(base64.b64decode(blob)); p.chmod(0o600)
for name in ['target.json','credentials.json']: (root/name).write_text('{}'); (root/name).chmod(0o600)
launcher=root/'verified-install.py'; blob=launcher.read_bytes()
assert hashlib.sha256(blob).hexdigest()=='800849047fe4ea4cd5cf26f1308fe7aa42046642dba1ad82d6b081a724e1bef1'
outer="import hashlib,sys; p=sys.argv[1]; b=open(p,'rb').read(); assert hashlib.sha256(b).hexdigest()==sys.argv[2]; sys.argv=[p]+sys.argv[3:]; exec(compile(b,p,'exec'),{'__name__':'__main__','__file__':p})"
cmd=['/usr/bin/python3','-I','-S','-c',outer,str(launcher),'800849047fe4ea4cd5cf26f1308fe7aa42046642dba1ad82d6b081a724e1bef1','--package','/trusted/package','--manifest',str(root/'package-manifest.json'),'--sha256','0d89e4ae421c4a9d38ba36e01f04c5113cf47e9bf4ba2f9281a1a17d871749fd','--target',str(root/'target.json'),'--credentials',str(root/'credentials.json'),'--php','/usr/local/bin/php','--php-sha256','2db184c50f10e4c30095f886bd47517dcf4202346c4f5b21929b1611c85e8abb','--ini',str(root/'provision.ini'),'--ini-sha256','b2fa05e186b1eed1ea71918454ddcddecf7d85cf8eb8dd90a691c86f4ccaf16b','--verify-only']
r=subprocess.run(cmd,capture_output=True,text=True,env={})
print(json.dumps({'command':cmd,'stdout':r.stdout,'stderr':r.stderr,'exit_status':r.returncode,'launcher_sha256':hashlib.sha256(blob).hexdigest(),'manifest_sha256':hashlib.sha256((root/'package-manifest.json').read_bytes()).hexdigest(),'ini_sha256':hashlib.sha256((root/'provision.ini').read_bytes()).hexdigest(),'target_and_credentials':'empty synthetic JSON; verify-only returns before DB connection or credential use'}))
assert r.returncode==0 and r.stdout.strip()=='VERIFIED_PACKAGE'
'''
verify_command = [
    'docker', 'run', '--rm', '-i', '--network', 'none', '--read-only', '--user', '0',
    '--security-opt', 'no-new-privileges:true', '--tmpfs', '/private:mode=0700',
    '--mount', 'type=bind,source=' + str(PACKAGE) + ',target=/trusted,readonly',
    '--entrypoint', '/usr/bin/python3', IMAGE, '-I', '-S', '-c', verify_code,
]
verification = json.loads(run(verify_command, json.dumps(payload).encode()))
verification['docker_command'] = verify_command
verification['fresh_readonly_check'] = True

# Fresh read-only live watermark & anchor verification witness (zero mutations, zero secrets)
wm_verify_php = r'''
require "/var/www/html/vendor/autoload.php";
$app = require "/var/www/html/bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Services\Custody\AuthorityFence;
use App\Services\Custody\ExternalWatermarkAuthority;
use Illuminate\Support\Facades\DB;
$ns = (string) config("work_requests.n03_namespace_id");
$epoch = (int) config("work_requests.n03_epoch");
$reader = DB::connection("n03_reader");
$nsRow = $reader->table("legacy_custody.namespaces")->where("namespace_id", $ns)->first();
$receipts = $reader->table("legacy_custody.terminal_receipts")->select(["operation_id", "receipt_uuid", "outcome", "fence_no"])->orderBy("operation_id")->get()->map(fn($r) => (array) $r)->all();
$canonicalInputs = [
    "namespace_id" => $ns,
    "backend_kind" => (string) $nsRow->backend_kind,
    "provider_identity" => (string) $nsRow->provider_identity,
    "root_claim" => (string) $nsRow->root_claim,
    "epoch" => $epoch,
    "terminal_receipts" => $receipts,
];
$recomputedAnchor = hash("sha256", json_encode($canonicalInputs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
$wmRow = $reader->table("legacy_custody.watermark_checkpoints")->where("namespace_id", $ns)->orderByDesc("checkpoint_seq")->first();
$wm = app(ExternalWatermarkAuthority::class);
$wm->verifyAgainstDatabase($ns, $epoch, (int) $wmRow->checkpoint_seq, (string) $wmRow->state_anchor_digest);
$fence = app(AuthorityFence::class);
$claim = $fence->acquireSharedReadClaim();
$fence->assertClaimUnbroken($claim);
$fence->releaseClaim($claim);
echo json_encode([
    "fresh_readonly_check" => true,
    "namespace_id" => $ns,
    "epoch" => $epoch,
    "canonical_anchor_inputs" => $canonicalInputs,
    "recomputed_anchor_sha256" => $recomputedAnchor,
    "db_checkpoint" => [
        "checkpoint_seq" => (int) $wmRow->checkpoint_seq,
        "event_kind" => (string) $wmRow->event_kind,
        "state_anchor_digest" => (string) $wmRow->state_anchor_digest,
        "actor_user_id" => (int) $wmRow->actor_user_id,
        "recorded_at" => (string) $wmRow->recorded_at,
    ],
    "anchor_matches_recomputed" => hash_equals($recomputedAnchor, (string) $wmRow->state_anchor_digest),
    "verify_against_database_passed" => true,
    "authority_fence_shared_read_passed" => true,
    "authority_fence_epoch" => $fence->currentEpoch(),
    "watermark_checkpoints_total" => (int) $reader->table("legacy_custody.watermark_checkpoints")->count(),
    "generations_total" => (int) $reader->table("legacy_custody.generations")->count(),
    "command_results_total" => (int) $reader->table("legacy_custody.command_results")->count(),
    "registry_v1_documents_total" => (int) DB::table("documents")->where("custody_mode", "REGISTRY_V1")->count(),
], JSON_UNESCAPED_SLASHES);
'''
wm_verify = json.loads(run(['docker', 'exec', 'devtestportal-app-1', 'php', '-r', wm_verify_php]))
assert wm_verify['anchor_matches_recomputed'] and wm_verify['verify_against_database_passed']

report = {
    'fresh_collected_utc': datetime.datetime.now(datetime.timezone.utc).isoformat(),
    'retained_files': files,
    'pr83_vs_hotfix_manifest_diff': pr83_vs_hotfix,
    'source_readonly_attestation': source,
    'image_inventory_base64': base64.b64encode(inventory_bytes).decode(),
    'comparison': comparison,
    'binary_witness': witness,
    'binary_witness_command': witness_command,
    'image_metadata': image_metadata,
    'tool_versions_readonly': tools,
    'launcher_verification': verification,
    'live_watermark_readonly_witness': wm_verify,
}
print(json.dumps(report, separators=(',', ':')))
