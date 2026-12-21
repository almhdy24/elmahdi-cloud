import {diagnostics,base,project,parseConfig,roundTrip,sendCheck} from './checks.mjs'
import {hex,tag} from './flows.mjs'
import {client} from './client.mjs'

const $=id=>document.getElementById(id)
const val=id=>$(id).value.trim()
const ids=['project','app','env','web','publicKey','server']
const session='quickLab.app'
const {catalog}=await (await fetch('/catalog')).json()
const routes=catalog.filter(r=>r.base==='A'&&r.auth!=='signed')
let services=null,active,device,receipt,access=''
function status(id,text,state=''){
  $(id).textContent=text
  $(id).dataset.state=state
}
function badge(){
  const prod=val('env')==='prod'
  document.querySelector('header').classList.toggle('production',prod)
  $('danger').hidden=!prod
  $('badge').textContent=prod?'PRODUCTION':'Remote · Test'
  $('summary').textContent='api.almhdy24.com · '+val('project')+' / '+val('app')
}
function populate(config){
  services=config.services
  for(const id of ids)$(id).value=config[id]
  $('manual').open=false
  $('raw').value=''
  $('file').value=''
  badge()
  status('error','App loaded. Check the target above before continuing.')
}
function importFile(raw){
  try{populate(parseConfig(raw))}
  catch(e){
    for(const id of ['publicKey','server','web'])$(id).value=''
    status('error',e.message,'error')
  }
}
$('file').onchange=async()=>{
  const file=$('file').files[0]
  if(!file)return
  if(file.size>65536)return status('error','Choose the small app config JSON.','error')
  try{importFile(await file.text())}catch{status('error','Cannot read this file.','error')}
}
$('parse').onclick=()=>importFile(val('raw'))
for(const id of ['project','app','env'])$(id).oninput=()=>{
  services=null
  for(const k of ['server','publicKey','web'])$(k).value=''
  badge()
  status('error','Target changed. Enter keys for this target.')
}
function activate(config,installation=hex()){
  active=config
  device=installation
  access=''
  receipt=null
  $('setup').hidden=true
  $('tests').hidden=false
  $('receipt').hidden=true
  $('unlock').checked=$('write').checked=false
  for(const o of document.querySelectorAll('output'))o.textContent=''
  for(const id of ['to','code','pass','email','alias'])$(id).value=''
  status('guidance',diagnostics(config))
  $('backend').value=''
  $('sample').value='{"title":"lab-example"}'
  $('collection').value='notes'
  $('route').value='config'
  example()
  badge()
  sessionStorage.setItem(session,JSON.stringify({config,installation}))
}
$('use').onclick=()=>{
  try{
    if(val('raw'))throw Error('Select Use JSON first.')
    const config=project({services,...Object.fromEntries(ids.map(id=>[id,val(id)]))})
    activate(config)
  }catch(e){status('error',e.message,'error')}
}
$('change').onclick=()=>{
  $('setup').hidden=false
  $('tests').hidden=true
  $('manual').open=true
  access=''
  receipt=null
  sessionStorage.removeItem(session)
}
$('forget').onclick=()=>{
  sessionStorage.removeItem(session)
  for(const input of document.querySelectorAll('input,textarea'))input.value=''
  location.replace('/')
}
function confirmAction(message){
  if(!confirm(message))throw Error('Cancelled.')
}
function authorize(q,row){
  const read=q.method==='GET'||['list','get','changes','download','link'].includes(q.body.op)&&
    ['database/{collection}','storage','objects','app-storage'].includes(row.path)
  if(active.env==='prod'){
    q.unlock=$('unlock').checked
    q.write=$('write').checked
    if(!q.unlock)throw Error('Production locked. Unlock reads first.')
    if(!read){
      if(!q.write)throw Error('Production is read-only.')
      q.confirm=prompt('Production · '+row.path+' '+(q.body.op||'')+' · Type '+active.app+' to proceed')
      if(q.confirm!==active.app)throw Error('Cancelled.')
    }
  }
  if(['mail','auth/request-reset','auth/request-verification'].includes(row.path)){
    q.recipient=val('to')
    if(!q.recipient||q.recipient!==(row.path==='mail'?q.body.to:q.body.email))
      throw Error('Enter the matching address in Your inbox.')
    confirmAction('Send one real email to '+q.recipient+'?')
    q.mailConfirmed=true
  }
}
async function post(q,headers){
  const r=await fetch('/proxy',{method:'POST',credentials:'omit',headers:{...headers,'Content-Type':'application/json'},body:JSON.stringify(q)}).catch(()=>{throw Error('Cannot reach the Lab on this phone. Check that node lab/server.js is running.')})
  const res=await r.json()
  if(res.error)throw Error(res.error)
  if(res.status!==200&&res.status!==201||res.body?.ok===false){
    const code=res.body?.code||'Unexpected API response'
    const hint=({
      denied:'Check app key, environment and scope.',
      disabled:'Check that the environment and the requested service are enabled under Project settings → Services.',
      auth_required:'Enable Authentication in this environment.',
      unknown_project:'Check project and environment IDs.',
      unknown_app:'Check the app ID and environment.',
      unauthorized:'Use a server app key or sign in to the app.',
      connector_disabled:'The remote provider is disabled or missing.',
      unknown_collection:'Use an existing collection in this app.',
      invalid_document:'Match every field and type in the existing collection.',
      unknown_route:'Enter the AI route alias from your project.',
      backend_denied:'This app does not allow the selected storage.',
      origin:'Check the registered web origin.',
      daily_limit:'Daily quota reached.',
      too_many:'Wait before retrying.'
    })[code]
    throw Error(res.status+' · '+code+' '+(hint||''))
  }
  return res
}
function caller(){
  const {app,env,mode,project,publicKey,web,server}=active
  const transport=client({app,env,mode,project,base},routes,
    {public:publicKey,server,web,install:device,fp:device,access},post,authorize,()=>{})
  return async(path,body={},options={})=>{
    const kind=options.kind||(server?'server':'public')
    if(kind==='public'&&!publicKey)throw Error('Import the app config or paste a public key.')
    if(kind==='server'&&!server)throw Error('Add the server app key for this request.')
    if(!server&&!access&&/^(app-storage|database\/|ai)/.test(path))throw Error('Sign in to an app account below or enter a server app key.')
    const res=await transport(path,body,{...options,kind,bearer:kind==='server'?'':access})
    if(res.body?.binary===undefined&&res.body?.ok!==true)throw Error('Expected an Elmahdi Cloud API response.')
    return res.body
  }
}
function task(id,output,fn){
  $(id).onclick=async()=>{
    $('controls').disabled=true
    status(output,'Checking…')
    try{status(output,await fn(caller(),text=>status(output,text)),'ok')}
    catch(e){status(output,e instanceof SyntaxError?'Check the JSON.':e.message,'error')}
    finally{$('controls').disabled=false}
  }
}
task('connect','connectionResult',async call=>{
  const kind=active.publicKey?'public':'server'
  const result=await call('config',{},{kind})
  return 'Connected · '+kind+' key accepted for config.read · revision '+result.revision
})
task('mail','mailResult',async call=>{
  receipt=null
  $('receipt').hidden=true
  receipt=await sendCheck(call,val('to'))
  $('code').value=''
  $('receipt').hidden=false
  return 'API accepted the message. Check your inbox and spam folder, then enter the six-digit code.'
})
$('to').oninput=()=>{receipt=null;$('receipt').hidden=true;status('mailResult','')}
$('verify').onclick=()=>{
  if(!receipt?.(val('code')))return status('mailResult','Code does not match the latest message.','error')
  status('mailResult','Confirmed · You received the test message at '+val('to')+'.','ok')
  receipt=null
  $('receipt').hidden=true
}
for(const [id,kind] of [['storage','file'],['docs','document']]){
  task(id,id+'Result',(call,progress)=>{
    const options=kind==='file'?{backend:val('backend')}:{collection:val('collection'),data:JSON.parse(val('sample'))}
    confirmAction('Create one test '+kind+' in '+active.app+', verify its contents and delete only that item?')
    return roundTrip(call,kind,options,progress)
  })
}
task('ai','aiResult',async call=>{
  if(!val('alias'))throw Error('Enter your configured route name.')
  confirmAction('Use one paid AI request on '+val('alias')+'?')
  const res=await call('ai',{route:val('alias'),prompt:'Reply with a short greeting to confirm this connection.'})
  if(!res.text?.trim())throw Error('No reply from this route.')
  return res.route+' · '+res.text
})
task('signIn','authResult',async call=>{
  try{
    const res=await call('auth/login',{email:val('email'),password:$('pass').value,device:'lab-phone'},{kind:'public'})
    access=res.access
    return 'App account signed in for this page.'
  }finally{$('pass').value=''}
})
for(const r of routes.filter(r=>r.path!=='mail'))$('route').add(new Option(r.path,r.path))
function example(){
  const r=routes.find(x=>x.path===val('route'))
  $('hint').textContent=r.scope+' · '+r.input
  $('payloadLabel').hidden=r.methods==='GET'
  $('key').value=r.auth==='S'||(['B','T'].includes(r.auth)&&active?.server&&!active.publicKey)?'server':'public'
  const examples={events:{events:['lab_test']},crash:{message:'lab-test',version:'1.0'},
    'feedback/send':{message:tag()},'push/register':{platform:'android',token:tag()+hex()},
    'database/{collection}':{op:'list',limit:1},'app-storage':{op:'list'},storage:{op:'list'},objects:{op:'list'},
    ai:{route:val('alias'),prompt:'Reply OK.'}}
  $('body').value=JSON.stringify(examples[r.path]||{},null,2)
}
$('route').onchange=example
task('send','otherResult',async call=>{
  const path=val('route').replace('{collection}',val('collection'))
  const body=JSON.parse(val('body'))
  confirmAction('Call '+path+' on '+active.app+'? Changes can be permanent.')
  const result=await call(path,body,{kind:val('key')})
  return JSON.stringify(result,(k,v)=>/secret|password|refresh|access|token|binary|payload/i.test(k)?'[hidden]':v,2).slice(0,8000)
})
badge()
try{
  const saved=JSON.parse(sessionStorage.getItem(session))
  if(saved){const config=project(saved.config);populate(config);activate(config,saved.installation)}
}catch{sessionStorage.removeItem(session)}
