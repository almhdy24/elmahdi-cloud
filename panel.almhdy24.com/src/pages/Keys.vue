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
 {label:'Config فقط',scopes:['config.read']},
 {label:'App مع Authentication',scopes:['config.read','auth.start','documents.read','documents.write','files.read','files.write']}
]:[{label:'قراءة الـ documents',scopes:['documents.read']},{label:'إرسال Email',scopes:['mail.send']},{label:'طلبات AI',scopes:['ai.use']}])
const descriptions=scopeInfo
const available=computed(()=>scopesFor(app.value).filter(s=>kind.value==='public'?s!=='mail.send':!['licenses.use','auth.start'].includes(s)))
watch([app,kind],()=>scopes.value=[])
function open(a:string,key=''){id.value=key;action.value=a;scopes.value=[]}
function submit(password:string){return change(action.value,{password,key_id:id.value,kind:kind.value,app:app.value,scopes:scopes.value})}
if(useRoute().query.intent==='issue'&&data.value.apps.length)open('issue')
</script>
<template>
<div class="tools"><select v-model="filter" aria-label="فلتر بالـ App"><option value="">كل الـ Keys</option><option v-for="a in data.apps" :value="a.slug" :key="a.slug">{{a.name}}</option></select><RouterLink v-if="!data.apps.length" :to="link('apps')">سجّل App لتصدر Key</RouterLink><button v-else class="primary" @click="open('issue')">أصدر Key</button></div>
<Grid :headers="['الـ ID','App','النوع','Scopes','تاريخ الإصدار']" :rows="data.keys.filter(k=>!filter||k.app===filter)" :cells="k=>[k.id,k.app||'Project',k.kind==='server'?'Server (سرّي)':'Public',parseList(k.scopes).join(' · '),date(k.created)]" ><template #default="{row}">
<Badge v-if="row.revoked" tone="neutral">Revoked</Badge><template v-else><button @click="open('rotate',row.id)">Rotate</button><button class="danger" @click="open('revoke',row.id)">Revoke</button></template></template><template #empty><RouterLink v-if="!data.apps.length" :to="link('apps')">سجّل App أولاً</RouterLink><button v-else class="primary" @click="open('issue')">أصدر أول Key</button></template></Grid>
<SdkSnippets v-if="data.apps.length"/>
<Dialog v-if="action" :tone="action==='issue'?'default':'danger'" :typed="isProd&&action!=='issue'?typedFor():undefined" :confirm="action==='issue'?'أصدر الـ Key':action==='rotate'?'بدّل الـ Key':'ألغِ الـ Key'" :title="action==='issue'?'أصدر Key':action==='rotate'?'Rotate للـ Key؟':'Revoke للـ Key؟'" :password="action!=='revoke'" :submit="submit" @close="action=''">
<template v-if="action==='issue'"><label>App<select v-model="app" required><option v-for="a in data.apps" :key="a.slug" :value="a.slug">{{a.name}}</option></select></label>
<label>نوع الـ Key<select v-model="kind"><option value="public">Public (داخل الـ App)</option><option value="server">Server (سرّي)</option></select></label>
<p v-if="kind==='server'" class="warning">احفظه على الخادم فقط. يعطي وصولاً مباشراً للـ data حسب الـ Scopes.</p>
<Scopes :presets="presets" :descriptions="descriptions" :options="available" v-model="scopes"/></template>
<p v-else>الـ Key يتوقف <bdi>{{id}}</bdi> فوراً.</p></Dialog>
</template>
