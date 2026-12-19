<script setup lang="ts">
defineProps<{title?:string;tone?:'danger'|'warn'}>()
</script>
<template><section class="ui-card" :data-tone="tone"><h2 v-if="title" class="ui-card-title">{{title}}</h2><slot/></section></template>
