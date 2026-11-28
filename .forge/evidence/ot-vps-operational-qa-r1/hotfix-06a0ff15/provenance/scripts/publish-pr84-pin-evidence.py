"""Assemble complete PR84-PIN-01 retained bytes, transcripts, and fresh read-only witnesses."""
import base64
import hashlib
import json
from pathlib import Path
import re
import shutil
import subprocess

local = Path(__file__).parent
raw = json.loads((local / 'pr84-pin-provenance-raw.json').read_bytes())
root = Path('C:/dev/TAL/ot-persistent-r4-evidence/.forge/evidence/ot-vps-operational-qa-r1/hotfix-06a0ff15/provenance')
if root.exists():
    shutil.rmtree(root)
root.mkdir(parents=True)
for directory in ['retained', 'transcripts', 'fresh', 'manifest-parts', 'comparison-parts', 'scripts']:
    (root / directory).mkdir(exist_ok=True)

def digest(blob: bytes) -> str:
    return hashlib.sha256(blob).hexdigest()

def dump(path: Path, value) -> None:
    path.write_bytes((json.dumps(value, indent=2, sort_keys=True) + '\n').encode('utf-8'))

for name, item in raw['retained_files'].items():
    blob = base64.b64decode(item['base64'])
    assert digest(blob) == item['sha256'] and len(blob) == item['size'], name
    (root / 'retained' / name).write_bytes(blob)

manifest_bytes = (root / 'retained/package-manifest.json').read_bytes()
manifest = json.loads(manifest_bytes)
part_index = []
for offset in range(0, len(manifest_bytes), 48000):
    blob = manifest_bytes[offset:offset + 48000]
    name = f'manifest-parts/part-{len(part_index):03d}.txt'
    (root / name).write_bytes(blob)
    part_index.append({'file': name, 'bytes': len(blob), 'sha256': digest(blob)})
dump(root / 'manifest-parts/index.json', {
    'original_file': 'retained/package-manifest.json',
    'original_bytes': len(manifest_bytes),
    'original_sha256': digest(manifest_bytes),
    'encoding': 'byte-exact ASCII slices; concatenate in index order, no newline insertion',
    'parts': part_index,
})

image_bytes = base64.b64decode(raw['image_inventory_base64'])
assert digest(image_bytes) == raw['comparison']['complete_image_inventory_sha256']
(root / 'fresh/image-inventory.json').write_bytes(image_bytes)
image = json.loads(image_bytes)

rows = []
for path in sorted(set(manifest['files']) | set(image['files'])):
    expected = manifest['files'].get(path)
    observed = image['files'].get(path)
    rows.append({'path': path, 'expected_sha256': expected, 'image_sha256': observed, 'equal': expected == observed})
assert len(rows) == 7989 and all(r['equal'] for r in rows)

comparison_parts = []
for offset in range(0, len(rows), 100):
    name = f'comparison-parts/rows-{offset // 100:03d}.json'
    dump(root / name, rows[offset:offset + 100])
    comparison_parts.append({'file': name, 'rows': len(rows[offset:offset + 100]), 'sha256': digest((root / name).read_bytes())})
dump(root / 'comparison-parts/index.json', {'rows': len(rows), 'parts': comparison_parts})

for key, name in [
    ('comparison', 'image-comparison.json'),
    ('pr83_vs_hotfix_manifest_diff', 'pr83-vs-hotfix-manifest-diff.json'),
    ('binary_witness', 'runtime-binary-witness.json'),
    ('source_readonly_attestation', 'source-attestation.json'),
    ('image_metadata', 'image-metadata-history.json'),
    ('tool_versions_readonly', 'tool-versions.json'),
    ('launcher_verification', 'launcher-verify-only.json'),
    ('live_watermark_readonly_witness', 'live-watermark-readonly-witness.json'),
]:
    dump(root / 'fresh' / name, raw[key])

# Independently verifiable runtime projection equivalence between deployed 06a0ff15 and final PR84 230e8241
repo = Path('C:/dev/TAL/ot-vps-custody-apache-01')
def git(*args):
    return subprocess.check_output(['git', '-C', str(repo), *args], text=True).strip()

HOTFIX_SHA = '06a0ff154a163a8a8b9c91bc3d52171df92595d2'
FINAL_SHA = '230e8241576b74e3340c5a155199ba77a4daba61'
archive_roots = ['app', 'bootstrap', 'config', 'database', 'routes', 'resources', 'public', 'bin', 'artisan', 'composer.json', 'composer.lock', 'package.json', 'package-lock.json']
root_comparison = []
for entry in archive_roots:
    h_obj = git('rev-parse', f'{HOTFIX_SHA}:{entry}')
    f_obj = git('rev-parse', f'{FINAL_SHA}:{entry}')
    root_comparison.append({'path': entry, 'hotfix_git_oid': h_obj, 'final_pr84_git_oid': f_obj, 'equal': h_obj == f_obj})
assert all(r['equal'] for r in root_comparison)
ci_diff = [line.split('\t') for line in git('diff', '--name-status', HOTFIX_SHA, FINAL_SHA).splitlines() if line]
assert {row[1] for row in ci_diff} == {
    'scripts/ci/verify-persistent-successor.py',
    '.github/workflows/functional-completion-pg16.yml',
    '.github/workflows/tcds-phase-a-presentation.yml',
}
projection_equiv = {
    'classification': 'Fresh read-only Git object-tree and manifest continuity proof',
    'deployed_hotfix_sha': HOTFIX_SHA,
    'deployed_hotfix_tree': git('rev-parse', f'{HOTFIX_SHA}^{{tree}}'),
    'final_pr84_sha': FINAL_SHA,
    'final_pr84_tree': git('rev-parse', f'{FINAL_SHA}^{{tree}}'),
    'git_trees_identical': False,
    'manifest_metadata_note': 'package-manifest.json embeds source_sha and tree_sha; therefore a manifest built at 230e8241 would have a distinct metadata SHA-256 even though every archived runtime file is identical.',
    'post_hotfix_git_diff': [{'status': row[0], 'path': row[1]} for row in ci_diff],
    'build_package_archive_roots_compared': root_comparison,
    'all_archived_runtime_roots_identical': True,
    'launcher_git_oid_hotfix': git('rev-parse', f'{HOTFIX_SHA}:scripts/deployment/verified-install.py'),
    'launcher_git_oid_final': git('rev-parse', f'{FINAL_SHA}:scripts/deployment/verified-install.py'),
    'launcher_identical': git('rev-parse', f'{HOTFIX_SHA}:scripts/deployment/verified-install.py') == git('rev-parse', f'{FINAL_SHA}:scripts/deployment/verified-install.py'),
    'build_package_script_identical': git('rev-parse', f'{HOTFIX_SHA}:scripts/deployment/build-package.py') == git('rev-parse', f'{FINAL_SHA}:scripts/deployment/build-package.py'),
    'generated_subtrees_pr83_to_hotfix_continuity': raw['pr83_vs_hotfix_manifest_diff']['generated_subtrees_unchanged'],
}
dump(root / 'fresh/final-pr84-projection-equivalence.json', projection_equiv)

dump(root / 'fresh/collection.json', {
    'collected_utc': raw['fresh_collected_utc'],
    'classification': 'Fresh read-only checks of retained immutable artifacts, not recreated historical execution',
    'binary_witness_command': raw['binary_witness_command'],
})

# Copy original contemporaneous build and operational transcripts from session logs
brain = Path('C:/Users/arane/.gemini/antigravity/brain/100e96b7-0f98-487c-9b0a-9b20c935dca8/.system_generated')
transcript_by_step = {}
for line in (brain / 'logs/transcript.jsonl').read_text(encoding='utf-8').splitlines():
    obj = json.loads(line)
    if 'step_index' in obj:
        transcript_by_step[obj['step_index']] = obj.get('content', '')

transcript_sources = {
    '01-apache-repro-and-fix-probe.log': ('step', 72),
    '02-linux-package-and-initial-image-build.log': ('file', brain / 'tasks/task-82.log'),
    '03-final-image-0644-build-and-apache-probe.log': ('step', 90),
    '04-vps-deployment-receipt.log': ('file', brain / 'tasks/task-94.log'),
    '05-work-request-198-reconciliation.log': ('step', 100),
    '06-epoch1-restore-and-auth-check.log': ('file', brain / 'tasks/task-107.log'),
    '07-live-vps-postflight.log': ('file', brain / 'tasks/task-112.log'),
    '08-disposable-real-apache-n03-rehearsal.log': ('file', brain / 'tasks/task-261.log'),
    '09-live-watermark-empty-before-precheck.log': ('step', 282),
    '10-live-watermark-genesis-init.log': ('step', 303),
}
transcript_digests = {}
for dest_name, (kind, src) in transcript_sources.items():
    if kind == 'file':
        assert src.is_file(), f'Missing original transcript: {src}'
        content = src.read_bytes()
    else:
        assert src in transcript_by_step and transcript_by_step[src], f'Missing step transcript: {src}'
        content = transcript_by_step[src].encode('utf-8')
    (root / 'transcripts' / dest_name).write_bytes(content)
    transcript_digests[dest_name] = {'sha256': digest(content), 'size': len(content)}

for name in ['collect-pr84-pin-provenance.py', 'publish-pr84-pin-evidence.py']:
    shutil.copyfile(local / name, root / 'scripts' / name)

# Secret safety scan across entire published evidence directory
forbidden = [
    re.compile(r'BEGIN (?:OPENSSH|RSA|EC|PRIVATE) KEY'),
    re.compile(r'APP_KEY=base64:[A-Za-z0-9+/=]{16,}'),
    re.compile(r'LEGACY_CUSTODY_BROKER_HMAC_KEY=[0-9a-fA-F]{32,}'),
    re.compile(r'POSTGRES_PASSWORD='),
    re.compile(r'N03_[A-Z]+_PASSWORD='),
    re.compile(r'gho_[A-Za-z0-9]{20,}'),
]
for p in root.rglob('*'):
    if p.is_file() and p.name != 'publish-pr84-pin-evidence.py':
        text = p.read_text(encoding='utf-8', errors='ignore')
        for pat in forbidden:
            assert not pat.search(text), f'Secret pattern {pat.pattern} matched in {p}'

attestation = {
    'classification': 'Executor attestation assembled from retained contemporaneous transcripts, immutable replacement package/image bytes, and fresh read-only checks; not a CI signature or independent acceptance',
    'source_sha': manifest['source_sha'],
    'tree_sha': manifest['tree_sha'],
    'final_pr84_sha': FINAL_SHA,
    'final_pr84_tree': projection_equiv['final_pr84_tree'],
    'manifest_sha256': digest(manifest_bytes),
    'file_count': len(manifest['files']),
    'production_image': raw['comparison']['image'],
    'pr83_vs_hotfix_summary': {
        'unchanged_count': raw['pr83_vs_hotfix_manifest_diff']['unchanged_count'],
        'changed_paths': [c['path'] for c in raw['pr83_vs_hotfix_manifest_diff']['changed']],
        'added': raw['pr83_vs_hotfix_manifest_diff']['added'],
        'removed': raw['pr83_vs_hotfix_manifest_diff']['removed'],
    },
    'source_readonly_current': raw['source_readonly_attestation'],
    'build_image_pins': (root / 'retained/build-image-pins.txt').read_text().splitlines(),
    'no_dev_installed': not json.loads((root / 'retained/composer-installed.json').read_bytes()).get('dev', True),
    'locks': {name: digest((root / 'retained' / name).read_bytes()) for name in ['composer.lock', 'package-lock.json']},
    'contemporaneous_transcript_files': transcript_digests,
    'retained_files': {name: {k: item[k] for k in ['sha256', 'size']} for name, item in raw['retained_files'].items()},
    'limitations': [
        'Replacement image sha256:8fe2f62f... was deployed to srv2146360 prior to external Kirion-Nox review (deviation recorded transparently).',
        'Live role-based Work Request closure and REGISTRY_V1 egress remain NOT RUN due to preserved 20-inactive-account policy; end-to-end Apache closure/PDF egress/replay/denial was proven in a disposable canonical PG16+Apache rehearsal.',
        'Final PR84 commit 230e8241... differs from deployed 06a0ff15... solely in 3 CI files outside build-package.py archive scope; runtime projection is identical, while manifest metadata embeds source_sha/tree_sha.',
    ],
}
assert attestation['no_dev_installed']
dump(root / 'BUILD-ATTESTATION.json', attestation)

print(json.dumps({
    'root': str(root),
    'manifest_files': len(manifest['files']),
    'manifest_bytes': len(manifest_bytes),
    'manifest_parts': len(part_index),
    'comparison_rows': len(rows),
    'comparison_parts': len(comparison_parts),
    'transcripts': len(transcript_digests),
    'launcher_exit': raw['launcher_verification']['exit_status'],
    'watermark_verified': raw['live_watermark_readonly_witness']['verify_against_database_passed'],
    'secret_scan': 'PASS',
}, indent=2))
