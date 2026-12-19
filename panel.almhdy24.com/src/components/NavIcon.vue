<script setup lang="ts">
defineProps<{name:string}>()
const paths:Record<string,string>={
 overview:'M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h7v7h-7z',
 config:'M4 6h5m4 0h7M4 12h11m4 0h1M4 18h2m4 0h10M9 4v4m6 2v4M6 16v4',
 auth:'M16 21v-2a5 5 0 0 0-5-5H8a5 5 0 0 0-5 5v2M13 7a4 4 0 1 1-8 0 4 4 0 1 1 8 0M17 5a4 4 0 0 1 0 7m1 3q3 1 3 6',
 database:'M4 6a8 3 0 1 0 16 0 8 3 0 1 0-16 0v12a8 3 0 0 0 16 0V6M4 12a8 3 0 0 0 16 0',
 storage:'M3 5h7l2 3h9v12H3zM3 11h18',
 licenses:'M5 4h14v16H5zM8 9h8m-8 4h4m1 3 2 2 3-4',
 notifications:'M4 17h16l-2-3V9a6 6 0 0 0-12 0v5zM10 20q2 2 4 0',
 email:'M3 5h18v14H3zM3 6l9 7 9-7',
 analytics:'M3 3v18h18M8 17v-5m5 5V5m5 12V9',
 ai:'M7 4h10v16H7zM4 8h3m-3 4h3m-3 4h3m10-8h3m-3 4h3m-3 4h3M10 9h4v6h-4z',
 apps:'M3 4h13v4M3 4v12h6m-3 4h3m3-9h9v10h-9z',
 keys:'M14 10a5 5 0 1 0-2-2L3 17v4h4v-3h3v-3zM17 6h.1',
 providers:'M8 3v5m8-5v5M5 8h14v3a7 7 0 0 1-14 0zM12 18v3',
 activity:'M2 12h5l3-8 4 16 3-8h5',
 usage:'M3 15l3-10h12l3 10v5H3zM3 15h18m-5 2.5h2',
 more:'M4 6h16M4 12h16M4 18h16',
 settings:'M12 3l8 5v8l-8 5-8-5V8zM15 12a3 3 0 1 0-6 0 3 3 0 1 0 6 0'
}
</script>
<template><svg aria-hidden="true" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor"><path :d="paths[name]"/></svg></template>
