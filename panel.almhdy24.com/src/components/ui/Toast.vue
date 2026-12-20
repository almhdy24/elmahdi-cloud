<script setup lang="ts">
import {toast,toastTone,toastAction,dismissToast} from '../../api'
import Icon from './Icon.vue'
function act(){const a=toastAction.value;dismissToast();if(a)void a.run()}
</script>
<template><div class="ui-toast-region" role="status" aria-live="polite" aria-atomic="true"><div v-if="toast" id="notice" class="ui-toast" :data-tone="toastTone" :role="toastTone==='danger'?'alert':undefined"><Icon :name="toastTone==='danger'?'danger':'check'"/><span class="ui-toast-text">{{toast}}</span><button v-if="toastAction" type="button" class="ui-toast-action" @click="act">{{toastAction.label}}</button></div></div></template>
