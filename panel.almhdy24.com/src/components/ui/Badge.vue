<script setup lang="ts">
// Status is always text plus a shape marker, never colour alone.
defineProps<{tone?:'ok'|'warn'|'danger'|'info'|'neutral'}>()
</script>
<template><span class="ui-badge" :data-tone="tone||'neutral'"><i aria-hidden="true"/><slot/></span></template>
