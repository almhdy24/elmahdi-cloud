<script setup lang="ts">
import {ref,reactive,computed,watch,onMounted,onBeforeUnmount} from 'vue'
import {data,date,ctx,link,isProd,typedFor,run,change,formatPlatform,relTime,busy} from '../api'
import Grid from './Grid.vue'
import Dialog from './Dialog.vue'
import {pushContext,pushState,loadDevices,loadMessages,invalidatePreview,previewMatches,dryRun,startSend,continueSend,cancelSend,guarded,bytes,newKey,audienceText,stateWord,type Audience,type PushMessage,type PushDevice} from '../push'
// Push tab of Notifications: devices, composer with a live audience count, preview, confirm, history, clean-up.
const pushApps=computed(()=>data.value.apps.filter(a=>a.enabled&&a.scopes.includes('push.register')))
const fcmReady=computed(()=>data.value.providers.some(r=>r.service==='fcm'&&r.enabled))
const app=ref(pushApps.value.find(a=>a.slug===ctx.target)?.slug||pushApps.value[0]?.slug||'')
const appName=computed(()=>data.value.apps.find(a=>a.slug===app.value)?.name||app.value)
const lim=computed(()=>pushState.limits)
const newAudience=()=>({type:'all',topic:'',platform:'android',min:'',max:'',account:'',installation:''})
const aud=reactive(newAudience())
const newForm=()=>({title:'',body:'',link:'',ttl:86400,priority:'normal',rows:[] as {k:string;v:string}[]})
const form=reactive(newForm())
const audience=computed<Audience>(()=>{
 switch(aud.type){
  case 'topic':return {type:'topic',topic:aud.topic.trim()}
  case 'platform':return {type:'platform',platform:aud.platform}
  case 'version':return {type:'version',...(aud.min.trim()?{min:aud.min.trim()}:{}),...(aud.max.trim()?{max:aud.max.trim()}:{}),platform:aud.platform||undefined}
  case 'account':return {type:'account',account:aud.account.trim()}
  case 'installation':return {type:'installation',installation:aud.installation.trim()}
  default:return {type:'all'}
 }
})
const audienceReady=computed(()=>{
 const a=audience.value
 return a.type==='all'||(a.type==='topic'&&!!a.topic)||a.type==='platform'||(a.type==='version'&&!!(a.min||a.max))||(a.type==='account'&&!!a.account)||(a.type==='installation'&&/^[a-f0-9]{64}$/.test(a.installation||''))
})
const dataObject=computed(()=>Object.fromEntries(form.rows.filter(r=>r.k.trim()).map(r=>[r.k.trim(),r.v])))
const problem=computed(()=>{
 const l=lim.value
 if(!form.title.trim())return 'Enter a title.'
 if(bytes(form.title.trim())>l.title_bytes)return 'The title is longer than '+l.title_bytes+' bytes.'
 if(!form.body.trim())return 'Enter a message.'
 if(bytes(form.body.trim())>l.body_bytes)return 'The message is longer than '+l.body_bytes+' bytes.'
 if(form.link.trim()&&!/^[a-z][a-z0-9+.-]{1,30}:\/\/\S+$/.test(form.link.trim()))return 'The link must look like https://example.com/page or myapp://page.'
 if(bytes(form.link.trim())>l.link_bytes)return 'The link is longer than '+l.link_bytes+' bytes.'
 const keys=form.rows.map(r=>r.k.trim()).filter(Boolean)
 if(keys.length>l.data_keys)return 'Use at most '+l.data_keys+' data keys.'
 if(new Set(keys).size!==keys.length)return 'Each data key can appear once.'
 for(const k of keys)if(!/^[A-Za-z][A-Za-z0-9_.-]{0,39}$/.test(k)||/^(google|gcm)/i.test(k)||['from','message_type','notification','link'].includes(k))return 'The data key "'+k+'" is not allowed.'
 if(form.rows.reduce((n,r)=>n+(r.k.trim()?bytes(r.k.trim())+bytes(r.v):0),0)>l.data_bytes)return 'The data is larger than '+l.data_bytes+' bytes.'
 if(!audienceReady.value)return 'Complete the audience.'
 return ''
})
const preview=computed(()=>pushState.preview)
const count=computed(()=>preview.value?.audience??0)
const canSend=computed(()=>!problem.value&&fcmReady.value&&previewMatches(app.value,audience.value)&&!pushState.current)
const wide=computed(()=>audience.value.type==='all')
const danger=computed(()=>wide.value&&isProd.value)
const confirmOpen=ref(false)
let timer=0
function refreshPreview(){
 invalidatePreview();confirmOpen.value=false;clearTimeout(timer)
 timer=window.setTimeout(()=>{if(audienceReady.value)dryRun(app.value,audience.value)},250)
}
watch([app,()=>JSON.stringify(audience.value)],refreshPreview,{flush:'sync'})
watch(app,a=>{
 pushContext.reset(a)
 confirmOpen.value=false;clean.open=false;page.value=0;search.value='';platform.value=''
 Object.assign(aud,newAudience());Object.assign(form,newForm())
 loadDevices(a,filters());loadMessages(a)
},{flush:'sync'})
onMounted(()=>{if(app.value){loadDevices(app.value);loadMessages(app.value);refreshPreview()}})
onBeforeUnmount(()=>{clearTimeout(timer);pushContext.reset()})
// Any audience beyond a single installation asks for the owner password again (the server enforces the same rule).
const needsPassword=computed(()=>audience.value.type!=='installation')
const send=(password:string)=>run(async()=>{
 if(!canSend.value)return
 const current=pushContext.capture()
 await startSend({app:app.value,...(needsPassword.value?{password}:{}),audience:audience.value,title:form.title.trim(),body:form.body.trim(),...(form.link.trim()?{link:form.link.trim()}:{}),
  data:dataObject.value,ttl:form.ttl,priority:form.priority})
 if(!current())return
 form.title='';form.body='';form.link='';form.rows=[]
 loadDevices(app.value,filters());dryRun(app.value,audience.value)
})
// devices
const search=ref(''),platform=ref(''),page=ref(0)
const filters=()=>({search:search.value.trim()||undefined,platform:platform.value||undefined,offset:page.value*25,limit:25})
const find=()=>{page.value=0;return loadDevices(app.value,filters())}
const turn=(d:number)=>{page.value=Math.max(0,page.value+d);return loadDevices(app.value,filters())}
const summary=computed(()=>pushState.summary&&pushState.summary.app===app.value?pushState.summary:null)
const deviceCells=(d:PushDevice)=>[d.installation,formatPlatform(String(d.platform)),d.app_version||'—',d.locale||'—',d.account||'—',d.enabled?'Enabled':'Disabled',relTime(Number(d.seen)||0)]
const messageCells=(m:PushMessage)=>[date(Number(m.created)),m.app,m.title,audienceText(m.audience),(Number(m.accepted)||0)+' of '+(Number(m.total)||0),Number(m.failed)||0,Number(m.removed)||0,stateWord(String(m.state))]
function useAudience(d:PushDevice){aud.type='installation';aud.installation=d.installation}
function useAccount(d:PushDevice){if(d.account){aud.type='account';aud.account=d.account}}
// clean-up
const clean=reactive({open:false,what:'stale',days:270})
const cleanDays=computed(()=>clean.what==='history'?90:270)
watch(()=>clean.what,()=>{clean.days=cleanDays.value})
const purge=(password:string)=>{const current=pushContext.capture();return change('push-purge',{app:app.value,what:clean.what,...(clean.what==='stale'||clean.what==='history'?{days:clean.days}:{}),password},{'Idempotency-Key':newKey()}).then(()=>{if(current()){loadDevices(app.value,filters());loadMessages(app.value)}})}
const typedAll=computed(()=>clean.what==='all'?typedFor():undefined)
const ttlChoices=[[3600,'1 hour'],[86400,'1 day'],[604800,'7 days'],[2419200,'28 days']] as const
</script>
<template>
<div v-if="!pushApps.length" class="ui-card" data-test="push-noscope">
 <h2 class="ui-card-title">Push notifications are off for every app</h2>
 <p class="hint">Turn on the <code>push.register</code> scope for an app, issue a new public key, then register devices from the app with the SDK.</p>
 <RouterLink :to="link('apps')">Open Apps</RouterLink>
</div>
<template v-else>
<div v-if="!fcmReady" class="ui-banner" data-tone="warn" role="status"><div><p>Firebase Cloud Messaging is not set up in this environment, so nothing can be sent yet. <RouterLink :to="link('providers')">Add the service account in Providers</RouterLink>.</p></div></div>
<div class="tools"><label>App<select v-model="app" aria-label="App"><option v-for="a in pushApps" :key="a.slug" :value="a.slug">{{a.name}}</option></select></label>
<button @click="clean.open=true" :disabled="!summary">Clean up…</button></div>

<section class="ui-card" aria-labelledby="push-devices"><h2 id="push-devices" class="ui-card-title">Devices</h2>
<p v-if="pushState.problem" role="alert" class="error-text">{{pushState.problem}}</p>
<div class="chips push-counts" v-if="summary"><span class="status" data-tone="info"><bdi>{{summary.total}} devices</bdi></span><span class="status" data-tone="ok"><bdi>{{summary.enabled}} receiving</bdi></span><span v-if="summary.opted_out" class="status" data-tone="off"><bdi>{{summary.opted_out}} opted out</bdi></span><span class="status"><bdi>{{summary.installations}} installations</bdi></span>
<span v-for="(n,p) in summary.platforms" :key="p" class="status"><bdi>{{formatPlatform(String(p))}} {{n}}</bdi></span></div>
<p v-if="summary&&summary.topics.length" class="hint">Topics: <code v-for="t in summary.topics" :key="t.topic" class="push-topic">{{t.topic}} ({{t.count}})</code></p>
<p v-if="!summary||!summary.total" class="hint">No device has registered yet. The app calls <code>CloudPush.register</code> with its Firebase token.</p>
<div class="tools" v-if="summary&&summary.total"><input v-model.trim="search" dir="ltr" placeholder="Account ID, installation ID, version or topic" aria-label="Search devices" @keyup.enter="find"><select v-model="platform" aria-label="Platform" @change="find"><option value="">All platforms</option><option value="android">Android</option><option value="ios">iOS</option><option value="web">Web</option><option value="macos">macOS</option></select><button @click="find">Search</button></div>
<Grid v-if="summary&&summary.total" :rows="summary.devices" inline :headers="['Installation ID','Platform','Version','Locale','Account ID','Push','Last seen']" :cells="deviceCells" v-slot="{row}"><button @click="useAudience(row)">Send to this</button><button v-if="row.account" @click="useAccount(row)">Send to account</button></Grid>
<div class="tools" v-if="summary&&(page>0||summary.more)"><button :disabled="page===0" @click="turn(-1)">Previous</button><button :disabled="!summary.more" @click="turn(1)">Next</button></div>
</section>

<section class="ui-card push-compose" aria-labelledby="push-new"><h2 id="push-new" class="ui-card-title">New push message</h2>
<div v-if="pushState.current" class="ui-banner" data-tone="warn" role="status" data-test="push-progress"><div><p><bdi>{{pushState.current.title}}</bdi>: {{pushState.current.targeted}} of {{pushState.current.total}} devices handled, {{pushState.current.accepted}} accepted. Each step sends up to {{lim.chunk}} devices.</p>
<div class="actions"><button class="primary" :disabled="busy" @click="guarded(()=>continueSend(pushState.current!.id))">Continue</button><button @click="guarded(()=>cancelSend(pushState.current!.id))">Cancel send</button></div></div></div>
<div class="push-layout"><form @submit.prevent="canSend&&(confirmOpen=true)" class="push-form">
<fieldset><legend>Audience</legend>
<label>Send to<select v-model="aud.type"><option value="all">All devices of the app</option><option value="topic">A topic</option><option value="platform">A platform</option><option value="version">An app version range</option><option value="account">One account</option><option value="installation">One installation</option></select></label>
<label v-if="aud.type==='topic'">Topic<input dir="ltr" v-model.trim="aud.topic" placeholder="news" maxlength="40" required></label>
<label v-if="aud.type==='platform'||aud.type==='version'">Platform<select v-model="aud.platform"><option v-if="aud.type==='version'" value="">Any platform</option><option value="android">Android</option><option value="ios">iOS</option><option value="web">Web</option><option value="macos">macOS</option></select></label>
<div v-if="aud.type==='version'" class="split"><label>From version<input dir="ltr" v-model.trim="aud.min" placeholder="1.2.0"></label><label>To version (inclusive)<input dir="ltr" v-model.trim="aud.max" placeholder="1.4.9"></label></div>
<label v-if="aud.type==='account'">Account ID<input dir="ltr" v-model.trim="aud.account" required></label>
<label v-if="aud.type==='installation'">Installation ID<input dir="ltr" v-model.trim="aud.installation" required placeholder="64 characters from the Devices table"></label>
<p class="push-count" role="status" data-test="push-count"><template v-if="!audienceReady">Complete the audience to see how many devices match.</template><template v-else-if="!preview">Counting…</template><template v-else><strong>{{preview.audience}}</strong> {{preview.audience===1?'device':'devices'}} in {{preview.installations}} {{preview.installations===1?'installation':'installations'}}<template v-if="preview.opted_out"> ({{preview.opted_out}} opted out and skipped)</template>.<template v-if="preview.audience>lim.max_audience"> One send covers at most {{lim.max_audience}} devices. Narrow the audience.</template></template></p>
</fieldset>
<label>Title<input dir="auto" v-model="form.title" required><small :data-over="bytes(form.title.trim())>lim.title_bytes">{{bytes(form.title.trim())}} of {{lim.title_bytes}} bytes</small></label>
<label>Message<textarea dir="auto" rows="4" v-model="form.body" required/><small :data-over="bytes(form.body.trim())>lim.body_bytes">{{bytes(form.body.trim())}} of {{lim.body_bytes}} bytes</small></label>
<label>Link (optional)<input dir="ltr" v-model.trim="form.link" placeholder="myapp://orders/42 or https://example.com"></label>
<div class="split"><label>Keep for<select v-model.number="form.ttl"><option v-for="[s,l] in ttlChoices" :key="s" :value="s">{{l}}</option></select></label><label>Priority<select v-model="form.priority"><option value="normal">Normal</option><option value="high">High (time-sensitive)</option></select></label></div>
<fieldset><legend>Data (optional, delivered to the app)</legend>
<div v-for="(r,i) in form.rows" :key="i" class="split"><label>Key<input dir="ltr" v-model.trim="r.k" placeholder="screen"></label><label>Value<input dir="auto" v-model="r.v"></label><button type="button" @click="form.rows.splice(i,1)">Remove</button></div>
<button type="button" :disabled="form.rows.length>=lim.data_keys" @click="form.rows.push({k:'',v:''})">Add data</button></fieldset>
<p v-if="problem&&(form.title||form.body)" class="hint" role="status">{{problem}}</p>
<div class="actions"><button class="primary" :disabled="!canSend">Review and send</button></div>
</form>
<aside class="push-preview" aria-label="Preview"><h3>Preview</h3><div class="push-card"><small>{{appName}} · now</small><strong dir="auto">{{form.title.trim()||'Title'}}</strong><p dir="auto">{{form.body.trim()||'Your message appears here.'}}</p><small v-if="form.link.trim()" dir="ltr">{{form.link.trim()}}</small></div>
<p class="hint">Android and iOS cut long text. Keep the first line short.</p></aside></div>
</section>

<section class="ui-card" aria-labelledby="push-history"><h2 id="push-history" class="ui-card-title">Sent messages</h2>
<Grid :rows="pushState.messages" inline :headers="['Sent','App','Title','Audience','Accepted','Failed','Removed','Status']" :cells="messageCells" empty="No push message was sent yet." v-slot="{row}"><button v-if="row.state==='sending'" :disabled="busy" @click="guarded(()=>continueSend(row.id))">Continue</button></Grid>
<div class="tools" v-if="pushState.more"><button @click="loadMessages(app,pushState.next||undefined)">Older messages</button></div>
<p class="hint">Accepted means Firebase took the message, not that the phone showed it. Removed devices had a token Firebase reported as no longer valid.</p>
</section>

<Dialog v-if="confirmOpen&&canSend" :tone="danger?'danger':'default'" :typed="danger?typedFor():undefined" confirm="Send now" :password="needsPassword" :title="danger?'Send to every device in Production?':'Send this message?'" :submit="send" @close="confirmOpen=false"
 :description="'This sends to '+count+' '+(count===1?'device':'devices')+' of '+appName+(wide?'':' ('+audienceText(audience)+')')+'. A sent message cannot be recalled.'">
<div class="push-card"><strong dir="auto">{{form.title.trim()}}</strong><p dir="auto">{{form.body.trim()}}</p></div>
<p v-if="count>lim.chunk" class="hint">The send runs in steps of {{lim.chunk}} devices. After this one, press Continue until it finishes.</p>
</Dialog>
<Dialog v-if="clean.open" confirm="Remove" tone="danger" title="Remove push data" :typed="typedAll" password :submit="purge" @close="clean.open=false">
<label>Remove<select v-model="clean.what"><option value="stale">Devices not seen for a long time</option><option value="opted_out">Devices that opted out</option><option value="history">Old sent messages</option><option value="all">Every device of this app</option></select></label>
<label v-if="clean.what==='stale'||clean.what==='history'">Older than (days)<input type="number" v-model.number="clean.days" :min="clean.what==='history'?7:30" max="3650" required></label>
<p class="hint">Apps register again the next time they start, so removing devices only pauses push until then.</p>
</Dialog>
</template>
</template>
