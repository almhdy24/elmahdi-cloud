<script setup lang="ts">
import {computed,ref} from 'vue'
import {useRoute} from 'vue-router'
import {p,data,date,formatBytes,change,link,typedFor,isProd,run,downloadBackup,inform} from '../api'
import OwnerSessions from '../components/OwnerSessions.vue'
import CopyValue from '../components/CopyValue.vue'
import AuditList from '../components/AuditList.vue'
import Dialog from '../components/Dialog.vue'
const route=useRoute(),op=ref(''),digest=ref('')
const restoring=computed(()=>op.value==='restore'),downloading=computed(()=>op.value==='download')
const chosen=computed(()=>data.value.backups?.find(b=>b.digest===digest.value))
async function submit(password:string){
 if(downloading.value){await run(()=>downloadBackup(digest.value,password));inform('Backup downloaded and verified (SHA-256).');digest.value='';return}
 await change(op.value,restoring.value?{digest:digest.value,password}:{})
 digest.value=''
}
</script>
<template>
<div class="linkbar">
 <RouterLink :aria-current="!route.query.tab?'page':undefined" :to="link('activity')">Audit log</RouterLink>
 <RouterLink :aria-current="route.query.tab==='sessions'?'page':undefined" :to="link('activity',{tab:'sessions'})">Sessions</RouterLink>
 <RouterLink :aria-current="route.query.tab==='backups'?'page':undefined" :to="link('activity',{tab:'backups'})">Backups</RouterLink>
</div>
<OwnerSessions v-if="route.query.tab==='sessions'"/>
<section v-else-if="route.query.tab==='backups'" class="surface">
<p class="hint">A backup is the environment SQLite file plus its Local files. Project settings, licenses and R2 files are not included.</p>
<ul v-if="data.backups?.length" class="plain"><li v-for="(b,i) in data.backups" :key="b.digest">{{i?'Older backup':'Latest backup'}} · {{date(b.created)}} · <bdi>{{formatBytes(b.bytes)}}</bdi>
 <CopyValue :value="b.digest" label="Copy digest"/>
 <button @click="digest=b.digest;op='download'">Download</button>
 <button :disabled="!!p.enabled" :title="p.enabled?'Pause the environment in Project settings first':undefined" @click="digest=b.digest;op='restore'">Restore</button></li></ul><p v-else>No backups yet. Create a backup to protect this environment.</p>
<div class="tools"><button @click="op='backup'" class="primary">Create backup</button></div>
<small v-if="data.backups?.length && p.enabled">Pause the environment in <RouterLink :to="link('settings')">Project settings</RouterLink> before you restore.</small>

<Dialog v-if="op" :title="downloading?'Download backup?':restoring?'Restore backup?':'Create backup?'"
 :description="downloading?'The file holds this environment\'s documents and Local files, including any personal data your users stored. Keep it somewhere private. Its SHA-256 is checked after the download.':restoring?(chosen?'Backup from '+date(chosen.created)+' ('+formatBytes(chosen.bytes)+'). ':'')+'This replaces the data of this environment and ends user sessions. The current data is saved first as prerestore.backup (one slot, overwritten by the next restore).':'The last 3 backups are kept. A fourth deletes the oldest.'"
 :confirm="downloading?'Download backup':restoring?'Restore backup':'Create backup'" :password="restoring||downloading" :tone="restoring?'danger':'default'"
 :typed="restoring&&isProd?typedFor():undefined" :submit="submit" @close="op='';digest=''">
 <label v-if="restoring">Backup SHA-256 digest<input dir="ltr" v-model.trim="digest" required pattern="[a-f0-9]{64}" autocapitalize="none" autocomplete="off" :aria-invalid="!!digest&&!/^[a-f0-9]{64}$/.test(digest)"><small :class="{danger:digest&&!/^[a-f0-9]{64}$/.test(digest)}" role="status">{{digest&&!/^[a-f0-9]{64}$/.test(digest)?'Exactly 64 lowercase hex characters ('+digest.length+' now).':'Copy it from the backup row.'}}</small></label>
</Dialog>
</section>
<section v-else class="surface"><h2>Recent activity</h2><AuditList :rows="data.logs"/></section>
</template>
