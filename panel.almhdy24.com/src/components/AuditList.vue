<script setup lang="ts">
import {ref} from 'vue'
import {date,describeAction,isoTime,relTime,tzLabel} from '../api'
defineProps<{rows:{action:string;created:number}[]}>()
const open=ref(-1)
</script>
<template>
<ul v-if="rows.length" class="rows">
 <li v-for="(a,i) in rows" :key="i">
  <small v-if="describeAction(a.action)===a.action" class="mono" dir="ltr">{{a.action}}</small>
  <span v-else>{{describeAction(a.action)}}</span>
  <button type="button" class="time-btn" :title="date(a.created)+' ('+tzLabel+')'" :aria-label="date(a.created)+' ('+tzLabel+')'" @click="open=open===i?-1:i"><time :datetime="isoTime(a.created)">{{open===i?date(a.created)+' ('+tzLabel+')':relTime(a.created)}}</time></button><code v-if="open===i" class="iso">{{isoTime(a.created)}}</code>
 </li>
</ul>
<p v-else>No activity yet.</p>
</template>
