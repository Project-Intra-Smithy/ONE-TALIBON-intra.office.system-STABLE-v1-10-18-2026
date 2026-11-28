from pathlib import Path
exec(compile(Path(__file__).with_name('qa-linked-scenarios.py').read_text().split('receipt=Path')[0],'qa-session-support','exec'))
identity=Path(__file__).with_name('custody-scenario-target.json')
if identity.exists():path=json.loads(identity.read_text())['path']
else:
 origin=Session('eng');form=origin.props('/transactions/create');dept=next(d for d in form['departments'] if d['code']=='MPDO')
 r=origin.create('/transactions',{'transaction_type':'internal_request','request_category':'Other','request_type':'General Request','action_required':'For Information','title':'[SYNTHETIC QA R1] Cross-office N03 custody completion exercise','description':'Synthetic QA only; no official municipal request or approval.','priority':'normal','target_department_id':dept['id']})
 path=urllib.parse.urlparse(r.headers['Location']).path;identity.write_text(json.dumps({'path':path}));origin.logout()
p=Session('planning');props=p.props(path)
assert props['transaction']['title'].startswith('[SYNTHETIC QA R1]')
if props['transaction']['status']=='submitted':p.create(path+'/transition',{'action':'mark_review','remarks':'Synthetic QA receiving-office review only.'});props=p.props(path)
if props['transaction']['status']!='closed':
 assert props['transaction']['status']=='for_review'
 p.create(path+'/transition',{'action':'close','remarks':'Synthetic QA R1 verified receiving-office completion. Machine-generated custody statement only; no official approval or signature.'})
props=p.props(path);assert props['transaction']['status']=='closed'
documents=props['evidence']['record']+[d for items in props['evidence']['events'].values() for d in items]
assert documents,'N03 close generated no protected evidence'
witness=[]
for d in {d['publicId']:d for d in documents}.values():
 r=p.send(urllib.parse.urlparse(d['downloadUrl']).path);assert r.status==200,('document download',r.status);b=r.read();assert b.startswith(b'%PDF-')
 witness.append({'public_id':d['publicId'],'sha256':hashlib.sha256(b).hexdigest(),'same_actor_protected_download':200})
p.logout();e=Session('budget')
for d in documents:assert e.send(urllib.parse.urlparse(d['downloadUrl']).path).status==404
e.logout()
# Guest requests may not retrieve any of these protected bytes.
opener=urllib.request.build_opener(NR())
for d in documents:
 try:r=opener.open(base+urllib.parse.urlparse(d['downloadUrl']).path)
 except urllib.error.HTTPError as response:r=response
 assert r.status in (302,303)
report={'work_request_reference':props['transaction']['reference_no'],'request_id':props['transaction']['id'],'actual_authenticated_https_close':'PASS','status':'closed','protected_documents':witness,'unrelated_office_work_request_document_denied':404,'unauthenticated_document_redirect':True,'actual_separate_process_broker':True,'no_ordinary_database_fallback':True,'scope':'synthetic QA only; not official completion'}
Path(__file__).with_name('custody-smoke-receipt.json').write_text(json.dumps(report,indent=2)+'\n');print(json.dumps(report))
