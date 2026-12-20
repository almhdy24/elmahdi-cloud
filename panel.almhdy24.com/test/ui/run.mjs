// SSR smoke test: renders every page against fixtures without a browser or a listening server.
// Run from panel.almhdy24.com: node test/ui/run.mjs
import {createServer} from 'vite'
import {createSSRApp} from 'vue'
import {renderToString} from 'vue/server-renderer'
import {createRouter,createMemoryHistory} from 'vue-router'
import {readdirSync,readFileSync} from 'node:fs'
import {fileURLToPath} from 'node:url'
import {dirname,join} from 'node:path'

const here=dirname(fileURLToPath(import.meta.url))
const store=new Map()
globalThis.location={hostname:'ui-test',href:'http://ui-test/',origin:'http://ui-test'}
globalThis.localStorage={getItem:k=>store.get(k)??null,setItem:(k,v)=>store.set(k,String(v)),removeItem:k=>store.delete(k)}
globalThis.window=globalThis

const server=await createServer({root:join(here,'../../src'),configFile:join(here,'../../vite.config.ts'),appType:'custom',logLevel:'error',
 server:{middlewareMode:true,hmr:false,watch:null},optimizeDeps:{noDiscovery:true,include:[]}})
const load=p=>server.ssrLoadModule(p)
const api=await load('/api.ts')
const pagesMap={overview:'Overview',config:'Config',apps:'Apps',keys:'Keys',licenses:'Licenses',database:'Database',auth:'Resources',storage:'Resources',objects:'Resources',
 activity:'Activity',usage:'Usage',settings:'Settings',email:'Email',providers:'Providers',ai:'Ai',analytics:'Analytics',notifications:'Notifications'}
const comps={}
for(const [name,file] of Object.entries(pagesMap))comps[name]=(await load('/pages/'+file+'.vue')).default
const Shell=(await load('/Shell.vue')).default
const bad=[/undefined/,/NaN/,/\[object/,/Cannot read/,/TypeError/,/is not a function/,/is not defined/,/\bnull\b(?![^<]*>)/]
const rawEnglishError=/<p[^>]*role="alert"[^>]*>[^<]*[A-Za-z]{4,} [A-Za-z]{3,}/
const fixtures=readdirSync(join(here,'fixtures')).filter(f=>f.endsWith('.json')).sort()
let failures=0,cases=0
function fail(msg){failures++;console.error('FAIL',msg)}
async function render(component,name,fixture,query={}){
 return renderObj(component,name,JSON.parse(readFileSync(join(here,'fixtures',fixture),'utf8')),query)
}
async function renderObj(component,name,raw,query={},target=''){
 const view=api.normalizeView(raw)
 Object.assign(api.ctx,{project:view.selected.project||'demo',env:view.selected.env||'test',target:'',section:name})
 api.ctx.target=target
 api.view.value=view;api.session.value=true;api.loading.value=false;api.error.value=''
 const router=createRouter({history:createMemoryHistory(),routes:[...Object.keys(pagesMap).map(n=>({path:'/p/:project/:env/'+n,name:n,component:comps[n]})),{path:'/login',component:{template:'<i/>'}},{path:'/:p(.*)*',component:{template:'<i/>'}}]})
 await router.push({name,params:{project:api.ctx.project,env:api.ctx.env},query});await router.isReady()
 const errors=[]
 const app=createSSRApp(component);app.use(router)
 app.config.errorHandler=e=>errors.push(e)
 const html=await renderToString(app)
 return {html,errors}
}
// The console is English. Fixtures hold no Arabic, so any Arabic in a normal render is UI chrome that was not translated.
const arabicChars=/[\u0600-\u06FF\u0750-\u077F\uFB50-\uFDFF\uFE70-\uFEFF]/
const latin=new Map()
function check(label,{html,errors}){
 if(process.env.LATIN){for(const m of html.replace(/<style[\s\S]*?<\/style>|<script[\s\S]*?<\/script>|<code[\s\S]*?<\/code>|<pre[\s\S]*?<\/pre>/g,'').matchAll(/>([^<>]*[A-Za-z]{3,}[^<>]*)</g)){const k=m[1].trim().slice(0,70);if(!latin.has(k))latin.set(k,label)}}
 cases++
 if(errors.length)return fail(label+' threw: '+errors[0]?.message)
 const text=html.replace(/<style[\s\S]*?<\/style>|<script[\s\S]*?<\/script>/g,'').replace(/<!--[\s\S]*?-->/g,'')
 {const t=text.replace(/<[^>]*>/g,' ');const m=arabicChars.exec(t)||/`/.exec(t);if(m&&!label.startsWith('hostile'))return fail(label+' shows Arabic UI text or a stray backtick: "'+m[0]+'" near: '+t.slice(Math.max(0,m.index-50),m.index+40).replace(/\s+/g,' '))}
 for(const re of bad){const m=re.exec(text);if(m)return fail(label+' contains "'+m[0]+'" near: '+text.slice(Math.max(0,m.index-60),m.index+40).replace(/\s+/g,' '))}
 if(rawEnglishError.test(text))fail(label+' shows a raw English error')
}
for(const fixture of fixtures){
 for(const name of Object.keys(pagesMap)){
  try{check(fixture+' · '+name,await render(comps[name],name,fixture))}catch(e){fail(fixture+' · '+name+' render threw: '+e.message)}
 }
 try{check(fixture+' · activity?tab=backups',await render(comps.activity,'activity',fixture,{tab:'backups'}))}catch(e){fail(fixture+' backups: '+e.message)}
 try{check(fixture+' · shell',await render(Shell,'overview',fixture))}catch(e){fail(fixture+' shell: '+e.message)}
}

// Hostile data: a rich view mutated in every way the real API could (or a future one might) surprise the console
const full=JSON.parse(readFileSync(join(here,'fixtures','full.json'),'utf8'))
const now=1766102400
const rich={...structuredClone(full),
 licenses:[{id:'l1',label:'ترخيص',subject:null,features:['pro'],mode:'device',status:'active',seats:3,expires:null,revoked:null,devices:[{id:'d1',name:'هاتف',created:now}],code_until:null,hardware:'',created:now}],
 trial_settings:[{app:full.apps?.[0]?.slug||'a',enabled:true,days:14,features:['pro','export']}],
 trials:[{id:'t1',app:full.apps?.[0]?.slug||'a',device:'ab12cd34',hardware:true,subject:null,features:['pro'],started:now,expires:now+86400,status:'active'},{id:'t2',app:'a',device:'ef56ab78',hardware:false,subject:'u1',features:['pro'],started:now,expires:now,status:'expired'}],
 documents:[{data:{title:'عنوان',n:1},subject:'u1',id:'doc1',revision:1}],
 email_settings:[{app:full.apps?.[0]?.slug||'a',provider:'resend',sender:'a@b.co',per_minute:10,retries:2,templates:{reset:{subject:'s',text:'t'},verify:{subject:'s',text:'t'},message:{subject:'s',text:'t'}}}],
 mail_usage:[{app:'a',status:'delivered',total:3}],
 report:{event:'',daily:[{day:'2026-12-01',app:'a',count:3}],from:'2026-12-01',to:'2026-12-19',today:'2026-12-19',minimum:'2026-11-20',app:'',offset:0,more:false,rows:[{app:'a',day:'2026-12-01',requests:5,events:2,ai:1,cost:1000,failures:0,input:5,output:6}],events:[{name:'open',total:3,latest:'2026-12-19'}],environments:[{env:'test',requests:5,events:2,ai:1,cost:1000,failures:0,input:5,output:6}]},
 events:[{label:'x',action:'publish',created:now}],logs:[{action:'publish',created:now}]}
const long='لا'.repeat(1500)+' mixed English text عربي 123 '.repeat(60)
const html='<img src=x onerror=alert(1)>"\'&<script>alert(1)</script>'
const mutators={
 'empty arrays':{arr:()=>[]},
 'nulls':{str:()=>null,num:()=>null,bool:()=>null},
 'huge numbers':{num:()=>1e21},
 'max safe':{num:()=>Number.MAX_SAFE_INTEGER},
 'negative':{num:()=>-123456789},
 'zero':{num:()=>0},
 'fractions':{num:()=>0.1+0.2},
 'strings as numbers':{num:()=>'abc'},
 'numbers as strings':{str:()=>12345},
 'long mixed strings':{str:()=>long},
 'html in strings':{str:()=>html},
 'empty strings':{str:()=>''},
 'unknown enum values':{str:v=>v&&v.length<20?'zz_new_state':v}
}
function mutate(v,m){
 if(Array.isArray(v))return m.arr?m.arr(v):v.map(x=>mutate(x,m))
 if(v&&typeof v==='object')return Object.fromEntries(Object.entries(v).map(([k,x])=>[k,mutate(x,m)]))
 if(typeof v==='number')return m.num?m.num(v):v
 if(typeof v==='string')return m.str?m.str(v):v
 if(typeof v==='boolean')return m.bool?m.bool(v):v
 return v
}
const variants=[]
for(const [label,m] of Object.entries(mutators))variants.push([label,mutate(rich,m)])
variants.push(['newer API: unknown extra fields',{...rich,future:{a:1},selected:{...rich.selected,stage:'canary',tier:{x:1}},apps:rich.apps.map(a=>({...a,new_flag:true,limits:{x:1}}))}])
variants.push(['older API: only selected',{selected:rich.selected}])
variants.push(['older API: nothing',{}])
variants.push(['view is null',null])
for(const k of Object.keys(rich)){const o={...rich};delete o[k];variants.push(['without '+k,o])}
for(const k of Object.keys(rich)){const o={...rich};o[k]=null;variants.push(['null '+k,o])}
for(const k of Object.keys(rich.selected||{})){const o={...rich,selected:{...rich.selected}};delete o.selected[k];variants.push(['selected without '+k,o])}
for(const k of Object.keys(rich.apps?.[0]||{})){const o={...rich,apps:rich.apps.map(a=>{const c={...a};delete c[k];return c})};variants.push(['apps without '+k,o])}
let hostile=0
for(const [label,raw] of variants){
 for(const name of Object.keys(pagesMap)){
  hostile++
  try{
   const r=await renderObj(comps[name],name,raw)
   const text=r.html
   check('hostile '+label+' · '+name,r)
   if(/<img src=x|<script>alert/.test(text))fail('hostile '+label+' · '+name+' leaks unescaped HTML')
  }catch(e){fail('hostile '+label+' · '+name+' threw: '+e.message)}
 }
 try{check('hostile '+label+' · shell',await renderObj(Shell,'overview',raw))}catch(e){fail('hostile '+label+' · shell: '+e.message)}
}
console.log(hostile+' hostile renders over '+variants.length+' variants')

// Server quotas treat 0 as "nothing allowed". The console must not print that as "no limit".
{
 const zero={...rich,apps:rich.apps.map(a=>({...a,local_mb:0,storage_mb:0,allowed_backends:['r2','local']})),local_usage:{bytes:0,files:0}}
 const slug=zero.apps[0].slug
 for(const [name,query] of [['storage',{}],['objects',{}],['usage',{}]]){
  const r=await renderObj(comps[name],name,zero,query,slug);cases++
  const text=r.html.replace(/<style[\s\S]*?<\/style>/g,'')
  if(name!=='usage'&&!text.includes('Not allowed'))fail('zero quota on '+name+' is not shown as "not allowed"')
  if(name!=='usage'&&/No limit/.test(text))fail('zero quota on '+name+' is shown as "no limit"')
 }
}

// Every scope the API can grant has an English hint in the console
{
 const php=['Projects.php','Platform.php'].map(f=>readFileSync(join(here,'../../../api.almhdy24.com/app/Cloud',f),'utf8')).join('\n')
 const known=new Set([...php.matchAll(/'([a-z]+\.(?:read|write|use|start|send))'/g)].map(m=>m[1]))
 for(const sc of known)if(!api.scopeInfo[sc])fail('scope without a description: '+sc)
 cases++;if(known.size<14)fail('scope scan found only '+known.size)
}
// Pure helpers
const f=await load('/format.ts')
const eq=(a,b,l)=>{cases++;if(a!==b)fail(l+': got '+JSON.stringify(a)+' expected '+JSON.stringify(b))}
eq(f.formatQty(20,0),'20 · No limit','no limit')
eq(f.qtyBytes(20971520,0),'20 MiB · No limit','bytes no limit')
eq(f.qtyBytes(20971520,1073741824),'20 MiB of 1 GiB','bytes with limit')
eq(f.qtyBytes(0,0,'blocked'),'0 B · '+f.BLOCKED,'zero quota blocked');eq(f.formatQty(0,null,'','blocked'),'0 · No limit','missing limit stays open');eq(f.pctOf(5,0),null,'pct none');eq(f.pctOf(5,10),50,'pct')
eq(f.bytesText(NaN),'0 B','nan bytes')

// request(): every failure shape ends as a readable English message, never a raw exception
const readable=m=>/^[A-Z][^\n]*[.?]$/.test(m)&&!/Failed to fetch|SyntaxError|TypeError|Unexpected token|NaN|undefined/.test(m)
const reply=(status,body,headers={})=>async()=>({status,headers:{get:k=>headers[k]??null},json:async()=>{if(body===SyntaxError)throw new SyntaxError('Unexpected token <');return body}})
async function failure(fetcher,{signedIn=false}={}){
 globalThis.fetch=fetcher;api.session.value=signedIn;api.sessionLost.value=false
 try{await api.request('view');return {ok:true}}catch(e){return {message:e.message,lost:api.sessionLost.value,code:api.errorCode.value,status:api.errorStatus.value}}
}
{
 let r=await failure(async()=>{throw new TypeError('Failed to fetch')});cases++;if(!readable(r.message))fail('network failure not readable: '+r.message)
 r=await failure(reply(401,{ok:false,code:'session'}),{signedIn:true});cases++;if(!r.lost||!readable(r.message))fail('401 mid-session: '+JSON.stringify(r))
 r=await failure(reply(401,{ok:false,code:'credentials'}));cases++;if(r.lost)fail('401 on login must not flag a lost session')
 r=await failure(reply(409,{ok:false,code:'stale'}));cases++;if(r.message!==(await load('/messages.ts')).errors.stale)fail('409 stale message: '+r.message)
 r=await failure(reply(429,{ok:false,code:'too_many',details:{retry_after:9}},{'Retry-After':'12'}));cases++;if(!/12/.test(r.message)||!readable(r.message))fail('429 Retry-After: '+r.message)
 r=await failure(reply(429,{ok:false,code:'too_many'}));cases++;if(!readable(r.message)||/NaN/.test(r.message))fail('429 without header: '+r.message)
 r=await failure(reply(503,SyntaxError));cases++;if(!readable(r.message)||r.code!=='unavailable')fail('503 with an HTML body must show the code chip: '+JSON.stringify(r))
 r=await failure(reply(502,SyntaxError));cases++;if(!readable(r.message))fail('502 proxy page: '+r.message)
 r=await failure(reply(200,SyntaxError));cases++;if(r.ok||!readable(r.message))fail('malformed JSON on 200 must fail readably: '+JSON.stringify(r))
 r=await failure(reply(200,null));cases++;if(r.ok||!readable(r.message))fail('JSON null on 200: '+JSON.stringify(r))
 r=await failure(reply(500,{ok:false,code:'brand_new_code'}));cases++;if(!readable(r.message)||r.code!=='brand_new_code'||r.status!==500)fail('unknown code keeps its chip: '+JSON.stringify(r))
 r=await failure(reply(409,{ok:false,code:'stale'}));cases++;if(r.code!=='stale'||r.status!==409)fail('known code also keeps its chip: '+JSON.stringify(r))
 // refresh() stores only owner-readable text in error
 globalThis.fetch=reply(200,null);api.view.value=undefined;api.ctx.project='demo';api.ctx.env='test';api.ctx.section='overview';await api.refresh();cases++
 if(!readable(api.error.value))fail('refresh error not readable: '+api.error.value)
}
// Every error code the PHP can raise on an owner route has a message
{
 const {errors}=await load('/messages.ts');const apiSrc=readFileSync(join(here,'../../src/api.ts'),'utf8')
 const walk=d=>readdirSync(d,{withFileTypes:true}).flatMap(e=>e.isDirectory()?walk(join(d,e.name)):e.name.endsWith('.php')?[join(d,e.name)]:[])
 const php=join(here,'../../../api.almhdy24.com/app/Cloud')
 const appOnly=new Set(['idempotency_mismatch','in_progress','invalid_idempotency_key','invalid_password','unauthorized','invalid_code','mail_not_configured','invalid_mail','mail_disabled','recipient_suppressed','request_conflict','invalid_webhook','invalid_event','invalid_events','event_limit','daily_limit','ai_budget','json_required','license_required','private_download_required','registration','registration_closed','server_only','denied','installation_required','invalid_backend','backend_denied','storage_disabled','unsupported_type','upload_failed','unknown_route','prompt','invalid_subject','invalid_invite','claimed','permanent','device','already_bound','hardware_mismatch','stack','quota','all','mail','resend','current','disable','edit','type','whsec_','invalid_prompt','invalid_crash','invalid_platform'])
 const seen=new Map()
 for(const f of walk(php))for(const m of readFileSync(f,'utf8').matchAll(/(?:Fault::check\([^;\n]*?,|new Fault\()\s*'([a-z0-9_]+)'\s*(?:,\s*\d+\s*)?\)/g))seen.set(m[1],f)
 for(const [c,f] of seen)if(!appOnly.has(c)&&!errors[c]&&!apiSrc.includes("'"+c+"'"))fail('error code without a message: '+c+' ('+f.split('/').pop()+')')
 cases++
}

// No Arabic characters may remain in the source outside fixtures (user data is Arabic only at runtime).
{
 const walkSrc=d=>readdirSync(d,{withFileTypes:true}).flatMap(e=>e.isDirectory()?walkSrc(join(d,e.name)):[join(d,e.name)])
 for(const f of walkSrc(join(here,'../../src')).filter(f=>/\.(vue|ts|css|html)$/.test(f))){
  cases++;const m=arabicChars.exec(readFileSync(f,'utf8'));if(m)fail('Arabic character in source '+f.split('/src/')[1]+': '+m[0])
 }
}
// Arabic and mixed-direction user data must render inside a direction-aware element (bdi, dir=auto, code or pre).
{
 const mixed=JSON.parse(JSON.stringify(rich))
 const ar='تطبيق Waraqatak 12'
 mixed.selected.name=ar;mixed.selected.description='وصف '+ar
 mixed.apps.forEach((a,i)=>{a.name=ar+' '+i})
 mixed.users=(mixed.users||[]).map((u,i)=>({...u,name:'أحمد Ali '+i,email:'user'+i+'@example.com'}))
 mixed.notices=(mixed.notices||[]).map(n=>({...n,title:'عنوان '+ar,body:'نص '+ar}))
 mixed.licenses=mixed.licenses.map(l=>({...l,label:'ترخيص '+ar}))
 let seenArabic=0
 for(const name of Object.keys(pagesMap)){
  try{
   const r=await renderObj(comps[name],name,mixed);cases++
   if(arabicChars.test(r.html.replace(/<style[\s\S]*?<\/style>/g,'')))seenArabic++
   if(r.errors.length){fail('mixed data · '+name+' threw: '+r.errors[0].message);continue}
   const stripped=r.html.replace(/<style[\s\S]*?<\/style>/g,'').replace(/<(bdi|pre|code|textarea|option|script)\b[^>]*>[\s\S]*?<\/\1>/g,'').replace(/<[^>]+dir="auto"[^>]*>[^<]*/g,'').replace(/<[^>]*>/g,' ')
   const m=arabicChars.exec(stripped)
   if(m)fail('mixed data · '+name+': Arabic user text outside bdi/dir=auto near: '+stripped.slice(Math.max(0,m.index-50),m.index+40).replace(/\s+/g,' '))
  }catch(e){fail('mixed data · '+name+' threw: '+e.message)}
 }
 cases++;if(seenArabic<6)fail('mixed data reached only '+seenArabic+' pages, the fixture is not exercised')
 const r=await renderObj(Shell,'overview',mixed);cases++
 const s2=r.html.replace(/<(bdi|pre|code|textarea|option)\b[^>]*>[\s\S]*?<\/\1>/g,'').replace(/<[^>]+dir="auto"[^>]*>[^<]*/g,'').replace(/<[^>]*>/g,' ')
 if(arabicChars.test(s2))fail('mixed data · shell: Arabic user text outside bdi/dir=auto')
}
// First run: an empty install shows the welcome guide with a create action and deep text
{
 api.view.value=undefined;api.session.value=true;api.loading.value=false;api.error.value=''
 Object.assign(api.ctx,{project:'',env:'',target:'',section:'overview'})
 const router=createRouter({history:createMemoryHistory(),routes:[{path:'/welcome',name:'welcome',component:{template:'<i/>'}},{path:'/login',component:{template:'<i/>'}}]})
 await router.push('/welcome');await router.isReady()
 const errors=[];const app=createSSRApp(Shell);app.use(router);app.config.errorHandler=e=>errors.push(e)
 const html=await renderToString(app)
 check('welcome shell',{html,errors})
 for(const needle of ['data-act="welcome-create"','Create project "waraqatak"','Turn on services','Register the app'])if(!html.includes(needle.replace(/"/g,needle.startsWith('data-act')?'"':'"').replace(/"waraqatak"/,'&quot;waraqatak&quot;'))&&!html.includes(needle)){cases++;fail('welcome shell is missing: '+needle)}
}
// Licenses guide: SDK names come from sdk/dart (CloudLicenses, check, redeem)
for(const fx of ['full.json','no-apps.json']){
 const r=await render(comps.licenses,'licenses',fx);cases++
 for(const needle of ['Free trials','Admin API for your own server','licenses.manage','Idempotency-Key','startTrial()'])if(!r.html.includes(needle))fail(fx+' licenses page is missing: '+needle)
 for(const needle of ['Set up licenses','CloudLicenses','licenses.redeem','licenses.check','licenses.use']){
  const hit=needle.startsWith('licenses.')&&needle!=='licenses.use'?r.html.includes(needle.replace('licenses.','licenses.')):r.html.includes(needle)
  if(!hit)fail(fx+' licenses guide is missing: '+needle)
 }
}
await server.close()
if(process.env.LATIN)for(const [k,v] of latin)console.log('LATIN',v.split(' · ').slice(-1)[0],'|',k)
console.log(cases+' checks, '+failures+' failures')
process.exit(failures?1:0)
