import test from 'node:test'
import assert from 'node:assert/strict'
import {createServer} from 'node:http'
import {once} from 'node:events'
import {readFileSync} from 'node:fs'
import lib from './server.js'
import {seed} from './public/seed.mjs'
import {resolve} from './public/client.mjs'
import {historyRow,cleanup,smoke,scopeRun,hex,appRoot,identity} from './public/flows.mjs'
const {start,catalog,origin,address,publicIP,guard,presets}=lib
const allowed=new Set(presets)
const c={mode:'Local',base:presets[0],project:'waraqatak',env:'test',app:'waraqatak-lab'}
const prod={...c,mode:'Production',env:'prod',base:presets[1]}
const query=(target,path='config',method='GET',body={})=>({...target,path:appRoot(target)+path,method,body})
const owner=(action,body={})=>({...c,method:'POST',path:'/api/v1/owner/'+action,body:{project:c.project,env:c.env,...body}})
test('origin registry, DNS and reserved networks',async()=>{
  for(const ip of ['0.0.0.0','127.0.0.2','10.2.3.4','100.64.0.1','169.254.169.254','172.31.0.1','192.168.1.1','192.0.0.1','198.18.1.1','224.1.1.1','::1','::ffff:127.0.0.1'])
    assert.equal(publicIP(ip),false)
  for(const url of ['https://[::1]','http://localhost:80','https://name@a.com','https://a.com/path','http://2130706433:8788','http://127.0.0.2:8000','file:///tmp'])
    assert.throws(()=>origin(url))
  const u=origin('https://example.com')
  await assert.rejects(address(u,async()=>[{address:'1.1.1.1'},{address:'10.0.0.1'}]))
  assert.equal(await address(u,async()=>[{address:'1.1.1.1'}]),'1.1.1.1')
  assert.throws(()=>guard({...query(c),base:'http://127.0.0.1:9000'},allowed))
})
test('target and path must agree before dispatch',()=>{
  for(const q of [query({...c,env:'prod'}),query({...c,mode:'Test'}),query({...c,base:presets[1]}),
    {...query(c),app:'different'},owner('view',{env:'prod'}),owner('issue',{app:'different'}),
    query(c,'../config'),query(c,'%2e%2e/config'),query(c,'/evil'),query(c,'config#'),query(c,'config','PUT')])
    assert.throws(()=>guard(q,allowed))
})
test('production blocks reads until unlocked and requires app confirmation per write',()=>{
  assert.throws(()=>guard(query(prod),allowed))
  guard({...query(prod),unlock:true},allowed)
  for(const q of [query(prod,'backup/delete'),query(prod,'feedback/send'),query(prod,'events','POST'),
    query(prod,'licenses/admin-revoke','POST'),query(prod,'storage','POST',{op:'delete'})]){
    assert.throws(()=>guard({...q,unlock:true},allowed))
    assert.throws(()=>guard({...q,unlock:true,write:true,confirm:'another'},allowed))
    guard({...q,unlock:true,write:true,confirm:prod.app},allowed)
  }
})
test('no broadcast, indirect email, continuation or unconfirmed recipient',()=>{
  const installation=hex(),audience={type:'installation',installation}
  for(const q of [owner('notify'),owner('feedback-reply'),owner('feedback-reply',{notify:true}),
    owner('push-send',{app:c.app,audience:{type:'all'}}),{...owner('push-send',{app:c.app,audience,message:'x'}),installation},
    query(c,'mail','POST',{to:'a@example.invalid'}),query(c,'auth/request-reset','POST',{email:'b@example.invalid'})])
    assert.throws(()=>guard(q,allowed))
  guard({...owner('push-send',{app:c.app,audience}),installation},allowed)
  guard({...query(c,'mail','POST',{to:'a@example.invalid'}),recipient:'a@example.invalid',mailConfirmed:true},allowed)
})
test('export projects only numeric results, catalog label and partial key',()=>{
  const key='ecp_'+hex()
  const value=historyRow({base:'A',path:'config'},key,{body:{secret:key},headers:{cookie:key},status:200,ms:10})
  assert.equal(value.key,'ecp_…'+key.slice(-2))
  assert.deepEqual(Object.keys(value),['at','route','key','status','ms'])
  assert(!JSON.stringify(value).includes(key))
})
test('real loopback HTTP proxy refuses cross-origin callers and redirects',async t=>{
  assert.throws(()=>start({host:'0.0.0.0',port:0}))
  assert.throws(()=>start('0.0.0.0'))
  let hits=0
  const key='ecs_'+hex()
  const fake=createServer((req,res)=>{
    hits++
    assert.equal(req.headers['x-project-key'],key)
    assert.equal(req.headers.cookie,undefined)
    res.writeHead(302,{'Set-Cookie':'untrusted=hidden',location:'/forbidden'})
    res.end()
  }).listen(0,'127.0.0.1')
  const server=start(0)
  t.after(()=>{server.close();fake.close()})
  await Promise.all([once(fake,'listening'),once(server,'listening')])
  assert.equal(server.address().address,'127.0.0.1')
  const lab='http://127.0.0.1:'+server.address().port
  const base='http://127.0.0.1:'+fake.address().port
  const send=(url,data,origin=lab)=>fetch(lab+url,{method:'POST',headers:{origin,'content-type':'application/json','X-Project-Key':key,Cookie:'unrelated=1'},body:JSON.stringify(data)})
  const q=query({...c,base})
  assert.equal((await send('/proxy',q)).status,400)
  assert.equal((await send('/add',{base},'https://example.invalid')).status,400)
  assert.equal((await send('/add',{base})).status,200)
  assert.equal((await send('/proxy',{...q,headers:{Host:'somewhere'}})).status,400)
  const result=await (await send('/proxy',q)).json()
  assert.equal(result.status,302)
  assert.equal(result.headers['set-cookie'],undefined)
  assert.equal(hits,1)
  for(const path of ['/','/catalog','/app.mjs','/flows.mjs','/client.mjs','/seed.mjs','/style.css'])
    assert.equal((await fetch(lab+path)).status,200)
  assert.equal((await fetch(lab+'/server.js')).status,400)
})
test('scenario order, isolation, failed cleanup retry and production refusal',async()=>{
  const journal=[],calls=[]
  let ticket,reply,token
  const api=async(path,b={},opts={})=>{
    calls.push(path)
    if(path==='feedback/send') ticket=opts.headers['X-Installation-Key']
    if(path==='feedback/mine') assert.equal(opts.headers['X-Installation-Key'],ticket)
    if(path==='owner/feedback-reply'){assert.equal(b.notify,false);reply=b.body}
    if(path==='push/register') token=b.token
    if(path==='owner/push-send') assert.equal(b.dry_run,true)
    return {status:opts.expect?.[0]||200,body:{apps:[{slug:c.app}],id:'fake',revision:1,access:hex(),
      limits:{enabled:true},state:'eligible',created:true,ticket:{files:[{id:'file',query:'?sig=example'}]},active:true,license:{id:'fake',devices:[{id:'seat'}]},
      devices:[{installation:hex(),token_tail:token?.slice(-6)}],tickets:[reply]}}
  }
  await assert.rejects(smoke(prod,api,journal,()=>{}))
  await assert.rejects(cleanup(prod,journal,api))
  await assert.rejects(seed(prod,api))
  await assert.rejects(scopeRun(prod,api,journal,catalog,()=>{}))
  assert.equal(calls.length,0)
  await smoke(c,api,journal,msg=>assert(!msg.includes('failed'),msg))
  for(const [a,b] of [['auth/register','backup/put'],['feedback/send','owner/feedback-reply'],['owner/feedback-reply','feedback/mine'],['licenses/redeem','licenses/admin/revoke']])
    assert(calls.indexOf(a)>=0&&calls.indexOf(a)<calls.indexOf(b))
  const original=journal.map(i=>i.args[0])
  assert(original.includes('auth/delete-account'))
  assert(original.includes('licenses/admin/trial-reset'))
  const removed=[]
  await cleanup({...c,app:'different'},journal,api)
  assert.equal(journal.length,original.length)
  await cleanup(c,journal,async path=>{removed.push(path);return {status:removed.length===1?503:200}})
  assert.deepEqual(removed,original.reverse())
  assert.equal(journal.length,1)
  assert.equal(journal[0].target,identity(c))
  await cleanup(c,journal,api)
  assert.equal(journal.length,0)
})
test('catalog rows resolve to matching gateway paths and PHP dispatch symbols',()=>{
  const php=name=>readFileSync(new URL('../api.almhdy24.com/app/'+name+'.php',import.meta.url),'utf8')
  const routes=php('Config/Routes'),gateway=php('Controllers/Gateway')
  const sources=['Projects','Owner','FeedbackAdmin','PushAdmin','AppBackup','Identity','Feedback','Push','LicenseAdmin'].map(name=>php('Cloud/'+name)).join('\n')
  const seen=new Set()
  for(const row of catalog){
    const path=({Root:'',O:'/api/v1/owner/',E:appRoot(c).split('/apps/')[0]+'/',A:appRoot(c)})[row.base]+row.path.replace('{app}',c.app).replace('{id}','test').replace('{collection}','lab-notes')
    assert(!seen.has(path));seen.add(path)
    assert.equal(resolve(c,catalog,path).row,row)
    if(row.base==='O')assert(sources.includes("'"+row.path+"'"),row.path)
    if(row.base==='A'){
      const parts=row.path.split('/')
      assert(routes.includes(parts[0]),row.path)
      const symbol=parts[1]==='trial'?parts.slice(1).join('-'):parts.at(-1)
      if(parts.length>1&&!symbol.includes('{'))assert((gateway+sources).includes("'"+symbol+"'"),row.path)
    }
    for(const ref of row.source.split(' ')){
      const [name,line]=ref.split(':')
      assert((name==='G'?gateway:php('Cloud/'+name)).split('\n')[+line-1]?.trim(),ref)
    }
  }
  for(const match of php('Cloud/Projects').matchAll(/case '([^']+)'/g)) assert(seen.has('/api/v1/owner/'+match[1]))
  for(const match of php('Cloud/LicenseAdmin').matchAll(/const (?:READS|WRITES)=\[(.*?)\]/g))
    for(const op of match[1].replaceAll("'","").split(','))assert(seen.has(appRoot(c)+'licenses/admin/'+op))
})
test('issued and verified keys cannot be reused across known environments',()=>{
  const bind=lib.bindings()
  const key='ecp_'+hex()
  bind(c,{base:'O',path:'issue'},{} )({status:200,body:{secret:key}})
  const row={base:'A',auth:'B'},headers={'x-project-key':key}
  assert.throws(()=>bind(prod,row,headers))
  bind(c,row,headers)({status:200,body:{}})
  assert.throws(()=>bind({...c,app:'different'},row,headers))
})
