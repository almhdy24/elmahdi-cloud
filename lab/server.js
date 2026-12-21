'use strict'
const http = require('node:http')
const https = require('node:https')
const dns = require('node:dns/promises')
const fs = require('node:fs')
const {createHash} = require('node:crypto')
const net = require('node:net')

const presets = ['http://127.0.0.1:8788','https://api.almhdy24.com']
const catalog = fs.readFileSync(__dirname+'/../docs/LAB_PLAN.md','utf8').split('\n')
  .filter(line=>/^\|(GET|POST)/.test(line)).flatMap(line=>{
    const [,methods,base,paths,auth,scope,input,output,source] = line.split('|')
    return paths.split(',').map(path=>({methods,base,path,auth,scope,input,output,source}))
  })
const assets = Object.fromEntries(['quick.html','quick.mjs','checks.mjs','index.html','style.css','app.mjs','flows.mjs','seed.mjs','client.mjs'].map(name=>[
  '/'+name,()=>fs.readFileSync(__dirname+'/public/'+name)
]))
function check(ok,reason='Invalid request') {
  if (!ok) throw Object.assign(new Error(reason),{safe:true})
}
function origin(raw) {
  const u = new URL(raw)
  check(raw===u.origin && !u.username && !u.password)
  check(u.hostname==='127.0.0.1' ? u.protocol==='http:' && u.port :
    u.protocol==='https:' && /^[a-z0-9.-]+$/.test(u.hostname) && u.hostname.includes('.'))
  return u
}
function publicIP(ip) {
  if (!net.isIPv4(ip)) return false
  const [a,b,c]=ip.split('.').map(Number)
  return a>0 && a<224 && ![10,127].includes(a) &&
    !(a===100 && b>=64 && b<=127 || a===169 && b===254 || a===172 && b>=16 && b<=31 ||
      a===192 && (b===168 || b===0 || b===88 && c===99) ||
      a===198 && (b===18 || b===19 || b===51 && c===100) || a===203 && b===0 && c===113)
}
async function address(u,lookup=dns.lookup) {
  if (u.hostname==='127.0.0.1') return u.hostname
  const rows=await lookup(u.hostname,{family:4,all:true})
  check(rows.length && rows.every(r=>publicIP(r.address)),'Blocked address')
  return rows[0].address
}
const slug=/^[a-z][a-z0-9-]{1,39}$/
const reads=['view','health','sessions','disk','trash-list','feedback-list','feedback-export','backup-stats','push-list','push-devices']
function guard(q,allowed) {
  const {base,mode,project,env,app,path,method,body:b}=q
  check(allowed.has(base),'Add this origin first')
  const local=origin(base).hostname==='127.0.0.1'
  check(typeof mode==='string' && typeof env==='string' && typeof project==='string' && typeof app==='string' && ['Local','Test','Production'].includes(mode) && local===(mode==='Local') && ({Local:'test',Test:'test',Production:'prod'})[mode]===env &&
    slug.test(project) && slug.test(app),'Target mismatch')
  const prefix='/api/v1/projects/'+project+'/envs/'+env+'/'
  const roots={O:'/api/v1/owner/',A:prefix+'apps/'+app+'/',E:prefix,Root:''}
  check(typeof path==='string' && /^\/[a-zA-Z0-9/-]*(\?[a-zA-Z0-9_=&%+.,~-]+)?$/.test(path))
  const clean=path.split('?')[0].replace(/\/licenses\/(admin|trial)-([a-z-]+)$/,'/licenses/$1/$2')
  const row=catalog.find(r=>new RegExp('^'+roots[r.base]+r.path.replace('{app}',app)
    .replace('{id}','[a-zA-Z0-9-]+').replace('{collection}','[a-z][a-z0-9-]{1,39}')+'$').test(clean))
  check(row && (row.methods.split('/').includes(method) ||
    method==='GET' && /^(backup|feedback)\//.test(row.path) ||
    method==='OPTIONS' && ['O','A'].includes(row.base) && row.auth!=='signed'),'Route or environment mismatch')
  check(b && typeof b==='object' && !Array.isArray(b))
  const owner=row.base==='O', action=row.path
  if(owner){
    check(!path.includes('?') && b.project===project && b.env===env &&
      (!('target' in b)||b.target===app) && (!('app' in b)||b.app===app),'Owner target mismatch')
    check(action!=='notify','App-wide publication blocked')
    if(action==='feedback-reply') check(b.notify===false,'Reply email must be off')
    if(action==='push-send') check(!('message' in b) && b.app===app &&
      b.audience?.type==='installation' && /^[a-f0-9]{64}$/.test(q.installation) &&
      b.audience.installation===q.installation,'Choose one installation')
    if(!local && mode==='Test') check(!['disk-settings','logout-all','disconnect-session'].includes(action),'Global change blocked in Test')
  }
  if(['mail','auth/request-reset','auth/request-verification'].includes(action)){
    check(typeof q.recipient==='string' && /^[^\s,;<>@]+@[^\s,;<>@]+$/.test(q.recipient) &&
      q.recipient===(action==='mail'?b.to:b.email) && q.mailConfirmed===true,'Confirm a typed recipient')
  }
  if(q.file) check(method==='POST' && ['objects','storage','app-storage','feedback/attach','feedback/send','backup/put'].includes(action))
  const read=row.base==='Root'||row.auth==='signed'||method==='OPTIONS'||(owner?
    reads.includes(action)||action==='login':
    /^(config|flags|notices|auth\/(me|sessions)|feedback\/mine|backup\/(list|get)|licenses\/(check|trial\/status|admin\/(get|events|trials|list|users-search)))$/.test(action) ||
    ['database/{collection}','storage','objects','app-storage'].includes(action) &&
    !q.file && (method==='GET'||['list','changes','get','link','download'].includes(b.op)))
  if(mode==='Production') check(q.unlock===true && (read||q.write===true && q.confirm===app),'Production locked')
  return row
}
function forward(u,ip,q,row,incoming) {
  const headers={}
  for(const [name,value] of Object.entries(q.headers||{})){
    check(/^(if-none-match|idempotency-key|x-installation-key|x-hardware-fingerprint|svix-id|svix-signature|svix-timestamp|origin)$/i.test(name) && typeof value==='string')
    headers[name.toLowerCase()]=value
  }
  if(row.base==='O'){
    headers.origin=ip==='127.0.0.1'?'http://127.0.0.1:8787':'https://panel.almhdy24.com'
    headers['x-cloud-console']='1'
    if(incoming['x-lab-owner']){
      check(/^[a-f0-9]{64}$/.test(incoming['x-lab-owner']))
      headers.cookie=(ip==='127.0.0.1'?'ec_preview=':'__Host-ec=')+incoming['x-lab-owner']
    }
  } else if(row.base==='A' && row.auth!=='signed'){
    const key=incoming['x-project-key']||''
    check(!key || /^ec[ps]_[a-f0-9]{64}$/.test(key),'Invalid app key')
    headers['x-project-key']=key
    if(incoming.authorization) headers.authorization=incoming.authorization
  }
  let data
  if(q.method==='POST'){
    if(q.file){
      const form=new FormData()
      for(const [k,v] of Object.entries(q.body)){
        check(/^[a-z_]+$/.test(k))
        form.append(k,String(v))
      }
      check(/^[\w .-]{1,150}$/.test(q.file.name))
      form.append('file',new Blob([Buffer.from(q.file.data,'base64')]),q.file.name)
      data=new Response(form)
      headers['content-type']=data.headers.get('content-type')
    } else {
      headers['content-type']='application/json'
      data=Buffer.from(q.raw && row.path==='webhooks/resend'?q.raw:JSON.stringify(q.body))
    }
  }
  return send(u,ip,q,headers,data)
}
function networkFailure(error,stage,mayWrite=false){
  if(error.code==='ABORT_ERR'||error.code==='ETIMEDOUT'){
    const warning=mayWrite&&stage==='waiting for the API response'?' A write may have completed. Check before retrying.':''
    return 'Timed out while '+stage+'.'+warning
  }
  if(['ENOTFOUND','EAI_AGAIN','ENODATA'].includes(error.code))return 'DNS failed. Check the API hostname and network.'
  if(/CERT|TLS|SSL|VERIFY/.test(error.code||''))return 'TLS verification failed. Check the API certificate and device clock.'
  if(['ECONNREFUSED','EHOSTUNREACH','ENETUNREACH'].includes(error.code))return 'Cannot connect to the API. Check the network and hosting service.'
  return 'Connection interrupted while '+stage+'.'
}
async function send(u,ip,q,headers,data){
  if(data instanceof Response) data=Buffer.from(await data.arrayBuffer())
  if(data) headers['content-length']=data.length
  const start=performance.now()
  return new Promise((resolve,reject)=>{
    // Connect to the validated address directly. Preserve TLS hostname verification.
    const transport=u.protocol==='https:'?https:http
    let stage='connecting to the API'
    const fail=e=>reject(Object.assign(new Error(networkFailure(e,stage,
      q.method==='POST'||/\/(feedback\/(send|attach)|backup\/(put|delete))(\?|$)/.test(q.path))),{safe:true}))
    const req=transport.request({hostname:ip,port:u.port||undefined,servername:u.hostname,
      agent:false,method:q.method,path:q.path,headers:{...headers,host:u.host},signal:AbortSignal.timeout(30000)},res=>{
      const chunks=[]
      let size=0
      res.on('error',fail).on('data',part=>{
        size+=part.length
        if(size>16*1024*1024) res.destroy(new Error('Size'))
        else chunks.push(part)
      }).on('end',()=>{
        const bytes=Buffer.concat(chunks),h=res.headers
        let body=bytes.toString()
        if(h['content-disposition']||!/(json|text\/plain)/i.test(h['content-type']||'') && bytes.length)
          body={binary:bytes.toString('base64'),bytes:size}
        else try{body=JSON.parse(body)}catch{}
        const session=q.path==='/api/v1/owner/login' ?
          h['set-cookie']?.join(' ').match(/(?:ec_preview|__Host-ec)=([a-f0-9]{64});/)?.[1]:undefined
        delete h['set-cookie']
        resolve({status:res.statusCode,ms:Math.round(performance.now()-start),headers:h,body,session})
      })
    })
    req.on('socket',socket=>{
      socket.once('connect',()=>{stage=transport===https?'establishing TLS':'waiting for the API response'})
      socket.once('secureConnect',()=>{stage='waiting for the API response'})
    })
    req.on('error',fail)
    req.end(data)
  })
}
function bindings(){
  const known=new Map()
  const digest=key=>createHash('sha256').update(key).digest('hex')
  return (q,row,headers)=>{
    const target=JSON.stringify([q.base,q.project,q.env,q.app])
    const key=row.base==='A' && row.auth!=='signed' && headers['x-project-key']
    if(key) check((known.get(digest(key))??target)===target,'Known app key belongs to another target')
    return result=>{
      if(result.status!==200&&result.status!==201)return
      const issued=row.base==='O'&&['application','issue','rotate'].includes(row.path)&&result.body.secret
      if(issued||key) known.set(digest(issued||key),target)
    }
  }
}
function start(port=8787){
  check(Number.isInteger(port) && port>=0 && port<=65535,'Expected a numeric port')
  const allowed=new Set(presets),bind=bindings()
  const server=http.createServer(async(req,res)=>{
    res.setHeader('Cache-Control','no-store')
    res.setHeader('X-Content-Type-Options','nosniff')
    res.setHeader('Content-Security-Policy',"default-src 'self'; object-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'")
    const json=value=>{res.setHeader('Content-Type','application/json');res.end(JSON.stringify(value))}
    try{
      const host='127.0.0.1:'+server.address().port
      check(req.headers.host===host)
      if(req.method==='GET'){
        if(req.url==='/catalog') return json({catalog,allowed:[...allowed]})
        const name=req.url==='/'?'/quick.html':req.url==='/advanced'?'/index.html':req.url
        check(Object.hasOwn(assets,name))
        res.setHeader('Content-Type',name.endsWith('html')?'text/html; charset=utf-8':name.endsWith('css')?'text/css':'text/javascript')
        return res.end(assets[name]())
      }
      check(req.method==='POST' && req.headers.origin==='http://'+host && req.headers['content-type']==='application/json')
      check(+req.headers['content-length']<=24*1024*1024)
      const chunks=[]
      for await(const part of req) chunks.push(part)
      const q=JSON.parse(Buffer.concat(chunks))
      if(req.url==='/add'){
        const u=origin(q.base)
        check(u.host!==host)
        await address(u)
        allowed.add(u.origin)
        return json({allowed:[...allowed]})
      }
      check(req.url==='/proxy')
      const row=guard(q,allowed),u=origin(q.base)
      check(u.host!==host)
      const remember=bind(q,row,req.headers)
      const result=await forward(u,await address(u),q,row,req.headers)
      if(q.method!=='OPTIONS') remember(result)
      json(result)
    }catch(e){
      res.statusCode=400
      json({error:e.safe?e.message:['ENOTFOUND','EAI_AGAIN','ENODATA'].includes(e.code)?networkFailure(e):'Invalid request or unsupported data.'})
    }
  })
  return server.listen(port,'127.0.0.1')
}
module.exports={networkFailure,bindings,start,guard,origin,address,publicIP,presets,catalog}
if(require.main===module){
  const port=Number(process.argv[2]||process.env.LAB_PORT||8787)
  start(port).on('listening',()=>console.log('Lab http://127.0.0.1:'+port+'/'))
    .on('error',()=>{console.error('Cannot bind Lab port');process.exitCode=1})
}
