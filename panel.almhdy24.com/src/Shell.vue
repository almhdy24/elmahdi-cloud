<script setup lang="ts">
import {ref,watch,computed} from 'vue'
import {RouterLink,useRoute,useRouter} from 'vue-router'
import {ctx,session,view,p,data,loading,busy,error,toast,titles,secret,isProd,choose,request,run,change,refresh,clear,local,link,sessionLost,refreshing,errorCode,dialogCount} from './api'
import Dialog from './components/Dialog.vue'
const router=useRouter(),route=useRoute(),open=ref(false),filter=ref(''),creating=ref(false)
const groups=[['Workspace','overview','apps','config','licenses'],['الخدمات','auth','database','storage','email','notifications','analytics','ai'],['الإدارة','providers','keys','security','recovery','settings']]
const menu=computed(()=>groups.map(([name,...items])=>({name,items:items.filter(key=>router.hasRoute(key)&&(titles[key]+key+(key==='storage'?' cloudflare r2 local':'')).toLowerCase().includes(filter.value.trim().toLowerCase()))})).filter(g=>g.items.length))
const fresh=()=>({project:'',name:'',env:'prod',description:''})
const form=ref(fresh())
function projectChange(event:Event){const [a,b]=(event.target as HTMLSelectElement).value.split('/');open.value=false;choose(a,b)}
watch(()=>route.path,()=>{open.value=false;filter.value=''})
watch(session,()=>{creating.value=false;open.value=false})
import Relogin from './components/Relogin.vue'
import SecretDialog from './components/SecretDialog.vue'
async function signOut(){await run(async()=>{await request('logout');clear()})}
const targetArea=computed(()=>['auth','database','licenses','storage','recovery'].includes(ctx.section))
</script>
<template>
<RouterView v-if="route.path==='/login'"/>
<div v-else-if="session" id="shell" :class="{open}" @keydown.esc="open=false">
<button v-if="open" class="scrim" aria-label="إغلاق القائمة" @click="open=false"></button>
<div v-if="isProd" class="prod-band" role="status"><b>PROD</b> أنت في بيئة الإنتاج. أي تغيير هنا يصل إلى مستخدمي التطبيقات الفعليين.</div>
<aside><div class="brand" dir="ltr"><b>EC</b> Elmahdi Cloud</div>
<label v-if="view">Project · Environment<select id="switch" :value="ctx.project+'/'+ctx.env" :disabled="busy||loading" @change="projectChange"><option v-for="x in data.projects" :key="x.project+x.env" :value="x.project+'/'+x.env">{{x.name}} · {{x.env}}</option></select></label>
<input type="search" v-model="filter" placeholder="بحث في الأقسام" aria-label="بحث في الأقسام">
<nav><template v-for="g in menu" :key="g.name"><small>{{g.name}}</small><RouterLink v-for="k in g.items" :key="k" :data-nav="k" :class="{'router-link-active':k==='storage'&&ctx.section==='objects'}" :to="link(k)">{{titles[k]}}</RouterLink></template><p v-if="!menu.length">لا نتائج</p></nav>
<footer><button @click="form=fresh();creating=true">＋ Project / Environment</button><button :disabled="busy" @click="signOut">تسجيل الخروج</button></footer></aside>
<main><div v-if="refreshing" class="refresh-bar" role="progressbar" aria-label="جارٍ التحديث"></div><header><button id="menu" aria-label="القائمة" :aria-expanded="open" @click="open=true">☰</button><template v-if="view"><span id="crumb">{{p.name}}</span><bdi id="env" class="env" :data-env="ctx.env">{{p.env}}</bdi><span v-if="!p.enabled" class="danger">متوقف</span></template><span id="connection">{{local?'نسخة محلية':'المالك'}}</span></header>
<section id="page">
<p v-if="view&&!p.enabled" class="paused" role="status">البيئة متوقفة. التطبيقات لا تستطيع الوصول.</p>
<div v-if="error&&!dialogCount&&!sessionLost" class="warning" role="alert">{{error}} <small dir="ltr">{{errorCode}}</small> <button @click="refresh">تحديث</button></div>
<p v-if="loading" role="status">جارٍ التحميل…</p>
<template v-else-if="view && ctx.project===p.project && ctx.env===p.env">
<div class="row"><h1>{{titles[ctx.section]}}</h1>
<select v-if="targetArea && data.apps.length" aria-label="نطاق البيانات" :disabled="busy" :value="ctx.target" @change="choose(ctx.project,ctx.env,($event.target as HTMLSelectElement).value)">
<option value="">Project · مشترك</option><option v-for="a in data.apps" :key="a.slug" :value="a.slug">{{a.name}} · {{a.platform}}</option></select>
</div>
<p v-if="targetArea && ctx.target" class="hint">{{data.apps.find(v=>v.slug===ctx.target)?.[['licenses','auth'].includes(ctx.section)?'share_auth':'share_data']?'مشترك ضمن الـ Environment':'خاص بهذا الـ App'}}</p>
<RouterView v-if="route.name===ctx.section" :key="[ctx.section,ctx.project,ctx.env,ctx.target].join('/')" />
</template></section></main>
<Dialog v-if="creating" title="إضافة Project أو Environment" confirm="أنشئ" :submit="()=>change('create',form)" @close="creating=false">
<label>Project name<input v-model="form.name" required></label><label>Project ID<input name="project" dir="ltr" v-model="form.project" required></label><label>Environment<input name="env" dir="ltr" v-model="form.env" required></label><small>ابدأ بحرف صغير واستخدم أحرفاً إنجليزية وأرقاماً وشرطة. لتجربة منفصلة استخدم نفس المعرّف وبيئة dev.</small>
<label>الوصف<textarea v-model="form.description"/></label></Dialog>
<SecretDialog v-if="secret"/>
<Relogin v-if="sessionLost"/>
</div>
<div v-else-if="error" class="warning">{{error}}</div>
<div id="notice" v-if="toast" role="status">{{toast}}</div>
</template>
