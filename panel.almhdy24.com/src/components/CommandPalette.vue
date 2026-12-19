<script setup lang="ts">
import {computed,nextTick,onBeforeUnmount,onMounted,ref} from 'vue'
import {useRouter} from 'vue-router'
import {data,link,titles,view,paletteOpen,parseList} from '../api'
const router=useRouter(),input=ref<HTMLInputElement>(),dlg=ref<HTMLDialogElement>(),q=ref(''),active=ref(0)
interface Item{id:string;label:string;hint:string;go:()=>unknown}
const pageIds=Object.keys(titles).filter(k=>!['security','recovery'].includes(k))
function recents():string[]{try{return parseList(localStorage.getItem('cloud.recent'))}catch{return[]}}
function remember(id:string){try{localStorage.setItem('cloud.recent',JSON.stringify([id,...recents().filter(x=>x!==id)].slice(0,5)))}catch{/* optional */}}
const all=computed<Item[]>(()=>{
 const items:Item[]=pageIds.map(k=>({id:'p:'+k,label:titles[k],hint:'صفحة',go:()=>router.push(link(k))}))
 if(view.value){
  for(const a of data.value.apps)items.push({id:'a:'+a.slug,label:a.name,hint:'تطبيق',go:()=>router.push(link('apps'))})
  for(const k of data.value.keys)items.push({id:'k:'+k.id,label:k.id+' · '+(k.app||''),hint:'مفتاح',go:()=>router.push(link('keys'))})
 }
 return items
})
const results=computed(()=>{
 const t=q.value.trim().toLowerCase()
 const list:Item[]=t?all.value.filter(i=>i.label.toLowerCase().includes(t)):recents().map(id=>all.value.find(i=>i.id===id)).filter((i):i is Item=>!!i)
 const out=list.slice(0,9)
 if(t.length>=2)out.push({id:'u:'+t,label:'ابحث عن حساب: '+q.value.trim(),hint:'المصادقة',go:()=>router.push(link('auth'))})
 return out
})
function close(){paletteOpen.value=false}
async function pick(i:Item){remember(i.id);close();await i.go()}
function key(e:KeyboardEvent){
 if(e.key==='ArrowDown'){e.preventDefault();active.value=Math.min(active.value+1,results.value.length-1)}
 else if(e.key==='ArrowUp'){e.preventDefault();active.value=Math.max(active.value-1,0)}
 else if(e.key==='Enter'&&results.value[active.value]){e.preventDefault();void pick(results.value[active.value])}
}
function global(e:KeyboardEvent){if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()==='k'){e.preventDefault();paletteOpen.value=!paletteOpen.value}}
onMounted(()=>{document.addEventListener('keydown',global);dlg.value?.showModal();void nextTick(()=>input.value?.focus())})
onBeforeUnmount(()=>document.removeEventListener('keydown',global))
</script>
<template>
<dialog ref="dlg" class="palette" aria-label="بحث شامل" @cancel.prevent="close" @click.self="close">
 <input ref="input" v-model="q" type="search" role="combobox" aria-expanded="true" aria-controls="palette-list" :aria-activedescendant="results[active]?'opt-'+active:undefined" aria-label="ابحث عن صفحة أو تطبيق أو مفتاح أو حساب" placeholder="ابحث عن صفحة أو تطبيق أو مفتاح…" autocomplete="off" @keydown="key" @input="active=0">
 <ul id="palette-list" role="listbox" aria-label="النتائج">
  <li v-for="(r,i) in results" :id="'opt-'+i" :key="r.id" role="option" :aria-selected="i===active" @click="pick(r)" @mousemove="active=i"><span>{{r.label}}</span><small>{{r.hint}}</small></li>
  <li v-if="!results.length" class="none">{{q?'لا نتائج':'اكتب للبحث. اختصار الفتح Ctrl+K'}}</li>
 </ul>
 <button type="button" class="palette-close" @click="close">إغلاق</button>
</dialog>
</template>
