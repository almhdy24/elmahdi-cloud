<script setup lang="ts">
import {ref} from 'vue'
import {date,describeAction,relTime} from '../api'
defineProps<{rows:{action:string;created:number}[]}>()
const open=ref(-1)
</script>
<template>
<ul v-if="rows.length" class="rows">
 <li v-for="(a,i) in rows" :key="i">
  <small v-if="describeAction(a.action)===a.action" class="mono" dir="ltr">{{a.action}}</small>
  <span v-else>{{describeAction(a.action)}}</span>
  <button type="button" class="time-btn" :title="date(a.created)" :aria-label="date(a.created)" @click="open=open===i?-1:i"><time :datetime="new Date(a.created*1000).toISOString()">{{open===i?date(a.created):relTime(a.created)}}</time></button>
 </li>
</ul>
<p v-else>لا نشاط بعد.</p>
</template>
