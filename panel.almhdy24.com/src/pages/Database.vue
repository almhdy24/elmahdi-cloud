<script setup lang="ts">
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import {ref,computed} from 'vue'
import {ctx,data,change,refresh,formatBytes,type View} from '../api'
type Doc=View['documents'][number]
const op=ref(''),name=ref(''),json=ref(''),row=ref<Doc>(),q=ref('')
const indexes=ref(''),unique=ref('')
const collection=computed(()=>data.value.collections.find(c=>c.name===ctx.collection))
const keys=(value:string)=>value.split(/[,،]/).map(v=>v.trim()).filter(Boolean)
const schema=computed(()=>data.value.collections.find(c=>c.name===ctx.collection)?.schema_json||'{}')
function choose(collection:string,after=''){ctx.collection=collection;ctx.after=after;return refresh()}
function open(action:string,doc?:Doc){
 op.value=action;row.value=doc
 indexes.value='';unique.value='';name.value=''
 if(action==='schema'&&collection.value){
  name.value=ctx.collection;indexes.value=collection.value.indexes.join(', ');unique.value=collection.value.unique.join(', ')
  json.value=JSON.stringify(JSON.parse(schema.value),null,2);return
 }
 const sample:Record<string,unknown>={string:'',number:0,boolean:false,json:{}}
 json.value=JSON.stringify(action==='collection'?{title:'string',done:'boolean'}:doc?.data??Object.fromEntries(Object.entries(JSON.parse(schema.value)).map(([k,t])=>[k,sample[String(t)]])),null,2)
}
async function submit(){
 if(['schema','collection'].includes(op.value))return change('collection',{name:name.value,schema:JSON.parse(json.value),schema_version:op.value==='schema'?collection.value?.version:0,indexes:keys(indexes.value),unique:keys(unique.value)})
 return change('document',{op:op.value,schema_version:collection.value?.version,id:row.value?.id,revision:row.value?.revision,data:op.value==='delete'?undefined:JSON.parse(json.value)})
}
</script>
<template>
<div class="tools"><bdi dir="ltr">SQLite · {{formatBytes(data.bytes)}}</bdi><button @click="open('collection')">أنشئ Collection</button></div>
<div class="tools"><button v-for="c in data.collections" :key="c.name" :aria-pressed="ctx.collection===c.name" @click="choose(c.name)">{{c.name}}</button></div>
<template v-if="ctx.collection"><details><summary>Schema · v{{collection?.version}}</summary><pre>{{schema}}</pre><button @click="open('schema')">الـ schema والـ indexes</button></details>
<div class="tools"><input type="search" placeholder="بحث في الصفحة الحالية" aria-label="بحث في الـ documents" v-model="q"><button class="primary" @click="open('create')">أضف document</button></div>
<Grid :rows="(data.documents||[]).filter(d=>JSON.stringify(d).toLowerCase().includes(q.toLowerCase()))" :headers="['Data','Owner','Revision']" :cells="d=>[JSON.stringify(d.data),d.subject,d.revision]" v-slot="{row}">
<button @click="open('edit',row)">تعديل</button><button class="danger" @click="open('delete',row)">حذف</button></Grid>
<div class="tools"><button v-if="ctx.after" @click="choose(ctx.collection)">البداية</button><button v-if="data.next" @click="choose(ctx.collection,data.next)">التالي</button></div></template>
<p v-else>{{data.collections.length?'اختر Collection لعرض الـ data.':'أنشئ Collection وحدد أنواع الحقول لتبدأ.'}}</p>
<Dialog v-if="op" :tone="op==='delete'?'danger':'default'" :confirm="op==='delete'?'احذف الـ document نهائياً':op==='collection'?'أنشئ Collection':op==='create'?'أضف الـ document':'احفظ التغييرات'" :title="op==='schema'?'Schema':op==='collection'?'أنشئ Collection':op==='delete'?'حذف الـ document؟':op==='edit'?'تعديل الـ document':'أضف document'" :description="op==='delete'?'الـ document يُحذف نهائياً. الـ Apps اللي تزامن تشوف الحذف (tombstone) لمدة 30 يوم.':undefined" :submit="submit" @close="op=''">
<template v-if="['collection','schema'].includes(op)"><label>الاسم<input name="name" :readonly="op==='schema'" dir="ltr" v-model="name" required></label><small>كل الحقول مطلوبة · string, number, boolean, json</small></template>
<template v-else><pre>{{schema}}</pre><small v-if="op==='create'">تُنشأ هذه الـ data بحساب الخادم.</small></template>
<label>JSON<textarea class="mono" rows="9" v-model="json" :readonly="op==='delete'" required/></label></Dialog>
</template>
