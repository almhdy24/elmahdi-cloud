<script setup lang="ts">
import {toast,toastTone} from '../../api'
import Icon from './Icon.vue'
</script>
<template><div v-if="toast" id="notice" class="ui-toast" :data-tone="toastTone" role="status" aria-live="polite"><Icon :name="toastTone==='danger'?'danger':'check'"/>{{toast}}</div></template>
