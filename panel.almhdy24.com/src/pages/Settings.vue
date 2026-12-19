<script setup lang="ts">
import {computed,ref,watch} from 'vue'
import {view,p,change,busy,typedFor,isProd} from '../api'
import Dialog from '../components/Dialog.vue'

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
  if(a[k]!==b[k])rows.push(label+' · '+(a[k]||'—')+' ← '+(b[k]||'—'))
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
</script>
<template>
<form id="settings" @submit.prevent="review">
 <label>Project name<input dir="auto" v-model.trim="f.name" required maxlength="90"></label>
 <label>Description<textarea dir="auto" v-model="f.description" maxlength="512"/></label>
 <h2>Services</h2>
 <div class="split"><label class="check" v-for="(title,k) in options" :key="k"><input type="checkbox" :value="k" v-model="f.services">{{title}}</label></div>
 <label>Local storage quota per Database (MiB)<input type="number" min="1" max="20" v-model.number="f.quota" required></label>
 <button class="primary" :disabled="busy">Save changes</button> <small v-if="!dirty" role="status">No changes</small>
 <button type="button" v-if="dirty" :disabled="busy" @click="sync">Discard changes</button>
</form>
<section class="danger-zone">
 <h2 class="danger">Danger zone</h2>
 <p v-if="dirty">Save or discard the form changes first.</p>
 <div class="row"><p>{{original.enabled?'While paused, apps cannot reach any service.':'Apps regain access to the enabled services.'}}</p>
 <button :class="{danger:original.enabled}" :disabled="busy||dirty" @click="mode='enabled'">{{original.enabled?'Pause environment':'Resume environment'}}</button></div>
 <div class="row"><p>{{original.registration?'Registration is open. Closing it does not affect existing users.':'Opening it lets anyone create a user when Authentication is on.'}}</p>
 <button :disabled="busy||dirty" @click="mode='registration'">{{original.registration?'Close registration':'Open registration'}}</button></div>
</section>
<Dialog v-if="mode" title="Review changes" :submit="save" :confirm="verb" :tone="dangerous?'danger':'default'" :typed="isProd&&dangerous?typedFor():undefined" @close="mode=undefined">
 <ul><li v-for="row in changes" :key="row">{{row}}</li></ul>
 <p v-if="pausing" class="warning">Apps will not be able to reach any service.</p>
 <p v-if="removed.includes('auth')" class="warning">Turning off Authentication ends all user sessions.</p>
 <p v-if="dataOff" class="warning">Apps lose access to the data of disabled services. The data is kept.</p>
</Dialog>
</template>
