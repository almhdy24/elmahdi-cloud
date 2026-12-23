<script setup lang="ts">
import {computed,ref,onMounted} from 'vue'
import {data,p,ctx,link,creating,service,usd,formatBytes,formatQty,qtyBytes,pctOf,titles,request,clock,lastRefresh,tzLabel,formatEnv,normalizeView,type License,type BackupStore} from '../api'
import {cachedDisk,mib,percent,type Snapshot} from '../disk'
import InlineBanner from '../components/ui/InlineBanner.vue'
import Badge from '../components/ui/Badge.vue'
import Icon from '../components/ui/Icon.vue'
import Meter from '../components/Meter.vue'
import AuditList from '../components/AuditList.vue'
const disk=ref<Partial<Snapshot>>(),health=ref<string[]>([]),host=ref<{php?:{version:string;memory_limit:string;max_execution_time:number};integrity?:string;argon2id?:boolean}>()
// Optional extras for the attention list. Each is a separate cheap read and a failure only hides its own row.
const inbox=ref({unread:0,fresh:0,failedPush:0,expiring:0,licenses:null as number|null})
const week=7*86400,soon=14*86400
async function loadInbox(){
 const scope={project:ctx.project,env:ctx.env},on=(s:string)=>data.value.apps.some(a=>a.enabled&&a.scopes.includes(s))
 await Promise.all([
  on('feedback.write')?request<{counts?:{unread?:number;new?:number}}>('feedback-list',{...scope,limit:1}).then(r=>{inbox.value.unread=Number(r.counts?.unread)||0;inbox.value.fresh=Number(r.counts?.new)||0}).catch(()=>{}):0,
  on('push.register')?request<{messages?:{state:string;created:number}[]}>('push-list',{...scope,limit:10}).then(r=>{
   inbox.value.failedPush=(r.messages||[]).filter(m=>m.state==='failed'&&Date.now()/1000-m.created<week).length}).catch(()=>{}):0,
  service('licenses')?request('view',{...scope,section:'licenses'}).then(raw=>{
   const list=normalizeView(raw as never).licenses as License[],now=Date.now()/1000
   inbox.value.licenses=list.length
   inbox.value.expiring=list.filter(l=>l.status==='active'&&l.expires&&l.expires-now<soon).length}).catch(()=>{}):0
 ])
}
onMounted(async()=>{
 void loadInbox()
 try{disk.value=await cachedDisk()}catch{/* Optional cached warning. */}
 try{const r=await request<{problems:string[]}&NonNullable<typeof host.value>>('health');health.value=r.problems;host.value=r}catch{/* Optional host check. */}
})
const healthText:Record<string,string>={display_errors_on:'display_errors is on at the server. Turn it off in PHP Settings in Plesk.',integrity_failed:'The console database check failed. Check the database in Plesk and restore it from a backup if needed.',root_not_writable:'The data folder is not writable. Check its permissions.',disk_low:'Free disk space is below 50 MiB.'}
const providerNames:Record<string,string>={r2:'Cloudflare R2',resend:'Resend','resend-webhook':'Resend Webhook',openai:'OpenAI',gemini:'Gemini',fcm:'Firebase Cloud Messaging'}
const providerRows=computed(()=>data.value.providers.map(r=>({name:providerNames[r.service]||r.service,on:!!r.enabled})))
const firstRun=computed(()=>!data.value.apps.length)
const singleEnv=computed(()=>data.value.projects.filter(x=>x.project===ctx.project).length===1)
const ratio=(n:number,d:number)=>d?n*100/d:0
const quota=computed(()=>p.value.quota*1048576)
const local=computed(()=>ratio(data.value.used,quota.value))
const pending=computed(()=>p.value.draft!==data.value.published)
/** Today's use of each live app against its own daily allowance (limits are never added up across apps), plus its refusals. */
const appLoad=computed(()=>data.value.apps.filter(a=>a.enabled).map(a=>{
 const rows=data.value.usage.filter(r=>r.app===a.slug)
 const count=(m:string)=>rows.reduce((n,r)=>n+(r.metric===m?Number(r.count)||0:0),0)
 const refusedBy:Record<string,number>={}
 for(const r of rows)if(String(r.metric).startsWith('refused.'))refusedBy[String(r.metric).slice(8)]=(refusedBy[String(r.metric).slice(8)]||0)+(Number(r.count)||0)
 const used=count('requests')
 return {slug:a.slug,name:a.name||a.slug,daily:a.daily,used,percent:a.daily?used*100/a.daily:0,refusedBy,refused:Object.values(refusedBy).reduce((n,v)=>n+v,0)}
}))
/** Daily counters reset at 00:00 UTC; shown in Khartoum time. */
const resetAt=computed(()=>clock((Math.floor(Date.now()/86400000)+1)*86400000))
const refusalText=(by:Record<string,number>)=>Object.entries(by).map(([c,n])=>(c==='daily_limit'?'daily limit':c==='too_many'?'too many from one address':c.replace(/_/g,' '))+' '+n).join(', ')
const cards=computed(()=>{
 const sum=(metric:string,key:'count'|'failures'|'cost'='count')=>data.value.usage.reduce((n,r)=>n+(r.metric===metric?r[key]:0),0)
 const busiest=[...appLoad.value].sort((a,b)=>b.percent-a.percent)[0]
 const errors=sum('ai','failures')+sum('mail','failures')
 const cost=sum('ai','cost'),budget=data.value.apps.reduce((n,a)=>n+a.ai_budget,0)
 return [
  {name:'Busiest app today',app:busiest?.name,value:busiest?formatQty(busiest.used,busiest.daily)+' requests':'No apps',percent:busiest?pctOf(busiest.used,busiest.daily):null},
  {name:'AI and email errors',value:String(errors),percent:null as number|null},
  {name:'Local storage',value:qtyBytes(data.value.used,quota.value),percent:pctOf(data.value.used,quota.value)},
  {name:'AI cost (estimate)',value:formatQty(usd(cost),budget?usd(budget):0,'',data.value.apps.length?'blocked':'open'),percent:pctOf(cost,budget)}
 ]
})
/** Stores whose backup is missing or older than 7 days. The shared store always counts; a private app store only when it holds data. */
const uncovered=computed(()=>{
 const stores:BackupStore[]=data.value.backup_stores.length?data.value.backup_stores:[{app:null,name:'',has_data:true,backup:data.value.backup??null}]
 const due=stores.filter(s=>!s.app||s.has_data)
 return {missing:due.filter(s=>!s.backup),old:due.filter(s=>s.backup&&Date.now()/1000-s.backup.created>604800)}
})
const attention=computed(()=>{
 // `who` (an app or store name, possibly Arabic) is rendered in its own <bdi> before the title.
 const rows:{level:string;title:string;note:string;section:string;label:string;who?:string}[]=[]
 const add=(level:string,title:string,note:string,section:string,label:string,who?:string)=>rows.push({level,title,note,section,label,who})
 if(!p.value.enabled)add('Critical','Environment is paused','Apps cannot reach any service.','settings','Environment settings')
 const {missing,old}=uncovered.value
 const names=(l:BackupStore[])=>l.map(s=>s.app?s.name:'the shared store').join(', ')
 if(missing.length)add('Warning',': no backup','Create a backup before changing data. It covers every store.','activity','Create backup',names(missing))
 if(old.length)add('Warning',': backup is more than 7 days old','Create a backup before changing data. It covers every store.','activity','Create backup',names(old))
 for(const a of appLoad.value){
  if(a.percent>=80)add(a.percent>=100?'Critical':'Warning',' is at '+formatQty(a.used,a.daily)+' requests today',
   (a.percent>=100?'Most calls from this app are refused (licenses, config and flags keep their own allowance)':'Calls will be refused at the limit')+' until '+resetAt.value+' ('+tzLabel+'). Raise its daily limit in Apps if this is normal use.','apps','Open Apps',a.name)
  if(a.refused)add('Warning',' refused '+a.refused+' request'+(a.refused===1?'':'s')+' today',refusalText(a.refusedBy)+'.','analytics','Open Analytics',a.name)
 }
 if(local.value>=80)add(local.value>=95?'Critical':'Warning','Local storage is at '+Math.round(local.value)+'%','Review files before you hit the limit.','storage','Open Storage')
 if(p.value.registration&&service('auth'))add('Info','Registration is open','Anyone can create a user account.','settings','Environment settings')
 if(pending.value)add('Info','Unpublished draft','Apps do not see these changes yet.','config','Review')
 if(inbox.value.unread)add('Info',inbox.value.unread+' unread feedback ticket'+(inbox.value.unread===1?'':'s'),'People are waiting for an answer or a status.','feedback','Open Feedback')
 if(inbox.value.failedPush)add('Warning',inbox.value.failedPush+' push message'+(inbox.value.failedPush===1?'':'s')+' failed in the last 7 days','Open Notifications, Push to see why and continue or resend.','notifications','Open Notifications')
 if(inbox.value.expiring)add('Warning',inbox.value.expiring+' license'+(inbox.value.expiring===1?'':'s')+' expire within 14 days','Extend them before users lose access.','licenses','Open Licenses')
 const settings=disk.value?.settings
 if(settings?.budget_mb&&disk.value?.total_bytes!==undefined){
  const value=percent(disk.value.total_bytes,settings.budget_mb*mib)
  if(value>=settings.warn_pct)add(value>=settings.crit_pct?'Critical':'Warning','Total disk use is at '+Math.round(value)+'%','Based on the last measurement plus the external usage you entered.','usage','Open Hosting and disk')
 }
 for(const code of health.value)add(code==='display_errors_on'?'Warning':'Critical',healthText[code]||(code.startsWith('extension_missing:')?'Missing PHP extension: '+code.split(':')[1]:code),'Server health check result.','activity','Open Activity')
 return rows
})
const services=computed(()=>[
 ['config','Revision '+(p.value.revision??0)],['database',data.value.collection_count+(data.value.collection_count===1?' collection':' collections')],
 ['storage',Math.round(local.value)+'% Local'],['auth',p.value.registration?'Registration open':'Registration closed'],
 ['licenses',service('require_storage')||service('require_database')?'License required':'Optional']
])
const sevIcon:Record<string,string>={Critical:'danger',Warning:'alert',Info:'info'}
const sevTone=(l:string)=>l==='Critical'?'critical':l==='Warning'?'warn':'info'
const worst=computed(()=>attention.value.some(r=>r.level==='Critical')?'critical':attention.value.some(r=>r.level==='Warning')?'warn':'ok')
const heroText=computed(()=>({ok:'All systems operational',warn:'Operational with warnings',critical:'Action required'}[worst.value]))
const today=computed(()=>{
 const sum=(m:string,k:'count'|'failures'='count')=>data.value.usage.reduce((n,r)=>n+(r.metric===m?r[k]:0),0)
 return {requests:sum('requests'),refused:appLoad.value.reduce((n,a)=>n+a.refused,0),errors:sum('ai','failures')+sum('mail','failures')}
})
const steps=computed(()=>[
 {done:p.value.services.length>0,title:'Turn on the services you need',note:'Turn on Licenses, plus Authentication for account licenses.',to:link('settings'),icon:'layers'},
 {done:data.value.apps.length>0,title:'Register an app',note:'It defines scopes and limits.',to:link('apps',{intent:'register'}),icon:'box'},
 ...(service('config')?[{done:data.value.published!=='[]'&&data.value.published!=='',title:'Publish Remote Config',note:'Apps read the last published revision only.',to:link('config'),icon:'code'}]:[]),
 {done:data.value.keys_active>0,title:'Create a public key',note:'Your app uses it to call the API.',to:link('keys',{intent:'issue'}),icon:'key'},
 ...(service('licenses')&&inbox.value.licenses!==null?[{done:(inbox.value.licenses??0)>0,title:'Issue a license',note:'You get a one-time code to give to the user.',to:link('licenses',{intent:'issue'}),icon:'key'}]:[]),
 {done:!uncovered.value.missing.length,title:'Create a backup',note:'Do it before real users arrive.',to:link('activity',{tab:'backups'}),icon:'archive'}
])
const remaining=computed(()=>steps.value.filter(s=>!s.done).length)
const nextStep=computed(()=>steps.value.find(s=>!s.done))
</script>
<template>
<section class="status-strip" :data-state="worst" aria-label="Environment status">
 <span class="dot" aria-hidden="true"></span><b class="state-word">{{heroText}}</b>
 <span class="strip-time">Last refreshed {{clock(lastRefresh)}} ({{tzLabel}})</span>
 <dl class="strip-stats"><div><dt>Requests</dt><dd>{{today.requests}}</dd></div><div><dt>Storage</dt><dd><span>{{formatBytes(data.used)}}</span></dd></div><div><dt>Refused</dt><dd>{{today.refused}}</dd></div><div><dt>AI and email errors</dt><dd>{{today.errors}}</dd></div></dl>
</section>
<section v-if="attention.length" class="ui-card" aria-labelledby="att-title">
 <h2 id="att-title" class="ui-card-title">Needs attention <span class="count-badge">{{attention.length}}</span></h2>
 <ul class="att-list"><li v-for="r in attention" :key="(r.who||'')+r.title" class="att" :data-tone="sevTone(r.level)">
  <span class="att-tile" aria-hidden="true"><Icon :name="sevIcon[r.level]" :size="22"/></span>
  <div class="att-body"><b class="att-sev">{{r.level}}</b><span class="att-title"><bdi v-if="r.who">{{r.who}}</bdi>{{r.title}}</span><small>{{r.note}}</small></div>
  <RouterLink class="block-btn" :to="link(r.section,r.section==='activity'?{tab:'backups'}:r.section==='notifications'?{tab:'push'}:{})">{{r.label}}</RouterLink>
 </li></ul>
</section>
<!-- C9: what needs attention comes before the suggestion to add an environment. -->
<InlineBanner v-if="singleEnv" tone="info"><p>This project has one environment (<code>{{ctx.env}}</code>). Add a {{ctx.env==='prod'?'Test':'Production'}} environment to keep data and keys separate.</p>
 <template #action><button type="button" class="block-btn" @click="creating='env'">Add environment</button></template></InlineBanner>
<details v-if="remaining&&remaining<=steps.length/2" class="ui-card steps-collapsed"><summary>Get started: {{steps.length-remaining}} of {{steps.length}} done</summary><ol class="stepper"><li v-for="s in steps.filter(x=>!x.done)" :key="s.title" :data-next="s===nextStep||undefined"><RouterLink :to="s.to"><span class="step-text"><span>{{s.title}}</span><small>{{s.note}}</small></span><Icon class="flip" name="forward" :size="20"/></RouterLink></li></ol></details>
<section v-else-if="remaining" class="ui-card" aria-labelledby="steps-title">
 <h2 id="steps-title" class="ui-card-title">Get started: {{remaining}} {{remaining===1?'step':'steps'}} left</h2>
 <div class="progress" role="progressbar" :aria-valuenow="steps.length-remaining" aria-valuemin="0" :aria-valuemax="steps.length" aria-label="Setup progress"><i :style="{inlineSize:((steps.length-remaining)*100/steps.length)+'%'}"/></div>
 <small>{{steps.length-remaining}} of {{steps.length}} done</small>
 <ol class="stepper"><li v-for="s in steps" :key="s.title" :data-done="s.done||undefined" :data-next="s===nextStep||undefined">
  <RouterLink :to="s.to"><span class="step-mark" aria-hidden="true"><Icon :name="s.done?'check':s.icon" :size="20"/></span>
   <span class="step-text"><span>{{s.title}}</span><small>{{s.done?'Done':s.note}}</small></span><Icon class="flip" name="forward" :size="20"/></RouterLink></li></ol>
</section>
<h2 class="section-title">Today (UTC)</h2>
<div class="tiles">
 <section v-for="r in cards" :key="r.name" class="tile">
  <small>{{r.name}}<template v-if="r.app">: <bdi>{{r.app}}</bdi></template></small><strong>{{r.value}}</strong><Meter v-if="r.percent!==null" :label="r.name" :percent="r.percent"/>
 </section>
</div>
<section class="ui-card" aria-labelledby="health-title"><h2 id="health-title" class="ui-card-title">Health</h2>
 <ul class="rows"><li><span>Server</span><Badge v-if="!host" tone="neutral">Not checked</Badge><Badge v-else-if="!health.length" tone="ok">Healthy</Badge><Badge v-else tone="danger">{{health.length}} {{health.length===1?'issue':'issues'}}</Badge></li>
 <li v-if="host?.php"><span>PHP</span><span>{{host.php.version}} · {{host.php.memory_limit}} · {{host.php.max_execution_time}}s</span></li>
 <li v-if="host?.integrity"><span>Console database</span><Badge :tone="host.integrity==='ok'?'ok':'danger'">{{host.integrity==='ok'?'Passed':'Failed'}}</Badge></li>
 <li v-for="r in providerRows" :key="r.name"><span>{{r.name}}</span><Badge :tone="r.on?'ok':'neutral'">{{r.on?'Enabled':'Not enabled'}}</Badge></li></ul>
 <small>The check reads server settings only and does not contact providers. To test a provider, open <RouterLink :to="link('providers')">Providers</RouterLink>.</small></section>
<div class="panes">
 <section class="ui-card"><h2 class="ui-card-title">Recent activity</h2><AuditList :rows="data.audit.slice(0,8)"/><RouterLink :to="link('activity')">View all activity</RouterLink></section>
 <section class="ui-card" aria-labelledby="svc-title"><h2 id="svc-title" class="ui-card-title">Services</h2><ul class="res-list">
  <li v-for="[key,detail] in services" :key="key"><RouterLink :to="link(key)"><span class="status-dot" :data-on="service(key)||undefined" aria-hidden="true"></span>
   <span class="res-name">{{titles[key]}}<small>{{service(key)?'On':'Off'}} · {{detail}}</small></span><Icon class="flip" name="forward" :size="18"/></RouterLink></li>
 </ul></section>
</div>
<div class="linkbar">
 <RouterLink v-if="service('config')" :to="link('config',{intent:'publish'})">Publish Remote Config</RouterLink>
 <RouterLink v-if="data.apps.length" :to="link('keys',{intent:'issue'})">Create key</RouterLink>
 <RouterLink v-else :to="link('apps')">Register your first app</RouterLink>
 <RouterLink v-if="data.apps.some(a=>a.enabled&&a.scopes.includes('notices.read'))" :to="link('notifications',{intent:'notify'})">Publish message</RouterLink>
</div>
</template>
