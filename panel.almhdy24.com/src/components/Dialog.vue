<script setup lang="ts">
import {onMounted,ref,onBeforeUnmount} from 'vue'
import {busy,error} from '../api'
const props=defineProps<{title:string;submit?:(password:string)=>Promise<unknown>;confirm?:string;password?:boolean;wide?:boolean}>()
const emit=defineEmits<{close:[]}>()
const dialog=ref<HTMLDialogElement>(),passwordText=ref('')
onMounted(()=>{error.value='';dialog.value?.showModal()})
onBeforeUnmount(()=>{passwordText.value=''})
function close(){if(!busy.value){error.value='';emit('close')}}
async function send(){if(busy.value||!props.submit)return;await props.submit(passwordText.value);emit('close')}
</script>
<template><dialog ref="dialog" :class="{wide}" :aria-label="title" @cancel.prevent="close">
<form id="editor" @submit.prevent="send"><h2>{{title}}</h2><slot/>
<label v-if="password">كلمة مرور المالك<input required type="password" autocomplete="current-password" v-model="passwordText" name="password" dir="ltr"></label>
<p role="alert" class="error-text">{{error}}</p>
<div class="actions"><button v-if="submit" id="save" class="primary" :disabled="busy">{{busy?'جارٍ التنفيذ…':confirm||'حفظ'}}</button>
<button type="button" data-act="close" @click="close">{{submit?'إلغاء':'إغلاق'}}</button></div></form></dialog></template>
