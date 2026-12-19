<script setup lang="ts" generic="T">
import {ref} from 'vue'
defineProps<{rows:T[];headers:string[];empty?:string;cells:(row:T)=>unknown[]}>()
// Status words get a dot (shape + word, never colour alone). ID-like columns are monospace with a copy button.
const tones:Record<string,string>={'نشط':'ok','مؤكد':'ok','جاهز':'ok','مفعّلة':'ok','مفعّل':'ok','delivered':'ok','accepted':'info','failed':'bad','bounced':'bad','complained':'bad','limited':'warn','queued':'warn','سليم':'ok','عام':'info','متوقف':'off','معلّق':'warn','غير مؤكد':'warn','قيد المعالجة':'warn','فشل':'bad','ملغى':'off','مسحوب':'off','محذوف':'off'}
const tone=(cell:unknown)=>typeof cell==='string'?tones[cell]:undefined
const idLike=(h:string)=>/معرّف|المفتاح|البصمة|الإصدار|^ID$|^الـ ID$|Key|Revision|fingerprint|License ID/i.test(h)
const copied=ref(-1)
async function copy(text:unknown,key:number){
 try{await navigator.clipboard.writeText(String(text));copied.value=key;setTimeout(()=>{if(copied.value===key)copied.value=-1},1500)}catch{copied.value=-1}
}
</script>
<template><div class="scroll" v-if="rows.length"><table><thead><tr><th v-for="h in headers" :key="h" scope="col">{{h}}</th><th v-if="$slots.default" scope="col" aria-label="الإجراءات"></th></tr></thead>
<tbody><tr v-for="(row,i) in rows" :key="i"><td v-for="(cell,j) in cells(row)" :key="j" :data-label="headers[j]" :class="{mono:idLike(headers[j])}">
<bdi v-if="tone(cell)" class="status"><i class="status-dot" :data-tone="tone(cell)" aria-hidden="true"></i>{{cell}}</bdi>
<bdi v-else>{{cell??'—'}}</bdi><button v-if="idLike(headers[j])&&cell" type="button" class="copy-mini" :aria-label="'نسخ '+headers[j]" @click="copy(cell,i*100+j)">{{copied===i*100+j?'تم':'نسخ'}}</button></td>
<td v-if="$slots.default" data-label=""><slot :row="row" :index="i"/></td></tr></tbody></table></div>
<div v-else class="ui-empty"><p>{{empty||'لا توجد بيانات بعد.'}}</p><div v-if="$slots.empty" class="ui-empty-action"><slot name="empty"/></div></div></template>
