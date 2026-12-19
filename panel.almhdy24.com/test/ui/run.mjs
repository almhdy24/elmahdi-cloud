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
 const raw=JSON.parse(readFileSync(join(here,'fixtures',fixture),'utf8'))
 const view=api.normalizeView(raw)
 Object.assign(api.ctx,{project:view.selected.project||'demo',env:view.selected.env||'test',target:'',section:name})
 api.view.value=view;api.session.value=true;api.loading.value=false;api.error.value=''
 const router=createRouter({history:createMemoryHistory(),routes:[...Object.keys(pagesMap).map(n=>({path:'/p/:project/:env/'+n,name:n,component:comps[n]})),{path:'/login',component:{template:'<i/>'}},{path:'/:p(.*)*',component:{template:'<i/>'}}]})
 await router.push({name,params:{project:api.ctx.project,env:api.ctx.env},query});await router.isReady()
 const errors=[]
 const app=createSSRApp(component);app.use(router)
 app.config.errorHandler=e=>errors.push(e)
 const html=await renderToString(app)
 return {html,errors}
}
function check(label,{html,errors}){
 cases++
 if(errors.length)return fail(label+' threw: '+errors[0]?.message)
 const text=html.replace(/<style[\s\S]*?<\/style>|<script[\s\S]*?<\/script>/g,'').replace(/<!--[\s\S]*?-->/g,'')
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
// Pure helpers
const f=await load('/format.ts')
const eq=(a,b,l)=>{cases++;if(a!==b)fail(l+': got '+JSON.stringify(a)+' expected '+JSON.stringify(b))}
eq(f.formatQty(20,0),'⁦20⁩ · بدون حد','no limit')
eq(f.qtyBytes(20971520,0),'⁦20 MiB⁩ · بدون حد','bytes no limit')
eq(f.qtyBytes(20971520,1073741824),'⁦20 MiB / 1 GiB⁩','bytes with limit')
eq(f.pctOf(5,0),null,'pct none');eq(f.pctOf(5,10),50,'pct')
eq(f.bytesText(NaN),'0 B','nan bytes')
await server.close()
console.log(cases+' checks, '+failures+' failures')
process.exit(failures?1:0)
