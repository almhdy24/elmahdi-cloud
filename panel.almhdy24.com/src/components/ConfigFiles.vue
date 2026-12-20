<script setup lang="ts">
import {computed,ref} from 'vue'
import {api,ctx,data,p} from '../api'
import {buildConfig,serialize,fileName,placement,webSnippet,dartSnippet,ConfigError,SERVER_ONLY_SCOPES} from '../cloudConfig'
import CodeSnippet from './ui/CodeSnippet.vue'
// The key is on screen only once: the console keeps its hash, so this file can be built right now and never again.
const props=defineProps<{app:string;keyValue:string;scopes?:string[]}>()
const state=ref('')
const row=computed(()=>data.value.apps.find(a=>a.slug===props.app))
const built=computed(()=>{
 const a=row.value
 if(!a)return {error:'The app is not in the list yet. Reload the page, then rotate its key to get a new file.'}
 try{
  const scopes=(props.scopes?.length?props.scopes:a.scopes).filter(s=>a.scopes.includes(s)&&!SERVER_ONLY_SCOPES.includes(s))
  const config=buildConfig({project:ctx.project,environment:ctx.env,app:a.slug,platform:a.platform,client:a.client,origin:a.origin,apiBase:api,key:props.keyValue,services:p.value.services,scopes})
  return {config,text:serialize(config),error:''}
 }catch(e){return {error:e instanceof ConfigError?e.message:'The file could not be built.'}}
})
const name=computed(()=>fileName(row.value?.platform||'other'))
function download(){
 const b=built.value
 if(!b.text)return
 const url=URL.createObjectURL(new Blob([b.text],{type:'application/json'}))
 const a=document.createElement('a')
 a.href=url;a.download=name.value;a.rel='noopener'
 document.body.appendChild(a);a.click();a.remove()
 setTimeout(()=>URL.revokeObjectURL(url),4000)
 state.value='Downloaded '+name.value
}
async function copy(){
 if(!built.value.text)return
 try{await navigator.clipboard.writeText(built.value.text);state.value='Copied'}
 catch{state.value='Could not copy automatically. Select the text below and copy it.'}
}
</script>
<template>
<section class="config-files" aria-labelledby="config-title">
 <h3 id="config-title">Config file</h3>
 <p v-if="built.error" class="warning" role="status">{{built.error}}</p>
 <template v-else-if="built.config">
  <p class="hint">Like google-services.json: one file with this app's identity and public key. <bdi>{{name}}</bdi> · {{placement(built.config.platform)}} It never holds a server key.</p>
  <div class="tools"><button type="button" class="primary" @click="download">Download {{name}}</button><button type="button" @click="copy">Copy file</button></div>
  <small role="status">{{state}}</small>
  <pre tabindex="0" dir="ltr" :aria-label="name">{{built.text}}</pre>
  <CodeSnippet v-if="built.config.platform==='web'" lang="html" label="Web snippet" :code="webSnippet(built.config)"/>
  <CodeSnippet v-else lang="dart" label="Flutter" :code="dartSnippet(built.config)"/>
 </template>
</section>
</template>
