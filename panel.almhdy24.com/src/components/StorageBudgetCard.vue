<script setup lang="ts">
import {computed,onMounted,ref} from 'vue'
import {ctx,request,run,inform,busy,date,tzLabel,formatBytes} from '../api'
import Meter from './Meter.vue'
import Dialog from './Dialog.vue'
import InlineBanner from './ui/InlineBanner.vue'
import {warningText,whyMax,localHint,type StorageBudget} from '../storageBudget'
// Owner-level storage budget: what the app files may use of the hosting disk, and why. The server computes and enforces every number.
const b=ref<StorageBudget>(),loadError=ref(''),editing=ref(false)
const form=ref({enabled:false,quota:'' as number|'',reserve:'' as number|'',share:67,margin:100})
const scope=()=>({project:ctx.project,env:ctx.env})
async function load(){
 try{b.value=await request<StorageBudget>('storage-budget',scope());loadError.value=''}
 catch(e){loadError.value=e instanceof Error?e.message:'Could not load the storage budget.'}
}
onMounted(load)
const f=computed(()=>b.value?.figures)
const pool=computed(()=>f.value?.pool_mb??0)
const used=computed(()=>pool.value?Math.min(100,(f.value?.granted_mb??0)*100/pool.value):0)
function edit(){
 const s=b.value!.settings
 form.value={enabled:s.enabled,quota:s.quota_mb??'',reserve:s.reserve_mb??'',share:s.share_pct,margin:s.margin_mb}
 editing.value=true
}
const num=(v:number|'')=>v===''||v===null||v===undefined?null:Number(v)
const problem=computed(()=>{
 const v=form.value
 if(num(v.quota)!==null&&(!Number.isInteger(num(v.quota))||num(v.quota)!<1||num(v.quota)!>1048576))return 'The quota must be a whole number of MiB from 1 to 1,048,576.'
 if(num(v.reserve)!==null&&(!Number.isInteger(num(v.reserve))||num(v.reserve)!<0))return 'The reserve must be 0 or more MiB, or empty for automatic.'
 if(num(v.quota)!==null&&num(v.reserve)!==null&&num(v.reserve)!>=num(v.quota)!)return 'The reserve must be smaller than the quota.'
 if(!Number.isInteger(v.share)||v.share<10||v.share>90)return 'The share must be between 10 and 90 percent.'
 if(!Number.isInteger(v.margin)||v.margin<0||v.margin>10240)return 'The safety margin must be 0 to 10,240 MiB.'
 if(v.enabled&&num(v.quota)===null&&!b.value?.disk_quota_mb)return 'Enter a hosting quota, or set one in Hosting and disk first.'
 return ''
})
async function save(){
 const v=form.value
 await run(async()=>{
  b.value=await request<StorageBudget>('storage-budget-settings',{...scope(),version:b.value!.settings.version,enabled:v.enabled,quota_mb:num(v.quota),reserve_mb:num(v.reserve),share_pct:v.share,margin_mb:v.margin})
  inform('Storage budget saved.')
 })
}
</script>
<template>
<section class="ui-card" aria-labelledby="sb-title" data-test="storage-budget">
 <h2 id="sb-title" class="ui-card-title">Storage budget for app files</h2>
 <p v-if="loadError" class="error-text" role="alert">{{loadError}}</p>
 <template v-if="b&&f">
  <p class="hint">{{localHint}}</p>
  <p v-if="f.reason==='legacy'" class="usage-sentence">The budget is <b>off</b>. Every app is limited to 20 MiB of Local files and every environment to 20 MiB, as before.</p>
  <template v-else>
   <p class="usage-sentence">The budget is <b>on</b>. {{whyMax(b,f.app_max_mb,0)}}</p>
   <template v-if="f.reason==='budget'">
    <Meter label="Share of the file budget already granted to apps" :percent="used" :warn="90" :crit="100"/>
    <dl class="facts"><dt>Hosting quota</dt><dd>{{f.quota_mb?.toLocaleString('en-US')}} MiB</dd><dt>Reserved (database, backups, logs, code, other)</dt><dd>{{f.reserve_mb?.toLocaleString('en-US')}} MiB <small v-if="f.reserve_auto_mb!==null">(automatic {{f.reserve_auto_mb}}, yours {{f.reserve_manual_mb??'none'}}; the larger counts)</small></dd>
    <dt>App files share</dt><dd>{{f.share_pct}}%, so {{pool.toLocaleString('en-US')}} MiB</dd><dt>Granted to apps</dt><dd>{{f.granted_mb.toLocaleString('en-US')}} MiB</dd><dt>Still free to grant</dt><dd>{{Math.max(0,pool-f.granted_mb).toLocaleString('en-US')}} MiB</dd></dl>
   </template>
  </template>
  <dl class="facts"><dt>Real free space on the server disk</dt><dd><template v-if="b.free_mb!==null">{{b.free_mb.toLocaleString('en-US')}} MiB</template><template v-else>unknown</template> <small>(the whole partition, not your hosting quota)</small></dd>
   <dt>Safety margin</dt><dd>Uploads are refused when free space would fall under {{b.settings.margin_mb}} MiB.</dd>
   <dt>Last disk measurement</dt><dd><template v-if="b.measured_at">{{date(b.measured_at)}} ({{tzLabel}})</template><template v-else>never</template></dd></dl>
  <p v-for="w in b.warnings.filter(x=>x in warningText)" :key="w" class="warning" role="status">{{warningText[w]}}</p>
  <p v-if="f.backups_worst_mb!==null" class="hint">Backups are full copies of the data store and up to {{b.slots}} are kept ({{f.backups_worst_mb}} MiB if the data stays as big as now).</p>
  <div class="actions"><button type="button" class="primary" :disabled="busy" @click="edit">Edit storage budget</button></div>
 </template>
 <Dialog v-if="editing" title="Storage budget" confirm="Save budget" :submit="save" @close="editing=false">
  <InlineBanner tone="info">Your numbers are checked again on the server. Limits already given to apps are never lowered by this.</InlineBanner>
  <label class="check"><input type="checkbox" v-model="form.enabled">Use the storage budget (raises the 20 MiB ceiling)</label>
  <label>Hosting quota (MiB)<input v-model.number="form.quota" type="number" min="1" max="1048576" placeholder="Use the quota from Hosting and disk"><small>Shared hosting does not tell the server the real quota, so type it. 2 GiB = 2048.</small></label>
  <label>Reserved space (MiB)<input v-model.number="form.reserve" type="number" min="0" placeholder="Automatic"><small>For the database, backups, logs and code. Leave empty for automatic; if both exist the larger is used.</small></label>
  <label>Share of the rest for app files (%)<input v-model.number="form.share" type="number" min="10" max="90" required><small>67 is about two thirds.</small></label>
  <label>Safety margin (MiB)<input v-model.number="form.margin" type="number" min="0" max="10240" required><small>Uploads are refused when the server disk has less free space than this.</small></label>
  <p v-if="problem" class="danger" role="alert">{{problem}}</p>
 </Dialog>
</section>
</template>
