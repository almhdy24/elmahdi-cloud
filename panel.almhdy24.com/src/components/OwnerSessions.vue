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
<div class="tools"><p>Sessions المالك · {{data.keys_active}} API Keys نشطة في الـ Environment</p><button class="danger" @click="id='all'">خروج من كل الأجهزة</button></div>
<Grid v-if="sessions" :rows="sessions" :headers="['البداية','آخر استخدام','الانتهاء']" :cells="s=>[date(s.created),date(s.seen),date(s.expires)]" v-slot="{row}">
<span v-if="row.current">الـ session الحالية</span><button v-else @click="id=row.id">إنهاء</button></Grid>
<Dialog v-if="id" :tone="id==='all'?'danger':'default'" :confirm="id==='all'?'اخرج من كل الأجهزة':'أنهِ الـ session'" 
:description="id==='all'?'كل sessions المالك تنتهي بما فيها هذه. الدخول بعدها يحتاج password وOTP.':'هذا الجهاز يخرج فوراً.'" :title="id==='all'?'خروج من كل الأجهزة؟':'إنهاء الـ session؟'" :submit="end" @close="id=''"/>
</template>
