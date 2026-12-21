<script setup lang="ts">
import {useSheetFocus} from './useSheetFocus'
import ErrorChip from './ErrorChip.vue'
import {computed,onMounted,ref,onBeforeUnmount,nextTick} from 'vue'
import {busy,error,errorCode,dialogCount,sessionLost} from '../api'
const props=defineProps<{title:string;submit?:(password:string)=>Promise<unknown>;confirm?:string;password?:boolean;wide?:boolean;tone?:"default"|"danger";typed?:string;description?:string}>()
const emit=defineEmits<{close:[]}>()
const dialog=ref<HTMLDialogElement>(),passwordText=ref('')
useSheetFocus(dialog)
let opener:HTMLElement|null=null
const match=ref('')
const ready=computed(()=>!props.typed||match.value.trim()===props.typed)
const verb=computed(()=>props.confirm||(props.tone==='danger'?props.title.split(/\s+/)[0]:'Save'))
onMounted(()=>{
 opener=document.activeElement as HTMLElement|null
 dialogCount.value++
 if(import.meta.env.DEV&&props.tone==='danger'&&!props.confirm)console.warn('Danger dialog needs a confirm label')
 error.value='';dialog.value?.showModal()})
onBeforeUnmount(()=>{dialogCount.value--;passwordText.value='';const back=opener;opener=null;if(back&&back.isConnected)nextTick(()=>back.focus?.())})
function close(){if(!busy.value){error.value='';emit('close')}}
// A failed submit keeps the dialog open and shows the error (run() sets it). The password is cleared so a wrong one is retyped, not resent.
async function send(){
 if(busy.value||!ready.value||!props.submit)return
 try{await props.submit(passwordText.value)}
 catch{if(props.password){passwordText.value='';await nextTick();dialog.value?.querySelector<HTMLInputElement>('input[name=password]')?.focus()}return}
 emit('close')
}
</script>
<template><dialog ref="dialog" :class="{wide,destructive:tone==='danger'}"  :aria-label="title" @cancel.prevent="close">
<form id="editor" @submit.prevent="send"><h2>{{title}}</h2><p v-if="description" class="hint">{{description}}</p><slot/>
<label v-if="typed"><span>Type <code>{{typed}}</code> to confirm</span><input dir="ltr" autocomplete="off" required v-model="match"></label>
<label v-if="password">Owner password<input required type="password" autocomplete="current-password" v-model="passwordText" name="password" dir="ltr"></label>
<p role="alert" class="error-text" v-if="error&&!sessionLost">{{error}} <ErrorChip/></p>
<div class="actions"><button v-if="submit" id="save" :class="tone==='danger'?'danger-action':'primary'" :disabled="busy||!ready" >{{busy?'Working…':verb}}</button>
<button type="button" data-act="close" @click="close">{{submit?'Cancel':'Close'}}</button></div></form></dialog></template>
