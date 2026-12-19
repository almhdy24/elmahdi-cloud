<script setup lang="ts">
import {computed} from 'vue'
import {busy,choose,ctx,data,loading,formatEnv} from '../api'
defineProps<{showTarget?:boolean}>()
defineEmits<{create:[];createEnv:[]}>()
const environments=computed(()=>data.value.projects.filter(x=>x.project===ctx.project))
const projects=computed(()=>[...new Set(data.value.projects.map(x=>x.project))])
const others=computed(()=>environments.value.filter(x=>!['test','prod'].includes(x.env)))
function selectProject(event:Event){
 const project=(event.target as HTMLSelectElement).value
 const choices=data.value.projects.filter(x=>x.project===project)
 const env=choices.find(x=>x.env===ctx.env)||choices.find(x=>x.env==='test')||choices[0]
 if(env)choose(project,env.env)
}
</script>
<template>
<div class="scope-picker">
 <label>Project<select :id="showTarget?'switch-mobile':'switch'" :value="ctx.project" :disabled="busy||loading" @change="selectProject">
  <option v-for="id in projects" :key="id" :value="id">{{id}}</option>
 </select></label>
 <div class="segments" role="group" aria-label="Environment">
  <button v-for="e in environments.filter(x=>['test','prod'].includes(x.env))" :key="e.env" :disabled="busy" :aria-pressed="ctx.env===e.env" :data-env="e.env" class="env" @click="choose(ctx.project,e.env)">{{formatEnv(e.env)}}</button>
  <select v-if="others.length" aria-label="Environments أخرى" :value="others.some(x=>x.env===ctx.env)?ctx.env:''" :disabled="busy"  @change="choose(ctx.project,($event.target as HTMLSelectElement).value)">
   <option value="" disabled>أخرى</option><option v-for="e in others" :key="e.env" :value="e.env">{{e.env}}</option>
  </select>
 </div>
 <label v-if="showTarget&&data.apps.length">النطاق<select :value="ctx.target" :disabled="busy" @change="choose(ctx.project,ctx.env,($event.target as HTMLSelectElement).value)">
  <option value="">الـ Project · مشترك</option><option v-for="a in data.apps" :key="a.slug" :value="a.slug">{{a.name}} · {{a.platform}}</option>
 </select></label>
 <button class="new-project" @click="$emit('createEnv')">أضف Environment لهذا الـ Project</button>
 <button class="new-project" @click="$emit('create')">Project جديد</button>
</div>
</template>
