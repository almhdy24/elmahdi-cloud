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
 activity:'Activity',usage:'Usage',settings:'Settings',email:'Email',providers:'Providers',ai:'Ai',analytics:'Analytics',notifications:'Notifications',feedback:'Feedback',appbackups:'AppBackups',sync:'Sync'}
const comps={}
for(const [name,file] of Object.entries(pagesMap))comps[name]=(await load('/pages/'+file+'.vue')).default
const Shell=(await load('/Shell.vue')).default
const bad=[/undefined/,/NaN/,/\[object/,/Cannot read/,/TypeError/,/is not a function/,/is not defined/,/\bnull\b(?![^<]*>)/]
const rawEnglishError=/<p[^>]*role="alert"[^>]*>[^<]*[A-Za-z]{4,} [A-Za-z]{3,}/
const fixtures=readdirSync(join(here,'fixtures')).filter(f=>f.endsWith('.json')).sort()
let failures=0,cases=0
function fail(msg){failures++;console.error('FAIL',msg)}
// Explicit column semantics must survive heading changes.
{
 const Grid=(await load('/components/Grid.vue')).default
 const props={headers:['Key','Result','Total','Reference'],columnTypes:['text','status','number','id'],cells:r=>r,secondary:['Reference'],density:'compact'}
 const html=await renderToString(createSSRApp(Grid,{...props,rows:[['enabled','Active',12,'A123']]}))
 cases++
 if(!html.includes('data-density="compact"')||!html.includes('class="numeric"')||!html.includes('class="status"')||!html.includes('Copy Reference')||html.includes('Copy Key')||!html.includes('>Details</button>'))fail('typed grid columns and phone details')
 const empty=await renderToString(createSSRApp(Grid,{...props,rows:[],filtered:true}))
 cases++
 if(!empty.includes('No matches')||empty.includes('<svg'))fail('compact filtered grid should contain a short text explanation')
}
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

// Sync page with data loaded (fixtures have no app holding sync.use, so the loaded state is set up here).
{
 const syncMod=await load('/sync.ts')
 const view=JSON.parse(readFileSync(join(here,'fixtures','full.json'),'utf8'))
 const first=view.apps?.[0]
 if(first){
  first.scopes=[...(first.scopes||[]),'sync.use']
  Object.assign(api.ctx,{project:view.selected.project,env:view.selected.env,target:''})
  Object.assign(syncMod.syncState,{app:first.slug,loading:false,loaded:true,problem:'',scope:{app:true,keys:0},
   switches:{effective:{sync_enabled:true,relay_enabled:false,min_protocol:null},published:{sync_enabled:{value:true,rules:1}}},
   settings:{retention_days:30,group_quota_mb:256,app_quota_mb:512},totals:{groups:2,devices:3,revoked:1,bytes:5242880,requests_today:10,errors_today:1,requests_7d:70,errors_7d:2,bytes_in_7d:1048576,bytes_out_7d:2097152},
   groups:[{ref:1,id:'c8c9cacb',devices:2,revoked:1,bytes:4194304,entries:12,head:12,floor:3,snapshot:true,created:1766102400,last:1766102400},{ref:2,id:'00ff00ff',devices:1,revoked:0,bytes:0,entries:0,head:0,floor:0,snapshot:false,created:1766102400,last:0}],
   lastPurge:null,crypto:''})
  const out=await renderObj(comps.sync,'sync',view)
  check('sync loaded',out)
  for(const want of ['c8c9cacb…','Refusing every request','Invalid','cannot check signatures','targeting rules','Turn sync off by default','Retention and quotas'])if(!out.html.includes(want))fail('sync loaded misses "'+want+'"')
  for(const full of ['c8c9cacbcccdcecfd0d1d2d3d4d5d6d7'])if(out.html.includes(full))fail('sync shows a full group id')
 }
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
  if(name!=='usage'&&!/\bOff\b/.test(text))fail('zero quota on '+name+' is not shown as "Off"')
  if(name!=='usage'&&/No limit/.test(text))fail('zero quota on '+name+' is shown as "no limit"')
 }
}

// Every scope the API can grant has an English hint in the console
{
 const php=['Projects.php','Platform.php'].map(f=>readFileSync(join(here,'../../../api.almhdy24.com/app/Cloud',f),'utf8')).join('\n')
 const known=new Set([...php.matchAll(/'([a-z]+\.(?:read|write|use|start|send|register))'/g)].map(m=>m[1]))
 for(const sc of known)if(!api.scopeInfo[sc])fail('scope without a description: '+sc)
 cases++;if(known.size<14)fail('scope scan found only '+known.size)
}
// Pure helpers
const f=await load('/format.ts')
const eq=(a,b,l)=>{cases++;if(a!==b)fail(l+': got '+JSON.stringify(a)+' expected '+JSON.stringify(b))}
eq(f.formatQty(20,0),'20 · No limit','no limit')
eq(f.qtyBytes(20971520,0),'20 MiB · No limit','bytes no limit')
eq(f.qtyBytes(20971520,1073741824),'20 MiB of 1 GiB','bytes with limit')
eq(f.qtyBytes(0,0,'blocked'),'Off','C5: zero quota, nothing used');eq(f.qtyBytes(1024,0,'blocked'),'1 KiB · Off (limit is 0)','C5: zero quota with usage');eq(f.formatQty('$0.000000',0,'','blocked'),'Off','C5: AI cost with no budget');eq(f.formatQty(0,null,'','blocked'),'0 · No limit','missing limit stays open');eq(f.pctOf(5,0),null,'pct none');eq(f.pctOf(5,10),50,'pct')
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
 const ar='تطبيق MyApp 12'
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
 cases++;if(!html.includes('id="trash-title"'))fail('Welcome must expose Trash without an environment')
 for(const needle of ['data-act="welcome-create"','Create your first project','Turn on services','Register the app'])if(!html.includes(needle.replace(/"/g,needle.startsWith('data-act')?'"':'"').replace(/"my-app"/,'&quot;my-app&quot;'))&&!html.includes(needle)){cases++;fail('welcome shell is missing: '+needle)}
}
// Licenses guide: SDK names come from sdk/dart (CloudLicenses, check, redeem)
for(const fx of ['full.json','no-apps.json']){
 const r=await render(comps.licenses,'licenses',fx);cases++
 for(const needle of ['Free trials','Admin API'])if(!r.html.includes(needle))fail(fx+' licenses tabs are missing: '+needle)
 const rt=await render(comps.licenses,'licenses',fx,{tab:'trials'});cases++
 for(const needle of ['Free trials','startTrial()'])if(!rt.html.includes(needle))fail(fx+' trials tab is missing: '+needle)
 const ra=await render(comps.licenses,'licenses',fx,{tab:'api'});cases++
 for(const needle of ['Admin API for your own server','licenses.manage','Idempotency-Key'])if(!ra.html.includes(needle))fail(fx+' admin API tab is missing: '+needle)
 for(const needle of ['Set up licenses','CloudLicenses','licenses.redeem','licenses.check','licenses.use']){
  const hit=needle.startsWith('licenses.')&&needle!=='licenses.use'?r.html.includes(needle.replace('licenses.','licenses.')):r.html.includes(needle)
  if(!hit)fail(fx+' licenses guide is missing: '+needle)
 }
}

// Round 7: theme switch, tokens, hard-coded colours, dark theme blocks, icon geometry
{
 const r=await renderObj(Shell,'overview',JSON.parse(readFileSync(join(here,'fixtures',fixtures[0]),'utf8')));cases++
 for(const needle of ['aria-label="Theme"','>System<','>Light<','>Dark<','class="avatar"','class="tab-ind"','class="mi"'])if(!r.html.includes(needle))fail('shell is missing: '+needle)
 const theme=await load('/theme.ts');cases++
 theme.setTheme('dark');if(store.get('cloud.theme')!=='dark'||theme.theme.value!=='dark')fail('theme.setTheme(dark) did not store or update')
 theme.setTheme('system');if(store.has('cloud.theme')||theme.theme.value!=='system')fail('theme.setTheme(system) did not clear the choice')
 const srcDir=join(here,'../../src'),css={}
 for(const f of ['style.css'])css[f]=readFileSync(join(srcDir,f),'utf8')
 const vues=[];(function walk(d){for(const e of readdirSync(d,{withFileTypes:true})){const q=join(d,e.name);if(e.isDirectory())walk(q);else if(e.name.endsWith('.vue'))vues.push(q)}})(srcDir)
 const all=Object.values(css).join('\n')+vues.map(f=>readFileSync(f,'utf8')).join('\n')
 const declared=new Set([...all.matchAll(/(--[a-z0-9-]+)\s*:/g)].map(m=>m[1])),used=new Set([...all.matchAll(/var\((--[a-z0-9-]+)/g)].map(m=>m[1]))
 cases++;for(const u of used)if(!declared.has(u))fail('CSS token is used but never defined: '+u)
 // every token the light palette defines must exist in both dark blocks (except tokens that are the same in both themes)
 const block=(re)=>{const m=re.exec(css['style.css']);return m?m[1]:''}
 const light=block(/:root\{([\s\S]*?)\n\}/),dark=block(/:root\[data-theme=dark\]\{([\s\S]*?)\n\}/),media=block(/:root:not\(\[data-theme=light\]\)\{([\s\S]*?)\n\s*\}/)
 const names=t=>new Set([...t.matchAll(/(--[a-z0-9-]+):/g)].map(m=>m[1]))
 cases++;if(!dark||!media)fail('dark theme blocks are missing in style.css')
 else{
  const same=new Set(['--type-title','--type-section','--type-body','--type-label','--type-small','--font-sans','--font-mono','--space-1','--space-2','--space-3','--space-4','--space-5','--space-6','--target','--radius','--radius-lg','--shadow','--on-amber','--radius-card','--radius-control','--radius-pill','--radius-dialog','--elev','--brand','--brand-soft','--info','--info-soft','--info-ink','--on-accent'])
  const d=names(dark),m=names(media)
  for(const n of names(light))if(!same.has(n)&&!['--on-accent'].includes(n)){if(!d.has(n))fail('dark block lacks '+n);if(!m.has(n))fail('prefers-color-scheme block lacks '+n)}
  for(const n of d)if(!m.has(n))fail('prefers-color-scheme block lacks '+n+' that data-theme=dark defines')
  for(const n of m)if(!d.has(n))fail('data-theme=dark lacks '+n+' that the media block defines')
 }
 cases++
 if(!css['style.css'].includes('.brand b{background:var(--brand)')||!light.includes('--brand:var(--accent)'))fail('EC monogram follows the console accent')
 cases++
 if(css['style.css'].split('\n').some(line=>line.includes('var(--amber')&&!/prod-band|data-env=prod|warn/.test(line)))fail('amber is reserved for production and warnings')
 // hard-coded colours may live only in :root token blocks
 cases++
 const strip=t=>t.replace(/:root[^{]*\{[^}]*\}/g,'').replace(/@media\s*\(prefers-color-scheme:dark\)\{\s*\}/g,'')
 for(const [f,t] of Object.entries(css)){const m=/#[0-9a-fA-F]{3,8}\b|rgba?\(|hsla?\(/.exec(strip(t).replace(/url\([^)]*\)/g,''));if(m)fail(f+' has a hard-coded colour outside :root: '+m[0]+' near '+strip(t).slice(Math.max(0,m.index-50),m.index+20).replace(/\s+/g,' '))}
 for(const f of vues){const t=readFileSync(f,'utf8');for(const sm of t.matchAll(/<style[\s\S]*?<\/style>/g)){const m=/#[0-9a-fA-F]{3,8}\b|rgba?\(/.exec(sm[0]);if(m)fail(f+' <style> has a hard-coded colour '+m[0])}}
 // icon path data stays inside the 24px grid (guards typos)
 cases++
 for(const f of ['components/ui/Icon.vue','components/NavIcon.vue']){
  const t=readFileSync(join(srcDir,f),'utf8')
  for(const m of t.matchAll(/^\s*'?([a-z-]+)'?:'([^']+)'/gm)){
   const toks=m[2].match(/[a-zA-Z]|-?\d*\.?\d+(?:e-?\d+)?/g)||[];let cmd='',i=0,x=0,y=0,sx=0,sy=0,minx=99,miny=99,maxx=-99,maxy=-99,bad=false
   const num=()=>{const v=parseFloat(toks[i++]);if(Number.isNaN(v))bad=true;return v}
   const pt=()=>{minx=Math.min(minx,x);maxx=Math.max(maxx,x);miny=Math.min(miny,y);maxy=Math.max(maxy,y)}
   while(i<toks.length&&!bad){
    if(/[a-zA-Z]/.test(toks[i]))cmd=toks[i++]
    const rel=cmd===cmd.toLowerCase(),C=cmd.toUpperCase()
    if(C==='Z'){x=sx;y=sy;pt();continue}
    const args={M:2,L:2,H:1,V:1,C:6,S:4,Q:4,T:2,A:7}[C];if(!args){bad=true;break}
    const a=Array.from({length:args},num);if(bad)break
    if(C==='H')x=rel?x+a[0]:a[0];else if(C==='V')y=rel?y+a[0]:a[0]
    else{
     for(let k=0;k<args-2&&C!=='A';k+=2){const px=rel?x+a[k]:a[k],py=rel?y+a[k+1]:a[k+1];minx=Math.min(minx,px);maxx=Math.max(maxx,px);miny=Math.min(miny,py);maxy=Math.max(maxy,py)}
     const ex=a[args-2],ey=a[args-1];x=rel?x+ex:ex;y=rel?y+ey:ey
    }
    pt();if(C==='M'){sx=x;sy=y;cmd=rel?'l':'L'}
   }
   if(bad||minx<-0.01||miny<-0.01||maxx>24.01||maxy>24.01)fail(f+' icon "'+m[1]+'" is malformed or outside 24x24: '+[minx,miny,maxx,maxy].join(','))
  }
 }
}

// Push tab: renders without a network, with and without the scope or the provider, with hostile server data; helpers checked directly
{
 const push=await load('/push.ts')
 const ok=(c,m)=>{cases++;if(!c)fail(m)}
 // helpers
 ok(push.bytes('abc')===3&&push.bytes('مرحبا')===10&&push.bytes(null)===0,'bytes counts UTF-8 bytes, 2 per Arabic letter')
 const pem='-----BEGIN PRIVATE KEY-----\nAAAA\n-----END PRIVATE KEY-----\n'
 const sa=(o={})=>JSON.stringify({type:'service_account',project_id:'my-app-1a2b3',client_email:'sa@my-app-1a2b3.iam.gserviceaccount.com',private_key:pem,...o})
 ok(push.checkServiceAccount(sa()).account?.project_id==='my-app-1a2b3','a valid service account is accepted')
 ok(push.checkServiceAccount('').problem===''&&!push.checkServiceAccount('').account,'empty input is not an error')
 for(const [label,text] of [['not json','{nope'],['wrong type',sa({type:'authorized_user'})],['bad project',sa({project_id:'X'})],['bad email',sa({client_email:'a@evil.com'})],['bad key',sa({private_key:'abc'})],['array','[]'],['null','null'],['too long',sa({private_key:pem+'x'.repeat(17000)})]]){
  ok(push.checkServiceAccount(text).problem.length>10&&!push.checkServiceAccount(text).account,'service account check refuses: '+label)
 }
 ok(push.audienceText({type:'topic',topic:'news'})==='Topic news'&&push.audienceText(null)==='Unknown'&&push.audienceText({type:'zz'})==='zz'&&/from 1.0/.test(push.audienceText({type:'version',min:'1.0'})),'audience wording')
 ok(push.stateWord('sending')==='Sending'&&push.stateWord('done')==='Sent'&&push.stateWord('zz_new')==='zz_new','state wording')
 const withPush=(base,{scope=true,provider=true}={})=>{
  const v=structuredClone(base)
  v.apps=(v.apps||[]).map(a=>({...a,enabled:1,scopes:scope?[...(a.scopes||[]),'push.register']:(a.scopes||[]).filter(x=>x!=='push.register')}))
  v.providers=(v.providers||[]).filter(r=>r.service!=='fcm').concat(provider?[{service:'fcm',enabled:1,settings:{project_id:'my-app-1a2b3',client_email:'sa@my-app-1a2b3.iam.gserviceaccount.com'},updated:now}]:[])
  return v
 }
 const reset=()=>{Object.assign(push.pushState,{messages:[],more:false,next:null,summary:null,preview:null,current:null,problem:''})}
 // every fixture, Push tab, default state
 for(const fx of fixtures){
  reset()
  const raw=JSON.parse(readFileSync(join(here,'fixtures',fx),'utf8'))
  check(fx+' · push tab',await renderObj(comps.notifications,'notifications',raw,{tab:'push'}))
 }
 reset()
 let r=await renderObj(comps.notifications,'notifications',{...withPush(full,{scope:false})},{tab:'push'});check('push without scope',r)
 ok(r.html.includes('push.register')&&r.html.includes('data-test="push-noscope"'),'no scope: the page explains how to turn push on')
 r=await renderObj(comps.notifications,'notifications',withPush(full,{provider:false}),{tab:'push'});check('push without provider',r)
 ok(r.html.includes('not set up')&&r.html.includes('Providers'),'no provider: the page says so and links to Providers')
 r=await renderObj(comps.notifications,'notifications',withPush(full),{tab:'push'});check('push ready',r)
 for(const needle of ['New push message','Preview','Review and send','Devices','Sent messages','In-app messages','aria-current="page"'])ok(r.html.includes(needle),'push tab is missing: '+needle)
 ok(!r.html.includes('not set up'),'push ready shows no provider warning')
 r=await renderObj(comps.notifications,'notifications',withPush(full),{});check('in-app tab keeps working',r)
 ok(r.html.includes('Publish message')&&!r.html.includes('New push message'),'the in-app tab is the default')
 // with data
 const message=(o={})=>({id:'a'.repeat(32),app:full.apps?.[0]?.slug||'a',created:now,title:'Hello',body:'World',link:'',ttl:86400,priority:'normal',audience:{type:'topic',topic:'news'},state:'done',total:10,targeted:10,accepted:9,failed:1,removed:0,finished:now,error:null,...o})
 const summary={app:full.apps?.[0]?.slug||'a',total:7,enabled:6,opted_out:1,installations:5,platforms:{android:4,ios:3},topics:[{topic:'news',count:3}],devices:[{id:1,installation:'b'.repeat(64),platform:'android',app_version:'1.2.0',locale:'ar',account:'u1',enabled:true,created:now,seen:now,token_tail:'abc123'}],more:false}
 Object.assign(push.pushState,{summary,messages:[message(),message({state:'sending',targeted:200,total:450,id:'b'.repeat(32)}),message({state:'failed',error:'fcm_auth',id:'c'.repeat(32)}),message({state:'cancelled',id:'d'.repeat(32)})],current:message({state:'sending',targeted:200,total:450,id:'b'.repeat(32)}),preview:{audience:7,installations:5,opted_out:1,allowed:true}})
 r=await renderObj(comps.notifications,'notifications',withPush(full),{tab:'push'});check('push with data',r)
 for(const needle of ['7 devices','Android 4','iOS 3','1 opted out','Continue','Sent','Sending','Failed','Cancelled','data-test="push-progress"','200 of 450','news'])ok(r.html.includes(needle),'push with data is missing: '+needle)
 // Arabic and hostile text from the server stays escaped and direction-aware
 const evil='<img src=x onerror=alert(1)>"\'&<script>alert(1)</script>'
 Object.assign(push.pushState,{messages:[message({title:'عنوان '+evil,audience:{type:'account',account:evil}}),message({title:null,body:null,audience:null,state:'zz_new',total:1e21,targeted:'abc',accepted:null,failed:-5,removed:NaN,created:'x',id:1})],summary:{...summary,total:1e21,platforms:{[evil]:3},topics:[{topic:evil,count:null}],devices:[{...summary.devices[0],installation:evil,account:null,seen:null,platform:evil}]}})
 r=await renderObj(comps.notifications,'notifications',withPush(full),{tab:'push'});check('hostile push data',r)
 ok(!/<img src=x|<script>alert/.test(r.html),'hostile push data is escaped')
 Object.assign(push.pushState,{summary:null,messages:[],current:null,preview:{audience:1e21,installations:null,opted_out:'x',allowed:false}})
 r=await renderObj(comps.notifications,'notifications',withPush(full),{tab:'push'});check('hostile push preview',r)
 reset()
 // the Firebase section of Providers
 r=await renderObj(comps.providers,'providers',withPush(full));check('providers with FCM',r)
 ok(r.html.includes('Firebase Cloud Messaging')&&r.html.includes('my-app-1a2b3')&&r.html.includes('Test'),'providers lists Firebase with its project and a Test button')
 r=await renderObj(comps.providers,'providers',withPush(full,{provider:false}));check('providers without FCM',r)
 ok(r.html.includes('data-mobile="inline"')&&r.html.includes('mobile-empty'),'provider inventory marks empty timestamps for mobile')
 {const fcmRow=(r.html.match(/<tr\b(?:(?!<\/tr>)[\s\S])*Firebase Cloud Messaging(?:(?!<\/tr>)[\s\S])*<\/tr>/)||[''])[0]
 ok(fcmRow.includes('Not configured')&&!fcmRow.includes('>Test<'),'an unconfigured Firebase has no Test button')}
 // no app name as an example, scope and error wording
 const {errors}=await load('/messages.ts')
 for(const c of ['invalid_token','invalid_topic','topic_limit','device_limit','invalid_audience','invalid_push','invalid_push_data','invalid_push_link','empty_audience','audience_too_large','push_not_found','push_finished','fcm_auth','fcm_denied','fcm_rejected','fcm_unreachable','not_registered','invalid_platform','invalid_locale'])ok(!!errors[c],'missing message for '+c)
 ok(!!api.scopeInfo['push.register'],'push.register has a description')
}

// Config files, Add-app wizard, Trash: pure builder, rendering, hostile data
{
 const cc=await load('/cloudConfig.ts')
 const ok=(c,m)=>{cases++;if(!c)fail(m)}
 const throws=(f,re,m)=>{cases++;try{f();fail(m+' did not throw')}catch(e){if(!(e instanceof cc.ConfigError)||!re.test(e.message))fail(m+' threw the wrong error: '+e.message)}}
 const pub='ecp_'+'a1'.repeat(32)
 const base={project:'my-project',environment:'prod',app:'my-app',platform:'android',client:'com.example.myapp',apiBase:'https://api.almhdy24.com/api/v1/',key:pub,services:['auth','config','jobs'],scopes:['documents.read','config.read','mail.send','licenses.manage','config.read'],now:new Date('2026-12-20T10:00:00Z')}
 const c=cc.buildConfig(base)
 ok(c.version===1&&c.kind==='elmahdi-cloud-app-config'&&c.project==='my-project'&&c.environment==='prod'&&c.app==='my-app'&&c.platform==='android'&&c.client_id==='com.example.myapp','config identity fields')
 ok(c.api_base==='https://api.almhdy24.com/api/v1/'&&c.public_key===pub&&c.generated_at==='2026-12-20T10:00:00.000Z','config api base, key and time')
 ok(JSON.stringify(c.services)==='["config","auth"]','unknown services are dropped and order is fixed: '+JSON.stringify(c.services))
 ok(JSON.stringify(c.scopes)==='["config.read","documents.read"]','server-only scopes are dropped, duplicates removed, sorted: '+JSON.stringify(c.scopes))
 ok(!JSON.stringify(c).includes('ecs_')&&!cc.serialize(c).includes('mail.send'),'the file never mentions a server key or a server-only scope')
 ok(JSON.stringify(cc.parseConfig(cc.serialize(c)))===JSON.stringify(c),'the written file reads back identically (same rules as the Dart reader)')
 ok(cc.serialize(c).endsWith('}\n'),'file ends with a newline')
 throws(()=>cc.buildConfig({...base,key:'ecs_'+'a1'.repeat(32)}),/server key/i,'a server key')
 throws(()=>cc.buildConfig({...base,key:'ecs_short'}),/server key/i,'a short server key')
 for(const [k,m] of [['','no key'],['ecp_xyz','bad public key'],['ecp_'+'A1'.repeat(32),'upper case key'],['ecp_'+'a1'.repeat(33),'long key'],['sk-123','foreign key']])throws(()=>cc.buildConfig({...base,key:k}),/key/i,m)
 throws(()=>cc.buildConfig({...base,platform:'server'}),/server/i,'a server platform')
 throws(()=>cc.buildConfig({...base,platform:'toaster'}),/platform/i,'unknown platform')
 throws(()=>cc.buildConfig({...base,project:'My Project'}),/project/i,'bad project id')
 throws(()=>cc.buildConfig({...base,client:'nodots'}),/package/i,'bad android package')
 throws(()=>cc.buildConfig({...base,platform:'ios',client:'bad_bundle'}),/bundle/i,'bad ios bundle')
 throws(()=>cc.buildConfig({...base,platform:'web',client:'web',origin:'http://app.example.org'}),/origin/i,'web origin must be https')
 throws(()=>cc.buildConfig({...base,apiBase:'http://evil.example/api/v1/'}),/API base/,'plain http API base')
 throws(()=>cc.buildConfig({...base,apiBase:'https://api.almhdy24.com/'}),/API base/,'API base without /api/v1/')
 ok(cc.buildConfig({...base,apiBase:'http://127.0.0.1:8788/api/v1/'}).api_base==='http://127.0.0.1:8788/api/v1/','local API base is allowed')
 const web=cc.buildConfig({...base,platform:'web',client:'web',origin:'https://my-app.example.org'})
 ok(web.client_id==='https://my-app.example.org','a web file uses the origin as client id')
 ok(cc.fileName('android')==='elmahdi-services.json'&&cc.fileName('ios')==='ElmahdiCloud-Info.json'&&cc.fileName('macos')==='ElmahdiCloud-Info.json'&&cc.fileName('web')==='elmahdi-config.json'&&cc.fileName('other')==='elmahdi-config.json'&&cc.fileName('linux')==='elmahdi-config.json','file names per platform')
 ok(/<script type="module">/.test(cc.webSnippet(web))&&cc.webSnippet(web).includes('elmahdi-config.json')&&!/ecp_|ecs_/.test(cc.webSnippet(web)),'web snippet is a module script and carries no key')
 ok(cc.dartSnippet(c).includes('CloudConfig.fromJson')&&cc.dartSnippet(c).includes('assets/elmahdi-services.json')&&cc.dartSnippet(web).includes('assets/elmahdi-config.json'),'dart snippet names the asset')
 for(const [file,re,m] of [['[]',/object/,'array'],['null',/object/,'null'],['{',/JSON/,'broken'],[JSON.stringify({...c,version:2}),/version/i,'unknown version'],[JSON.stringify({...c,version:'1'}),/version/i,'string version'],
   [JSON.stringify({...c,public_key:'ecs_'+'a1'.repeat(32)}),/server key/i,'server key'],[JSON.stringify({...c,public_key:'ecp_zz'}),/public key/i,'wrong key shape'],[JSON.stringify({...c,kind:'other'}),/not an Elmahdi/,'wrong kind'],
   [JSON.stringify({...c,scopes:'x'}),/scopes/,'scopes not a list'],[JSON.stringify({...c,services:[1]}),/services/,'services not strings']])throws(()=>cc.parseConfig(file),re,'parseConfig '+m)
 for(const k of Object.keys(c)){const o={...c};delete o[k];throws(()=>cc.parseConfig(JSON.stringify(o)),/Missing field|Unsupported config version/,'parseConfig without '+k)}
 ok(cc.identityProblem('android','com.example.app')===''&&cc.identityProblem('android','')===''&&cc.identityProblem('android','com')!==''&&cc.identityProblem('android','1com.app')!=='','android identity rule')
 ok(cc.identityProblem('ios','com.example.app')===''&&cc.identityProblem('ios','com_example.app')!==''&&cc.identityProblem('web','https://a.example.org')===''&&cc.identityProblem('web','https://a.example.org/x')!==''&&cc.identityProblem('web','http://a.example.org')!==''&&cc.identityProblem('linux','x')==='','ios, web and other identity rules')
 ok(JSON.stringify(cc.missingServices(['auth.start','documents.read','config.read','notices.read'],['config']))==='["auth","database"]','missing services from scopes')
 ok(api.describeAction('trash-purge:my-app/prod')==='Delete permanently · my-app/prod'&&api.describeAction('trash')==='Move to Trash','Trash rows in the audit log read well')
 // pages
 const withApp=(platform='android',client='com.example.myapp',origin='')=>{const v=structuredClone(full);v.apps=[{...(v.apps?.[0]||{}),slug:'my-app',name:'My App',platform,client,origin,enabled:1,scopes:['config.read','documents.read','mail.send']}];v.selected={...v.selected,services:['config','auth','database']};return v}
 const ConfigFiles=(await load('/components/ConfigFiles.vue')).default
 const Wizard=(await load('/components/AddAppWizard.vue')).default
 const Trash=(await load('/components/TrashPanel.vue')).default
 const mount=async(component,raw,props)=>{
  const view=api.normalizeView(raw);Object.assign(api.ctx,{project:view.selected.project||'demo',env:view.selected.env||'test',target:'',section:'apps'})
  api.view.value=view;api.session.value=true;api.loading.value=false;api.error.value=''
  const router=createRouter({history:createMemoryHistory(),routes:[{path:'/',component:{template:'<i/>'}},...Object.keys(pagesMap).map(n=>({path:'/p/:project/:env/'+n,name:n,component:comps[n]})),{path:'/welcome',name:'welcome',component:{template:'<i/>'}}]})
  await router.push('/');await router.isReady()
  const errors=[];const app=createSSRApp(component,props);app.use(router);app.config.errorHandler=e=>errors.push(e)
  return {html:await renderToString(app),errors}
 }
 let r=await mount(ConfigFiles,withApp(),{app:'my-app',keyValue:pub,scopes:['config.read','documents.read','mail.send']});check('config files android',r)
 ok(r.html.includes('elmahdi-services.json')&&r.html.includes('Download elmahdi-services.json')&&r.html.includes('Copy file')&&r.html.includes('assets/'),'android config card')
 ok(r.html.includes(pub)&&!r.html.includes('mail.send')&&!r.html.includes('ecs_'),'the file shows the public key and no server-only scope')
 r=await mount(ConfigFiles,withApp('web','web','https://my-app.example.org'),{app:'my-app',keyValue:pub});check('config files web',r)
 ok(r.html.includes('elmahdi-config.json')&&r.html.includes('type="module"')||r.html.includes('type=&quot;module&quot;')||r.html.includes('&lt;script type'),'web config shows the module snippet')
 r=await mount(ConfigFiles,withApp('ios','com.example.myapp'),{app:'my-app',keyValue:pub});check('config files ios',r)
 ok(r.html.includes('ElmahdiCloud-Info.json'),'ios file name')
 r=await mount(ConfigFiles,withApp(),{app:'my-app',keyValue:'ecs_'+'a1'.repeat(32)});check('config files refuse a server key',r)
 ok(r.html.includes('server key')&&!r.html.includes('Download')&&!r.html.includes('ecs_'),'a server key is refused and never printed')
 r=await mount(ConfigFiles,withApp(),{app:'missing-app',keyValue:pub});check('config files unknown app',r)
 ok(!r.html.includes('Download'),'no file for an app that is not in the list')
 r=await mount(ConfigFiles,withApp('web','web','<img src=x onerror=alert(1)>'),{app:'my-app',keyValue:pub});check('config files hostile origin',r)
 ok(!/<img src=x/.test(r.html)&&!r.html.includes('Download'),'a hostile origin is refused and escaped')
 // wizard
 r=await mount(Wizard,withApp(),{});check('wizard step 1',r)
 for(const needle of ['Add app','Platform','Android','iOS','Web','Use the full form'])ok(r.html.includes(needle),'wizard step 1 is missing '+needle)
 r=await mount(Wizard,withApp(),{preset:{step:2,form:{platform:'android',name:'Mine',app:'Bad_Id',client:'nodots'}}});check('wizard step 2 invalid',r)
 ok(r.html.includes('Package name')&&r.html.includes('Use lowercase letters only')&&r.html.includes('package name has at least two parts'),'step 2 shows live validation messages')
 ok(/<button class="primary" disabled[^>]*>Next/.test(r.html),'Next stays disabled while the identity is invalid')
 r=await mount(Wizard,withApp(),{preset:{step:2,form:{platform:'android',name:'Mine',app:'my-app',client:'com.example.mine'}}});check('wizard step 2 duplicate id',r)
 ok(r.html.includes('already used'),'an App ID that exists is flagged')
 r=await mount(Wizard,withApp(),{preset:{step:2,form:{platform:'web',name:'Mine',app:'my-site',client:'https://site.example.org'}}});check('wizard step 2 web',r)
 ok(r.html.includes('Origin')&&!/<button class="primary" disabled/.test(r.html),'a valid web origin enables Next')
 r=await mount(Wizard,withApp(),{preset:{step:3,form:{platform:'android',name:'Mine',app:'mine-app',client:'com.example.mine',scopes:['config.read','files.write']}}});check('wizard step 3',r)
 for(const needle of ['Remote Config only','App with accounts and data','Owner password','Register app','Turned off in this environment'])ok(r.html.includes(needle),'wizard step 3 is missing '+needle)
 ok(!r.html.includes('value="mail.send"')&&!r.html.includes('value="licenses.manage"'),'server-only scopes are not offered for a public key')
 {const sv=withApp();sv.allowed_scopes=[...new Set([...(sv.allowed_scopes||[]),'licenses.manage','mail.send'])];r=await mount(Wizard,sv,{preset:{step:3,form:{platform:'server',name:'Srv',app:'srv-app',client:'srv-app',scopes:['licenses.manage']}}});check('wizard step 3 server',r)
 ok(r.html.includes('value="licenses.manage"'),'a Server app can hold licenses.manage')}
 r=await mount(Wizard,withApp(),{preset:{step:4,form:{platform:'android',name:'Mine',app:'my-app',client:'com.example.myapp'},key:pub}});check('wizard step 4',r)
 for(const needle of ['is registered','elmahdi-services.json','Download elmahdi-services.json','I copied the key','CloudConfig.fromJson'])ok(r.html.includes(needle),'wizard result is missing '+needle)
 r=await mount(Wizard,withApp(),{preset:{step:4,form:{platform:'server',name:'Srv',app:'my-app',client:'x'},key:pub}});check('wizard step 4 server',r)
 ok(r.html.includes('server key')&&!r.html.includes('Download'),'a server app gets no file')
 for(const fx of fixtures){
  const raw=JSON.parse(readFileSync(join(here,'fixtures',fx),'utf8'))
  for(const [label,props] of [['1',{}],['2',{preset:{step:2,form:{platform:'ios'}}}],['3',{preset:{step:3}}],['4',{preset:{step:4,key:pub,form:{app:'x'}}}]])check(fx+' · wizard step '+label,await mount(Wizard,raw,props))
  check(fx+' · config files',await mount(ConfigFiles,raw,{app:raw.apps?.[0]?.slug||'x',keyValue:pub}))
 }
 // apps page offers the wizard
 r=await renderObj(comps.apps,'apps',withApp());check('apps page',r)
 ok(r.html.includes('Add app')&&r.html.includes('SDK setup'),'Apps page has the Add app button')
 // Trash
 const item=(o={})=>({project:'my-app',env:'prod',name:'My App',trashed_at:now-86400,purge_after:now+29*86400,days_left:29,purging:false,erasable_at:now-86340,bytes:123456,remote_files:2,...o})
 r=await mount(Trash,withApp(),{initial:{items:[item(),item({env:'dev',days_left:1,remote_files:0}),item({env:'stage',purging:true})],schema_outdated:false,retention_days:30}});check('trash list',r)
 for(const needle of ['my-app/prod','29 days','Less than a day','Deleting','Restore','Delete permanently','Backups do not cover console data','30 days'])ok(r.html.includes(needle),'trash list is missing '+needle)
 r=await mount(Trash,withApp(),{initial:{items:[item({project:'عميل',name:'<img src=x onerror=alert(1)>'})],schema_outdated:false,retention_days:30}});check('hostile trash names',r)
 ok(!/<img src=x/.test(r.html),'trash names are escaped')
 r=await mount(Trash,withApp(),{initial:{items:[],schema_outdated:false,retention_days:30}});check('trash empty',r)
 ok(r.html.includes('Trash is empty'),'empty trash says so')
 r=await mount(Trash,withApp(),{initial:{items:[],schema_outdated:true,retention_days:30}});check('trash schema outdated',r)
 ok(r.html.includes('ALTER TABLE')&&r.html.includes('DEPLOY-PLESK'),'schema_outdated points to the ALTER statement')
 r=await mount(Trash,withApp(),{initial:{items:[item({days_left:'x',trashed_at:'y',bytes:null,remote_files:null,name:null})],schema_outdated:false,retention_days:30}});check('trash hostile item',r)
 r=await renderObj(comps.settings,'settings',withApp());check('settings page',r)
 for(const needle of ['Move environment to Trash','Move project to Trash','Trash','Backups do not cover console data'])ok(r.html.includes(needle),'settings is missing '+needle)
 r=await renderObj(comps.settings,'settings',withApp(),{tab:'trash'});check('settings trash tab',r)
 ok(r.html.includes('Trash')&&!r.html.includes('Move environment to Trash'),'the Trash tab replaces the form')
 for(const fx of fixtures){
  const raw=JSON.parse(readFileSync(join(here,'fixtures',fx),'utf8'))
  check(fx+' · settings trash tab',await renderObj(comps.settings,'settings',raw,{tab:'trash'}))
 }
 const {errors:text}=await load('/messages.ts')
 for(const c of ['project_trashed','trashed','already_trashed','not_trashed','too_soon','purging','wrong_confirmation','schema_outdated','purge_failed'])ok(typeof text[c]==='string'&&text[c].length>20,'message for '+c)
 ok(/DEPLOY-PLESK/.test(text.schema_outdated),'schema_outdated names the doc')
}

// Feedback inbox and App data backups: no scope, empty, with data, hostile data, helpers
{
 const fbm=await load('/feedback.ts'),bk=await load('/appBackup.ts')
 const ok=(c,m)=>{cases++;if(!c)fail(m)}
 const withScope=(base,scope,{auth=true}={})=>{
  const v=structuredClone(base)
  v.apps=(v.apps||[]).map(a=>({...a,enabled:1,scopes:[...new Set([...(a.scopes||[]).filter(x=>x!==scope),scope])]}))
  v.selected={...(v.selected||{}),services:auth?[...new Set([...(v.selected?.services||[]),'auth'])]:(v.selected?.services||[]).filter(x=>x!=='auth')}
  return v
 }
 // helpers
 ok(fbm.bytes('abc')===3&&fbm.bytes('مرحبا')===10&&fbm.bytes(null)===0,'feedback: bytes counts UTF-8 bytes')
 ok(fbm.sizeText(1048576)==='1.0 MiB'&&fbm.sizeText(2048)==='2 KiB'&&fbm.sizeText(5)==='5 B'&&fbm.sizeText(NaN)==='0 B','feedback: sizeText')
 ok(fbm.kindWord('bug')==='Bug'&&fbm.kindWord('zz')==='zz'&&fbm.statusWord('resolved')==='Resolved'&&fbm.statusTone('zz')==='neutral','feedback: wording and unknown values')
 api.ctx.project='demo';api.ctx.env='test'
 const goodFile={id:'a'.repeat(32),name:'x.png',mime:'image/png',bytes:10,image:true,path:'feedback-files/'+'a'.repeat(32)+'/my-app',query:'?expires=1&sig='+'b'.repeat(64),expires:1}
 ok(fbm.fileUrl(goodFile).includes('/projects/demo/envs/test/feedback-files/')&&fbm.fileUrl({...goodFile,path:'../etc/passwd'})===''&&fbm.fileUrl({...goodFile,query:'?x=1'})===''&&fbm.fileUrl({...goodFile,path:'javascript:alert(1)'})==='','feedback: only signed feedback-file links are used as URLs')
 const t=fbm.normalizeTicket({id:5,kind:null,labels:'x',reply_list:[{body:null}],files:[{}],extra:{a:1}})
 ok(t.id==='5'&&Array.isArray(t.labels)&&t.reply_list.length===1&&t.files.length===1&&t.extra.a==='1','feedback: normalizeTicket tolerates bad data')
 ok(bk.settingsProblem(bk.defaultSettings)===''&&/5 MiB/.test(bk.settingsProblem({...bk.defaultSettings,max_bytes:5242881}))&&/at least the size/.test(bk.settingsProblem({...bk.defaultSettings,max_bytes:2048,user_quota:1024}))&&/per app/.test(bk.settingsProblem({...bk.defaultSettings,app_quota:1024})),'backups: settings are checked like the server does')
 ok(/Versions/.test(bk.settingsProblem({...bk.defaultSettings,versions:11}))&&/Versions/.test(bk.settingsProblem({...bk.defaultSettings,versions:0})),'backups: versions 1 to 10')
 ok(bk.snippet('p','e','a').includes("app: 'a'")&&fbm.snippet('p','e','a').includes("app: 'a'")&&!/ecs_/.test(bk.snippet('p','e','a')+fbm.snippet('p','e','a')),'snippets name the app and never a server key')
 const resetFb=()=>{Object.assign(fbm.feedbackState,{tickets:[],more:false,loading:false,loaded:false,problem:'',detail:null,detailProblem:'',working:false,filters:{status:'',kind:'',app:'',search:'',unread:false}});Object.assign(fbm.feedbackState.counts,{new:0,open:0,resolved:0,spam:0,unread:0})}
 const resetBk=()=>{Object.assign(bk.backupState,{app:'',loaded:false,loading:false,problem:'',top:[],stats:{backups:0,users:0,bytes:0,newest:null},settings:{...bk.defaultSettings}})}
 // every fixture, default state
 for(const fx of fixtures){
  const raw=JSON.parse(readFileSync(join(here,'fixtures',fx),'utf8'))
  resetFb();check(fx+' · feedback',await renderObj(comps.feedback,'feedback',raw))
  resetBk();check(fx+' · app backups',await renderObj(comps.appbackups,'appbackups',raw))
 }
 // no scope: the page explains how to turn it on and shows the SDK example
 resetFb();let r=await renderObj(comps.feedback,'feedback',full);check('feedback without scope',r)
 ok(r.html.includes('data-test="feedback-noscope"')&&r.html.includes('feedback.write')&&r.html.includes('CloudFeedback'),'feedback without scope explains the scope and shows the snippet')
 resetBk();r=await renderObj(comps.appbackups,'appbackups',full);check('backups without scope',r)
 ok(r.html.includes('data-test="backups-noscope"')&&r.html.includes('backup.use')&&r.html.includes('CloudBackup'),'backups without scope explains the scope and shows the snippet')
 // with scope, before the first load: skeleton, no crash
 resetFb();r=await renderObj(comps.feedback,'feedback',withScope(full,'feedback.write'));check('feedback loading',r)
 ok(r.html.includes('aria-label="Status"')&&r.html.includes('Export JSON'),'feedback shows the status chips and the export button')
 // empty inbox: empty state with the SDK snippet
 resetFb();fbm.feedbackState.loaded=true;r=await renderObj(comps.feedback,'feedback',withScope(full,'feedback.write'));check('feedback empty',r)
 ok(r.html.includes('data-test="feedback-empty"')&&r.html.includes('No feedback yet')&&r.html.includes('CloudFeedback'),'empty inbox shows the empty state and the SDK snippet')
 fbm.feedbackState.filters.search='zzz';r=await renderObj(comps.feedback,'feedback',withScope(full,'feedback.write'));check('feedback empty filtered',r)
 ok(r.html.includes('No feedback matches these filters')&&r.html.includes('Clear filters')&&!r.html.includes('CloudFeedback'),'a filtered empty list offers to clear the filters')
 // with data
 const slug=full.apps?.[0]?.slug||'a'
 const ticket=(o={})=>({id:'a'.repeat(32),app:slug,kind:'bug',status:'new',created:now,updated:now,preview:'The app closes',contact:'me@example.com',app_version:'1.2.0',platform:'android',unread:true,replies:1,attachments:2,labels:['crash'],account:false,...o})
 resetFb();Object.assign(fbm.feedbackState,{loaded:true,more:true,tickets:[ticket(),ticket({id:'b'.repeat(32),status:'resolved',unread:false,kind:'idea',preview:'Dark mode idea'}),ticket({id:'c'.repeat(32),status:'open',kind:'question',replies:0,attachments:0,labels:[]})]})
 Object.assign(fbm.feedbackState.counts,{new:1,open:1,resolved:1,spam:2,unread:1})
 r=await renderObj(comps.feedback,'feedback',withScope(full,'feedback.write'));check('feedback with data',r)
 for(const needle of ['The app closes','Bug','Idea','Question','Resolved','1 reply','2 files','crash','Load more','1 unread','Spam <b>2</b>'])ok(r.html.includes(needle),'feedback list is missing: '+needle)
 ok(/data-unread/.test(r.html)&&r.html.includes('aria-label="Unread"'),'an unread ticket has a dot with a text label')
 // detail sheet
 fbm.feedbackState.detail=fbm.normalizeTicket(ticket({message:'Crash on start',reply_list:[{n:1,created:now,body:'Fixed',mailed:true}],extra:{screen:'home'},note:'call back',installation:'d'.repeat(12),
  files:[goodFile,{...goodFile,id:'e'.repeat(32),name:'log.txt',mime:'text/plain',image:false,path:'feedback-files/'+'e'.repeat(32)+'/my-app'}]}))
 r=await renderObj(comps.feedback,'feedback',withScope(full,'feedback.write'));check('feedback detail',r)
 for(const needle of ['Crash on start','Fixed','emailed','Attachments','5 minutes','<img','Send reply','Save changes','Delete…','Internal note','Also email the reply to','screen','Device ID'])ok(r.html.includes(needle),'feedback detail is missing: '+needle)
 ok(r.html.includes('/feedback-files/')&&!/src="javascript:/.test(r.html),'attachment links point at the signed route')
 fbm.feedbackState.detail=fbm.normalizeTicket(ticket({message:'No contact',contact:''}))
 r=await renderObj(comps.feedback,'feedback',withScope(full,'feedback.write'));check('feedback detail without contact',r)
 ok(r.html.includes('left no contact')&&!r.html.includes('Also email'),'no contact: no email checkbox')
 // hostile server text
 const evil='<img src=x onerror=alert(1)>"\'&<script>alert(1)</script>'
 Object.assign(fbm.feedbackState,{tickets:[ticket({preview:evil,contact:evil,app_version:evil,labels:[evil],kind:'zz',status:'zz_new'}),ticket({preview:null,created:'x',replies:'abc',attachments:1e21,labels:null,kind:null,status:null,unread:null})],detail:fbm.normalizeTicket(ticket({message:evil+'عربي '.repeat(300),contact:evil,extra:{[evil]:evil},reply_list:[{n:1,created:'x',body:evil,mailed:false}],note:evil,files:[{...goodFile,name:evil},{...goodFile,path:'x',query:'y',name:'bad link'}]})),problem:'x'})
 r=await renderObj(comps.feedback,'feedback',withScope(full,'feedback.write'));check('hostile feedback data',r)
 ok(!/<img src=x|<script>alert/.test(r.html),'hostile feedback text is escaped')
 resetFb()
 // backups: loaded with data, auth off, hostile
 const stats={backups:3,users:2,bytes:3500000,newest:now}
 resetBk();Object.assign(bk.backupState,{app:slug,loaded:true,stats,top:[{user:'u1',backups:2,names:2,bytes:3000000,newest:now},{user:'u2',backups:1,names:1,bytes:500000,newest:now}],settings:{enabled:true,max_bytes:1048576,versions:3,user_quota:5242880,app_quota:20971520}})
 r=await renderObj(comps.appbackups,'appbackups',withScope(full,'backup.use'));check('backups with data',r)
 for(const needle of ['Stored for','Largest users','Settings','Save settings','Remove backups…','Versions kept per name','3 of the','u1','u2','SDK · Flutter','not the environment backup'])if(!r.html.includes(needle)&&needle!=='3 of the')fail('backups page is missing: '+needle)
 cases++
 ok(r.html.includes('The server never reads it'),'backups page tells the owner to encrypt on the device')
 r=await renderObj(comps.appbackups,'appbackups',withScope(full,'backup.use',{auth:false}));check('backups without Authentication',r)
 ok(r.html.includes('Authentication is off'),'backups warn when Authentication is off')
 bk.backupState.settings={enabled:false,max_bytes:1e21,versions:null,user_quota:'x',app_quota:-1};Object.assign(bk.backupState,{stats:{backups:1e21,users:null,bytes:'x',newest:'y'},top:[{user:evil,backups:null,names:'x',bytes:NaN,newest:null}]})
 r=await renderObj(comps.appbackups,'appbackups',withScope(full,'backup.use'));check('hostile backup data',r)
 ok(!/<img src=x|<script>alert/.test(r.html),'hostile backup text is escaped')
 resetBk()
 // navigation: both pages are in the menu and have titles, icons and page info
 const labels=await load('/labels.ts')
 for(const k of ['feedback','appbackups'])ok(labels.titles[k]&&labels.pageInfo[k]?.about&&labels.pageInfo[k]?.help,'labels: '+k+' has a title and page info')
 ok(labels.titles.appbackups==='App data backups'&&labels.svc.feedback==='Feedback','labels: names')
 r=await renderObj(Shell,'overview',full);check('shell with the new pages',r)
 ok(r.html.includes('data-nav="feedback"')&&r.html.includes('data-nav="appbackups"'),'both pages are in the navigation')
 const order=[...r.html.matchAll(/data-nav="([^"]+)"/g)].map(m=>m[1])
 ok(order.join(' ')==='overview apps keys config auth licenses database storage sync appbackups notifications email feedback providers ai analytics activity settings usage','sidebar follows the service groups')
 ok(!r.html.includes('desktop-scope')&&r.html.includes('Owner alerts')&&r.html.includes('Sessions'),'global bar keeps owner shortcuts and leaves app scope to pages')
 const palette=await load('/components/CommandPalette.vue');ok(!!palette.default,'command palette loads')
 ok(Object.keys(labels.titles).includes('feedback')&&Object.keys(labels.titles).includes('appbackups'),'command palette lists the new pages (it reads titles)')
 const cc=await load('/cloudConfig.ts')
 ok(cc.serviceForScope('backup.use')==='auth'&&cc.serviceForScope('feedback.write')===''&&cc.presets.some(p=>p.scopes.includes('feedback.write'))&&cc.presets.some(p=>p.scopes.includes('backup.use')),'cloudConfig: scopes and presets')
 ok(cc.missingServices(['backup.use'],['config']).join()==='auth'&&cc.missingServices(['backup.use'],['auth']).length===0,'cloudConfig: backup.use needs Authentication')
 ok(!cc.SERVER_ONLY_SCOPES.includes('feedback.write')&&!cc.SERVER_ONLY_SCOPES.includes('backup.use'),'cloudConfig: both are public-key scopes')
// Round 8: UX review additions
{
 const msg=(await load('/messages.ts')).errors
 ok(/phpMyAdmin/.test(msg.store_missing)&&/control-mysql\.sql/.test(msg.store_missing),'store_missing names phpMyAdmin and control-mysql.sql')
 ok(/phpMyAdmin/.test(msg.schema_outdated)&&/ALTER TABLE projects/.test(msg.schema_outdated),'schema_outdated names phpMyAdmin and the ALTER')
 let ran=0
 api.inform('Moved.','ok',{label:'Undo',run:()=>{ran++}})
 ok(api.toast.value==='Moved.'&&api.toastAction.value?.label==='Undo','toast carries an Undo action')
 await api.toastAction.value.run();ok(ran===1,'toast action runs')
 api.dismissToast();ok(api.toast.value===''&&api.toastAction.value===null,'dismissToast clears text and action')
 api.inform('Plain.');ok(api.toastAction.value===null,'a plain toast has no action')
 api.dismissToast()
 const ov=await renderObj(comps.overview,'overview',JSON.parse(readFileSync(join(here,'fixtures','full.json'),'utf8')));check('overview round 8',ov)
 ok(ov.html.includes('/providers')&&!ov.html.includes('Cloudflare R2'),'overview links to provider details')
 ok(ov.html.includes('Environment services')&&!ov.html.includes('All systems operational')&&!ov.html.includes('Recent activity'),'overview reports service state without duplicating the audit log')
 const diagnostics=await renderObj(comps.activity,'activity',JSON.parse(readFileSync(join(here,'fixtures','full.json'),'utf8')),{tab:'diagnostics'})
 ok(diagnostics.html.includes('Server checks')&&diagnostics.html.includes('Not checked'),'diagnostics do not claim server health without a result')
 ok(/2 collections/.test(ov.html),'overview pluralises collections')
 const dlg=readFileSync(join(here,'../../src/style.css'),'utf8')
 ok(/html:has\(dialog\[open\]\)\{overflow:hidden\}/.test(dlg),'open dialogs lock page scroll')
}
}

// Storage budget: the sentences, the field maximum, and that the old hard-coded 20 and the cut-off hint are gone from the forms
{
 const sb=await load('/storageBudget.ts')
 const ok=(c,m)=>{cases++;if(!c)fail(m)}
 const fig=(o={})=>({enabled:true,quota_mb:2048,reserve_mb:200,reserve_auto_mb:77,reserve_manual_mb:200,pool_mb:1238,granted_mb:100,share_pct:67,margin_mb:100,app_max_mb:1138,env_quota_max_mb:1238,reason:'budget',backups_worst_mb:60,...o})
 const b=o=>({settings:{enabled:true,quota_mb:2048,reserve_mb:200,share_pct:67,margin_mb:100,version:1},figures:fig(o),apps:{},new_app_max_mb:1138,legacy_max_mb:20,free_mb:900,disk_total_mb:null,measured_at:null,external_mb:0,disk_quota_mb:null,warnings:[],slots:4})
 ok(sb.whyMax(null,20).includes('20 MiB')&&sb.whyMax(b({reason:'legacy'}),20).includes('storage budget'),'legacy sentence')
 const w=sb.whyMax(b(),1138,0)
 ok(w.includes('1,138 MiB')&&w.includes('2,048 MiB')&&w.includes('200 MiB')&&w.includes('67%')&&w.includes('1,238 MiB')&&w.includes('100 MiB already granted'),'the sentence names quota, reserve, share, pool and what others hold: '+w)
 ok(sb.whyMax(b(),1238,100).includes('minus 0 MiB already granted'),'an app\'s own limit is not counted against itself')
 ok(sb.whyMax(b({reason:'no_quota'}),20).includes('no hosting quota')&&sb.whyMax(b({reason:'no_measurement'}),20).includes('Measure now'),'explains why it stays at 20')
 ok(sb.fieldMax(1138,20)===1138&&sb.fieldMax(0,300)===300&&sb.fieldMax(NaN,NaN)===20&&sb.fieldMax(5,NaN)===5,'a field never forbids the value an app already has, and survives hostile numbers')
 ok(/R2/.test(sb.localHint)&&/database and backups/.test(sb.localHint)&&!/\.\.\.|…$/.test(sb.localHint),'the hint says R2 and shared disk and is a complete sentence')
 for(const k of ['over_budget','near_budget','backups_headroom','free_low','stale_measurement','no_quota','no_measurement'])ok(typeof sb.warningText[k]==='string'&&sb.warningText[k].length>20,'warning text '+k)
 const apps=readFileSync(join(here,'../../src/pages/Apps.vue'),'utf8'),set=readFileSync(join(here,'../../src/pages/Settings.vue'),'utf8')
 ok(!/min="0" max="20"/.test(apps)&&/:max="localMax"/.test(apps)&&!/min="1" max="20"/.test(set)&&/:max="quotaMax"/.test(set),'no field keeps a hard-coded 20')
 ok(apps.includes('{{localHint}}')&&!apps.includes('Local also counts against the project quota. R2'),'the old cut-off hint is replaced')
 const card=readFileSync(join(here,'../../src/components/StorageBudgetCard.vue'),'utf8')
 ok(card.includes('form.quota')&&card.includes('form.reserve')&&card.includes('form.share')&&card.includes('form.margin')&&card.includes('storage-budget-settings'),'owner card has quota, reserve, share and margin fields')
}
// Backups per store (A1): every store is listed with counts, an empty backup and an app without a backup are obvious,
// and the Overview names the app whose data has no backup.
{
 const ok=(c,m)=>{cases++;if(!c)fail(m)}
 const raw=JSON.parse(readFileSync(join(here,'fixtures','full.json'),'utf8'))
 const now=Math.floor(Date.now()/1000),z={users:0,documents:0,files:0,bytes:0}
 raw.backup_sets=[{app:null,name:'Shared',live:z,backups:[{...z,bytes:4096,created:now,digest:'a'.repeat(64)}]},
  {app:'alpha',name:'Alpha',live:{users:1,documents:5,files:0,bytes:8192},backups:[{...z,bytes:4096,created:now,digest:'b'.repeat(64)}]},
  {app:'beta',name:'Beta',live:{users:2,documents:1,files:0,bytes:8192},backups:[]}]
 const act=await renderObj(comps.activity,'activity',raw,{tab:'backups'});check('backups per store',act)
 ok(/Shared store/.test(act.html)&&/Alpha/.test(act.html)&&/Beta/.test(act.html),'every store is listed')
 ok(/1 user · 5 documents · 0 files/.test(act.html),'live counts per store')
 ok(/Empty/.test(act.html),'an empty backup of a store with data is flagged')
 ok(/No backup yet, and this store holds data/.test(act.html),'a store with data and no backup is flagged')
 ok(!/environment SQLite file plus its Local files/.test(act.html),'the old backup sentence is gone')
 const ovRaw=JSON.parse(readFileSync(join(here,'fixtures','full.json'),'utf8'))
 ovRaw.backup={created:now,bytes:10};ovRaw.backup_stores=[{app:null,name:'Shared',has_data:false,backup:{created:now,bytes:10}},
  {app:'alpha',name:'Alpha',has_data:true,backup:{created:now-8*86400,bytes:10}},{app:'beta',name:'Beta',has_data:true,backup:null},{app:'idle',name:'Idle',has_data:false,backup:null}]
 const ov=await renderObj(comps.overview,'overview',ovRaw);check('overview backups per store',ov)
 ok(/Beta<\/bdi>: no backup/.test(ov.html)&&/Alpha<\/bdi>: backup is more than 7 days old/.test(ov.html)&&!/Idle/.test(ov.html),'overview names each uncovered app, not empty ones')
 const src=readFileSync(join(here,'../../src/api.ts'),'utf8')
 ok(/digest,password,\.\.\.\(target\?\{target\}:\{\}\)/.test(src),'backup download sends the target')
}
// A3: an app at its own daily limit is Critical even when the sum over all apps looks small, with refusals and the reset time.
{
 const ok=(c,m)=>{cases++;if(!c)fail(m)}
 const raw=JSON.parse(readFileSync(join(here,'fixtures','full.json'),'utf8'))
 const day=new Date().toISOString().slice(0,10)
 const base=raw.apps?.[0]||{}
 raw.apps=[{...base,slug:'shop',name:'Shop',enabled:1,daily:1000},{...base,slug:'big',name:'Big',enabled:1,daily:200000},{...base,slug:'half',name:'Half',enabled:1,daily:100}]
 raw.usage=[{app:'shop',day,metric:'requests',count:1000,units_in:0,units_out:0,cost:0,failures:0},{app:'shop',day,metric:'refused.daily_limit',count:34,units_in:0,units_out:0,cost:0,failures:0},
  {app:'half',day,metric:'requests',count:85,units_in:0,units_out:0,cost:0,failures:0}]
 raw.backup_stores=[{app:null,name:'Shared',has_data:false,backup:{created:Math.floor(Date.now()/1000),bytes:1}}]
 const ov=await renderObj(comps.overview,'overview',raw);check('overview app at its limit',ov)
 const t=ov.html.replace(/<[^>]*>/g,' ').replace(/\s+/g,' ')
 ok(!/All systems operational/.test(t)&&/Action required/.test(t),'an app at 100% is not green')
 ok(/Shop is at 1,000 of 1,000 requests today/.test(t)&&/GMT\+2, Khartoum/.test(t),'names the app and the reset time in Khartoum time: '+t.slice(t.indexOf('Shop is'),t.indexOf('Shop is')+200))
 ok(t.indexOf('Shop is at')<t.indexOf('Half is at'),'critical app precedes warnings')
 ok(/Half is at 85 of 100 requests today/.test(t),'warning from 80%')
 ok(/Shop refused 34 requests today/.test(t)&&/daily limit 34/.test(t),'refused requests are shown')
 ok(/Requests 1,085/.test(t),'environment request total uses the same grouping as the app quota')
 ok(/Busiest app today: Shop/.test(t.replace(/ : /g,': '))&&!/201,100/.test(t),'the summary measures one app, not a sum over apps')
}
// D10: key labels, last use and status.
{
 const ok=(c,m)=>{cases++;if(!c)fail(m)}
 const raw=JSON.parse(readFileSync(join(here,'fixtures','full.json'),'utf8'))
 const now=Math.floor(Date.now()/1000)
 raw.key_labels=true
 raw.keys=[{id:'aaaa1111bbbb2222',app:raw.apps?.[0]?.slug||'demo',kind:'public',scopes:'["config.read"]',created:now-90*86400,revoked:null,label:'Official 1.6.2',last_used:now-3600},
  {id:'cccc3333dddd4444',app:raw.apps?.[0]?.slug||'demo',kind:'public',scopes:'["config.read"]',created:now-86400,revoked:null,label:'تجربة',last_used:null},
  {id:'eeee5555ffff6666',app:raw.apps?.[0]?.slug||'demo',kind:'public',scopes:'["config.read"]',created:now-200*86400,revoked:null,label:'',last_used:now-40*86400}]
 const r=await renderObj(comps.keys,'keys',raw);check('hostile keys with labels (Arabic label)',r)
 const t=r.html.replace(/<[^>]*>/g,' ').replace(/\s+/g,' ')
 ok(/Official 1\.6\.2/.test(t)&&/No label/.test(t)&&/<bdi dir="auto">تجربة<\/bdi>/.test(r.html),'labels shown, Arabic in bdi dir=auto')
 ok(/In use/.test(t)&&/Never used/.test(t)&&/Idle/.test(t)&&/Today/.test(t)&&/40 days ago/.test(t),'status and last use per key: '+t.slice(t.indexOf('Label'),t.indexOf('Label')+400))
 ok(r.html.includes('data-mobile="summary"')&&r.html.includes('class="mobile-meta"')&&r.html.includes('Copy Key ID')&&r.html.includes('>Details</button>'),'key summary keeps copy and disclosure controls')
 ok(/Add label/.test(t)&&/Rename/.test(t),'label actions')
 delete raw.key_labels
 const old=await renderObj(comps.keys,'keys',raw);check('hostile keys before the migration (Arabic label)',old)
 ok(!/Never used|Add label/.test(old.html),'without key_meta (MySQL before the migration) no status guess and no label action')
}
// B2: the data scope is chosen on the page (also on a phone), and data kept by an app is pointed to from the shared scope.
{
 const ok=(c,m)=>{cases++;if(!c)fail(m)}
 const raw=JSON.parse(readFileSync(join(here,'fixtures','full.json'),'utf8'))
 const base=raw.apps?.[0]||{}
 raw.apps=[{...base,slug:'own',name:'Own',share_auth:0,share_data:0},{...base,slug:'shared',name:'Shared app',share_auth:1,share_data:1}]
 raw.users=[];raw.private_stores=[{app:'own',name:'Own',users:3,documents:5,files:0}]
 const r=await renderObj(Shell,'auth',raw)
 check('auth with private stores',r)
 const t=r.html.replace(/<[^>]*>/g,' ').replace(/\s+/g,' ')
 ok(/class="page-scope"/.test(r.html)&&/Data store/.test(t)&&/Own \(own data\)/.test(t),'visible scope picker on the page')
 ok(/Some apps keep their own users, not shown here/.test(t)&&/Own \(3\)/.test(t)&&/app=own/.test(r.html),'points to the app that holds the users')
 const d=await renderObj(Shell,'database',raw)
 ok(/Some apps keep their own documents/.test(d.html.replace(/<[^>]*>/g,' '))&&/\(5\)/.test(d.html),'database too')
 const sel=await renderObj(Shell,'auth',raw,{},'own')
 ok(!/Some apps keep their own/.test(sel.html)&&/Private to this app/.test(sel.html),'with an app selected: no pointer, scope explained')
}
// Phase C language checks (docs/AUDIT/REVIEW-2026-12-23.md).
{
 const ok=(c,m)=>{cases++;if(!c)fail(m)}
 const src=f=>readFileSync(join(here,'../../src',f),'utf8')
 const labels=await load('/labels.ts')
 for(const [raw,want] of [['sync-link','Change sync link'],['app-archive:temp-app','Archive app · temp-app'],['app-delete:temp-app','Delete app · temp-app'],['app-restore:x','Restore app · x'],['app-purge:x','Erase app permanently · x'],['license-api:issue:ab12','License admin API · issue · ab12']])
  ok(api.describeAction(raw)===want,'C2: audit label for '+raw+': '+api.describeAction(raw))
 for(const a of ['app-archive','app-restore','app-delete','app-purge','sync-link','key-label'])ok(typeof labels.done[a]==='string'&&labels.done[a]!=='Saved.','C2: toast for '+a)
 ok(labels.licenseEvents.invited==='Code issued'&&labels.licenseEvents.extend==='Extended'&&/licenseEvents\[r\.action\]/.test(src('pages/Licenses.vue')),'C3: license events use license-admin wording')
 for(const f of ['messages.ts','sync.ts','pages/Sync.vue'])ok(!/(?<![A-Za-z_])[Ll]icences?(?![A-Za-z_])/.test(src(f)),'C4: UI text says license in '+f)
 ok(/licence_required:/.test(src('messages.ts')),'C4: the API code licence_required is kept')
 {const raw=JSON.parse(readFileSync(join(here,'fixtures','full.json'),'utf8'));raw.users=[]
  const r=await renderObj(comps.auth,'auth',raw);const t=r.html.replace(/<[^>]*>/g,' ')
  ok(/No users yet\./.test(t)&&!/latest 0 users/.test(t),'C5: no "latest 0 users"')}
 ok(/\.actions:not\(dialog \.actions\)\{inset-block-end:calc\(var\(--tab-height\)/.test(src('style.css')),'C7: sticky page actions clear the phone navigation bar')
 {const o=src('pages/Overview.vue');ok(o.indexOf('id="att-title"')<o.indexOf('<InlineBanner v-if="singleEnv"'),'C9: Needs attention comes before the Add environment banner')}
 ok(/@media\(min-width:1024px\)\{[^@]*\.block-btn\{inline-size:auto/.test(src('style.css')),'C9: single buttons are not stretched on desktop')
 ok(/<details[^>]*><summary>Connect your app: SDK snippets<\/summary><SdkSnippets\/><\/details>/.test(src('pages/Keys.vue')),'C8: Keys SDK snippets behind a disclosure')
 ok(/<summary>Show the Dart code<\/summary><CodeSnippet lang="dart" label="Check or redeem a license"/.test(src('pages/Licenses.vue'))&&/:secondary="\['Features','Devices'\]"/.test(src('pages/Licenses.vue')),'C8: Licenses code behind a disclosure, long columns secondary on phones')
 {const raw=JSON.parse(readFileSync(join(here,'fixtures','full.json'),'utf8'));raw.logs=[{id:9,action:'revoke:ab12cd34ef56ab78',created:1766400000}];raw.logs_more=true
  const r=await renderObj(comps.activity,'activity',raw);check('activity audit filter',r)
  const t=r.html.replace(/<[^>]*>/g,' ').replace(/\s+/g,' ')
  ok(/Filter activity/.test(r.html)&&/Revoke key · ab12cd34ef56ab78/.test(t)&&/Older/.test(t),'audit: item names, filter and paging')}
 {const raw=JSON.parse(readFileSync(join(here,'fixtures','full.json'),'utf8'));raw.alerts={email:'owner@example.com'}
  const r=await renderObj(comps.settings,'settings',raw);check('settings alerts',r)
  ok(/Alert email/.test(r.html)&&/owner@example\.com/.test(r.html),'alerts: the address is shown on Settings')}
 ok(!/' ← '/.test(src('pages/Settings.vue'))&&/\(a\[k\]\|\|'—'\)\+' → '\+\(b\[k\]/.test(src('pages/Settings.vue')),'C1: Review changes reads old → new')
}
// D5 to D9: Analytics shows actives, uniques, retention and the funnel when the report carries insights, and stays as before without.
{
 const ok=(c,m)=>{cases++;if(!c)fail(m)}
 const raw=JSON.parse(readFileSync(join(here,'fixtures','full.json'),'utf8'))
 const rep={...(raw.report||{}),from:'2026-12-01',to:'2026-12-10',today:'2026-12-23',minimum:'2026-11-24',app:'',offset:0,more:false,rows:[],environments:[],daily:[],event:'',
  events:[{name:'app_open',total:1200,latest:'2026-12-10'},{name:'purchase',total:4,latest:'2026-12-01'}]}
 raw.report={...rep,insights:{active:[{day:'2026-12-01',active:10,new:10},{day:'2026-12-02',active:4,new:0}],uniques:[{name:'app_open',uniques:1010},{name:'purchase',uniques:4}],
  props:[],versions:[],retention:[{day:'2026-12-01',size:10,d1:4,d7:2},{day:'2026-12-22',size:5,d1:null,d7:null}],funnel:[]}}
 const r=await renderObj(comps.analytics,'analytics',raw);check('analytics with insights',r)
 const t=r.html.replace(/<[^>]*>/g,' ').replace(/\s+/g,' ')
 ok(/Active installations/.test(t)&&/4 active \(2026-12-02\)/.test(t)&&/New in this period 10/.test(t),'D6: daily actives')
 ok(/Unique installations/.test(t)&&/1010/.test(t),'D6: unique installations column')
 ok(/Retention/.test(t)&&/40%/.test(t)&&/20%/.test(t)&&/Not yet/.test(t),'D8: retention with not-yet cohorts')
 ok(/Funnel/.test(t)&&/Step 1/.test(t)&&/Show funnel/.test(t),'D8: funnel builder')
 raw.report=rep
 const old=await renderObj(comps.analytics,'analytics',raw);check('analytics without insights',old)
 ok(!/Active installations|Retention|Unique installations/.test(old.html),'no insights sections before the migration')
}
// Provider tests: a Test button on each configured, enabled provider that has an end-to-end test.
{
 const ok=(c,m)=>{cases++;if(!c)fail(m)}
 const raw=JSON.parse(readFileSync(join(here,'fixtures','full.json'),'utf8'))
 raw.providers=[{service:'r2',enabled:1,settings:{account:'a'.repeat(32),bucket:'b'},updated:1},{service:'gemini',enabled:1,settings:{},updated:1},{service:'openai',enabled:0,settings:{},updated:1}]
 const r=await renderObj(comps.providers,'providers',raw);check('providers with tests',r)
 ok((r.html.match(/>Test</g)||[]).length===2,'Test on R2 and Gemini, not on the disabled OpenAI or unconfigured Resend')
 ok(typeof (await load('/labels.ts')).actions['provider-test']==='string','audit label for provider tests')
}
// Delete is offered for revoked keys only (revoke is the archive step).
{
 const ok=(c,m)=>{cases++;if(!c)fail(m)}
 const raw=JSON.parse(readFileSync(join(here,'fixtures','full.json'),'utf8'));const app=raw.apps?.[0]?.slug||'demo'
 raw.keys=[{id:'aaaa1111bbbb2222',app,kind:'public',scopes:'["config.read"]',created:1,revoked:null,label:'',last_used:null},
  {id:'cccc3333dddd4444',app,kind:'public',scopes:'["config.read"]',created:1,revoked:2,label:'',last_used:null}]
 const r=await renderObj(comps.keys,'keys',raw);check('keys delete',r)
 ok((r.html.match(/>Delete</g)||[]).length===1 && (r.html.match(/>Revoke</g)||[]).length===1,'Delete on the revoked key only, Revoke on the active one')
}
// Unlimited daily requests: daily 0 shows as no limit and never as a warning.
{
 const ok=(c,m)=>{cases++;if(!c)fail(m)}
 const raw=JSON.parse(readFileSync(join(here,'fixtures','full.json'),'utf8'));const day=new Date().toISOString().slice(0,10);const base=raw.apps?.[0]||{}
 raw.apps=[{...base,slug:'big',name:'Big',enabled:1,daily:0}];raw.usage=[{app:'big',day,metric:'requests',count:250000,units_in:0,units_out:0,cost:0,failures:0}]
 const r=await renderObj(comps.overview,'overview',raw);check('overview unlimited app',r)
 const t=r.html.replace(/<[^>]*>/g,' ').replace(/\s+/g,' ')
 ok(/250,000 · No limit requests/.test(t)&&!/Big<\/bdi> is at/.test(r.html),'an unlimited app shows its count with no limit and no warning: '+t.slice(t.indexOf('Busiest'),t.indexOf('Busiest')+80))
 ok(/0 = unlimited/.test(readFileSync(join(here,'../../src/pages/Apps.vue'),'utf8')),'the Apps form explains 0')
}
// Rotating a key never sends the form's app; the one-time config names the key's own app.
{
 const ok=(c,m)=>{cases++;if(!c)fail(m)}
 const keys=readFileSync(join(here,'../../src/pages/Keys.vue'),'utf8'),apiSrc2=readFileSync(join(here,'../../src/api.ts'),'utf8')
 ok(/if\(action\.value!=='issue'\)return change\(action\.value,\{password,key_id:id\.value\}\)/.test(keys),'rotate and revoke send only the key id')
 ok(apiSrc2.includes('app:key?.app||input.app||undefined}'),'the secret dialog prefers the key\'s own app')
}
{
 const expect=(v,m)=>{cases++;if(!v)fail(m)}
 const s=await load('/sync.ts'),b=await load('/appBackup.ts'),f=await load('/feedback.ts'),p=await load('/push.ts')
 let release
 const wait=new Promise(resolve=>release=resolve)
 globalThis.fetch=async()=>{await wait;return reply(200,{ok:true,tickets:[{}],ticket:{id:'old'},messages:[{}],allowed:true})()}
 const pending=[s.loadSync('same'),b.loadBackupStats('same'),f.loadTickets(),f.openTicket('old'),p.loadDevices('same'),p.loadMessages('same'),p.dryRun('same',{type:'all'})]
 api.ctx.env='other'
 release();await Promise.all(pending)
 expect(!s.syncState.loaded&&!b.backupState.loaded&&!f.feedbackState.detail&&!f.feedbackState.tickets.length&&!p.pushState.summary&&!p.pushState.preview&&!p.pushState.messages.length,'ignore previous environment replies')
 globalThis.fetch=reply(200,{ok:true,tickets:[{}],messages:[{}]})
 await Promise.all([s.loadSync('same'),b.loadBackupStats('same'),f.loadTickets(),p.loadMessages('same')])
 f.feedbackState.filters.app='next'
 const next=[s.loadSync('next'),b.loadBackupStats('next'),p.loadMessages('next')]
 expect(!s.syncState.loaded&&!b.backupState.loaded&&!f.feedbackState.tickets.length&&!p.pushState.messages.length,'clear previous app immediately')
 await Promise.all(next)
 api.ctx.project='another'
 expect(!s.syncState.loaded&&!b.backupState.loaded&&!p.pushState.messages.length,'clear previous project')
}
// Functional regressions
async function setupPage(component,props={}){
 let state
 const wrapped={...component,setup(p,c){state=component.setup({...p,...props},c);return state}}
 await renderObj(wrapped,'apps',JSON.parse(readFileSync(join(here,'fixtures','full.json'),'utf8')))
 return state
}
{
 const Wizard=(await load('/components/AddAppWizard.vue')).default
 const w=await setupPage(Wizard,{preset:{step:3,form:{platform:'server',name:'Srv',app:'srv-app',client:'srv-app',scopes:['mail.send']}}})
 const calls=[]
 globalThis.fetch=async url=>{calls.push(url.split('/').pop());return reply(200,{ok:true,selected:{project:'demo',env:'test'}})()}
 await w.register()
 cases++;if(w.step.value!==4||w.key.value||calls.join()!=='application,view')fail('server-only registration must finish and refresh without a key')
}
{
 const page=await setupPage(comps.sync)
 const {syncState}=await load('/sync.ts')
 syncState.switches={effective:{sync_enabled:false,relay_enabled:false,min_protocol:8},published:{sync_enabled:{value:true,rules:1},sync_relay_enabled:{value:true,rules:1},sync_min_protocol:{value:2,rules:1}}}
 page.openSwitches()
 cases++;if(!page.switchForm.sync_enabled||!page.switchForm.sync_relay_enabled||page.switchForm.sync_min_protocol!==2)fail('sync editor must use published defaults')
 let sent
 globalThis.fetch=async(url,opt)=>{if(url.endsWith('/sync-switches'))sent=JSON.parse(opt.body);return reply(200,{ok:true})()}
 await page.stopNow()
 cases++;if(sent?.sync_enabled!==false||!sent.sync_relay_enabled||sent.sync_min_protocol!==2)fail('stop must preserve published relay and protocol')
}
{
 const push=await load('/push.ts')
 const page=await setupPage((await load('/components/PushPanel.vue')).default)
 globalThis.fetch=reply(200,{ok:true,allowed:true,audience:5})
 await push.dryRun('one',{type:'all'})
 cases++;if(!push.pushState.preview?.allowed)fail('fresh dry run missing')
 let release
 globalThis.fetch=()=>new Promise(resolve=>release=()=>resolve(reply(200,{ok:true,allowed:true})()))
 const old=push.dryRun('one',{type:'all'})
 page.confirmOpen.value=true
 page.refreshPreview()
 clearTimeout(page.timer)
 cases++;if(push.pushState.preview||page.confirmOpen.value)fail('invalidate preview and confirmation before debounce')
 release();await old
 cases++;if(push.pushState.preview)fail('ignore superseded dry run')
 let sends=0
 globalThis.fetch=async()=>{sends++;return reply(200,{ok:true})()}
 await page.send('').catch(()=>{})
 cases++;if(sends)fail('send requires a current dry run')
}
{
 const out=await render(comps.apps,'apps','full.json')
 cases++;if(!out.html.includes('>Delete app<'))fail('active app delete action missing')
 for(const failed of [false,true]){
  const page=await setupPage(comps.apps)
  api.ctx.env='prod'
  page.life.value={mode:'delete',app:{name:'Example App',slug:'example'}}
  const calls=[]
  globalThis.fetch=async(url,opt)=>{
   const action=url.split('/').pop()
   calls.push([action,JSON.parse(opt.body)])
   return failed&&action==='app-delete'?reply(409,{ok:false,code:'stale'})():reply(200,{ok:true})()
  }
  cases++;if(page.lifeTyped?.value!=='Example App')fail('production delete requires app name')
  await page.runLife('test-password').catch(()=>{})
  cases++;if(calls.map(c=>c[0]).join()!=='app-archive,app-delete,view'||calls[1][1].version!==calls[0][1].version+1||calls[1][1].confirm!=='example'||calls.slice(0,2).some(([,b])=>b.password!=='test-password'||b.app!=='example'))fail('archive then schedule with new version')
  cases++;if(failed&&!/archived.*deletion/i.test(api.error.value))fail('partial deletion outcome missing')
 }
}
{
 await setupPage(comps.apps)
 api.dismissToast()
 const actions=[]
 globalThis.fetch=async url=>{
  const action=url.split('/').pop()
  actions.push(action)
  return action==='view'?reply(503,{ok:false})():reply(200,{ok:true})()
 }
 await api.change('draft',{draft:[]})
 cases++;if(!api.error.value.includes('Saved, but the page could not be refreshed')||api.toast.value&&api.toastTone.value==='ok')fail('saved plus failed refresh needs persistent warning without success toast')
 globalThis.fetch=async url=>{actions.push(url.split('/').pop());return reply(200,{ok:true})()}
 await api.refresh()
 cases++;if(api.error.value||actions.join()!=='draft,view,view')fail('retry must only repeat read')
}
{
 const config=await setupPage(comps.config),db=await setupPage(comps.database)
 let requests=0
 globalThis.fetch=async()=>{requests++;return reply(200,{ok:true})()}
 for(const field of ['Default','Targeting','Schema','Document']){
  const isConfig=field==='Default'||field==='Targeting'
  config.type.value='json';config.value.value='{}';config.rules.value='[]'
  db.op.value=field==='Schema'?'schema':'edit'
  const input=isConfig?(field==='Default'?config.value:config.rules):db.json
  input.value='{broken'
  api.error.value=''
  await (isConfig?config.save():db.submit()).catch(()=>{})
  cases++;if(!api.error.value.includes(field)||!api.error.value.includes('JSON')||input.value!=='{broken'||requests)fail(field+' JSON needs a visible field error and retained input')
 }
}
// A failing provider test must show its error: runTest goes through run(), which sets the visible error for the dialog.
{
 const ok=(c,m)=>{cases++;if(!c)fail(m)}
 const src=readFileSync(join(here,'../../src/pages/Providers.vue'),'utf8')
 const body=src.slice(src.indexOf('async function runTest'),src.indexOf('</script>'))
 ok(/await run\(async\(\)=>\{[\s\S]*request<Record<string,unknown>>\('provider-test'/.test(body),'provider test errors are shown (request wrapped in run)')
}
await server.close()
if(process.env.LATIN)for(const [k,v] of latin)console.log('LATIN',v.split(' · ').slice(-1)[0],'|',k)
console.log(cases+' checks, '+failures+' failures')
process.exit(failures?1:0)
