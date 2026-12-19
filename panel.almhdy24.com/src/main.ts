import {createApp,watch} from 'vue'
import {createRouter,createWebHashHistory} from 'vue-router'
import Shell from './Shell.vue'
import {ctx,session,refresh,request,resetPage,titles,error,forgetSecret} from './api'
import './style.css'
const modules=import.meta.glob<{default:import('vue').Component}>('./pages/*.vue')
const pages:Record<string,string>={
 overview:'Overview',config:'Config',apps:'Apps',keys:'Keys',licenses:'Licenses',database:'Database',
 auth:'Resources',storage:'Resources',objects:'Resources',recovery:'Resources',security:'Security',
 settings:'Settings',email:'Email',providers:'Providers',ai:'Ai',analytics:'Analytics',notifications:'Notifications'
}
const router=createRouter({history:createWebHashHistory(),routes:[
 {path:'/login',component:()=>import('./pages/Login.vue')},
 ...Object.entries(pages).filter(([,page])=>('./pages/'+page+'.vue') in modules).map(([name,page])=>({path:'/'+name,component:modules['./pages/'+page+'.vue'],name})),
 {path:'/:pathMatch(.*)*',redirect:'/overview'}]})
router.beforeEach(async to=>{
 forgetSecret()
 if(to.path==='/login')return session.value?'/overview':true
 if(!session.value){
  try{await request('sessions');session.value=true}
  catch(e){if(!String(e).includes('الجلسة'))error.value=(e as Error).message;return {path:'/login',query:{to:to.path}}}
 }
 ctx.section=String(to.name);resetPage()
 document.title=titles[ctx.section]+' · Elmahdi Cloud'
 await refresh()
 return session.value?true:'/login'
})
watch(session,ok=>{if(!ok)router.replace('/login')})
const app=createApp(Shell)
app.config.errorHandler=(err)=>{error.value=err instanceof SyntaxError?'راجع صيغة JSON':(err as Error).message}
app.use(router).mount('#app')
