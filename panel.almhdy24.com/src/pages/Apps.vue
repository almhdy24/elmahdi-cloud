<script setup lang="ts">
import {link} from '../api'
import Grid from '../components/Grid.vue'
import CodeSnippet from '../components/ui/CodeSnippet.vue'
import Dialog from '../components/Dialog.vue'
import Scopes from '../components/Scopes.vue'
import {ref} from 'vue'
import {data,api,change,ctx,formatPlatform,scopeInfo,type App} from '../api'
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
const limits=[['daily','طلبات API',1,100000],['ai_daily','طلبات AI (0 = معطّل)',0,5000],['ai_budget','ميزانية AI (µUSD، 0 = معطّل)',0,100000000],['mail_daily','رسائل Email (0 = معطّل)',0,500]] as const
</script>
<template>
<div class="tools"><p>لكل App هوية وScopes مستقلة داخل هذا الـ Environment.</p><button class="primary" @click="edit()">تسجيل App</button></div>
<Grid :rows="data.apps" :headers="['App','App ID','Platform','Identity','Authentication','Database','Storage الافتراضي','الحالة']" :cells="a=>[a.name,a.slug,formatPlatform(a.platform),a.client,a.share_auth?'مشترك':'خاص',a.share_data?'مشتركة':'خاصة',a.default_storage==='local'?'Local':a.default_storage==='r2'?'R2':'متوقف',a.enabled?'نشط':'متوقف']" empty="سجّل أول App لتحصل على إعدادات الاتصال." ><template #default="{row}">
<button @click="info=row">SDK</button><button @click="edit(row)">تعديل</button></template><template #empty><button class="primary" @click="edit()">سجّل أول App</button></template></Grid>
<Dialog v-if="info" :title="info.name" @close="info=undefined">
<p>Storage الافتراضي · {{info.default_storage==='local'?'Local':info.default_storage==='r2'?'Cloudflare R2':'متوقف'}} · <code>/app-storage</code></p><p>الـ base URL</p><CodeSnippet lang="url" :code="api+'projects/'+ctx.project+'/envs/'+ctx.env+'/apps/'+info.slug"/>
<p v-if="info.origin">Web origin · <bdi>{{info.origin}}</bdi></p>
<pre>{{info.scopes.join('\n')}}</pre>
<RouterLink :to="link('keys')">Keys</RouterLink></Dialog>
<Dialog v-if="editing" :confirm="f.edit?'احفظ التغييرات':'سجّل الـ App'"  :title="f.edit?'تعديل الـ App':'تسجيل App'" password wide :submit="save" @close="editing=false">
<div class="split"><label>الاسم<input required maxlength="80" v-model.trim="f.name" name="name"></label>
<label>App ID<input dir="ltr" required :readonly="f.edit" v-model.trim="f.app" name="app" :placeholder="ctx.env+'-app'"></label>
<p v-if="f.edit" class="hint">الـ Platform والـ identity والـ ID ثابتة بعد التسجيل. للتغيير سجّل App جديد.</p><label>Platform<select :disabled="f.edit" v-model="f.platform"><option v-for="x in ['android','ios','web','macos','windows','linux','server','other']" :key="x" :value="x">{{formatPlatform(x)}}</option></select></label>
<label>{{f.platform==='android'?'Package name':f.platform==='ios'?'Bundle ID':'Client ID'}}<input dir="ltr" required :readonly="f.edit" v-model.trim="f.client" name="client"></label></div>
<label v-if="f.platform==='web'">Origin<input dir="ltr" placeholder="https://app.example.org" type="url" v-model.trim="f.origin" required></label>
<label class="check"><input type="checkbox" v-model="f.enabled">فعّل الـ App</label>
<h3 class="form-group">Sharing</h3><fieldset :disabled="f.edit"><legend>تُحدد عند التسجيل فقط</legend>
<label class="check"><input type="checkbox" v-model="f.share_auth" @change="!f.share_auth&&(f.share_data=false)">مشاركة الـ Authentication<small>نفس الحساب يعمل في كل Apps هذا الـ Environment.</small></label>
<label class="check"><input type="checkbox" :disabled="!f.share_auth" v-model="f.share_data">مشاركة الـ Database<small>الـ documents وملفات Local ظاهرة لكل Apps هذا الـ Environment. تحتاج مشاركة الـ Authentication.</small></label>
<small>الـ identity والـ sharing تُحدد عند التسجيل فقط. ملفات R2 منفصلة لكل App.</small></fieldset>
<h3 class="form-group">Storage</h3><fieldset><legend>الـ Storage المسموح</legend>
<div class="split"><div v-for="backend in ['local','r2']" :key="backend">
<label class="check"><input type="checkbox" :name="backend" :checked="f.allowed_backends.includes(backend)" @change="toggleStorage(backend,($event.target as HTMLInputElement).checked)">{{backend==='local'?'Local':'Cloudflare R2'}}</label>
<template v-if="f.allowed_backends.includes(backend)">
<label v-if="backend==='local'">Local storage limit لكل Database (MiB)<input type="number" min="0" max="20" required v-model.number="f.local_mb"></label>
<label v-else>R2 quota (MiB)<input type="number" min="0" max="10240" required v-model.number="f.storage_mb"></label>
<label v-for="s in storageScopes.filter(s=>s.startsWith(backend==='local'?'files.':'objects.'))" :key="s" class="check" dir="ltr"><input type="checkbox" :value="s" v-model="f.scopes">{{s}} <small dir="rtl">{{scopeInfo[s]}}</small></label>
</template></div></div>
<label v-if="f.allowed_backends.length">Storage الافتراضي<select name="default_storage" v-model="f.default_storage" required>
<option v-for="b in f.allowed_backends" :key="b" :value="b">{{b==='local'?'Local':'Cloudflare R2'}}</option></select></label>
<small>لا fallback تلقائي عند الفشل. Local يخضع أيضاً لـ Quota الـ Project. R2 يحتاج Provider.</small></fieldset>
<Scopes :options="data.allowed_scopes.filter(s=>!storageScopes.includes(s))" :descriptions="scopeInfo" v-model="f.scopes"/>
<h3 class="form-group">الحدود اليومية</h3><p>العدّ يومي بـ UTC. مليون µUSD = 1 دولار.</p>
<div class="split"><label v-for="[key,title,min,max] in limits" :key="key">{{title}}<input dir="ltr" type="number" :min="min" :max="max" required v-model.number="f[key]"></label></div>
<small>{{f.edit?'أصدر Key جديد للـ Scopes المضافة.':'يظهر الـ Public Key مرة واحدة بعد الحفظ.'}} الـ scope <code dir="ltr">mail.send</code> يحتاج Server Key.</small>
</Dialog>
</template>
