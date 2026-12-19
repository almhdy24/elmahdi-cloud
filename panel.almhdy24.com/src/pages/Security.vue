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
<div class="tools"><p>جلسات المالك · {{data.keys_active}} API Keys نشطة في البيئة</p><button class="danger" @click="id='all'">خروج من كل الأجهزة</button></div>
<Grid v-if="sessions" :rows="sessions" :headers="['البداية','آخر استخدام','الانتهاء']" :cells="s=>[date(s.created),date(s.seen),date(s.expires)]" v-slot="{row}">
<span v-if="row.current">الجلسة الحالية</span><button v-else @click="id=row.id">إنهاء</button></Grid>
<h2>آخر العمليات</h2><Grid :rows="data.audit" :headers="['العملية','التوقيت']" :cells="a=>[a.action,date(a.created)]"/>
<Dialog v-if="id" :tone="id==='all'?'danger':'default'" :confirm="id==='all'?'اخرج من كل الأجهزة':'أنهِ الجلسة'" :title="id==='all'?'تسجيل الخروج من كل الأجهزة؟':'إنهاء الجلسة؟'" :submit="end" @close="id=''"/>
</template>
