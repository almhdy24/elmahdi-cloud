<script setup lang="ts">
import {ref} from 'vue'
const props=defineProps<{value:string;label:string;message?:string}>()
const field=ref<HTMLTextAreaElement>(),feedback=ref('')
async function copy(text:string){
 if(field.value)field.value.value=text
 try{await navigator.clipboard.writeText(text);feedback.value='تم النسخ'}
 catch{
  if(field.value){field.value.value=text;field.value.focus();field.value.select()}
  feedback.value='تعذّر النسخ تلقائياً، انسخ النص المحدد'
 }
}
</script>
<template>
<textarea class="mono" ref="field" readonly :aria-label="label" :value="value" rows="2"/>
<button type="button" @click="copy(value)">{{label}}</button>
<button v-if="message" type="button" @click="copy(message)">نسخ كرسالة</button>
<p role="status">{{feedback}}</p>
</template>
