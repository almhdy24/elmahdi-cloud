<script setup lang="ts">
import Diagnostics from '../components/Diagnostics.vue'
import PageAction from "../components/PageAction.vue"
import {computed,ref} from 'vue'
import {useRoute} from 'vue-router'
import {p,data,date,formatBytes,change,link,typedFor,isProd,run,downloadBackup,inform,request,ctx,busy,type BackupCounts,type View} from '../api'
import OwnerSessions from '../components/OwnerSessions.vue'
import CopyValue from '../components/CopyValue.vue'
import AuditList from '../components/AuditList.vue'
import Dialog from '../components/Dialog.vue'
const route=useRoute(),op=ref(''),digest=ref(''),store=ref<string|null>(null)
// Audit log: filter by text (action or item) and page back by id. Starts from the rows the page view already has.
const auditQ=ref(''),auditRows=ref<{id?:number;action:string;created:number}[]|null>(null),auditMore=ref<boolean|null>(null)
const shownRows=computed(()=>auditRows.value??data.value.logs),shownMore=computed(()=>auditMore.value??!!data.value.logs_more)
async function loadAudit(older=false){
 const last=shownRows.value[shownRows.value.length-1]
 await run(async()=>{
  const r=await request<View>('view',{section:'recovery',project:ctx.project,env:ctx.env,audit_q:auditQ.value,...(older&&last?.id?{audit_before:last.id}:{})})
  auditRows.value=older?[...shownRows.value,...r.logs]:r.logs;auditMore.value=!!r.logs_more
 })
}
const restoring=computed(()=>op.value==='restore'),downloading=computed(()=>op.value==='download')
const chosenSet=computed(()=>data.value.backup_sets.find(s=>s.app===store.value))
const chosen=computed(()=>chosenSet.value?.backups.find(b=>b.digest===digest.value))
const chosenName=computed(()=>chosenSet.value?.app?'the app '+chosenSet.value.name:'the shared store')
const plural=(n:number,one:string)=>n+' '+one+(n===1?'':'s')
const counts=(c:BackupCounts)=>plural(c.users,'user')+' · '+plural(c.documents,'document')+' · '+plural(c.files,'file')
const empty=(c:BackupCounts)=>!c.users&&!c.documents&&!c.files
function pick(app:string|null,d:string,action:string){store.value=app;digest.value=d;op.value=action}
async function submit(password:string){
 if(downloading.value){await run(()=>downloadBackup(digest.value,password,store.value));inform('Backup downloaded and verified (SHA-256).');digest.value='';return}
 // Create backup always covers every store; restore replaces only the store the backup belongs to.
 await change(op.value,restoring.value?{digest:digest.value,password,target:store.value||''}:{target:''})
 digest.value=''
}
</script>
<template>
<nav class="tabs" aria-label="Activity sections">
 <RouterLink :aria-current="!route.query.tab?'page':undefined" :to="link('activity')">Audit log</RouterLink>
 <RouterLink :aria-current="route.query.tab==='sessions'?'page':undefined" :to="link('activity',{tab:'sessions'})">Sessions</RouterLink>
 <RouterLink :aria-current="route.query.tab==='backups'?'page':undefined" :to="link('activity',{tab:'backups'})">Backups</RouterLink>
 <RouterLink :aria-current="route.query.tab==='diagnostics'?'page':undefined" :to="link('activity',{tab:'diagnostics'})">Diagnostics</RouterLink>
</nav>
<OwnerSessions v-if="route.query.tab==='sessions'"/>
<Diagnostics v-else-if="route.query.tab==='diagnostics'"/>
<section v-else-if="route.query.tab==='backups'" class="surface">
<p class="hint">Create backup copies every data store of this environment: the shared store and each app that keeps its data private. Each copy holds that store's accounts, documents, Local files and app backups. Environment settings, licenses, keys and R2 files are not included.</p>
<div v-for="set in data.backup_sets" :key="set.app||'shared'" class="backup-set">
 <h3><bdi>{{set.app?set.name:'Shared store'}}</bdi><small v-if="set.app"> · app <bdi>{{set.app}}</bdi></small></h3>
 <p class="hint">Now: {{counts(set.live)}}</p>
 <ul v-if="set.backups.length" class="plain"><li v-for="(b,i) in set.backups" :key="b.digest">{{i?'Older backup':'Latest backup'}} · {{date(b.created)}} · <bdi>{{formatBytes(b.bytes)}}</bdi> · {{counts(b)}}<strong v-if="empty(b)&&!empty(set.live)" class="danger"> · Empty</strong>
  <CopyValue :value="b.digest" label="Copy digest"/>
  <button @click="pick(set.app,b.digest,'download')">Download</button>
  <button :disabled="!!p.enabled" :title="p.enabled?'Pause the environment in Environment settings first':undefined" @click="pick(set.app,b.digest,'restore')">Restore</button></li></ul>
 <p v-else :class="{danger:!empty(set.live)}">{{empty(set.live)?'No backup yet. This store is empty.':'No backup yet, and this store holds data.'}}</p>
</div>
<p v-if="!data.backup_sets.length">No backups yet. Create a backup to protect this environment.</p>
<PageAction><button @click="op='backup'" class="primary">Create backup</button></PageAction>
<small v-if="data.backup_sets.some(x=>x.backups.length) && p.enabled">Pause the environment in <RouterLink :to="link('settings')">Environment settings</RouterLink> before you restore.</small>

<Dialog v-if="op" :title="downloading?'Download backup?':restoring?'Restore backup?':'Create backup?'"
 :description="downloading?'The file holds the accounts, documents and Local files of '+chosenName+', including any personal data your users stored. Keep it somewhere private. Its SHA-256 is checked after the download.':restoring?(chosen?'Backup from '+date(chosen.created)+' ('+formatBytes(chosen.bytes)+', '+counts(chosen)+'). ':'')+'This replaces the data of '+chosenName+' only and ends its user sessions. Other stores are not touched. The current data is saved first as prerestore.backup (one slot, overwritten by the next restore).':'Backs up the shared store and every app with private data. The last 3 backups of each store are kept. A fourth deletes the oldest.'"
 :confirm="downloading?'Download backup':restoring?'Restore backup':'Create backup'" :password="restoring||downloading" :tone="restoring?'danger':'default'"
 :typed="restoring&&isProd?typedFor():undefined" :submit="submit" @close="op='';digest='';store=null">
 <label v-if="restoring">Backup SHA-256 digest<input dir="ltr" v-model.trim="digest" required pattern="[a-f0-9]{64}" autocapitalize="none" autocomplete="off" :aria-invalid="!!digest&&!/^[a-f0-9]{64}$/.test(digest)"><small :class="{danger:digest&&!/^[a-f0-9]{64}$/.test(digest)}" role="status">{{digest&&!/^[a-f0-9]{64}$/.test(digest)?'Exactly 64 lowercase hex characters ('+digest.length+' now).':'Copy it from the backup row.'}}</small></label>
</Dialog>
</section>
<section v-else class="surface"><h2>Recent activity</h2>
<form class="tools" @submit.prevent="loadAudit()"><input type="search" v-model.trim="auditQ" maxlength="40" placeholder="Filter by action, app, key or collection" aria-label="Filter activity"><button :disabled="busy">Filter</button></form>
<AuditList :rows="shownRows"/>
<div v-if="shownMore" class="tools"><button type="button" :disabled="busy" @click="loadAudit(true)">Older</button></div></section>
</template>
<style scoped>
.backup-set{margin-block:18px;padding-block-start:12px;border-block-start:1px solid var(--border)}
.backup-set h3{margin-block:0 4px;font-size:1rem}
</style>
