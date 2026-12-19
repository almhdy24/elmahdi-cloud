<script setup lang="ts">
import {date,describeAction} from '../api'
defineProps<{rows:{action:string;created:number}[]}>()
</script>
<template>
<ul v-if="rows.length" class="rows">
 <li v-for="(a,i) in rows" :key="i">
  <small v-if="describeAction(a.action)===a.action" dir="ltr">{{a.action}}</small>
  <span v-else>{{describeAction(a.action)}}</span>
  <time>{{date(a.created)}}</time>
 </li>
</ul>
<p v-else>لا نشاط بعد.</p>
</template>
