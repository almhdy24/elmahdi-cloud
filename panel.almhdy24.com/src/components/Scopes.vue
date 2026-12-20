<script setup lang="ts">
const props=defineProps<{options:string[];presets?:{label:string;scopes:string[]}[];descriptions?:Record<string,string>}>()
function apply(preset:string[]){
 scopes.value=[...scopes.value.filter(s=>!props.options.includes(s)),...preset.filter(s=>props.options.includes(s))]
}
const scopes=defineModel<string[]>({required:true})
</script>
<template><fieldset><legend>Scopes</legend>
<div v-if="presets" class="tools"><button v-for="item in presets" type="button" :key="item.label" :disabled="!item.scopes.every(s=>options.includes(s))" :title="item.scopes.every(s=>options.includes(s))?undefined:'The app does not have all of these scopes'" @click="apply(item.scopes)">{{item.label}}</button></div><small v-if="presets&&presets.some(i=>!i.scopes.every(s=>options.includes(s)))" role="status">A dimmed preset needs scopes this app does not have. Add them in Apps, then Edit.</small><div class="split" dir="ltr">
<label v-for="s in options" :key="s" class="check"><input type="checkbox" v-model="scopes" :value="s"><span>{{s}}<small v-if="descriptions?.[s]">{{descriptions[s]}}</small></span></label>
</div><p v-if="!options.length">No scopes are available for this type.</p></fieldset></template>
