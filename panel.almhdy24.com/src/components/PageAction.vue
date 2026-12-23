<script setup lang="ts">
// Keep the action inline when rendering a page without the browser shell.
const inline = import.meta.env.SSR
</script>
<template>
 <Teleport defer to="#page-action" :disabled="inline"><slot/></Teleport>
</template>
