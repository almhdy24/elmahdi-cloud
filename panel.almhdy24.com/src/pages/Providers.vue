<script setup lang="ts">
import {link} from '../api'
import CopyValue from '../components/CopyValue.vue'
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import {ref,computed} from 'vue'
import {data,date,change,api,ctx} from '../api'
const labels:Record<string,string>={r2:'Cloudflare R2',resend:'Resend','resend-webhook':'Resend Webhook',openai:'OpenAI',gemini:'Gemini'}
const rows=computed(()=>Object.entries(labels).map(([service,name])=>({service,name,provider:data.value.providers.find(r=>r.service===service)})))
const f=ref({service:'',enabled:true,secret:'',account:'',access:'',bucket:'',from:''})
function edit(row:typeof rows.value[number]){
 const s=row.provider?.settings
 f.value={service:row.service,enabled:row.provider?!!row.provider.enabled:true,secret:'',account:s?.account||'',access:'',bucket:s?.bucket||'',from:s?.from||''}
}
</script>
<template>
<p class="hint">Credentials belong to this environment. Enter the secret only when you set up or replace it.</p>
<Grid :headers="['Provider','Status','Last updated']" :rows="rows" inline :cells="r=>[r.name,r.provider?(r.provider.enabled?'Enabled':'Disabled'):'Not configured',date(r.provider?.updated||0)]" v-slot="{row}"><button @click="edit(row)">{{row.provider?'Manage':'Set up'}}</button></Grid>
<p class="hint">SMTP is set in <code>.env</code> on the server. Choose the provider per app in <RouterLink :to="link('email')">Email</RouterLink>.</p>
<Dialog confirm="Save provider" v-if="f.service" :title="labels[f.service]" password :submit="password=>change('connector',{...f,password})" @close="f.service='';f.secret='';f.access=''">
<label class="check"><input type="checkbox" v-model="f.enabled">Enabled</label>
<template v-if="f.service==='r2'">
<label>Account ID<input required dir="ltr" v-model.trim="f.account"></label><label>Bucket<input required dir="ltr" v-model.trim="f.bucket"></label>
<label>Access Key ID<input dir="ltr" type="password" autocomplete="new-password" :required="!!f.secret" v-model.trim="f.access"></label></template>
<label v-if="f.service==='resend'">From<input required type="email" v-model.trim="f.from"></label>
<template v-if="f.service==='resend-webhook'"><p>Webhook URL</p><CopyValue label="Copy webhook URL" :value="api+'projects/'+ctx.project+'/envs/'+ctx.env+'/webhooks/resend'" /></template>
<label>{{f.service==='r2'?'Secret Access Key':f.service==='resend-webhook'?'Signing Secret':'API Key'}}<input type="password" dir="ltr" v-model.trim="f.secret" autocomplete="new-password" :required="!!f.access||!data.providers.some(r=>r.service===f.service)"></label>
</Dialog>
</template>
