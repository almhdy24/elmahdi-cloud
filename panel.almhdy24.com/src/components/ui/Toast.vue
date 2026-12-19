<script setup lang="ts">
import {toast,toastTone} from '../../api'
import Icon from './Icon.vue'
</script>
<template><div class="ui-toast-region" role="status" aria-live="polite" aria-atomic="true"><div v-if="toast" id="notice" class="ui-toast" :data-tone="toastTone" :role="toastTone==='danger'?'alert':undefined"><Icon :name="toastTone==='danger'?'danger':'check'"/>{{toast}}</div></div></template>
