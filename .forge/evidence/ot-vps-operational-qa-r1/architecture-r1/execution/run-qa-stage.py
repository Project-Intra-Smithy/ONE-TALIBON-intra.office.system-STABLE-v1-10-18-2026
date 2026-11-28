import json, subprocess
from pathlib import Path
root=Path('/root/one-talibon-operations-r1')
payload=(root/'seed-qa-stage.php').read_bytes()
r=subprocess.run(['docker','exec','-i','devtestportal-app-1','php'],input=payload,stdout=subprocess.PIPE,stderr=subprocess.PIPE)
if r.returncode:
 print(r.stderr.decode());raise SystemExit(r.returncode)
result=json.loads(r.stdout)
private=root/'qa-evaluator-credentials.json'
private.write_text(json.dumps(result['credentials'],indent=2)+'\n');private.chmod(0o600)
report={k:v for k,v in result.items() if k!='credentials'}
report.update({'stage':'SEPARATE_ADDITIVE_SYNTHETIC_QA','original_test_accounts':{'physically_deleted':0,'newly_suspended_via_authenticated_browser':3,'previously_deactivated':11,'total_access_revoked':14},'authenticated_browser_smoke':'PENDING','siris_activated':False})
(root/'qa-fixture-receipt.json').write_text(json.dumps(report,indent=2)+'\n')
print(json.dumps(report))
