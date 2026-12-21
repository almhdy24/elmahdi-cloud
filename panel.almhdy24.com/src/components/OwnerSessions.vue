<script setup lang="ts">
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import {ref,onMounted} from 'vue'
import {data,date,request,run,clear,busy} from '../api'
type Session={current:boolean;id:string;seen:number;created:number;expires:number}
const sessions=ref<Session[]>(),id=ref('')
type Probe={detected_ip:string;remote_addr:string;proxy_headers_present:string[];trusted_proxies:string[];verdict:string;advice:string;rate_limit:{key:string;limit_per_minute:number;used:number|null;resets_in:number|null}}
const probe=ref<Probe>()
const check=()=>run(async()=>{probe.value=await request<Probe>('client-info')})
async function load(){sessions.value=(await request<{sessions:Session[]}>('sessions')).sessions}
onMounted(load)
async function end(){return run(async()=>{if(id.value==='all'){await request('logout-all');clear()}else{await request('disconnect-session',{id:id.value});await load()}})}
</script>
<template>
<div class="tools"><p>Owner sessions · {{data.keys_active}} active API keys in this environment</p><button class="danger" @click="id='all'">Log out everywhere</button></div>
<Grid v-if="sessions" :rows="sessions" :headers="['Started','Last used','Expires']" :cells="s=>[date(s.created),date(s.seen),date(s.expires)]" inline v-slot="{row}">
<span v-if="row.current">Current session</span><button v-else @click="id=row.id">End session</button></Grid>
<Dialog v-if="id" :tone="id==='all'?'danger':'default'" :confirm="id==='all'?'Log out everywhere':'End session'" 
:description="id==='all'?'Every owner session ends, including this one. Signing in again needs your password and a one-time code.':'That device is signed out immediately.'" :title="id==='all'?'Log out everywhere?':'End this session?'" :submit="end" @close="id=''"/>
<section class="ui-card" aria-labelledby="client-check"><h2 id="client-check" class="ui-card-title">How the server sees this device</h2>
<p class="hint">Rate limits count requests per address. Run this from Wi-Fi and again from mobile data: the address must differ. If it never changes, or shows a private address, the host proxy hides the real one (see the deployment notes).</p>
<div class="actions"><button :disabled="busy" @click="check">Check connection</button></div>
<dl v-if="probe"><dt>Address used for limits</dt><dd dir="ltr"><bdi>{{probe.detected_ip}}</bdi></dd>
<dt>Address of the direct peer</dt><dd dir="ltr"><bdi>{{probe.remote_addr}}</bdi></dd>
<dt>Proxy headers present</dt><dd dir="ltr"><bdi>{{probe.proxy_headers_present.join(', ')||'none'}}</bdi></dd>
<dt>Trusted proxies</dt><dd dir="ltr"><bdi>{{probe.trusted_proxies.join(', ')||'none configured'}}</bdi></dd>
<dt>Rate-limit bucket</dt><dd dir="ltr"><bdi>{{probe.rate_limit.key}}</bdi> · {{probe.rate_limit.used??0}} of {{probe.rate_limit.limit_per_minute}} used this minute</dd></dl>
<p v-if="probe" role="status">{{probe.advice}}</p></section>
</template>
