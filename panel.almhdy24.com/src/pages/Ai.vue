<script setup lang="ts">
import PageAction from "../components/PageAction.vue"
import {link} from '../api'
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import {ref} from 'vue'
import {data,usd,change,type View} from '../api'
const fresh=()=>({app:data.value.apps[0]?.slug||'',alias:'',model:'',provider:'openai',price_in:0,price_out:0,max_output:500,enabled:true})
const f=ref(fresh()),mode=ref('')
function edit(r?:View['routes'][number]){f.value=r?{...r,enabled:!!r.enabled}:fresh();mode.value=r?'edit':'create'}
</script>
<template>
<div class="tools"><RouterLink :to="link('providers')">Providers</RouterLink><PageAction v-if="data.apps.length"><button class="primary" @click="edit()">Add route</button></PageAction><RouterLink v-else :to="link('apps')">Register an app first</RouterLink></div>
<Grid empty="No routes yet. Add a route to let an app call an AI model." :rows="data.routes" :headers="['App','Route','Provider','Model','Max tokens','Status']" :cells="r=>[r.app,r.alias,r.provider,r.model,r.max_output,r.enabled?'Active':'Disabled']" inline v-slot="{row}"><button @click="edit(row)">Edit</button></Grid>
<p class="hint">Turn on the <code>ai.use</code> scope and set limits in <RouterLink :to="link('apps')">Apps</RouterLink>. A public key needs a user session and a license with the <code>ai</code> feature.</p>
<h2>Usage today (UTC)</h2><Grid empty="No AI requests today." :rows="data.usage.filter(r=>r.metric==='ai'||String(r.metric).startsWith('route.'))" :headers="['App','Route','Requests','Errors','Input / output','Cost (estimate)']" :cells="r=>[r.app,r.metric==='ai'?'All':r.metric.slice(6),r.count,r.failures,r.units_in+' / '+r.units_out,usd(r.cost)]"/>
<Dialog confirm="Save route" v-if="mode" title="AI Route" password :submit="password=>change('ai-route',{...f,password})" @close="mode=''">
<div class="split"><label>App<select required v-model="f.app" :disabled="mode==='edit'"><option v-for="a in data.apps" :key="a.slug" :value="a.slug">{{a.name}}</option></select><small v-if="mode==='edit'">A route cannot move to another app. Create a new route.</small></label>
<label>Route<input dir="ltr" required :readonly="mode==='edit'" v-model.trim="f.alias"></label>
<label>Provider<select v-model="f.provider"><option value="openai">OpenAI</option><option value="gemini">Gemini</option></select></label>
<label>Model<input dir="ltr" required v-model.trim="f.model"></label></div>
<p>Price in cents per million tokens. Check the provider price before you enable it.</p>
<div class="split"><label>Input price<input type="number" min="1" max="1000000" required v-model.number="f.price_in"></label><label>Output price<input type="number" min="1" max="1000000" required v-model.number="f.price_out"></label></div>
<label>Max output tokens<input type="number" min="1" max="2048" required v-model.number="f.max_output"></label>
<label class="check"><input type="checkbox" v-model="f.enabled">Enabled</label></Dialog>
</template>
