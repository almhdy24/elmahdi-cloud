<script setup lang="ts">
import PageAction from "../components/PageAction.vue"
import {link} from '../api'
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import CodeSnippet from '../components/ui/CodeSnippet.vue'
import Badge from '../components/ui/Badge.vue'
import SegmentedControl from '../components/ui/SegmentedControl.vue'
import Icon from '../components/ui/Icon.vue'
import {ref,computed,watch} from 'vue'
import {useRoute} from 'vue-router'
import {data,service,ctx,change,refresh,date,parseList,featureProblem,api,type License,type Trial} from '../api'
import {licenseEvents} from '../labels'
const route=useRoute()
const tab=computed(()=>['trials','api'].includes(String(route.query.tab))?String(route.query.tab):'licenses')
const hasApp=computed(()=>data.value.apps.length>0)
const active=computed(()=>!!data.value?.licenses&&service('licenses'))
const user=computed(()=>active.value&&service('auth')?data.value.users.find(u=>u.id===route.query.user)?.id:'')
const fresh=(subject='')=>({label:'',subject,mode:subject?'account':'device',hardware:'off',fingerprint:'',features:['pro'],permanent:false,seats:1,days:30})
const f=ref(fresh(user.value)),op=ref(user.value?'issue':''),current=ref<License>(),seat=ref(''),days=ref(30),q=ref(ctx.search)
const guards=ref(['database','storage'].filter(s=>service('require_'+s)))
const licApp=computed(()=>data.value.apps.find(a=>a.enabled&&a.scopes.includes('licenses.use'))||data.value.apps[0])
const appScope=computed(()=>data.value.apps.some(a=>a.scopes.includes('licenses.use')))
const hasKey=computed(()=>data.value.keys.some(k=>!k.revoked&&k.kind==='public'&&parseList(k.scopes).includes('licenses.use')))
const guideSteps=computed(()=>[
 {done:!!active.value,title:'Turn on Licenses',note:'Environment settings, Services.',to:link('settings'),label:'Open settings'},
 {done:appScope.value,title:'Give an app the licenses.use scope',note:hasApp.value?'Edit the app and tick Redeem and check licenses.':'Register the app first.',to:link('apps',hasApp.value?{}:{intent:'register'}),label:hasApp.value?'Open apps':'Register app'},
 {done:hasKey.value,title:'Create a public key with licenses.use',note:'The key (ecp_) ships inside the app. It is shown once.',to:link('keys',{intent:'issue'}),label:'Create key'},
 {done:data.value.licenses.length>0,title:'Issue a license',note:'You get a one-time code to give to the user.',to:'',label:'Issue license'}
])
const guideOpen=computed(()=>!data.value.licenses.length&&guideSteps.value.some(x=>!x.done))
// Free trials: per-app settings and a list. Both owner actions ask for the password, like the other license actions.
const trialRows=computed(()=>data.value.apps.map(a=>({...(data.value.trial_settings.find(t=>t.app===a.slug)||{enabled:false,days:7,features:[] as string[]}),app:a.slug,name:a.name})))
const trialForm=ref({app:'',enabled:true,days:7,features:'pro'})
const trialCurrent=ref<Trial>(),trialUser=ref('')
const trialFeatureList=computed(()=>trialForm.value.features.split(',').map(x=>x.trim()).filter(Boolean))
const trialFeatureError=computed(()=>trialFeatureList.value.map(featureProblem).find(Boolean)||(trialForm.value.enabled&&!trialFeatureList.value.length?'Name at least one feature.':''))
const trialStates:Record<string,string>={active:'Active',expired:'Expired',reset:'Reset'}
function editTrial(r:{app:string;enabled:boolean;days:number;features:string[]}){trialForm.value={app:r.app,enabled:r.enabled||!data.value.trial_settings.some(t=>t.app===r.app),days:r.days,features:r.features.join(', ')||'pro'};op.value='trial-settings'}
function saveTrial(password:string){
 if(op.value==='trial-settings')return change('trial-settings',{password,app:trialForm.value.app,enabled:trialForm.value.enabled,days:trialForm.value.days,features:trialFeatureList.value})
 return change('trial-reset',{password,...(trialCurrent.value?{trial:trialCurrent.value.id}:{subject:trialUser.value})})
}
// Admin API help card (server to server).
const adminApp=computed(()=>data.value.apps.find(a=>a.enabled&&a.scopes.includes('licenses.manage'))?.slug||licApp.value?.slug||'your-app-id')
const adminBase=computed(()=>`${api}projects/${ctx.project}/envs/${ctx.env}/apps/${adminApp.value}/licenses/admin`)
const adminRoutes:[string,string][]=[['list','Page through licenses. Filters: status, mode, search, limit (1 to 100), offset.'],['get','One license with its devices and latest events.'],
 ['issue','Create a license. Returns the one-time code unless it is bound to a user (HTTP 201).'],['invite','Issue a replacement code (valid 24 hours).'],['extend','Add days. Not for permanent licenses.'],
 ['revoke','End a license for good.'],['release','Free one device seat.'],['cancel','Cancel the pending code.'],['events','Timeline of one license, newest first.'],
 ['users-search','Find app users by email or name before binding a license.'],['trials','List trials. Filter: status.'],['trial-reset','Let a device or an account start a new trial.']]
const adminCurl=computed(()=>`# Server key (ecs_) with the licenses.manage scope. Keep it on your server.
curl -sS -X POST '${adminBase.value}/issue' \\
  -H 'Content-Type: application/json' \\
  -H 'X-Project-Key: ecs_...' \\
  -H "Idempotency-Key: $(uuidgen)" \\
  -d '{"label":"Ahmed","mode":"device","features":["pro"],"seats":1,"days":30}'
# {"ok":true,"license":{...},"code":"lic_...","code_until":1790000000}
# Sending the same request with the same Idempotency-Key returns the same answer.`)
const trialSdk=`final licenses = CloudLicenses(/* project, environment, app, publicKey, installationKey */);
final trial = await licenses.startTrial();    // same installation, hardware or account: the same trial
if (trial.isActive) { /* unlock trial.features for trial.remainingSeconds */ }
final status = await licenses.trialStatus();  // eligible, active, expired or converted`
const sdkMode=ref('device')
const sdkCode=computed(()=>{
 const id=`  project: '${ctx.project}',\n  environment: '${ctx.env}',\n  app: '${licApp.value?.slug||'your-app-id'}',\n  publicKey: 'ecp_...', // the public key from Keys`
 if(sdkMode.value==='account')return `import 'package:elmahdi_cloud/elmahdi_cloud.dart';

final licenses = CloudLicenses(
${id}
);
try {
  // accessToken: the signed-in user's token from Authentication (auth.start)
  final access = await licenses.check(accessToken: token);
  if (access.allows('pro')) { /* unlock the feature */ }
} finally {
  licenses.close();
}`
 return `import 'package:elmahdi_cloud/elmahdi_cloud.dart';

// Create once with newInstallationKey(), keep it in secure storage, never regenerate it.
final licenses = CloudLicenses(
${id}
  installationKey: installationKey,
);
try {
  // code: the one-time code you issued (lic_...), needed on the first launch only.
  final access = firstLaunch
      ? await licenses.redeem(code, deviceName: 'Phone')
      : await licenses.check();
  if (access.allows('pro')) { /* unlock the feature */ }
} finally {
  licenses.close();
}`
})
const modeInfo:Record<string,string>={device:'One phone or PC, no sign-in. The user enters the code once in the app.',account:'The license follows the signed-in user on any device. Needs Authentication.',combined:'Needs both the user and the device. Needs Authentication.'}
const quick=[30,90,365]
const featureError=computed(()=>featureProblem(custom.value))
if(route.query.intent==='issue'&&active.value&&!op.value){op.value='issue'}
watch(user,id=>{if(id&&!op.value){f.value=fresh(id);op.value='issue'}})
watch(()=>data.value?.selected.version,()=>{
 if(!data.value?.licenses)return
 if(op.value!=='policy')guards.value=['database','storage'].filter(s=>service('require_'+s))
})
const custom=ref('')
function addFeature(){
 const feature=custom.value.trim()
 if(!feature||featureProblem(feature))return
 if(!f.value.features.includes(feature))f.value.features.push(feature)
 custom.value=''
}
const hardwareText:Record<string,string>={off:'not used',required:'bound on first redeem',pinned:'pinned'}
const names:Record<string,string>={account:'Account',device:'Device',combined:'Account + Device'}
const states:Record<string,string>={active:'Active',pending:'Pending',expired:'Expired',revoked:'Revoked'}
const verbs:Record<string,string>={issue:'Issue license',invite:'Issue code',extend:'Extend license',release:'Release device',cancel:'Cancel code',revoke:'Revoke license',policy:'Save policy'}
const actions:Record<string,string>={issue:'Issue license',policy:'License policy',invite:'Issue a replacement code',cancel:'Cancel code',release:'Release device',extend:'Extend license',revoke:'Revoke license permanently'}
const pending=computed(()=>!!current.value&&(current.value.code_until||0)*1000>Date.now())
const canInvite=computed(()=>{const l=current.value;return l&&!l.revoked&&l.status!=='expired'&&(l.mode==='account'?!l.subject:l.devices.length<l.seats)})
function search(offset=0){ctx.search=q.value;ctx.offset=offset;return refresh()}
async function save(password:string){
 const v=f.value
 if(op.value==='policy')return change('license-policy',{password,guards:guards.value})
 if(op.value==='issue')return change('license',{...v,op:'issue',password,subject:v.mode==='device'?'':v.subject,
  hardware:v.mode==='account'?'off':v.hardware,fingerprint:v.hardware==='pinned'&&v.mode!=='account'?v.fingerprint:'',
  seats:v.mode==='account'?0:v.hardware==='pinned'?1:v.seats,features:v.features,days:v.permanent?0:v.days})
 return change('license',{op:op.value,password,id:current.value?.id,seat:seat.value,days:days.value})
}
</script>
<template>
<nav class="tabs" aria-label="Licenses sections"><RouterLink :to="link('licenses')" :aria-current="tab==='licenses'?'page':undefined">Licenses</RouterLink><RouterLink :to="link('licenses',{tab:'trials'})" :aria-current="tab==='trials'?'page':undefined">Free trials</RouterLink><RouterLink :to="link('licenses',{tab:'api'})" :aria-current="tab==='api'?'page':undefined">Admin API</RouterLink></nav>
<section v-if="tab==='licenses'" class="ui-card guide" aria-labelledby="lic-guide"><details :open="guideOpen||undefined"><summary id="lic-guide">Set up licenses<small v-if="guideSteps.some(x=>!x.done)"> · {{guideSteps.filter(x=>!x.done).length}} of {{guideSteps.length}} steps left</small><small v-else> · all steps done</small></summary>
<ol class="stepper"><li v-for="(x,i) in guideSteps" :key="x.title" :data-done="x.done||undefined" :data-next="x===guideSteps.find(y=>!y.done)||undefined">
<component :is="x.to?'RouterLink':'button'" v-bind="x.to?{to:x.to}:{type:'button','data-act':'guide-issue',disabled:!active,onClick:()=>{f=fresh();custom='';op='issue'}}"><span class="step-mark" aria-hidden="true"><Icon :name="x.done?'check':'key'" :size="20"/></span><span class="step-text"><span>{{i+1}}. {{x.title}}</span><small>{{x.done?'Done':x.note}}</small></span><span class="step-go">{{x.label}}</span></component></li></ol>
<h3 class="form-group">5. Call it from the app</h3>
<p>The Dart SDK (<code>elmahdi_cloud</code>) has <code>CloudLicenses</code> with <code>check()</code> and <code>redeem(code)</code>. Use the public key, never a server key.</p>
<SegmentedControl label="License type" v-model="sdkMode" :options="[{value:'device',label:'Device'},{value:'account',label:'Account'}]"/>
<details class="sdk-disclosure"><summary>Show the Dart code</summary><CodeSnippet lang="dart" label="Check or redeem a license" :code="sdkCode"/></details>
<small>Combined (account + device) licenses pass both the installation key and <code>accessToken</code>. A client-side check can be bypassed by a modified app: also check on your server for anything that must stay protected.</small>
</details></section>
<div class="empty" v-if="!active&&tab==='licenses'">Licenses is off. Turn it on in <RouterLink :to="link('settings')">Environment settings</RouterLink>, then follow the steps above.</div>
<template v-else-if="active">
<template v-if="tab==='licenses'">
<form class="tools" @submit.prevent="search()"><input type="search" v-model="q" placeholder="Name, license ID or user" aria-label="Search licenses" maxlength="80">
<button>Search</button><button type="button" @click="op='policy'">License policy</button><PageAction><button type="button" class="primary" data-act="lic-issue" @click="f=fresh();custom='';op='issue'">Issue license</button></PageAction></form>
<p class="hint">Licenses belong to the environment. The selected app decides which users you can bind.</p>
<Grid :rows="data.licenses" :secondary="['Features','Devices']" :headers="['License','Binding','Features','Devices','Status','Expires']" :cells="r=>[r.label,names[r.mode],r.features.join(', '),r.seats?r.devices.length+' / '+r.seats:'—',states[r.status],r.expires?date(r.expires):'Never']" empty="No licenses yet. Issue one to get a one-time code for a user." inline><template #default="{row}"><button data-act="lic-detail" @click="current=row;op='detail'">Manage</button></template><template #empty><button class="ui-btn-quiet" type="button" @click="f=fresh();custom='';op='issue'">Issue your first license</button></template></Grid>
<div v-if="ctx.offset||data.more" class="tools"><small v-if="data.licenses.length" role="status">Showing {{ctx.offset+1}} to {{ctx.offset+data.licenses.length}}</small><button v-if="ctx.offset" @click="search(ctx.offset-25)">Previous</button><button v-if="data.more" @click="search(ctx.offset+25)">Next</button></div>
</template>
<section v-if="tab==='trials'" class="ui-card guide" aria-labelledby="trial-h"><h2 id="trial-h">Free trials</h2>
<p class="hint">A trial lets a new installation try features before it has a license. The server keeps the clock and allows one trial per installation, per hardware fingerprint and per account, so reinstalling does not start another. Off by default.</p>
<Grid :rows="trialRows" :headers="['App','Trial','Length','Features']" :cells="r=>[r.name,r.enabled?'Enabled':'Disabled',r.days+' days',r.features.join(', ')||'—']" empty="Register an app first." inline><template #default="{row}"><button type="button" data-act="trial-edit" @click="editTrial(row)">Edit</button></template></Grid>
<h3 class="form-group">Trials</h3>
<Grid :rows="data.trials" :headers="['App','Device','Account','Started','Expires','Status']" :cells="r=>[r.app,r.device+(r.hardware?' · hardware':''),r.subject?data.users.find(u=>u.id===r.subject)?.email||r.subject:'—',date(r.started),date(r.expires),trialStates[r.status]||r.status]" empty="No trials yet. Enable one above and start it from the app with startTrial()."><template #default="{row}"><button v-if="row.status!=='reset'" type="button" data-act="trial-reset" @click="trialCurrent=row;op='trial-reset'">Reset trial</button></template></Grid>
<div class="tools"><button type="button" data-act="trial-reset-account" @click="trialCurrent=undefined;trialUser='';op='trial-reset'">Reset by account</button></div>
<details><summary>Start a trial from the app</summary><p>Public key with <code>licenses.use</code>. The SDK sends the installation key and, if you have one, the account token. The app never sends a time.</p><CodeSnippet lang="dart" label="Start or read the trial" :code="trialSdk"/></details>
</section>
<section v-if="tab==='api'" class="ui-card guide" aria-labelledby="admin-h"><details open><summary id="admin-h">Admin API for your own server</summary>
<p>Manage licenses and trials from your back office with a <strong>server key</strong> that has the <code>licenses.manage</code> scope. Create it in <RouterLink :to="link('keys',{intent:'issue'})">API keys</RouterLink> after adding the scope to the app. Every call is a POST with a JSON body to <code>{{adminBase}}/&lt;action&gt;</code>. Changes need an <code>Idempotency-Key</code> header and are audited with the key ID.</p>
<Grid :rows="adminRoutes" :headers="['Action','What it does']" :cells="r=>[r[0],r[1]]"/>
<CodeSnippet lang="bash" label="Issue a license" :code="adminCurl"/>
<small>Never put a server key in an app or a web page. Errors use the usual JSON shape and HTTP status (see docs/API.md).</small>
</details></section>
<template v-if="tab==='licenses'"><h2>Recent activity</h2><Grid :rows="data.events" :headers="['License','Action','Time']" :cells="r=>[r.label,licenseEvents[r.action]||r.action,date(r.created)]"/></template>
<Dialog v-if="op==='detail'&&current" :title="current.label" @close="op=''">
<p>{{names[current.mode]}} <Badge :tone="current.status==='active'?'ok':current.status==='pending'?'warn':current.status==='revoked'?'danger':'neutral'">{{states[current.status]}}</Badge> <small v-if="current.mode!=='account'">Hardware ID: {{hardwareText[current.hardware]||current.hardware}}</small></p><pre>{{current.id}}</pre>
<template v-if="current.subject"><p>User</p><pre>{{data.users.find(u=>u.id===current?.subject)?.email||current.subject}}</pre></template>
<Grid v-if="current.seats" inline :rows="current.devices" :headers="['Device','Redeem']" :cells="d=>[d.name,date(d.created)]" v-slot="{row}">
<button @click="seat=row.id;op='release'">Release device</button></Grid>
<p v-if="pending">The code is valid until {{date(current.code_until||0)}}</p>
<div v-if="!current.revoked" class="tools"><button v-if="canInvite" @click="op='invite'">{{pending?'Replace code':'Issue code'}}</button>
<button v-if="pending" @click="op='cancel'">Cancel code</button><button v-if="current.expires" @click="op='extend'">Extend</button>
<button class="danger" @click="op='revoke'">Revoke license</button></div>
</Dialog>
<Dialog v-else-if="op==='trial-settings'||op==='trial-reset'" :confirm="op==='trial-reset'?'Reset trial':'Save trial settings'" :tone="op==='trial-reset'?'danger':'default'" :title="op==='trial-reset'?'Reset a trial':'Trial settings: '+trialForm.app" :description="op==='trial-reset'?'The device or account can start a new trial. The old one stays in the list as Reset.':undefined" password :submit="saveTrial" @close="op='';trialCurrent=undefined">
<template v-if="op==='trial-settings'"><label class="check"><input type="checkbox" v-model="trialForm.enabled">Offer a free trial in this app</label>
<label>Length in days<input name="days" type="number" inputmode="numeric" required min="1" max="90" v-model.number="trialForm.days"></label>
<label>Features<input name="features" dir="ltr" class="mono" v-model="trialForm.features" :aria-invalid="!!trialFeatureError" placeholder="pro, export"><small :class="{danger:trialFeatureError}" role="status">{{trialFeatureError||'Comma separated. The app checks them by name, like a license feature.'}}</small></label></template>
<template v-else-if="trialCurrent"><p>{{trialCurrent.app}} · device {{trialCurrent.device}}<span v-if="trialCurrent.subject"> · account {{trialCurrent.subject}}</span></p></template>
<template v-else><label>User<select name="subject" required v-model="trialUser"><option value="" disabled>Choose a user</option><option v-for="u in data.users" :key="u.id" :value="u.id">{{u.email}}</option></select></label><small>Resets every trial that account started.</small></template>
</Dialog>
<Dialog v-else-if="op" :confirm="verbs[op]" :tone="op==='revoke'?'danger':'default'" :title="actions[op]" :description="op==='revoke'?'The license stops working on every device. This cannot be undone.':undefined" password :submit="save" @close="op=''">
<template v-if="op==='issue'">
<fieldset class="mode-pick"><legend>What does the license belong to?</legend>
<label class="check radio-card" v-for="(title,key) in names" :key="key"><input type="radio" name="mode" :value="key" v-model="f.mode" :disabled="key!=='device'&&!service('auth')" @change="f.mode==='device'&&(f.seats=1);f.mode==='account'&&(f.hardware='off')"><span>{{title}}<small>{{modeInfo[key]}}</small></span></label>
<small v-if="!service('auth')">Turn on Authentication in Environment settings to bind licenses to users.</small></fieldset>
<label>License name<input required name="label" v-model.trim="f.label" maxlength="80" placeholder="Pro license"></label>
<label v-if="f.mode!=='device'">User<select v-model="f.subject" name="subject"><option value="">First user who redeems the code</option><option v-for="u in data.users" :key="u.id" :value="u.id">{{u.email}} {{u.verified?'':' · unconfirmed'}}</option></select></label>
<template v-if="f.mode!=='account'"><label>Hardware ID<select v-model="f.hardware" name="hardware"><option value="off">No fingerprint</option><option value="required">Bind on redeem</option><option value="pinned">Pinned fingerprint</option></select></label>
<label v-if="f.hardware==='pinned'">SHA-256 fingerprint<input name="fingerprint" class="mono" dir="ltr" v-model.trim="f.fingerprint" required pattern="[a-f0-9]{64}" :aria-invalid="!!f.fingerprint&&!/^[a-f0-9]{64}$/.test(f.fingerprint)"><small :class="{danger:f.fingerprint&&!/^[a-f0-9]{64}$/.test(f.fingerprint)}">{{f.fingerprint&&!/^[a-f0-9]{64}$/.test(f.fingerprint)?'Exactly 64 lowercase hex characters ('+f.fingerprint.length+' now). The SDK prints it with CloudLicenses.fingerprint().':'Use the value of CloudLicenses.fingerprint() from the device.'}}</small></label>
<label v-else>Seats<input v-model.number="f.seats" type="number" required min="1" max="25"></label>
<small>Each code activates one device. Seats is how many devices may redeem codes for this license.</small></template>
<fieldset><legend>Features</legend><div class="chips">
 <label class="check" v-for="feature in new Set(['pro','database','storage','ai',...f.features])" :key="feature"><input type="checkbox" v-model="f.features" :value="feature" :required="!f.features.length">{{feature}}</label>
</div><div class="tools"><input dir="ltr" placeholder="custom_feature" aria-label="Custom feature" aria-describedby="feat-note" :aria-invalid="!!featureError" v-model="custom" @keydown.enter.prevent="addFeature"><button type="button" :disabled="!custom.trim()||!!featureError" @click="addFeature">Add feature</button></div><small id="feat-note" :class="{danger:featureError}" role="status">{{featureError||'The app checks a feature by name, for example access.allows(\'pro\').'}}</small></fieldset>
<div class="tools"><label class="check"><input type="radio" :value="true" v-model="f.permanent">Permanent</label>
<label class="check"><input type="radio" :value="false" v-model="f.permanent">Fixed duration</label></div>
<template v-if="!f.permanent"><div class="tools"><button v-for="d in quick" :key="d" type="button" :aria-pressed="f.days===d" @click="f.days=d">{{d}} days</button></div>
<label>Duration in days<input name="days" type="number" inputmode="numeric" required min="1" max="3650" v-model.number="f.days"></label></template></template>
<template v-else-if="op==='policy'"><p>Require a license with the matching feature for each service. Storage covers Local and R2.</p><label v-for="key in ['database','storage']" :key="key" class="check"><input type="checkbox" v-model="guards" :value="key">{{key}}</label></template>
<template v-else><p>{{current?.label}}</p>
<label v-if="op==='extend'">Extra days<input type="number" v-model.number="days" required min="1" max="3650"></label>
<p v-else class="warning">{{op==='revoke'?'Access stops on every bound device.':'Any pending code for this license is cancelled.'}}</p></template>
</Dialog></template>
</template>
