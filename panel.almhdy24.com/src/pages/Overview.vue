<script setup lang="ts">
import {computed,ref,onMounted} from 'vue'
import {data,p,ctx,link,service,usd,formatBytes,isolate,titles,request} from '../api'
import {cachedDisk,mib,percent,type Snapshot} from '../disk'
import Meter from '../components/Meter.vue'
import AuditList from '../components/AuditList.vue'
const disk=ref<Partial<Snapshot>>(),health=ref<string[]>([])
onMounted(async()=>{
 try{disk.value=await cachedDisk()}catch{/* Optional cached warning. */}
 try{health.value=(await request<{problems:string[]}>('health')).problems}catch{/* Optional host check. */}
})
const healthText:Record<string,string>={display_errors_on:'عرض أخطاء PHP مفعّل على الخادم. عطّله من إعدادات PHP.',integrity_failed:'فحص سلامة قاعدة التحكم فشل. أنشئ نسخة احتياطية واستعدها عند الحاجة.',root_not_writable:'مجلد البيانات غير قابل للكتابة.',disk_low:'المساحة الحرة على القرص أقل من 50 ميغابايت.'}
const ratio=(n:number,d:number)=>d?n*100/d:0
const quota=computed(()=>p.value.quota*1048576)
const local=computed(()=>ratio(data.value.used,quota.value))
const pending=computed(()=>p.value.draft!==data.value.published)
const cards=computed(()=>{
 const sum=(metric:string,key:'count'|'failures'|'cost'='count')=>data.value.usage.reduce((n,r)=>n+(r.metric===metric?r[key]:0),0)
 const requests=sum('requests'),max=data.value.apps.reduce((n,a)=>n+a.daily,0)
 const errors=sum('ai','failures')+sum('mail','failures')
 const cost=sum('ai','cost'),budget=data.value.apps.reduce((n,a)=>n+a.ai_budget,0)
 return [
  {name:'API Requests',value:isolate(requests+' / '+max),percent:ratio(requests,max)},
  {name:'أخطاء AI والبريد',value:errors,percent:ratio(errors,sum('ai')+sum('mail'))},
  {name:'التخزين المحلي',value:formatBytes(data.value.used)+' / '+formatBytes(quota.value),percent:local.value},
  {name:'تكلفة AI التقديرية',value:isolate(usd(cost)),percent:ratio(cost,budget)}
 ]
})
const attention=computed(()=>{
 const rows:{level:string;title:string;note:string;section:string;label:string}[]=[]
 const add=(level:string,title:string,note:string,section:string,label:string)=>rows.push({level,title,note,section,label})
 const backup=data.value.backup
 if(!p.value.enabled)add('حرج','البيئة متوقفة','لا يمكن للتطبيقات الوصول إلى الخدمات.','settings','إدارة البيئة')
 if(!backup||Date.now()/1000-backup.created>604800)add('تنبيه',backup?'النسخة الاحتياطية قديمة':'لا توجد نسخة احتياطية لهذا النطاق','أنشئ نسخة قبل تغيير البيانات.','activity','النسخ')
 if(local.value>=80)add(local.value>=95?'حرج':'تنبيه','التخزين المحلي وصل إلى '+Math.round(local.value)+'%','راجع الملفات المتبقية قبل بلوغ الحد.','storage','الملفات')
 if(p.value.registration&&service('auth'))add('معلومة','التسجيل مفتوح','يمكن للمستخدمين إنشاء حسابات جديدة.','settings','الإعدادات')
 if(pending.value)add('معلومة','مسودة إعدادات غير منشورة','لا تظهر التغييرات للعملاء بعد.','config','مراجعة')
 const settings=disk.value?.settings
 if(settings?.budget_mb&&disk.value?.total_bytes!==undefined){
  const value=percent(disk.value.total_bytes,settings.budget_mb*mib)
  if(value>=settings.warn_pct)add(value>=settings.crit_pct?'حرج':'تنبيه','المساحة الكلية وصلت إلى '+Math.round(value)+'%','بحسب آخر قياس للمنصة والاستخدام اليدوي.','usage','المساحة')
 }
 for(const code of health.value)add(code==='display_errors_on'?'تنبيه':'حرج',healthText[code]||(code.startsWith('extension_missing:')?'امتداد PHP ناقص: '+code.split(':')[1]:code),'نتيجة فحص صحة الخادم.','activity','النشاط')
 return rows
})
const services=computed(()=>[
 ['config','الإصدار '+p.value.revision],['database',data.value.collection_count+' Collections'],
 ['storage',Math.round(local.value)+'% محلي'],['auth',p.value.registration?'التسجيل مفتوح':'التسجيل مغلق'],
 ['licenses',service('require_storage')||service('require_database')?'شروط وصول مفعّلة':'اختياري']
])
</script>
<template>
<div class="linkbar">
 <RouterLink v-if="service('config')" :to="link('config',{intent:'publish'})">نشر إعدادات</RouterLink>
 <RouterLink v-if="data.apps.length" :to="link('keys',{intent:'issue'})">إصدار مفتاح</RouterLink>
 <RouterLink v-else :to="link('apps')">تسجيل أول App</RouterLink>
 <RouterLink v-if="data.apps.some(a=>a.enabled&&a.scopes.includes('notices.read'))" :to="link('notifications',{intent:'notify'})">نشر رسالة</RouterLink>
</div>
<section class="surface" v-if="attention.length"><h2>يحتاج انتباهك</h2>
 <ul class="rows attention"><li v-for="r in attention" :key="r.title">
  <strong :class="r.level==='حرج'?'danger':r.level==='تنبيه'?'warn-text':'info-text'">{{r.level}}</strong>
  <div>{{r.title}}<small>{{r.note}}</small></div><RouterLink :to="link(r.section,r.section==='activity'?{tab:'backups'}:{})" >{{r.label}}</RouterLink>
 </li></ul>
</section><p v-else>لا شيء يحتاج انتباهك</p>
<h2>اليوم · UTC</h2>
<small>الطلبات والتكلفة لكل التطبيقات. التخزين والمجموعات والنسخة تخص {{ctx.target||'قاعدة البيئة المشتركة'}}.</small>
<div class="metrics">
 <section v-for="r in cards" :key="r.name" class="surface">
  <small>{{r.name}}</small><strong>{{r.value}}</strong><Meter :label="r.name" :percent="r.percent"/>
 </section>
</div>
<div class="panes">
 <section class="surface"><h2>آخر النشاط</h2><AuditList :rows="data.audit.slice(0,8)"/><RouterLink :to="link('activity')">كل السجل</RouterLink></section>
 <section class="surface"><h2>الخدمات</h2><ul class="rows">
  <li v-for="[key,detail] in services" :key="key"><RouterLink :to="link(key)">{{titles[key]}}</RouterLink>
   <span>{{service(key)?'مفعّلة':'متوقفة'}}<small>{{detail}}</small></span></li>
 </ul></section>
</div>
</template>
