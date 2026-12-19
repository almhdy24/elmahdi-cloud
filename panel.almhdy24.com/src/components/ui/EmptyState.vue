<script setup lang="ts">
// Always give the owner a next step: put a Button or RouterLink in the default slot.
defineProps<{title:string;text?:string;icon?:string}>()
import Icon from './Icon.vue'
</script>
<template><div class="ui-empty"><Icon :name="icon||'empty'" :size="28"/><h3>{{title}}</h3><p v-if="text">{{text}}</p><div class="ui-empty-action"><slot/></div></div></template>
