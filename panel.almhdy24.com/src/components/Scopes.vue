<script setup lang="ts">
defineProps<{options:string[]}>()
const scopes=defineModel<string[]>({required:true})
</script>
<template><fieldset><legend>Scopes</legend><div class="split" dir="ltr">
<label v-for="s in options" :key="s" class="check"><input type="checkbox" v-model="scopes" :value="s">{{s}}</label>
</div><p v-if="!options.length" dir="rtl">لا توجد صلاحيات متاحة لهذا النوع.</p></fieldset></template>
