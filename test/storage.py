from pathlib import Path
import requests,subprocess,time,secrets,sqlite3
base='http://127.0.0.1:8789/api/v1/'
s=requests.Session()
origin={'Origin':'http://127.0.0.1:8787','X-Cloud-Console':'1'}
def check(r,expect=200):
    assert r.status_code==expect,(r.request.method,r.url.split('?')[0],r.status_code, r.json().get('code','') if 'json' in r.headers.get('content-type','') else 'not json')
    if expect in (204,304):return
    return r.json()
def owner(action,body={},expect=200):
    r=s.post(base+'owner/'+action,headers=origin,json=body)
    if r.status_code==429 and expect!=429 and action!='login':
        time.sleep(int(r.headers.get('Retry-After',60))+1)
        r=s.post(base+'owner/'+action,headers=origin,json=body)
    return check(r,expect)
assert requests.get(base+'health').ok
assert requests.post(base+'pay/licenses/activate').status_code==404
assert requests.post(base+'owner/view',json={}).status_code==403
owner('view',{},401)
db=sqlite3.connect('private/test/cloud/control.sqlite')
step=db.execute('select step from owner').fetchone()[0]
if int(time.time()/30)<=step:time.sleep((step+1)*30-time.time()+1)
password=Path('private/test/LOGIN.txt').read_text().splitlines()[2]
otp=subprocess.check_output(['php','-r',r'require "api.almhdy24.com/vendor/autoload.php"; echo (new PragmaRX\Google2FA\Google2FA())->getCurrentOtp((require "private/test/cloud/owner.php")["secret"]);']).decode()
login={'password':password,'otp':otp,'remember':True}
owner('login',login)
owner('login',login,403)

pr={'project':'sandbox','env':'dev'}
def view(section='apps'):return owner('view',dict(pr,section=section))
def change(a,expect=200,**body):
    return owner(a,dict(pr,version=view()['selected']['version'],**body),expect)
if not db.execute("select 1 from projects where project='sandbox' and env='dev'").fetchone():
    owner('create',dict(pr,name='Sandbox',type='web'))
change('settings',name='Sandbox',type='web',enabled=True,quota=2,services=['config','auth','database','storage','licenses'])
host=base+'projects/sandbox/envs/dev/apps/store/'
scopes=['auth.start','files.read','files.write','objects.read','objects.write']
def setup(allowed,default,**extra):
    values=dict(app='store',name='Storage',platform='android',client='org.example.store',enabled=True,
        edit=any(a['slug']=='store' for a in view()['apps']),share_auth=True,share_data=True,scopes=scopes,
        daily=200,local_mb=1,storage_mb=2,ai_daily=0,ai_budget=0,mail_daily=0,allowed_backends=allowed,default_storage=default)
    values.update(extra)
    return change('application',password=password,**values)
result=setup(['local','r2'],'local')
key=result.get('secret') or change('issue',password=password,kind='public',app='store',scopes=scopes)['secret']
h={'X-Project-Key':key}
def register():
    return check(requests.post(host+'auth/register',headers=h,json={'email':secrets.token_hex(8)+'@example.org','password':secrets.token_hex(10)}))['access']
token,other=register(),register()
def call(op,backend=None,status=200,subject=token,path='app-storage',**extra):
    body=dict(op=op,**extra)
    if backend is not None:body['backend']=backend
    headers={**h,'Authorization':'Bearer '+subject}
    if op=='upload':
        r=requests.post(host+path,headers=headers,data=body,files={'file':('test.txt',b'A'*600000)})
    else:r=requests.post(host+path,headers=headers,json=body)
    return check(r,status)
assert call('list')['backend']=='local'
assert call('list','r2')['backend']=='r2'
call('list','invalid',422)
file=call('upload')
assert file['backend']=='local'
id=file['id']
assert call('upload',status=409)['code']=='quota'
assert not call('list',subject=other)['files']
call('delete',subject=other,status=404,id=id)
assert owner('view',dict(pr,section='storage',target='store'))['local_usage']['bytes']==600000
link=call('link',id=id)
url=host+'files/'+id+link['query']
assert requests.get(url).status_code==200
setup(['local','r2'],'r2')
assert call('list')['backend']=='r2'
assert call('upload',status=503)['code']=='connector_disabled'
assert call('list','local')['files'][0]['id']==id
assert call('list',path='storage')['files'][0]['id']==id
setup(['r2'],'r2')
call('list','local',403)
call('list',status=403,path='storage')
assert requests.get(url).status_code==403
setup(['local'],'local')
call('list','r2',403)
call('list',status=403,path='objects')
call('delete',id=id)
assert not owner('view',dict(pr,section='storage',target='store'))['local_usage']['bytes']
change('revoke',key_id=next(k['id'] for k in view('keys')['keys'] if k['app']=='store' and not k['revoked']))
owner('logout')
print('PASS storage policy, old routes, backend overrides, no fallback, ownership, quota, attribution, signed downloads')
