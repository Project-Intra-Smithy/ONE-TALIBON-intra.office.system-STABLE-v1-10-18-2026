"""Additive supported HTTPS planning/communications scenarios, never seed official authority."""
import base64,hashlib,hmac,http.cookiejar,json,struct,time,urllib.request,urllib.parse,urllib.error,uuid
from html.parser import HTMLParser
from pathlib import Path
base='https://devtestportal.talibonbohol.com';private=Path('C:/Users/arane/.codex/private/one-talibon')
creds=json.loads((private/'pilot-office-credentials.json').read_text())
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
