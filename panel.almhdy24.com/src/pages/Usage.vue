<script setup lang="ts">
import {computed,ref,onMounted} from 'vue'
import {busy,ctx,date,formatBytes,qtyBytes,request,run,inform,tzLabel} from '../api'
import Button from '../components/ui/Button.vue'
import InlineBanner from '../components/ui/InlineBanner.vue'
import {type Budget,type Category,type Snapshot,categories,mib,percent,readDisk} from '../disk'
import Meter from '../components/Meter.vue'
import Dialog from '../components/Dialog.vue'
import Grid from '../components/Grid.vue'
import StorageBudgetCard from '../components/StorageBudgetCard.vue'
const snapshot=ref<Snapshot>(),editing=ref(false)
const form=ref<Budget>({budget_mb:null,external_mb:0,warn_pct:80,crit_pct:95,version:0})
const settings=computed(()=>snapshot.value!.settings)
const used=computed(()=>percent(snapshot.value!.total_bytes,(settings.value.budget_mb||0)*mib))
const fields:Category[]=['database','files','mail','analytics','backups','logs']
const apps=computed(()=>snapshot.value!.projects.flatMap(project=>project.apps.map(app=>{
 const remote=snapshot.value!.remote.find(r=>r.project===project.project&&r.env===project.env&&r.app===app.slug)
 const cloud=remote?.bytes||0
 return {...app,scope:[project.project,project.env,app.slug].join('/'),cloud,
  over:app.by_category.files>=app.local_mb*mib&&app.by_category.files>0||cloud>=app.storage_mb*mib&&cloud>0}
})).sort((a,b)=>b.bytes-a.bytes))
const splitLabel=computed(()=>{const v=snapshot.value;return v?'Space by category: '+v.categories.map(c=>categories[c.key]+' '+percent(c.bytes,v.local_bytes).toFixed(1)+'%').join(', '):''})
const history=computed(()=>snapshot.value!.history.filter(r=>r.day>=new Date(Date.now()-29*86400000).toISOString().slice(0,10)))
const trend=computed(()=>{
 const values=history.value.map(r=>r.bytes)
 const low=Math.min(...values),high=Math.max(...values)
 const points=values.map((n,i)=>[6+i*288/Math.max(values.length-1,1),84-74*(n-low)/Math.max(high-low,1)].join(',')).join(' ')
 return {points,low,high,last:values[values.length-1]}
})
async function reload(force:boolean){
 await run(async()=>{
  const previous=snapshot.value?.measured_at
  snapshot.value=await readDisk(force)
  if(force&&snapshot.value.measured_at===previous)inform('The last measurement is under a minute old.')
 })
}
function edit(){form.value={...settings.value};editing.value=true}
async function save(){
 await run(async()=>{
  await request('disk-settings',{project:ctx.project,env:ctx.env,...form.value})
  snapshot.value=await readDisk()
  inform('Quota saved.')
 })
}
onMounted(()=>reload(false))
</script>
<template>
<div class="tools"><small v-if="snapshot">Last measured {{date(snapshot.measured_at)}} ({{tzLabel}}) · took {{(snapshot.duration_ms/1000).toFixed(2)}} s</small>
 <Button :loading="busy" loading-label="Measuring…" @click="reload(true)">Measure now</Button></div>
<template v-if="snapshot">
 <InlineBanner v-if="snapshot.partial" tone="warn">{{snapshot.timeout?'Incomplete measurement: timed out.':'Incomplete measurement: some data could not be read.'}} {{snapshot.errors.map(k=>categories[k]).join(', ')}}</InlineBanner>
 <section class="ui-card usage-hero" aria-labelledby="usage-title">
  <h2 id="usage-title" class="ui-card-title">Disk used · all projects</h2>
  <p v-if="settings.budget_mb" class="usage-sentence">Used <span class="num">{{formatBytes(snapshot.total_bytes)}}</span> of <span class="num">{{formatBytes(settings.budget_mb*mib)}}</span> quota
   (<span>{{used.toFixed(1)}}%</span>)</p>
  <p v-else class="usage-sentence">Used <span class="num">{{formatBytes(snapshot.total_bytes)}}</span>. No quota set yet.</p>
  <Meter v-if="settings.budget_mb" label="Share of quota used" :percent="used" :warn="settings.warn_pct" :crit="settings.crit_pct"/>
  <InlineBanner v-else tone="info">Enter your hosting size from Plesk as the quota to turn on warnings.<template #action><button type="button" class="block-btn" @click="edit">Set quota</button></template></InlineBanner>
  <p class="hint">Platform (measured): {{formatBytes(snapshot.local_bytes)}} · External usage you entered: {{formatBytes(settings.external_mb*mib)}}</p>
  <button v-if="settings.budget_mb" type="button" @click="edit">Edit quota</button>
 </section>
 <section class="ui-card" aria-labelledby="split-title">
  <h2 id="split-title" class="ui-card-title">Space by category</h2>
  <div class="breakdown" role="img" :aria-label="splitLabel"><span v-for="c in snapshot.categories" :key="c.key" :class="c.key" :style="{flexGrow:c.bytes}"></span></div>
  <ul class="legend-rows"><li v-for="c in snapshot.categories" :key="c.key"><i :class="c.key" aria-hidden="true"></i><span>{{categories[c.key]}}</span>
   <span class="num" :title="c.estimate?'Estimate':'Measured'">{{c.estimate?'~':''}}{{formatBytes(c.bytes)}}</span><b>{{percent(c.bytes,snapshot.local_bytes).toFixed(1)}}%</b></li></ul>
  <small>~ means an estimate. The split of SQLite content never exceeds the file size.</small>
 </section>
 <StorageBudgetCard/>
 <h2>By app</h2>
 <p class="hint">Quota applies to files only. Shared user data appears under "Unattributed".</p>
 <Grid :rows="apps" :headers="['Project / Environment / App',...fields.map(k=>categories[k]),'Total','Quota (Local / R2)']"
  :cells="a=>[a.scope,...fields.map(k=>(a.estimate.includes(k)?'~':'')+formatBytes(a.by_category[k])),formatBytes(a.bytes),(a.over?'At limit · ':'')+'Local '+qtyBytes(a.by_category.files,a.local_mb*mib,'blocked')+' · R2 '+qtyBytes(a.cloud,a.storage_mb*mib,'blocked')]"/>
 <p v-for="a in apps.filter(a=>a.over)" :key="a.scope" class="warning"><bdi>{{a.scope}}</bdi> reached its file limit.</p>
 <h2>By environment</h2>
 <Grid :rows="snapshot.projects" :headers="['Project','Environment','Attributed','Unattributed']" :cells="r=>[r.project,r.env,formatBytes(r.bytes),formatBytes(r.unattributed_bytes)]"/>
 <div class="panes">
  <section class="ui-card"><h2 class="ui-card-title">Last 30 days</h2>
   <template v-if="history.length"><svg v-if="history.length>1" aria-hidden="true" viewBox="0 0 300 94"><polyline fill="none" stroke="currentColor" stroke-width="2" :points="trend.points"/></svg>
   <p>Low {{formatBytes(trend.low)}} · High {{formatBytes(trend.high)}} · Latest {{formatBytes(trend.last)}}</p>
   <small>Total at the last complete measurement of each day. Days without a measurement are skipped.</small></template><p v-else>No complete measurement yet.</p>
  </section>
  <section class="ui-card"><h2 class="ui-card-title">Cloudflare R2 (off disk)</h2>
   <Grid :rows="snapshot.remote" :headers="['Scope','Files','Recorded size']" :cells="r=>[[r.project,r.env,r.app].join('/'),r.files,formatBytes(r.bytes)]"/>
  </section>
 </div>
 <small v-if="snapshot.partition.free_bytes!==null">Shared server disk, for reference only · Free {{formatBytes(snapshot.partition.free_bytes)}}</small>
 <Dialog v-if="editing" title="Hosting quota" confirm="Save quota" :submit="save" @close="editing=false">
  <label>Quota from Plesk (MiB)<input v-model.number="form.budget_mb" type="number" required min="1" max="1048576"></label>
  <label>External usage: mailboxes and other sites (MiB)<input v-model.number="form.external_mb" type="number" required min="0" max="1048576"></label>
  <div class="split"><label>Warning %<input v-model.number="form.warn_pct" type="number" required min="50" max="99"></label>
  <label>Critical %<input v-model.number="form.crit_pct" type="number" required :min="form.warn_pct+1" max="100"></label></div>
 </Dialog>
</template>
</template>
