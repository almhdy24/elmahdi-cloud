<script setup lang="ts">
import PageAction from "../components/PageAction.vue"
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import {ref,computed} from 'vue'
import {ctx,data,change,parseJsonField,refresh,formatBytes,type View} from '../api'
type Doc=View['documents'][number]
const op=ref(''),name=ref(''),json=ref(''),row=ref<Doc>(),q=ref('')
const indexes=ref(''),unique=ref('')
const collection=computed(()=>data.value.collections.find(c=>c.name===ctx.collection))
const keys=(value:string)=>value.split(/[,\u060C]/).map(v=>v.trim()).filter(Boolean)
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
 if(['schema','collection'].includes(op.value))return change('collection',{name:name.value,schema:parseJsonField(json.value,'Schema'),schema_version:op.value==='schema'?collection.value?.version:0,indexes:keys(indexes.value),unique:keys(unique.value)})
 return change('document',{op:op.value,schema_version:collection.value?.version,id:row.value?.id,revision:row.value?.revision,data:op.value==='delete'?undefined:parseJsonField(json.value,'Document')})
}
</script>
<template>
<div class="tools"><span>SQLite · {{formatBytes(data.bytes)}}</span><button @click="open('collection')">Create collection</button></div>
<div class="tools"><button v-for="c in data.collections" :key="c.name" :aria-pressed="ctx.collection===c.name" @click="choose(c.name)">{{c.name}}</button></div>
<template v-if="ctx.collection"><details><summary>Schema · v{{collection?.version}}</summary><pre>{{schema}}</pre><button @click="open('schema')">Schema and indexes</button></details>
<div class="tools"><input type="search" placeholder="Search this page" aria-label="Search documents" v-model="q"><PageAction><button class="primary" @click="open('create')">Add document</button></PageAction></div>
<Grid :rows="(data.documents||[]).filter(d=>JSON.stringify(d).toLowerCase().includes(q.toLowerCase()))" :headers="['Data','Owner','Revision']" :cells="d=>[JSON.stringify(d.data),d.subject,d.revision]" v-slot="{row}">
<button @click="open('edit',row)">Edit</button><button class="danger" @click="open('delete',row)">Delete</button></Grid>
<div class="tools"><button v-if="ctx.after" @click="choose(ctx.collection)">First page</button><button v-if="data.next" @click="choose(ctx.collection,data.next)">Next</button></div></template>
<p v-else>{{data.collections.length?'Select a collection to view its data.':'No collections yet. Create a collection and choose its field types to start.'}}</p>
<Dialog v-if="op" :tone="op==='delete'?'danger':'default'" :confirm="op==='delete'?'Delete document permanently':op==='collection'?'Create collection':op==='create'?'Add document':'Save changes'" :title="op==='schema'?'Schema':op==='collection'?'Create collection':op==='delete'?'Delete document?':op==='edit'?'Edit document':'Add document'" :description="op==='delete'?'The document is deleted permanently. Syncing apps see the deletion (tombstone) for 30 days.':undefined" :submit="submit" @close="op=''">
<template v-if="['collection','schema'].includes(op)"><label>Name<input name="name" :readonly="op==='schema'" dir="ltr" v-model="name" required></label><small>All fields are required · string, number, boolean, json</small></template>
<template v-else><pre>{{schema}}</pre><small v-if="op==='create'">This data is created under the server account.</small></template>
<label>JSON<textarea class="mono" rows="9" v-model="json" :readonly="op==='delete'" required/></label></Dialog>
</template>
