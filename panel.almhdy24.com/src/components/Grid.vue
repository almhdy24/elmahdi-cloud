<script setup lang="ts" generic="T">
defineProps<{rows:T[];headers:string[];empty?:string;cells:(row:T)=>unknown[]}>()
</script>
<template><div class="scroll" v-if="rows.length"><table><thead><tr><th v-for="h in headers" :key="h">{{h}}</th><th v-if="$slots.default" aria-label="الإجراءات"></th></tr></thead>
<tbody><tr v-for="(row,i) in rows" :key="i"><td v-for="(cell,j) in cells(row)" :key="j" :data-label="headers[j]"><bdi>{{cell??'—'}}</bdi></td><td v-if="$slots.default" data-label=""><slot :row="row" :index="i"/></td></tr></tbody></table></div>
<div v-else class="ui-empty"><p>{{empty||'لا توجد بيانات بعد.'}}</p><div v-if="$slots.empty" class="ui-empty-action"><slot name="empty"/></div></div></template>
