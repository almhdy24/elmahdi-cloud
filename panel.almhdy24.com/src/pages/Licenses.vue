<script setup lang="ts">
import {link} from '../api'
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import {ref,computed,watch} from 'vue'
import {useRoute} from 'vue-router'
import {data,service,ctx,change,refresh,date,type License} from '../api'
const route=useRoute()
const active=computed(()=>!!data.value?.licenses&&service('licenses'))
const user=computed(()=>active.value&&service('auth')?data.value.users.find(u=>u.id===route.query.user)?.id:'')
const fresh=(subject='')=>({label:'',subject,mode:subject?'account':'device',hardware:'off',fingerprint:'',features:['pro'],permanent:false,seats:1,days:30})
const f=ref(fresh(user.value)),op=ref(user.value?'issue':''),current=ref<License>(),seat=ref(''),days=ref(30),q=ref(ctx.search)
const guards=ref(['database','storage'].filter(s=>service('require_'+s)))
watch(user,id=>{if(id&&!op.value){f.value=fresh(id);op.value='issue'}})
watch(()=>data.value?.selected.version,()=>{
 if(!data.value?.licenses)return
 if(op.value!=='policy')guards.value=['database','storage'].filter(s=>service('require_'+s))
})
const custom=ref('')
function addFeature(){
 const feature=custom.value.trim()
 if(!/^[a-z][a-z0-9_]{0,39}$/.test(feature))return
 if(!f.value.features.includes(feature))f.value.features.push(feature)
 custom.value=''
}
const names:Record<string,string>={account:'حساب',device:'جهاز',combined:'حساب وجهاز'}
const states:Record<string,string>={active:'نشط',pending:'بانتظار التفعيل',expired:'منتهي',revoked:'ملغى'}
const verbs:Record<string,string>={issue:'أصدر الترخيص',invite:'أصدر الرمز',extend:'مدّد',release:'حرّر الجهاز',cancel:'أبطل الرمز',revoke:'ألغِ الترخيص نهائياً',policy:'احفظ الشروط'}
const actions:Record<string,string>={issue:'إصدار ترخيص',policy:'شروط الوصول',invite:'إصدار رمز بديل',cancel:'إبطال الرمز',release:'تحرير جهاز',extend:'تمديد الترخيص',revoke:'إلغاء الترخيص نهائياً'}
const pending=computed(()=>!!current.value&&(current.value.code_until||0)*1000>Date.now())
const canInvite=computed(()=>{const l=current.value;return l&&!l.revoked&&l.status!=='expired'&&(l.mode==='account'?!l.subject:l.devices.length<l.seats)})
function search(offset=0){ctx.search=q.value;ctx.offset=offset;return refresh()}
async function save(password:string){
 const v=f.value
 if(op.value==='policy')return change('license-policy',{password,guards:guards.value})
 if(op.value==='issue')return change('license',{...v,op:'issue',password,subject:v.mode==='device'?'':v.subject,
  hardware:v.mode==='account'?'off':v.hardware,fingerprint:v.hardware==='pinned'&&v.mode!=='account'?v.fingerprint:'',
  seats:v.mode==='account'?0:v.hardware==='pinned'?1:v.seats,features:v.features,days:v.permanent?0:v.days})
 return change('license',{op:op.value,password,id:current.value?.id,seat:seat.value,days:days.value})
}
</script>
<template>
<div class="empty" v-if="!active">فعّل التراخيص من <RouterLink :to="link('settings')">إعدادات المشروع</RouterLink> ثم أضف <code>licenses.use</code>.</div>
<template v-else>
<form class="tools" @submit.prevent="search()"><input type="search" v-model="q" placeholder="الاسم أو معرّف الترخيص أو الحساب" aria-label="بحث في التراخيص" maxlength="80">
<button>بحث</button><button type="button" @click="op='policy'">شروط الوصول</button><button type="button" class="primary" data-act="lic-issue" @click="f=fresh();custom='';op='issue'">إصدار ترخيص</button></form>
<p class="hint">التراخيص على مستوى البيئة. يحدّد اختيار التطبيق قائمة الحسابات المتاحة للربط.</p>
<Grid :rows="data.licenses" :headers="['الترخيص','الربط','المزايا','الأجهزة','الحالة','الانتهاء']" :cells="r=>[r.label,names[r.mode],r.features.join(', '),r.seats?r.devices.length+' / '+r.seats:'—',states[r.status],r.expires?date(r.expires):'دائم']" v-slot="{row}"><button data-act="lic-detail" @click="current=row;op='detail'">إدارة</button></Grid>
<div class="tools"><button v-if="ctx.offset" @click="search(ctx.offset-25)">السابق</button><button v-if="data.more" @click="search(ctx.offset+25)">التالي</button></div>
<h2>آخر العمليات</h2><Grid :rows="data.events" :headers="['الترخيص','العملية','التوقيت']" :cells="r=>[r.label,r.action,date(r.created)]"/>
<Dialog v-if="op==='detail'&&current" :title="current.label" @close="op=''">
<p>{{names[current.mode]}} · {{states[current.status]}} · {{current.hardware}}</p><pre>{{current.id}}</pre>
<template v-if="current.subject"><p>الحساب</p><pre>{{data.users.find(u=>u.id===current?.subject)?.email||current.subject}}</pre></template>
<Grid v-if="current.seats" :rows="current.devices" :headers="['الجهاز','التفعيل']" :cells="d=>[d.name,date(d.created)]" v-slot="{row}">
<button @click="seat=row.id;op='release'">تحرير</button></Grid>
<p v-if="pending">رمز صالح حتى {{date(current.code_until||0)}}</p>
<div v-if="!current.revoked" class="tools"><button v-if="canInvite" @click="op='invite'">{{pending?'استبدال الرمز':'إصدار رمز'}}</button>
<button v-if="pending" @click="op='cancel'">إبطال الرمز</button><button v-if="current.expires" @click="op='extend'">تمديد</button>
<button class="danger" @click="op='revoke'">إلغاء الترخيص</button></div>
</Dialog>
<Dialog v-else-if="op" :confirm="verbs[op]" :tone="op==='revoke'?'danger':'default'" :title="actions[op]" :description="op==='revoke'?'يتوقف الترخيص على كل الأجهزة ولا يمكن التراجع عن الإلغاء.':undefined" password :submit="save" @close="op=''">
<template v-if="op==='issue'">
<div class="tools">
<button type="button" @click="f.mode='device';f.seats=1;f.hardware='off'">ترخيص جهاز واحد</button>
<button type="button" v-if="service('auth')" @click="f.mode='account'">ترخيص حساب</button></div>
<small>جهاز · يتطلب مفتاح التثبيت دون تسجيل الدخول.</small>
<small>حساب · المزايا تتبع الحساب أينما سجّل الدخول.</small>
<small>حساب وجهاز · يلزم الحساب والجهاز المرتبط به معاً.</small>
<label>اسم الترخيص<input required name="label" v-model.trim="f.label" maxlength="80"></label>
<small v-if="!service('auth')">الربط بحساب يتطلب تفعيل المصادقة من إعدادات المشروع.</small><label>الربط<select name="mode" v-model="f.mode"><option v-for="(title,key) in names" :key="key" :value="key" :disabled="key!=='device'&&!service('auth')">{{title}}</option></select></label>
<label v-if="f.mode!=='device'">الحساب<select v-model="f.subject" name="subject"><option value="">أول حساب يستخدم الرمز</option><option v-for="u in data.users" :key="u.id" :value="u.id">{{u.email}} {{u.verified?'':' · غير مؤكد'}}</option></select></label>
<template v-if="f.mode!=='account'"><label>Hardware ID<select v-model="f.hardware" name="hardware"><option value="off">بدون بصمة</option><option value="required">ربط عند التفعيل</option><option value="pinned">بصمة محددة مسبقاً</option></select></label>
<label v-if="f.hardware==='pinned'">SHA-256 فقط<input name="fingerprint" class="mono" v-model.trim="f.fingerprint" required pattern="[a-f0-9]{64}"></label>
<label v-else>عدد الأجهزة<input v-model.number="f.seats" type="number" required min="1" max="25"></label>
<small>كل رمز يُفعّل جهازاً واحداً.</small></template>
<fieldset><legend>المزايا</legend><div class="chips">
 <label class="check" v-for="feature in new Set(['pro','database','storage','ai',...f.features])" :key="feature"><input type="checkbox" v-model="f.features" :value="feature" :required="!f.features.length">{{feature}}</label>
</div><div class="tools"><input dir="ltr" placeholder="custom_feature" aria-label="ميزة مخصّصة" pattern="[a-z][a-z0-9_]{0,39}" v-model="custom" @keydown.enter.prevent="addFeature"><button type="button" @click="addFeature">إضافة</button></div></fieldset>
<div class="tools"><label class="check"><input type="radio" :value="true" v-model="f.permanent">دائم</label>
<label class="check"><input type="radio" :value="false" v-model="f.permanent">مدة محددة</label></div>
<label v-if="!f.permanent">المدة بالأيام<input name="days" type="number" required min="1" max="3650" v-model.number="f.days"></label></template>
<template v-else-if="op==='policy'"><p>اشترط ترخيصاً بالميزة المقابلة لكل خدمة. يشمل التخزين كلا النوعين.</p><label v-for="key in ['database','storage']" :key="key" class="check"><input type="checkbox" v-model="guards" :value="key">{{key}}</label></template>
<template v-else><p>{{current?.label}}</p>
<label v-if="op==='extend'">أيام إضافية<input type="number" v-model.number="days" required min="1" max="3650"></label>
<p v-else class="warning">{{op==='revoke'?'سيتوقف الوصول لكل الأجهزة المرتبطة.':'سيُبطل أي رمز معلّق لهذا الترخيص.'}}</p></template>
</Dialog></template>
</template>
