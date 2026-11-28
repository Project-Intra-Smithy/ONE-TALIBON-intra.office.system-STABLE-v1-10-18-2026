import hashlib,json,subprocess
from pathlib import Path
R=Path('/root/one-talibon-operations-r1');I=Path('/opt/devtestportal/infra')
def run(args):return subprocess.check_output(args,text=True).strip()
app=json.loads(run(['docker','inspect','devtestportal-app-1']))[0];db=json.loads(run(['docker','inspect','devtestportal-db-1']))[0]
ae=dict(x.split('=',1) for x in app['Config']['Env']);de=dict(x.split('=',1) for x in db['Config']['Env'])
def sql(q):
 sh='read -r PGPASSWORD; export PGPASSWORD; exec psql -X -At -v ON_ERROR_STOP=1 "host=127.0.0.1 user=one_talibon_app dbname=one_talibon_iam_20261110235520 sslmode=verify-full sslrootcert=/etc/one-talibon/ca.crt"'
 r=subprocess.run(['docker','exec','-i','devtestportal-db-1','sh','-c',sh],input=de['POSTGRES_PASSWORD']+'\n'+q,capture_output=True,text=True)
 assert r.returncode==0,'Postflight SQL refused; diagnostics withheld';return r.stdout.strip()
assert app['Image']=='sha256:66cc86a9c2590d7a1ae93d93a0e91df5f7963186bedbc1bc3a129c078e7b1c40'
assert hashlib.sha256(ae['APP_KEY'].encode()).hexdigest()==json.loads((R/'deploy-inputs/target.json').read_text())['app_key_sha256']
assert sql('SELECT count(*) FROM migrations;')=='68'
assert sql('SELECT count(*) FROM deployment_control.installations;')=='1'
assert sql("SELECT count(*) FROM pg_roles WHERE rolname IN ('kirion_g1b_app','kirion_g1b_custody','n03_stage','n03_command','n03_reconcile','n03_reader') AND (rolsuper OR rolcreatedb OR rolcreaterole OR rolreplication OR rolbypassrls);")=='0'
assert sql("SELECT count(*) FROM users u JOIN employees e ON e.user_id=u.id WHERE u.id=1 AND u.role='system_admin' AND u.is_active AND u.account_status='active' AND u.mfa_confirmed_at IS NOT NULL AND e.id=1 AND e.department_id=2;")=='1'
assert sql('SELECT count(*) FROM users WHERE id<=15 AND id<>1 AND is_active;')=='0'
assert sql("SELECT count(*) FROM users WHERE id<=15 AND account_status='suspended';")=='3'
counts={}
for label,q in {
 'new_role_accounts':"SELECT count(*) FROM users WHERE username LIKE 'qa_r1_%';",
 'synthetic_employees':"SELECT count(*) FROM employees WHERE employee_number LIKE 'SYN-QA-R1-%';",
 'work_requests':"SELECT count(*) FROM transactions WHERE title LIKE '[SYNTHETIC QA R1]%';",
 'personal_tasks':"SELECT count(*) FROM tasks WHERE title LIKE '[SYNTHETIC QA R1]%';",
 'plans':"SELECT count(*) FROM development_plans WHERE code LIKE 'SYN-QA-R1-%';",
 'ppas':"SELECT count(*) FROM ppa_records WHERE ppa_code LIKE 'SYN-QA-R1-%';",
 'maps':"SELECT count(*) FROM planning_maps WHERE map_code LIKE 'SYN-QA-R1-%';",
 'planning_private_files':"SELECT count(*) FROM planning_attachments WHERE title LIKE '[SYNTHETIC QA R1]%';",
 'calendar_entries':"SELECT count(*) FROM calendar_events WHERE event_key LIKE 'syn-qa-r1-%';",
 'memoranda':"SELECT count(*) FROM memoranda WHERE memo_number LIKE 'SYN-QA-R1-%';"
}.items():counts[label]=int(sql(q))
manifest=json.loads(run(['docker','exec','devtestportal-app-1','cat','public/build/manifest.json']));entry=manifest['resources/js/app.tsx'];assets=[entry['file'],*entry.get('css',[])];witness=[]
for asset in assets:
 expected=run(['docker','exec','devtestportal-app-1','sha256sum','public/build/'+asset]).split()[0]
 body=subprocess.check_output(['curl','-fsS','--resolve','devtestportal.talibonbohol.com:443:127.0.0.1','https://devtestportal.talibonbohol.com/build/'+asset])
 actual=hashlib.sha256(body).hexdigest();assert actual==expected;witness.append({'asset':asset,'sha256':actual,'served_same_bytes':True})
subprocess.run(['systemctl','start','one-talibon-health.service'],check=True)
health=json.loads(Path('/var/lib/one-talibon/health.json').read_text());assert not health['issues']
assert sql('SELECT status FROM transactions WHERE id=198;')=='for_review'
custody_counts={t:int(sql('SELECT count(*) FROM legacy_custody.'+t+';')) for t in ['operations','operation_items','operation_gates','generations','command_results','terminal_receipts']}
assert custody_counts['command_results']==0 and custody_counts['terminal_receipts']==0
report={'status':'DEPLOYED_QA_READINESS_HOLD_CUSTODY_APACHE_EXECUTABLE','source':'51b9b948c8d0df6ab24513bdc80883de673f1199','tree':'8c1947a05665e14fcaa774ac8b7a391ea0b7c21d','image':app['Image'],'migration_count':68,'registry_rows':1,'managed_runtime_roles_have_no_elevated_role_attributes':True,'owner_active_confirmed_mfa_and_original_links':True,'app_key_preserved':True,'original_other_accounts_active':0,'original_other_accounts_retained_inactive':14,'fixture_counts':counts,'served_frontend_witness':witness,'health_issues':health['issues'],'health_timer':run(['systemctl','is-active','one-talibon-health.timer']),'app_root_read_only':app['HostConfig']['ReadonlyRootfs'],'app_uid':app['Config']['User'],'host_baseline_ready':True,'ready_for_siris_qa':False,'municipal_production_ready':False,'siris_activated':False,'custody_close_failed_http':500,'failed_request_still_for_review':True,'custody_rows_after_failure':custody_counts,'source_or_artifact_changes_to_fix_not_authorized_by_frozen_tuple':True}
(R/'final-operational-receipt.json').write_text(json.dumps(report,indent=2)+'\n');print(json.dumps(report))
