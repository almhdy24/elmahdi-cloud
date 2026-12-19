<script setup lang="ts">
import {computed,ref,onMounted} from 'vue'
import {busy,ctx,date,formatBytes,request,run,inform} from '../api'
import {type Budget,type Category,type Snapshot,categories,mib,percent,readDisk} from '../disk'
import Meter from '../components/Meter.vue'
import Dialog from '../components/Dialog.vue'
import Grid from '../components/Grid.vue'
const snapshot=ref<Snapshot>(),editing=ref(false)
const form=ref<Budget>({budget_mb:null,external_mb:0,warn_pct:80,crit_pct:95,version:0})
const settings=computed(()=>snapshot.value!.settings)
const used=computed(()=>percent(snapshot.value!.total_bytes,(settings.value.budget_mb||0)*mib))
const fields:Category[]=['database','files','mail','analytics','backups','logs']
const apps=computed(()=>snapshot.value!.projects.flatMap(project=>project.apps.map(app=>{
 const remote=snapshot.value!.remote.find(r=>r.project===project.project&&r.env===project.env&&r.app===app.slug)
 const cloud=remote?.bytes||0
 return {...app,scope:[project.project,project.env,app.slug].join('/'),cloud,
  over:app.by_category.files>=app.local_mb*mib&&app.by_category.files>0||cloud>=app.storage_mb*mib&&cloud>0}
})).sort((a,b)=>b.bytes-a.bytes))
const history=computed(()=>snapshot.value!.history.filter(r=>r.day>=new Date(Date.now()-29*86400000).toISOString().slice(0,10)))
const trend=computed(()=>{
 const values=history.value.map(r=>r.bytes)
 const low=Math.min(...values),high=Math.max(...values)
 const points=values.map((n,i)=>[6+i*288/Math.max(values.length-1,1),84-74*(n-low)/Math.max(high-low,1)].join(',')).join(' ')
 return {points,low,high,last:values[values.length-1]}
})
async function reload(force:boolean){
 await run(async()=>{
  const previous=snapshot.value?.measured_at
  snapshot.value=await readDisk(force)
  if(force&&snapshot.value.measured_at===previous)inform('آخر قياس منذ أقل من دقيقة.')
 })
}
function edit(){form.value={...settings.value};editing.value=true}
async function save(){
 await run(async()=>{
  await request('disk-settings',{project:ctx.project,env:ctx.env,...form.value})
  snapshot.value=await readDisk()
  inform('حُفظت الميزانية')
 })
}
onMounted(()=>reload(false))
</script>
<template>
<div class="tools"><small v-if="snapshot">آخر قياس {{date(snapshot.measured_at)}} · {{(snapshot.duration_ms/1000).toFixed(2)}} ث</small>
 <button :disabled="busy" @click="reload(true)">{{busy?'جارٍ القياس…':'قياس الآن'}}</button></div>
<template v-if="snapshot">
 <p class="warning" v-if="snapshot.partial">{{snapshot.timeout?'القياس غير مكتمل: انتهت المهلة':'القياس غير مكتمل. تعذّرت قراءة بعض البيانات.'}} {{snapshot.errors.map(k=>categories[k]).join('، ')}}</p>
 <section class="surface">
  <div class="row"><h2>الاستخدام الكلي · كل المشاريع</h2><button @click="edit">تعديل الميزانية</button></div>
  <strong>{{formatBytes(snapshot.total_bytes)}} <template v-if="settings.budget_mb">من {{formatBytes(settings.budget_mb*mib)}}</template></strong>
  <Meter v-if="settings.budget_mb" label="استخدام القرص" :percent="used" :warn="settings.warn_pct" :crit="settings.crit_pct"/>
  <p v-else>أدخل ميزانية الاستضافة من Plesk لتفعيل التنبيهات.</p>
  <p>المنصة · قياس مباشر {{formatBytes(snapshot.local_bytes)}} · استخدام آخر يدوي {{formatBytes(settings.external_mb*mib)}}</p>
  <h2>توزيع مساحة المنصة</h2>
  <div class="breakdown" aria-hidden="true"><span v-for="c in snapshot.categories" :key="c.key" :class="c.key" :style="{flexGrow:c.bytes}"></span></div>
  <ul class="legend"><li v-for="c in snapshot.categories" :key="c.key"><i :class="c.key"></i>{{categories[c.key]}} <bdi :title="c.estimate?'تقديري':'قياس مباشر'">{{c.estimate?'~':''}}{{formatBytes(c.bytes)}} · {{percent(c.bytes,snapshot.local_bytes).toFixed(1)}}%</bdi></li></ul>
  <small>~ تقديري. توزيع محتوى SQLite لا يضيف مساحة فوق حجم الملف.</small>
 </section>
 <h2>حسب التطبيق</h2>
 <p class="hint">الحصة تخص الملفات. بيانات الحسابات المشتركة تظهر ضمن المساحة غير المنسوبة.</p>
 <Grid :rows="apps" :headers="['Project / Env / App',...fields.map(k=>categories[k]),'الإجمالي','الحصة Local / R2']"
  :cells="a=>[a.scope,...fields.map(k=>(a.estimate.includes(k)?'~':'')+formatBytes(a.by_category[k])),formatBytes(a.bytes),(a.over?'بلغ الحد · ':'')+formatBytes(a.local_mb*mib)+' / '+formatBytes(a.storage_mb*mib)]"/>
 <p v-for="a in apps.filter(a=>a.over)" :key="a.scope" class="warning"><bdi>{{a.scope}}</bdi> بلغ حدّ الملفات.</p>
 <h2>حسب البيئة</h2>
 <Grid :rows="snapshot.projects" :headers="['Project','Environment','المساحة المنسوبة','غير منسوبة لتطبيق']" :cells="r=>[r.project,r.env,formatBytes(r.bytes),formatBytes(r.unattributed_bytes)]"/>
 <div class="panes">
  <section class="surface"><h2>آخر 30 يوماً</h2>
   <template v-if="history.length"><svg v-if="history.length>1" aria-hidden="true" viewBox="0 0 300 94"><polyline fill="none" stroke="currentColor" stroke-width="2" :points="trend.points"/></svg>
   <p>الأدنى {{formatBytes(trend.low)}} · الأعلى {{formatBytes(trend.high)}} · الأخير {{formatBytes(trend.last)}}</p>
   <small>الإجمالي عند آخر قياس مكتمل لكل يوم. الأيام دون قياس غير مدرجة.</small></template><p v-else>لم يُسجّل قياس كامل بعد.</p>
  </section>
  <section class="surface"><h2>Cloudflare R2 · خارج القرص</h2>
   <Grid :rows="snapshot.remote" :headers="['النطاق','الملفات','الحجم المسجّل']" :cells="r=>[[r.project,r.env,r.app].join('/'),r.files,formatBytes(r.bytes)]"/>
  </section>
 </div>
 <small v-if="snapshot.partition.free_bytes!==null">مساحة الخادم المشتركة، للعلم فقط · المتاح {{formatBytes(snapshot.partition.free_bytes)}}</small>
 <Dialog v-if="editing" title="ميزانية الاستضافة" confirm="احفظ الميزانية" :submit="save" @close="editing=false">
  <label>الميزانية من Plesk · MiB<input v-model.number="form.budget_mb" type="number" required min="1" max="1048576"></label>
  <label>استخدام آخر · صناديق البريد ومواقع أخرى (MiB)<input v-model.number="form.external_mb" type="number" required min="0" max="1048576"></label>
  <div class="split"><label>تنبيه %<input v-model.number="form.warn_pct" type="number" required min="50" max="99"></label>
  <label>حرج %<input v-model.number="form.crit_pct" type="number" required :min="form.warn_pct+1" max="100"></label></div>
 </Dialog>
</template>
</template>
