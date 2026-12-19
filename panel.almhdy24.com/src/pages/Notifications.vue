<script setup lang="ts">
import {useRoute} from 'vue-router'
import {link} from '../api'
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import {ref} from 'vue'
import {data,date,change} from '../api'
const id=ref(0),open=ref(false),form=ref({app:'',title:'',body:'',days:7})
if(useRoute().query.intent==='notify'&&data.value.apps.some(a=>a.scopes.includes('notices.read')))open.value=true
</script>
<template>
<div class="tools"><p>الـ In-app messages تُقرأ من <code>/notices</code>.</p>
<button v-if="data.apps.some(a=>a.scopes.includes('notices.read'))" class="primary" @click="open=true">انشر رسالة</button><RouterLink v-else :to="link('apps')">فعّل الـ scope <code dir="ltr">notices.read</code></RouterLink></div>
<Grid :rows="data.notices" :headers="['App','العنوان','النص','الانتهاء','الحالة']" :cells="n=>[n.app,n.title,n.body,date(n.expires),!n.active?'مسحوبة':n.expires*1000>Date.now()?'نشطة':'منتهية']" v-slot="{row}">
<button v-if="row.active&&row.expires*1000>Date.now()" @click="id=row.id">سحب</button></Grid>
<Dialog confirm="انشر" v-if="open" title="انشر رسالة" :submit="()=>change('notify',form)" @close="open=false">
<label>App<select required v-model="form.app"><option value="" disabled>اختر App</option><option v-for="a in data.apps.filter(a=>a.scopes.includes('notices.read'))" :key="a.slug" :value="a.slug">{{a.name}}</option></select></label>
<label>العنوان<input v-model="form.title" required maxlength="120"></label><label>النص<textarea v-model="form.body" required maxlength="1500"/></label><label>مدة العرض (أيام)<input type="number" v-model.number="form.days" min="1" max="90" required></label></Dialog>
<Dialog confirm="اسحب الرسالة" tone="danger" v-if="id" title="سحب الرسالة؟" :submit="()=>change('withdraw',{id})" @close="id=0"/>
</template>
