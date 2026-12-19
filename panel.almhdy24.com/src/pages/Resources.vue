<script setup lang="ts">
import {link} from '../api'
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import Sheet from '../components/ui/Sheet.vue'
import Badge from '../components/ui/Badge.vue'
import Button from '../components/ui/Button.vue'
import {ref,computed} from 'vue'
import {data,p,date,ctx,change,service,refresh,formatBytes,formatState,qtyBytes,BLOCKED} from '../api'
const target=computed(()=>data.value.apps.find(a=>a.slug===ctx.target))
function page(after:string){ctx.after=after;return refresh()}
const detail=ref<(typeof data.value.users)[number]>()
const q=ref(''),op=ref(''),id=ref(''),item=ref('')
const labels:Record<string,string>={enable:'تنشيط الحساب',disable:'تعليق الحساب',disconnect:'إنهاء جلسات الحساب',delete:'حذف الملف نهائياً'}
const descriptions:Record<string,string>={enable:'يستطيع صاحب الحساب تسجيل الدخول من جديد.',disable:'لن يستطيع صاحب الحساب تسجيل الدخول. لإخراجه من أجهزته الآن استخدم أيضاً «إنهاء الجلسات».',disconnect:'يُطلب منه تسجيل الدخول من جديد على كل أجهزته.',delete:'يُحذف الملف من التخزين ولا يمكن استرجاعه. ستُطلب كلمة مرور المالك.'}
const verbs:Record<string,string>={enable:'نشّط الحساب',disable:'علّق الحساب',disconnect:'أنهِ الجلسات',delete:'احذف الملف نهائياً'}
function ask(action:string,key='',name=''){op.value=action;id.value=key;item.value=name}
async function submit(password:string){
 return change(op.value==='delete'?'file':'user',{id:id.value,op:op.value,...(op.value==='delete'?{password}:{})})
}
const matches=(text:string)=>text.toLowerCase().includes(q.value.trim().toLowerCase())
const app=ref('')
const objects=computed(()=>data.value.objects.filter(o=>(!app.value||o.app===app.value)&&matches(o.name+' '+o.id)))
const size=formatBytes
</script>
<template>
<template v-if="ctx.section==='auth'">
<div class="tools"><input type="search" v-model="q" placeholder="بحث في الحسابات" aria-label="بحث في الحسابات" @keydown.enter="ctx.search=q.trim();refresh()"><button v-if="q.trim()!==ctx.search" @click="ctx.search=q.trim();refresh()">بحث في كل الحسابات</button><RouterLink :to="link('settings')">{{p.registration?'التسجيل مفتوح':'التسجيل مغلق'}} · تعديل</RouterLink></div>
<Grid :rows="data.users.filter(u=>matches([u.email,u.name,u.id].join(' ')))" :headers="['البريد','الاسم','التحقق','تاريخ الإنشاء','الحالة']" :cells="u=>[u.email,u.name,u.verified?'مؤكد':'غير مؤكد',date(u.created),u.active?'نشط':'معلّق']" v-slot="{row:u}">
<button @click="detail=u">عرض</button>
<button @click="ask(u.active?'disable':'enable',u.id,u.email)">{{u.active?'تعليق':'تنشيط'}}</button></Grid>
<p class="hint" role="status">{{ctx.search?'نتائج البحث عن «'+ctx.search+'» في كل الحسابات':'آخر '+data.users.length+' حساباً. اكتب بريداً أو اسماً واضغط «بحث في كل الحسابات» للوصول إلى أي حساب.'}}
 <button v-if="ctx.search" type="button" @click="q='';ctx.search='';refresh()">مسح البحث</button></p>
<Sheet v-if="detail" :title="detail.email" @close="detail=undefined">
 <dl class="facts"><dt>الاسم</dt><dd>{{detail.name||'—'}}</dd><dt>الحالة</dt><dd><Badge :tone="detail.active?'ok':'warn'">{{detail.active?'نشط':'معلّق'}}</Badge></dd>
 <dt>البريد</dt><dd><Badge :tone="detail.verified?'ok':'neutral'">{{detail.verified?'مؤكد':'غير مؤكد'}}</Badge></dd><dt>أُنشئ</dt><dd>{{date(detail.created)}}</dd><dt>المعرّف</dt><dd><code>{{detail.id}}</code></dd></dl>
 <div class="actions-stack">
  <Button @click="ask(detail.active?'disable':'enable',detail.id,detail.email);detail=undefined">{{detail.active?'علّق الحساب':'نشّط الحساب'}}</Button>
  <Button @click="ask('disconnect',detail.id,detail.email);detail=undefined">أنهِ كل جلساته</Button>
  <RouterLink v-if="detail.active&&service('auth')&&service('licenses')" class="ui-btn" :to="link('licenses',{user:detail.id})">منح ترخيص</RouterLink>
 </div>
 <p class="hint">لا يوجد حذف لحساب من وحدة التحكم. يحذف صاحب الحساب حسابه من التطبيق بكلمة مروره.</p>
</Sheet>
</template>
<template v-else>
<div class="linkbar"><RouterLink :to="link('storage')">محلي</RouterLink><RouterLink :to="link('objects')">Cloudflare R2</RouterLink></div>
<p class="hint">حدّد مساحة التخزين لكل تطبيق من <RouterLink :to="link('apps')">التطبيقات ← إدارة</RouterLink>.</p>
<template v-if="ctx.section==='storage'">
<p v-if="target">استخدام التطبيق · <bdi dir="ltr">{{qtyBytes(data.local_usage.bytes,target.local_mb*1048576,'blocked')}}</bdi> · {{data.local_usage.files}} ملفات</p><p>استخدام قاعدة البيانات · <bdi dir="ltr">{{qtyBytes(data.used,p.quota*1048576)}}</bdi> · <code>/storage</code></p>
<div class="tools"><input type="search" v-model="q" placeholder="بحث في الصفحة الحالية · حتى 50 ملفاً" aria-label="بحث في الملفات"></div>
<Grid :rows="data.files.filter(f=>matches(f.name+' '+f.folder))" :headers="['الملف','المجلد','الحجم','الوصول']" :cells="f=>[f.name,f.folder,size(f.bytes),f.public?'عام':'خاص']" v-slot="{row}"><button class="danger" @click="ask('delete',row.id,row.name)">حذف</button></Grid>
<div class="tools"><button v-if="ctx.after" @click="page('')">البداية</button><button v-if="data.next" @click="page(data.next)">التالي</button></div>
</template>
<template v-else>
<p>الملفات خاصة بكل تطبيق · <code>/objects</code> · <RouterLink :to="link('providers')">{{data.providers.some(r=>r.service==='r2'&&r.enabled)?'إدارة R2':'إعداد R2'}}</RouterLink></p>
<Grid :rows="data.apps.filter(a=>a.allowed_backends.includes('r2')||data.remote.some(r=>r.app===a.slug))" :headers="['التطبيق','المستخدم','الحد']" :cells="a=>[a.name,size(data.remote.find(r=>r.app===a.slug)?.bytes||0),(a.storage_mb?formatBytes(a.storage_mb*1048576):BLOCKED)]" empty="لم تمنح أي تطبيق صلاحية R2."/>
<div class="tools"><select v-model="app" aria-label="App"><option value="">كل التطبيقات</option><option v-for="a in data.apps" :key="a.slug" :value="a.slug">{{a.name}}</option></select>
<input type="search" v-model="q" placeholder="بحث في آخر 100 ملف" aria-label="بحث في R2"></div>
<Grid :rows="objects" :headers="['الملف','التطبيق','الحجم','الحالة','التاريخ']" :cells="o=>[o.name,o.app,size(o.bytes),formatState(o.state),date(o.created)]"/>
</template></template>
<Dialog v-if="op" :confirm="verbs[op]" :tone="op==='delete'?'danger':'default'" :password="op==='delete'" :description="descriptions[op]" :title="labels[op]+'؟'" :submit="submit" @close="op=''"><bdi>{{item}}</bdi></Dialog>
</template>
