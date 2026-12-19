<script setup lang="ts">
// Small local icon set. Decorative unless `label` is given.
defineProps<{name:string;size?:number;label?:string}>()
const paths:Record<string,string>={
 check:'M5 12l5 5 9-10',x:'M6 6l12 12M18 6L6 18',alert:'M12 4l9 16H3zM12 10v4m0 3h.01',
 info:'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zM12 11v5m0-8h.01',danger:'M8 3h8l5 5v8l-5 5H8l-5-5V8zM12 8v5m0 3h.01',
 copy:'M8 8h11v12H8zM5 16V4h11',plus:'M12 5v14M5 12h14',refresh:'M20 11a8 8 0 1 0-2 6m2 3v-6h-6',
 chevron:'M6 9l6 6 6-6',search:'M11 4a7 7 0 1 0 0 14 7 7 0 0 0 0-14zM20 20l-4-4',
 user:'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4 21a8 8 0 0 1 16 0',empty:'M4 8l8-4 8 4v8l-8 4-8-4zM4 8l8 4 8-4M12 12v8',
 forward:'M9 6l6 6-6 6',shield:'M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z',clock:'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zM12 7v5l3 2',key:'M14 10a5 5 0 1 0-2-2L3 17v4h4v-3h3v-3z',layers:'M12 3l9 5-9 5-9-5zM3 13l9 5 9-5',archive:'M3 5h18v4H3zM5 9v10h14V9M10 13h4',box:'M4 8l8-4 8 4v8l-8 4-8-4zM4 8l8 4 8-4M12 12v8','check-circle':'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zM8 12l3 3 5-6',lock:'M6 11h12v9H6zM8 11V8a4 4 0 0 1 8 0v3',code:'M9 8l-5 4 5 4M15 8l5 4-5 4M13 6l-2 12'
}
</script>
<template><svg :width="size||18" :height="size||18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" :aria-hidden="label?undefined:'true'" :role="label?'img':undefined" :aria-label="label"><path :d="paths[name]||paths.info"/></svg></template>
