import http.cookiejar,json,urllib.request,urllib.parse,urllib.error
from pathlib import Path
credentials=json.loads(Path('C:/Users/arane/.codex/private/one-talibon/fresh-admin-access-20261212.json').read_text())
base='https://devtestportal.talibonbohol.com'
class NoRedirect(urllib.request.HTTPRedirectHandler):
 def redirect_request(self,*args):return None
jar=http.cookiejar.CookieJar();opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar),NoRedirect())
def send(path,values=None):
 headers={'Accept':'text/html','User-Agent':'ONE-TALIBON-authorized-fresh-admin-verification'}
 if values is not None:
  headers['X-XSRF-TOKEN']=urllib.parse.unquote(next(c.value for c in jar if c.name=='XSRF-TOKEN'));headers['Content-Type']='application/x-www-form-urlencoded'
 try:return opener.open(urllib.request.Request(base+path,data=urllib.parse.urlencode(values).encode() if values is not None else None,headers=headers),timeout=30)
 except urllib.error.HTTPError as response:return response
assert send('/login').status==200
r=send('/login',{'login':credentials['username'],'password':credentials['password']})
assert r.status in (302,303) and urllib.parse.urlparse(r.headers['Location']).path=='/security/mfa/enroll'
assert send('/security/mfa/enroll').status==200
r=send('/admin');assert r.status in (302,303) and urllib.parse.urlparse(r.headers['Location']).path=='/security/mfa/enroll'
assert send('/logout',{}).status in (302,303)
report={'new_admin_actual_verified_https_password_login':'PASS','fresh_mfa_enrollment_page':200,'administration_blocked_until_mfa_enrollment':True,'verification_session_logged_out':True,'no_mfa_spoof_or_disabled_auth':True}
Path(__file__).with_name('fresh-admin-login-receipt.json').write_text(json.dumps(report,indent=2)+'\n');print(json.dumps(report))
