<script setup lang="ts">
import {computed,ref,watch} from 'vue'
import {view,p,change,busy,typedFor,isProd} from '../api'
import Dialog from '../components/Dialog.vue'

const options:Record<string,string>={auth:'المصادقة',config:'الإعدادات عن بُعد',database:'قاعدة البيانات',storage:'التخزين',licenses:'التراخيص'}
function read(){
 const v=p.value
 return {name:v.name,description:v.description,enabled:!!v.enabled,registration:v.registration,quota:v.quota,
  services:Object.keys(options).filter(k=>v.services.includes(k))}
}
const original=ref(read()),f=ref(read()),mode=ref<'save'|'enabled'|'registration'>()
const dirty=computed(()=>JSON.stringify(original.value)!==JSON.stringify(f.value))
const next=computed(()=>{
 const key=mode.value
 if(key&&key!=='save')return {...original.value,[key]:!original.value[key]}
 return f.value
})
const removed=computed(()=>original.value.services.filter(k=>!next.value.services.includes(k)))
const dataOff=computed(()=>removed.value.some(k=>['auth','database','storage','licenses'].includes(k)))
const pausing=computed(()=>mode.value==='enabled'&&!next.value.enabled)
const dangerous=computed(()=>pausing.value||dataOff.value)
const verb=computed(()=>mode.value==='enabled'?(next.value.enabled?'شغّل البيئة':'أوقف البيئة'):
 mode.value==='registration'?(next.value.registration?'افتح التسجيل':'أغلق التسجيل'):
 removed.value.length?'عطّل الخدمات المحددة':'احفظ التغييرات')
const changes=computed(()=>{
 const a=original.value,b=next.value,rows:string[]=[]
 for(const [k,label] of [['name','الاسم'],['description','الوصف'],['quota','Quota']] as const)
  if(a[k]!==b[k])rows.push(label+' · '+(a[k]||'—')+' ← '+(b[k]||'—'))
 for(const [k,label] of Object.entries(options))
  if(a.services.includes(k)!==b.services.includes(k))rows.push(label+' · '+(b.services.includes(k)?'متوقف ← مفعّل':'مفعّل ← متوقف'))
 if(a.enabled!==b.enabled)rows.push(b.enabled?'البيئة متوقفة ← تعمل':'البيئة تعمل ← متوقفة')
 if(a.registration!==b.registration)rows.push(b.registration?'التسجيل مغلق ← مفتوح':'التسجيل مفتوح ← مغلق')
 return rows
})
function sync(){original.value=read();f.value=read()}
watch(()=>view.value?.selected.version,version=>{if(version!==undefined&&!dirty.value)sync()})
async function save(){
 await change('settings',next.value)
 mode.value=undefined
 sync()
}
function review(){
 if(original.value.quota===f.value.quota && original.value.services.length===f.value.services.length&&!removed.value.length)return save()
 mode.value='save'
}
</script>
<template>
<form id="settings" @submit.prevent="review">
 <label>اسم المشروع<input v-model.trim="f.name" required maxlength="90"></label>
 <label>الوصف<textarea v-model="f.description" maxlength="512"/></label>
 <h2>الخدمات</h2>
 <div class="split"><label class="check" v-for="(title,k) in options" :key="k"><input type="checkbox" :value="k" v-model="f.services">{{title}}</label></div>
 <label>حدّ التخزين المحلي لكل قاعدة (ميبيبايت)<input type="number" min="1" max="20" v-model.number="f.quota" required></label>
 <button class="primary" :disabled="busy||!dirty">حفظ التغييرات</button> <small v-if="!dirty">لا توجد تغييرات للحفظ.</small>
 <button type="button" v-if="dirty" :disabled="busy" @click="sync">تجاهل التغييرات</button>
</form>
<section class="danger-zone">
 <h2 class="danger">منطقة الخطر</h2>
 <p v-if="dirty">احفظ تغييرات النموذج أو تجاهلها أولاً.</p>
 <div class="row"><p>{{original.enabled?'التطبيقات لن تستطيع الوصول عند إيقاف البيئة.':'سيعود الوصول إلى الخدمات المفعّلة.'}}</p>
 <button :class="{danger:original.enabled}" :disabled="busy||dirty" @click="mode='enabled'">{{original.enabled?'إيقاف البيئة':'تشغيل البيئة'}}</button></div>
 <div class="row"><p>{{original.registration?'التسجيل مفتوح. إغلاقه لا يؤثر على الحسابات الحالية.':'فتح التسجيل يسمح لأي شخص بإنشاء حساب عند تفعيل المصادقة.'}}</p>
 <button :disabled="busy||dirty" @click="mode='registration'">{{original.registration?'إغلاق التسجيل':'فتح التسجيل'}}</button></div>
</section>
<Dialog v-if="mode" title="مراجعة التغييرات" :submit="save" :confirm="verb" :tone="dangerous?'danger':'default'" :typed="isProd&&dangerous?typedFor():undefined" @close="mode=undefined">
 <ul><li v-for="row in changes" :key="row">{{row}}</li></ul>
 <p v-if="pausing" class="warning">التطبيقات لن تستطيع الوصول.</p>
 <p v-if="removed.includes('auth')" class="warning">ستُنهى جلسات المستخدمين عند تعطيل المصادقة.</p>
 <p v-if="dataOff" class="warning">لن تتمكن التطبيقات من الوصول إلى بيانات الخدمات المعطّلة. ستبقى البيانات محفوظة.</p>
</Dialog>
</template>
