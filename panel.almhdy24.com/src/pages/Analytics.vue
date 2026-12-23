<script setup lang="ts">
import {formatQty} from '../format'
import Dialog from '../components/Dialog.vue'
import Grid from '../components/Grid.vue'
import Sheet from '../components/ui/Sheet.vue'
import {computed,ref,watch} from 'vue'
import {data,date,ctx,usd,request,run,busy,choose,type Metrics,type View} from '../api'
const crash=ref<NonNullable<typeof data.value.crashes>[number]>()
const report=ref(data.value.report)
const from=ref(report.value.from),to=ref(report.value.to),app=ref(''),search=ref(''),funnel=ref<string[]>(['','','']),funnelError=ref('')
// D5 to D8: insights from the same report.
const ins=computed(()=>report.value.insights)
const uniques=computed(()=>new Map((ins.value?.uniques??[]).map(u=>[u.name,u.uniques])))
const activeTotals=computed(()=>{const a=ins.value?.active??[];return {latest:a.length?a[a.length-1]:null,new:a.reduce((n,r)=>n+r.new,0)}})
const pct=(part:number|null,whole:number)=>part===null?'Not yet':whole?Math.round(part*100/whole)+'%':'—'
const propGroups=computed(()=>{const g=new Map<string,{value:string;count:number}[]>();for(const r of ins.value?.props??[])g.set(r.prop,[...(g.get(r.prop)??[]),{value:r.value,count:r.count}]);return [...g]})
const steps=computed(()=>(ins.value?.funnel??[]).map((s,i,all)=>({...s,ofFirst:pct(s.count,all[0]?.count??0),ofPrevious:i?pct(s.count,all[i-1].count):'—'})))
function runFunnel(){
 const chosen=funnel.value.filter(Boolean)
 funnelError.value=chosen.length<2?'Choose at least two events, in the order users do them.':''
 if(!funnelError.value)apply(report.value.offset,report.value.event)
}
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
const metricTypes=['text',...columns.map(()=>'number')] as ('text'|'number')[]
// Only the selected environment exposes its apps' budgets.
const budgetOff=computed(()=>data.value.apps.length>0&&data.value.apps.every(a=>a.ai_budget===0))
const cells=(r:Metrics,off=false)=>[r.requests,r.events,r.ai,r.failures,(r.input??0)+' / '+(r.output??0),off&&r.cost===0?formatQty(0,0,'','blocked'):usd(r.cost)]
async function apply(offset=0,event=''){
 await run(async()=>{
  const filter=offset===0&&!event?{from:from.value,to:to.value,app:app.value}:{from:report.value.from,to:report.value.to,app:report.value.app}
  const steps=funnel.value.filter(Boolean)
  const result=await request<View>('view',{section:'analytics',project:ctx.project,env:ctx.env,report:{...filter,offset,event,...(steps.length>=2?{funnel:steps}:{})}})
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
<template v-if="ins"><h2>Active installations</h2>
<p class="hint">Installations that sent at least one event with their installation key (<code>trackEvents(..., installationKey: ...)</code>). Counted once a day; only an HMAC of the key is stored.</p>
<dl class="facts"><dt>Latest day</dt><dd>{{activeTotals.latest?activeTotals.latest.active+' active ('+activeTotals.latest.day+')':'No data yet'}}</dd><dt>New in this period</dt><dd>{{activeTotals.new}}</dd></dl>
<Grid :column-types="['text','number','number']" :rows="ins.active" :headers="['Day','Active','New']" :cells="r=>[r.day,r.active,r.new]" empty="No installation sent events with its key in this period."/></template>
<h2>Usage by app</h2>
<Grid :column-types="metricTypes" :headers="['App',...columns]" :rows="apps" :cells="r=>[r.name,...cells(r)]" empty="No activity in this period. Check that the app uses a valid key."/>
<small>Cost is an estimate from route prices and may include requests without confirmed usage.</small>
<h2>Daily activity</h2>
<Grid :column-types="metricTypes" :headers="['Day',...columns]" :rows="days" :cells="r=>[r.name,...cells(r)]" empty="No active days in this period."/>
<h2>Custom events</h2>
<div class="tools"><input v-if="report.events.length" type="search" v-model.trim="search" placeholder="Search this page" aria-label="Search events"></div>
<Grid :rows="report.events.filter(e=>String(e.name).includes(search.toLowerCase()))" :headers="ins?['Event','Count','Unique installations','Last seen']:['Event','Count','Last seen']" :cells="r=>ins?[r.name,r.total,uniques.get(r.name)??'—',r.latest]:[r.name,r.total,r.latest]" empty="No matching events. To send events, add the events.write scope and call track." inline v-slot="{row}">
<button @click="apply(report.offset,row.name)">Details</button></Grid>
<small v-if="ins">Unique installations are estimated (about 3% error on large numbers).</small>
<template v-if="ins"><h2>Retention</h2>
<p class="hint">Installations grouped by the day they first sent an event, and how many came back one day and seven days later.</p>
<Grid :rows="ins.retention" :headers="['First day','Installations','Day 1','Day 7']" :cells="r=>[r.day,r.size,pct(r.d1,r.size),pct(r.d7,r.size)]" empty="No new installations in this period."/>
<h2>Funnel</h2>
<p class="hint">Installations that did each step for the first time on or after the day of the previous step, starting in this period.</p>
<form class="tools filters funnel" @submit.prevent="runFunnel"><label v-for="(_,i) in funnel" :key="i">Step {{i+1}}<select v-model="funnel[i]"><option value="">{{i<2?'Choose an event':'None'}}</option><option v-for="e in report.events" :key="e.name" :value="e.name">{{e.name}}</option></select></label>
<button type="button" v-if="funnel.length<5" @click="funnel.push('')">Add step</button><button class="primary" :disabled="busy">Show funnel</button></form>
<p v-if="funnelError" class="danger" role="alert">{{funnelError}}</p>
<Grid v-if="steps.length" :rows="steps" :headers="['Step','Installations','Of first step','Of previous step']" :cells="r=>[r.name,r.count,r.ofFirst,r.ofPrevious]"/></template>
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
<Grid :rows="report.daily" :headers="['Day','App','Count']" :cells="r=>[r.day,r.app,r.count]"/>
<template v-if="ins"><h3>Properties</h3><p v-if="!propGroups.length" class="hint">This event was sent without properties. Use <code>CloudEvent('{{report.event}}', {'plan': 'pro'})</code>.</p>
<div v-for="[prop,values] in propGroups" :key="prop"><h4><code>{{prop}}</code></h4><Grid :rows="values" :headers="['Value','Count']" :cells="r=>[r.value,r.count]"/></div>
<h3>By app version</h3><Grid :rows="ins.versions" :headers="['Version','Count']" :cells="r=>[r.version,r.count]" empty="No version was sent with this event."/></template></Dialog>
<div v-if="report.offset||report.more" class="tools"><small v-if="report.rows.length" role="status">Showing {{report.offset+1}} to {{report.offset+report.rows.length}}</small><button v-if="report.offset" @click="from=report.from;to=report.to;app=report.app;apply(report.offset-50)">Previous</button><button v-if="report.more" @click="apply(report.offset+50)">Next</button></div>
<h2>Compare environments</h2><p class="hint">Total of all apps in the project for this period.</p>
<Grid :column-types="metricTypes" :rows="report.environments" :headers="['Environment',...columns]" :cells="r=>[r.env,...cells(r,r.env===ctx.env&&budgetOff)]" inline v-slot="{row}">
<button v-if="row.env!==ctx.env" @click="choose(ctx.project,row.env)">Open</button><span v-else class="action-label">Current</span></Grid>
</div></template>
