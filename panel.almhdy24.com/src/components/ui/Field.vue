<script setup lang="ts">
// Wraps one control. The slot control gets the label by nesting; hint and error are linked by aria-describedby ids the parent may set.
defineProps<{label:string;hint?:string;error?:string}>()
</script>
<template><label class="ui-field" :data-invalid="error?'true':undefined"><span class="ui-field-label">{{label}}</span><slot/><small v-if="hint&&!error" class="ui-field-hint">{{hint}}</small><small v-if="error" class="ui-field-error" role="alert">{{error}}</small></label></template>
