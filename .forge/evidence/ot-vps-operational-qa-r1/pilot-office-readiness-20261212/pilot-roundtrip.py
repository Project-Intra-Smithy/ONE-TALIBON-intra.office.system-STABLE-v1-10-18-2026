"""One bounded synthetic pilot request using real HTTPS password/MFA sessions."""
from pathlib import Path
exec(compile(Path(__file__).with_name('pilot-https-session.py').read_text(), 'https-session-helper', 'exec'))
creds=json.loads((private/'pilot-office-credentials.json').read_text())
receipt=Path(__file__).with_name('pilot-roundtrip-receipt.json')
state=json.loads(receipt.read_text()) if receipt.exists() else {'stages':[]}
def save(): receipt.write_text(json.dumps(state,indent=2)+'\n')
p=Session('planning'); e=Session('engineering')
state['password_and_totp_https_sessions']=True
state['users']=[creds[k]['username'] for k in ('planning','engineering')]
if 'transaction_id' not in state:
 r=p.create('/transactions',{'transaction_type':'internal_request','request_category':'Other','request_type':'General Request','action_required':'For Information','title':'[UAT PILOT] Planning-Engineering round trip 20261212','description':'Synthetic pilot workflow only; no official request, approval or signature. Planning sends to Engineering, receives return, then resubmits for receiving-office closure.','priority':'normal','target_department_id':3})
 state['transaction_id']=int(urllib.parse.urlparse(r.headers['Location']).path.rsplit('/',1)[-1]);save()
path='/transactions/'+str(state['transaction_id'])
def snapshot(label):
 props=p.props(path);t=props['transaction']
 state['stages'].append({'label':label,'status':t['status'],'current_department_id':t['current_department_id'],'events':t.get('events',[]),'planning_dashboard':p.props('/dashboard'),'engineering_dashboard':e.props('/dashboard')});save()
 return props
if not state['stages']:snapshot('submitted')
sequence=[('assign','engineering',{'action':'assign','assigned_employee_id':3,'remarks':'Synthetic pilot receiving head assignment.'}),('review','engineering',{'action':'mark_review','remarks':'Synthetic engineering review.'}),('return','engineering',{'action':'return_origin','remarks':'Synthetic return to Planning for clarification.'}),('forward','planning',{'action':'forward','target_department_id':3,'remarks':'Synthetic clarification supplied; resubmitted to Engineering.'}),('reassign','engineering',{'action':'assign','assigned_employee_id':3,'remarks':'Synthetic receiving-office reassignment.'}),('review_again','engineering',{'action':'mark_review','remarks':'Synthetic clarification review complete.'}),('close','engineering',{'action':'close','remarks':'Synthetic pilot receiving-office completion only; no official approval or signature.'})]
for label,key,data in sequence:
 if label in [s['label'] for s in state['stages']]:continue
 actor=p if key=='planning' else e
 actor.create(path+'/transition',data);snapshot(label)
props=p.props(path);assert props['transaction']['status']=='closed'
before=len(props['transaction'].get('events',[]));r=e.send(path+'/transition',{'action':'close','remarks':'Synthetic duplicate close denial check.'});state['duplicate_close_status']=r.status;assert r.status in (403,422,409)
assert len(p.props(path)['transaction'].get('events',[]))==before
state['engineering_final']=e.props(path)
state['planning_notifications']=json.loads(p.send('/notifications/feed').read())
state['engineering_notifications']=json.loads(e.send('/notifications/feed').read())
state['evidence']=props.get('evidence');state['result']='HTTPS_ROUND_TRIP_CLOSED';save()
p.logout();e.logout();state['logout_verified']=True;save()
print(json.dumps({'result':state['result'],'transaction_id':state['transaction_id'],'stages':[(s['label'],s['status']) for s in state['stages']],'duplicate_close_status':state['duplicate_close_status'],'receipt':str(receipt)}))
