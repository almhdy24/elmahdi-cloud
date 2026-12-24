<script setup lang="ts">
import {link} from '../api'
import CopyValue from '../components/CopyValue.vue'
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import {ref,computed} from 'vue'
import {data,date,change,api,ctx,request,inform,run,UiError} from '../api'
import {checkServiceAccount,guarded} from '../push'
const labels:Record<string,string>={r2:'Cloudflare R2',resend:'Resend','resend-webhook':'Resend Webhook',openai:'OpenAI',gemini:'Gemini',fcm:'Firebase Cloud Messaging'}
const rows=computed(()=>Object.entries(labels).map(([service,name])=>({service,name,provider:data.value.providers.find(r=>r.service===service)})))
const f=ref({service:'',enabled:true,secret:'',account:'',access:'',bucket:'',from:''})
function edit(row:typeof rows.value[number]){
 const s=row.provider?.settings
 f.value={service:row.service,enabled:row.provider?!!row.provider.enabled:true,secret:'',account:s?.account||'',access:'',bucket:s?.bucket||'',from:s?.from||''}
}
const stored=computed(()=>data.value.providers.some(r=>r.service===f.value.service))
const account=computed(()=>f.value.service==='fcm'?checkServiceAccount(f.value.secret):{problem:''})
const identity=(r:{service:string;name:string;provider?:{settings:Record<string,string>}})=>r.service==='fcm'&&r.provider?.settings?.project_id?r.name+' · '+r.provider.settings.project_id:r.name
async function readFile(e:Event){
 const file=(e.target as HTMLInputElement).files?.[0]
 if(!file)return
 if(file.size>20000){f.value.secret='';inform('That file is too large to be a service account key.','danger');return}
 f.value.secret=(await file.text()).trim()
}
const save=(password:string)=>account.value.problem?run(async()=>{throw new UiError(account.value.problem)}):change('connector',{...f.value,password})
const testing=ref(false)
function test(){return guarded(async()=>{
 testing.value=true
 try{const r=await request<{project_id:string}>('push-test',{project:ctx.project,env:ctx.env});inform('Firebase accepted the service account for project '+r.project_id+'.')}
 finally{testing.value=false}
})}
// End-to-end provider test (provider-test): one real email, an R2 write/read/delete, or one short AI prompt.
const testable=['resend','r2','openai','gemini']
const probe=ref({service:'',to:'',model:''})
function openTest(service:string){probe.value={service,to:data.value.alerts?.email??'',model:data.value.routes.find(r=>r.provider===service)?.model??''}}
const testText=(r:Record<string,unknown>)=>r.service==='resend'?'Resend accepted the test email to '+r.to+' (id '+r.message_id+'). Delivery shows in Email when the webhook is set.'
 :r.service==='r2'?'R2 wrote, read back and deleted a test file ('+r.bytes+' bytes, '+r.ms+' ms).'
 :String(r.model)+' answered "'+String(r.reply)+'" ('+r.ms+' ms, '+r.input_tokens+' + '+r.output_tokens+' tokens).'
// Through run(): it shows the error in the dialog (and keeps it open) when the test fails; a bare request() failure was silent.
async function runTest(password:string){
 await run(async()=>{
  const r=await request<Record<string,unknown>>('provider-test',{project:ctx.project,env:ctx.env,service:probe.value.service,password,
   ...(probe.value.service==='resend'?{to:probe.value.to}:{}),...(['openai','gemini'].includes(probe.value.service)?{model:probe.value.model}:{})})
  inform(testText(r))
 })
 probe.value.service=''
}
</script>
<template>
<p class="hint">Credentials belong to this environment. Enter the secret only when you set up or replace it.</p>
<Grid mobile-layout="inline" :row-key="r=>r.service" :headers="['Provider','Status','Last updated']" :rows="rows" inline :cells="r=>[identity(r),r.provider?(r.provider.enabled?'Enabled':'Disabled'):'Not configured',date(r.provider?.updated||0)]" v-slot="{row}"><button v-if="testable.includes(row.service)&&row.provider?.enabled" type="button" @click="openTest(row.service)">Test</button><button @click="edit(row)">{{row.provider?'Manage':'Set up'}}</button><button v-if="row.service==='fcm'&&row.provider?.enabled" :disabled="testing" @click="test">{{testing?'Testing…':'Test'}}</button></Grid>
<p class="hint">SMTP is set in <code>.env</code> on the server. Choose the provider per app in <RouterLink :to="link('email')">Email</RouterLink>. Firebase Cloud Messaging powers push notifications, sent from <RouterLink :to="link('notifications',{tab:'push'})">Notifications</RouterLink>.</p>
<Dialog v-if="probe.service" :title="'Test '+labels[probe.service]" confirm="Run test" password :submit="runTest" @close="probe.service=''"
 :description="probe.service==='resend'?'Sends one real email from the configured sender.':probe.service==='r2'?'Writes a small file under ec/_provider-test/, reads it back and deletes it.':'Asks the model one short question. It uses a few tokens on your provider account.'">
<label v-if="probe.service==='resend'">Send to<input id="probe-to" required type="email" autocomplete="email" v-model.trim="probe.to"></label>
<label v-if="probe.service==='openai'||probe.service==='gemini'">Model<input id="probe-model" required dir="ltr" maxlength="80" v-model.trim="probe.model" placeholder="For example gemini-2.5-flash"><small>Prefilled from your AI routes when one uses this provider.</small></label>
</Dialog>
<Dialog confirm="Save provider" v-if="f.service" :title="labels[f.service]" password :submit="save" @close="f.service='';f.secret='';f.access=''">
<label class="check"><input type="checkbox" v-model="f.enabled">Enabled</label>
<template v-if="f.service==='r2'">
<label>Account ID<input required dir="ltr" v-model.trim="f.account"></label><label>Bucket<input required dir="ltr" v-model.trim="f.bucket"></label>
<label>Access Key ID<input dir="ltr" type="password" autocomplete="new-password" :required="!!f.secret" v-model.trim="f.access"></label></template>
<label v-if="f.service==='resend'">From<input required type="email" v-model.trim="f.from"></label>
<template v-if="f.service==='resend-webhook'"><p>Webhook URL</p><CopyValue label="Copy webhook URL" :value="api+'projects/'+ctx.project+'/envs/'+ctx.env+'/webhooks/resend'" /></template>
<template v-if="f.service==='fcm'">
<p class="hint">Firebase console, Project settings, Service accounts, Generate new private key. Upload the JSON file or paste it. It is checked here, then encrypted on the server and never shown again.<template v-if="stored"> Leave this empty to keep the stored key.</template></p>
<label>Service account file<input type="file" accept="application/json,.json" @change="readFile"></label>
<label>Service account JSON<textarea dir="ltr" spellcheck="false" autocomplete="off" rows="6" v-model="f.secret" :required="!stored" placeholder="{ &quot;type&quot;: &quot;service_account&quot;, … }"/></label>
<p v-if="account.problem" role="alert" class="error-text">{{account.problem}}</p>
<p v-else-if="account.account" class="hint">Project <code>{{account.account.project_id}}</code> · <code>{{account.account.client_email}}</code></p>
</template>
<label v-else>{{f.service==='r2'?'Secret Access Key':f.service==='resend-webhook'?'Signing Secret':'API Key'}}<input type="password" dir="ltr" v-model.trim="f.secret" autocomplete="new-password" :required="!!f.access||!data.providers.some(r=>r.service===f.service)"></label>
</Dialog>
</template>
