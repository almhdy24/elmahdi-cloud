<script setup lang="ts">
import {useRoute} from 'vue-router'
import {link} from '../api'
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import Badge from '../components/ui/Badge.vue'
import SdkSnippets from '../components/SdkSnippets.vue'
import Scopes from '../components/Scopes.vue'
import {ref,computed,watch} from 'vue'
import {change,data,date,scopesFor,isProd,typedFor,parseList,scopeInfo} from '../api'
const action=ref(''),kind=ref('public'),app=ref(data.value.apps[0]?.slug||''),id=ref(''),scopes=ref<string[]>([]),filter=ref('')
const presets=computed(()=>kind.value==='public'?[
 {label:'Remote Config only',scopes:['config.read']},
 {label:'App with Authentication',scopes:['config.read','auth.start','documents.read','documents.write','files.read','files.write']}
]:[{label:'Read documents',scopes:['documents.read']},{label:'Send email',scopes:['mail.send']},{label:'AI requests',scopes:['ai.use']}])
const descriptions=scopeInfo
const available=computed(()=>scopesFor(app.value).filter(s=>kind.value==='public'?!['mail.send','licenses.manage'].includes(s):!['licenses.use','auth.start','push.register','feedback.write','backup.use','sync.use'].includes(s)))
watch([app,kind],()=>scopes.value=[])
function open(a:string,key=''){id.value=key;action.value=a;scopes.value=[]}
function submit(password:string){return change(action.value,{password,key_id:id.value,kind:kind.value,app:app.value,scopes:scopes.value})}
if(useRoute().query.intent==='issue'&&data.value.apps.length)open('issue')
</script>
<template>
<div class="tools"><select v-model="filter" aria-label="Filter by app"><option value="">All keys</option><option v-for="a in data.apps" :value="a.slug" :key="a.slug">{{a.name}}</option></select><RouterLink v-if="!data.apps.length" :to="link('apps')">Register an app to issue keys</RouterLink><button v-else class="primary" @click="open('issue')">Create key</button></div>
<Grid empty="No keys yet. Create a key to connect your app." :headers="['Key ID','App','Type','Scopes','Created','Status']" :rows="data.keys.filter(k=>!filter||k.app===filter)" :cells="k=>[k.id,k.app||'Project',k.kind==='server'?'Server (secret)':'Public',parseList(k.scopes).join(', '),date(k.created),k.revoked?'Revoked':'Active']" ><template #default="{row}">
<template v-if="!row.revoked"><button @click="open('rotate',row.id)">Rotate</button><button class="danger" @click="open('revoke',row.id)">Revoke</button></template></template><template #empty><RouterLink v-if="!data.apps.length" :to="link('apps')">Register an app first</RouterLink><button v-else class="primary" @click="open('issue')">Create your first key</button></template></Grid>
<SdkSnippets v-if="data.apps.length"/>
<Dialog v-if="action" :tone="action==='issue'?'default':'danger'" :typed="isProd&&action!=='issue'?typedFor():undefined" :confirm="action==='issue'?'Create key':action==='rotate'?'Rotate key':'Revoke key'" :title="action==='issue'?'Create key':action==='rotate'?'Rotate key?':'Revoke key?'" :password="action!=='revoke'" :submit="submit" @close="action=''">
<template v-if="action==='issue'"><label>App<select v-model="app" required><option v-for="a in data.apps" :key="a.slug" :value="a.slug">{{a.name}}</option></select></label>
<label>Key type<select v-model="kind"><option value="public">Public (ships inside the app)</option><option value="server">Server (secret)</option></select></label>
<p v-if="kind==='server'" class="warning">Keep it on your server only. It gives direct data access within its scopes.</p>
<Scopes :presets="presets" :descriptions="descriptions" :options="available" v-model="scopes"/></template>
<p v-else-if="action==='revoke'">The key <code>{{id}}</code> stops working immediately. Any app still using it loses access until you ship a new key. This cannot be undone.</p>
<p v-else>Rotating <code>{{id}}</code> creates a new key and stops the old one immediately. Update the app with the new key right away.</p></Dialog>
</template>
