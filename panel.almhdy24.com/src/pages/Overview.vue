<script setup lang="ts">
import {link} from '../api'
import {useRouter} from 'vue-router'
import {ref,computed} from 'vue'
import {ctx,data,titles,usd,date} from '../api'
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
const router=useRouter()
const key='pins.'+ctx.project+'.'+ctx.env
const pins=ref((localStorage.getItem(key)||'apps,config,keys,ai').split(',').filter(k=>Object.hasOwn(titles,k)))
const edit=ref(false)
const cards=computed(()=>data.value.apps.map(app=>{
 const rows=data.value.usage.filter(x=>x.app===app.slug)
 return {app,usage:rows.find(x=>x.metric==='requests'),ai:rows.find(x=>x.metric==='ai'),failures:rows.reduce((n,x)=>n+(!x.metric.startsWith('route.')?x.failures:0),0)}
}))
async function save(){localStorage.setItem(key,pins.value.join(','))}
</script>
<template>
<div class="row"><bdi>{{ctx.project}} / {{ctx.env}}</bdi><button @click="edit=true">تخصيص الاختصارات</button></div>
<div class="linkbar"><RouterLink v-for="k in pins.filter(k=>router.hasRoute(k))" :key="k" :to="link(k)">{{titles[k]}}</RouterLink></div>
<h2>App Usage اليوم · UTC</h2>
<Grid :rows="cards" :headers="['App','Platform','Usage / Quota','AI Requests','AI Cost (est.)','Errors']" :cells="r=>[r.app.name+(r.app.enabled?'':' · متوقف'),r.app.platform,(r.usage?.count||0)+' / '+r.app.daily,r.ai?.count||0,usd(r.ai?.cost||0),r.failures]" empty="لم تسجّل أي App بعد."></Grid>
<div class="tools"><RouterLink v-if="router.hasRoute('apps')" :to="link('apps')">إدارة Apps ←</RouterLink></div>
<h2>آخر التغييرات</h2><Grid :rows="data.audit.slice(0,8)" :headers="['العملية','التوقيت']" :cells="a=>[a.action,date(a.created)]"/>
<Dialog confirm="احفظ الاختصارات" v-if="edit" title="اختصارات هذا الجهاز" :submit="save" @close="edit=false"><div class="split"><label v-for="(name,k) in titles" v-show="k!=='objects'" :key="k" class="check"><input type="checkbox" v-model="pins" :value="k">{{name}}</label></div></Dialog>
</template>
