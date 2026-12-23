<script setup lang="ts">
import {computed,ref,watch} from 'vue'
import {useRoute,useRouter} from 'vue-router'
import {view,p,change,busy,typedFor,isProd,ctx,data,run,request,inform,choose,link,friendly} from '../api'
import Dialog from '../components/Dialog.vue'
import TrashPanel from '../components/TrashPanel.vue'
import {whyEnvMax,fieldMax} from '../storageBudget'
const route=useRoute(),router=useRouter()

const options:Record<string,string>={auth:'Authentication',config:'Remote Config',database:'Database',storage:'Storage',licenses:'Licenses'}
function read(){
 const v=p.value
 return {name:v.name,description:v.description,enabled:!!v.enabled,registration:v.registration,quota:v.quota,
  services:Object.keys(options).filter(k=>v.services.includes(k))}
}
const original=ref(read()),f=ref(read()),mode=ref<'save'|'enabled'|'registration'>()
const dirty=computed(()=>JSON.stringify(original.value)!==JSON.stringify(f.value))
const next=computed(()=>{
 const key=mode.value
 if(key&&key!=='save')return {...original.value,[key]:!original.value[key]}
 return f.value
})
const removed=computed(()=>original.value.services.filter(k=>!next.value.services.includes(k)))
const dataOff=computed(()=>removed.value.some(k=>['auth','database','storage','licenses'].includes(k)))
const pausing=computed(()=>mode.value==='enabled'&&!next.value.enabled)
const dangerous=computed(()=>pausing.value||dataOff.value)
const verb=computed(()=>mode.value==='enabled'?(next.value.enabled?'Resume environment':'Pause environment'):
 mode.value==='registration'?(next.value.registration?'Open registration':'Close registration'):
 removed.value.length?'Turn off selected services':'Save changes')
const changes=computed(()=>{
 const a=original.value,b=next.value,rows:string[]=[]
 for(const [k,label] of [['name','Name'],['description','Description'],['quota','Quota']] as const)
  if(a[k]!==b[k])rows.push(label+' · '+(a[k]||'—')+' → '+(b[k]||'—'))
 for(const [k,label] of Object.entries(options))
  if(a.services.includes(k)!==b.services.includes(k))rows.push(label+' · '+(b.services.includes(k)?'off → on':'on → off'))
 if(a.enabled!==b.enabled)rows.push(b.enabled?'Environment paused → running':'Environment running → paused')
 if(a.registration!==b.registration)rows.push(b.registration?'Registration closed → open':'Registration open → closed')
 return rows
})
function sync(){original.value=read();f.value=read()}
watch(()=>view.value?.selected.version,version=>{if(version!==undefined&&!dirty.value)sync()})
async function save(){
 await change('settings',next.value)
 mode.value=undefined
 sync()
}
function review(){
 if(original.value.quota===f.value.quota && original.value.services.length===f.value.services.length&&!removed.value.length)return save()
 mode.value='save'
}
// Owner alerts: an email when an app starts refusing requests (at most once a day per app and reason).
const alertEmail=ref(data.value.alerts?.email??'')
watch(()=>data.value.alerts?.email,v=>{alertEmail.value=v??''})
async function saveAlerts(){await change('alert-settings',{email:alertEmail.value})}
const quotaMax=computed(()=>fieldMax(data.value.storage_budget?.figures.env_quota_max_mb??20,original.value.quota))
const trashing=ref<'env'|'project'>()
const trashTyped=computed(()=>trashing.value==='project'?ctx.project:ctx.project+'/'+ctx.env)
const siblings=computed(()=>data.value.projects.filter(x=>x.project===ctx.project).length)
async function trash(password:string){
 const scope=trashing.value!
 const body=scope==='project'?{project:ctx.project,confirm:ctx.project,password}:{project:ctx.project,env:ctx.env,confirm:ctx.project+'/'+ctx.env,version:p.value.version,password}
 const moved=data.value.projects.filter(x=>scope==='project'?x.project===ctx.project:x.project===ctx.project&&x.env===ctx.env).map(x=>({project:x.project,env:x.env}))
 await run(()=>request('trash',body))
 inform('Moved to Trash. Restore it there within 30 days.','ok',{label:'Undo',run:async()=>{
  try{for(const m of moved)await request('trash-restore',m)
  await router.push({name:'overview',params:moved[0]});inform('Restored '+moved.map(m=>m.project+'/'+m.env).join(', ')+' from Trash.')}
  catch(e){inform(friendly(e),'danger')}
 }})
 const rest=data.value.projects.filter(x=>scope==='project'?x.project!==ctx.project:!(x.project===ctx.project&&x.env===ctx.env))
 trashing.value=undefined
 if(rest.length)await choose(rest[0].project,rest[0].env)
 else{view.value=undefined;try{localStorage.removeItem('cloud.last')}catch{};await router.push({name:'welcome'})}
}
</script>
<template>
<nav class="tabs" aria-label="Settings sections">
 <RouterLink :aria-current="route.query.tab!=='trash'?'page':undefined" :to="link('settings')">Settings</RouterLink>
 <RouterLink :aria-current="route.query.tab==='trash'?'page':undefined" :to="link('settings',{tab:'trash'})">Trash</RouterLink>
</nav>
<TrashPanel v-if="route.query.tab==='trash'"/>
<template v-else>
<div class="settings-sections">
<form id="settings" @submit.prevent="review">
 <label>Project name<input dir="auto" v-model.trim="f.name" required maxlength="90"></label>
 <label>Description<textarea dir="auto" v-model="f.description" maxlength="512"/></label>
 <h2>Services</h2>
 <div class="split"><label class="check" v-for="(title,k) in options" :key="k"><input type="checkbox" :value="k" v-model="f.services">{{title}}</label></div>
 <label>Local file storage quota (MiB)<input type="number" min="1" :max="quotaMax" v-model.number="f.quota" required aria-describedby="quota-why"><small id="quota-why">{{whyEnvMax(data.storage_budget)}}</small></label>
 <button class="primary" :disabled="busy||!dirty">Save changes</button> <small v-if="!dirty" role="status">No changes</small>
 <button type="button" v-if="dirty" :disabled="busy" @click="sync">Discard changes</button>
</form>
<section class="surface" aria-labelledby="alerts-h"><h2 id="alerts-h" tabindex="-1">Owner alerts</h2>
 <p class="hint">Get an email when an app starts refusing requests: when it reaches its daily limit, or when 500 requests a day are refused because too many came from one address. At most once a day per app and reason. Sent with the project's Resend provider, or SMTP from the server's .env.</p>
 <form class="tools" @submit.prevent="saveAlerts"><label>Alert email<input type="email" v-model.trim="alertEmail" maxlength="254" autocomplete="email" placeholder="Empty: no alerts"></label><button class="primary" :disabled="busy||alertEmail===(data.alerts?.email??'')">Save alert email</button></form>
</section>
<section class="danger-zone">
 <h2 class="danger">Danger zone</h2>
 <p v-if="dirty">Save or discard the form changes first.</p>
 <div class="row"><p>{{original.enabled?'While paused, apps cannot reach any service.':'Apps regain access to the enabled services.'}}</p>
 <button :class="{danger:original.enabled}" :disabled="busy||dirty" @click="mode='enabled'">{{original.enabled?'Pause environment':'Resume environment'}}</button></div>
 <div class="row"><p>Apps lose access at once. Everything is kept for 30 days in Trash and can be restored. Backups do not cover console data (keys, apps, licenses, settings).</p>
 <button class="danger" :disabled="busy||dirty" @click="trashing='env'">Move environment to Trash</button></div>
 <div class="row"><p>Moves all {{siblings}} environment{{siblings===1?'':'s'}} of <bdi>{{ctx.project}}</bdi> to Trash together.</p>
 <button class="danger" :disabled="busy||dirty" @click="trashing='project'">Move project to Trash</button></div>
 <div class="row"><p>{{original.registration?'Registration is open. Closing it does not affect existing users.':'Opening it lets anyone create a user when Authentication is on.'}}</p>
 <button :disabled="busy||dirty" @click="mode='registration'">{{original.registration?'Close registration':'Open registration'}}</button></div>
</section>
</div>
<Dialog v-if="mode" title="Review changes" :submit="save" :confirm="verb" :tone="dangerous?'danger':'default'" :typed="isProd&&dangerous?typedFor():undefined" @close="mode=undefined">
 <ul><li v-for="row in changes" :key="row">{{row}}</li></ul>
 <p v-if="pausing" class="warning">Apps will not be able to reach any service.</p>
 <p v-if="removed.includes('auth')" class="warning">Turning off Authentication ends all user sessions.</p>
 <p v-if="dataOff" class="warning">Apps lose access to the data of disabled services. The data is kept.</p>
</Dialog>
<Dialog v-if="trashing" :title="trashing==='project'?'Move project to Trash?':'Move environment to Trash?'" tone="danger" confirm="Move to Trash" password :typed="trashTyped" :submit="trash" @close="trashing=undefined">
 <p>{{trashing==='project'?'Every environment of this project':'This environment'}} stops answering apps immediately: keys, sign-in, push, licenses and scheduled work stop. Nothing is deleted for 30 days. Restore it from Environment settings, Trash, or delete it permanently there.</p>
 <p class="hint">A name in Trash stays reserved and still counts toward the limit of 12 environments until it is deleted permanently.</p>
</Dialog>
</template>
</template>
