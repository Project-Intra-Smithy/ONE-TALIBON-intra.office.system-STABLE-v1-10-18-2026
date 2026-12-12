import json,subprocess
from pathlib import Path
root=Path('/root/one-talibon-operations-r1')
assert not (root/'pilot-office-credentials.json').exists(),'Existing pilot custody: inspect before any retry'
image=json.loads(subprocess.check_output(['docker','inspect','devtestportal-app-1']))[0]['Image']
assert image=='sha256:15b4edf592a47e861b58d165c6f0392aa6b5af8b9a03594afd2192662fc06f44'
r=subprocess.run(['docker','exec','-i','devtestportal-app-1','php'],input=(root/'prepare-pilot-offices.php').read_bytes(),capture_output=True)
if r.returncode:print(r.stderr.decode());raise SystemExit(1)
obj=json.loads(r.stdout);p=root/'pilot-office-credentials.json';p.write_text(json.dumps(obj.pop('credentials'),indent=2)+'\n');p.chmod(0o600)
obj.update({'image_unchanged':True,'provisioning':'explicit guarded offline synthetic fixture procedure; no forged HTTP session','actual_round_trip':'PENDING','checklist':'No broad21-item PASS'})
(root/'pilot-setup-receipt.json').write_text(json.dumps(obj,indent=2)+'\n');print(json.dumps(obj))
