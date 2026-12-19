<script setup lang="ts">
import {ref} from 'vue'
import Button from './ui/Button.vue'
const props=defineProps<{code:string;label:string}>()
const state=ref('')
async function copy(){
 try{await navigator.clipboard.writeText(props.code);state.value='Copied'}
 catch{state.value='Could not copy automatically. Select the text and copy it.'}
}
</script>
<template><div class="codeblock"><pre tabindex="0" :aria-label="label">{{code}}</pre><Button @click="copy">Copy example</Button><small role="status">{{state}}</small></div></template>
