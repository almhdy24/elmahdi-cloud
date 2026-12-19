<script setup lang="ts">
import {link} from '../api'
import CopyValue from '../components/CopyValue.vue'
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import {ref,computed} from 'vue'
import {data,p,date,ctx,change,service,refresh,isProd,typedFor} from '../api'
const target=computed(()=>data.value.apps.find(a=>a.slug===ctx.target))
function page(after:string){ctx.after=after;return refresh()}
const q=ref(''),digest=ref(''),op=ref(''),id=ref(''),item=ref('')
const labels:Record<string,string>={enable:'تنشيط الحساب',disable:'تعليق الحساب',disconnect:'إنهاء جلسات الحساب',delete:'حذف الملف نهائياً',backup:'إنشاء Backup واستبدال النسخة السابقة',restore:'استبدال البيانات بالنسخة السابقة'}
const verbs:Record<string,string>={enable:'نشّط الحساب',disable:'علّق الحساب',disconnect:'أنهِ الجلسات',delete:'احذف الملف نهائياً',backup:'أنشئ النسخة',restore:'استعد البيانات'}
function ask(action:string,key='',name=''){op.value=action;id.value=key;item.value=name}
async function submit(password:string){
 if(op.value==='backup'||op.value==='restore')return change(op.value,{digest:digest.value,password})
 return change(op.value==='delete'?'file':'user',{id:id.value,op:op.value})
}
const matches=(text:string)=>text.toLowerCase().includes(q.value.trim().toLowerCase())
const app=ref('')
const objects=computed(()=>data.value.objects.filter(o=>(!app.value||o.app===app.value)&&matches(o.name+' '+o.id)))
const size=(bytes:number)=>(bytes/1048576).toFixed(2)+' MiB'
</script>
<template>
<template v-if="ctx.section==='auth'">
<div class="tools"><input type="search" v-model="q" placeholder="بحث في آخر 100 حساب" aria-label="بحث في الحسابات"><RouterLink :to="link('settings')">{{p.registration?'التسجيل مفتوح':'التسجيل مغلق'}} · تعديل</RouterLink></div>
<Grid :rows="data.users.filter(u=>matches([u.email,u.name,u.id].join(' ')))" :headers="['البريد','الاسم','التحقق','تاريخ الإنشاء','الحالة']" :cells="u=>[u.email,u.name,u.verified?'مؤكد':'غير مؤكد',date(u.created),u.active?'نشط':'معلّق']" v-slot="{row:u}">
<button @click="ask(u.active?'disable':'enable',u.id,u.email)">{{u.active?'تعليق':'تنشيط'}}</button>
<button @click="ask('disconnect',u.id,u.email)">إنهاء الجلسات</button>
<RouterLink v-if="u.active&&service('auth')&&service('licenses')" :to="link('licenses',{user:u.id})">منح ترخيص</RouterLink></Grid>
</template>
<template v-else-if="ctx.section==='recovery'">
<p class="hint">تضم النسخة قاعدة SQLite المحددة وملفاتها المحلية. تبقى إعدادات Project وتراخيصه وملفات R2 خارج النسخة.</p>
<p v-if="data.backup">آخر نسخة · {{date(data.backup.created)}} · <bdi>{{size(data.backup.bytes)}}</bdi></p><p v-else>لم تُنشأ نسخة بعد.</p>
<CopyValue v-if="data.backup?.digest" :value="data.backup.digest" label="نسخ البصمة"/>
<div class="tools"><button @click="ask('backup')" class="primary">إنشاء Backup</button>
<button v-if="data.backup" :disabled="!!p.enabled" @click="ask('restore')">استعادة</button></div>
<small v-if="data.backup && p.enabled">أوقف البيئة من <RouterLink :to="link('settings')">الإعدادات</RouterLink> قبل الاستعادة.</small>
<h2>Logs</h2><Grid :headers="['العملية','التوقيت']" :rows="data.logs" :cells="a=>[a.action,date(a.created)]"/>
</template>
<template v-else>
<div class="linkbar"><RouterLink :to="link('storage')">Local</RouterLink><RouterLink :to="link('objects')">Cloudflare R2</RouterLink></div>
<p class="hint">حدّد مساحة التخزين لكل App من <RouterLink :to="link('apps')">Apps ← إدارة</RouterLink>.</p>
<template v-if="ctx.section==='storage'">
<p v-if="target">App Usage · <bdi>{{size(data.local_usage.bytes)}} / {{target.local_mb}} MiB</bdi> · {{data.local_usage.files}} ملفات</p><p>Database Usage · <bdi>{{size(data.used)}} / {{p.quota}} MiB</bdi> · <code>/storage</code></p>
<div class="tools"><input type="search" v-model="q" placeholder="بحث في الملفات المعروضة" aria-label="بحث في الملفات"></div>
<Grid :rows="data.files.filter(f=>matches(f.name+' '+f.folder))" :headers="['الملف','المجلد','Bytes','الوصول']" :cells="f=>[f.name,f.folder,f.bytes,f.public?'عام':'خاص']" v-slot="{row}"><button class="danger" @click="ask('delete',row.id,row.name)">حذف</button></Grid>
<div class="tools"><button v-if="ctx.after" @click="page('')">البداية</button><button v-if="data.next" @click="page(data.next)">التالي</button></div>
</template>
<template v-else>
<p>الملفات خاصة بكل App · <code>/objects</code> · <RouterLink :to="link('providers')">{{data.providers.some(r=>r.service==='r2'&&r.enabled)?'إدارة R2':'إعداد R2'}}</RouterLink></p>
<Grid :rows="data.apps.filter(a=>a.allowed_backends.includes('r2')||data.remote.some(r=>r.app===a.slug))" :headers="['App','Usage','Quota']" :cells="a=>[a.name,size(data.remote.find(r=>r.app===a.slug)?.bytes||0),a.storage_mb+' MiB']" empty="لم تمنح أي App صلاحية R2."/>
<div class="tools"><select v-model="app" aria-label="App"><option value="">كل Apps</option><option v-for="a in data.apps" :key="a.slug" :value="a.slug">{{a.name}}</option></select>
<input type="search" v-model="q" placeholder="بحث في آخر 100 ملف" aria-label="بحث في R2"></div>
<Grid :rows="objects" :headers="['الملف','App','Bytes','الحالة','التاريخ']" :cells="o=>[o.name,o.app,o.bytes,o.state,date(o.created)]"/>
</template></template>
<Dialog v-if="op" :confirm="verbs[op]" :tone="['delete','restore'].includes(op)?'danger':'default'" :typed="op==='restore'&&isProd?typedFor():undefined" :description="op==='backup'?'ستحل النسخة الجديدة محل السابقة.':undefined" :title="labels[op]+'؟'" :password="op==='restore'" :submit="submit" @close="op=''">
<bdi>{{item}}</bdi><template v-if="op==='restore'"><p class="warning">تُستبدل بيانات SQLite وتنتهي الجلسات المخزّنة فيها.</p><label>SHA-256<input dir="ltr" v-model.trim="digest" required pattern="[a-f0-9]{64}"></label></template></Dialog>
</template>
