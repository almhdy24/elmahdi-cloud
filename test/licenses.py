"""Uses only the disposable API at 8789. All credentials generated at runtime."""
import sqlite3, requests, subprocess, secrets, time, json, hashlib
from pathlib import Path


root=Path('private/test/cloud')
db=sqlite3.connect(root/'control.sqlite')
start='http://127.0.0.1:8789/api/v1/'
hdr={'Origin':'http://127.0.0.1:8787','X-Cloud-Console':'1'}
s=requests.Session()
password=Path('private/test/LOGIN.txt').read_text().splitlines()[2]
def check(r,status=200):
    result=r.json()
    assert r.status_code==status,(r.url,status,r.status_code,result.get('code'))
    return result
def owner(action,body={},status=200):
    r=s.post(start+'owner/'+action,headers=hdr,json=body)
    if r.status_code==429 and action!='login':
        time.sleep(int(r.headers['Retry-After'])+1)
        r=s.post(start+'owner/'+action,headers=hdr,json=body)
    return check(r,status)
step=db.execute('select step from owner').fetchone()[0]
if int(time.time()/30)<=step: time.sleep((step+1)*30-time.time()+1)
otp=subprocess.check_output(['php','-r',r'require "api.almhdy24.com/vendor/autoload.php"; echo (new PragmaRX\Google2FA\Google2FA())->getCurrentOtp((require "private/test/cloud/owner.php")["secret"]);']).decode()
owner('login',dict(password=password,otp=otp))
assert any(row['current'] for row in owner('sessions')['sessions'])
pr=dict(project='lic-'+secrets.token_hex(3),env='dev')
owner('create',pr|dict(name='QA',type='php'))
def view(section='licenses'):return owner('view',dict(pr,section=section))
def update(action,expected=200,**payload):
    return owner(action,pr|dict(version=view('config')['selected']['version'])|payload,expected)
def settings(on,registration=True):
    update('settings',name='QA',type='php',quota=2,enabled=on,registration=registration,services=['auth','database','storage','licenses'])
settings(True)
key=update('application',password=password,app='tester',platform='android',client='local.example',name='QA',enabled=True,share_auth=True,share_data=True,daily=500,storage_mb=1,mail_daily=0,ai_daily=0,ai_budget=0,scopes=['auth.start','documents.read','files.write','files.read','licenses.use'])['secret']
host=start+'projects/'+pr['project']+'/envs/dev/apps/tester/'
def headers(user='',device='',fp=''):
    return {'X-Project-Key':key,'Authorization':'Bearer '+user,'X-Installation-Key':device,'X-Hardware-Fingerprint':fp}
def call(path,data={},user='',device='',fp='',status=200):
    return check(requests.post(host+path,headers=headers(user,device,fp),json=data),status)
a={'email':'qa-a@example.org','password':secrets.token_hex(16)}
first=call('auth/register',a)
second=call('auth/register',dict(a,email='qa-b@example.org'))
u,b=first['access'],second['access']
one,two,fp,wrong=[secrets.token_hex(32) for i in range(4)]
def issue(mode,**kwargs):
    return update('license',password=password,op='issue',label='Test '+mode,days=30,mode=mode,features=['pro','database','storage'],**kwargs)
def rights(*args):
    return call('licenses/check',{},*args)['active']
def redeem(grant,subject='',device='',hardware='',expected=200):
    return call('licenses/redeem',{'code':grant['secret']},subject,device,hardware,expected)
update('license',403,op='issue')
grant=issue('account',subject=first['id'])
assert 'secret' not in grant and rights(u) and not rights(b) and not rights()
stored=issue('combined',seats=1,hardware='pinned',fingerprint=fp,subject=second['id'])
redeem(stored,'',one,fp,401)
redeem(stored,u,one,fp,403)
redeem(stored,b,one,wrong,403)
redeem(stored,b,one,'',422)
assert redeem(stored,b,one,fp)['active']
redeem(stored,b,one,fp,403)
assert not rights(b,two,fp) and not rights(b,one,wrong) and not rights('',one,fp) and rights(b,one,fp)
print('PASS account, combined, account mismatch, hardware pin, replay')
update('collection',name='notes',schema={'title':'string'})
update('license-policy',password=password,guards=['database','storage'])
call('database/notes',dict(op='list'),b,one,wrong,403)
call('database/notes',dict(op='list'),b,one,fp)
content=b'licensed'
f=check(requests.post(host+'storage',files={'file':('test.txt',content)},headers=headers(b,one,fp)))['id']
assert requests.get(host+'files/'+f).status_code==403
call('storage',dict(op='link',id=f),b,one,fp,403)
assert requests.post(host+'storage',headers=headers(b,one,fp),json={'op':'download','id':f}).content==content
call('storage',dict(op='download',id=f),u,status=404)
backup=update('backup')['digest']
# Model a password change after the snapshot, using only this disposable test account.
project_id=db.execute('select id from projects where project=?',(pr['project'],)).fetchone()[0]
a['password']=secrets.token_hex(16)
digest=subprocess.check_output(['php','-r','echo password_hash(stream_get_contents(STDIN),PASSWORD_DEFAULT);'],input=a['password'].encode()).decode()
with sqlite3.connect(root/(project_id+'.sqlite')) as store:
    store.execute('UPDATE users SET password=? WHERE id=?',(digest,first['id']))
update('license',password=password,op='revoke',id=grant['id'])
assert not rights(u)
seat=next(x for x in view()['licenses'] if x['id']==stored['id'])['devices'][0]['id']
update('license',password=password,op='release',id=stored['id'],seat=seat)
assert not rights(b,one,fp)
update('user',op='disable',id=second['id'])
call('licenses/check',{},b,one,fp,401)
device=issue('device',seats=2,hardware='required')
redeem(device,'',one,'',422)
assert redeem(device,'',one,fp)['active'] and rights('',one,fp)
assert not rights('',one,wrong) and not rights('',one)
added=update('license',password=password,op='invite',id=device['id'])
redeem(added,'',two,fp,409)
assert redeem(added,'',two,wrong)['active']
update('license',409,password=password,op='invite',id=device['id'])
print('PASS protected services, signed-link restrictions, release, revocation, anonymous multi-device limits')
settings(False)
update('restore',password=password,digest=backup)
settings(True,False)
assert not next(user for user in view('auth')['users'] if user['id']==second['id'])['active']
call('auth/register',dict(a,email='blocked@example.org'),status=403)
u=call('auth/login',a)['access']
assert not rights(u) and rights('',one,fp)
print('PASS current password and suspension preserved, registration closed')
meta=db.execute('select id from projects where project=?',(pr['project'],)).fetchone()[0]
for value in (fp,one,wrong,two,added['secret'],stored['secret'],device['secret']):
    assert value.encode() not in (root/'control.sqlite').read_bytes()
assert not any('credential' in row or 'pin' in row or 'code_hash' in row for row in view()['licenses'])
sdk=issue('device',seats=1,hardware='pinned',fingerprint=hashlib.sha256(json.dumps(['ec-hardware-v1',pr['project'],'dev','synthetic'],separators=(',',':')).encode()).hexdigest())
subprocess.run(['dart','run','test/live.dart'],cwd='sdk/dart',input=json.dumps({'project':pr['project'],'key':key,'code':sdk['secret']}),text=True,check=True)
owner('logout')
print('PASS restore cannot resurrect a grant, no raw codes, hardware digests or installation keys persisted')
