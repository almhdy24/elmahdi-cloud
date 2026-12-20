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
const current=computed(()=>report.value.app||'All apps')
const columns=['API requests','Events','AI requests','AI errors','Tokens in / out','AI cost (estimate)']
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
<label>From<input type="date" name="from" v-model="from" :min="report.minimum" :max="report.today" required></label>
<label>To<input type="date" name="to" v-model="to" :min="from" :max="report.today" required></label>
<label>App<select v-model="app" name="app"><option value="">All</option><option v-for="a in data.apps" :key="a.slug" :value="a.slug">{{a.name}} · {{a.slug}}</option></select></label>
<button class="primary" :disabled="busy">Apply</button>
<div class="presets"><button type="button" v-for="n in [1,7,30]" :key="n" :disabled="busy" @click="range(n)">{{n===1?'Today':n===7?'Last 7 days':'Last 30 days'}}</button></div></form>
<p><bdi>{{report.from}} → {{report.to}} UTC</bdi> · <bdi>{{ctx.env}}</bdi> · <bdi>{{current}}</bdi></p>
<h2>Usage by app</h2>
<Grid :headers="['App',...columns]" :rows="apps" :cells="r=>[r.name,...cells(r)]" empty="No activity in this period. Check that the app uses a valid key."/>
<small>Cost is an estimate from route prices and may include requests without confirmed usage.</small>
<h2>Daily activity</h2>
<Grid :headers="['Day',...columns]" :rows="days" :cells="r=>[r.name,...cells(r)]" empty="No active days in this period."/>
<h2>Custom events</h2>
<div class="tools"><input v-if="report.events.length" type="search" v-model.trim="search" placeholder="Search this page" aria-label="Search events"></div>
<Grid :rows="report.events.filter(e=>String(e.name).includes(search.toLowerCase()))" :headers="['Event','Count','Last seen']" :cells="r=>[r.name,r.total,r.latest]" empty="No matching events. To send events, add the events.write scope and call track." inline v-slot="{row}">
<button @click="apply(report.offset,row.name)">View by day</button></Grid>
<h2>Crashes</h2>
<p class="hint">Crashes with the same fingerprint fold into one row with a counter. Newest first.</p>
<Grid :rows="data.crashes||[]" :headers="['App','Message','Version','Count','Last seen']" :cells="r=>[r.app,r.message,r.version||'—',r.total,date(r.last)]" empty="No crashes recorded. Issue a key with the crash.write scope and call reportCrash." inline v-slot="{row}"><button @click="crash=row">Details</button></Grid>
<Sheet v-if="crash" :title="crash.message" @close="crash=undefined">
 <dl class="facts"><dt>App</dt><dd>{{crash.app}}</dd><dt>Version</dt><dd><code>{{crash.version||'—'}}</code></dd><dt>Platform</dt><dd>{{crash.platform||'—'}}</dd>
 <dt>Count</dt><dd>{{crash.total}}</dd><dt>First seen</dt><dd>{{date(crash.first)}}</dd><dt>Last seen</dt><dd>{{date(crash.last)}}</dd></dl>
 <h3>Stack</h3><pre v-if="crash.stack">{{crash.stack}}</pre><p v-else>The app did not send a stack.</p>
 <small>The fingerprint is the message plus the first 4 stack lines. Do not send personal data.</small>
</Sheet>
<Dialog v-if="report.event" :title="'Daily counts for '+report.event" @close="report.event=''">
<Grid :rows="report.daily" :headers="['Day','App','Count']" :cells="r=>[r.day,r.app,r.count]"/></Dialog>
<div v-if="report.offset||report.more" class="tools"><small v-if="report.rows.length" role="status">Showing {{report.offset+1}} to {{report.offset+report.rows.length}}</small><button v-if="report.offset" @click="from=report.from;to=report.to;app=report.app;apply(report.offset-50)">Previous</button><button v-if="report.more" @click="apply(report.offset+50)">Next</button></div>
<h2>Compare environments</h2><p class="hint">Total of all apps in the project for this period.</p>
<Grid :rows="report.environments" :headers="['Environment',...columns]" :cells="r=>[r.env,...cells(r)]" inline v-slot="{row}">
<button v-if="row.env!==ctx.env" @click="choose(ctx.project,row.env)">Open</button><span v-else>Current</span></Grid>
</div></template>
