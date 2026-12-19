<script setup lang="ts">
import {useRoute} from 'vue-router'
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import Badge from '../components/ui/Badge.vue'
import Button from '../components/ui/Button.vue'
import Field from '../components/ui/Field.vue'
import InlineBanner from '../components/ui/InlineBanner.vue'
import {ref,computed} from 'vue'
import {p,data,date,change,formatFlagType,parseList} from '../api'
type Entry={key:string;type:string;default:unknown;rules?:unknown[]}
const entries=computed<Entry[]>(()=>parseList<Entry>(p.value.draft))
const query=ref(''),action=ref(''),key=ref(''),type=ref('boolean'),value=ref(''),rules=ref(''),enabled=ref(false),reason=ref(''),revision=ref(0),index=ref(-1)
const filtered=computed(()=>entries.value.filter(e=>e.key.includes(query.value.trim().toLowerCase())))
function open(mode:string,entry?:Entry,v=0){
 action.value=mode;revision.value=v;reason.value=''
 index.value=entry?entries.value.indexOf(entry):-1
 key.value=entry?.key||'';type.value=entry?.type||'boolean';enabled.value=entry?.default===true
 value.value=entry?(entry.type==='string'?String(entry.default):JSON.stringify(entry.default,null,2)):''
 rules.value=JSON.stringify(entry?.rules||[],null,2)
}
const labels:Record<string,string>={gate:'Forced update والصيانة',edit:'تعديل القيمة',add:'أضف قيمة',remove:'حذف القيمة من الـ Draft؟',publish:'Publish للـ Draft؟',rollback:'Rollback لإصدار سابق؟'}
const published=computed<Entry[]>(()=>parseList<Entry>(data.value.published))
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
 if(!versionOk.value)throw Error('اكتب الإصدار بصيغة 1.2.0')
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
<div class="tools"><input v-model="query" type="search" aria-label="بحث في الـ keys" placeholder="بحث في الـ Draft">
<button data-act="flag" @click="open('add')">أضف قيمة</button><button data-act="publish" class="primary" title="لا تغييرات في الـ Draft" :disabled="p.draft===data.published" @click="open('publish')">Publish</button><small v-if="p.draft===data.published" role="status">لا تغييرات للـ Publish</small></div>
<p class="hint">الإصدار المنشور {{p.revision}} · {{p.draft===data.published?'الـ Draft = المنشور':'تغييرات بانتظار Publish'}} · القيم ظاهرة للـ Apps.</p>
<section class="ui-card gate" aria-label="حالة الـ Apps">
<h2 class="ui-card-title">حالة الـ Apps للمستخدمين</h2>
<ul class="rows">
 <li><span>وضع الصيانة</span><Badge :tone="gate.live?'danger':'ok'">{{gate.live?'مفعّل الآن':'متوقف'}}</Badge></li>
 <li><span>أقل إصدار مسموح</span><Badge :tone="gate.liveMin?'warn':'neutral'"><bdi dir="ltr">{{gate.liveMin||'بلا حد'}}</bdi></Badge></li>
</ul>
<InlineBanner v-if="gate.maintenance!==gate.live||gate.min!==gate.liveMin" tone="warn">في الـ Draft تغييرات لم تُنشر. الـ Apps ما تشوفها قبل Publish.</InlineBanner>
<p class="hint">الصيانة تعرض رسالتك داخل الـ App. الحد الأدنى يجبر الإصدارات الأقدم على التحديث. الـ App يقرأ الحقل <code dir="ltr">status</code> من رد <code dir="ltr">/config</code>.</p>
<Button @click="openGate">عدّل الصيانة والـ forced update</Button>
</section>
<Grid :rows="filtered" :headers="['Key','النوع','Default','Rules']" :cells="e=>[e.key,formatFlagType(e.type),JSON.stringify(e.default),e.rules?.length||0]" v-slot="{row}">
<button @click="open('edit',row)">تعديل</button><button class="danger" @click="open('remove',row)">حذف</button></Grid>
<details><summary>القيم المنشورة</summary><pre>{{JSON.stringify(published,null,2)}}</pre></details>
<h2>سجل الـ Publish</h2><Grid :rows="data.history" :headers="['الإصدار','السبب','التوقيت']" :cells="h=>[h.revision,h.reason,date(h.created)]" v-slot="{row}"><button v-if="row.revision!==p.revision" data-act="rollback" @click="open('rollback',undefined,row.revision)">Rollback لهذا الإصدار</button></Grid>
<Dialog v-if="action" :tone="action==='remove'?'danger':'default'" :confirm="action==='publish'?'Publish':action==='rollback'?'Rollback إلى '+revision:action==='remove'?'احذف من الـ Draft':'احفظ الـ Draft'" :title="labels[action]" :submit="save" @close="action=''">
<template v-if="['publish','rollback'].includes(action)">
<p v-if="revision" class="warning">الإصدار {{revision}} يحل محل الـ Draft الحالي.</p>
<label>سبب التغيير<input name="reason" required v-model.trim="reason" maxlength="180"></label></template>
<template v-else-if="action==='gate'">
<label class="check"><input type="checkbox" v-model="gateForm.maintenance">فعّل وضع الصيانة</label>
<Field label="رسالة الصيانة" hint="تظهر داخل الـ App (حتى 300 حرف)"><textarea v-model="gateForm.message" maxlength="300" dir="auto"/></Field>
<Field label="أقل إصدار مسموح" hint="اتركه فاضياً بدون forced update" :error="versionOk?'':'أرقام ونقاط مثل 1.2.0'"><input dir="ltr" inputmode="decimal" v-model.trim="gateForm.min" placeholder="1.2.0"></Field>
<InlineBanner tone="info">يُحفظ في الـ Draft. اعمل Publish ليصل للـ Apps.</InlineBanner></template>
<bdi v-else-if="action==='remove'">{{key}}</bdi>
<template v-else><label>Key<input name="key" required dir="ltr" v-model.trim="key" pattern="[a-z][a-z0-9_]{0,63}"></label>
<label>النوع<select v-model="type"><option v-for="t in ['boolean','number','string','json']" :key="t">{{t}}</option></select></label>
<label v-if="type==='boolean'" class="check"><input type="checkbox" v-model="enabled">فعّل هذا الـ flag</label>
<label v-else>Default<textarea v-model="value" :class="{mono:type!=='string'}" dir="auto"/></label>
<label>Targeting (JSON)<textarea class="mono" rows="5" v-model="rules" required/></label>
<small>أول rule مطابقة تنطبق. مثال لقيمة boolean</small><pre>[{"app":"mobile","platform":"android","min":"1.0","percent":25,"value":true}]</pre></template></Dialog>
</template>
