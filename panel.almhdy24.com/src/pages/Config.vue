<script setup lang="ts">
import {useRoute} from 'vue-router'
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import Badge from '../components/ui/Badge.vue'
import Button from '../components/ui/Button.vue'
import Field from '../components/ui/Field.vue'
import InlineBanner from '../components/ui/InlineBanner.vue'
import {ref,computed} from 'vue'
import {p,data,date,change,formatFlagType} from '../api'
type Entry={key:string;type:string;default:unknown;rules?:unknown[]}
const entries=computed<Entry[]>(()=>JSON.parse(p.value.draft))
const query=ref(''),action=ref(''),key=ref(''),type=ref('boolean'),value=ref(''),rules=ref(''),enabled=ref(false),reason=ref(''),revision=ref(0),index=ref(-1)
const filtered=computed(()=>entries.value.filter(e=>e.key.includes(query.value.trim().toLowerCase())))
function open(mode:string,entry?:Entry,v=0){
 action.value=mode;revision.value=v;reason.value=''
 index.value=entry?entries.value.indexOf(entry):-1
 key.value=entry?.key||'';type.value=entry?.type||'boolean';enabled.value=entry?.default===true
 value.value=entry?(entry.type==='string'?String(entry.default):JSON.stringify(entry.default,null,2)):''
 rules.value=JSON.stringify(entry?.rules||[],null,2)
}
const labels:Record<string,string>={gate:'التحديث الإجباري والصيانة',edit:'تعديل القيمة',add:'إضافة قيمة',remove:'حذف القيمة من المسودة؟',publish:'نشر المسودة؟',rollback:'استعادة إصدار سابق ونشره؟'}
const published=computed<Entry[]>(()=>{try{return JSON.parse(data.value.published)}catch{return[]}})
const find=(list:Entry[],k:string)=>list.find(e=>e.key===k)?.default
const gate=computed(()=>({
 maintenance:find(entries.value,'maintenance')===true,live:find(published.value,'maintenance')===true,
 message:String(find(entries.value,'maintenance_message')??''),min:String(find(entries.value,'min_version')??''),liveMin:String(find(published.value,'min_version')??'')
}))
const gateForm=ref({maintenance:false,message:'',min:''})
const versionOk=computed(()=>gateForm.value.min===''||/^\d{1,6}(\.\d{1,6}){0,3}$/.test(gateForm.value.min))
function openGate(){gateForm.value={maintenance:gate.value.maintenance,message:gate.value.message,min:gate.value.min};action.value='gate';reason.value=''}
function put(list:Entry[],k:string,t:string,v:unknown){
 const i=list.findIndex(e=>e.key===k),e={key:k,type:t,default:v,rules:i>=0?list[i].rules||[]:[]}
 if(i>=0)list[i]=e;else list.push(e)
}
async function saveGate(){
 if(!versionOk.value)throw Error('اكتب رقم الإصدار بالشكل 1.2.0')
 const list=entries.value.slice(),f=gateForm.value
 put(list,'maintenance','boolean',f.maintenance)
 put(list,'maintenance_message','string',f.message)
 if(f.min)put(list,'min_version','string',f.min);else{const i=list.findIndex(e=>e.key==='min_version');if(i>=0)list.splice(i,1)}
 return change('draft',{draft:list})
}
async function save(){
 if(action.value==='gate')return saveGate()
 if(['publish','rollback'].includes(action.value))return change(action.value,{revision:revision.value,reason:reason.value})
 const list=entries.value.slice()
 if(action.value==='remove')list.splice(index.value,1)
 else{
  const result=type.value==='boolean'?enabled.value:type.value==='string'?value.value:JSON.parse(value.value)
  list[index.value<0?list.length:index.value]={key:key.value,type:type.value,default:result,rules:JSON.parse(rules.value)}
 }
 return change('draft',{draft:list})
}
if(useRoute().query.intent==='publish'&&p.value.draft!==data.value.published)open('publish')
</script>
<template>
<div class="tools"><input v-model="query" type="search" aria-label="بحث في المفاتيح" placeholder="بحث في المسودة">
<button data-act="flag" @click="open('add')">إضافة قيمة</button><button data-act="publish" class="primary" :disabled="p.draft===data.published" @click="open('publish')">نشر التغييرات</button></div>
<p class="hint">الإصدار المنشور {{p.revision}} · {{p.draft===data.published?'المسودة مطابقة للمنشور':'تغييرات بانتظار النشر'}} · القيم مرئية للعملاء.</p>
<section class="ui-card gate" aria-label="حالة التطبيقات">
<h2 class="ui-card-title">حالة التطبيقات للمستخدمين</h2>
<ul class="rows">
 <li><span>وضع الصيانة</span><Badge :tone="gate.live?'danger':'ok'">{{gate.live?'مفعّل للمستخدمين الآن':'متوقف'}}</Badge></li>
 <li><span>أقل إصدار مسموح</span><Badge :tone="gate.liveMin?'warn':'neutral'"><bdi dir="ltr">{{gate.liveMin||'لا حد'}}</bdi></Badge></li>
</ul>
<InlineBanner v-if="gate.maintenance!==gate.live||gate.min!==gate.liveMin" tone="warn">تغييرات في المسودة لم تُنشر بعد، والمستخدمون لا يرونها حتى تنشر.</InlineBanner>
<p class="hint">الصيانة تعرض رسالتك داخل التطبيق. الحد الأدنى يطلب من أصحاب الإصدارات الأقدم أن يحدّثوا التطبيق. يعمل ذلك بقراءة التطبيق حقل status من استجابة الإعدادات.</p>
<Button @click="openGate">تعديل الصيانة والتحديث الإجباري</Button>
</section>
<Grid :rows="filtered" :headers="['المفتاح','النوع','القيمة الافتراضية','القواعد']" :cells="e=>[e.key,formatFlagType(e.type),JSON.stringify(e.default),e.rules?.length||0]" v-slot="{row}">
<button @click="open('edit',row)">تعديل</button><button class="danger" @click="open('remove',row)">حذف</button></Grid>
<details><summary>القيم المنشورة</summary><pre>{{JSON.stringify(JSON.parse(data.published),null,2)}}</pre></details>
<h2>سجل النشر</h2><Grid :rows="data.history" :headers="['الإصدار','السبب','التوقيت']" :cells="h=>[h.revision,h.reason,date(h.created)]" v-slot="{row}"><button v-if="row.revision!==p.revision" data-act="rollback" @click="open('rollback',undefined,row.revision)">Rollback</button></Grid>
<Dialog v-if="action" :tone="action==='remove'?'danger':'default'" :confirm="action==='publish'?'انشر الإصدار':action==='rollback'?'ارجع إلى الإصدار '+revision:action==='remove'?'احذف من المسودة':'احفظ المسودة'" :title="labels[action]" :submit="save" @close="action=''">
<template v-if="['publish','rollback'].includes(action)">
<p v-if="revision" class="warning">سيحلّ الإصدار {{revision}} محل المسودة الحالية.</p>
<label>سبب التغيير<input name="reason" required v-model.trim="reason" maxlength="180"></label></template>
<template v-else-if="action==='gate'">
<label class="check"><input type="checkbox" v-model="gateForm.maintenance">تفعيل وضع الصيانة</label>
<Field label="رسالة الصيانة" hint="تظهر للمستخدمين داخل التطبيق (حتى 300 حرف)"><textarea v-model="gateForm.message" maxlength="300" dir="auto"/></Field>
<Field label="أقل إصدار مسموح" hint="اتركه فارغاً لعدم إجبار أحد على التحديث" :error="versionOk?'':'استخدم أرقاماً ونقاطاً مثل 1.2.0'"><input dir="ltr" inputmode="decimal" v-model.trim="gateForm.min" placeholder="1.2.0"></Field>
<InlineBanner tone="info">يُحفظ هذا في المسودة. انشر الإعدادات لتصل إلى المستخدمين.</InlineBanner></template>
<bdi v-else-if="action==='remove'">{{key}}</bdi>
<template v-else><label>المفتاح<input name="key" required dir="ltr" v-model.trim="key" pattern="[a-z][a-z0-9_]{0,63}"></label>
<label>النوع<select v-model="type"><option v-for="t in ['boolean','number','string','json']" :key="t">{{t}}</option></select></label>
<label v-if="type==='boolean'" class="check"><input type="checkbox" v-model="enabled">تفعيل هذه الميزة</label>
<label v-else>القيمة الافتراضية<textarea v-model="value" :class="{mono:type!=='string'}" dir="auto"/></label>
<label>الاستهداف (JSON)<textarea class="mono" rows="5" v-model="rules" required/></label>
<small>تُطبّق أول قاعدة مطابقة. مثال لقيمة boolean</small><pre>[{"app":"mobile","platform":"android","min":"1.0","percent":25,"value":true}]</pre></template></Dialog>
</template>
