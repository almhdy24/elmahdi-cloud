<script setup lang="ts">
import {ref} from 'vue'
import {errorCode,errorStatus,inform} from '../api'
const copied=ref(false)
async function copy(){
 try{await navigator.clipboard.writeText(errorCode.value+(errorStatus.value?' '+errorStatus.value:''));copied.value=true;inform('Error code copied.');setTimeout(()=>copied.value=false,1500)}catch{copied.value=false}
}
</script>
<template><button v-if="errorCode" type="button" class="error-chip" dir="ltr" :title="copied?'Copied':'Copy error code'" aria-label="Copy error code" @click="copy"><code>{{errorCode}}</code><span v-if="errorStatus" class="chip-status">HTTP {{errorStatus}}</span></button></template>
