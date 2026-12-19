<script setup lang="ts">
import {useRoute} from 'vue-router'
import {link} from '../api'
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import Badge from '../components/ui/Badge.vue'
import SdkSnippets from '../components/SdkSnippets.vue'
import Scopes from '../components/Scopes.vue'
import {ref,computed,watch} from 'vue'
import {change,data,date,scopesFor,isProd,typedFor,parseList} from '../api'
const action=ref(''),kind=ref('public'),app=ref(data.value.apps[0]?.slug||''),id=ref(''),scopes=ref<string[]>([]),filter=ref('')
const presets=computed(()=>kind.value==='public'?[
 {label:'إعدادات فقط',scopes:['config.read']},
 {label:'تطبيق مع حسابات',scopes:['config.read','auth.start','documents.read','documents.write','files.read','files.write']}
]:[{label:'قراءة المستندات',scopes:['documents.read']},{label:'إرسال البريد',scopes:['mail.send']},{label:'طلبات AI',scopes:['ai.use']}])
const descriptions={'config.read':'جلب القيم المنشورة','auth.start':'إنشاء الحسابات وتسجيل الدخول','mail.send':'إرسال رسائل من الخادم','files.write':'رفع الملفات المحلية وحذفها','objects.write':'رفع ملفات R2 وحذفها','ai.use':'استخدام المسارات المحددة'}
const available=computed(()=>scopesFor(app.value).filter(s=>kind.value==='public'?s!=='mail.send':!['licenses.use','auth.start'].includes(s)))
watch([app,kind],()=>scopes.value=[])
function open(a:string,key=''){id.value=key;action.value=a;scopes.value=[]}
function submit(password:string){return change(action.value,{password,key_id:id.value,kind:kind.value,app:app.value,scopes:scopes.value})}
if(useRoute().query.intent==='issue'&&data.value.apps.length)open('issue')
</script>
<template>
<div class="tools"><select v-model="filter" aria-label="تصفية حسب التطبيق"><option value="">كل المفاتيح</option><option v-for="a in data.apps" :value="a.slug" :key="a.slug">{{a.name}}</option></select><RouterLink v-if="!data.apps.length" :to="link('apps')">سجّل تطبيقاً لإصدار مفتاح</RouterLink><button v-else class="primary" @click="open('issue')">إصدار مفتاح</button></div>
<Grid :headers="['المعرّف','التطبيق','النوع','الصلاحيات','تاريخ الإصدار']" :rows="data.keys.filter(k=>!filter||k.app===filter)" :cells="k=>[k.id,k.app||'Project',k.kind==='server'?'خادم (سرّي)':'عام',parseList(k.scopes).join(' · '),date(k.created)]" ><template #default="{row}">
<Badge v-if="row.revoked" tone="neutral">مسحوب</Badge><template v-else><button @click="open('rotate',row.id)">تدوير</button><button class="danger" @click="open('revoke',row.id)">إلغاء</button></template></template><template #empty><RouterLink v-if="!data.apps.length" :to="link('apps')">سجّل تطبيقاً أولاً</RouterLink><button v-else class="primary" @click="open('issue')">إصدار أول مفتاح</button></template></Grid>
<SdkSnippets v-if="data.apps.length"/>
<Dialog v-if="action" :tone="action==='issue'?'default':'danger'" :typed="isProd&&action!=='issue'?typedFor():undefined" :confirm="action==='issue'?'أصدر المفتاح':action==='rotate'?'بدّل المفتاح':'اسحب المفتاح'" :title="action==='issue'?'إصدار مفتاح':action==='rotate'?'تدوير المفتاح؟':'إلغاء المفتاح؟'" :password="action!=='revoke'" :submit="submit" @close="action=''">
<template v-if="action==='issue'"><label>التطبيق<select v-model="app" required><option v-for="a in data.apps" :key="a.slug" :value="a.slug">{{a.name}}</option></select></label>
<label>نوع المفتاح<select v-model="kind"><option value="public">عام (داخل التطبيق)</option><option value="server">خادم (سرّي)</option></select></label>
<p v-if="kind==='server'" class="warning">احفظه على الخادم فقط. يمنح وصولاً مباشراً للبيانات ضمن صلاحياته.</p>
<Scopes :presets="presets" :descriptions="descriptions" :options="available" v-model="scopes"/></template>
<p v-else>سيتوقف المفتاح <bdi>{{id}}</bdi> فوراً.</p></Dialog>
</template>
