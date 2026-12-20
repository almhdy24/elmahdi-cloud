<script setup lang="ts">
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import {ref,onMounted} from 'vue'
import {data,date,request,run,clear} from '../api'
type Session={current:boolean;id:string;seen:number;created:number;expires:number}
const sessions=ref<Session[]>(),id=ref('')
async function load(){sessions.value=(await request<{sessions:Session[]}>('sessions')).sessions}
onMounted(load)
async function end(){return run(async()=>{if(id.value==='all'){await request('logout-all');clear()}else{await request('disconnect-session',{id:id.value});await load()}})}
</script>
<template>
<div class="tools"><p>Owner sessions · {{data.keys_active}} active API keys in this environment</p><button class="danger" @click="id='all'">Log out everywhere</button></div>
<Grid v-if="sessions" :rows="sessions" :headers="['Started','Last used','Expires']" :cells="s=>[date(s.created),date(s.seen),date(s.expires)]" inline v-slot="{row}">
<span v-if="row.current">Current session</span><button v-else @click="id=row.id">End session</button></Grid>
<Dialog v-if="id" :tone="id==='all'?'danger':'default'" :confirm="id==='all'?'Log out everywhere':'End session'" 
:description="id==='all'?'Every owner session ends, including this one. Signing in again needs your password and a one-time code.':'That device is signed out immediately.'" :title="id==='all'?'Log out everywhere?':'End this session?'" :submit="end" @close="id=''"/>
</template>
