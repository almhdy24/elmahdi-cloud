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
 <RouterLink :aria-current="route.query.tab==='sessions'?'page':undefined" :to="link('activity',{tab:'sessions'})">الجلسات</RouterLink>
 <RouterLink :aria-current="route.query.tab==='backups'?'page':undefined" :to="link('activity',{tab:'backups'})">النسخ</RouterLink>
</div>
<OwnerSessions v-if="route.query.tab==='sessions'"/>
<section v-else-if="route.query.tab==='backups'" class="surface">
<p class="hint">تضم النسخة قاعدة SQLite المحددة وملفاتها المحلية. تبقى إعدادات المشروع وتراخيصه وملفات R2 خارج النسخة.</p>
<ul v-if="data.backups?.length" class="plain"><li v-for="(b,i) in data.backups" :key="b.digest">{{i?'نسخة أقدم':'آخر نسخة'}} · {{date(b.created)}} · <bdi>{{formatBytes(b.bytes)}}</bdi>
 <CopyValue :value="b.digest" label="نسخ البصمة"/>
 <button :disabled="!!p.enabled" @click="digest=b.digest;op='restore'">استعادة هذه</button></li></ul><p v-else>لم تُنشأ نسخة بعد.</p>
<div class="tools"><button @click="op='backup'" class="primary">إنشاء نسخة احتياطية</button></div>
<small v-if="data.backups?.length && p.enabled">أوقف البيئة من <RouterLink :to="link('settings')">الإعدادات</RouterLink> قبل الاستعادة.</small>

<Dialog v-if="op" :title="restoring?'استعادة البيانات؟':'إنشاء نسخة احتياطية؟'"
 :description="restoring?'تُستبدل بيانات هذه البيئة وتنتهي جلسات المستخدمين. تُحفظ البيانات الحالية أولاً في نسخة «ما قبل الاستعادة» (خانة واحدة، تُستبدل عند استعادة تالية).':'يُحتفظ بآخر 3 نسخ، وتُحذف الأقدم عند إنشاء رابعة.'"
 :confirm="restoring?'استعد البيانات':'أنشئ النسخة'" :password="restoring" :tone="restoring?'danger':'default'"
 :typed="restoring&&isProd?typedFor():undefined" :submit="submit" @close="op='';digest=''">
 <label v-if="restoring">SHA-256<input dir="ltr" v-model.trim="digest" required pattern="[a-f0-9]{64}"></label>
</Dialog>
</section>
<section v-else class="surface"><h2>آخر العمليات</h2><AuditList :rows="data.logs"/></section>
</template>
