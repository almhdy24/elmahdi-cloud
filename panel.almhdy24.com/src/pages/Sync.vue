<script setup lang="ts">
import {computed,onBeforeUnmount,onMounted,reactive,ref,watch} from 'vue'
import {data,ctx,date,link,change,busy,bytesText,relTime} from '../api'
import Dialog from '../components/Dialog.vue'
import Grid from '../components/Grid.vue'
import Badge from '../components/ui/Badge.vue'
import EmptyState from '../components/ui/EmptyState.vue'
import CodeSnippet from '../components/ui/CodeSnippet.vue'
import InlineBanner from '../components/ui/InlineBanner.vue'
import Skeleton from '../components/ui/Skeleton.vue'
import {syncContext,syncState as ss,loadSync,settingsProblem,snippet,type SyncGroup} from '../sync'
// Device sync relay for Waraqatak (contract v1.0.0-rc.2). The relay stores sealed batches it cannot read; this page shows counts,
// sizes and truncated group ids only, and holds the three switches the apps and the relay both obey.
const apps=computed(()=>data.value.apps.filter(a=>a.scopes.includes('sync.use')))
const app=ref(apps.value.find(a=>a.slug===ctx.target)?.slug||apps.value[0]?.slug||'')
const appName=computed(()=>data.value.apps.find(a=>a.slug===app.value)?.name||app.value)
const licensesOn=computed(()=>data.value.selected.services.includes('licenses'))
watch(app,a=>{editing.value='';target.value=null;void loadSync(a)},{flush:'sync'})
onBeforeUnmount(()=>syncContext.reset())
function reloadAfterSave(){
 const current=syncContext.capture()
 return ()=>{if(current())return loadSync(app.value)}
}
onMounted(()=>{if(app.value)void loadSync(app.value)})

const sw=computed(()=>ss.switches.effective)
const live=computed(()=>sw.value.sync_enabled&&sw.value.relay_enabled&&sw.value.min_protocol===1)
const overridden=computed(()=>Object.values(ss.switches.published).some(f=>f.rules>0))
const switchForm=reactive({sync_enabled:false,sync_relay_enabled:false,sync_min_protocol:1})
const editing=ref(''),target=ref<SyncGroup|null>(null)
const defaults=computed(()=>{
 const p=ss.switches.published
 return {sync_enabled:p.sync_enabled?.value===true,sync_relay_enabled:p.sync_relay_enabled?.value===true,
  sync_min_protocol:p.sync_min_protocol?Number(p.sync_min_protocol.value):1}
})
const canStop=computed(()=>{
 const p=ss.switches.published,n=defaults.value.sync_min_protocol
 return (!p.sync_relay_enabled||typeof p.sync_relay_enabled.value==='boolean')&&
  (!p.sync_min_protocol||typeof p.sync_min_protocol.value==='number')&&Number.isInteger(n)&&n>=1&&n<=1000
})
function openSwitches(){Object.assign(switchForm,defaults.value);editing.value='switches'}
const minOk=computed(()=>Number.isInteger(switchForm.sync_min_protocol)&&switchForm.sync_min_protocol>=1&&switchForm.sync_min_protocol<=1000)
const saveSwitches=()=>change('sync-switches',{app:app.value,...switchForm}).then(reloadAfterSave())
const stopNow=()=>change('sync-switches',{app:app.value,...defaults.value,sync_enabled:false}).then(reloadAfterSave())

const form=reactive({retention_days:30,group_quota_mb:256,app_quota_mb:512})
function fill(){Object.assign(form,ss.settings)}
watch(()=>ss.settings,fill,{deep:true})
const problem=computed(()=>settingsProblem(form,ss.ranges))
const dirty=computed(()=>form.retention_days!==ss.settings.retention_days||form.group_quota_mb!==ss.settings.group_quota_mb||form.app_quota_mb!==ss.settings.app_quota_mb)
const saveSettings=()=>change('sync-settings',{app:app.value,...form}).then(reloadAfterSave())
const removeGroup=(pw:string)=>change('sync-group-delete',{app:app.value,ref:target.value!.ref,password:pw}).then(reloadAfterSave())
const sample=computed(()=>snippet(ctx.project,ctx.env,app.value||'my-app'))
const onOff=(v:boolean)=>v?'On':'Off'
// Sync link (contract 8.0): this app joins the groups of a host app of the same environment. The relay resolves it; apps never send it.
const nameOf=(slug:string)=>data.value.apps.find(a=>a.slug===slug)?.name||slug
const linked=computed(()=>ss.link.host!==null)
const hosts=computed(()=>apps.value.filter(a=>a.slug!==app.value))
const linkForm=reactive({host:'',revoke:false})
function openLink(){Object.assign(linkForm,{host:hosts.value[0]?.slug||'',revoke:false});editing.value='link'}
function openUnlink(){linkForm.revoke=false;editing.value='unlink'}
const saveLink=(pw:string)=>change('sync-link',{app:app.value,host:linkForm.host,password:pw}).then(reloadAfterSave())
const removeLink=(pw:string)=>change('sync-link',{app:app.value,host:null,revoke_devices:linkForm.revoke,password:pw}).then(reloadAfterSave())
</script>
<template>
<section v-if="!apps.length" data-test="sync-noscope">
 <EmptyState title="No app uses sync yet" text="Turn on the sync.use scope for the app in Apps, then issue a new public key in API keys and ship it in the app. Keys you already issued never gain sync.use.">
  <RouterLink class="ui-btn ui-btn-primary" :to="link('apps')">Open Apps</RouterLink></EmptyState>
</section>
<template v-else>
 <InlineBanner tone="info">The relay forwards encrypted batches between the devices of one business. It cannot read them: it sees only group and device ids, sizes and times. A device needs a public key with <code>sync.use</code>; turning the scope on in Apps never changes keys you already issued.</InlineBanner>
 <InlineBanner v-if="!licensesOn" tone="warn">Licenses are off in this environment, so no device can create or join a sync group (the relay checks the license or trial of the installation). Turn Licenses on in Environment settings.</InlineBanner>
 <label v-if="apps.length>1">App<select v-model="app" aria-label="App"><option v-for="a in apps" :key="a.slug" :value="a.slug">{{a.name}}</option></select></label>
 <p v-if="ss.problem" class="warning" role="alert">{{ss.problem}} <button type="button" @click="loadSync(app)">Retry</button></p>
 <div v-if="!ss.loaded&&!ss.problem" class="page-skeleton"><Skeleton :lines="3" height="48px"/></div>
 <template v-else-if="ss.loaded">
  <InlineBanner v-if="!ss.crypto" tone="danger">This server cannot check signatures (PHP needs the sodium or gmp extension), so every sync request is refused. Turn one of them on in the hosting PHP settings.</InlineBanner>
  <InlineBanner v-if="ss.scope.keys===0" tone="warn">No active key of <bdi dir="auto">{{appName}}</bdi> holds <code>sync.use</code> yet. Issue a new public key in <RouterLink :to="link('keys')">API keys</RouterLink>.</InlineBanner>

  <section class="ui-card" aria-labelledby="sy-sw"><h2 id="sy-sw" class="ui-card-title">Effective switches for <bdi dir="auto">{{appName}}</bdi></h2>
   <dl class="facts">
    <dt>Sync</dt><dd><Badge :tone="sw.sync_enabled?'ok':'warn'">{{onOff(sw.sync_enabled)}}</Badge> <code>sync_enabled</code></dd>
    <dt>Relay</dt><dd><Badge :tone="sw.relay_enabled?'ok':'warn'">{{onOff(sw.relay_enabled)}}</Badge> <code>sync_relay_enabled</code></dd>
    <dt>Minimum protocol</dt><dd><Badge :tone="sw.min_protocol===1?'neutral':'danger'">{{sw.min_protocol===null?'Invalid':sw.min_protocol}}</Badge> <code>sync_min_protocol</code></dd>
    <dt>Relay answers</dt><dd><Badge :tone="live?'ok':'danger'">{{live?'Serving':'Refusing every request'}}</Badge></dd>
   </dl>
   <p class="hint">Remote Config keys of the whole environment: the apps read them and the relay enforces them on every request. A missing key means off. Saving here publishes these three keys at once; any other draft change stays unpublished.</p>
   <InlineBanner v-if="overridden" tone="warn">At least one of these keys has targeting rules in Remote Config. The state above is what this app gets after the rules.</InlineBanner>
   <InlineBanner v-if="sw.min_protocol!==null&&sw.min_protocol>1" tone="danger">This relay speaks protocol 1, so a minimum above 1 stops every sync request.</InlineBanner>
   <p>Environment default for Sync is {{onOff(defaults.sync_enabled)}}. Targeting rules can override it.</p>
   <p v-if="!canStop">Review the invalid relay or protocol default before publishing.</p>
   <div class="actions"><button type="button" class="primary" :disabled="busy" @click="openSwitches">Edit environment defaults</button>
    <button v-if="defaults.sync_enabled&&canStop" type="button" class="danger-action" :disabled="busy" @click="editing='stop'">Turn sync off by default</button></div>
  </section>

  <section class="ui-card" aria-labelledby="sy-link" data-test="sync-link"><h2 id="sy-link" class="ui-card-title">Sync link</h2>
   <template v-if="linked">
    <p>Devices of <bdi dir="auto">{{appName}}</bdi> join the sync groups of <strong><bdi dir="auto">{{nameOf(ss.link.host!)}}</bdi></strong>. Groups, retention and quotas below are that app's; switches, keys, licenses and usage stay this app's own. Either app's switches can stop these devices.</p>
    <p class="hint">{{ss.link.ownDevices}} device{{ss.link.ownDevices===1?'':'s'}} of this app {{ss.link.ownDevices===1?'is':'are'}} linked there now.</p>
    <div class="actions"><button type="button" class="danger-action" :disabled="busy" @click="openUnlink">Remove link…</button></div>
   </template>
   <template v-else>
    <p v-if="ss.link.guests.length">These apps join this app's sync groups: <template v-for="(g,i) in ss.link.guests" :key="g"><bdi dir="auto">{{nameOf(g)}}</bdi><template v-if="i<ss.link.guests.length-1">, </template></template>.</p>
    <p v-else class="hint">Not linked. Use a link when two apps of this environment (for example the Android and the Windows build) must sync the same business. Apps never choose this themselves.</p>
    <div v-if="!ss.link.guests.length" class="actions"><button type="button" :disabled="busy||!hosts.length" @click="openLink">Link to another app…</button></div>
   </template>
  </section>

  <section class="ui-card" aria-labelledby="sy-tot"><h2 id="sy-tot" class="ui-card-title">Sync for <bdi dir="auto">{{appName}}</bdi></h2>
   <dl class="facts"><dt>Groups</dt><dd>{{ss.totals.groups}}</dd><dt>Linked devices</dt><dd>{{ss.totals.devices}}<template v-if="ss.totals.revoked"> · {{ss.totals.revoked}} unlinked</template></dd>
    <dt>Stored</dt><dd>{{bytesText(ss.totals.bytes)}} of {{bytesText(ss.settings.app_quota_mb*1048576)}}</dd>
    <dt>Requests</dt><dd>{{ss.totals.requests_today}} today · {{ss.totals.requests_7d}} in 7 days</dd>
    <dt>Errors</dt><dd>{{ss.totals.errors_today}} today · {{ss.totals.errors_7d}} in 7 days</dd>
    <dt>Traffic, 7 days</dt><dd>{{bytesText(ss.totals.bytes_in_7d)}} in · {{bytesText(ss.totals.bytes_out_7d)}} out</dd>
    <dt>Last clean-up</dt><dd>{{ss.lastPurge?date(ss.lastPurge)+' · '+relTime(ss.lastPurge):'Not yet'}}</dd></dl>
   <h3>Groups</h3>
   <Grid :rows="ss.groups" :headers="['Group ID','Devices','Stored','Entries','Floor / head','Snapshot','Last activity']"
    :cells="g=>[g.id+'…',g.devices+(g.revoked?' (+'+g.revoked+' unlinked)':''),bytesText(g.bytes),g.entries,g.floor+' / '+g.head,g.snapshot?'Yes':'No',g.last?date(g.last):'—']"
    empty="No sync group yet. A group appears when the first device (usually the PC) turns sync on." v-slot="{row}">
    <button type="button" class="danger-action" @click="target=row">Delete group…</button></Grid>
   <p class="hint">Only the first 8 characters of each group id are shown. Names, devices' data and contents are never available here.</p>
  </section>

  <form class="ui-card" aria-labelledby="sy-set" @submit.prevent="saveSettings">
   <h2 id="sy-set" class="ui-card-title">Retention and quotas</h2>
   <InlineBanner v-if="linked" tone="info">Linked: these are the settings of <bdi dir="auto">{{nameOf(ss.link.host!)}}</bdi>. Change them on that app.</InlineBanner>
   <fieldset :disabled="linked" class="plain">
   <label>Keep batches for (days)<input v-model.number="form.retention_days" type="number" :min="ss.ranges.retention_days[1]" :max="ss.ranges.retention_days[2]" step="1" required>
    <small class="hint">Older batches are removed. A device that was away longer resyncs from the newest snapshot.</small></label>
   <label>Quota per group (MiB)<input v-model.number="form.group_quota_mb" type="number" :min="ss.ranges.group_quota_mb[1]" :max="ss.ranges.group_quota_mb[2]" step="1" required>
    <small class="hint">Batches above it are refused with <code>group_quota</code>.</small></label>
   <label>Quota for the whole app (MiB)<input v-model.number="form.app_quota_mb" type="number" :min="ss.ranges.app_quota_mb[1]" :max="ss.ranges.app_quota_mb[2]" step="1" required>
    <small class="hint">Batches and snapshots of every group. Keep it well inside your hosting quota (Hosting and disk).</small></label>
   <p v-if="problem" class="danger" role="alert">{{problem}}</p>
   <div class="actions"><button class="primary" :disabled="busy||!!problem||!dirty">Save settings</button><button type="button" :disabled="!dirty" @click="fill">Discard changes</button></div>
   </fieldset>
  </form>

  <section class="ui-card" aria-labelledby="sy-sdk"><h2 id="sy-sdk" class="ui-card-title">App setup</h2>
   <p class="hint">The relay routes live under the app base below (<code>sync/hello</code>, <code>sync/push</code>, <code>sync/pull</code> and the rest).</p>
   <CodeSnippet :code="sample" lang="dart" label="Relay base"/></section>
 </template>
</template>
<Dialog v-if="editing==='switches'" title="Edit sync defaults for this environment" confirm="Save and publish" :submit="saveSwitches" @close="editing=''">
 <label class="check"><input v-model="switchForm.sync_enabled" type="checkbox"><span>Sync on<small><code>sync_enabled</code>. Off disables local and relay sync for apps using this default.</small></span></label>
 <label class="check"><input v-model="switchForm.sync_relay_enabled" type="checkbox"><span>Relay on<small><code>sync_relay_enabled</code>. Off stops sync over the internet; devices on the same Wi-Fi as the PC keep syncing.</small></span></label>
 <label>Minimum protocol<input v-model.number="switchForm.sync_min_protocol" type="number" min="1" max="1000" step="1" required><small class="hint">Keep 1. A higher value blocks this relay for apps using this default.</small></label>
 <p v-if="!minOk" class="danger" role="alert">Use a whole number from 1 to 1000.</p>
 <InlineBanner tone="info">Publishing replaces these three defaults in both the live configuration and the draft for this environment. Existing targeting rules can override them. Other draft changes stay unpublished.</InlineBanner>
</Dialog>
<Dialog v-if="editing==='stop'" title="Turn sync off by default?" tone="danger" confirm="Publish defaults" :submit="stopNow" @close="editing=''"
 description="This publishes Sync off for this environment using the published relay and minimum protocol defaults. All three defaults also replace their draft values. Targeting rules stay in place and can keep sync on for some apps. No data is deleted."/>
<Dialog v-if="editing==='link'" title="Link sync to another app?" confirm="Link" password :submit="saveLink" @close="editing=''"
 description="Devices of this app will join the sync groups of the app you choose, in this environment only. Each app keeps its own key, license, switches and usage. This app must have no sync group of its own.">
 <label>Join the groups of<select v-model="linkForm.host" aria-label="Host app" required><option v-for="a in hosts" :key="a.slug" :value="a.slug">{{a.name}}</option></select></label>
</Dialog>
<Dialog v-if="editing==='unlink'" title="Remove the sync link?" tone="danger" confirm="Remove link" password :submit="removeLink" @close="editing=''"
 description="Devices of this app stop reaching the other app's groups. Nothing on the devices is deleted.">
 <label v-if="ss.link.ownDevices" class="check"><input v-model="linkForm.revoke" type="checkbox" required><span>Also unlink its {{ss.link.ownDevices}} device{{ss.link.ownDevices===1?'':'s'}}<small>Required while they are linked: they become unlinked in those groups and must be linked again to sync.</small></span></label>
</Dialog>
<Dialog v-if="target" title="Delete this sync group?" tone="danger" confirm="Delete group" password :submit="removeGroup" @close="target=null"
 description="Every sealed batch, snapshot and device registration of this group is erased from the relay. Data already on the linked devices stays there. To sync through the internet again, the devices must link again.">
 <p>Group <code>{{target.id}}…</code> · {{target.devices}} linked device{{target.devices===1?'':'s'}} · {{bytesText(target.bytes)}}</p></Dialog>
</template>
<style scoped>
fieldset.plain{border:0;padding:0;margin:0;min-inline-size:0;display:contents}
</style>
