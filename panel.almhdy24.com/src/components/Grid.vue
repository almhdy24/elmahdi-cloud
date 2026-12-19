<script setup lang="ts" generic="T">
import {ref} from 'vue'
defineProps<{rows:T[];headers:string[];empty?:string;cells:(row:T)=>unknown[]}>()
// Status words get a dot (shape + word, never colour alone). ID-like columns are monospace with a copy button.
const tones:Record<string,string>={active:'ok',confirmed:'ok',ready:'ok',enabled:'ok',healthy:'ok',delivered:'ok',accepted:'info',public:'info',failed:'bad',bounced:'bad',complained:'bad',limited:'warn',queued:'warn',pending:'warn',unconfirmed:'warn',suspended:'warn',processing:'warn',disabled:'off',paused:'off',revoked:'off',withdrawn:'off',deleted:'off',expired:'off'}
const tone=(cell:unknown)=>typeof cell==='string'?tones[cell.toLowerCase()]:undefined
const idLike=(h:string)=>/\bID$|^ID\b|Key|Revision|fingerprint|Version|Scope|Digest|Origin|Package|Code/i.test(h)
const copied=ref(-1)
async function copy(text:unknown,key:number){
 try{await navigator.clipboard.writeText(String(text));copied.value=key;setTimeout(()=>{if(copied.value===key)copied.value=-1},1500)}catch{copied.value=-1}
}
</script>
<template><div class="scroll" v-if="rows.length"><table><thead><tr><th v-for="h in headers" :key="h" scope="col">{{h}}</th><th v-if="$slots.default" scope="col" aria-label="Actions"></th></tr></thead>
<tbody><tr v-for="(row,i) in rows" :key="i"><td v-for="(cell,j) in cells(row)" :key="j" :data-label="headers[j]" :class="{mono:idLike(headers[j])}">
<bdi v-if="tone(cell)" class="status"><i class="status-dot" :data-tone="tone(cell)" aria-hidden="true"></i>{{cell}}</bdi>
<bdi v-else>{{cell??'—'}}</bdi><button v-if="idLike(headers[j])&&cell" type="button" class="copy-mini" :aria-label="'Copy '+headers[j]" @click="copy(cell,i*100+j)">{{copied===i*100+j?'Copied':'Copy'}}</button></td>
<td v-if="$slots.default" data-label=""><slot :row="row" :index="i"/></td></tr></tbody></table></div>
<div v-else class="ui-empty"><p>{{empty||'No data yet.'}}</p><div v-if="$slots.empty" class="ui-empty-action"><slot name="empty"/></div></div></template>
