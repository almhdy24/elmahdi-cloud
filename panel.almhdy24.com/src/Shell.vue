<script setup lang="ts">
import TrashPanel from './components/TrashPanel.vue'
import ErrorChip from './components/ErrorChip.vue'
import {ref,watch,computed,nextTick,onMounted,onBeforeUnmount,onErrorCaptured} from 'vue'
import {RouterLink,useRoute,useRouter} from 'vue-router'
import {ctx,session,view,p,data,loading,busy,error,toast,titles,secret,isProd,choose,request,run,change,refresh,clear,
 local,link,creating,paletteOpen,density,setDensity,formatEnv,clock,fault,reportFault,pageInfo,sectionTabs,sessionLost,refreshing,errorCode,tzLabel,dialogCount,lastRefresh,validSlug,idProblem,inform,type App} from './api'
import Dialog from './components/Dialog.vue'
import SecretDialog from './components/SecretDialog.vue'
import Relogin from './components/Relogin.vue'
import Skeleton from './components/ui/Skeleton.vue'
import Icon from './components/ui/Icon.vue'
import CommandPalette from './components/CommandPalette.vue'
import SegmentedControl from './components/ui/SegmentedControl.vue'
import Toast from './components/ui/Toast.vue'
import NavIcon from './components/NavIcon.vue'
import ScopePicker from './components/ScopePicker.vue'
import {theme,setTheme,type Theme} from './theme'
const router=useRouter(),route=useRoute(),sheet=ref('')
const groups=[
 ['', 'overview'],
 ['Develop','apps','keys','config','auth','licenses'],
 ['Data','database','storage','sync','appbackups'],
 ['Messaging','notifications','email','feedback'],
 ['Integrations','providers','ai'],
 ['Monitor','analytics','activity'],
 ['Administration','settings','usage']
]
const menu=computed(()=>groups.map(([name,...items])=>({name,items:items.filter(k=>router.hasRoute(k))})))
const fresh=()=>({project:'',name:'',env:'test',description:''})
const form=ref(fresh()),manualId=ref(false),environment=ref('test')
function slugName(){
 if(!manualId.value)form.value.project=form.value.name.toLowerCase().replace(/[^a-z0-9]+/g,'-').replace(/^[^a-z]+/,'').slice(0,40).replace(/-+$/,'')
}
function selectEnvironment(){form.value.env=environment.value==='custom'?'':environment.value}
const targetArea=computed(()=>['auth','database','licenses','storage','overview'].includes(ctx.section))
const selected=computed(()=>data.value?.apps.find(a=>a.slug===ctx.target))
// Only store-specific pages auto-select a single private app.
const dataArea=computed(()=>['auth','database','licenses','storage'].includes(ctx.section))
const privateFor=(a:App)=>ctx.section==='auth'||ctx.section==='licenses'?!a.share_auth:!a.share_data
const noun:Record<string,string>={auth:'users',database:'documents',storage:'files'}
const elsewhere=computed(()=>ctx.target?[]:(data.value?.private_stores??[]).map(s=>({...s,count:ctx.section==='auth'?s.users:ctx.section==='database'?s.documents:s.files})))
// With a single app that keeps this data private, show that app instead of the empty shared store, once per page visit.
const preselected=new Set<string>()
watch([()=>view.value,()=>ctx.section],()=>{
 const apps=data.value?.apps??[],key=[ctx.project,ctx.env,ctx.section].join('/')
 if(!view.value||!dataArea.value||ctx.target||apps.length!==1||preselected.has(key)||!privateFor(apps[0]))return
 preselected.add(key);choose(ctx.project,ctx.env,apps[0].slug)
})
const updated=computed(()=>clock(lastRefresh.value))
const tabs:Record<string,string>={overview:'Overview',apps:'Apps',config:'Config',activity:'Activity'}
const moreGroups=computed(()=>menu.value.map(g=>({name:g.name||'General',items:g.items.filter(k=>!Object.hasOwn(tabs,k))})).filter(g=>g.items.length))
const moreSelected=computed(()=>moreGroups.value.some(g=>g.items.includes(ctx.section==='objects'?'storage':ctx.section)))
const sidebar=ref<HTMLElement>()
function revealDestination(){
 const panel=sidebar.value
 const active=panel?.querySelector<HTMLElement>('a.router-link-active')
 if(!panel?.clientHeight||!active)return
 const bounds=panel.getBoundingClientRect(),item=active.getBoundingClientRect()
 if(item.top<bounds.top)panel.scrollTop+=item.top-bounds.top
 else if(item.bottom>bounds.bottom)panel.scrollTop+=item.bottom-bounds.bottom
}
watch([()=>route.fullPath,()=>ctx.section,()=>ctx.project,()=>ctx.env],revealDestination,{flush:'post'})
onMounted(()=>{revealDestination();window.addEventListener('resize',revealDestination)})
onBeforeUnmount(()=>window.removeEventListener('resize',revealDestination))
const pageFailed=ref(false)
router.onError(()=>{pageFailed.value=true})
function retryPage(){window.location.reload()}
function recoverScope(){
 try{localStorage.removeItem('cloud.last')}catch{}
 return router.replace('/overview')
}
watch(()=>route.fullPath,()=>{sheet.value='';pageFailed.value=false;fault.value=null})
onErrorCaptured(e=>{reportFault(e);return false})
function retryFault(){fault.value=null;void refresh()}
function homeFault(){fault.value=null;void router.push(link('overview'))}
watch([()=>route.fullPath,loading],async()=>{
 if(loading.value)return
 await nextTick()
 const alerts=route.name==='settings'&&route.query.tab==='alerts'
 document.querySelector<HTMLElement>(alerts?'#alerts-h':'#page h1')?.focus()
})
watch(session,()=>{creating.value='';sheet.value=''})
watch(density,v=>{document.documentElement.dataset.density=v},{immediate:typeof document!=='undefined'})
const online=ref(typeof navigator==='undefined'||navigator.onLine!==false)
function goOffline(){online.value=false}
function goOnline(){online.value=true;inform('Back online. Refreshing.');void refresh()}
const scrolled=ref(false)
const onScroll=()=>{scrolled.value=window.scrollY>2}
onMounted(()=>{window.addEventListener('offline',goOffline);window.addEventListener('online',goOnline);document.addEventListener('keydown',paletteKey);window.addEventListener('scroll',onScroll,{passive:true});onScroll()})
onBeforeUnmount(()=>{window.removeEventListener('offline',goOffline);window.removeEventListener('online',goOnline);document.removeEventListener('keydown',paletteKey);window.removeEventListener('scroll',onScroll)})
function paletteKey(e:KeyboardEvent){if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()==='k'&&session.value){e.preventDefault();paletteOpen.value=true}}
async function signOut(){await run(async()=>{await request('logout');clear()})}
function create(){
 sheet.value='';form.value=fresh();manualId.value=false;environment.value='test'
 creating.value='project'
}
const projectIds=computed(()=>view.value?[...new Set(data.value.projects.map(x=>x.project))]:[])
const taken=(project:string)=>(view.value?data.value.projects:[]).filter(x=>x.project===project).map(x=>x.env)
const freeEnvs=computed(()=>['test','dev','prod'].filter(e=>!taken(form.value.project).includes(e)))
function addEnv(){
 sheet.value='';manualId.value=true
 const project=ctx.project||projectIds.value[0]||''
 form.value={...fresh(),project,name:data.value.projects.find(x=>x.project===project)?.name||project}
 pickProject();creating.value='env'
}
function pickProject(){
 const found=data.value.projects.find(x=>x.project===form.value.project)
 form.value.name=found?.name||form.value.project
 environment.value=freeEnvs.value[0]||'custom';selectEnvironment()
}
const envTaken=computed(()=>taken(form.value.project).includes(form.value.env))
const envOk=computed(()=>validSlug(form.value.env)&&!envTaken.value)
function finish(){creating.value=''}
const ownerMenu=ref<HTMLDetailsElement>()
function closeMenu(){if(ownerMenu.value)ownerMenu.value.open=false}
function outside(e:Event){if(ownerMenu.value?.open&&!ownerMenu.value.contains(e.target as Node))closeMenu()}
onMounted(()=>document.addEventListener('click',outside))
onBeforeUnmount(()=>document.removeEventListener('click',outside))
function skip(){document.getElementById('page')?.focus()}
</script>
<template>
<div v-if="pageFailed" class="warning" role="alert">
 Could not load the page files. Reload the page. <button @click="retryPage">Reload page</button>
</div>
<RouterView v-if="route.path==='/login'"/>
<div v-else-if="session" id="shell" :class="{prod:isProd}">
 <a class="skip" href="#page" @click.prevent="skip">Skip to content</a>
 <div class="topstack" :class="{scrolled}">
 <div v-if="isProd" class="prod-band" role="status" title="You are in Production. Any change here reaches real app users." aria-label="You are in Production. Any change here reaches real app users."><Icon name="alert" :size="16"/><b>PROD</b> <span>You are in Production. </span><span>Any change here reaches real app users.</span></div>
  <header class="appbar">
   <button class="icon-btn menu-btn" aria-label="Open menu" @click="sheet='more'"><NavIcon name="menu"/></button>
   <RouterLink class="brand" :to="link('overview')" aria-label="Elmahdi Cloud home"><b>EC</b><span>Elmahdi Cloud</span></RouterLink>
   <Icon v-if="view" class="crumb-sep" name="forward" :size="20"/>
   <button v-if="view" class="scope-pill" :aria-label="'Switch project and environment, '+p.name+', '+formatEnv(ctx.env)" @click="sheet='scope'">
    <bdi dir="auto" class="proj">{{p.name}}</bdi><span class="sep" aria-hidden="true">/</span><span class="env" :data-env="ctx.env">{{formatEnv(ctx.env)}}</span><Icon name="chevron" :size="16"/>
   </button>
   <button class="searchbox" aria-label="Search (Ctrl+K)" @click="paletteOpen=true"><Icon name="search"/><span>Search</span><kbd>Ctrl K</kbd></button>
   <div class="session-tools">
    <button class="icon-btn" :class="{spinning:refreshing||loading}" aria-label="Refresh" :title="updated?'Last refreshed '+updated+' ('+tzLabel+')':'Refresh'" :disabled="busy||loading||refreshing" @click="refresh"><Icon name="refresh"/></button>
    <button class="icon-btn" aria-label="Help" title="Help" @click="sheet='help'"><Icon name="help"/></button>
    <details ref="ownerMenu" class="owner-menu" @keydown.esc="closeMenu"><summary aria-label="Account menu"><span class="avatar" aria-hidden="true">O</span></summary><div><small>{{local?'Owner · Local mode':'Owner'}}</small>
     <template v-if="view">
      <RouterLink :to="link('activity',{tab:'sessions'})" @click="closeMenu">Sessions</RouterLink>
      <RouterLink :to="link('settings',{tab:'alerts'})" @click="closeMenu">Owner alerts</RouterLink>
      <RouterLink :to="link('settings',{tab:'trash'})" @click="closeMenu">Trash</RouterLink>
     </template>
     <small>Appearance</small>
     <SegmentedControl label="Density" :model-value="density" :options="[{value:'comfortable',label:'Comfortable'},{value:'compact',label:'Compact'}]" @update:model-value="v=>setDensity(v as 'comfortable'|'compact')"/><SegmentedControl label="Theme" :model-value="theme" :options="[{value:'system',label:'System'},{value:'light',label:'Light'},{value:'dark',label:'Dark'}]" @update:model-value="v=>setTheme(v as Theme)"/>
     <button @click="closeMenu();sheet='help'">Help</button>
     <button :disabled="busy" @click="signOut">Sign out</button></div></details>
   </div>
  </header>
 </div>
 <aside ref="sidebar">
  <nav v-if="ctx.project&&ctx.env" aria-label="Platform sections">
   <template v-for="g in menu" :key="g.name">
    <small v-if="g.name">{{g.name}}</small>
    <RouterLink v-for="k in g.items" :key="k" :data-nav="k" :class="{'router-link-active':k==='storage'&&ctx.section==='objects'}" :to="link(k)"><NavIcon :name="k"/>{{titles[k]}}</RouterLink>
   </template>
  </nav>
 </aside>
 <main id="page" tabindex="-1">
  <div v-if="refreshing" class="refresh-bar" role="progressbar" aria-label="Refreshing"></div>
  <section class="workspace" :data-section="ctx.section">
   <p v-if="!online" class="warning" role="status"><b>You are offline.</b> Changes cannot be saved until the connection returns. What you see may be out of date.</p>
   <p v-if="view&&!p.enabled" class="paused" role="status">This environment is paused. Apps cannot reach any service.</p>
   <div v-if="error&&!dialogCount&&!sessionLost&&route.name!=='welcome'" class="warning" role="alert">{{error}} <ErrorChip/>
    <button @click="retryFault">Retry</button>
    <template v-if="!view"><button @click="recoverScope">Open the default project</button> <button class="primary" @click="create()">Create your first project</button></template>
   </div>
   <section v-if="!loading&&route.name==='welcome'" class="ui-card welcome" aria-labelledby="welcome-title">
    <h2 id="welcome-title" class="ui-card-title">Welcome to Elmahdi Cloud</h2>
    <p>Restore an environment from Trash below or create a project. Three steps get an app with licenses running.</p>
    <ol class="stepper">
     <li data-next><span class="step-text"><span>1. Create the project</span><small>A project holds your app. The first environment is <code>test</code>, a safe place to try things. Add <code>prod</code> for real users when the app is ready.</small></span></li>
     <li><span class="step-text"><span>2. Turn on services</span><small>In Environment settings turn on Licenses (and Authentication if licenses belong to accounts).</small></span></li>
     <li><span class="step-text"><span>3. Register the app, create a key, issue a license</span><small>The Licenses page then shows the setup guide with code for the app.</small></span></li>
    </ol>
    <div class="ui-empty-action"><button class="primary" type="button" data-act="welcome-create" @click="create()">Create your first project</button></div>
    <TrashPanel/>
   </section>
   <div v-if="loading" class="page-skeleton"><Skeleton :lines="1" height="32px"/><Skeleton :lines="4" height="64px"/></div>
   <template v-else-if="view&&ctx.project===p.project&&ctx.env===p.env&&route.name===ctx.section">
    <div class="page-head" :key="ctx.section">
     <nav class="crumbs" aria-label="Breadcrumb"><ol><li v-if="ctx.section!=='usage'"><span>{{ctx.project}}</span></li><li v-if="ctx.section!=='usage'"><span class="env" :data-env="ctx.env">{{formatEnv(ctx.env)}}</span></li><li v-if="targetArea&&ctx.target"><span>{{ctx.target}}</span></li><li v-if="ctx.section==='usage'">Hosting</li></ol></nav>
     <div class="page-title"><h1 tabindex="-1">{{titles[ctx.section]}}</h1><div id="page-action"></div></div>
     <details v-if="pageInfo[ctx.section]" class="how"><summary>Learn how it works</summary><p class="page-about">{{pageInfo[ctx.section].about}}</p><p>{{pageInfo[ctx.section].help}}</p></details>
     <nav v-if="sectionTabs[ctx.section]" class="tabs" aria-label="Page sections"><RouterLink v-for="t in sectionTabs[ctx.section]" :key="t.to" :to="link(t.to)" :aria-current="t.to===ctx.section?'page':undefined">{{t.label}}</RouterLink></nav>
    </div>
    <div v-if="targetArea&&data.apps.length" class="page-scope"><label>Data store<select :disabled="busy" :value="ctx.target" @change="choose(ctx.project,ctx.env,($event.target as HTMLSelectElement).value)">
     <option value="">Project (shared)</option><option dir="auto" v-for="a in data.apps" :key="a.slug" :value="a.slug">{{a.name}}{{dataArea&&privateFor(a)?' (own data)':''}}</option>
    </select></label><span v-if="ctx.section==='overview'" class="hint">Collections and local storage reflect this store. Daily usage covers the whole environment.</span><span v-else-if="dataArea&&selected" class="hint">{{privateFor(selected)?'Private to this app':'Shared across the environment'}}</span></div>
    <p v-if="dataArea&&noun[ctx.section]&&elsewhere.some(s=>s.count)" class="warning" role="note">Some apps keep their own {{noun[ctx.section]}}, not shown here:
     <template v-for="(s,i) in elsewhere.filter(x=>x.count)" :key="s.app">{{i?', ':' '}}<RouterLink :to="{name:ctx.section,params:{project:ctx.project,env:ctx.env},query:{app:s.app}}"><bdi dir="auto">{{s.name}}</bdi></RouterLink> ({{s.count}})</template>.</p>
    <section v-if="fault" class="ui-card fault-panel" role="alert"><Icon name="danger" :size="28"/><h2>This page could not be displayed</h2>
     <p>An unexpected rendering error occurred. Your data did not change.</p>
     <details><summary>Technical details</summary><pre dir="ltr">{{fault.detail}}</pre></details>
     <div class="fault-actions"><button class="primary" @click="retryFault">Try again</button><button @click="homeFault">Back to Overview</button></div></section>
    <RouterView v-else :key="[ctx.section,ctx.project,ctx.env,ctx.target].join('/')"/>
   </template>
  </section>
 </main>
 <nav class="phone-tabs" aria-label="Quick navigation" v-if="view">
  <RouterLink v-for="(title,k) in tabs" :key="k" :to="link(k)"><span class="tab-ind"><NavIcon :name="k"/></span>{{title}}</RouterLink>
  <button :aria-current="moreSelected?'true':undefined" :aria-expanded="sheet==='more'" @click="sheet='more'"><span class="tab-ind"><NavIcon name="more"/></span>More</button>
 </nav>
 <Dialog v-if="sheet==='more'" title="More" @close="sheet=''">
  <nav aria-label="All pages" class="more-nav"><section v-for="g in moreGroups" :key="g.name"><h3>{{g.name}}</h3>
   <RouterLink v-for="k in g.items" :key="k" :class="{'router-link-active':k==='storage'&&ctx.section==='objects'}" :to="link(k)" @click="sheet=''"><NavIcon :name="k"/>{{titles[k]}}<Icon name="forward" :size="18"/></RouterLink></section></nav>
 </Dialog>
 <Dialog v-if="sheet==='help'" title="Help" @close="sheet=''">
  <dl class="facts"><dt>Search</dt><dd><code>Ctrl</code> + <code>K</code> (<code>Cmd</code> + <code>K</code> on Mac), or the magnifier on a phone</dd>
  <dt>In search</dt><dd><code>Up</code> and <code>Down</code> move, <code>Enter</code> opens, <code>Esc</code> closes</dd>
  <dt>Dialogs and menus</dt><dd><code>Esc</code> closes the top one. Nothing is saved until you press the main button.</dd>
  <dt>Environment</dt><dd>Tap the project name in the top bar to switch project or environment. Production always shows an amber PROD band.</dd>
  <dt>API base</dt><dd><code>https://api.almhdy24.com</code></dd><dt>Time zone</dt><dd>{{tzLabel}}</dd></dl>
  <p>Every page has a "Learn how it works" section under its title. Errors show a copyable code you can share with a developer.</p>
 </Dialog>
 <Dialog v-if="sheet==='scope'&&view" title="Choose environment" @close="sheet=''">
  <ScopePicker @create="create()" @create-env="addEnv"/>
 </Dialog>
 <Dialog v-if="creating==='project'" title="New project" confirm="Create project" :submit="()=>change('create',form)" @close="finish">
 <label>Project name<input dir="auto" v-model="form.name" @input="(e)=>{form.name=(e.target as HTMLInputElement).value;slugName()}" required maxlength="90"></label>
 <label>Project ID<input name="project" dir="ltr" v-model="form.project" @input="manualId=true" required maxlength="40" pattern="[a-z][a-z0-9\-]{1,39}" :aria-invalid="!!form.project&&!validSlug(form.project)" aria-describedby="slug-note"></label>
 <small id="slug-note" :class="{danger:idProblem(form.project)}" role="status">{{idProblem(form.project)||'Lowercase letters, digits and hyphens, 2 to 40 characters. Example: my-app'}}</small>
 <label>First environment<select v-model="environment" @change="selectEnvironment"><option value="test">test · experiments</option><option value="dev">dev</option><option value="prod">prod · Production</option><option value="custom">Custom</option></select></label>
 <label v-if="environment==='custom'">Environment ID<input dir="ltr" v-model="form.env" required pattern="[a-z][a-z0-9\-]{1,39}" maxlength="40" autocapitalize="none" autocomplete="off" :aria-invalid="!!idProblem(form.env)" aria-describedby="env-note"><small id="env-note" :class="{danger:idProblem(form.env,'staging')}" role="status">{{idProblem(form.env,'staging')||'Example: staging'}}</small></label>
 <p v-if="form.env==='prod'" class="warning">This is Production. Changes here reach real app users. You can add a test environment to the same project later.</p>
 <label>Description<textarea dir="auto" v-model="form.description"/></label></Dialog>
 <Dialog v-if="creating==='env'" :title="'Add environment to '+form.project" confirm="Add environment" :submit="()=>change('create',form)" @close="finish"
  description="Each environment is separate: data, users, keys, licenses and config. Nothing carries over from another.">
 <label>Project<select v-model="form.project" @change="pickProject"><option v-for="id in projectIds" :key="id" :value="id">{{id}}</option></select></label>
 <label>Environment<select v-model="environment" @change="selectEnvironment">
  <option v-for="e in freeEnvs" :key="e" :value="e">{{e}}{{e==='prod'?' · Production':e==='test'?' · experiments':''}}</option><option value="custom">Custom</option></select></label>
 <label v-if="environment==='custom'">Environment ID<input dir="ltr" v-model="form.env" required pattern="[a-z][a-z0-9\-]{1,39}" maxlength="40" autocapitalize="none" autocomplete="off" :aria-invalid="!!idProblem(form.env)" aria-describedby="env-note"><small id="env-note" :class="{danger:idProblem(form.env,'staging')}" role="status">{{idProblem(form.env,'staging')||'Example: staging'}}</small></label>
 <small :class="{danger:form.env&&!envOk}" role="status">{{envTaken?'This environment already exists in the project.':form.env&&!validSlug(form.env)?idProblem(form.env,'staging'):'You switch to the new environment after it is created.'}}</small>
 <p v-if="form.env==='prod'" class="warning">Production serves real users. It starts empty: turn on services, publish Remote Config and create keys.</p>
 <label>Description<textarea v-model="form.description"/></label></Dialog>
<SecretDialog v-if="secret"/>
 <Relogin v-if="sessionLost"/>
</div>
<div v-else-if="error" class="warning">{{error}}</div>
<CommandPalette v-if="paletteOpen&&session"/>
<Toast/>
</template>
