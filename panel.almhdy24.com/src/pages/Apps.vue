<script setup lang="ts">
import {link} from '../api'
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import Scopes from '../components/Scopes.vue'
import {ref} from 'vue'
import {data,api,change,ctx,formatPlatform,type App} from '../api'
const fresh=()=>({app:'',enabled:true,edit:false,name:'',client:'',platform:'android',origin:'',share_auth:false,share_data:false,scopes:['config.read','flags.read'],daily:1000,default_storage:null as string|null,allowed_backends:[] as string[],local_mb:5,storage_mb:10,ai_daily:0,ai_budget:0,mail_daily:0})
const f=ref(fresh()),editing=ref(false),info=ref<App>()
function edit(a?:App){
 f.value=a?{...a,allowed_backends:[...a.allowed_backends],edit:true,app:a.slug,enabled:!!a.enabled,share_auth:!!a.share_auth,share_data:!!a.share_data,scopes:[...a.scopes]}:fresh()
 editing.value=true
}
function save(password:string){return change('application',{...f.value,origin:f.value.platform==='web'?f.value.origin:'',password})}
const storageScopes=['files.read','files.write','objects.read','objects.write']
function toggleStorage(backend:string,enable:boolean){
 const prefix=backend==='local'?'files.':'objects.'
 const m=f.value
 if(enable){
  m.allowed_backends.push(backend)
  if(m.allowed_backends.length===1)m.default_storage=backend
  if(!m.scopes.some(s=>s.startsWith(prefix)))m.scopes.push(prefix+'read')
 }else{
  m.allowed_backends=m.allowed_backends.filter(s=>s!==backend)
  if(m.default_storage===backend)m.default_storage=m.allowed_backends[0]||null
  m.scopes=m.scopes.filter(s=>!s.startsWith(prefix))
 }
}
const limits=[['daily','API requests',1,100000],['ai_daily','AI requests',0,5000],['ai_budget','AI budget (µUSD)',0,100000000],['mail_daily','Email',0,500]] as const
</script>
<template>
<div class="tools"><p>لكل App هوية وصلاحيات مستقلة داخل هذه البيئة.</p><button class="primary" @click="edit()">تسجيل App</button></div>
<Grid :rows="data.apps" :headers="['App','App ID','Platform','Identity','Authentication','Data','Storage','الحالة']" :cells="a=>[a.name,a.slug,formatPlatform(a.platform),a.client,a.share_auth?'مشترك':'خاص',a.share_data?'مشتركة':'خاصة',a.default_storage||'Off',a.enabled?'نشط':'متوقف']" empty="سجّل أول App للحصول على إعدادات الاتصال." ><template #default="{row}">
<button @click="info=row">ربط</button><button @click="edit(row)">إدارة</button></template><template #empty><button class="primary" @click="edit()">تسجيل أول App</button></template></Grid>
<Dialog v-if="info" :title="info.name" @close="info=undefined">
<p>Default Storage · {{info.default_storage||"Off"}} · <code>/app-storage</code></p><p>Base URL</p><pre>{{api}}projects/{{ctx.project}}/envs/{{ctx.env}}/apps/{{info.slug}}</pre>
<p v-if="info.origin">Web Origin · <bdi>{{info.origin}}</bdi></p>
<pre>{{info.scopes.join('\n')}}</pre>
<RouterLink :to="link('keys')">إدارة API Keys</RouterLink></Dialog>
<Dialog v-if="editing" :confirm="f.edit?'احفظ التغييرات':'سجّل التطبيق'"  :title="f.edit?'إدارة App':'تسجيل App'" password wide :submit="save" @close="editing=false">
<div class="split"><label>الاسم<input required maxlength="80" v-model.trim="f.name" name="name"></label>
<label>App ID<input dir="ltr" required :readonly="f.edit" v-model.trim="f.app" name="app" placeholder="mobile-prod"></label>
<label>Platform<select dir="ltr" :disabled="f.edit" v-model="f.platform"><option v-for="x in ['android','ios','web','macos','windows','linux','server','other']" :key="x">{{x}}</option></select></label>
<label>{{f.platform==='android'?'Package name':f.platform==='ios'?'Bundle ID':'Client ID'}}<input dir="ltr" required :readonly="f.edit" v-model.trim="f.client" name="client"></label></div>
<label v-if="f.platform==='web'">Web Origin<input dir="ltr" placeholder="https://app.example.org" type="url" v-model.trim="f.origin" required></label>
<label class="check"><input type="checkbox" v-model="f.enabled">تفعيل App</label>
<fieldset :disabled="f.edit"><legend>مشاركة دائمة داخل Environment</legend>
<label class="check"><input type="checkbox" v-model="f.share_auth" @change="!f.share_auth&&(f.share_data=false)">مشاركة حسابات Project</label>
<label class="check"><input type="checkbox" :disabled="!f.share_auth" v-model="f.share_data">مشاركة Database وStorage المحلي</label>
<small>تُحدّد الهوية والمشاركة عند التسجيل فقط. تُحفظ ملفات R2 لكل App على حدة.</small></fieldset>
<fieldset><legend>Allowed Backends</legend>
<div class="split"><div v-for="backend in ['local','r2']" :key="backend">
<label class="check"><input type="checkbox" :name="backend" :checked="f.allowed_backends.includes(backend)" @change="toggleStorage(backend,($event.target as HTMLInputElement).checked)">{{backend==='local'?'Local':'Cloudflare R2'}}</label>
<template v-if="f.allowed_backends.includes(backend)">
<label v-if="backend==='local'">Local Quota (MiB)<input type="number" min="0" max="20" required v-model.number="f.local_mb"></label>
<label v-else>R2 Quota (MiB)<input type="number" min="0" max="10240" required v-model.number="f.storage_mb"></label>
<label v-for="s in storageScopes.filter(s=>s.startsWith(backend==='local'?'files.':'objects.'))" :key="s" class="check" dir="ltr"><input type="checkbox" :value="s" v-model="f.scopes">{{s}}</label>
</template></div></div>
<label v-if="f.allowed_backends.length">Default Storage<select name="default_storage" v-model="f.default_storage" required>
<option v-for="b in f.allowed_backends" :key="b" :value="b">{{b==='local'?'Local':'Cloudflare R2'}}</option></select></label>
<small>لا انتقال تلقائي عند الفشل. تبقى الملفات في موقعها. يخضع Local أيضاً لحدّ قاعدة البيانات. يتطلب R2 إعداد Provider.</small></fieldset>
<Scopes :options="data.allowed_scopes.filter(s=>!storageScopes.includes(s))" v-model="f.scopes"/>
<h2>Quota</h2><p>الطلبات والتكلفة يومية بتوقيت UTC. كل مليون µUSD يعادل دولاراً.</p>
<div class="split"><label v-for="[key,title,min,max] in limits" :key="key">{{title}}<input dir="ltr" type="number" :min="min" :max="max" required v-model.number="f[key]"></label></div>
<small>{{f.edit?'أصدر مفتاحاً جديداً للصلاحيات المضافة.':'يظهر Public Key مرة واحدة عند اختيار صلاحيات عامة.'}} يتطلب mail.send مفتاح Server.</small>
</Dialog>
</template>
