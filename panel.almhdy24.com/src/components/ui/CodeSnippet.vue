<script setup lang="ts">
// Monospace block with a language label and a copy button. Use for endpoints, webhook URLs and SDK examples.
import {ref} from 'vue'
const props=defineProps<{code:string;lang?:string;label?:string}>()
const state=ref('')
async function copy(){
 try{await navigator.clipboard.writeText(props.code);state.value='تم النسخ'}
 catch{state.value='تعذّر النسخ تلقائياً، حدّد النص وانسخه'}
 setTimeout(()=>{state.value=''},2500)
}
</script>
<template><figure class="snippet-box"><figcaption><span class="lang" dir="ltr">{{lang||'text'}}</span><span v-if="label">{{label}}</span><button type="button" @click="copy">نسخ</button></figcaption>
<pre tabindex="0" dir="ltr" :aria-label="label||lang||'مثال'">{{code}}</pre><small role="status">{{state}}</small></figure></template>
