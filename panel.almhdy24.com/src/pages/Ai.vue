<script setup lang="ts">
import {link} from '../api'
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import {ref} from 'vue'
import {data,usd,change,type View} from '../api'
const fresh=()=>({app:data.value.apps[0]?.slug||'',alias:'',model:'',provider:'openai',price_in:0,price_out:0,max_output:500,enabled:true})
const f=ref(fresh()),mode=ref('')
function edit(r?:View['routes'][number]){f.value=r?{...r,enabled:!!r.enabled}:fresh();mode.value=r?'edit':'create'}
</script>
<template>
<div class="tools"><RouterLink :to="link('providers')">إعداد Providers</RouterLink><button v-if="data.apps.length" class="primary" @click="edit()">إضافة Route</button><RouterLink v-else :to="link('apps')">سجّل App أولاً</RouterLink></div>
<Grid :rows="data.routes" :headers="['App','Route','Provider','Model','Max tokens','الحالة']" :cells="r=>[r.app,r.alias,r.provider,r.model,r.max_output,r.enabled?'نشط':'متوقف']" v-slot="{row}"><button @click="edit(row)">إدارة</button></Grid>
<p class="hint">فعّل ai.use واضبط Quota من <RouterLink :to="link('apps')">Apps</RouterLink>. يتطلب المفتاح العام جلسة مستخدم وترخيصاً بميزة ai.</p>
<h2>Usage اليوم · UTC</h2><Grid :rows="data.usage.filter(r=>r.metric==='ai'||r.metric.startsWith('route.'))" :headers="['App','Route','الطلبات','الأخطاء','Input / Output','التكلفة التقديرية']" :cells="r=>[r.app,r.metric==='ai'?'الكل':r.metric.slice(6),r.count,r.failures,r.units_in+' / '+r.units_out,usd(r.cost)]"/>
<Dialog confirm="احفظ المسار" v-if="mode" title="AI Route" password :submit="password=>change('ai-route',{...f,password})" @close="mode=''">
<div class="split"><label>App<select required v-model="f.app" :disabled="mode==='edit'"><option v-for="a in data.apps" :key="a.slug" :value="a.slug">{{a.name}}</option></select></label>
<label>Route<input dir="ltr" required :readonly="mode==='edit'" v-model.trim="f.alias"></label>
<label>Provider<select v-model="f.provider"><option value="openai">OpenAI</option><option value="gemini">Gemini</option></select></label>
<label>Model<input dir="ltr" required v-model.trim="f.model"></label></div>
<p>السعر بالسنت الأمريكي لكل مليون Token. تأكّد من سعر المزوّد قبل التفعيل.</p>
<div class="split"><label>Input<input type="number" min="1" max="1000000" required v-model.number="f.price_in"></label><label>Output<input type="number" min="1" max="1000000" required v-model.number="f.price_out"></label></div>
<label>Max output tokens<input type="number" min="1" max="2048" required v-model.number="f.max_output"></label>
<label class="check"><input type="checkbox" v-model="f.enabled">تفعيل</label></Dialog>
</template>
