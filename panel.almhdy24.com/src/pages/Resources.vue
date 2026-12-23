<script setup lang="ts">
import {link} from '../api'
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import Sheet from '../components/ui/Sheet.vue'
import Badge from '../components/ui/Badge.vue'
import Button from '../components/ui/Button.vue'
import {ref,computed} from 'vue'
import {data,p,date,ctx,change,service,refresh,formatBytes,formatState,qtyBytes,BLOCKED,pctOf} from '../api'
import Meter from '../components/Meter.vue'
import {localHint,warningText} from '../storageBudget'
const target=computed(()=>data.value.apps.find(a=>a.slug===ctx.target))
function page(after:string){ctx.after=after;return refresh()}
const detail=ref<(typeof data.value.users)[number]>()
const q=ref(''),op=ref(''),id=ref(''),item=ref('')
const labels:Record<string,string>={enable:'Enable user',disable:'Suspend user',disconnect:'End user sessions',delete:'Delete file permanently'}
const descriptions:Record<string,string>={enable:'The user can sign in again.',disable:'The user can no longer sign in. To sign them out now, also end their sessions.',disconnect:'The user must sign in again on every device.',delete:'The file is removed from Storage and cannot be recovered. Requires the owner password.'}
const verbs:Record<string,string>={enable:'Enable user',disable:'Suspend user',disconnect:'End sessions',delete:'Delete file permanently'}
function ask(action:string,key='',name=''){op.value=action;id.value=key;item.value=name}
async function submit(password:string){
 return change(op.value==='delete'?'file':'user',{id:id.value,op:op.value,...(op.value==='delete'?{password}:{})})
}
const matches=(text:string)=>text.toLowerCase().includes(q.value.trim().toLowerCase())
const app=ref('')
const objects=computed(()=>data.value.objects.filter(o=>(!app.value||o.app===app.value)&&matches(o.name+' '+o.id)))
const size=formatBytes
</script>
<template>
<template v-if="ctx.section==='auth'">
<div class="tools"><input type="search" v-model="q" placeholder="Search users" aria-label="Search users" @keydown.enter="ctx.search=q.trim();refresh()"><button v-if="q.trim()!==ctx.search" @click="ctx.search=q.trim();refresh()">Search all users</button><RouterLink :to="link('settings')">{{p.registration?'Registration open':'Registration closed'}} · Change</RouterLink></div>
<Grid :rows="data.users.filter(u=>matches([u.email,u.name,u.id].join(' ')))"  empty="No users yet. Users appear here after your app registers them." :headers="['Email','Name','Verified','Created','Status']" :cells="u=>[u.email,u.name,u.verified?'Confirmed':'Unconfirmed',date(u.created),u.active?'Active':'Suspended']" v-slot="{row:u}">
<button @click="detail=u">View</button>
<button @click="ask(u.active?'disable':'enable',u.id,u.email)">{{u.active?'Suspend':'Enable'}}</button></Grid>
<p class="hint" role="status">{{ctx.search?'Search results for "'+ctx.search+'" across all users':(data.users.length?'Showing the latest '+data.users.length+(data.users.length===1?' user':' users')+'. Enter an email or name and choose Search all users to find any user.':'No users yet.')}}
 <button v-if="ctx.search" type="button" @click="q='';ctx.search='';refresh()">Clear search</button></p>
<Sheet v-if="detail" :title="detail.email" @close="detail=undefined">
 <dl class="facts"><dt>Name</dt><dd><bdi>{{detail.name||'—'}}</bdi></dd><dt>Status</dt><dd><Badge :tone="detail.active?'ok':'warn'">{{detail.active?'Active':'Suspended'}}</Badge></dd>
 <dt>Email</dt><dd><Badge :tone="detail.verified?'ok':'neutral'">{{detail.verified?'Confirmed':'Unconfirmed'}}</Badge></dd><dt>Created</dt><dd>{{date(detail.created)}}</dd><dt>User ID</dt><dd><code>{{detail.id}}</code></dd></dl>
 <div class="actions-stack">
  <Button @click="ask(detail.active?'disable':'enable',detail.id,detail.email);detail=undefined">{{detail.active?'Suspend user':'Enable user'}}</Button>
  <Button @click="ask('disconnect',detail.id,detail.email);detail=undefined">End all sessions</Button>
  <RouterLink v-if="detail.active&&service('auth')&&service('licenses')" class="ui-btn" :to="link('licenses',{user:detail.id})">Grant license</RouterLink>
 </div>
 <p class="hint">Users cannot be deleted from the console. A user deletes their own account from the app with their password.</p>
</Sheet>
</template>
<template v-else>
<p class="hint">Set the Local quota per app in <RouterLink :to="link('apps')">Apps, then Edit</RouterLink>.</p>
<template v-if="ctx.section==='storage'">
<template v-if="target"><p>App usage · {{qtyBytes(data.local_usage.bytes,target.local_mb*1048576,'blocked')}} · {{data.local_usage.files}} files</p><Meter v-if="pctOf(data.local_usage.bytes,target.local_mb*1048576)!==null" label="Share of this app's Local limit used" :percent="pctOf(data.local_usage.bytes,target.local_mb*1048576)||0"/></template><p class="hint">{{localHint}}</p><p v-for="w in (data.storage_budget?.warnings||[]).filter(x=>x in warningText)" :key="w" class="warning" role="status">{{warningText[w]}}</p><p>Used in this environment · {{qtyBytes(data.used,p.quota*1048576)}} · <code>/storage</code></p>
<div class="tools"><input type="search" v-model="q" placeholder="Search this page (up to 50 files)" aria-label="Search files"></div>
<Grid :rows="data.files.filter(f=>matches(f.name+' '+f.folder))"  empty="No files yet. Files uploaded by your apps appear here." :headers="['File','Folder','Size','Access']" :cells="f=>[f.name,f.folder,size(f.bytes),f.public?'Public':'Private']" v-slot="{row}"><button class="danger" @click="ask('delete',row.id,row.name)">Delete</button></Grid>
<div class="tools"><button v-if="ctx.after" @click="page('')">First page</button><button v-if="data.next" @click="page(data.next)">Next</button></div>
</template>
<template v-else>
<p>Files are separate per app · <code>/objects</code> · <RouterLink :to="link('providers')">{{data.providers.some(r=>r.service==='r2'&&r.enabled)?'R2 in Providers':'Set up R2'}}</RouterLink></p>
<Grid :rows="data.apps.filter(a=>a.allowed_backends.includes('r2')||data.remote.some(r=>r.app===a.slug))" :headers="['App','Used','Limit']" :cells="a=>[a.name,size(data.remote.find(r=>r.app===a.slug)?.bytes||0),(a.storage_mb?formatBytes(a.storage_mb*1048576):BLOCKED)]" empty="No app has the objects.write scope."/>
<div class="tools"><select v-model="app" aria-label="App"><option value="">All apps</option><option v-for="a in data.apps" :key="a.slug" :value="a.slug">{{a.name}}</option></select>
<input type="search" v-model="q" placeholder="Search the latest 100 files" aria-label="Search R2"></div>
<Grid :rows="objects"  empty="No R2 files yet." :headers="['File','App','Size','Status','Date']" :cells="o=>[o.name,o.app,size(o.bytes),formatState(o.state),date(o.created)]"/>
</template></template>
<Dialog v-if="op" :confirm="verbs[op]" :tone="op==='delete'?'danger':'default'" :password="op==='delete'" :description="descriptions[op]" :title="labels[op]+'?'" :submit="submit" @close="op=''"><bdi>{{item}}</bdi></Dialog>
</template>
