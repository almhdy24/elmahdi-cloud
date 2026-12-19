<script setup lang="ts">
// Non-modal-form container for pickers and lists: a bottom sheet on phones, a centred panel on desktop.
// Use Dialog for anything that submits. Escape and the close button both close; focus returns to the opener.
import {onMounted,onBeforeUnmount,ref} from 'vue'
defineProps<{title:string}>()
const emit=defineEmits<{close:[]}>()
const el=ref<HTMLDialogElement>();let opener:HTMLElement|null=null
onMounted(()=>{opener=document.activeElement as HTMLElement|null;el.value?.showModal()})
onBeforeUnmount(()=>{opener?.focus?.()})
</script>
<template><dialog ref="el" class="ui-sheet" :aria-label="title" @cancel.prevent="emit('close')" @click.self="emit('close')"><div class="ui-sheet-head"><h2>{{title}}</h2><button type="button" class="ui-btn ui-btn-quiet" aria-label="إغلاق" @click="emit('close')"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button></div><slot/></dialog></template>
