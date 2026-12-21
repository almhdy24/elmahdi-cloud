<script setup lang="ts">
import {useSheetFocus} from '../useSheetFocus'
// Non-modal-form container for pickers and lists: a bottom sheet on phones, a centred panel on desktop.
// Use Dialog for anything that submits. Escape and the close button both close; focus returns to the opener.
import {onMounted,onBeforeUnmount,ref} from 'vue'
defineProps<{title:string}>()
const emit=defineEmits<{close:[]}>()
const el=ref<HTMLDialogElement>();let opener:HTMLElement|null=null
useSheetFocus(el)
onMounted(()=>{opener=document.activeElement as HTMLElement|null;el.value?.showModal()})
onBeforeUnmount(()=>{opener?.focus?.()})
</script>
<template><dialog ref="el" class="ui-sheet" :aria-label="title" @cancel.prevent="emit('close')" @click.self="emit('close')"><div class="ui-sheet-head"><h2 dir="auto">{{title}}</h2><button type="button" class="ui-btn ui-btn-quiet" aria-label="Close" @click="emit('close')"><svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg></button></div><slot/></dialog></template>
