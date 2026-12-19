<script setup lang="ts">
import {ref,watch,computed,nextTick,onMounted,onBeforeUnmount} from 'vue'
import {RouterLink,useRoute,useRouter} from 'vue-router'
import {ctx,session,view,p,data,loading,busy,error,toast,titles,secret,isProd,choose,request,run,change,refresh,clear,
 local,link,sessionLost,refreshing,errorCode,dialogCount,lastRefresh,validSlug} from './api'
import Dialog from './components/Dialog.vue'
import SecretDialog from './components/SecretDialog.vue'
import Relogin from './components/Relogin.vue'
import Skeleton from './components/ui/Skeleton.vue'
import Toast from './components/ui/Toast.vue'
import NavIcon from './components/NavIcon.vue'
import ScopePicker from './components/ScopePicker.vue'
const router=useRouter(),route=useRoute(),sheet=ref(''),creating=ref(false)
const groups=[
 ['', 'overview'],['البناء','config','auth','database','storage','licenses'],
 ['التفاعل','notifications','email','analytics','ai'],
 ['الإدارة','apps','keys','providers','activity','usage','settings']
]
const menu=computed(()=>groups.map(([name,...items])=>({name,items:items.filter(k=>router.hasRoute(k))})))
const fresh=()=>({project:'',name:'',env:'test',description:''})
const form=ref(fresh()),manualId=ref(false),environment=ref('test')
function slugName(){
 if(!manualId.value)form.value.project=form.value.name.toLowerCase().replace(/[^a-z0-9]+/g,'-').replace(/^[^a-z]+/,'').slice(0,40).replace(/-+$/,'')
}
function selectEnvironment(){form.value.env=environment.value==='custom'?'':environment.value}
const targetArea=computed(()=>['auth','database','licenses','storage','activity','overview'].includes(ctx.section))
const selected=computed(()=>data.value?.apps.find(a=>a.slug===ctx.target))
const updated=computed(()=>lastRefresh.value?new Date(lastRefresh.value).toLocaleTimeString('ar',{hour:'2-digit',minute:'2-digit'}):'')
const tabs:Record<string,string>={overview:'الرئيسية',config:'Config',keys:'المفاتيح',activity:'النشاط'}
const more=computed(()=>menu.value.flatMap(g=>g.items).filter(k=>!Object.hasOwn(tabs,k)))
const pageFailed=ref(false)
router.onError(()=>{pageFailed.value=true})
function retryPage(){window.location.reload()}
function recoverScope(){
 try{localStorage.removeItem('cloud.last')}catch{}
 return router.replace('/overview')
}
watch(()=>route.fullPath,()=>{sheet.value='';pageFailed.value=false})
watch([()=>route.fullPath,loading],async()=>{
 if(loading.value)return
 await nextTick()
 document.querySelector<HTMLElement>('#page h1')?.focus()
})
watch(session,()=>{creating.value=false;sheet.value=''})
async function signOut(){await run(async()=>{await request('logout');clear()})}
function create(){sheet.value='';form.value=fresh();manualId.value=false;environment.value='test';creating.value=true}
const ownerMenu=ref<HTMLDetailsElement>()
function closeMenu(){if(ownerMenu.value)ownerMenu.value.open=false}
function outside(e:Event){if(ownerMenu.value?.open&&!ownerMenu.value.contains(e.target as Node))closeMenu()}
onMounted(()=>document.addEventListener('click',outside))
onBeforeUnmount(()=>document.removeEventListener('click',outside))
function skip(){document.getElementById('page')?.focus()}
</script>
<template>
<div v-if="pageFailed" class="warning" role="alert">
 تعذّر تحميل ملفات الصفحة. <button @click="retryPage">إعادة التحميل</button>
</div>
<RouterView v-if="route.path==='/login'"/>
<div v-else-if="session" id="shell">
 <a class="skip" href="#page" @click.prevent="skip">تخطَّ إلى المحتوى</a>
 <div v-if="isProd" class="prod-band" role="status"><b>PROD</b> <span>أنت في بيئة الإنتاج. أي تغيير هنا يصل إلى مستخدمي التطبيقات الفعليين.</span></div>
 <aside>
  <div class="brand" dir="ltr"><b>EC</b> Elmahdi Cloud</div>
  <ScopePicker v-if="view" @create="create"/>
  <nav v-if="ctx.project&&ctx.env" aria-label="أقسام المنصة">
   <template v-for="g in menu" :key="g.name">
    <small v-if="g.name">{{g.name}}</small>
    <RouterLink v-for="k in g.items" :key="k" :data-nav="k" :class="{'router-link-active':k==='storage'&&ctx.section==='objects'}" :to="link(k)"><NavIcon :name="k"/>{{k==='config'?'Remote Config':titles[k]}}</RouterLink>
   </template>
  </nav>
 </aside>
 <main id="page" tabindex="-1">
  <div v-if="refreshing" class="refresh-bar" role="progressbar" aria-label="جارٍ التحديث"></div>
  <header>
   <button v-if="view" class="phone-scope" aria-label="تبديل المشروع والبيئة" @click="sheet='scope'">
    <bdi>{{p.name}}</bdi><bdi class="env" :data-env="ctx.env">{{ctx.env}}</bdi>
    <svg width="12" height="8" aria-hidden="true" viewBox="0 0 12 8"><path d="M1 1l5 5 5-5" fill="none" stroke="currentColor" stroke-width="2"/></svg>
   </button>
   <template v-if="view">
    <bdi id="crumb" class="desktop-scope">{{p.name}}</bdi><bdi id="env" class="env desktop-scope" :data-env="ctx.env">{{ctx.env}}</bdi>
    <select class="desktop-scope" v-if="targetArea&&data.apps.length" :disabled="busy" aria-label="نطاق البيانات" :value="ctx.target" @change="choose(ctx.project,ctx.env,($event.target as HTMLSelectElement).value)">
     <option value="">Project · مشترك</option><option v-for="a in data.apps" :key="a.slug" :value="a.slug">{{a.name}} · {{a.platform}}</option>
    </select>
   </template>
   <div class="session-tools">
    <small v-if="updated">آخر تحديث {{updated}}</small>
    <button :disabled="busy||loading||refreshing" @click="refresh">تحديث</button>
    <details ref="ownerMenu" @keydown.esc="closeMenu"><summary>{{local?'محلي':'المالك'}}</summary><button :disabled="busy" @click="signOut">تسجيل الخروج</button></details>
   </div>
  </header>
  <section class="workspace" :data-section="ctx.section">
   <p v-if="view&&!p.enabled" class="paused" role="status">البيئة متوقفة. التطبيقات لا تستطيع الوصول.</p>
   <div v-if="error&&!dialogCount&&!sessionLost" class="warning" role="alert">{{error}} <small dir="ltr">{{errorCode}}</small>
    <template v-if="!view"><button @click="recoverScope">فتح المشروع الافتراضي</button> <button class="primary" @click="create">إنشاء أول Project</button></template>
   </div>
   <div v-if="loading" class="page-skeleton"><Skeleton :lines="1" height="32px"/><Skeleton :lines="4" height="64px"/></div>
   <template v-else-if="view&&ctx.project===p.project&&ctx.env===p.env&&route.name===ctx.section">
    <div class="page-heading"><h1 tabindex="-1">{{titles[ctx.section]}}</h1>
    <small v-if="ctx.section!=='usage'"><bdi dir="ltr">{{ctx.project}} / {{ctx.env}}{{targetArea&&ctx.target?' / '+ctx.target:''}}</bdi></small>
    <small v-else>كل المشاريع والبيئات</small></div>
    <p v-if="targetArea&&selected" class="hint">{{selected[['licenses','auth'].includes(ctx.section)?'share_auth':'share_data']?'مشترك ضمن البيئة':'خاص بهذا التطبيق'}}</p>
    <RouterView :key="[ctx.section,ctx.project,ctx.env,ctx.target].join('/')"/>
   </template>
  </section>
 </main>
 <nav class="phone-tabs" aria-label="التنقل السريع" v-if="view">
  <RouterLink v-for="(title,k) in tabs" :key="k" :to="link(k)"><NavIcon :name="k"/>{{title}}</RouterLink>
  <button :aria-expanded="sheet==='more'" @click="sheet='more'"><NavIcon name="more"/>المزيد</button>
 </nav>
 <Dialog v-if="sheet==='more'" title="المزيد" @close="sheet=''">
  <nav aria-label="كل الأقسام"><RouterLink v-for="k in more" :key="k" :to="link(k)" @click="sheet=''"><NavIcon :name="k"/>{{k==='config'?'Remote Config':titles[k]}}</RouterLink></nav>
 </Dialog>
 <Dialog v-if="sheet==='scope'&&view" title="اختيار النطاق" @close="sheet=''">
  <ScopePicker show-target @create="create"/>
 </Dialog>
 <Dialog v-if="creating" title="إضافة Project أو Environment" confirm="أنشئ" :submit="()=>change('create',form)" @close="creating=false">
 <label>اسم Project<input v-model="form.name" @input="(e)=>{form.name=(e.target as HTMLInputElement).value;slugName()}" required maxlength="90"></label>
 <label>Project ID<input name="project" dir="ltr" v-model="form.project" @input="manualId=true" required maxlength="40" pattern="[a-z][a-z0-9\-]{1,39}" :aria-invalid="!validSlug(form.project)" aria-describedby="slug-note"></label>
 <small id="slug-note" :class="{danger:form.name&&!validSlug(form.project)}">{{validSlug(form.project)?'استخدم المعرّف نفسه لإضافة بيئة منفصلة.':'ابدأ بحرف إنجليزي صغير واستخدم 2–40 حرفاً أو رقماً أو شرطة.'}}</small>
 <label>Environment<select v-model="environment" @change="selectEnvironment">
  <option value="test">test</option><option value="dev">dev</option><option value="prod">prod</option><option value="custom">مخصّصة</option>
 </select></label>
 <label v-if="environment==='custom'">معرّف البيئة<input dir="ltr" v-model="form.env" required pattern="[a-z][a-z0-9\-]{1,39}" maxlength="40"></label>
 <p v-if="form.env==='prod'" class="warning">سيتم إنشاء بيئة إنتاج.</p>
 <label>الوصف<textarea v-model="form.description"/></label></Dialog>
<SecretDialog v-if="secret"/>
 <Relogin v-if="sessionLost"/>
</div>
<div v-else-if="error" class="warning">{{error}}</div>
<Toast/>
</template>
