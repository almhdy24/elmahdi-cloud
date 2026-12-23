<script setup lang="ts">
import {computed,onMounted,ref} from 'vue'
import {data,ctx,link,service,request,normalizeView,type License} from '../api'
import {cachedDisk,mib,percent,type Snapshot} from '../disk'
import Badge from './ui/Badge.vue'
const disk=ref<Partial<Snapshot>>(),health=ref<string[]>([]),host=ref<{php?:{version:string;memory_limit:string;max_execution_time:number};integrity?:string;argon2id?:boolean}>()
// Keep optional requests independent. Missing results must not look like zero incidents.
const inbox=ref<{unread?:number;failedPush?:number;expiring?:number}>({})
const week=7*86400,soon=14*86400
async function loadInbox(){
 const scope={project:ctx.project,env:ctx.env},on=(s:string)=>data.value.apps.some(a=>a.enabled&&a.scopes.includes(s))
 await Promise.all([
  on('feedback.write')?request<{counts?:{unread?:number;new?:number}}>('feedback-list',{...scope,limit:1}).then(r=>{inbox.value.unread=Number(r.counts?.unread)||0}).catch(()=>{}):0,
  on('push.register')?request<{messages?:{state:string;created:number}[]}>('push-list',{...scope,limit:10}).then(r=>{
   inbox.value.failedPush=(r.messages||[]).filter(m=>m.state==='failed'&&Date.now()/1000-m.created<week).length}).catch(()=>{}):0,
  service('licenses')?request('view',{...scope,section:'licenses'}).then(raw=>{
   const list=normalizeView(raw as never).licenses as License[],now=Date.now()/1000
   inbox.value.expiring=list.filter(l=>l.status==='active'&&l.expires&&l.expires>now&&l.expires-now<soon).length}).catch(()=>{}):0
 ])
}
onMounted(async()=>{
 void loadInbox()
 try{disk.value=await cachedDisk()}catch{/* Optional cached warning. */}
 try{const r=await request<{problems:string[]}&NonNullable<typeof host.value>>('health');health.value=r.problems;host.value=r}catch{/* Optional host check. */}
})
const healthText:Record<string,string>={display_errors_on:'display_errors is on at the server. Turn it off in PHP Settings in Plesk.',integrity_failed:'The console database check failed. Check the database in Plesk and restore it from a backup if needed.',root_not_writable:'The data folder is not writable. Check its permissions.',disk_low:'Free disk space is below 50 MiB.'}
const diskWarning=computed(()=>{
 const settings=disk.value?.settings
 if(!settings?.budget_mb||disk.value?.total_bytes===undefined)return
 const value=percent(disk.value.total_bytes,settings.budget_mb*mib)
 if(value>=settings.warn_pct)return {value:Math.round(value),critical:value>=settings.crit_pct}
})
</script>
<template>
<section class="surface">
 <h2>Server checks</h2>
 <p class="hint">These checks read server settings. Test connections in <RouterLink :to="link('providers')">Providers</RouterLink>.</p>
 <ul class="rows"><li><span>Server</span><Badge v-if="!host" tone="neutral">Not checked</Badge><Badge v-else-if="!health.length" tone="ok">Healthy</Badge><Badge v-else tone="danger">{{health.length}} {{health.length===1?'issue':'issues'}}</Badge></li>
 <li v-if="host?.php"><span>PHP</span><span>{{host.php.version}} · {{host.php.memory_limit}} · {{host.php.max_execution_time}}s</span></li>
 <li v-if="host?.integrity"><span>Console database</span><Badge :tone="host.integrity==='ok'?'ok':'danger'">{{host.integrity==='ok'?'Passed':'Failed'}}</Badge></li>
 </ul>
 <p v-for="code in health" :key="code" class="warning">{{healthText[code]||(code.startsWith('extension_missing:')?'Missing PHP extension: '+code.split(':')[1]:code)}}</p>
 <p v-if="diskWarning" class="warning"><Badge :tone="diskWarning.critical?'danger':'warn'">{{diskWarning.value}}% of disk budget</Badge> Last measurement including external usage. <RouterLink :to="link('usage')">Hosting and disk</RouterLink></p>
 <h2 v-if="service('licenses')||data.apps.some(a=>a.enabled&&(a.scopes.includes('feedback.write')||a.scopes.includes('push.register')))">Service checks</h2>
 <ul class="rows">
  <li v-if="data.apps.some(a=>a.enabled&&a.scopes.includes('feedback.write'))"><RouterLink :to="link('feedback')">Unread feedback</RouterLink>{{inbox.unread??'Not checked'}}</li>
  <li v-if="data.apps.some(a=>a.enabled&&a.scopes.includes('push.register'))"><RouterLink :to="link('notifications',{tab:'push'})">Failed pushes in 7 days (latest 10)</RouterLink>{{inbox.failedPush??'Not checked'}}</li>
  <li v-if="service('licenses')"><RouterLink :to="link('licenses')">Licenses expiring within 14 days</RouterLink>{{inbox.expiring??'Not checked'}}</li>
 </ul>
</section>
</template>
