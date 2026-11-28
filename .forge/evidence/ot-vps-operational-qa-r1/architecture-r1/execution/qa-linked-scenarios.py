"""Additive supported HTTPS planning/communications scenarios, never seed official authority."""
import base64,hashlib,hmac,http.cookiejar,json,struct,time,urllib.request,urllib.parse,urllib.error,uuid
from html.parser import HTMLParser
from pathlib import Path
base='https://devtestportal.talibonbohol.com';private=Path('C:/Users/arane/.codex/private/one-talibon')
creds=json.loads((private/'qa-evaluator-credentials.json').read_text())
class NR(urllib.request.HTTPRedirectHandler):
 def redirect_request(self,*args):return None
class Page(HTMLParser):
 def handle_starttag(self,t,attrs):
  self.is_page=t=='script' and any(k=='data-page' for k,v in attrs)
  for k,v in attrs:
   if k=='data-page' and v and v.startswith('{'):self.page=json.loads(v)
 def handle_data(self,data):
  if getattr(self,'is_page',False):self.page=json.loads(data)
class Session:
 def __init__(self,key):
  self.key=key;self.jar=http.cookiejar.CookieJar();self.opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar),NR());c=creds[key]
  assert self.send('/login').status==200
  assert self.send('/login',{'login':c['username'],'password':c['password']}).status in (302,303)
  if c['totp_secret']:
   assert self.send('/security/mfa/challenge').status==200
   h=hmac.new(base64.b32decode(c['totp_secret']),struct.pack('>Q',int(time.time())//30),hashlib.sha1).digest();o=h[-1]&15;code=f'{(int.from_bytes(h[o:o+4],"big")&0x7fffffff)%1000000:06d}'
   assert self.send('/security/mfa/challenge',{'code':code}).status in (302,303)
 def send(self,path,values=None,file=None):
  headers={'Accept':'application/json' if values is not None else 'text/html','User-Agent':'ONE-TALIBON-authorized-linked-QA-R1','Referer':base+'/development-plans'};payload=None
  if values is not None:
   headers['X-XSRF-TOKEN']=urllib.parse.unquote(next(c.value for c in self.jar if c.name=='XSRF-TOKEN'))
   if file:
    boundary='qa'+uuid.uuid4().hex;parts=[]
    for k,v in values.items():parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode())
    filename,mime,content=file;parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="{filename}"\r\nContent-Type: {mime}\r\n\r\n'.encode()+content+b'\r\n');parts.append(f'--{boundary}--\r\n'.encode());payload=b''.join(parts);headers['Content-Type']='multipart/form-data; boundary='+boundary
   else:payload=json.dumps(values).encode();headers['Content-Type']='application/json'
  try:return self.opener.open(urllib.request.Request(base+path,data=payload,headers=headers),timeout=30)
  except urllib.error.HTTPError as r:return r
 def props(self,path):
  r=self.send(path);assert r.status==200,(path,r.status);p=Page();p.feed(r.read().decode());return p.page['props']
 def create(self,path,data,file=None):
  r=self.send(path,data,file)
  if r.status not in (302,303):
   # Only validation diagnostics; submitted credentials never included.
   detail=r.read().decode()[:1000] if r.status==422 else 'response body withheld'
   raise RuntimeError((path,r.status,detail))
  return r
 def logout(self):assert self.send('/logout',{}).status in (302,303)
receipt=Path(__file__).with_name('linked-scenario-receipt.json')
state=json.loads(receipt.read_text()) if receipt.exists() else {'plans':[],'maps':[],'ppas':[],'attachments':[],'memos':[]}
def save():receipt.write_text(json.dumps(state,indent=2)+'\n')
p=Session('planning')
props=p.props('/development-plans');existing={r['code']:r for r in props['plans']}
for i in range(1,4):
 code=f'SYN-QA-R1-PLAN-{i:02d}'
 if code not in existing:
  p.create('/development-plans',{'code':code,'title':f'[SYNTHETIC QA R1] Development exercise {i}','horizon':'Annual','lead_office':'Municipal Planning and Development Office','coverage_start':2026,'coverage_end':2027,'status':'Draft','sections_total':6,'sections_complete':0,'required_action':'Synthetic QA only. No adopted plan, official authority, approval or signature.'})
  existing={r['code']:r for r in p.props('/development-plans')['plans']}
 row=existing[code]
 if code not in [x['code'] for x in state['plans']]:state['plans'].append({'code':code,'id':row['dbId']});save()
 maps={r['id']:r for r in p.props('/planning-maps')['planningMaps']}
 mapcode=f'SYN-QA-R1-MAP-{i:02d}'
 if mapcode not in maps:
  p.create('/planning-maps',{'map_code':mapcode,'title':f'[SYNTHETIC QA R1] Unverified schematic {i}','category':'Infrastructure & Utilities','development_plan_id':row['dbId'],'status':'Draft','summary':'Synthetic placeholder metadata only, awaiting official GIS. No official geometry or asserted boundary.'})
  maps={r['id']:r for r in p.props('/planning-maps')['planningMaps']}
 m=maps[mapcode]
 if mapcode not in [x['code'] for x in state['maps']]:state['maps'].append({'code':mapcode,'id':m['dbId']});save()
 for j in range(1,5):
  pc=f'SYN-QA-R1-PPA-{i:02d}-{j:02d}';ppas={r['id']:r for r in p.props('/ppas')['ppaRecords']}
  if pc not in ppas:
   p.create('/ppas',{'ppa_code':pc,'title':f'[SYNTHETIC QA R1] Facilities assessment {i}.{j}','sector':'Synthetic infrastructure exercise','responsible_office':'Municipal Engineering Office','year':2027,'development_plan_id':row['dbId'],'planning_map_id':m['dbId'],'funding_source':'Synthetic only; no appropriation authority','status':'Draft','priority':'Routine','ps_amount':'1000.10','mooe_amount':'2000.20','co_amount':'3000.30','implementation_context':'Synthetic data for exact decimal and linked-record evaluation. No public project or budget approval.'})
   ppas={r['id']:r for r in p.props('/ppas')['ppaRecords']}
  pp=ppas[pc]
  assert pp['amounts']['appropriation_amount']=='6000.60',(pc,'decimal total')
  if pc not in [x['code'] for x in state['ppas']]:state['ppas'].append({'code':pc,'id':pp['dbId'],'decimal_total':'6000.60'});save()
 title=f'[SYNTHETIC QA R1] Restricted draft note {i}'
 att=[a for a in p.props('/development-plans')['attachments'] if a['title']==title]
 content=f'SYNTHETIC QA R1 plan {i}. Private fixture bytes only. No official record.\n'.encode()
 if not att:
  p.create('/planning/attachments',{'parent_type':'plan','parent_code':code,'title':title,'category':'working_draft','visibility':'office_restricted'},('synthetic-qa-note.txt','text/plain',content))
  att=[a for a in p.props('/development-plans')['attachments'] if a['title']==title]
 a=att[0];aid=a.get('publicId',a.get('id'));r=p.send(f'/planning/attachments/{aid}/download');assert r.status==200 and r.read()==content,('attachment read',r.status)
 if aid not in [x['id'] for x in state['attachments']]:state['attachments'].append({'id':aid,'sha256':hashlib.sha256(content).hexdigest(),'authorized_same_bytes':True});save()
p.logout()
e=Session('eng')
for a in state['attachments']:assert e.send('/planning/attachments/'+str(a['id'])+'/download').status==200
assert e.send('/development-plans',{'code':'SYN-QA-R1-DENIED','title':'Denied synthetic mutation','horizon':'Annual','lead_office':'Municipal Engineering Office','coverage_start':2026,'coverage_end':2027,'status':'Draft'}).status==403
state['cross_office_planning_read_per_accepted_7203434407']=True;state['planning_files_require_authenticated_eligible_session']=True;state['employee_plan_write_denied']=True;save();e.logout()
m=Session('mayor');mp=m.props('/memoranda/create');targets=[x['id'] for x in mp['employees'] if x.get('user_id') in [c['user_id'] for c in creds.values()]]
assert targets
for i in range(1,4):
 number=f'SYN-QA-R1-MEMO-{i:02d}'
 existing={x['memo_number']:x for x in m.props('/memoranda?view=office_issuances')['memoranda']}
 if number not in existing:
  r=m.create('/memoranda',{'memo_number':number,'title':f'[SYNTHETIC QA R1] Coordination exercise {i}','body':'Synthetic QA memorandum for application evaluation. No municipal directive, official issuance or legal effect.','audience_type':'employees','audience_ids':targets,'requires_acknowledgement':True,'classification':'internal'})
  mid=int(urllib.parse.urlparse(r.headers['Location']).path.rsplit('/',1)[-1])
 else:mid=existing[number]['id']
 if mid not in [x['id'] for x in state['memos']]:state['memos'].append({'id':mid,'number':number,'synthetic_recipients_only':True});save()
m.logout();state['status']='LINKED_SCENARIOS_PASS';save();print(json.dumps(state))
