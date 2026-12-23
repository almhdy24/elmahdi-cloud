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
import {backupContext,backupState as bs,loadBackupStats,purgeBackups,settingsProblem,snippet,hardCap} from '../appBackup'
// Per-user cloud backup of an app's own data. The server stores opaque blobs made (and encrypted) by the app.
const apps=computed(()=>data.value.apps.filter(a=>a.scopes.includes('backup.use')))
const authOn=computed(()=>data.value.selected.services.includes('auth'))
const app=ref(apps.value.find(a=>a.slug===ctx.target)?.slug||apps.value[0]?.slug||'')
const appName=computed(()=>data.value.apps.find(a=>a.slug===app.value)?.name||app.value)
const form=reactive({enabled:true,max_kib:1024,versions:3,user_kib:5120,app_kib:20480})
const bytes=computed(()=>({enabled:form.enabled,max_bytes:Math.round(form.max_kib*1024),versions:form.versions,user_quota:Math.round(form.user_kib*1024),app_quota:Math.round(form.app_kib*1024)}))
const problem=computed(()=>settingsProblem(bytes.value))
const dirty=computed(()=>{const s=bs.settings,b=bytes.value;return s.enabled!==b.enabled||s.max_bytes!==b.max_bytes||s.versions!==b.versions||s.user_quota!==b.user_quota||s.app_quota!==b.app_quota})
function fill(){const s=bs.settings;Object.assign(form,{enabled:s.enabled,max_kib:s.max_bytes/1024,versions:s.versions,user_kib:s.user_quota/1024,app_kib:s.app_quota/1024})}
watch(()=>bs.settings,fill,{deep:true})
watch(app,a=>{user.value='';void loadBackupStats(a)},{flush:'sync'})
onBeforeUnmount(()=>backupContext.reset())
function reloadAfterSave(){
 const current=backupContext.capture()
 return ()=>{if(current())return loadBackupStats(app.value)}
}
onMounted(()=>{if(app.value)void loadBackupStats(app.value)})
const user=ref('')
const save=()=>change('backup-settings',{app:app.value,...bytes.value}).then(reloadAfterSave())
const sample=computed(()=>snippet(ctx.project,ctx.env,app.value||'my-app'))
</script>
<template>
<section v-if="!apps.length" data-test="backups-noscope">
 <EmptyState title="No app uses cloud backups yet" text="Turn on the backup.use scope for an app (it needs the Authentication service), then issue a new public key.">
  <RouterLink class="ui-btn ui-btn-primary" :to="link('apps')">Open Apps</RouterLink></EmptyState>
 <CodeSnippet :code="sample" lang="dart" label="Backup SDK example"/>
</section>
<template v-else>
 <InlineBanner tone="info">This is a backup of one user's app data, kept in the cloud. The server never reads it: the app must encrypt it first. It is not the environment backup you create in Activity.</InlineBanner>
 <InlineBanner v-if="!authOn" tone="warn">Authentication is off in this environment, so signed-in users cannot reach backups. Turn it on in Environment settings.</InlineBanner>
 <label v-if="apps.length>1">App<select v-model="app" aria-label="App"><option v-for="a in apps" :key="a.slug" :value="a.slug">{{a.name}}</option></select></label>
 <p v-if="bs.problem" class="warning" role="alert">{{bs.problem}} <button type="button" @click="loadBackupStats(app)">Retry</button></p>
 <div v-if="!bs.loaded&&!bs.problem" class="page-skeleton"><Skeleton :lines="3" height="48px"/></div>
 <template v-else-if="bs.loaded">
  <section class="ui-card" aria-labelledby="bk-stats"><h2 id="bk-stats" class="ui-card-title">Stored for <bdi dir="auto">{{appName}}</bdi></h2>
   <dl class="facts"><dt>Backups</dt><dd>{{bs.stats.backups}}</dd><dt>Users</dt><dd>{{bs.stats.users}}</dd><dt>Space used</dt><dd>{{bytesText(bs.stats.bytes)}} of {{bytesText(bs.settings.app_quota)}}</dd>
    <dt>Newest</dt><dd>{{bs.stats.newest?date(bs.stats.newest)+' · '+relTime(bs.stats.newest):'None yet'}}</dd>
    <dt>Service</dt><dd><Badge :tone="bs.settings.enabled?'ok':'warn'">{{bs.settings.enabled?'On':'Off'}}</Badge></dd></dl>
   <h3>Largest users</h3>
   <Grid :rows="bs.top" :headers="['User ID','Backups','Names','Size','Newest']" :cells="t=>[t.user,t.backups,t.names,bytesText(t.bytes),date(t.newest)]" empty="No backups stored yet." v-slot="{row}">
    <button type="button" class="danger-action" @click="user=row.user">Remove backups…</button></Grid>
   <p class="hint">Only the account ID, counts and sizes are shown. Content is never available here.</p>
  </section>
  <form class="ui-card" aria-labelledby="bk-set" @submit.prevent="save">
   <h2 id="bk-set" class="ui-card-title">Settings</h2>
   <label class="check"><input v-model="form.enabled" type="checkbox"><span>Accept new backups<small>When off, people can still list, download and delete what they have stored.</small></span></label>
   <label>Largest backup (KiB)<input v-model.number="form.max_kib" type="number" min="1" :max="hardCap/1024" step="1" required><small class="hint">{{bytesText(form.max_kib*1024)}}. The hard limit is 5 MiB.</small></label>
   <label>Versions kept per name<input v-model.number="form.versions" type="number" min="1" max="10" step="1" required><small class="hint">Older versions are erased when a new one is saved.</small></label>
   <label>Quota per user (KiB)<input v-model.number="form.user_kib" type="number" min="1" step="1" required><small class="hint">{{bytesText(form.user_kib*1024)}} across all names and versions.</small></label>
   <label>Quota for the whole app (KiB)<input v-model.number="form.app_kib" type="number" min="1" step="1" required><small class="hint">{{bytesText(form.app_kib*1024)}}. The app's Local storage limit in Apps also applies.</small></label>
   <p v-if="problem" class="danger" role="alert">{{problem}}</p>
   <div class="actions"><button class="primary" :disabled="busy||!!problem||!dirty">Save settings</button><button type="button" :disabled="!dirty" @click="fill">Discard changes</button></div>
  </form>
  <section class="ui-card" aria-labelledby="bk-sdk"><h2 id="bk-sdk" class="ui-card-title">SDK · Flutter</h2>
   <p class="hint">Sign the user in with CloudAuth first. Encrypt before you call <code>put</code>.</p>
   <CodeSnippet :code="sample" lang="dart" label="Backup SDK example"/></section>
 </template>
</template>
<Dialog v-if="user" title="Remove this user's backups?" tone="danger" confirm="Remove backups" password
 description="Every backup of this account in this app is erased, bytes included. The account itself is not touched."
 :submit="(pw)=>purgeBackups(app,user,pw)" @close="user=''"><p>Account <code>{{user}}</code></p></Dialog>
</template>
