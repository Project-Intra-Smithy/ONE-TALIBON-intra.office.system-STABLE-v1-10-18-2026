"""Read-only live handoff inventory. Never emit environment secrets."""
import json,subprocess
from pathlib import Path
def run(args):return subprocess.check_output(args,text=True).strip()
app=json.loads(run(['docker','inspect','devtestportal-app-1']))[0]
db=json.loads(run(['docker','inspect','devtestportal-db-1']))[0]
de=dict(x.split('=',1) for x in db['Config']['Env'])
def sql(q):
 sh='read -r PGPASSWORD; export PGPASSWORD; exec psql -X -At -v ON_ERROR_STOP=1 "host=127.0.0.1 user=one_talibon_app dbname=one_talibon_iam_20261110235520 sslmode=verify-full sslrootcert=/etc/one-talibon/ca.crt"'
 r=subprocess.run(['docker','exec','-i','devtestportal-db-1','sh','-c',sh],input=de['POSTGRES_PASSWORD']+'\nBEGIN READ ONLY;\n'+q+'\nCOMMIT;',capture_output=True,text=True)
 assert r.returncode==0,'Read-only SQL failed; diagnostics withheld'
 return [x for x in r.stdout.splitlines() if x not in ('BEGIN','COMMIT')]
queries={
 'users':"SELECT json_agg(x) FROM (SELECT id,username,role,is_active,mfa_confirmed_at IS NOT NULL AS mfa_enrolled FROM users ORDER BY id)x;",
 'offices':"SELECT json_agg(x) FROM (SELECT id,code,is_active,is_routable FROM departments ORDER BY id)x;",
 'transactions':"SELECT json_agg(x) FROM (SELECT id,reference_no,status,origin_department_id,current_department_id,assigned_employee_id FROM transactions ORDER BY id)x;",
 'audit_actions':"SELECT json_agg(x) FROM (SELECT action,count(*) FROM audit_logs GROUP BY action ORDER BY action)x;",
 'migrations':'SELECT count(*) FROM migrations;',
 'installer_registry':'SELECT count(*) FROM deployment_control.installations;',
 'terminal_receipts':'SELECT count(*) FROM legacy_custody.terminal_receipts;',
 'documents':'SELECT count(*) FROM documents;',
 'elevated_managed_roles':"SELECT count(*) FROM pg_roles WHERE rolname IN ('kirion_g1b_app','kirion_g1b_custody','n03_stage','n03_command','n03_reconcile','n03_reader') AND (rolsuper OR rolcreatedb OR rolcreaterole OR rolreplication OR rolbypassrls);"
}
result={'image':app['Image'],'app_user':app['Config']['User'],'rootfs_read_only':app['HostConfig']['ReadonlyRootfs'],'health':json.loads(Path('/var/lib/one-talibon/health.json').read_text())}
for label,q in queries.items():
 lines=sql(q);result[label]=json.loads('\n'.join(lines)) if lines and lines[0] else None
print(json.dumps(result,indent=2))
