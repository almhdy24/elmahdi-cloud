<script setup lang="ts">
import PageAction from "../components/PageAction.vue"
import {useRoute} from 'vue-router'
import {link} from '../api'
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import Badge from '../components/ui/Badge.vue'
import SdkSnippets from '../components/SdkSnippets.vue'
import Scopes from '../components/Scopes.vue'
import {ref,computed,watch} from 'vue'
import {change,data,date,scopesFor,isProd,typedFor,parseList,scopeInfo,type View} from '../api'
const action=ref(''),kind=ref('public'),app=ref(data.value.apps[0]?.slug||''),id=ref(''),scopes=ref<string[]>([]),filter=ref(''),label=ref('')
type Key=View['keys'][number]
/** Labels tell a test key from the shipped one (D10). Status follows the last use the server records (at most hourly). */
const day=86400
function lastUsed(k:Key){if(!k.last_used)return 'Never';const d=Math.floor((Date.now()/1000-k.last_used)/day);return d<=0?'Today':d===1?'Yesterday':d+' days ago'}
function status(k:Key){if(k.revoked)return 'Revoked';if(!data.value.key_labels)return 'Active';if(!k.last_used)return 'Never used';return Date.now()/1000-k.last_used>30*day?'Idle':'In use'}
const chosen=computed(()=>data.value.keys.find(k=>k.id===id.value))
const presets=computed(()=>kind.value==='public'?[
 {label:'Remote Config only',scopes:['config.read']},
 {label:'App with Authentication',scopes:['config.read','auth.start','documents.read','documents.write','files.read','files.write']}
]:[{label:'Read documents',scopes:['documents.read']},{label:'Send email',scopes:['mail.send']},{label:'AI requests',scopes:['ai.use']}])
const descriptions=scopeInfo
const available=computed(()=>scopesFor(app.value).filter(s=>kind.value==='public'?!['mail.send','licenses.manage'].includes(s):!['licenses.use','auth.start','push.register','feedback.write','backup.use','sync.use'].includes(s)))
watch([app,kind],()=>scopes.value=[])
function open(a:string,key=''){id.value=key;action.value=a;scopes.value=[];label.value=a==='key-label'?(data.value.keys.find(k=>k.id===key)?.label||''):''}
function submit(password:string){
 if(action.value==='key-label')return change('key-label',{key_id:id.value,label:label.value})
 if(action.value==='key-delete')return change('key-delete',{key_id:id.value,password})
 // Rotate and revoke act on the key's own app (the server reads it from the key); the form's app is only for new keys.
 if(action.value!=='issue')return change(action.value,{password,key_id:id.value})
 return change(action.value,{password,key_id:id.value,kind:kind.value,app:app.value,scopes:scopes.value,...(label.value?{label:label.value}:{})})
}
if(useRoute().query.intent==='issue'&&data.value.apps.length)open('issue')
</script>
<template>
<div class="tools"><select v-model="filter" aria-label="Filter by app"><option value="">All keys</option><option v-for="a in data.apps" :value="a.slug" :key="a.slug">{{a.name}}</option></select><RouterLink v-if="!data.apps.length" :to="link('apps')">Register an app to issue keys</RouterLink><PageAction v-else><button class="primary" @click="open('issue')">Create key</button></PageAction></div>
<Grid mobile-layout="summary" :column-types="['text','id','text','text','text','text','status']" :row-key="k=>k.id" :row-label="k=>k.label||k.id" :filtered="!!filter" empty="No keys yet. Create a key to connect your app." :headers="['Label','Key ID','App','Type','Scopes','Last used','Status']" :secondary="['App','Type','Scopes','Last used']" :rows="data.keys.filter(k=>!filter||k.app===filter)" :cells="k=>[k.label||'No label',k.id,k.app||'Project',k.kind==='server'?'Server (secret)':'Public',parseList(k.scopes).join(', '),data.key_labels?lastUsed(k):'—',status(k)]">
<template #mobileMeta="{row}"><bdi dir="auto">{{row.app||'Project'}}</bdi> · {{row.kind==='server'?'Server (secret)':'Public'}}<template v-if="data.key_labels&&row.last_used"> · Last used {{lastUsed(row).toLowerCase()}}</template></template>
<template #default="{row}">
<button v-if="data.key_labels" @click="open('key-label',row.id)">{{row.label?'Rename':'Add label'}}</button><template v-if="!row.revoked"><button @click="open('rotate',row.id)">Rotate</button><button class="danger" @click="open('revoke',row.id)">Revoke</button></template><button v-else class="danger" @click="open('key-delete',row.id)">Delete</button></template><template #empty><RouterLink v-if="!data.apps.length" :to="link('apps')">Register an app first</RouterLink><button v-else class="ui-btn-quiet" @click="open('issue')">Create your first key</button></template></Grid>
<details v-if="data.apps.length" class="ui-card sdk-disclosure"><summary>Connect your app: SDK snippets</summary><SdkSnippets/></details>
<Dialog v-if="action" :tone="action==='issue'||action==='key-label'?'default':'danger'" :typed="isProd&&action!=='issue'&&action!=='key-label'?typedFor():undefined" :confirm="action==='issue'?'Create key':action==='key-label'?'Save label':action==='key-delete'?'Delete key':action==='rotate'?'Rotate key':'Revoke key'" :title="action==='issue'?'Create key':action==='key-label'?'Key label':action==='key-delete'?'Delete key?':action==='rotate'?'Rotate key?':'Revoke key?'" :password="action==='issue'||action==='rotate'||action==='key-delete'" :submit="submit" @close="action=''">
<label v-if="action==='issue'||action==='key-label'">Label (optional)<input v-model="label" dir="auto" maxlength="40" placeholder="For example Testing or Official 1.6.2" autocomplete="off"><small>Only you see it. Use it to tell a test key from the one shipped in the app.</small></label>
<template v-if="action==='issue'"><label>App<select v-model="app" required><option v-for="a in data.apps" :key="a.slug" :value="a.slug">{{a.name}}</option></select></label>
<label>Key type<select v-model="kind"><option value="public">Public (ships inside the app)</option><option value="server">Server (secret)</option></select></label>
<p v-if="kind==='server'" class="warning">Keep it on your server only. It gives direct data access within its scopes.</p>
<Scopes :presets="presets" :descriptions="descriptions" :options="available" v-model="scopes"/></template>
<p v-else-if="action==='key-delete'">The revoked key <code>{{id}}</code><template v-if="chosen?.label"> (<bdi>{{chosen.label}}</bdi>)</template> and its label are removed for good. The audit log keeps a line. If the app is archived, restoring it will not bring this key back.</p>
<p v-else-if="action==='revoke'">The key <code>{{id}}</code> stops working immediately. Any app still using it loses access until you ship a new key. This cannot be undone.</p>
<template v-else-if="action==='rotate'"><p>Rotating <code>{{id}}</code><template v-if="chosen?.label"> (<bdi>{{chosen.label}}</bdi>)</template> creates a new key with the same label and stops the old one immediately. Update the app with the new key right away.</p>
<p v-if="chosen?.kind==='public'&&chosen.last_used" class="warning">This public key was used {{lastUsed(chosen).toLowerCase()}}. Installed copies of the app stop working when it stops. Safer: create a new key, ship an update with it, and revoke this one once Last used stops moving.</p></template></Dialog>
</template>
