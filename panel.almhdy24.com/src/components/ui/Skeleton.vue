<script setup lang="ts">
// Placeholder with the final height so the layout does not jump. Announced once as loading.
withDefaults(defineProps<{lines?:number;height?:string}>(),{lines:3})
</script>
<template><div class="ui-skeleton" role="status" aria-label="جارٍ التحميل"><i v-for="n in lines" :key="n" :style="{blockSize:height,inlineSize:n===lines&&lines>1?'60%':undefined}"/></div></template>
