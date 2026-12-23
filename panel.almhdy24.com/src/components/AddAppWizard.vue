<script setup lang="ts">
import {computed,onMounted,ref} from 'vue'
import {api,ctx,data,p,view,run,refreshAfterSave,request,error,sessionLost,idProblem,formatPlatform,scopeInfo,busy} from '../api'
import {identityProblem,identityLabel,identityExample,missingServices,presets,SERVER_ONLY_SCOPES} from '../cloudConfig'
import Scopes from './Scopes.vue'
import ConfigFiles from './ConfigFiles.vue'
import ErrorChip from './ErrorChip.vue'
// `preset` lets the UI harness render any step without clicking through.
const props=defineProps<{preset?:{step:number;form?:Partial<{platform:string;name:string;app:string;client:string;scopes:string[]}>;key?:string}}>()
const emit=defineEmits<{close:[];advanced:[]}>()
const dialog=ref<HTMLDialogElement>()
const step=ref(props.preset?.step??1),ack=ref(false),password=ref(''),key=ref(props.preset?.key??'')
const f=ref({platform:'android',name:'',app:'',client:'',scopes:['config.read','flags.read'] as string[],...props.preset?.form})
const platforms=['android','ios','web','macos','windows','linux','other','server']
const steps=['Platform','Identity','Services','Done']
onMounted(()=>dialog.value?.showModal())
const web=computed(()=>f.value.platform==='web')
const idError=computed(()=>idProblem(f.value.app,ctx.env+'-app'))
const clientError=computed(()=>identityProblem(f.value.platform,f.value.client))
const identityOk=computed(()=>!!f.value.name&&!!f.value.app&&!idError.value&&!!f.value.client&&!clientError.value&&!data.value.apps.some(a=>a.slug===f.value.app))
const taken=computed(()=>data.value.apps.some(a=>a.slug===f.value.app))
// Server-only scopes (mail.send, licenses.manage) are offered to Server apps only: a public key must never hold them.
const options=computed(()=>data.value.allowed_scopes.filter(s=>f.value.platform==='server'||!SERVER_ONLY_SCOPES.includes(s)))
const missing=computed(()=>missingServices(f.value.scopes,p.value.services))
const serviceNames:Record<string,string>={auth:'Authentication',config:'Remote Config',database:'Database',storage:'Storage',licenses:'Licenses'}
function pick(platform:string){f.value.platform=platform;f.value.client='';f.value.scopes=platform==='server'?[]:['config.read','flags.read'];step.value=2}
async function register(){
 const m=f.value,scopes=m.scopes.filter(s=>m.platform==='server'||!SERVER_ONLY_SCOPES.includes(s))
 const backends=[...(scopes.some(s=>s.startsWith('files.'))?['local']:[]),...(scopes.some(s=>s.startsWith('objects.'))?['r2']:[])]
 const body={app:m.app,name:m.name,platform:m.platform,client:m.client,origin:web.value?m.client:'',enabled:true,edit:false,share_auth:false,share_data:false,scopes,
  daily:1000,storage_mb:10,ai_daily:0,ai_budget:0,mail_daily:0,local_mb:5,allowed_backends:backends,default_storage:backends[0]??null}
 const r=await run(()=>request<{secret?:string}>('application',{...ctx,version:view.value?.selected.version,...body,password:password.value})).catch(()=>undefined) as {secret?:string}|undefined
 password.value=''
 if(!r)return
 key.value=r.secret||''
 step.value=4
 await refreshAfterSave()
}
function close(){
 if(busy.value)return
 if(step.value===4&&f.value.platform!=='server'&&!ack.value)return
 key.value='';if(step.value!==4)error.value='';emit('close')
}
</script>
<template>
<dialog ref="dialog" class="wide wizard" aria-label="Add app" @cancel.prevent="close">
 <h2>Add app</h2>
 <ol class="steps" aria-label="Progress"><li v-for="(s,i) in steps" :key="s" :aria-current="step===i+1?'step':undefined">{{i+1}}. {{s}}</li></ol>
 <section v-if="step===1"><h3>Which platform is the app for?</h3>
  <div class="split"><button v-for="x in platforms" :key="x" type="button" :data-platform="x" @click="pick(x)">{{formatPlatform(x)}}</button></div>
  <p class="hint">The platform fixes how the app is identified. You cannot change it after registration.</p>
  <div class="actions"><button type="button" @click="emit('advanced')">Use the full form</button><button type="button" data-act="close" @click="close">Cancel</button></div>
 </section>
 <form v-else-if="step===2" @submit.prevent="step=3">
  <h3>{{formatPlatform(f.platform)}} identity</h3>
  <p v-if="f.platform==='server'" class="hint">A server app calls the API with a server key from your own server. No config file is made for it.</p>
  <div class="split"><label>Name<input required maxlength="80" dir="auto" v-model.trim="f.name" name="name"></label>
  <label>App ID<input dir="ltr" required v-model.trim="f.app" name="app" :placeholder="ctx.env+'-app'" maxlength="40" :aria-invalid="!!idError||taken" autocapitalize="none" autocomplete="off" spellcheck="false"><small :class="{danger:idError||taken}" role="status">{{idError||(taken?'That App ID is already used in this environment.':'Lowercase letters, digits and hyphens. It appears in the app URL.')}}</small></label></div>
  <label>{{identityLabel(f.platform)}}<input dir="ltr" required v-model.trim="f.client" name="client" :placeholder="identityExample(f.platform)" :type="web?'url':'text'" :aria-invalid="!!clientError" autocapitalize="none" autocomplete="off" spellcheck="false"><small :class="{danger:clientError}" role="status">{{clientError||(web?'Browsers must call the API from exactly this origin.':'Identifies the app. It is checked when the app registers.')}}</small></label>
  <div class="actions"><button class="primary" :disabled="!identityOk">Next</button><button type="button" @click="step=1">Back</button></div>
 </form>
 <form v-else-if="step===3" @submit.prevent="register">
  <h3>Services and scopes</h3>
  <p class="hint">Pick what this app may use. Services turned off in Environment settings are listed below if you pick a scope that needs one.</p>
  <Scopes :options="options" :presets="presets" :descriptions="scopeInfo" v-model="f.scopes"/>
  <p v-if="missing.length" class="warning" role="status">Turned off in this environment: {{missing.map(s=>serviceNames[s]||s).join(', ')}}. Turn them on in Environment settings or the app will be refused.</p>
  <label>Owner password<input required type="password" autocomplete="current-password" v-model="password" name="password" dir="ltr"></label>
  <p role="alert" class="error-text" v-if="error&&!sessionLost">{{error}} <ErrorChip/></p>
  <div class="actions"><button class="primary" :disabled="busy||!f.scopes.length">{{busy?'Working…':'Register app'}}</button><button type="button" :disabled="busy" @click="step=2">Back</button></div>
 </form>
 <section v-else><h3>{{f.name}} is registered</h3>
  <p role="alert" class="error-text" v-if="error&&!sessionLost">{{error}} <ErrorChip/></p>
  <p v-if="f.platform==='server'">Create a server key for this app in API keys. Server keys are for your server only.</p>
  <template v-else>
   <p>This public key is shown once. Copy it now, or use the config file below.</p>
   <textarea class="mono" readonly aria-label="Public key" :value="key" rows="2"/>
   <ConfigFiles :app="f.app" :key-value="key"/>
   <p class="hint">Package <bdi>elmahdi_cloud</bdi> reads the file with <code>CloudConfig.fromJson</code>. Base URL: <bdi>{{api}}</bdi></p>
  </template>
  <label v-if="f.platform!=='server'" class="check"><input type="checkbox" v-model="ack">I copied the key or saved the file</label>
  <div class="actions"><button type="button" class="primary" :disabled="f.platform!=='server'&&!ack" @click="close">Done</button></div>
 </section>
</dialog>
</template>
