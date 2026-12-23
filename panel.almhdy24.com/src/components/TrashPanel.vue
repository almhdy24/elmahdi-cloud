<script setup lang="ts">
import {useRoute,useRouter} from 'vue-router'
import {ref,onMounted} from 'vue'
import {request,run,refreshAfterSave,inform,date,formatBytes,friendly,type TrashItem,type TrashList} from '../api'
import Grid from './Grid.vue'
import Dialog from './Dialog.vue'
import CodeSnippet from './ui/CodeSnippet.vue'
const route=useRoute(),router=useRouter()
const alterSql='ALTER TABLE projects\n  ADD COLUMN trashed_at BIGINT NULL,\n  ADD COLUMN purge_after BIGINT NULL,\n  ADD COLUMN purge_started BIGINT NULL;'
// `initial` lets the UI harness render the list without a request.
const props=defineProps<{initial?:TrashList}>()
const list=ref<TrashList>(props.initial??{items:[],schema_outdated:false,retention_days:30}),loaded=ref(!!props.initial),loadError=ref('')
const target=ref<TrashItem>(),abandon=ref(false),note=ref('')
async function load(){
 try{list.value=await request<TrashList>('trash-list');loadError.value=''}catch(e){loadError.value=friendly(e)}
 loaded.value=true
}
onMounted(()=>{if(!props.initial)void load()})
const key=(i:TrashItem)=>i.project+'/'+i.env
const left=(i:TrashItem)=>i.days_left<=1?'Less than a day':i.days_left+' days'
async function restore(i:TrashItem){
 try{
  const params={project:i.project,env:i.env}
  if(!await run(()=>request('trash-restore',params)))return
  if(route.name==='welcome')await router.replace({name:'overview',params})
  else{await load();if(!await refreshAfterSave())return}
  inform('Restored. Apps can reach '+key(i)+' again.')
 }catch(e){if(route.name==='welcome')loadError.value=friendly(e)}
}
async function purge(password:string){
 const i=target.value!
 const r=await run(()=>request('trash-purge',{project:i.project,env:i.env,confirm:key(i),password,abandon_remote:abandon.value||undefined})) as {purged:boolean;remote_remaining:number}|undefined
 await load()
 if(r&&!r.purged){
  note.value=r.remote_remaining+' cloud file'+(r.remote_remaining===1?'':'s')+' of '+key(i)+' could not be deleted yet. Nothing else was removed, and it can no longer be restored. Delete it again when the provider answers, or leave the cloud files behind.'
  return
 }
 note.value='';inform(key(i)+' was deleted permanently.')
}
function ask(i:TrashItem){target.value=i;abandon.value=false}
</script>
<template>
<section class="surface" aria-labelledby="trash-title">
 <h2 id="trash-title">Trash</h2>
 <p class="hint">Environments you move to Trash stop working for apps at once but keep all their data for {{list.retention_days}} days. After that they are deleted permanently. Backups do not cover console data (apps, keys, licenses, provider settings, push devices and usage): deleting an environment permanently removes those too, and they cannot be recovered.</p>
 <div v-if="list.schema_outdated" class="warning" role="status"><p>The console database needs one change before Trash works. In Plesk open Databases, phpMyAdmin, select the console database, open the SQL tab, paste this once and run it, then reload this page. Steps: docs/DEPLOY-PLESK.md, 3b.</p>
  <CodeSnippet :code="alterSql" lang="sql" label="Run once in phpMyAdmin"/></div>
 <p v-if="loadError" class="error-text" role="alert">{{loadError}}</p>
 <p v-if="note" class="warning" role="status">{{note}}</p>
 <Grid :rows="list.items" :headers="['Environment','Name','Moved to Trash','Time left','Size','Cloud files']" inline
  :cells="i=>[key(i),i.name,date(i.trashed_at),i.purging?'Deleting':left(i),formatBytes(i.bytes),i.remote_files]"
  :empty="loaded?'Trash is empty.':'Loading…'">
  <template #default="{row}"><button :disabled="row.purging" :title="row.purging?'A permanent delete already started':undefined" @click="restore(row)">Restore</button>
   <button class="danger" @click="ask(row)">Delete permanently</button></template>
 </Grid>
</section>
<Dialog v-if="target" title="Delete permanently?" tone="danger" confirm="Delete permanently" password :typed="key(target)" :submit="purge" @close="target=undefined">
 <p>This erases <bdi>{{key(target)}}</bdi> for good: its database, accounts, files, keys, apps, licenses, provider settings and history. It cannot be undone and no backup covers it.</p>
 <p v-if="target.remote_files" class="warning">{{target.remote_files}} cloud file{{target.remote_files===1?'':'s'}} will be deleted from the bucket first.</p>
 <label v-if="target.remote_files" class="check"><input type="checkbox" v-model="abandon">Skip the cloud files if the provider cannot be reached (they stay in the bucket)</label>
 <p v-if="Date.now()/1000<target.erasable_at" class="hint">Items cannot be deleted in the first minute after they are moved to Trash.</p>
</Dialog>
</template>
