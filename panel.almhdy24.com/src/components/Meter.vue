<script setup lang="ts">
import {computed} from 'vue'
const props=withDefaults(defineProps<{label:string;percent:number;warn?:number;crit?:number}>(),{warn:80,crit:95})
const level=computed(()=>props.percent>=props.crit?'critical':props.percent>=props.warn?'warn':'ok')
const value=computed(()=>Math.min(100,Math.max(0,props.percent)))
</script>
<template>
<div class="meter" :data-level="level">
 <small>{{level==='critical'?'Critical':level==='warn'?'Warning':'Normal'}} · <bdi>{{Math.round(percent)}}%</bdi></small>
 <progress :aria-label="label" role="progressbar" :value="value" :aria-valuenow="value" max="100"/>
</div>
</template>
