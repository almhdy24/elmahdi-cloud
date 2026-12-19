<script setup lang="ts">
import Dialog from '../components/Dialog.vue'
import {ref} from 'vue'
import {p,change,busy,ctx} from '../api'
const options:Record<string,string>={auth:'Authentication',config:'Remote Config · Flags',database:'Database',storage:'Storage',licenses:'Licenses'}
const project=p.value
const f=ref({name:project.name,description:project.description,enabled:!!project.enabled,registration:project.registration,quota:project.quota,services:project.services.filter(k=>Object.hasOwn(options,k))})
const confirm=ref(false)
</script>
<template>
<form id="settings" @submit.prevent="confirm=true"><bdi>{{ctx.project}} / {{ctx.env}}</bdi>
<label>اسم Project<input v-model="f.name" required maxlength="90"></label><label>الوصف<textarea v-model="f.description" maxlength="512"/></label>
<label class="check"><input type="checkbox" v-model="f.enabled">تشغيل Environment</label>
<h2>الخدمات</h2><div class="split"><label class="check" v-for="(title,k) in options" :key="k"><input type="checkbox" :value="k" v-model="f.services">{{title}}</label></div>
<label class="check"><input type="checkbox" v-model="f.registration">السماح بإنشاء حسابات جديدة</label>
<label>Local Storage · حدّ كل قاعدة (MiB)<input type="number" min="1" max="20" v-model.number="f.quota" required></label>
<button class="primary" :disabled="busy">حفظ التغييرات</button></form>
<Dialog v-if="confirm" title="حفظ إعدادات البيئة؟" :submit="()=>change('settings',f)" @close="confirm=false">
<bdi>{{ctx.project}} / {{ctx.env}}</bdi><p class="warning" v-if="project.services.includes('auth')&&!f.services.includes('auth')">ستُنهى جلسات المستخدمين عند تعطيل Authentication.</p>
</Dialog>
</template>
