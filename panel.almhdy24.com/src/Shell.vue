<script setup lang="ts">
import ErrorChip from './components/ErrorChip.vue'
import {ref,watch,computed,nextTick,onMounted,onBeforeUnmount,onErrorCaptured} from 'vue'
import {RouterLink,useRoute,useRouter} from 'vue-router'
import {ctx,session,view,p,data,loading,busy,error,toast,titles,secret,isProd,choose,request,run,change,refresh,clear,
 local,link,creating,paletteOpen,density,setDensity,formatEnv,clock,fault,reportFault,pageInfo,sectionTabs,sessionLost,refreshing,errorCode,dialogCount,lastRefresh,validSlug} from './api'
import Dialog from './components/Dialog.vue'
import SecretDialog from './components/SecretDialog.vue'
import Relogin from './components/Relogin.vue'
import Skeleton from './components/ui/Skeleton.vue'
import Icon from './components/ui/Icon.vue'
import CommandPalette from './components/CommandPalette.vue'
import SegmentedControl from './components/ui/SegmentedControl.vue'
import Toast from './components/ui/Toast.vue'
import NavIcon from './components/NavIcon.vue'
import ScopePicker from './components/ScopePicker.vue'
const router=useRouter(),route=useRoute(),sheet=ref('')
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
const updated=computed(()=>clock(lastRefresh.value))
const tabs:Record<string,string>={overview:'الرئيسية',config:'الإعدادات',keys:'المفاتيح',activity:'النشاط'}
const moreGroups=computed(()=>menu.value.map(g=>({name:g.name||'عام',items:g.items.filter(k=>!Object.hasOwn(tabs,k))})).filter(g=>g.items.length))
const pageFailed=ref(false)
router.onError(()=>{pageFailed.value=true})
function retryPage(){window.location.reload()}
function recoverScope(){
 try{localStorage.removeItem('cloud.last')}catch{}
 return router.replace('/overview')
}
watch(()=>route.fullPath,()=>{sheet.value='';pageFailed.value=false;fault.value=null})
onErrorCaptured(e=>{reportFault(e);return false})
function retryFault(){fault.value=null;void refresh()}
function homeFault(){fault.value=null;void router.push(link('overview'))}
watch([()=>route.fullPath,loading],async()=>{
 if(loading.value)return
 await nextTick()
 document.querySelector<HTMLElement>('#page h1')?.focus()
})
watch(session,()=>{creating.value='';sheet.value=''})
watch(density,v=>{document.documentElement.dataset.density=v},{immediate:typeof document!=='undefined'})
onMounted(()=>document.addEventListener('keydown',paletteKey))
onBeforeUnmount(()=>document.removeEventListener('keydown',paletteKey))
function paletteKey(e:KeyboardEvent){if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()==='k'&&session.value){e.preventDefault();paletteOpen.value=true}}
async function signOut(){await run(async()=>{await request('logout');clear()})}
function create(){sheet.value='';form.value=fresh();manualId.value=false;environment.value='test';creating.value='project'}
const projectIds=computed(()=>view.value?[...new Set(data.value.projects.map(x=>x.project))]:[])
const taken=(project:string)=>(view.value?data.value.projects:[]).filter(x=>x.project===project).map(x=>x.env)
const freeEnvs=computed(()=>['test','dev','prod'].filter(e=>!taken(form.value.project).includes(e)))
function addEnv(){
 sheet.value='';manualId.value=true
 const project=ctx.project||projectIds.value[0]||''
 form.value={...fresh(),project,name:data.value.projects.find(x=>x.project===project)?.name||project}
 pickProject();creating.value='env'
}
function pickProject(){
 const found=data.value.projects.find(x=>x.project===form.value.project)
 form.value.name=found?.name||form.value.project
 environment.value=freeEnvs.value[0]||'custom';selectEnvironment()
}
const envTaken=computed(()=>taken(form.value.project).includes(form.value.env))
const envOk=computed(()=>validSlug(form.value.env)&&!envTaken.value)
function finish(){creating.value=''}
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
 <div v-if="isProd" class="prod-band" role="status"><Icon name="alert" :size="16"/><b>PROD</b> <span>أنت في بيئة الإنتاج. أي تغيير هنا يصل إلى مستخدمي التطبيقات الفعليين.</span></div>
 <aside>
  <div class="brand" dir="ltr"><b>EC</b> Elmahdi Cloud</div>
  <ScopePicker v-if="view" @create="create" @create-env="addEnv"/>
  <nav v-if="ctx.project&&ctx.env" aria-label="أقسام المنصة">
   <template v-for="g in menu" :key="g.name">
    <small v-if="g.name">{{g.name}}</small>
    <RouterLink v-for="k in g.items" :key="k" :data-nav="k" :class="{'router-link-active':k==='storage'&&ctx.section==='objects'}" :to="link(k)"><NavIcon :name="k"/>{{titles[k]}}</RouterLink>
   </template>
  </nav>
 </aside>
 <main id="page" tabindex="-1">
  <div v-if="refreshing" class="refresh-bar" role="progressbar" aria-label="جارٍ التحديث"></div>
  <header>
   <button v-if="view" class="scope-pill" aria-label="تبديل المشروع والبيئة" @click="sheet='scope'">
    <bdi>{{p.name}}</bdi><span class="env" :data-env="ctx.env">{{formatEnv(ctx.env)}}</span><Icon name="chevron" :size="16"/>
   </button>
   <select class="desktop-scope" v-if="view&&targetArea&&data.apps.length" :disabled="busy" aria-label="نطاق البيانات" :value="ctx.target" @change="choose(ctx.project,ctx.env,($event.target as HTMLSelectElement).value)">
    <option value="">المشروع · مشترك</option><option v-for="a in data.apps" :key="a.slug" :value="a.slug">{{a.name}}</option>
   </select>
   <div class="session-tools">
    <button class="icon-btn" aria-label="بحث شامل (Ctrl+K)" title="بحث شامل" @click="paletteOpen=true"><Icon name="search"/></button>
    <button class="icon-btn" :class="{spinning:refreshing||loading}" aria-label="تحديث البيانات" :title="updated?'آخر تحديث '+updated:'تحديث'" :disabled="busy||loading||refreshing" @click="refresh"><Icon name="refresh"/></button>
    <details ref="ownerMenu" class="owner-menu" @keydown.esc="closeMenu"><summary aria-label="قائمة المالك"><Icon name="user"/></summary><div><small v-if="local">وضع محلي</small><SegmentedControl label="كثافة العرض" :model-value="density" :options="[{value:'comfortable',label:'مريح'},{value:'compact',label:'مضغوط'}]" @update:model-value="v=>setDensity(v as 'comfortable'|'compact')"/><button :disabled="busy" @click="signOut">تسجيل الخروج</button></div></details>
   </div>
  </header>
  <section class="workspace" :data-section="ctx.section">
   <p v-if="view&&!p.enabled" class="paused" role="status">البيئة متوقفة. التطبيقات لا تستطيع الوصول.</p>
   <div v-if="error&&!dialogCount&&!sessionLost" class="warning" role="alert">{{error}} <ErrorChip/>
    <template v-if="!view"><button @click="recoverScope">فتح المشروع الافتراضي</button> <button class="primary" @click="create">إنشاء أول مشروع</button></template>
   </div>
   <div v-if="loading" class="page-skeleton"><Skeleton :lines="1" height="32px"/><Skeleton :lines="4" height="64px"/></div>
   <template v-else-if="view&&ctx.project===p.project&&ctx.env===p.env&&route.name===ctx.section">
    <div class="page-head">
     <nav class="crumbs" aria-label="مسار الصفحة"><ol><li v-if="ctx.section!=='usage'"><bdi dir="ltr">{{ctx.project}}</bdi></li><li v-if="ctx.section!=='usage'"><span class="env" :data-env="ctx.env">{{formatEnv(ctx.env)}}</span></li><li v-if="targetArea&&ctx.target"><bdi dir="ltr">{{ctx.target}}</bdi></li><li aria-current="page">{{titles[ctx.section]}}</li></ol></nav>
     <h1 tabindex="-1">{{titles[ctx.section]}}</h1>
     <p v-if="pageInfo[ctx.section]" class="page-about">{{pageInfo[ctx.section].about}}</p>
     <details v-if="pageInfo[ctx.section]" class="how"><summary>كيف يعمل هذا؟</summary><p>{{pageInfo[ctx.section].help}}</p></details>
     <nav v-if="sectionTabs[ctx.section]" class="tabs" aria-label="أقسام الصفحة"><RouterLink v-for="t in sectionTabs[ctx.section]" :key="t.to" :to="link(t.to)" :aria-current="t.to===ctx.section?'page':undefined">{{t.label}}</RouterLink></nav>
    </div>
    <p v-if="targetArea&&selected" class="hint">{{selected[['licenses','auth'].includes(ctx.section)?'share_auth':'share_data']?'مشترك ضمن البيئة':'خاص بهذا التطبيق'}}</p>
    <section v-if="fault" class="ui-card fault-panel" role="alert"><Icon name="danger" :size="28"/><h2>تعذّر عرض هذه الصفحة</h2>
     <p>حدث خطأ غير متوقع أثناء عرض الصفحة. بياناتك لم تتغير.</p>
     <details><summary>تفاصيل تقنية</summary><pre dir="ltr">{{fault.detail}}</pre></details>
     <div class="fault-actions"><button class="primary" @click="retryFault">إعادة المحاولة</button><button @click="homeFault">العودة إلى النظرة العامة</button></div></section>
    <RouterView v-else :key="[ctx.section,ctx.project,ctx.env,ctx.target].join('/')"/>
   </template>
  </section>
 </main>
 <nav class="phone-tabs" aria-label="التنقل السريع" v-if="view">
  <RouterLink v-for="(title,k) in tabs" :key="k" :to="link(k)"><NavIcon :name="k"/>{{title}}</RouterLink>
  <button :aria-expanded="sheet==='more'" @click="sheet='more'"><NavIcon name="more"/>المزيد</button>
 </nav>
 <Dialog v-if="sheet==='more'" title="المزيد" @close="sheet=''">
  <nav aria-label="كل الأقسام" class="more-nav"><section v-for="g in moreGroups" :key="g.name"><h3>{{g.name}}</h3>
   <RouterLink v-for="k in g.items" :key="k" :to="link(k)" @click="sheet=''"><NavIcon :name="k"/>{{titles[k]}}<Icon class="flip" name="forward" :size="18"/></RouterLink></section></nav>
 </Dialog>
 <Dialog v-if="sheet==='scope'&&view" title="اختيار النطاق" @close="sheet=''">
  <ScopePicker show-target @create="create" @create-env="addEnv"/>
 </Dialog>
 <Dialog v-if="creating==='project'" title="مشروع جديد" confirm="أنشئ المشروع" :submit="()=>change('create',form)" @close="finish">
 <label>اسم المشروع<input v-model="form.name" @input="(e)=>{form.name=(e.target as HTMLInputElement).value;slugName()}" required maxlength="90"></label>
 <label>معرّف المشروع<input name="project" dir="ltr" v-model="form.project" @input="manualId=true" required maxlength="40" pattern="[a-z][a-z0-9\-]{1,39}" :aria-invalid="!!form.project&&!validSlug(form.project)" aria-describedby="slug-note"></label>
 <small id="slug-note" :class="{danger:form.project&&!validSlug(form.project)}">{{!form.project||validSlug(form.project)?'حروف إنجليزية صغيرة وأرقام وشرطة، يبدأ بحرف.':'ابدأ بحرف إنجليزي صغير واستخدم 2–40 حرفاً أو رقماً أو شرطة.'}}</small>
 <label>أول بيئة<select v-model="environment" @change="selectEnvironment"><option value="test">test · للتجربة</option><option value="dev">dev</option><option value="prod">prod · الإنتاج</option><option value="custom">مخصّصة</option></select></label>
 <label v-if="environment==='custom'">معرّف البيئة<input dir="ltr" v-model="form.env" required pattern="[a-z][a-z0-9\-]{1,39}" maxlength="40"></label>
 <p v-if="form.env==='prod'" class="warning">هذه بيئة إنتاج. يُفضّل البدء بـ test ثم إضافة prod لاحقاً من نفس المشروع.</p>
 <label>الوصف<textarea v-model="form.description"/></label></Dialog>
 <Dialog v-if="creating==='env'" :title="'إضافة بيئة إلى '+form.project" confirm="أضف البيئة" :submit="()=>change('create',form)" @close="finish"
  description="كل بيئة منفصلة تماماً: بياناتها ومستخدموها ومفاتيحها وتراخيصها وإعداداتها. لا ينتقل شيء من البيئات الأخرى.">
 <label>المشروع<select v-model="form.project" @change="pickProject"><option v-for="id in projectIds" :key="id" :value="id">{{id}}</option></select></label>
 <label>البيئة<select v-model="environment" @change="selectEnvironment">
  <option v-for="e in freeEnvs" :key="e" :value="e">{{e}}{{e==='prod'?' · الإنتاج':e==='test'?' · للتجربة':''}}</option><option value="custom">مخصّصة</option></select></label>
 <label v-if="environment==='custom'">معرّف البيئة<input dir="ltr" v-model="form.env" required pattern="[a-z][a-z0-9\-]{1,39}" maxlength="40"></label>
 <small :class="{danger:form.env&&!envOk}" role="status">{{envTaken?'هذه البيئة موجودة في المشروع.':form.env&&!validSlug(form.env)?'معرّف غير صالح.':'سيتم الانتقال إلى البيئة الجديدة بعد إنشائها.'}}</small>
 <p v-if="form.env==='prod'" class="warning">بيئة الإنتاج تخدم مستخدمي التطبيقات الفعليين. ستبدأ فارغة، فعّل الخدمات وانشر الإعدادات وأصدر مفاتيحها بنفسك.</p>
 <label>الوصف<textarea v-model="form.description"/></label></Dialog>
<SecretDialog v-if="secret"/>
 <Relogin v-if="sessionLost"/>
</div>
<div v-else-if="error" class="warning">{{error}}</div>
<CommandPalette v-if="paletteOpen&&session"/>
<Toast/>
</template>
