"""Offline provenance checks. Optionally recompute from exact local image with --image.
Never builds, pulls, connects to a DB, changes a live service, or reads secret inputs.
"""
import argparse
import hashlib
import json
from pathlib import Path
import subprocess

root=Path(__file__).resolve().parent
ap=argparse.ArgumentParser(description=__doc__)
ap.add_argument('--image',action='store_true')
args=ap.parse_args()
def sha(blob):return hashlib.sha256(blob).hexdigest()
def read(name):return json.loads((root/name).read_bytes())
if (root/'EVIDENCE-SHA256.json').exists():
    for name,digest in read('EVIDENCE-SHA256.json')['files'].items():assert sha((root/name).read_bytes())==digest,name
index=read('manifest-parts/index.json')
chunks=[]
for item in index['parts']:
    blob=(root/item['file']).read_bytes()
    assert len(blob)==item['bytes'] and sha(blob)==item['sha256'],item['file']
    chunks.append(blob)
manifest_bytes=b''.join(chunks)
assert sha(manifest_bytes)==index['original_sha256']=='a51604a649bc87dabb38279037e225965cc5bd6e828eecc4fc196646f5c196ea'
assert manifest_bytes==(root/'retained/package-manifest.json').read_bytes()
manifest=json.loads(manifest_bytes)
assert manifest['source_sha']=='51b9b948c8d0df6ab24513bdc80883de673f1199'
assert manifest['tree_sha']=='8c1947a05665e14fcaa774ac8b7a391ea0b7c21d'
assert len(manifest['files'])==7989
attestation=read('BUILD-ATTESTATION.json')
for name,item in attestation['retained_files'].items():
    blob=(root/'retained'/name).read_bytes()
    assert len(blob)==item['size'] and sha(blob)==item['sha256'],name
for name,digest in attestation['contemporaneous_transcript_files'].items():
    assert sha((root/'transcripts'/name).read_bytes())==digest,name
for item in read('transcripts/parts/index.json')['files']:
    pieces=[]
    for part in item['parts']:
        blob=(root/part['file']).read_bytes();assert sha(blob)==part['sha256'] and len(blob)==part['bytes'];pieces.append(blob)
    assert b''.join(pieces)==(root/item['original_file']).read_bytes()
installed=read('retained/composer-installed.json')
lock=read('retained/composer.lock')
assert installed['dev'] is False
expected={p['name']:p for p in lock['packages']}
assert set(expected)=={p['name'] for p in installed['packages']}
for package in installed['packages']:
    entry=expected[package['name']]
    assert package['version']==entry['version'],package['name']
    assert package.get('source',{}).get('reference')==entry.get('source',{}).get('reference'),package['name']
    assert package.get('dist',{}).get('reference')==entry.get('dist',{}).get('reference'),package['name']
inventory_bytes=(root/'fresh/image-inventory.json').read_bytes()
inventory=json.loads(inventory_bytes)
comparison=read('fresh/image-comparison.json')
assert sha(inventory_bytes)==comparison['complete_image_inventory_sha256']
assert inventory['files']==manifest['files'] and not inventory['symlinks'] and not inventory['special_files']
assert not any(comparison[k] for k in ['missing','extra','mismatched'])
rows=[]
for item in read('comparison-parts/index.json')['parts']:
    blob=(root/item['file']).read_bytes();assert sha(blob)==item['sha256']
    part=json.loads(blob);assert len(part)==item['rows'];rows.extend(part)
assert len(rows)==7989 and len({r['path'] for r in rows})==7989
for row in rows:assert row['equal'] and row['expected_sha256']==row['image_sha256']==manifest['files'][row['path']]
git=read('fresh/git-source-projection.json')
git_rows=[row for name in git['parts'] for row in read(name)]
assert len(git_rows)==git['source_files']==1211 and all(row['equal'] and row['git_archive_sha256']==manifest['files'][row['path']] for row in git_rows)
witness=read('fresh/runtime-binary-witness.json')
receipt=read('retained/release-ready.json')
for key,path in [('php_sha256','/usr/local/bin/php'),('python_sha256','/usr/bin/python3.11'),('frontend_manifest_sha256','/var/www/html/public/build/manifest.json')]:
    assert witness['hashes'][path]==receipt[key]
for line in (root/'retained/runtime-binary-pins.txt').read_text().splitlines():
    digest,path=line.split(maxsplit=1);assert witness['hashes'][path.strip()]==digest
assert sha((root/'retained/provision.ini').read_bytes())==receipt['provision_ini_sha256']
verification=read('fresh/launcher-verify-only.json')
assert verification['exit_status']==0 and verification['stdout']=='VERIFIED_PACKAGE\n' and not verification['stderr']
assert verification['launcher_sha256']==sha((root/'retained/verified-install.py').read_bytes())==receipt['launcher_sha256']
assert verification['manifest_sha256']==sha(manifest_bytes)
if args.image:
    # Literal exact image ID in the published command; no pull, mount, env or port argument.
    command=comparison['command']
    assert comparison['image']==receipt['runtime_image']=='sha256:66cc86a9c2590d7a1ae93d93a0e91df5f7963186bedbc1bc3a129c078e7b1c40'
    assert '--network' in command and command[command.index('--network')+1]=='none'
    assert not set(command)&{'--mount','-v','--volume','--env-file','--publish','-p'}
    result=subprocess.run(command,capture_output=True,check=True)
    assert json.loads(result.stdout)==inventory
print(json.dumps({'byte_exact_manifest_reassembly':'PASS','manifest_files':7989,'complete_image_comparison':'PASS','git_source_projection_files':1211,
    'locked_no_dev_composer_packages':len(expected),'binary_ini_asset_pins':'PASS','same_byte_launcher_record':'PASS','fresh_exact_image_rerun':args.image}))
