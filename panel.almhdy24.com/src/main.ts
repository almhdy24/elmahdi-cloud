import {createApp,watch} from 'vue'
import {createRouter,createWebHashHistory} from 'vue-router'
import Shell from './Shell.vue'
import {ctx,view,session,refresh,request,resetPage,titles,error,secret,forgetSecret,
 bindRouter,validSlug,lastContext,loading,sessionLost} from './api'
import './style.css'

const modules=import.meta.glob<{default:import('vue').Component}>('./pages/*.vue')
const pages:Record<string,string>={
 overview:'Overview',config:'Config',apps:'Apps',keys:'Keys',licenses:'Licenses',database:'Database',
 auth:'Resources',storage:'Resources',objects:'Resources',recovery:'Resources',security:'Security',
 settings:'Settings',email:'Email',providers:'Providers',ai:'Ai',analytics:'Analytics',notifications:'Notifications'
}
const router=createRouter({history:createWebHashHistory(),routes:[
 {path:'/login',component:()=>import('./pages/Login.vue')},
 ...Object.entries(pages).map(([name,page])=>({
  path:'/p/:project/:env/'+name,component:modules['./pages/'+page+'.vue'],name
 })),
 {path:'/:section',name:'shortcut',component:{template:''}},
 {path:'/:pathMatch(.*)*',redirect:'/overview'}
]})
bindRouter(router)
router.beforeEach(async to=>{
 if(secret.value||sessionLost.value)return false
 forgetSecret()
 if(to.path==='/login')return session.value?'/overview':true
 if(!session.value){
  try{await request('sessions');session.value=true}
  catch(e){
   if(!String(e).includes('الجلسة'))error.value=(e as Error).message
   return {path:'/login',query:{to:to.fullPath}}
  }
 }
 if(to.name==='shortcut'){
  const name=Object.hasOwn(pages,String(to.params.section))?String(to.params.section):'overview'
  let params=lastContext()
  if(!params){
   loading.value=true
   try{
    const {selected}=await request<{selected:{project:string;env:string}}>('view',{section:'apps'})
    params={project:selected.project,env:selected.env}
   }catch(e){error.value=(e as Error).message;return false}
   finally{loading.value=false}
  }
  return {name,params,query:to.query,replace:true}
 }
 const {project,env}=to.params
 if(!validSlug(project)||!validSlug(env))return '/overview'
 const target=to.query.app??''
 if(target!==''&&!validSlug(target))return {name:to.name!,params:to.params,query:{}}
 const section=String(to.name)
 if(project!==ctx.project||env!==ctx.env||target!==ctx.target||section!==ctx.section){
  loading.value=true
  view.value=undefined
  Object.assign(ctx,{project,env,target,section})
  resetPage()
 }
 document.title=titles[section]+' · Elmahdi Cloud'
 await refresh()
 return session.value?true:'/login'
})
watch(session,ok=>{if(!ok)router.replace('/login')})
const app=createApp(Shell)
app.config.errorHandler=(err)=>{error.value=err instanceof SyntaxError?'راجع صيغة JSON':(err as Error).message}
app.use(router).mount('#app')
