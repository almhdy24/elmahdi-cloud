<script setup lang="ts">
import {link} from '../api'
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import {ref,computed} from 'vue'
import {data,date,change,formatPurpose,formatMail,type MailConfig} from '../api'
const f=ref<MailConfig>(),filter=ref('')
const tabs=['verify','reset','message'] as const
const tab=ref<typeof tabs[number]>('verify')
function edit(app:string){
 const config=data.value.email_settings.find(r=>r.app===app)
 f.value=structuredClone(config||{app,provider:'resend',sender:'',retries:0,per_minute:6,templates:data.value.templates})
 tab.value='verify'
}
const rows=computed(()=>data.value.apps.map(a=>{
 const cfg=data.value.email_settings.find(r=>r.app===a.slug)
 const usage=data.value.mail_usage.filter(r=>r.app===a.slug)
 return {a,cfg,total:usage.reduce((n,r)=>n+(r.status==='limited'?0:r.total),0),delivered:usage.find(r=>r.status==='delivered')?.total||0}
}))
</script>
<template>
<div class="tools"><p>Auth and app emails, today (UTC)</p><RouterLink :to="link('providers')">Providers and webhook</RouterLink></div>
<Grid :rows="rows"  empty="No apps yet. Register an app to set up its email." :headers="['App','Provider','Sender','Used / limit','Delivered','Rate limit per minute']" :cells="r=>[r.a.name,r.cfg?.provider||'Resend',r.cfg?.sender||'Provider default',r.total+' / '+r.a.mail_daily,r.delivered,r.cfg?.per_minute??6]" inline v-slot="{row}">
<button @click="edit(row.a.slug)">Edit</button></Grid>
<small>Set the limit in <RouterLink :to="link('apps')">Apps</RouterLink>. Accepted means the provider took the request. Delivery is confirmed by the Resend webhook.</small>
<div class="tools"><h2>Delivery log</h2><select v-model="filter" aria-label="Filter by app"><option value="">All apps</option><option v-for="a in data.apps" :key="a.slug" :value="a.slug">{{a.name}}</option></select></div>
<p class="hint">Latest 100 messages · Suppressed addresses in this environment: {{data.suppressed}}</p>
<Grid :rows="data.deliveries.filter(d=>!filter||d.app===filter)"  empty="No emails sent yet." :headers="['Time','App','Type','Provider','Status','Attempts']" :cells="r=>[date(r.created),r.app,formatPurpose(r.purpose),r.provider,formatMail(r.status),r.attempts]"/>
<Dialog confirm="Save email settings" v-if="f" :title="'Email · '+f.app" password wide :submit="password=>change('email-settings',{...f,password})" @close="f=undefined">
<div class="split"><label>Provider<select v-model="f.provider" @change="f.retries=0"><option value="resend">Resend</option><option value="smtp">SMTP</option><option value="off">Off</option></select></label>
<label>Sender address<input type="email" placeholder="Provider default" v-model.trim="f.sender"></label>
<label>Rate limit per minute<input type="number" min="1" max="30" v-model.number="f.per_minute" required></label>
<label v-if="f.provider==='resend'">Retries<select v-model.number="f.retries"><option :value="0">No retry</option><option :value="1">Once on a temporary error</option></select></label></div>
<h2>Templates</h2><div class="tools"><button type="button" v-for="key in tabs" :key="key" :aria-pressed="key===tab" @click="tab=key">{{key}}</button></div>
<label>Subject<input dir="auto" required maxlength="180" v-model="f.templates[tab].subject"></label>
<label>Body<textarea rows="5" dir="auto" required maxlength="4000" v-model="f.templates[tab].text"/></label>
<code v-pre>{{project}} · {{app}}</code><br><code v-if="tab==='message'" v-text="'{{subject}} · {{text}}'"></code><code v-else v-text="'{{code}}'"></code>
</Dialog>
</template>
