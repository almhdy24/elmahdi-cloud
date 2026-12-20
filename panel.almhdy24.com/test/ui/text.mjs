// Prints the text a user sees on one page. Usage: node test/ui/text.mjs <page> [fixture.json]
import {createServer} from 'vite'
import {createSSRApp} from 'vue'
import {renderToString} from 'vue/server-renderer'
import {createRouter,createMemoryHistory} from 'vue-router'
import {readFileSync} from 'node:fs'
import {fileURLToPath} from 'node:url'
import {dirname,join} from 'node:path'
const here=dirname(fileURLToPath(import.meta.url)),store=new Map()
globalThis.location={hostname:'ui-test',href:'http://ui-test/',origin:'http://ui-test'}
globalThis.localStorage={getItem:k=>store.get(k)??null,setItem:(k,v)=>store.set(k,String(v)),removeItem:k=>store.delete(k)}
globalThis.window=globalThis
const [page='overview',fixture='full.json']=process.argv.slice(2)
const files={overview:'Overview',config:'Config',apps:'Apps',keys:'Keys',licenses:'Licenses',database:'Database',auth:'Resources',storage:'Resources',objects:'Resources',activity:'Activity',usage:'Usage',settings:'Settings',email:'Email',providers:'Providers',ai:'Ai',analytics:'Analytics',notifications:'Notifications',feedback:'Feedback',appbackups:'AppBackups'}
const server=await createServer({root:join(here,'../../src'),configFile:join(here,'../../vite.config.ts'),appType:'custom',logLevel:'error',server:{middlewareMode:true,hmr:false,watch:null},optimizeDeps:{noDiscovery:true,include:[]}})
const api=await server.ssrLoadModule('/api.ts')
const comp=(await server.ssrLoadModule('/pages/'+files[page]+'.vue')).default
const view=api.normalizeView(JSON.parse(readFileSync(join(here,'fixtures',fixture),'utf8')))
Object.assign(api.ctx,{project:view.selected.project||'demo',env:view.selected.env||'test',target:'',section:page})
api.view.value=view;api.session.value=true
const router=createRouter({history:createMemoryHistory(),routes:[...Object.keys(files).filter(n=>n!==page).map(n=>({path:'/p/:project/:env/'+n,name:n,component:{template:'<i/>'}})),{path:'/p/:project/:env/'+page,name:page,component:comp},{path:'/:p(.*)*',component:{template:'<i/>'}}]})
await router.push({name:page,params:{project:api.ctx.project,env:api.ctx.env}});await router.isReady()
const html=await renderToString(createSSRApp(comp).use(router))
console.log(html.replace(/<style[\s\S]*?<\/style>|<svg[\s\S]*?<\/svg>/g,'').replace(/<(\/?(p|li|h\d|div|section|tr|dt|dd|button|a|label|small|summary))\b[^>]*>/g,'\n').replace(/<[^>]*>/g,'').replace(/&#39;/g,"'").replace(/&amp;/g,'&').replace(/\n\s*\n+/g,'\n'))
await server.close()
