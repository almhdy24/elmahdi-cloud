<script setup lang="ts">
import PageAction from "../components/PageAction.vue"
import {useRoute} from 'vue-router'
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import Badge from '../components/ui/Badge.vue'
import Button from '../components/ui/Button.vue'
import Field from '../components/ui/Field.vue'
import InlineBanner from '../components/ui/InlineBanner.vue'
import {ref,computed} from 'vue'
import {p,data,date,change,parseJsonField,formatFlagType,parseList,UiError} from '../api'
type Entry={key:string;type:string;default:unknown;rules?:unknown[]}
const entries=computed<Entry[]>(()=>parseList<Entry>(p.value.draft))
const query=ref(''),action=ref(''),key=ref(''),type=ref('boolean'),value=ref(''),rules=ref(''),enabled=ref(false),reason=ref(''),revision=ref(0),index=ref(-1)
const filtered=computed(()=>entries.value.filter(e=>e.key.includes(query.value.trim().toLowerCase())))
function open(mode:string,entry?:Entry,v=0){
 action.value=mode;revision.value=v;reason.value=''
 index.value=entry?entries.value.indexOf(entry):-1
 key.value=entry?.key||'';type.value=entry?.type||'boolean';enabled.value=entry?.default===true
 value.value=entry?(entry.type==='string'?String(entry.default):JSON.stringify(entry.default,null,2)):''
 rules.value=JSON.stringify(entry?.rules||[],null,2)
}
const labels:Record<string,string>={gate:'Maintenance and forced update',edit:'Edit value',add:'Add value',remove:'Remove value from draft?',publish:'Publish draft?',rollback:'Roll back to an earlier revision?'}
const published=computed<Entry[]>(()=>parseList<Entry>(data.value.published))
const keyError=computed(()=>key.value&&!/^[a-z][a-z0-9_]{0,63}$/.test(key.value)?'Use lowercase letters, digits and underscores, starting with a letter (max 64). Example: show_banner':'')
const find=(list:Entry[],k:string)=>list.find(e=>e.key===k)?.default
const gate=computed(()=>({
 maintenance:find(entries.value,'maintenance')===true,live:find(published.value,'maintenance')===true,
 message:String(find(entries.value,'maintenance_message')??''),min:String(find(entries.value,'min_version')??''),liveMin:String(find(published.value,'min_version')??'')
}))
const gateForm=ref({maintenance:false,message:'',min:''})
const versionOk=computed(()=>gateForm.value.min===''||/^\d{1,6}(\.\d{1,6}){0,3}$/.test(gateForm.value.min))
function openGate(){gateForm.value={maintenance:gate.value.maintenance,message:gate.value.message,min:gate.value.min};action.value='gate';reason.value=''}
function put(list:Entry[],k:string,t:string,v:unknown){
 const i=list.findIndex(e=>e.key===k),e={key:k,type:t,default:v,rules:i>=0?list[i].rules||[]:[]}
 if(i>=0)list[i]=e;else list.push(e)
}
async function saveGate(){
 if(!versionOk.value)throw new UiError('Enter the version like 1.2.0')
 const list=entries.value.slice(),f=gateForm.value
 put(list,'maintenance','boolean',f.maintenance)
 put(list,'maintenance_message','string',f.message)
 if(f.min)put(list,'min_version','string',f.min);else{const i=list.findIndex(e=>e.key==='min_version');if(i>=0)list.splice(i,1)}
 return change('draft',{draft:list})
}
async function save(){
 if(action.value==='gate')return saveGate()
 if(['publish','rollback'].includes(action.value))return change(action.value,{revision:revision.value,reason:reason.value})
 const list=entries.value.slice()
 if(action.value==='remove')list.splice(index.value,1)
 else{
  const result=type.value==='boolean'?enabled.value:type.value==='string'?value.value:parseJsonField(value.value,'Default')
  list[index.value<0?list.length:index.value]={key:key.value,type:type.value,default:result,rules:parseJsonField(rules.value,'Targeting')}
 }
 return change('draft',{draft:list})
}
if(useRoute().query.intent==='publish'&&p.value.draft!==data.value.published)open('publish')
</script>
<template>
<div class="tools"><input v-model="query" type="search" aria-label="Search keys" placeholder="Search the draft">
<button data-act="flag" @click="open('add')">Add value</button><PageAction><button data-act="publish" class="primary" title="No changes in the draft" :disabled="p.draft===data.published" @click="open('publish')">Publish</button></PageAction><small v-if="p.draft===data.published" role="status">No changes to publish</small></div>
<p class="hint">Published revision {{p.revision}} · {{p.draft===data.published?'Draft matches published':'Unpublished changes'}} · Values are visible to apps.</p>
<section class="ui-card gate" aria-label="App status">
<h2 class="ui-card-title">What users see in apps</h2>
<ul class="rows">
 <li><span>Maintenance mode</span><Badge :tone="gate.live?'danger':'ok'">{{gate.live?'On now':'Off'}}</Badge></li>
 <li><span>Minimum app version</span><Badge :tone="gate.liveMin?'warn':'neutral'"><code>{{gate.liveMin||'No minimum'}}</code></Badge></li>
</ul>
<InlineBanner v-if="gate.maintenance!==gate.live||gate.min!==gate.liveMin" tone="warn">The draft has unpublished changes. Apps do not see them until you publish.</InlineBanner>
<p class="hint">Maintenance shows your message inside the app. The minimum version forces older releases to update. The app reads the <code>status</code> field of the <code>/config</code> response.</p>
<Button @click="openGate">Edit maintenance and forced update</Button>
</section>
<Grid :rows="filtered" :headers="['Key','Type','Default','Rules']" :cells="e=>[e.key,formatFlagType(e.type),JSON.stringify(e.default),e.rules?.length||0]" v-slot="{row}">
<button @click="open('edit',row)">Edit</button><button class="danger" @click="open('remove',row)">Delete</button></Grid>
<details><summary>Published values</summary><pre>{{JSON.stringify(published,null,2)}}</pre></details>
<h2>Publish history</h2><Grid :rows="data.history" :headers="['Revision','Reason','Time']" :cells="h=>[h.revision,h.reason,date(h.created)]" v-slot="{row}"><button v-if="row.revision!==p.revision" data-act="rollback" @click="open('rollback',undefined,row.revision)">Roll back to this revision</button></Grid>
<Dialog v-if="action" :tone="action==='remove'?'danger':'default'" :confirm="action==='publish'?'Publish':action==='rollback'?'Roll back to '+revision:action==='remove'?'Remove from draft':'Save draft'" :title="labels[action]" :submit="save" @close="action=''">
<template v-if="['publish','rollback'].includes(action)">
<p v-if="revision" class="warning">Revision {{revision}} replaces the current draft.</p>
<label>Reason for the change<input name="reason" required v-model.trim="reason" maxlength="180"></label></template>
<template v-else-if="action==='gate'">
<label class="check"><input type="checkbox" v-model="gateForm.maintenance">Turn on maintenance mode</label>
<Field label="Maintenance message" hint="Shown inside the app (up to 300 characters)"><textarea v-model="gateForm.message" maxlength="300" dir="auto"/></Field>
<Field label="Minimum app version" hint="Leave empty for no forced update" :error="versionOk?'':'Use numbers and dots, like 1.2.0'"><input dir="ltr" inputmode="decimal" v-model.trim="gateForm.min" placeholder="1.2.0"></Field>
<InlineBanner tone="info">Saved to the draft. Publish it to reach apps.</InlineBanner></template>
<bdi v-else-if="action==='remove'">{{key}}</bdi>
<template v-else><label>Key<input name="key" required dir="ltr" v-model.trim="key" pattern="[a-z][a-z0-9_]{0,63}" maxlength="64" autocapitalize="none" autocomplete="off" :aria-invalid="!!keyError" aria-describedby="cfg-key-note"><small id="cfg-key-note" :class="{danger:keyError}" role="status">{{keyError||'Lowercase letters, digits and underscores, starting with a letter. Example: show_banner'}}</small></label>
<label>Type<select v-model="type"><option v-for="t in ['boolean','number','string','json']" :key="t">{{t}}</option></select></label>
<label v-if="type==='boolean'" class="check"><input type="checkbox" v-model="enabled">Enable this flag</label>
<label v-else>Default<textarea v-model="value" :class="{mono:type!=='string'}" dir="auto"/></label>
<label>Targeting (JSON)<textarea class="mono" rows="5" v-model="rules" required/></label>
<small>The first matching rule applies. Example for a boolean value</small><pre>[{"app":"mobile","platform":"android","min":"1.0","percent":25,"value":true}]</pre></template></Dialog>
</template>
