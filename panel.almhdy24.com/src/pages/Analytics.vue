<script setup lang="ts">
import Dialog from '../components/Dialog.vue'
import Grid from '../components/Grid.vue'
import Sheet from '../components/ui/Sheet.vue'
import {computed,ref,watch} from 'vue'
import {data,date,ctx,usd,request,run,busy,choose,type Metrics,type View} from '../api'
const crash=ref<NonNullable<typeof data.value.crashes>[number]>()
const report=ref(data.value.report)
const from=ref(report.value.from),to=ref(report.value.to),app=ref(''),search=ref('')
watch(()=>data.value?.report,value=>{
 if(value&&report.value.from===value.from&&report.value.to===value.to&&!report.value.app)report.value=value
})
const blank=():Metrics=>({requests:0,events:0,ai:0,failures:0,cost:0,input:0,output:0})
const metrics=Object.keys(blank()) as (keyof Metrics)[]
function grouped(field:'day'|'app'){
 const result=new Map<string,Metrics>()
 for(const row of report.value.rows){
  const key=row[field],totals=result.get(key)||blank()
  for(const m of metrics)totals[m]+=row[m]
  result.set(key,totals)
 }
 return Array.from(result,([name,r])=>({name,...r}))
}
const days=computed(()=>grouped('day'))
const apps=computed(()=>grouped('app').sort((a,b)=>b.requests-a.requests))
const current=computed(()=>report.value.app||'كل الـ Apps')
const columns=['طلبات API','Events','طلبات AI','أخطاء AI','الإدخال / الإخراج','تكلفة AI (تقدير)']
const cells=(r:Metrics)=>[r.requests,r.events,r.ai,r.failures,(r.input??0)+' / '+(r.output??0),usd(r.cost)]
async function apply(offset=0,event=''){
 await run(async()=>{
  const filter=offset===0&&!event?{from:from.value,to:to.value,app:app.value}:{from:report.value.from,to:report.value.to,app:report.value.app}
  const result=await request<View>('view',{section:'analytics',project:ctx.project,env:ctx.env,report:{...filter,offset,event}})
  report.value=result.report;search.value=''
 })
}
function range(length:number){
 const date=new Date(report.value.today+'T00:00:00Z')
 date.setUTCDate(date.getUTCDate()-length+1)
 from.value=date.toISOString().slice(0,10);to.value=report.value.today
 return apply()
}
</script>
<template>
<div class="analytics"><form class="tools filters" @submit.prevent="apply()">
<label>من<input type="date" name="from" v-model="from" :min="report.minimum" :max="report.today" required></label>
<label>إلى<input type="date" name="to" v-model="to" :min="from" :max="report.today" required></label>
<label>App<select v-model="app" name="app"><option value="">الكل</option><option v-for="a in data.apps" :key="a.slug" :value="a.slug">{{a.name}} · {{a.slug}}</option></select></label>
<button class="primary" :disabled="busy">تطبيق</button>
<div class="presets"><button type="button" v-for="n in [1,7,30]" :key="n" :disabled="busy" @click="range(n)">{{n===1?'اليوم':n===7?'7 أيام':'30 يوماً'}}</button></div></form>
<p><bdi>{{report.from}} → {{report.to}} UTC</bdi> · <bdi>{{ctx.env}}</bdi> · <bdi>{{current}}</bdi></p>
<h2>الاستخدام لكل App</h2>
<Grid :headers="['App',...columns]" :rows="apps" :cells="r=>[r.name,...cells(r)]" empty="لا نشاط في هذه الفترة. تأكد أن الـ App يستخدم Key صحيح."/>
<small>التكلفة تقدير حسب أسعار الـ Route، وقد تشمل طلبات بدون usage مؤكد.</small>
<h2>النشاط اليومي</h2>
<Grid :headers="['اليوم',...columns]" :rows="days" :cells="r=>[r.name,...cells(r)]" empty="لا أيام نشطة في الفترة."/>
<h2>Custom Events</h2>
<div class="tools"><input v-if="report.events.length" type="search" v-model.trim="search" placeholder="بحث في الصفحة" aria-label="بحث في الـ Events"></div>
<Grid :rows="report.events.filter(e=>String(e.name).includes(search.toLowerCase()))" :headers="['Event','العدد','آخر ظهور']" :cells="r=>[r.name,r.total,r.latest]" empty="لا Events مطابقة. لإرسالها أضف الـ scope ⁦events.write⁩ واستدعِ ⁦track⁩." v-slot="{row}">
<button @click="apply(report.offset,row.name)">يومياً</button></Grid>
<h2>Crashes</h2>
<p class="hint">الـ Crashes بنفس الـ fingerprint تتجمّع في سطر واحد مع counter، الأحدث أولاً.</p>
<Grid :rows="data.crashes||[]" :headers="['App','Message','الإصدار','المرات','آخر ظهور']" :cells="r=>[r.app,r.message,r.version||'—',r.total,date(r.last)]" empty="لا crashes مسجّلة. أصدر Key بـ scope ⁦crash.write⁩ واستدعِ ⁦reportCrash⁩." v-slot="{row}"><button @click="crash=row">التفاصيل</button></Grid>
<Sheet v-if="crash" :title="crash.message" @close="crash=undefined">
 <dl class="facts"><dt>App</dt><dd>{{crash.app}}</dd><dt>الإصدار</dt><dd><bdi dir="ltr">{{crash.version||'—'}}</bdi></dd><dt>Platform</dt><dd>{{crash.platform||'—'}}</dd>
 <dt>عدد المرات</dt><dd>{{crash.total}}</dd><dt>أول ظهور</dt><dd>{{date(crash.first)}}</dd><dt>آخر ظهور</dt><dd>{{date(crash.last)}}</dd></dl>
 <h3>Stack</h3><pre v-if="crash.stack">{{crash.stack}}</pre><p v-else>الـ App لم يرسل stack.</p>
 <small>الـ fingerprint = message + أول 4 أسطر من الـ stack. لا ترسل بيانات شخصية.</small>
</Sheet>
<Dialog v-if="report.event" :title="'Event · '+report.event" @close="report.event=''">
<Grid :rows="report.daily" :headers="['اليوم','App','العدد']" :cells="r=>[r.day,r.app,r.count]"/></Dialog>
<div class="tools"><button v-if="report.offset" @click="from=report.from;to=report.to;app=report.app;apply(report.offset-50)">السابق</button><button v-if="report.more" @click="apply(report.offset+50)">التالي</button></div>
<h2>مقارنة الـ Environments</h2><p>إجمالي كل Apps الـ Project في هذه الفترة.</p>
<Grid :rows="report.environments" :headers="['Environment',...columns]" :cells="r=>[r.env,...cells(r)]" v-slot="{row}">
<button v-if="row.env!==ctx.env" @click="choose(ctx.project,row.env)">فتح</button><span v-else>الحالية</span></Grid>
</div></template>
