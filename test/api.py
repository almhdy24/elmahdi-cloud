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
print('owner origin, login, replay and legacy removal OK')
pr={'project':'test-'+secrets.token_hex(3),'env':'prod'}
path=base+'projects/'+pr['project']+'/envs/prod/apps/tester/'
owner('create',dict(pr,name='Test',type='web'))
def change(a,expect=200,**args):
    return owner(a,dict(pr,version=owner('view',pr)['selected']['version'],**args),expect)
def settings(on):
    change('settings',name='Test',type='web',enabled=on,quota=2,services=['config','auth','database','storage'])
settings(True)
owner('publish',dict(pr,version=1,reason='stale'),409)
change('draft',draft=[dict(key='hello',type='boolean',default=False,rules=[dict(platform='android',min='2.0',value=True)]),dict(key='schema',type='json',default={})])
change('publish',reason='release one')
change('draft',draft=[])
change('publish',reason='release two')
change('rollback',revision=1,reason='undo')
key=change('application',password=password,app='tester',platform='android',client='local.example',name='QA',enabled=True,share_auth=True,share_data=True,daily=500,storage_mb=1,mail_daily=0,ai_daily=0,ai_budget=0,scopes=['config.read','auth.start','documents.read','documents.write','files.read','files.write'])['secret']
headers={'X-Project-Key':key}
r=requests.get(path+'config?platform=android&version=2.2',headers=headers)
assert check(r)['values']=={'hello':True,'schema':{}}
assert r.json()['status']=={'maintenance':False,'maintenance_message':'','update_required':False,'min_version':''},'config carries the update and maintenance status'
check(requests.get(r.url,headers={**headers,'If-None-Match':r.headers['ETag']}),304)
check(requests.get(base+'projects/sandbox/envs/dev/apps/ios/config',headers=headers),403)
kid=owner('view',dict(pr,section='keys'))['keys'][0]['id']
key=change('rotate',key_id=kid,password=password)['secret']
check(requests.get(path+'config',headers=headers),403)
headers['X-Project-Key']=key
print('versions, ETag, targeting, key rotation, project isolation OK')
def post(url,body,token='',expect=200):
    return check(requests.post(path+url,json=body,headers={**headers,'Authorization':'Bearer '+token}),expect)
def register(x):return post('auth/register',{'email':x+'@example.org','password':secrets.token_hex(16)})
a=register('a')
b=register('b')['access']
u=post('auth/refresh',{'refresh':a['refresh']})['access']
post('auth/refresh',{'refresh':a['refresh']},expect=401)
post('auth/me',{},a['access'],401)
change('collection',name='notes',schema={'title':'string'})
url='database/notes'
post(url,dict(op='create',data={'title':3}),u,422)
doc=post(url,dict(op='create',data={'title':'fresh'}),u)['id']
assert not post(url,dict(op='list'),b)['documents']
assert post(url,dict(op='list',field='title',equals='fresh'),u)['documents'][0]['id']==doc
post(url,dict(op='edit',data={'title':'edit'},id=doc,revision=1),u)
post(url,dict(op='delete',id=doc,revision=1),u,409)
def keyed(body,k,token=u,expect=200):
    return requests.post(path+url,json=body,headers={**headers,'Authorization':'Bearer '+token,'Idempotency-Key':k})
k=secrets.token_hex(8)
one=check(keyed(dict(op='create',data={'title':'once'}),k))
again=keyed(dict(op='create',data={'title':'once'}),k)
assert check(again)['id']==one['id'] and again.headers.get('Idempotent-Replay')=='true','replayed create'
assert len(post(url,dict(op='list',field='title',equals='once'),u)['documents'])==1,'created once'
assert keyed(dict(op='create',data={'title':'other'}),k).json()['code']=='idempotency_mismatch'
assert keyed(dict(op='create',data={'title':'x'}),'short').status_code==422
fk=secrets.token_hex(8)
f1=requests.post(path+'storage',files={'file':('a.txt',b'first')},data={},headers={**headers,'Authorization':'Bearer '+u,'Idempotency-Key':fk})
f2=requests.post(path+'storage',files={'file':('a.txt',b'second')},headers={**headers,'Authorization':'Bearer '+u,'Idempotency-Key':fk})
assert f1.status_code==200 and f2.status_code==409 and f2.json()['code']=='idempotency_mismatch','upload key bound to file content'
assert requests.post(path+'auth/login',json={'email':'a@example.org','password':'x'*9000},headers=headers).status_code==413,'auth body limit'
found=owner('view',dict(pr,section='auth',search='B@EXAMPLE'))
assert [x['email'] for x in found['users']]==['b@example.org'] and found['searched']=='B@EXAMPLE','server-side user search'
assert owner('view',dict(pr,section='auth',search='%'))['users']==[],'wildcards are escaped'
assert len(owner('view',dict(pr,section='auth'))['users'])==2
print('users, refresh rotation, document schema, isolation, conflicts, idempotency, body limits OK')
content=b'Elmahdi test file'
upload=check(requests.post(path+'storage',files={'file':('doc.txt',content)},headers={**headers,'Authorization':'Bearer '+u}))
file=path+'files/'+upload['id']
check(requests.get(file),404)
post('storage',dict(op='link',id=upload['id']),b,404)
link=post('storage',dict(op='link',id=upload['id']),u)['query']
assert requests.get(file+link).content==content
assert requests.get(file+link+'x').status_code==404
digest=change('backup')['digest']
post('storage',dict(op='delete',id=upload['id']),u)
change('restore',409,password=password,digest=digest)
settings(False)
change('restore',password=password,digest=digest)
settings(True)
post('auth/me',{},u,401)
assert owner('view',dict(pr,section='storage'))['files'][0]['id']==upload['id']
owner('logout-all')
owner('view',{},401)
print('private files, signed downloads, pause guard, backup, restore, logout OK')
