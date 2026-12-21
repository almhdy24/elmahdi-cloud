export const hex=()=>Array.from(crypto.getRandomValues(new Uint8Array(32)),x=>x.toString(16).padStart(2,'0')).join('')
export const tag=()=>'lab-'+hex().slice(0,14)
export const mask=value=>value?.length>6?value.slice(0,4)+'…'+value.slice(-2):'—'
export const appRoot=c=>'/api/v1/projects/'+c.project+'/envs/'+c.env+'/apps/'+c.app+'/'
export const identity=c=>JSON.stringify([c.mode,c.base,c.project,c.env,c.app])
export function safeTarget(c){
  if(c.env!=='test'||!['Local','Test'].includes(c.mode)) throw Error('Test or Local only')
}
export function historyRow(row,key,result){
  // Only canonical catalog constants and numbers leave the page.
  return {at:new Date().toISOString(),route:row.base+'/'+row.path,key:mask(key),
    status:Number(result.status),ms:Number(result.ms)}
}
export async function cleanup(c,journal,call){
  safeTarget(c)
  for(const item of [...journal].reverse()){
    if(item.target!==identity(c)) continue
    try{
      const r=await call(...item.args)
      if(r.status===200) journal.splice(journal.indexOf(item),1)
    }catch{ /* Keep the exact operation available for retry. */ }
  }
}
export async function smoke(c,call,journal,skip){
  safeTarget(c)
  const id=tag(), headers={'X-Installation-Key':hex(),'X-Hardware-Fingerprint':hex()}
  const common={headers,bearer:''}
  const server={...common,kind:'server'}
  let account
  const undo=(...args)=>{
    const item={target:identity(c),args}
    journal.push(item)
    return ()=>journal.splice(journal.indexOf(item),1)
  }
  const step=async(path,body={},opts={})=>{
    const res=await call(path,body,{...common,...opts})
    if(!(opts.expect||[200,201]).includes(res.status)) throw Error('Unexpected status')
    return res.body
  }
  async function group(name,fn){
    try{await fn()}catch{skip(name+' failed or missing prerequisite. See response.')}
  }
  const view=(section,extra={})=>step('owner/view',{section,...extra})
  const info=await view('apps')
  const app=info.apps.find(a=>a.slug===c.app)
  if(!app||app.share_auth||app.share_data) throw Error('Select a dedicated app without sharing')
  for(const path of ['config','flags','notices']) await group(path,()=>step(path))
  await group('Events',async()=>{
    await step('events',{events:['lab_open']})
    await step('events',{events:['lab_open','lab_test']})
    await step('events',{events:Array(26).fill('lab_open')},{expect:[422]})
    await view('analytics',{report:{app:c.app}})
  })
  await group('Crash',async()=>{
    await step('crash',{message:'lab-synthetic',stack:'lab-example:1',version:'1.0'})
    await view('analytics')
  })
  await group('Identity and backup',async()=>{
    await step('auth/me',{},{expect:[401]})
    const password=hex()
    account=await step('auth/register',{email:id+'@example.invalid',password,device:id,name:id})
    const auth={...common,bearer:account.access}
    undo('auth/delete-account',{password},auth)
    await step('auth/me',{},auth)
    await step('auth/profile',{name:id+' tester'},auth)
    await step('auth/sessions',{},auth)
    const limits=await step('backup/list',{},auth)
    if(!limits.limits?.enabled) return skip('Backup disabled')
    const data=new TextEncoder().encode(id)
    const checksum=Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',data)),v=>v.toString(16).padStart(2,'0')).join('')
    await step('backup/put',{name:id,checksum,payload:btoa(id)},auth)
    undo('backup/delete',{name:id},auth)
    await step('backup/get',{name:id},auth)
  })
  await group('Database',async()=>{
    const name='lab-notes',path='database/'+name
    const db=body=>step(path,body,server)
    await step('owner/collection',{name,target:c.app,schema:{title:'string'}},{expect:[200,409]})
    const row=await db({op:'create',data:{title:id}})
    const del={op:'delete',id:row.id,revision:row.revision}
    undo(path,del,server)
    await db({op:'get',id:row.id})
    const edit=await db({...del,op:'edit',data:{title:id+'-edited'}})
    del.revision=edit.revision
    const page=await db({op:'list',limit:1})
    await db({op:'list',after:page.next||'',limit:1})
    await db({op:'list',field:'title',equals:id+'-edited'})
    await db({op:'changes',after:0})
    await step(path,{op:'list',limit:21},{...server,expect:[422]})
  })
  for(const backend of ['local','r2']){
    if(backend==='r2'&&!c.remote){skip('R2 disabled in Lab');continue}
    await group(backend,async()=>{
      const path='app-storage'
      const row=await step(path,{backend},{...server,file:{name:id+'.txt',data:btoa(id)}})
      undo(path,{backend,op:'delete',id:row.id},server)
      await step(path,{backend,op:'list'},server)
      await step(path,{backend,op:'download',id:row.id},server)
      if(backend==='local'&&!info.selected?.services?.includes('require_storage')){
        const link=await step('storage',{op:'link',id:row.id},server)
        await step('files/'+row.id+link.query)
      }
      if(backend==='local') for(const [data,status] of [[btoa('\0'.repeat(512)),415],[btoa('x'.repeat(1048577)),413]]){
        await step(path,{backend},{...server,file:{name:id+'.bin',data},expect:[status]})
      }
    })
  }
  await group('Feedback',async()=>{
    const ticket=await step('feedback/send',{message:id,kind:'bug'})
    undo('owner/feedback-delete',{id:ticket.id})
    await step('owner/feedback-list',{})
    await group('Attachment',async()=>{
      await step('feedback/attach',{ticket:ticket.id},{file:{name:id+'.txt',data:btoa(id)}})
      const detail=await step('owner/feedback-get',{id:ticket.id})
      const file=detail.ticket.files[0]
      await step(appRoot(c).split('/apps/')[0]+'/feedback-files/'+file.id+'/'+c.app+file.query)
    })
    await step('owner/feedback-reply',{id:ticket.id,body:id+' reply',notify:false})
    const mine=await step('feedback/mine')
    if(!JSON.stringify(mine.tickets).includes(id+' reply')) throw Error('Reply missing')
  })
  await group('Push',async()=>{
    const token=id+hex()
    await step('push/register',{token,platform:'android'})
    undo('push/unregister',{token},common)
    await step('push/topics',{subscribe:['lab_test']})
    await step('push/preferences',{enabled:true})
    const devices=await step('owner/push-devices',{app:c.app})
    const matches=devices.devices?.filter(d=>d.token_tail===token.slice(-6))
    if(matches?.length!==1) throw Error('Cannot identify device')
    const installation=matches[0].installation
    await step('owner/push-send',{app:c.app,dry_run:true,audience:{type:'installation',installation}},{installation})
  })
  await group('Trial',async()=>{
    const trial=await step('licenses/trial/status')
    if(trial.state!=='eligible') return skip('Trial '+trial.state)
    if(!account?.access) return skip('Trial needs the disposable account for cleanup')
    const started=await step('licenses/trial/start',{},{bearer:account.access})
    if(started.created) undo('licenses/admin/trial-reset',{subject:account.id},server)
  })
  await group('License',async()=>{
    const path='licenses/admin/'
    const issued=await step(path+'issue',{label:id,mode:'device',features:['pro'],hardware:'required',days:1,seats:1},server)
    const ref={id:issued.license.id}
    const done=undo(path+'revoke',ref,server)
    await step('licenses/redeem',{code:issued.code,name:id})
    const access=await step('licenses/check')
    if(!access.active) throw Error('Activation missing')
    const details=await step(path+'get',ref,server)
    const seat=details.license.devices[0].id
    await step(path+'release',{...ref,seat},server)
    const next=await step(path+'invite',ref,server)
    await step('licenses/redeem',{code:next.code,name:id+'-second'},{headers:{
      'X-Installation-Key':hex(),'X-Hardware-Fingerprint':hex()}})
    await step(path+'revoke',ref,server)
    done()
    await step(path+'events',ref,server)
  })
  if(c.mail) await group('Mail',()=>step('mail',c.mail,server))
  else skip('No email selected')
  await group('Mail status',()=>view('email'))
  if(c.ai) await group('AI',()=>step('ai',{prompt:'lab-test. Reply OK',route:c.ai},server))
  else skip('No AI route selected')
  skip('Push is preview only. Use the single-installation controls for delivery.')
  await group('Usage',()=>view('overview'))
}

// Diff the key list because issue/rotate return only a secret. Never guess an ID.
export async function scopeRun(c,call,journal,rows,skip){
  safeTarget(c)
  const list=async()=> (await call('owner/view',{section:'keys'})).body.keys
  let before=await list()
  async function issue(scope,old){
    const path=old?'owner/rotate':'owner/issue'
    const r=await call(path,old?{key_id:old.id}:{app:c.app,kind:'public',scopes:[scope]},{temporary:true})
    if(!r.body.secret) throw Error('Cannot issue scope probe')
    const after=await list()
    const fresh=after.filter(k=>!before.some(b=>b.id===k.id)&&!k.revoked&&k.app===c.app&&k.kind==='public')
    if(fresh.length!==1) throw Error('Ambiguous key list. Inspect active keys manually.')
    before=after
    const id=fresh[0].id
    const item={target:identity(c),args:['owner/revoke',{key_id:id}]}
    journal.push(item)
    if(old) journal.splice(journal.indexOf(old.item),1)
    return {id,key:r.body.secret,item}
  }
  const first=await issue('config.read')
  await call('config',{},{key:first.key,expect:[200]})
  const second=await issue('config.read',first)
  await call('config',{},{key:first.key,expect:[403]})
  await call('config',{},{key:second.key,expect:[200]})
  const flags=await issue('flags.read')
  for(const row of rows.filter(r=>r.base==='A'&&r.auth!=='signed')){
    if(['mail','auth/request-reset','auth/request-verification'].includes(row.path)){
      skip(row.path+' requires a confirmed recipient')
      continue
    }
    const key=row.path==='config'?flags.key:second.key
    const path=row.path.replace('{collection}','lab-notes')
    const r=await call(path,{},{key,expect:[403],code:'denied'})
    if(r.status===429){skip('Rate limited. Retry next minute.');break}
    if(['storage','objects','app-storage','database/lab-notes'].includes(path))
      await call(path,{op:'list'},{key,expect:[403],code:'denied'})
  }
  for(const [probe,path] of [[flags,'flags'],[second,'config']]){
    const res=await call(...probe.item.args)
    if(res.status===200) journal.splice(journal.indexOf(probe.item),1)
    await call(path,{},{key:probe.key,expect:[403]})
  }
}
