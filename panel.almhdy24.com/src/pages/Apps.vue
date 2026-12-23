<script setup lang="ts">
import PageAction from "../components/PageAction.vue"
import {link,isProd,run,request,refresh,error,inform,friendly} from '../api'
import Grid from '../components/Grid.vue'
import CodeSnippet from '../components/ui/CodeSnippet.vue'
import Dialog from '../components/Dialog.vue'
import Scopes from '../components/Scopes.vue'
import AddAppWizard from '../components/AddAppWizard.vue'
import {ref,computed} from 'vue'
import {useRoute} from 'vue-router'
import {data,api,change,ctx,formatPlatform,scopeInfo,idProblem,type App} from '../api'
import {whyMax,localHint,warningText,fieldMax,LEGACY_MAX} from '../storageBudget'
const fresh=()=>({app:'',enabled:true,edit:false,name:'',client:'',platform:'android',origin:'',share_auth:false,share_data:false,scopes:['config.read','flags.read'],daily:1000,default_storage:null as string|null,allowed_backends:[] as string[],local_mb:5,storage_mb:10,ai_daily:0,ai_budget:0,mail_daily:0})
const f=ref(fresh()),editing=ref(false),info=ref<App>(),wizard=ref(false)
// Archived deletion and permanent erasure retain their App ID confirmation.
const life=ref<{app:App;mode:'archive'|'restore'|'delete'|'purge'}>()
const lifeText={archive:['Archive app','Archive','The app stops answering and its keys are revoked. Nothing is deleted. You can restore it.'],
 restore:['Restore app','Restore','The app answers again and the keys that the archive revoked work again.'],
 delete:['Delete app','Request deletion','The app and all its data will be erased after 7 days. Until then you can restore it.'],
 purge:['Erase app permanently','Erase permanently','This removes the app, its keys, devices, feedback, messages, logs and its private data. It cannot be undone. A last copy of its private data file is kept in deleted-apps/ on the server.']} as const
const when=(t?:number|null)=>t?new Date(t*1000).toLocaleString():''
const canErase=(a:App)=>a.lifecycle?.state==='pending_delete'&&Number(a.lifecycle.purge_after)*1000<=Date.now()
const statusOf=(a:App)=>a.lifecycle?.state==='archived'?'Archived':a.lifecycle?.state==='pending_delete'?'Deletion pending':a.enabled?'Active':'Disabled'
const lifeTyped=computed(()=>{
 const l=life.value
 if(l?.mode==='delete'&&!l.app.lifecycle)return isProd.value?l.app.name.trim():undefined
 return l?.mode==='delete'||l?.mode==='purge'?l.app.slug:undefined
})
function runLife(password:string){
 const l=life.value!
 if(l.mode==='delete'&&!l.app.lifecycle)return run(async()=>{
  const {project,env,version}=data.value.selected
  const body={project,env,app:l.app.slug,password}
  await request('app-archive',{...body,version})
  try{
   // AppLifecycle increments once. A concurrent edit must still produce a stale-version error.
   await request('app-delete',{...body,version:version+1,confirm:l.app.slug})
  }catch(e){
   await refresh()
   error.value='The app was archived. Deletion could not be confirmed. Check its status in Apps before retrying. '+friendly(e)
   return
  }
  await refresh()
  if(error.value)error.value='Deletion scheduled, but the page could not be refreshed. '+error.value
  else inform('Deletion scheduled. You can restore the app for 7 days.')
 })
 return change('app-'+l.mode,{app:l.app.slug,confirm:l.app.slug,password})
}
function edit(a?:App){
 f.value=a?{...a,allowed_backends:[...a.allowed_backends],edit:true,app:a.slug,enabled:!!a.enabled,share_auth:!!a.share_auth,share_data:!!a.share_data,scopes:[...a.scopes]}:fresh()
 editing.value=true
}
function save(password:string){return change('application',{...f.value,origin:f.value.platform==='web'?f.value.origin:'',password})}
if(useRoute().query.intent==='register'&&!data.value.apps.length)wizard.value=true
const appIdError=computed(()=>f.value.edit?'':idProblem(f.value.app,ctx.env+'-app'))
const storageScopes=['files.read','files.write','objects.read','objects.write']
function toggleStorage(backend:string,enable:boolean){
 const prefix=backend==='local'?'files.':'objects.'
 const m=f.value
 if(enable){
  m.allowed_backends.push(backend)
  if(m.allowed_backends.length===1)m.default_storage=backend
  if(!m.scopes.some(s=>s.startsWith(prefix)))m.scopes.push(prefix+'read')
 }else{
  m.allowed_backends=m.allowed_backends.filter(s=>s!==backend)
  if(m.default_storage===backend)m.default_storage=m.allowed_backends[0]||null
  m.scopes=m.scopes.filter(s=>!s.startsWith(prefix))
 }
}
const sb=computed(()=>data.value.storage_budget)
const ownLimit=computed(()=>f.value.edit?(data.value.apps.find(a=>a.slug===f.value.app)?.local_mb??0):0)
const computedMax=computed(()=>sb.value?(f.value.edit?(sb.value.apps[f.value.app]??sb.value.figures.app_max_mb):sb.value.new_app_max_mb):LEGACY_MAX)
const localMax=computed(()=>fieldMax(computedMax.value,ownLimit.value))
const localWhy=computed(()=>whyMax(sb.value,computedMax.value,ownLimit.value))
const localLeft=computed(()=>Math.max(0,localMax.value-(Number(f.value.local_mb)||0)))
const limits=[['daily','API requests (0 = unlimited)',0,1000000],['ai_daily','AI requests (0 = disabled)',0,5000],['ai_budget','AI budget (µUSD, 0 = disabled)',0,100000000],['mail_daily','Emails (0 = disabled)',0,500]] as const
</script>
<template>
<div class="tools"><p>Each app has its own identity and scopes in this environment.</p><PageAction><button class="primary" @click="wizard=true">Add app</button></PageAction></div>
<Grid :row-key="a=>a.slug" :row-label="a=>a.name||a.slug" :rows="data.apps" :secondary="['Authentication','Database','Default storage']" :headers="['App','App ID','Platform','Identity','Authentication','Database','Default storage','Status']" :cells="a=>[a.name,a.slug,formatPlatform(a.platform),a.client,a.share_auth?'Shared':'Private',a.share_data?'Shared':'Private',a.default_storage==='local'?'Local':a.default_storage==='r2'?'R2':'None',statusOf(a)]" empty="No apps yet. Register an app to get its connection settings." ><template #default="{row}">
<button @click="info=row">SDK setup</button><button v-if="!row.lifecycle" @click="edit(row)">Edit</button>
<button v-if="!row.lifecycle" @click="life={app:row,mode:'archive'}">Archive</button>
<button v-if="!row.lifecycle&&row.enabled" class="danger" @click="life={app:row,mode:'delete'}">Delete app</button>
<button v-if="row.lifecycle" @click="life={app:row,mode:'restore'}">Restore</button>
<button v-if="row.lifecycle?.state==='archived'" class="danger" @click="life={app:row,mode:'delete'}">Delete…</button>
<button v-if="canErase(row)" class="danger" @click="life={app:row,mode:'purge'}">Erase…</button></template><template #empty><button class="ui-btn-quiet" @click="wizard=true">Add your first app</button></template></Grid>
<Dialog v-if="info" :title="info.name" @close="info=undefined">
<p>Default storage · {{info.default_storage==='local'?'Local':info.default_storage==='r2'?'Cloudflare R2':'None'}} · <code>/app-storage</code></p><p>Base URL</p><CodeSnippet lang="url" :code="api+'projects/'+ctx.project+'/envs/'+ctx.env+'/apps/'+info.slug"/>
<p v-if="info.origin">Web origin · <bdi>{{info.origin}}</bdi></p>
<pre>{{info.scopes.join('\n')}}</pre>
<p class="hint">A config file can only be made while a public key is on screen. Rotate the key in <RouterLink :to="link('keys')">API keys</RouterLink> to get a new file.</p></Dialog>
<Dialog v-if="life" :title="lifeText[life.mode][0]+' · '+life.app.name" :confirm="lifeText[life.mode][1]" :tone="life.mode==='delete'||life.mode==='purge'?'danger':'default'" :typed="lifeTyped" password :submit="runLife" @close="life=undefined">
<p v-if="life.mode==='delete'&&!life.app.lifecycle">This archives the app immediately, revokes its keys and schedules deletion after 7 days. You can restore it during that time. If scheduling fails, the app stays archived.</p>
<p v-else>{{lifeText[life.mode][2]}}</p>
<p v-if="life.mode==='delete'&&life.app.lifecycle" class="hint">Before you erase: make a backup of this environment (Recovery) and export anything you need. Erasing is possible 7 days after this request.</p>
<p v-if="life.mode==='purge'&&life.app.lifecycle?.purge_after" class="hint">Deletion was requested; erasing was possible from {{when(life.app.lifecycle.purge_after)}}.</p>
<p v-if="(life.mode==='delete'&&life.app.lifecycle)||life.mode==='purge'" class="hint">Type the App ID <code>{{life.app.slug}}</code> to confirm.</p>
</Dialog>
<AddAppWizard v-if="wizard" @close="wizard=false" @advanced="wizard=false;edit()"/>
<Dialog v-if="editing" :confirm="f.edit?'Save changes':'Register app'"  :title="f.edit?'Edit app':'Register app'" password wide :submit="save" @close="editing=false">
<div class="split"><label>Name<input required maxlength="80" dir="auto" v-model.trim="f.name" name="name"></label>
<label>App ID<input dir="ltr" required :readonly="f.edit" v-model.trim="f.app" name="app" :placeholder="ctx.env+'-app'" maxlength="40" pattern="[a-z][a-z0-9\-]{1,39}" :aria-invalid="!!appIdError" aria-describedby="app-id-note" autocapitalize="none" autocomplete="off" spellcheck="false"><small id="app-id-note" :class="{danger:appIdError}" role="status">{{appIdError||(f.edit?'':'Lowercase letters, digits and hyphens, 2 to 40 characters. Example: my-app-android')}}</small></label>
<p v-if="f.edit" class="hint">Platform, identity and ID cannot change after registration. Register a new app to change them.</p><label>Platform<select :disabled="f.edit" v-model="f.platform"><option v-for="x in ['android','ios','web','macos','windows','linux','server','other']" :key="x" :value="x">{{formatPlatform(x)}}</option></select></label>
<label>{{f.platform==='android'?'Package name':f.platform==='ios'?'Bundle ID':'Client ID'}}<input dir="ltr" required :readonly="f.edit" v-model.trim="f.client" name="client"></label></div>
<label v-if="f.platform==='web'">Origin<input dir="ltr" placeholder="https://app.example.org" type="url" v-model.trim="f.origin" required></label>
<label class="check"><input type="checkbox" v-model="f.enabled">Enable app</label>
<h3 class="form-group">Sharing</h3><fieldset :disabled="f.edit"><legend>Set at registration only</legend>
<label class="check"><input type="checkbox" v-model="f.share_auth" @change="!f.share_auth&&(f.share_data=false)">Share Authentication<small>One user account works in every app of this environment.</small></label>
<label class="check"><input type="checkbox" :disabled="!f.share_auth" v-model="f.share_data">Share Database<small>Documents and Local files are visible to every app of this environment. Requires shared Authentication.</small></label>
<small>Identity and sharing are set at registration only. R2 files stay separate per app.</small></fieldset>
<h3 class="form-group">Storage</h3><fieldset><legend>Allowed storage</legend>
<div class="split"><div v-for="backend in ['local','r2']" :key="backend">
<label class="check"><input type="checkbox" :name="backend" :checked="f.allowed_backends.includes(backend)" @change="toggleStorage(backend,($event.target as HTMLInputElement).checked)">{{backend==='local'?'Local':'Cloudflare R2'}}</label>
<template v-if="f.allowed_backends.includes(backend)">
<label v-if="backend==='local'">Local file storage limit (MiB)<input type="number" min="0" :max="localMax" required v-model.number="f.local_mb" aria-describedby="local-why"><small id="local-why">{{localWhy}}</small><small v-if="sb&&sb.figures.reason==='budget'" role="status">{{localLeft}} MiB left of the maximum for this app after this value.</small></label>
<label v-else>R2 quota (MiB)<input type="number" min="0" max="10240" required v-model.number="f.storage_mb"></label>
<label v-for="s in storageScopes.filter(s=>s.startsWith(backend==='local'?'files.':'objects.'))" :key="s" class="check" dir="ltr"><input type="checkbox" :value="s" v-model="f.scopes">{{s}} <small>{{scopeInfo[s]}}</small></label>
</template></div></div>
<label v-if="f.allowed_backends.length">Default storage<select name="default_storage" v-model="f.default_storage" required>
<option v-for="b in f.allowed_backends" :key="b" :value="b">{{b==='local'?'Local':'Cloudflare R2'}}</option></select></label>
<small>{{localHint}} Cloudflare R2 needs a provider.</small><p v-for="w in (sb?.warnings||[]).filter(x=>x in warningText)" :key="w" class="warning" role="status">{{warningText[w]}}</p></fieldset>
<Scopes :options="data.allowed_scopes.filter(s=>!storageScopes.includes(s))" :descriptions="scopeInfo" v-model="f.scopes"/>
<h3 class="form-group">Daily limits</h3><p>Counted per day in UTC. 1,000,000 µUSD = 1 USD.</p><p class="hint">Sizing API requests: plan on about 10 calls per active user a day. An app with 20,000 installs needs roughly 60,000 to 100,000. Licenses, config and flags have their own allowance of the same size, and sync has its own, so they never use this one up. Up to 1,000,000, or 0 for no daily limit (the per-minute limit of 20,000 and the per-address limits still protect the server).</p>
<div class="split"><label v-for="[key,title,min,max] in limits" :key="key">{{title}}<input dir="ltr" type="number" :min="min" :max="max" required v-model.number="f[key]"></label></div>
<small>{{f.edit?'Issue a new key for any scopes you add.':'The public key is shown once after you save.'}} The <code>mail.send</code> scope needs a server key.</small>
</Dialog>
</template>
