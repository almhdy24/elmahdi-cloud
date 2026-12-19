<script setup lang="ts">
import {useRoute} from 'vue-router'
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import {ref,computed} from 'vue'
import {p,data,date,change} from '../api'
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
const labels:Record<string,string>={edit:'تعديل القيمة',add:'إضافة قيمة',remove:'حذف القيمة من المسودة؟',publish:'نشر المسودة؟',rollback:'استعادة إصدار سابق ونشره؟'}
async function save(){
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
<Grid :rows="filtered" :headers="['Key','Type','Default','القواعد']" :cells="e=>[e.key,e.type,JSON.stringify(e.default),e.rules?.length||0]" v-slot="{row}">
<button @click="open('edit',row)">تعديل</button><button class="danger" @click="open('remove',row)">حذف</button></Grid>
<details><summary>القيم المنشورة</summary><pre>{{JSON.stringify(JSON.parse(data.published),null,2)}}</pre></details>
<h2>سجل النشر</h2><Grid :rows="data.history" :headers="['الإصدار','السبب','التوقيت']" :cells="h=>[h.revision,h.reason,date(h.created)]" v-slot="{row}"><button v-if="row.revision!==p.revision" data-act="rollback" @click="open('rollback',undefined,row.revision)">Rollback</button></Grid>
<Dialog v-if="action" :tone="action==='remove'?'danger':'default'" :confirm="action==='publish'?'انشر الإصدار':action==='rollback'?'ارجع إلى الإصدار '+revision:action==='remove'?'احذف من المسودة':'احفظ المسودة'" :title="labels[action]" :submit="save" @close="action=''">
<template v-if="['publish','rollback'].includes(action)">
<p v-if="revision" class="warning">سيحلّ الإصدار {{revision}} محل المسودة الحالية.</p>
<label>سبب التغيير<input name="reason" required v-model.trim="reason" maxlength="180"></label></template>
<bdi v-else-if="action==='remove'">{{key}}</bdi>
<template v-else><label>Key<input name="key" required dir="ltr" v-model.trim="key" pattern="[a-z][a-z0-9_]{0,63}"></label>
<label>Type<select v-model="type"><option v-for="t in ['boolean','number','string','json']" :key="t">{{t}}</option></select></label>
<label v-if="type==='boolean'" class="check"><input type="checkbox" v-model="enabled">تفعيل Feature Flag</label>
<label v-else>Default<textarea v-model="value" :class="{mono:type!=='string'}" dir="auto"/></label>
<label>Targeting · JSON<textarea class="mono" rows="5" v-model="rules" required/></label>
<small>تُطبّق أول قاعدة مطابقة. مثال لقيمة boolean</small><pre>[{"app":"mobile","platform":"android","min":"1.0","percent":25,"value":true}]</pre></template></Dialog>
</template>
