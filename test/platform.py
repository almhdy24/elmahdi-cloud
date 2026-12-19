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
scopes=['config.read','auth.start','flags.read','notices.read','events.write','crash.write','objects.read','objects.write','mail.send','ai.use','documents.read','documents.write']
host=base+'projects/sandbox/envs/dev/'
def app(slug,platform,shared=False,origin='',expect=200,enabled=True):
    exists=any(r['slug']==slug for r in view()['apps'])
    r=change('application',expect,password=password,app=slug,platform=platform,client='com.example.'+slug,enabled=enabled,
      edit=exists,origin=origin,share_auth=shared,share_data=False,name=slug,scopes=scopes,daily=3000,storage_mb=5,ai_daily=20,ai_budget=200000,mail_daily=20)
    if expect!=200:return
    if exists and enabled:
        return change('issue',password=password,kind='public',app=slug,scopes=[s for s in scopes if s!='mail.send'])['secret']
    return r.get('secret')
def send(slug,key,path='config',payload=None,status=200,token='',origin='',env='dev'):
    url=host.replace('dev/',env+'/')+('apps/'+slug+'/' if slug else '')+path
    h={'X-Project-Key':key}
    if origin:h['Origin']=origin
    if token:h['Authorization']='Bearer '+token
    return check(requests.request('GET' if payload is None else 'POST',url,headers=h,json=payload),status)
app('bad','android',origin='https://example.org',expect=422)
a=app('android','android',True)
i=app('ios','ios',True)
web='https://example.org'
w=app('web','web',origin=web)
assert len({a,i,w})==3
send('ios',a,status=403)
send('',a,status=404)
send('android',a,origin=web,status=403)
send('web',w,status=403)
send('web',w,origin=web)
change('draft',draft=[dict(key='enabled',type='boolean',default=False,rules=[dict(app='android',value=True)])])
change('publish',reason='app target')
assert send('android',a,'flags')['values']['enabled'] and not send('ios',i,'flags')['values']['enabled']
token=send('android',a,'auth/register',dict(email=secrets.token_hex(5)+'@example.org',password=secrets.token_hex(14)))['access']
send('ios',i,'auth/me',{},token=token)
collection='notes-'+secrets.token_hex(3)
for target in ['android','ios']:
    change('collection',target=target,name=collection,schema={'title':'string'},unique=['title'])
path='database/'+collection
doc=send('android',a,path,dict(op='create',data={'title':'private'}),token=token)
assert not send('ios',i,path,dict(op='list'),token=token)['documents']
send('ios',i,path,dict(op='get',id=doc['id']),404,token)
send('ios',i,path,dict(op='delete',id=doc['id'],revision=1),409,token)
assert send('android',a,path,dict(op='get',id=doc['id']),token=token)['documents'][0]['id']==doc['id']
change('issue',422,password=password,kind='public',scopes=['config.read'])
send('web',w,'auth/me',{},token=token,origin=web,status=401)
send('android',a,'events',dict(events=['open','open','view']))
change('notify',app='ios',title='news',body='demo',days=3)
assert send('ios',i,'notices')['notifications'] and not send('android',a,'notices')['notifications']
assert any(r['metric']=='event.open' for r in view('analytics')['usage'])
send('android',a,'mail',{},403)
send('android',a,'ai',dict(prompt='hello',route='text'),403,token)
import hashlib
kid=db.execute("select id from keys where digest=?",(hashlib.sha256(b'app/android\0'+a.encode()).hexdigest(),)).fetchone()[0]
new=change('rotate',key_id=kid,password=password)['secret']
send('android',new)
send('android',a,status=403)
app('android','android',True,enabled=False)
send('android',new,status=404)
owner('logout')
print('PASS app registration, Web-only origins, scoped keys, rotation, app flags, opt-in auth sharing, private auth, notices, analytics, AI denial, app suspension')
