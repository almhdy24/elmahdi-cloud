<script setup lang="ts">
import {computed,ref,onMounted} from 'vue'
import {data,p,ctx,link,creating,service,usd,formatBytes,formatQty,qtyBytes,pctOf,titles,request,clock,lastRefresh,tzLabel,formatEnv} from '../api'
import {cachedDisk,mib,percent,type Snapshot} from '../disk'
import InlineBanner from '../components/ui/InlineBanner.vue'
import Badge from '../components/ui/Badge.vue'
import Icon from '../components/ui/Icon.vue'
import Meter from '../components/Meter.vue'
import AuditList from '../components/AuditList.vue'
const disk=ref<Partial<Snapshot>>(),health=ref<string[]>([]),host=ref<{php?:{version:string;memory_limit:string;max_execution_time:number};integrity?:string;argon2id?:boolean}>()
onMounted(async()=>{
 try{disk.value=await cachedDisk()}catch{/* Optional cached warning. */}
 try{const r=await request<{problems:string[]}&NonNullable<typeof host.value>>('health');health.value=r.problems;host.value=r}catch{/* Optional host check. */}
})
const healthText:Record<string,string>={display_errors_on:'⁦display_errors⁩ مفعّل على الخادم. عطّله من PHP Settings في Plesk.',integrity_failed:'فحص سلامة الـ control database فشل. اعمل Backup واستعد منه إذا لزم.',root_not_writable:'مجلد البيانات غير قابل للكتابة. راجع الـ permissions.',disk_low:'المساحة الحرة على القرص أقل من 50 MiB.'}
const providerRows=computed(()=>data.value.providers.map(r=>({name:r.service,on:!!r.enabled})))
const firstRun=computed(()=>!data.value.apps.length)
const singleEnv=computed(()=>data.value.projects.filter(x=>x.project===ctx.project).length===1)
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
  {name:'طلبات الـ API',value:formatQty(requests,max),percent:pctOf(requests,max)},
  {name:'أخطاء AI وEmail',value:String(errors),percent:null as number|null},
  {name:'Local storage',value:qtyBytes(data.value.used,quota.value),percent:pctOf(data.value.used,quota.value)},
  {name:'تكلفة AI (تقدير)',value:formatQty(usd(cost),budget?usd(budget):0,'',data.value.apps.length?'blocked':'open'),percent:pctOf(cost,budget)}
 ]
})
const attention=computed(()=>{
 const rows:{level:string;title:string;note:string;section:string;label:string}[]=[]
 const add=(level:string,title:string,note:string,section:string,label:string)=>rows.push({level,title,note,section,label})
 const backup=data.value.backup
 if(!p.value.enabled)add('حرج','الـ Environment متوقف','الـ Apps ما تقدر تصل للـ services.','settings','إعدادات الـ Environment')
 if(!backup||Date.now()/1000-backup.created>604800)add('تنبيه',backup?'الـ Backup قديم':'لا يوجد Backup لهذا الـ Environment','اعمل Backup قبل تغيير البيانات.','activity','Backup')
 if(local.value>=80)add(local.value>=95?'حرج':'تنبيه','الـ Local storage وصل إلى '+Math.round(local.value)+'%','راجع الملفات قبل ما تبلغ الحد.','storage','Storage')
 if(p.value.registration&&service('auth'))add('معلومة','الـ registration مفتوح','أي مستخدم يقدر يسجّل حساب جديد.','settings','Config')
 if(pending.value)add('معلومة','Draft غير منشور','الـ Apps ما تشوف التغييرات بعد.','config','راجع')
 const settings=disk.value?.settings
 if(settings?.budget_mb&&disk.value?.total_bytes!==undefined){
  const value=percent(disk.value.total_bytes,settings.budget_mb*mib)
  if(value>=settings.warn_pct)add(value>=settings.crit_pct?'حرج':'تنبيه','المساحة الكلية وصلت إلى '+Math.round(value)+'%','حسب آخر قياس + الاستخدام الخارجي المدخل.','usage','المساحة')
 }
 for(const code of health.value)add(code==='display_errors_on'?'تنبيه':'حرج',healthText[code]||(code.startsWith('extension_missing:')?'امتداد PHP ناقص: '+code.split(':')[1]:code),'نتيجة health check للخادم.','activity','النشاط')
 return rows
})
const services=computed(()=>[
 ['config','Revision '+(p.value.revision??0)],['database',data.value.collection_count+' Collection'],
 ['storage',Math.round(local.value)+'% Local'],['auth',p.value.registration?'الـ registration مفتوح':'الـ registration مغلق'],
 ['licenses',service('require_storage')||service('require_database')?'Guards مفعّلة':'اختياري']
])
const sevIcon:Record<string,string>={'حرج':'danger','تنبيه':'alert','معلومة':'info'}
const sevTone=(l:string)=>l==='حرج'?'critical':l==='تنبيه'?'warn':'info'
const worst=computed(()=>attention.value.some(r=>r.level==='حرج')?'critical':attention.value.some(r=>r.level==='تنبيه')?'warn':'ok')
const heroText=computed(()=>({ok:'كل شي يعمل',warn:'يعمل، مع تنبيهات',critical:'يحتاج تدخلك الآن'}[worst.value]))
const today=computed(()=>{
 const sum=(m:string,k:'count'|'failures'='count')=>data.value.usage.reduce((n,r)=>n+(r.metric===m?r[k]:0),0)
 return {requests:sum('requests'),errors:sum('ai','failures')+sum('mail','failures')}
})
const steps=computed(()=>[
 {done:p.value.services.length>0,title:'فعّل الـ services اللي تحتاجها',note:'Environment '+formatEnv(ctx.env)+' منفصل عن غيره.',to:link('settings'),icon:'layers'},
 {done:data.value.apps.length>0,title:'سجّل الـ App',note:'يحدد الـ Scopes والحدود.',to:link('apps'),icon:'box'},
 ...(service('config')?[{done:data.value.published!=='[]'&&data.value.published!=='',title:'Publish للـ Config',note:'الـ App يقرأ آخر Publish فقط.',to:link('config'),icon:'code'}]:[]),
 {done:data.value.keys_active>0,title:'أصدر Key عام',note:'يدخل الـ App ليتصل بالـ API.',to:link('keys',{intent:'issue'}),icon:'key'},
 {done:!!data.value.backup,title:'اعمل Backup',note:'قبل أول مستخدمين فعليين.',to:link('activity',{tab:'backups'}),icon:'archive'}
])
const remaining=computed(()=>steps.value.filter(s=>!s.done).length)
const nextStep=computed(()=>steps.value.find(s=>!s.done))
</script>
<template>
<section class="status-strip" :data-state="worst" aria-label="حالة الـ Environment">
 <span class="dot" aria-hidden="true"></span><b class="state-word">{{heroText}}</b>
 <span class="strip-time">آخر تحديث <bdi dir="ltr">{{clock(lastRefresh)}}</bdi> ({{tzLabel}})</span>
 <dl class="strip-stats"><div><dt>الطلبات</dt><dd>{{today.requests}}</dd></div><div><dt>التخزين</dt><dd><bdi dir="ltr">{{formatBytes(data.used)}}</bdi></dd></div><div><dt>الأخطاء</dt><dd>{{today.errors}}</dd></div></dl>
</section>
<InlineBanner v-if="singleEnv" tone="info"><p>هذا الـ Project فيه Environment واحد فقط (<bdi dir="ltr">{{ctx.env}}</bdi>). أضف Environment {{ctx.env==='prod'?'Test':'Production'}} وتبقى data وKeys منفصلة.</p>
 <template #action><button type="button" class="block-btn" @click="creating='env'">أضف Environment</button></template></InlineBanner>
<section v-if="attention.length" class="ui-card" aria-labelledby="att-title">
 <h2 id="att-title" class="ui-card-title">يحتاج انتباهك <span class="count-badge">{{attention.length}}</span></h2>
 <ul class="att-list"><li v-for="r in attention" :key="r.title" class="att" :data-tone="sevTone(r.level)">
  <span class="att-tile" aria-hidden="true"><Icon :name="sevIcon[r.level]" :size="22"/></span>
  <div class="att-body"><b class="att-sev">{{r.level}}</b><span class="att-title">{{r.title}}</span><small>{{r.note}}</small></div>
  <RouterLink class="block-btn" :to="link(r.section,r.section==='activity'?{tab:'backups'}:{})">{{r.label}}</RouterLink>
 </li></ul>
</section>
<details v-if="remaining&&remaining<=steps.length/2" class="ui-card steps-collapsed"><summary>الخطوات الأولى {{steps.length-remaining}} من {{steps.length}}</summary><ol class="stepper"><li v-for="s in steps.filter(x=>!x.done)" :key="s.title" :data-next="s===nextStep||undefined"><RouterLink :to="s.to"><span class="step-text"><span>{{s.title}}</span><small>{{s.note}}</small></span><Icon class="flip" name="forward" :size="20"/></RouterLink></li></ol></details>
<section v-else-if="remaining" class="ui-card" aria-labelledby="steps-title">
 <h2 id="steps-title" class="ui-card-title">ابدأ في {{remaining}} {{remaining>2&&remaining<11?'خطوات':'خطوة'}}</h2>
 <div class="progress" role="progressbar" :aria-valuenow="steps.length-remaining" aria-valuemin="0" :aria-valuemax="steps.length" aria-label="تقدّم الإعداد"><i :style="{inlineSize:((steps.length-remaining)*100/steps.length)+'%'}"/></div>
 <small>{{steps.length-remaining}} من {{steps.length}} اكتمل</small>
 <ol class="stepper"><li v-for="s in steps" :key="s.title" :data-done="s.done||undefined" :data-next="s===nextStep||undefined">
  <RouterLink :to="s.to"><span class="step-mark" aria-hidden="true"><Icon :name="s.done?'check':s.icon" :size="20"/></span>
   <span class="step-text"><span>{{s.title}}</span><small>{{s.done?'تم':s.note}}</small></span><Icon class="flip" name="forward" :size="20"/></RouterLink></li></ol>
</section>
<h2 class="section-title">اليوم · UTC</h2>
<div class="tiles">
 <section v-for="r in cards" :key="r.name" class="tile">
  <small>{{r.name}}</small><strong>{{r.value}}</strong><Meter v-if="r.percent!==null" :label="r.name" :percent="r.percent"/>
 </section>
</div>
<section class="ui-card" aria-labelledby="health-title"><h2 id="health-title" class="ui-card-title">Health: الخادم والـ Providers</h2>
 <ul class="rows"><li><span>الخادم</span><Badge v-if="!host" tone="neutral">لم يُفحص</Badge><Badge v-else-if="!health.length" tone="ok">سليم</Badge><Badge v-else tone="danger">{{health.length}} مشكلة</Badge></li>
 <li v-if="host?.php"><span>PHP</span><bdi dir="ltr">{{host.php.version}} · {{host.php.memory_limit}} · {{host.php.max_execution_time}}s</bdi></li>
 <li v-if="host?.integrity"><span>سلامة الـ control database</span><Badge :tone="host.integrity==='ok'?'ok':'danger'">{{host.integrity==='ok'?'سليمة':'فشل الفحص'}}</Badge></li>
 <li v-for="r in providerRows" :key="r.name"><span><bdi dir="ltr">{{r.name}}</bdi></span><Badge :tone="r.on?'ok':'neutral'">{{r.on?'مفعّل':'غير مفعّل'}}</Badge></li></ul>
 <small>الفحص يقرأ إعدادات الخادم فقط ولا يتصل بالـ Providers. لTest Provider افتح <RouterLink :to="link('providers')">Providers</RouterLink>.</small></section>
<div class="panes">
 <section class="ui-card"><h2 class="ui-card-title">آخر العمليات</h2><AuditList :rows="data.audit.slice(0,8)"/><RouterLink :to="link('activity')">كل السجل</RouterLink></section>
 <section class="ui-card" aria-labelledby="svc-title"><h2 id="svc-title" class="ui-card-title">Services</h2><ul class="res-list">
  <li v-for="[key,detail] in services" :key="key"><RouterLink :to="link(key)"><span class="status-dot" :data-on="service(key)||undefined" aria-hidden="true"></span>
   <span class="res-name">{{titles[key]}}<small>{{service(key)?'مفعّلة':'متوقفة'}} · {{detail}}</small></span><Icon class="flip" name="forward" :size="18"/></RouterLink></li>
 </ul></section>
</div>
<div class="linkbar">
 <RouterLink v-if="service('config')" :to="link('config',{intent:'publish'})">Publish للـ Config</RouterLink>
 <RouterLink v-if="data.apps.length" :to="link('keys',{intent:'issue'})">أصدر Key</RouterLink>
 <RouterLink v-else :to="link('apps')">سجّل أول App</RouterLink>
 <RouterLink v-if="data.apps.some(a=>a.enabled&&a.scopes.includes('notices.read'))" :to="link('notifications',{intent:'notify'})">انشر رسالة</RouterLink>
</div>
</template>
