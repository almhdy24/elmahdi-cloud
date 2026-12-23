<script setup lang="ts">
import {computed} from 'vue'
import {data,p,ctx,link,creating,service,usd,num,formatQty,qtyBytes,titles,clock,lastRefresh,tzLabel,type BackupStore} from '../api'
import InlineBanner from '../components/ui/InlineBanner.vue'
import Badge from '../components/ui/Badge.vue'
import Icon from '../components/ui/Icon.vue'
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
const refusalText=(by:Record<string,number>)=>Object.entries(by).map(([c,n])=>(c==='daily_limit'?'daily limit':c==='too_many'?'too many from one address':c.replace(/_/g,' '))+' '+num(n)).join(', ')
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
  if(a.refused)add('Warning',' refused '+num(a.refused)+' request'+(a.refused===1?'':'s')+' today',refusalText(a.refusedBy)+'.','analytics','Open Analytics',a.name)
 }
 if(local.value>=80)add(local.value>=95?'Critical':'Warning','Local storage is at '+Math.round(local.value)+'%','Review files before you hit the limit.','storage','Open Storage')
 return rows.sort((a,b)=>Number(b.level==='Critical')-Number(a.level==='Critical'))
})
const services=computed(()=>[
 ['config','Revision '+(p.value.revision??0)+(pending.value?' · Unpublished draft':'')],
 ['auth',p.value.registration?'Registration open':'Registration closed'],
 ['database',num(data.value.collection_count)+(data.value.collection_count===1?' collection':' collections')],
 ['storage',qtyBytes(data.value.used,quota.value)+' local'],
 ['licenses',service('require_storage')||service('require_database')?'License required':'Optional']
])
const busiest=computed(()=>[...appLoad.value].sort((a,b)=>b.percent-a.percent||b.used-a.used)[0])
const budget=computed(()=>data.value.apps.reduce((n,a)=>n+a.ai_budget,0))
const cost=computed(()=>data.value.usage.reduce((n,r)=>n+(r.metric==='ai'?r.cost:0),0))
const today=computed(()=>{
 const sum=(m:string,k:'count'|'failures'='count')=>data.value.usage.reduce((n,r)=>n+(r.metric===m?r[k]:0),0)
 return {requests:sum('requests'),refused:appLoad.value.reduce((n,a)=>n+a.refused,0),errors:sum('ai','failures')+sum('mail','failures')}
})
const steps=computed(()=>[
 {done:services.value.some(([key])=>service(key)),title:'Turn on the services you need',note:'Turn on Licenses, plus Authentication for account licenses.',to:link('settings')},
 {done:data.value.apps.length>0,title:'Register an app',note:'It defines scopes and limits.',to:link('apps',{intent:'register'})},
 ...(service('config')?[{done:p.value.revision>0,title:'Publish Remote Config',note:'Apps read the last published revision only.',to:link('config')}]:[]),
 {done:data.value.keys_active>0,title:'Create an API key',note:'Choose the right key type for your app.',to:link('keys',{intent:'issue'})},
 {done:!uncovered.value.missing.length,title:'Create a backup',note:'Do it before real users arrive.',to:link('activity',{tab:'backups'})}
])
const remaining=computed(()=>steps.value.filter(s=>!s.done).length)
const setupOpen=computed(()=>firstRun.value||!steps.value[0].done||!data.value.keys_active)
</script>
<template>
<section class="status-strip" aria-label="Environment status">
 <Badge :tone="p.enabled?'ok':'warn'">{{p.enabled?'Environment enabled':'Environment paused'}}</Badge>
 <span v-if="attention[0]?.level==='Critical'" class="danger">Action required</span>
 <span class="strip-time">Last refreshed {{clock(lastRefresh)}} ({{tzLabel}})</span>
 <RouterLink :to="link('activity',{tab:'diagnostics'})">Diagnostics</RouterLink>
</section>
<section v-if="attention.length" aria-labelledby="att-title">
 <h2 id="att-title">Needs attention ({{attention.length}})</h2>
 <ul class="att-list">
  <li v-for="(r,i) in attention" :key="i" class="att">
   <Badge :tone="r.level==='Critical'?'danger':'warn'">{{r.level}}</Badge>
   <div><strong><bdi v-if="r.who" dir="auto">{{r.who}}</bdi>{{r.title}}</strong><small>{{r.note}}</small></div>
   <RouterLink :to="link(r.section,r.section==='activity'?{tab:'backups'}:{})">{{r.label}}</RouterLink>
  </li>
 </ul>
</section>
<details class="setup-list" :open="setupOpen">
 <summary>Setup · {{steps.length-remaining}} of {{steps.length}} complete</summary>
 <ul class="rows"><li v-for="s in steps" :key="s.title">
  <RouterLink :to="s.to">{{s.title}}</RouterLink>
  <span v-if="s.done"><Icon name="check" :size="16"/> Done</span><small v-else>{{s.note}}</small>
 </li></ul>
</details>
<section aria-labelledby="svc-title">
 <h2 id="svc-title">Environment services</h2>
 <ul class="service-list">
  <li v-for="[key,detail] in services" :key="key">
   <RouterLink :to="link(key)">{{titles[key]}}</RouterLink>
   <Badge :tone="service(key)?'ok':'neutral'">{{service(key)?'Enabled':'Disabled'}}</Badge>
   <span>{{detail}}</span>
  </li>
 </ul>
 <div class="tools"><RouterLink :to="link('settings')">Configure services</RouterLink>
  <RouterLink :to="link('providers')">Providers ({{num(data.providers.filter(r=>r.enabled).length)}} enabled)</RouterLink>
 </div>
</section>
<section v-if="!firstRun" aria-labelledby="usage-title">
 <h2 id="usage-title">Usage today (UTC)</h2>
 <dl class="strip-stats">
  <div><dt>Requests</dt><dd>{{num(today.requests)}}</dd></div>
  <div><dt>Refused</dt><dd>{{num(today.refused)}}</dd></div>
  <div><dt>AI and email errors</dt><dd>{{num(today.errors)}}</dd></div>
  <div><dt>Estimated AI cost</dt><dd>{{formatQty(usd(cost),budget?usd(budget):0,'','blocked')}}</dd></div>
 </dl>
 <p v-if="busiest">Busiest app today: <bdi dir="auto">{{busiest.name}}</bdi> · {{formatQty(busiest.used,busiest.daily)}} requests</p>
 <div class="tools"><RouterLink :to="link('apps')">App usage</RouterLink><RouterLink :to="link('activity')">View activity</RouterLink></div>
</section>
<details class="setup-list">
 <summary>Quick actions</summary>
<div class="tools">
 <RouterLink v-if="service('licenses')" :to="link('licenses',{intent:'issue'})">Issue license</RouterLink>
 <RouterLink v-if="service('config')" :to="link('config',{intent:'publish'})">Publish Remote Config</RouterLink>
 <RouterLink v-if="data.apps.length" :to="link('keys',{intent:'issue'})">Create key</RouterLink>
 <RouterLink v-else :to="link('apps')">Register your first app</RouterLink>
 <RouterLink v-if="data.apps.some(a=>a.enabled&&a.scopes.includes('notices.read'))" :to="link('notifications',{intent:'notify'})">Publish message</RouterLink>
</div>
</details>
<InlineBanner v-if="singleEnv" tone="info"><p>This project has one environment (<code>{{ctx.env}}</code>). Add a {{ctx.env==='prod'?'Test':'Production'}} environment to keep data and keys separate.</p>
 <template #action><button type="button" class="block-btn" @click="creating='env'">Add environment</button></template></InlineBanner>
</template>
