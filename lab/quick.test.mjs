import test from 'node:test'
import assert from 'node:assert/strict'
import {once} from 'node:events'
import {diagnostics,base,parseConfig,project,roundTrip,sendCheck} from './public/checks.mjs'
import {client} from './public/client.mjs'
import {hex} from './public/flows.mjs'
import lib from './server.js'

const cfg={kind:'elmahdi-cloud-app-config',version:1,project:'waraqatak',environment:'test',app:'waraqatak-admin',
  api_base:base+'/api/v1/',platform:'web',client_id:'https://example.invalid',
  public_key:'ecp_'+hex(),generated_at:new Date().toISOString(),services:['database'],scopes:['documents.read']}
const parse=overrides=>parseConfig(JSON.stringify({...cfg,...overrides}))
test('remote config stays on the expected host, with the exact environment and web origin',()=>{
  assert.equal(parse().web,cfg.client_id)
  assert.equal(parse().mode,'Test')
  assert.equal(parse({environment:'prod'}).mode,'Production')
  assert.equal(parse({server:'ecs_'+hex()}).server,'')
  for(const bad of [{api_base:'https://example.invalid/api/v1/'},{environment:'local'},
    {public_key:'ecs_'+hex()},{version:2},{app:'bad/id'}]) assert.throws(()=>parse(bad))
  assert.equal(project({project:cfg.project,app:cfg.app,env:'test',server:'ecs_'+hex()}).base,base)
})
test('default page and all quick assets are served without the owner interface',async t=>{
  const s=lib.start(0)
  t.after(()=>s.close())
  await once(s,'listening')
  const root='http://127.0.0.1:'+s.address().port
  const html=await (await fetch(root)).text()
  assert.match(html,/Test my app/)
  assert.doesNotMatch(html,/id="(owner|password|otp|seed)"/)
  for(const name of ['quick.mjs','client.mjs','checks.mjs','flows.mjs','style.css','advanced']){
    const res=await fetch(root+'/'+name)
    assert.equal(res.status,200)
    const text=await res.text()
    if(name==='quick.mjs') for(const [,id] of text.matchAll(/(?:\$|val|status|task)\('([a-zA-Z]+)'/g))
      assert(html.includes('id="'+id+'"'),id)
  }
})
test('file upload and byte check use only the chosen app server key, then remove the new ID',async()=>{
  const config=parse(),server='ecs_'+hex(),id=hex().slice(0,32)
  let file
  const ops=[]
  const call=client(config,lib.catalog,{server},async(q,h)=>{
    lib.guard(q,new Set(lib.presets))
    assert.equal(q.path,'/api/v1/projects/waraqatak/envs/test/apps/waraqatak-admin/app-storage')
    assert.deepEqual(h,{'X-Project-Key':server})
    ops.push(q.body.op||'upload')
    if(q.file) file=q.file
    else assert.equal(q.body.id,id)
    assert.equal(q.body.backend,'r2')
    return {status:200,body:q.file?{id,backend:'r2'}:{binary:file.data}}
  },()=>{},()=>{})
  const result=await roundTrip(async(p,b,o)=>(await call(p,b,{...o,kind:'server'})).body,'file',{backend:'r2'})
  assert.match(result,/verified/)
  assert.deepEqual(ops,['upload','download','delete'])
})
test('document cleanup uses returned revision even if readback is wrong',async()=>{
  const id=hex().slice(0,32),data={title:'lab-test'}
  for(const mismatch of [false,true]){
    const ops=[]
    const action=roundTrip(async(path,b)=>{
      assert.equal(path,'database/notes')
      ops.push(b.op)
      if(b.op==='create') return {id,revision:1}
      if(b.op==='get') return {documents:[{id,data:mismatch?{}:data}]}
      assert.deepEqual(b,{op:'delete',id,revision:1})
    },'document',{data})
    if(mismatch)await assert.rejects(action,/differ/)
    else assert.match(await action,/verified/)
    assert.deepEqual(ops,['create','get','delete'])
  }
})
test('inbox receipt requires the exact code sent to the typed address',async()=>{
  let code
  const check=await sendCheck(async(path,b)=>{
    assert.equal(path,'mail')
    assert.equal(b.to,'user@example.invalid')
    code=b.text.match(/\d{6}/)[0]
    return {id:'accepted'}
  },'user@example.invalid')
  assert.equal(check('000000'),false)
  assert.equal(check(code),true)
  await assert.rejects(sendCheck(()=>assert.fail(),'a@example.invalid,b@example.invalid'),/address/)
})
test('config-only Test export distinguishes granted scopes from enabled services',()=>{
  const target=parse({app:'waraqatak-lab',client_id:'waraqatak-lab',platform:'other',
    services:['config'],scopes:['config.read','documents.write','files.read','auth.start','ai.use']})
  const hint=diagnostics(target)
  for(const item of ['Authentication','Storage','Database','Licenses','mail.send'])assert(hint.includes(item))
  assert.equal(target.web,'')
  assert.equal(target.env,'test')
  assert(!hint.includes(target.publicKey))
})
test('network diagnostics distinguish lookup, TLS, connect and response without echoing upstream data',()=>{
  for(const [code,stage,part] of [['EAI_AGAIN','','DNS'],['CERT_HAS_EXPIRED','','TLS'],
    ['ABORT_ERR','connecting to the API','connecting'],['ABORT_ERR','waiting for the API response','waiting for the API response']]){
    const message=lib.networkFailure({code,message:cfg.public_key},stage)
    assert(message.includes(part))
    assert(!message.includes('write may have completed'))
    assert(!message.includes(cfg.public_key))
  }
})
