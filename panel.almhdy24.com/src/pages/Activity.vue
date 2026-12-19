<script setup lang="ts">
import {computed,ref} from 'vue'
import {useRoute} from 'vue-router'
import {p,data,date,formatBytes,change,link,typedFor,isProd} from '../api'
import OwnerSessions from '../components/OwnerSessions.vue'
import CopyValue from '../components/CopyValue.vue'
import AuditList from '../components/AuditList.vue'
import Dialog from '../components/Dialog.vue'
const route=useRoute(),op=ref(''),digest=ref('')
const restoring=computed(()=>op.value==='restore')
async function submit(password:string){
 await change(op.value,restoring.value?{digest:digest.value,password}:{})
 digest.value=''
}
</script>
<template>
<div class="linkbar">
 <RouterLink :aria-current="!route.query.tab?'page':undefined" :to="link('activity')">السجل</RouterLink>
 <RouterLink :aria-current="route.query.tab==='sessions'?'page':undefined" :to="link('activity',{tab:'sessions'})">Sessions</RouterLink>
 <RouterLink :aria-current="route.query.tab==='backups'?'page':undefined" :to="link('activity',{tab:'backups'})">Backups</RouterLink>
</div>
<OwnerSessions v-if="route.query.tab==='sessions'"/>
<section v-else-if="route.query.tab==='backups'" class="surface">
<p class="hint">الـ Backup = ملف SQLite للـ Environment مع ملفات Local. إعدادات الـ Project وLicenses وملفات R2 خارجه.</p>
<ul v-if="data.backups?.length" class="plain"><li v-for="(b,i) in data.backups" :key="b.digest">{{i?'Backup أقدم':'آخر Backup'}} · {{date(b.created)}} · <bdi>{{formatBytes(b.bytes)}}</bdi>
 <CopyValue :value="b.digest" label="انسخ الـ digest"/>
 <button :disabled="!!p.enabled" @click="digest=b.digest;op='restore'">Restore</button></li></ul><p v-else>لا يوجد Backup بعد.</p>
<div class="tools"><button @click="op='backup'" class="primary">أنشئ Backup</button></div>
<small v-if="data.backups?.length && p.enabled">أوقف الـ Environment من <RouterLink :to="link('settings')">Project Settings</RouterLink> قبل الـ Restore.</small>

<Dialog v-if="op" :title="restoring?'Restore للبيانات؟':'إنشاء Backup؟'"
 :description="restoring?'بيانات هذا الـ Environment تتبدّل وتنتهي sessions المستخدمين. البيانات الحالية تتحفظ أولاً في ⁦prerestore.backup⁩ (خانة واحدة، يغطيها الـ Restore التالي).':'نحتفظ بآخر 3 Backups. الرابع يحذف الأقدم.'"
 :confirm="restoring?'استعد الـ Backup':'أنشئ الـ Backup'" :password="restoring" :tone="restoring?'danger':'default'"
 :typed="restoring&&isProd?typedFor():undefined" :submit="submit" @close="op='';digest=''">
 <label v-if="restoring">SHA-256<input dir="ltr" v-model.trim="digest" required pattern="[a-f0-9]{64}"></label>
</Dialog>
</section>
<section v-else class="surface"><h2>آخر العمليات</h2><AuditList :rows="data.logs"/></section>
</template>
