<script setup lang="ts">
import Icon from './Icon.vue'
defineProps<{tone?:'info'|'warn'|'danger'|'ok'}>()
</script>
<template><div class="ui-banner" :data-tone="tone||'info'" :role="tone==='danger'?'alert':'status'"><Icon :name="tone==='danger'?'danger':tone==='warn'?'alert':tone==='ok'?'check':'info'"/><div><slot/></div><slot name="action"/></div></template>
