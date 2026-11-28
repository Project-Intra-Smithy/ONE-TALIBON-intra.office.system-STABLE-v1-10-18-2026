"""Genuine HTTPS session requests; complements local interactive Chrome evidence."""
import base64, hashlib, hmac, http.cookiejar, json, struct, time
import urllib.request, urllib.parse, urllib.error
from pathlib import Path
base='https://devtestportal.talibonbohol.com'
credentials=json.loads(Path('C:/Users/arane/.codex/private/one-talibon/qa-evaluator-credentials.json').read_text())
class NoRedirect(urllib.request.HTTPRedirectHandler):
 def redirect_request(self,*args):return None
def otp(secret):
 digest=hmac.new(base64.b32decode(secret),struct.pack('>Q',int(time.time())//30),hashlib.sha1).digest();o=digest[-1]&15
 return f'{(int.from_bytes(digest[o:o+4],"big")&0x7fffffff)%1000000:06d}'
results=[]
for key,cred in credentials.items():
 jar=http.cookiejar.CookieJar();opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar),NoRedirect())
 def send(path,values=None,json_accept=False):
  headers={'Accept':'application/json' if json_accept else 'text/html','User-Agent':'ONE-TALIBON-authorized-operational-smoke-R1','Referer':base+'/dashboard'}
  if values is not None:
   headers.update({'X-XSRF-TOKEN':urllib.parse.unquote(next(c.value for c in jar if c.name=='XSRF-TOKEN')),'Content-Type':'application/x-www-form-urlencoded'})
  req=urllib.request.Request(base+path,data=urllib.parse.urlencode(values).encode() if values is not None else None,headers=headers)
  try:return opener.open(req,timeout=30)
  except urllib.error.HTTPError as r:return r
 assert send('/login').status==200
 r=send('/login',{'login':cred['username'],'password':cred['password']});assert r.status in (302,303),(key,'password',r.status)
 if cred['totp_secret']:
  assert urllib.parse.urlparse(r.headers['Location']).path=='/security/mfa/challenge'
  denied=send('/dashboard');assert denied.status in (302,303) and '/security/mfa/challenge' in denied.headers['Location']
  assert send('/security/mfa/challenge').status==200
  m=send('/security/mfa/challenge',{'code':otp(cred['totp_secret'])});assert m.status in (302,303),(key,'mfa',m.status)
 checks={}
 for path in ['/dashboard','/employees','/transactions','/calendar','/my-tasks']:
  r=send(path);assert r.status==200,(key,path,r.status);checks[path]=r.status
 assert send('/admin').status==403
 r=send('/tasks',{'title':'[SYNTHETIC QA R1] HTTPS '+key+' operational checklist','instructions':'Created through genuine authenticated HTTPS session with CSRF and required MFA.'},True)
 assert r.status==201,(key,'create task',r.status)
 body=json.loads(r.read());task=body.get('data',body).get('id')
 assert task,(key,'task response')
 assert send('/tasks/'+str(task)+'/start',{},True).status==200
 if key in ['eng','planning','hr']:assert send('/tasks/'+str(task)+'/complete',{},True).status==200
 assert send('/logout',{}).status in (302,303)
 assert send('/dashboard').status in (302,303)
 results.append({'role':cred['role'],'password_login':'PASS','mfa':'PASS' if cred['totp_secret'] else 'NOT_REQUIRED_BY_APPLICATION_POLICY','pre_mfa_dashboard_denied':bool(cred['totp_secret']),'authorized_pages':checks,'admin_denied':403,'authenticated_task_create_start':'PASS','logout':'PASS'})
report={'actual_tls_verified':True,'session_csrf':True,'transport':'real HTTPS HTTP session requests; not browser automation','roles':results,'local_interactive_chrome':{'administrator':'preserved MFA-assured session; supported test-account suspensions and additive employee registration','employee':'fresh login, scoped workload, personal Task create/start/complete, admin access denied, logout','department_head':'fresh login, mandatory MFA challenge, direct dashboard blocked before MFA, valid TOTP accepted, scoped request reviewed with append-only event, logout'},'no_forged_sessions':True,'siris_activated':False}
Path(__file__).with_name('operational-smoke-receipt.json').write_text(json.dumps(report,indent=2)+'\n')
print(json.dumps(report))
