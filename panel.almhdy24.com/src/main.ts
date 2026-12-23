import {createApp,watch} from 'vue'
import {createRouter,createWebHashHistory} from 'vue-router'
import Shell from './Shell.vue'
import {reportFault,ctx,view,session,refresh,request,resetPage,titles,error,secret,forgetSecret,
 bindRouter,validSlug,errorCode,errorStatus,lastContext,loading,sessionLost,friendly} from './api'
import '@fontsource/roboto/latin-400.css'
import '@fontsource/roboto/latin-500.css'
import {applyTheme} from './theme'
import './style.css'
import './ui.css'
import './firebase.css'
applyTheme()

const modules=import.meta.glob<{default:import('vue').Component}>('./pages/*.vue')
const pages:Record<string,string>={
 overview:'Overview',config:'Config',apps:'Apps',keys:'Keys',licenses:'Licenses',database:'Database',
 auth:'Resources',storage:'Resources',objects:'Resources',activity:'Activity',usage:'Usage',
 settings:'Settings',email:'Email',providers:'Providers',ai:'Ai',analytics:'Analytics',notifications:'Notifications',feedback:'Feedback',appbackups:'AppBackups',sync:'Sync'
}
const router=createRouter({history:createWebHashHistory(),routes:[
 {path:'/login',component:()=>import('./pages/Login.vue')},
 ...Object.entries(pages).map(([name,page])=>({
  path:'/p/:project/:env/'+name,component:modules['./pages/'+page+'.vue'],name
 })),
 ...['security','recovery'].map(section=>({path:'/p/:project/:env/'+section,redirect:(to:import('vue-router').RouteLocationGeneric)=>({name:'activity',params:to.params,query:{...to.query,tab:section==='security'?'sessions':'backups'}})})),
 {path:'/welcome',name:'welcome',component:{template:''}},
 {path:'/:section',name:'shortcut',component:{template:''}},
 {path:'/:pathMatch(.*)*',redirect:'/overview'}
]})
bindRouter(router)
router.beforeEach(async to=>{
 if(sessionLost.value)return false
 if(secret.value)return false
 forgetSecret()
 if(to.path==='/login')return session.value?'/overview':true
 if(!session.value){
  try{await request('sessions');session.value=true}
  catch(e){
   // Having no session is the normal first state: show the login form, not an error chip.
   if(errorCode.value==='session'){errorCode.value='';errorStatus.value=0}
   else error.value=friendly(e)
   return {path:'/login',query:{to:to.fullPath}}
  }
 }
 if(to.name==='shortcut'){
  const shortcut=String(to.params.section)
  const tab=shortcut==='security'?'sessions':shortcut==='recovery'?'backups':''
  const name=tab?'activity':Object.hasOwn(pages,shortcut)?shortcut:'overview'
  let params=lastContext()
  if(!params){
   loading.value=true
   try{
    const {selected}=await request<{selected:{project:string;env:string}}>('view',{section:'apps'})
    params={project:selected.project,env:selected.env}
   }catch(e){
    // A fresh install has no project yet: the server answers invalid_id. Show the shell with a "create your first project" prompt.
    if(errorCode.value==='invalid_id'){errorCode.value='';error.value='No projects yet. Create your first project to get started.';return {path:'/welcome',replace:true}}
    error.value=friendly(e);return false
   }
   finally{loading.value=false}
  }
  return {name,params,query:tab?{...to.query,tab}:to.query,replace:true}
 }
 if(to.name==='welcome')return true
 const {project,env}=to.params
 if(!validSlug(project)||!validSlug(env))return '/overview'
 const target=to.query.app??''
 if(target!==''&&!validSlug(target))return {name:to.name!,params:to.params,query:{}}
 return true
})
// A cancelled or failed lazy import must leave the current workspace intact.
router.afterEach((to,_from,failure)=>{
 if(failure||!session.value||!to.name||to.name==='shortcut'||to.name==='welcome')return
 const project=String(to.params.project),env=String(to.params.env)
 const target=String(to.query.app??''),section=String(to.name)
 const scopeChanged=project!==ctx.project||env!==ctx.env
 const changed=scopeChanged||target!==ctx.target||section!==ctx.section
 if(changed){
  if(scopeChanged)view.value=undefined
  Object.assign(ctx,{project,env,target,section})
  resetPage()
 }
 document.title=titles[section]+' · Elmahdi Cloud'
 if(changed||!view.value)void refresh()
})
watch(session,ok=>{if(!ok)router.replace('/login')})
const app=createApp(Shell)
app.config.errorHandler=(err)=>reportFault(err)
app.use(router).mount('#app')
