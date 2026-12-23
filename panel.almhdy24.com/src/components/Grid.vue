<script setup lang="ts" generic="T">
import {computed,ref,onMounted,onBeforeUnmount} from 'vue'
import {inform} from '../api'
// `inline` keeps row actions visible instead of folding them into the three-dots menu.
type ColumnType = 'text'|'number'|'status'|'id'|'code'
const props=defineProps<{
 rows:T[]; headers:string[]; empty?:string; cells:(row:T)=>unknown[]; inline?:boolean; secondary?:string[]
 columnTypes?:ColumnType[]; rowKey?:(row:T)=>string|number; rowLabel?:(row:T)=>string
 // Compact phone layouts keep the same cells and controls as the desktop table.
 mobileLayout?:'summary'|'inline'
 density?:'comfortable'|'compact'; filtered?:boolean
}>()
const rowId=(row:T,i:number)=>props.rowKey?.(row)??i
const expanded=ref(new Set<string|number>())
function toggle(id:string|number){
 if(expanded.value.has(id))expanded.value.delete(id)
 else expanded.value.add(id)
}
// Status words get a dot (shape + word, never colour alone). ID-like columns are monospace with a copy button.
const tones:Record<string,string>={active:'ok',confirmed:'ok',ready:'ok',enabled:'ok',healthy:'ok',delivered:'ok',accepted:'info',public:'info',failed:'bad',bounced:'bad',complained:'bad',limited:'warn',queued:'warn',pending:'warn',unconfirmed:'warn',suspended:'warn',processing:'warn',disabled:'off','not configured':'off',paused:'off',revoked:'off',withdrawn:'off',deleted:'off',expired:'off',reset:'off',sending:'warn',sent:'ok',cancelled:'off','in use':'ok','never used':'warn',idle:'warn'}
const tone=(cell:unknown)=>typeof cell==='string'?tones[cell.toLowerCase()]:undefined
// Only status-like columns get a chip: a config key or a name that happens to read "enabled" stays plain text.
const isStatus=(h:string)=>/status|state|verified|trial/i.test(h)
const idLike=(h:string)=>/\bID$|^ID\b|Key|Revision|fingerprint|Version|Digest|Origin|Package|Code/i.test(h)
// Explicit types win over the legacy heading heuristics. Only IDs offer copy.
const columns=computed(()=>props.headers.map((h,i)=>props.columnTypes?.[i]??(isStatus(h)?'status':idLike(h)?'id':/^(count|requests|errors|attempts|size|used|limit|installations|backups|max tokens|unique installations)$/i.test(h)?'number':'text')))
const copied=ref(-1)
function place(e:Event){
 const d=e.currentTarget as HTMLDetailsElement
 if(!d.open)return
 const s=d.querySelector('summary')!.getBoundingClientRect(),m=d.querySelector('div') as HTMLElement
 m.style.position='fixed';m.style.insetInlineEnd='auto';m.style.left='auto'
 m.style.right=Math.max(8,window.innerWidth-s.right)+'px'
 const h=m.offsetHeight
 m.style.top=(s.bottom+h>window.innerHeight-8?Math.max(8,s.top-h):s.bottom)+'px'
}
function closeMenus(e:Event){document.querySelectorAll('details.row-menu[open]').forEach(d=>{if(!d.contains(e.target as Node))d.removeAttribute('open')})}
const closeAll=()=>document.querySelectorAll('details.row-menu[open]').forEach(d=>d.removeAttribute('open'))
onMounted(()=>{document.addEventListener('click',closeMenus);window.addEventListener('scroll',closeAll,true)})
onBeforeUnmount(()=>{document.removeEventListener('click',closeMenus);window.removeEventListener('scroll',closeAll,true)})
async function copy(text:unknown,key:number){
 try{await navigator.clipboard.writeText(String(text));copied.value=key;inform('Copied to clipboard.');setTimeout(()=>{if(copied.value===key)copied.value=-1},1500)}catch{copied.value=-1}
}
</script>
<template><div class="scroll" :data-mobile="mobileLayout" :data-density="density" v-if="rows.length"><table><thead><tr><th v-for="(h,j) in headers" :class="{numeric:columns[j]==='number'}" :key="h" scope="col">{{h}}</th><th v-if="$slots.default" scope="col" aria-label="Actions"></th></tr></thead>
<tbody><tr v-for="(row,i) in rows" :key="rowId(row,i)" :class="{expanded:expanded.has(rowId(row,i))}">
<td v-for="(cell,j) in cells(row)" :key="j" :data-label="headers[j]" :class="{'mobile-status':mobileLayout&&columns[j]==='status','mobile-empty':mobileLayout&&cell==='—',mono:columns[j]==='id'||columns[j]==='code',numeric:columns[j]==='number',secondary:secondary?.includes(headers[j])}">
<bdi v-if="columns[j]==='status'&&tone(cell)" class="status" :data-tone="tone(cell)"><i class="status-dot" :data-tone="tone(cell)" aria-hidden="true"></i>{{cell}}</bdi>
<bdi v-else dir="auto">{{cell??'—'}}</bdi><button v-if="columns[j]==='id'&&cell" type="button" class="copy-mini" :aria-label="'Copy '+headers[j]" @click="copy(cell,i*100+j)">{{copied===i*100+j?'Copied':'Copy'}}</button>
<small v-if="j===0&&$slots.mobileMeta" class="mobile-meta"><slot name="mobileMeta" :row="row"/></small></td>
<td v-if="$slots.default||secondary?.length" data-label="" class="row-actions" :class="{'details-only':!$slots.default}">
<button v-if="secondary?.length" class="row-details" type="button" :aria-expanded="expanded.has(rowId(row,i))" @click="toggle(rowId(row,i))">{{expanded.has(rowId(row,i))?'Hide details':'Details'}}</button>
<template v-if="$slots.default"><slot v-if="inline" :row="row" :index="i"/><details v-else class="row-menu" @toggle="place" @keydown.esc="($event.currentTarget as HTMLDetailsElement).open=false"><summary :aria-label="rowLabel?.(row)?'Actions for '+rowLabel(row):'Row actions'" title="Row actions"><svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor" aria-hidden="true"><circle cx="12" cy="5" r="1.8"/><circle cx="12" cy="12" r="1.8"/><circle cx="12" cy="19" r="1.8"/></svg></summary><div @click="($event.currentTarget as HTMLElement).parentElement?.removeAttribute('open')"><slot :row="row" :index="i"/></div></details></template></td></tr></tbody></table></div>
<div v-else class="ui-empty compact"><p>{{filtered?'No matches. Try a different filter.':empty||'No data yet.'}}</p><div v-if="$slots.empty" class="ui-empty-action"><slot name="empty"/></div></div></template>
