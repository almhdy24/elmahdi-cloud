import {hex,tag,identity,appRoot,historyRow,safeTarget,cleanup,scopeRun,smoke,mask} from './flows.mjs'
import {seed,application,scopes,serverScopes} from './seed.mjs'
import {client,resolve} from './client.mjs'
const $=id=>document.getElementById(id)
const v=id=>$(id).value.trim()
const pretty=value=>JSON.stringify(value,null,2)
const put=(id,value)=>$(id).textContent=value
const options=(id,items)=>$(id).replaceChildren(...items.map(x=>new Option(x,x)))
const fields='owner public server access web install fp'.split(' ')
const read=ids=>Object.fromEntries(ids.map(id=>[id,v(id)]))
const fill=data=>Object.entries(data).forEach(([id,value])=>$(id).value=value)
const ask=message=>{if(!confirm(message)) throw Error('Cancelled')}
const device=()=>fill({install:hex(),fp:hex()})
const target=()=>({...read(['base','project','app','mode']),env:v('mode')==='Production'?'prod':'test'})
const credentials=()=>({...read(fields),password:$('password').value})
const {catalog,allowed}=await (await fetch('/catalog')).json()
const journal=[],history=[],runs=[],requests=[]
const profiles=()=>[localStorage,sessionStorage].flatMap(storage=>Object.keys(storage)
  .filter(k=>k.startsWith('ecLab:')).map(k=>JSON.parse(storage.getItem(k))))
const profileKey=()=> 'ecLab:'+identity(target())+':'+v('profile')
const listProfiles=()=>options('profiles',['Choose…',...profiles().filter(p=>identity(p.target)===identity(target())).map(p=>p.name)])
function save(){
  const k=profileKey()
  const store=$('remember').checked?localStorage:sessionStorage
  store.setItem(k,JSON.stringify({target:target(),name:v('profile'),data:read(fields)}))
  ;(store===localStorage?sessionStorage:localStorage).removeItem(k)
  listProfiles()
}
function clear(){
  for(const id of [...fields,'password','otp','recipient','installation','ticket','kid']) $(id).value=''
  for(const id of ['unlock','write','remember','remote','withMail']) $(id).checked=false
  device()
  $('danger').hidden=v('mode')!=='Production'
  document.querySelector('header').classList.toggle('production',!$('danger').hidden)
  put('badge',v('mode')+' · '+v('app'))
  listProfiles()
  refreshSaved()
  template()
  show('Target changed. Choose a profile or enter credentials.')
  put('status','Credentials cleared')
}
function bases(){
  options('base',allowed.filter(u=>u.startsWith('http:')===(v('mode')==='Local')))
  clear()
}
$('mode').onchange=bases
for(const id of ['base','project','app']) $(id).onchange=clear
for(const id of ['project','app']) $(id).oninput=clear
$('profiles').onchange=()=>{
  const p=profiles().find(p=>identity(p.target)===identity(target())&&p.name===v('profiles'))
  if(!p)return
  fill({...p.data,profile:p.name,password:'',otp:''})
  $('remember').checked=!!localStorage.getItem(profileKey())
  put('status','Loaded '+p.name)
}
function show(data){
  const a=$('download')
  if(a.href) URL.revokeObjectURL(a.href)
  a.hidden=true
  if(data?.body?.binary){
    const bytes=Uint8Array.from(atob(data.body.binary),s=>s.charCodeAt(0))
    a.href=URL.createObjectURL(new Blob([bytes]))
    a.hidden=false
    data={...data,body:{bytes:bytes.length}}
  }
  put('response',pretty(data))
}
function entry(title,detail,fail=false){
  const el=document.createElement('details'),summary=document.createElement('summary')
  summary.textContent=title
  if(fail) summary.className='fail'
  el.append(summary)
  if(detail){
    const pre=document.createElement('pre')
    pre.dir='auto'
    pre.textContent=detail
    el.append(pre)
  }
  $('log').prepend(el)
  if($('log').childElementCount>200) $('log').lastChild.remove()
}
const skip=msg=>entry(msg,null,msg.includes('failed'))
function report(row,q,key,res,ok,opts){
  history.push(historyRow(row,key,res))
  const {session,...visible}=res
  if(session){$('owner').value=session;save()}
  if(row.base==='O'&&['logout','logout-all'].includes(row.path)&&ok){$('owner').value='';save()}
  if(!opts.temporary&&row.base==='O'&&['issue','rotate','application'].includes(row.path)&&res.body.secret){
    $(res.body.secret.startsWith('ecs_')?'server':'public').value=res.body.secret
    save()
  }
  if(['auth/register','auth/login','auth/refresh'].includes(row.path)&&res.body.access&&!batch){
    $('access').value=res.body.access
    save()
  }
  if(row.path==='view'&&res.status===200){
    const {apps,projects,email_settings}=res.body
    options('apps',[...new Set(['waraqatak-lab','waraqatak','waraqatak-admin',...apps.map(a=>a.slug)])])
    options('projects',[...new Set(projects.map(a=>a.project))])
    if(email_settings) put('rate','Mail '+(email_settings.find(a=>a.app===q.app)?.per_minute??6)+'/min · daily '+apps.find(a=>a.slug===q.app)?.mail_daily)
  }
  const title=(ok?'PASS ':'FAIL ')+row.base+'/'+row.path+' · '+res.status+' · '+res.ms+' ms'+(opts.expect?' · expected '+opts.expect.join('/'):'')
  put('status',title)
  if(opts.temporary && visible.body.secret) show({...visible,body:{secret:'Temporary key hidden'}})
  else show(visible)
  // Keep free-form payloads out of the persistent/exportable log. Details are transient.
  const privateValues=[...fields.map(v),$('password').value,q.body.password,q.body.secret,q.body.code,session,key].filter(x=>typeof x==='string'&&x.length>5)
  const scrub=text=>privateValues.reduce((s,secret)=>s.replaceAll(secret,'[hidden]'),text.replace(/ec[ps]_[0-9a-f]{64}/g,mask))
  const redact=(name,value)=>/password|secret|otp|token|access|refresh|cookie|signature|installation|fingerprint|binary|payload|^code$/i.test(name)?
    '[hidden]':typeof value==='string'?scrub(value):value
  entry(title,JSON.stringify({method:q.method,fields:q.body,upload:q.file?.name,response:visible},redact,2).slice(0,16000),!ok)
}
async function post(url,q,headers={}){
  const r=await fetch(url,{method:'POST',credentials:'omit',headers:{...headers,'Content-Type':'application/json'},body:JSON.stringify(q)})
  const result=await r.json()
  if(result.error) throw Error(result.error)
  return result
}
let batch=false
function authorize(q,row){
  if(['mail','auth/request-reset','auth/request-verification'].includes(row.path)){
    q.recipient=v('recipient')
    if(!q.recipient||q.recipient!==(row.path==='mail'?q.body.to:q.body.email)) throw Error('Enter the matching email recipient')
    ask('Send email only to '+q.recipient+'?')
    q.mailConfirmed=true
  }
  if(row.path==='push-send'&&!q.body.dry_run){
    q.installation=v('installation')
    ask('Send only to installation '+q.installation+'?')
  }
  if(q.mode==='Production'){
    q.unlock=$('unlock').checked
    q.write=$('write').checked
    if(q.write&&q.method!=='OPTIONS') q.confirm=prompt('Production · type '+q.app+' for '+row.path)
  }
  if(!batch && q.method!=='OPTIONS'&&!['view','login','health','sessions','config','flags','notices','/','/api/v1/health'].includes(row.path))
    ask(q.mode+' · '+q.project+'/'+q.app+' · '+row.path+' '+(q.body.op||'')+'?')
}
function on(id,fn,bulk=false){
  $(id).onclick=async()=>{
    const c=target()
    try{
      $('controls').disabled=true
      batch=bulk
      if(bulk) safeTarget(c)
      if(!/^[a-z][a-z0-9-]{1,39}$/.test(c.project)||!/^[a-z][a-z0-9-]{1,39}$/.test(c.app))
        throw Error('Use lowercase project and app IDs')
      const active=credentials()
      for(const profile of profiles()){
        if(identity(profile.target)!==identity(c) && ['public','server','access'].some(k=>active[k]&&active[k]===profile.data[k]))
          throw Error('Credential belongs to another saved target')
        if(active.owner && active.owner===profile.data.owner && profile.target.base!==c.base)
          throw Error('Session belongs to another origin')
      }
      const call=client(c,catalog,active,(q,h)=>post('/proxy',q,h),authorize,report)
      await fn(call,c)
    }catch(e){put('status',e instanceof SyntaxError?'Check JSON fields':e.message)}
    finally{$('controls').disabled=false;batch=false}
  }
}
on('add',async()=>{
  ask('Trust this origin with credentials you explicitly enter there? '+v('custom'))
  const r=await post('/add',{base:v('custom')})
  allowed.splice(0,allowed.length,...r.allowed)
  bases()
  if([...$('base').options].some(o=>o.value===v('custom'))) $('base').value=v('custom')
  clear()
})
on('login',async call=>{await call('owner/login',{otp:v('otp')});$('otp').value=''})
on('inspect',call=>call('owner/view',{section:'apps'}))
on('newDevice',device)
on('save',()=>{save();put('status','Profile saved')})
$('forget').onclick=()=>{
  if(!confirm('Forget all Lab profiles and discard cleanup records?'))return
  for(const store of [sessionStorage,localStorage]) for(const k of Object.keys(store)) if(k.startsWith('ecLab:')) store.removeItem(k)
  sessionStorage.removeItem('quickLab.app')
  location.reload()
}
on('seed',async(call,c)=>{ask('Create missing local test environment and waraqatak-lab?');await seed(c,call)},true)
const issue=(call,c,kind,scopes)=>call('owner/issue',{app:c.app,kind,scopes})
on('makeServer',(call,c)=>issue(call,c,'server',serverScopes))
on('keys',call=>call('owner/view',{section:'keys'}))
const words=id=>v(id).split(/[\s,]+/).filter(Boolean)
$('kind').onchange=()=>$('scope').value=(v('kind')==='public'?scopes.filter(s=>!['mail.send','licenses.manage'].includes(s)):serverScopes).join(' ')
$('kind').onchange()
on('issue',(call,c)=>issue(call,c,v('kind'),words('scope')))
for(const action of ['revoke','rotate']) on(action,call=>call('owner/'+action,{key_id:v('kid')}))
on('verify',call=>call('config',{},{kind:v('kind'),expect:[+v('expect')]}))
on('run',async(call,c)=>{
  ask('Use isolated '+c.app+'? Creates test data, keys, retained telemetry and licenses. Keep this tab open for cleanup.')
  if(!v('public')||!v('server')||!v('owner')||!v('password')) throw Error('Enter both keys, owner session and password')
  const start=history.length
  await smoke({...c,remote:$('remote').checked,ai:v('ai'),mail:$('withMail').checked?mail():null},call,journal,skip)
  try{await scopeRun(c,call,journal,catalog,skip)}catch(e){entry(e.message,null,true)}
  runs.push(history.slice(start))
  put('status','Run finished · '+journal.length+' cleanup tasks. Check report.')
},true)
on('scopes',async(call,c)=>{ask('Issue, rotate and revoke temporary scope keys?');await scopeRun(c,call,journal,catalog,skip)},true)
on('clean',async(call,c)=>{
  ask('Remove tracked test data for '+c.app+'?')
  await cleanup(c,journal,call)
  put('status',journal.length+' cleanup tasks remain across targets')
},true)
on('one',call=>call('events',{events:words('events').slice(0,1)}))
on('bulk',call=>call('events',{events:words('events')}))
on('cap',async call=>{
  ask('Consume today’s remaining distinct event names on this test app?')
  const names=Array.from({length:41},(_,i)=>'lab_limit_'+i)
  for(let i=0;i<41;i+=20){
    const r=await call('events',{events:names.slice(i,i+20)},{expect:[200,429]})
    if(r.status===429){put('status','Distinct-name probe · '+r.body.code);break}
  }
},true)
on('report',(call,c)=>call('owner/view',{section:'analytics',report:{app:c.app}}))
on('usage',call=>call('owner/view',{section:'analytics'}))
on('crash',call=>call('crash',{message:'lab-synthetic',stack:'lab-example:1',version:'1.0'}))
const mail=()=>({request_id:tag(),to:v('recipient'),subject:v('subject'),text:v('message')})
on('preview',()=>show(mail()))
on('sendMail',call=>call('mail',mail()))
on('delivery',call=>call('owner/view',{section:'email'}))
on('feedback',async call=>{$('ticket').value=(await call('feedback/send',{message:v('message')})).body.id||''})
on('tickets',call=>call('owner/feedback-list'))
on('reply',call=>call('owner/feedback-reply',{id:v('ticket'),body:v('message'),notify:false}))
on('mine',call=>call('feedback/mine'))
on('register',call=>call('push/register',{token:tag()+hex(),platform:'android'}))
on('devices',(call,c)=>call('owner/push-devices',{app:c.app}))
for(const id of ['dryPush','push']) on(id,(call,c)=>call('owner/push-send',{app:c.app,title:v('subject'),body:v('message'),dry_run:id==='dryPush',audience:{type:'installation',installation:v('installation')}},{installation:v('installation')}))
on('inbox',call=>call('notices'))
const group=r=>r.base==='O'?'Owner':r.base==='A'?r.path.split('/')[0]:'Health & callbacks'
options('service',[...new Set(catalog.map(group))])
function routes(){
  options('route',catalog.filter(r=>group(r)===v('service')).map(r=>r.path))
  template()
}
function template(){
  const r=catalog.find(r=>r.path===v('route')&&group(r)===v('service'))
  if(!r)return
  const c=target(),root=appRoot(c)
  const prefix={A:root,E:root.split('/apps/')[0]+'/',O:'/api/v1/owner/',Root:''}[r.base]
  const samples={
    'database/{collection}':{op:'list',limit:10},storage:{op:'list'},objects:{op:'list'},'app-storage':{op:'list',backend:'local'},
    login:{otp:''},view:{section:'overview'},application:application(c.app),
    create:{name:'Lab test',description:''},issue:{app:c.app,kind:v('kind'),scopes:words('scope')},
    revoke:{key_id:v('kid')},rotate:{key_id:v('kid')},
    collection:{name:'lab-notes',target:c.app,schema:{title:'string'}},
    document:{collection:'lab-notes',target:c.app,op:'list'},
    file:{target:c.app,op:'list'},user:{target:c.app,op:'disconnect',id:''},
    draft:{draft:[{key:'lab_flag',type:'boolean',default:false,rules:[]}]},
    publish:{reason:'lab-test'},rollback:{reason:'lab-test',revision:1},
    'trial-settings':{app:c.app,enabled:true,days:1,features:['pro']},
    'license-policy':{guards:[]},'backup-stats':{app:c.app},
    'backup-settings':{app:c.app,enabled:true,max_bytes:4096,versions:2,user_quota:8192,app_quota:65536},
    'feedback/send':{message:v('message')},'feedback/attach':{ticket:v('ticket')},'feedback-get':{id:v('ticket')},'feedback-delete':{id:v('ticket')},
    'feedback-update':{id:v('ticket'),status:'open',labels:[],note:''},
    'push-devices':{app:c.app},'push/register':{platform:'android',token:tag()+hex()},
    'push/topics':{subscribe:['lab_test']},'push/preferences':{enabled:true},
    'auth/register':{email:tag()+'@example.invalid',password:'',device:tag()},
    'auth/login':{email:'',password:'',device:tag()},'auth/profile':{name:tag()},
    'auth/request-reset':{email:v('recipient')},'auth/request-verification':{email:v('recipient')},
    'licenses/admin/users-search':{search:'lab-'},events:{events:words('events')},mail:mail(),
    crash:{version:'1.0',message:'lab-example'},'feedback-reply':{id:v('ticket'),body:v('message'),notify:false},
    'licenses/admin/issue':{label:tag(),mode:'device',features:['pro'],seats:1,days:1},
    'licenses/redeem':{code:'',name:tag()},ai:{route:v('ai'),prompt:'lab-test. Reply OK'},
    'push-send':{app:c.app,title:v('subject'),body:v('message'),dry_run:true,audience:{type:'installation',installation:v('installation')}}
  }
  fill({path:prefix+r.path.replace('{app}',c.app).replace('{collection}','lab-notes'),headers:'{}',
    method:r.methods.split('/').at(-1),which:['T','S'].includes(r.auth)?'server':'public',body:pretty(samples[r.path]||(/^licenses\/admin\/(get|invite|events|revoke|cancel)$/.test(r.path)?{id:''}:{})),file:''})
  put('hint',[r.auth,r.scope,r.input,'→ '+r.output,r.source].join(' · '))
}
$('service').onchange=routes
$('route').onchange=template
function prepare(body){
  $('service').value='Owner'
  routes()
  $('route').value='application'
  template()
  $('body').value=pretty(body)
  $('builder').open=true
  $('builder').scrollIntoView()
}
on('newApp',(_,c)=>prepare(application(c.app)))
on('limits',async(call,c)=>{
  const a=(await call('owner/view',{section:'apps'})).body.apps.find(a=>a.slug===c.app)
  if(!a) throw Error('App missing')
  const data=Object.fromEntries(Object.keys(application(c.app)).map(k=>[k,a[k]]))
  prepare({...data,app:c.app,edit:true,enabled:!!a.enabled,share_auth:!!a.share_auth,share_data:!!a.share_data,allowed_backends:a.allowed_backends})
})
async function send(call){
  const f=$('file').files[0]
  let file
  if(f){
    if(f.size>16*1024*1024) throw Error('Lab upload cap is 16 MiB')
    file={name:f.name,data:(await new Promise((resolve,reject)=>{
      const reader=new FileReader()
      reader.onload=()=>resolve(reader.result)
      reader.onerror=()=>reject(Error('Cannot read file'))
      reader.readAsDataURL(f)
    })).split(',')[1]}
  }
  return call(v('path'),JSON.parse(v('body')),{method:v('method'),headers:JSON.parse(v('headers')),
    kind:v('which'),file,installation:v('installation'),raw:$('body').value})
}
on('send',send)
on('clearFile',()=>$('file').value='')
on('burst',async(call,c)=>{
  const row=resolve(c,catalog,v('path')).row
  if(!['events','config','flags','ai','database/{collection}'].includes(row.path)||
    row.path==='database/{collection}'&&JSON.parse(v('body')).op!=='list') throw Error('Use events, config, flags, AI or a database list')
  ask('Repeat three times? AI can incur charges.')
  for(let i=0;i<3;i++) if((await send(call)).status===429) break
},true)
function refreshSaved(){
  options('saved',requests.map((x,i)=>x.id===identity(target())?(i+1)+' '+x.data.method+' '+x.data.path.split('?')[0]:null).filter(Boolean))
}
on('saveReq',()=>{
  requests.push({id:identity(target()),data:read(['method','path','headers','body','which'])})
  refreshSaved()
  put('status','Saved in this tab until reload')
})
on('loadReq',()=>{
  const r=requests[parseInt(v('saved'))-1]
  if(r?.id===identity(target())) fill({...r.data,file:''})
})
on('curl',async(_,c)=>{
  const {row,path}=resolve(c,catalog,v('path'))
  if(c.mode==='Production'||['notify','push-send','mail','auth/request-reset','auth/request-verification','feedback-reply'].includes(row.path))
    throw Error('Use confirmed Lab actions for delivery and production')
  const quote=s=>"'"+String(s).replaceAll("'","'\\''")+"'"
  const owner=row.base==='O'
  const headers=owner?{'X-Cloud-Console':'1',Origin:c.mode==='Local'?'http://127.0.0.1:8787':'https://panel.almhdy24.com',Cookie:(c.mode==='Local'?'ec_preview':'__Host-ec')+'=<SESSION>'}:
    row.base==='A'?{'X-Project-Key':'<APP_KEY>'}:{}
  const body=JSON.parse(v('body'))
  if(owner)Object.assign(body,{project:c.project,env:c.env})
  Object.assign(headers,JSON.parse(v('headers')))
  const clean=(k,x)=>/secret|token|password|otp|code|key|authorization|signature|refresh|fingerprint/i.test(k)?'<REDACTED>':x
  let text='curl -X '+v('method')+' '+quote(c.base+path.split('?')[0])
  for(const [name,val] of Object.entries(headers)) text+=' -H '+quote(name+': '+clean(name,val))
  if(v('method')==='POST'){
    if($('file').files.length){
      text+=' -F '+quote('file=@<FILE>')
      for(const [k,val] of Object.entries(body)) text+=' --form-string '+quote(k+'='+clean(k,val))
    }else text+=' --json '+quote(JSON.stringify(body,clean))
  }
  await navigator.clipboard.writeText(text.replace(/ec[ps]_[a-f0-9]{64}|[a-f0-9]{64}/gi,'<REDACTED>'))
  put('status','Copied template. Supply credentials, query and version manually.')
})
$('export').onclick=()=>{
  const a=document.createElement('a')
  a.href=URL.createObjectURL(new Blob([pretty(history)],{type:'application/json'}))
  a.download='lab-history.json'
  a.click()
  setTimeout(()=>URL.revokeObjectURL(a.href),1000)
}
$('diff').onclick=()=>{
  if(runs.length<2)return put('comparison','Complete two runs in this tab first.')
  const [a,b]=runs.slice(-2)
  put('comparison',Array.from({length:Math.max(a.length,b.length)},(_,i)=>{
    const line=x=>x?x.route+' '+x.status+' ('+x.ms+' ms)':'—'
    return line(a[i])+' → '+line(b[i])
  }).join('\n'))
}
routes()
bases()
