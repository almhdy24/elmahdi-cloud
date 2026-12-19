import {ref, shallowRef, computed, reactive} from 'vue'
import type {Router} from 'vue-router'
import {errors} from './messages'
export const local=location.hostname==='127.0.0.1'
export const api=(local?'http://127.0.0.1:8788':'https://api.almhdy24.com')+'/api/v1/'
export type Dict=Record<string,unknown>
export interface Project {project:string;env:string;name:string;enabled:number;services:string[];version:number;revision:number;draft:string;description:string;quota:number;registration:boolean}
export interface App {slug:string;name:string;platform:string;client:string;origin:string;enabled:number;share_data:number;share_auth:number;scopes:string[];daily:number;ai_daily:number;ai_budget:number;mail_daily:number;default_storage:string|null;allowed_backends:string[];local_mb:number;storage_mb:number}
export interface Usage {app:string;metric:string;day:string;count:number;cost:number;failures:number;units_in:number;units_out:number}
export interface License {id:string;label:string;subject:string|null;features:string[];mode:string;status:string;seats:number;expires:number|null;revoked:number|null;devices:{id:string;name:string;created:number}[];code_until:number|null;hardware:string;created:number}
export interface Metrics {requests:number;events:number;ai:number;cost:number;failures:number;input:number;output:number}
export interface Report {event:string;daily:{day:string;app:string;count:number}[];from:string;to:string;today:string;minimum:string;app:string;offset:number;more:boolean;rows:(Metrics&{app:string;day:string})[];events:{name:string;total:number;latest:string}[];environments:(Metrics&{env:string})[]}
export type Templates=Record<'reset'|'verify'|'message',{subject:string;text:string}>
export interface MailConfig {app:string;provider:string;sender:string;per_minute:number;retries:number;templates:Templates}
export interface View {
 templates:Templates;email_settings:MailConfig[];suppressed:number
 deliveries:{app:string;purpose:string;provider:string;status:string;attempts:number;created:number;updated:number}[]
 mail_usage:{app:string;status:string;total:number}[]
 report:Report
 selected:Project;projects:Pick<Project,"project"|"env"|"name">[];apps:App[];allowed_scopes:string[]
 history:{revision:number;reason:string;created:number}[];published:string
 crashes?:{app:string;fingerprint:string;message:string;stack:string;version:string;platform:string;total:number;first:number;last:number}[]
 users:{id:string;name:string;email:string;active:number;verified:number;created:number}[];searched?:string
 keys:{id:string;app:string;kind:string;scopes:string;created:number;revoked:number}[]
 usage:Usage[];audit:{action:string;created:number}[];logs:View['audit'];keys_active:number
 providers:{service:string;enabled:number;settings:Record<string,string>;updated:number}[]
 routes:{app:string;alias:string;model:string;provider:string;price_in:number;price_out:number;max_output:number;enabled:number}[]
 remote:{app:string;bytes:number;files:number}[]
 notices:{id:number;title:string;body:string;app:string;active:number;expires:number}[]
 objects:{id:string;app:string;bytes:number;name:string;state:string;created:number}[]
 licenses:License[];more:boolean;events:{label:string;action:string;created:number}[]
 collection_count:number;local_usage:{bytes:number;files:number};backup?:{created:number;bytes:number;digest?:string}|null;backups?:{created:number;bytes:number;digest:string}[];bytes:number;used:number
 files:{id:string;name:string;public:number;folder:string;bytes:number}[]
 collections:{name:string;schema_json:string;version:number;indexes:string[];unique:string[]}[];documents:{data:Dict;subject:string;id:string;revision:number}[];next?:string|null
}
/** Arabic meaning of every scope the API knows (`Projects::SCOPES` and `Platform::EXTRA`). */
export const scopeInfo:Record<string,string>={
 'config.read':'جلب الإعدادات المنشورة','flags.read':'جلب الميزات (تشغيل/إيقاف)','notices.read':'قراءة الرسائل داخل التطبيق',
 'events.write':'إرسال عدّادات الأحداث','crash.write':'إرسال تقارير الأعطال','auth.start':'إنشاء الحسابات وتسجيل الدخول',
 'documents.read':'قراءة مستندات المستخدم','documents.write':'إنشاء المستندات وتعديلها وحذفها','licenses.use':'تفعيل الترخيص والتحقق منه',
 'files.read':'قراءة الملفات المحلية','files.write':'رفع الملفات المحلية وحذفها','objects.read':'قراءة ملفات R2','objects.write':'رفع ملفات R2 وحذفها',
 'ai.use':'استخدام مسارات الذكاء الاصطناعي','mail.send':'إرسال رسائل من الخادم (مفتاح خادم فقط)'
}
export const titles:Record<string,string>={usage:'المساحة والاستهلاك',activity:'النشاط والنسخ',overview:'نظرة عامة',apps:'التطبيقات',config:'الإعدادات عن بُعد',auth:'المصادقة',database:'قاعدة البيانات',storage:'التخزين',objects:'التخزين',licenses:'التراخيص',email:'البريد',notifications:'الإشعارات',analytics:'التحليلات',ai:'بوابة الذكاء الاصطناعي',providers:'المزوّدون',keys:'المفاتيح',security:'الأمان والجلسات',recovery:'النسخ الاحتياطية والسجل',settings:'إعدادات المشروع'}
Object.assign(errors,{invalid_range:'اختر فترة ضمن آخر 30 يوماً بتوقيت UTC.',invalid_schema:'راجع أسماء الحقول وأنواعها في بنية المجموعة.',invalid_document:'تحقق من تطابق جميع الحقول مع بنية المجموعة.',invalid_index:'اختر حتى 4 حقول بسيطة ضمن بنية المجموعة.',schema_in_use:'لا يمكن تغيير الحقول بعد حفظ مستندات. أنشئ مجموعة جديدة.',invalid_template:'راجع متغيرات القالب. ضع الرمز في النص فقط.',invalid_backends:'راجع أماكن التخزين المسموحة.',invalid_storage_default:'اختر التخزين الافتراضي من الأنواع المسموحة.',native_origin:'المصدر متاح لتطبيقات الويب فقط.',invalid_origin:'أدخل مصدر HTTPS دون مسار.',invalid_package:'أدخل اسم حزمة أندرويد صالحاً.',invalid_bundle:'أدخل معرّف الحزمة لنظام iOS صالحاً.',invalid_limit:'راجع حدود الاستخدام.',invalid_bucket:'راجع معرّف حساب R2 واسم الحاوية.',secret_required:'أدخل بيانات اعتماد المزوّد.',invalid_secret:'بيانات اعتماد غير صالحة.',bucket_in_use:'لا يمكن تغيير الحاوية مع وجود ملفات.',unknown_app:'التطبيق متوقف أو غير موجود.',invalid_scope:'تحقق من صلاحيات التطبيق ونوع المفتاح.',sharing_requires_auth:'مشاركة البيانات تتطلب مشاركة الحسابات.'})
const listKeys=['allowed_scopes','history','users','keys','usage','audit','logs','providers','routes','remote','notices','objects','licenses','events','files','collections','documents','crashes','backups','deliveries','mail_usage','email_settings','projects','apps'] as const
const emptyReport:Report={event:'',daily:[],from:'',to:'',today:'',minimum:'',app:'',offset:0,more:false,rows:[],events:[],environments:[]}
const emptyTemplates:Templates={reset:{subject:'',text:''},verify:{subject:'',text:''},message:{subject:'',text:''}}
/** Parses a stored JSON list (key scopes, config) without ever throwing. */
export function parseList<T=string>(value:unknown):T[]{
 if(Array.isArray(value))return value as T[]
 try{const v=JSON.parse(String(value));return Array.isArray(v)?v:[]}catch{return[]}
}
/** The server returns only the fields the current section needs. Every field the UI reads gets a safe default here. */
export function normalizeView(raw:Partial<View>|undefined|null):View{
 const v:Record<string,unknown>={...(raw||{})}
 for(const k of listKeys)if(!Array.isArray(v[k]))v[k]=[]
 for(const k of ['suppressed','collection_count','bytes','used','keys_active'])if(typeof v[k]!=='number')v[k]=0
 if(typeof v.published!=='string')v.published='[]'
 v.report={...emptyReport,...((v.report&&typeof v.report==='object'?v.report:{}) as object)}
 v.templates={...emptyTemplates,...((v.templates as object)||{})}
 const lu=v.local_usage as {bytes?:number;files?:number}|undefined
 v.local_usage={bytes:Number(lu?.bytes)||0,files:Number(lu?.files)||0}
 if(v.backup===undefined)v.backup=null
 v.more=!!v.more
 const sel=(v.selected&&typeof v.selected==='object'?v.selected:{}) as Partial<Project>
 v.selected={project:'',env:'',name:'',enabled:0,version:0,revision:0,description:'',quota:0,registration:false,...sel,
  services:Array.isArray(sel.services)?sel.services:[],draft:typeof sel.draft==='string'?sel.draft:'[]'}
 v.apps=(v.apps as App[]).map(a=>({...a,scopes:Array.isArray(a.scopes)?a.scopes:[],allowed_backends:Array.isArray(a.allowed_backends)?a.allowed_backends:[],
  daily:Number(a.daily)||0,ai_daily:Number(a.ai_daily)||0,ai_budget:Number(a.ai_budget)||0,mail_daily:Number(a.mail_daily)||0,local_mb:Number(a.local_mb)||0,storage_mb:Number(a.storage_mb)||0}))
 return v as unknown as View
}
/** Arabic message for anything thrown. Raw English exceptions never reach the screen. */
export function friendly(e:unknown):string{
 if(e instanceof SyntaxError)return 'راجع صيغة JSON'
 const m=e instanceof Error?e.message:String(e)
 return /[\u0600-\u06FF]/.test(m)?m:'تعذّر إتمام العملية. حاول مرة أخرى.'
}
export const fault=ref<{detail:string}|null>(null)
export function reportFault(e:unknown){fault.value={detail:e instanceof Error?(e.stack||e.message).slice(0,800):String(e).slice(0,800)}}
export const paletteOpen=ref(false)
export type Density='comfortable'|'compact'
export const density=ref<Density>((()=>{try{return localStorage.getItem('cloud.density')==='compact'?'compact':'comfortable'}catch{return'comfortable'}})())
export function setDensity(v:Density){density.value=v;try{localStorage.setItem('cloud.density',v)}catch{/* optional */}}
export const creating=ref<''|'project'|'env'>(''),sessionLost=ref(false),refreshing=ref(false),dialogCount=ref(0),errorCode=ref(''),lastRefresh=ref(0)
let router:Router
export function bindRouter(instance:Router){router=instance}
export const validSlug=(v:unknown):v is string=>typeof v==='string'&&/^[a-z][a-z0-9-]{1,39}$/.test(v)
export function link(section:string,extraQuery:Record<string,string>={}){
 return {name:section,params:{project:ctx.project,env:ctx.env},query:{...(ctx.target?{app:ctx.target}:{}),...extraQuery}}
}
export function lastContext(){
 try{
  const value=JSON.parse(localStorage.getItem('cloud.last')||'null')
  if(validSlug(value?.project)&&validSlug(value?.env))return {project:value.project,env:value.env}
 }catch{}
 return null
}
export const session=ref(false), busy=ref(false), loading=ref(false), error=ref(''), toast=ref(''),toastTone=ref<'ok'|'danger'>('ok'), secret=ref(''),secretTitle=ref('')
export const view=shallowRef<View>(), p=computed(()=>view.value!.selected), data=computed(()=>view.value!)
export const ctx=reactive({project:'',env:'',target:'',section:'overview',collection:'',after:'',search:'',offset:0})
let loadedKey=''
const viewKey=()=>[ctx.project,ctx.env,ctx.target,ctx.section].join('/')
export const typedFor=()=>ctx.project+'/'+ctx.env
export const isProd=computed(()=>ctx.env==='prod')
export const secretMeta=ref<{kind?:string;scopes?:string[];until?:number}>()
export function forgetSecret(){secret.value='';secretTitle.value='';secretMeta.value=undefined}
const fmtDate=new Intl.DateTimeFormat('ar-u-nu-latn',{dateStyle:'short',timeStyle:'short',timeZone:'Africa/Khartoum',hourCycle:'h23'})
const fmtClock=new Intl.DateTimeFormat('ar-u-nu-latn',{hour:'2-digit',minute:'2-digit',timeZone:'Africa/Khartoum',hourCycle:'h23'})
/** Any value that is not a plausible timestamp prints a dash instead of throwing a RangeError. */
const validDate=(ms:number)=>Number.isFinite(ms)&&Math.abs(ms)<=8.64e15
export const date=(time:number)=>time&&validDate(time*1000)?fmtDate.format(new Date(time*1000)):'—'
export const isoTime=(sec:number)=>sec&&validDate(sec*1000)?new Date(sec*1000).toISOString():''
export const clock=(ms:number)=>ms&&validDate(ms)?fmtClock.format(new Date(ms)):''
export const tzLabel='بتوقيت الخرطوم'
export const usd=(micro:number)=>'$'+((Number(micro)||0)/1e6).toFixed(6)
export const service=(key:string)=>p.value.services.includes(key)
let timer=0,epoch=0
export function inform(message:string,tone:'ok'|'danger'='ok'){toast.value=message;toastTone.value=tone;clearTimeout(timer);timer=window.setTimeout(()=>toast.value='',3600)}
export function clear(){session.value=false;sessionLost.value=false;refreshing.value=false;error.value='';errorCode.value='';epoch++;forgetSecret();view.value=undefined;loading.value=false;Object.assign(ctx,{project:'',env:'',target:''});resetPage()}
export function resetPage(){Object.assign(ctx,{collection:'',after:'',search:'',offset:0})}
/** Used when the server (or a proxy in front of it) answers without a JSON error envelope. */
const statusCodes:Record<number,string>={401:'session',413:'too_large',429:'too_many',502:'unavailable',503:'unavailable',504:'unavailable'}
export async function request<T=Dict>(action:string,body:object={}):Promise<T>{
 let res:Response
 try{res=await fetch(api+'owner/'+action,{credentials:'include',method:'POST',headers:{'X-Cloud-Console':'1','Content-Type':'application/json'},body:JSON.stringify(body),signal:AbortSignal.timeout(20000)})}
 catch{throw Error('تعذّر الاتصال بالخادم. تحقّق من الشبكة.')}
 const raw:unknown=await res.json().catch(()=>null)
 const result=(raw&&typeof raw==='object'&&!Array.isArray(raw)?raw:{}) as Dict&{ok?:boolean;code?:string;details?:{retry_after?:number}}
 if(res.status===401&&session.value)sessionLost.value=true
 if(result.ok!==true){
  const code=String(result.code||statusCodes[res.status]||'')
  errorCode.value=errors[code]?'':code
  const wait=Math.round(Number(res.headers.get('Retry-After')||result.details?.retry_after))
  if(code==='too_many'&&wait>0&&wait<=3600)throw Error('طلبات كثيرة. أعد المحاولة بعد '+wait+' ثانية.')
  throw Error(errors[code]||'تعذر تنفيذ الطلب')
 }
 return result as T
}
export async function refresh(){
 const id=++epoch
 loading.value=!view.value||loadedKey!==viewKey()
 refreshing.value=!loading.value
 error.value='';errorCode.value=''
 try{
  const result=await request<View>('view',{...ctx,section:ctx.section==='activity'?'recovery':ctx.section,report:ctx.section==='analytics'?{}:undefined,project:ctx.project||undefined,env:ctx.env||undefined})
  if(id!==epoch)return
  const normal=normalizeView(result);ctx.project=normal.selected.project||ctx.project;ctx.env=normal.selected.env||ctx.env;view.value=normal;loadedKey=viewKey()
  lastRefresh.value=Date.now()
  try{localStorage.setItem('cloud.last',JSON.stringify({project:ctx.project,env:ctx.env}))}catch{}
 }catch(e){if(id===epoch){if(loadedKey!==viewKey())view.value=undefined;error.value=friendly(e)}}
 finally{if(id===epoch){loading.value=false;refreshing.value=false}}
}
export async function run(work:()=>Promise<unknown>){
 if(busy.value)return
 busy.value=true;error.value='';errorCode.value=''
 try{return await work()}catch(e){error.value=friendly(e);throw e}
 finally{busy.value=false}
}
const done:Record<string,string>={
 draft:'حُفظت المسودة. لن يراها المستخدمون حتى تنشرها.',publish:'نُشرت الإعدادات وصارت متاحة للتطبيقات.',rollback:'استُعيد الإصدار ونُشر.',
 settings:'حُفظت إعدادات البيئة.',application:'حُفظ التطبيق.',revoke:'سُحب المفتاح وتوقف فوراً.',backup:'أُنشئت النسخة الاحتياطية.',
 restore:'استُعيدت البيانات. شغّل البيئة عندما تتأكد.',user:'تم تحديث الحساب.',file:'حُذف الملف نهائياً.',document:'تم تحديث المستند.',
 collection:'حُفظت بنية المجموعة.',notify:'نُشرت الرسالة.',withdraw:'سُحبت الرسالة.',license:'تم تنفيذ عملية الترخيص.','license-policy':'حُفظت شروط الترخيص.',
 connector:'حُفظ المزوّد.','email-settings':'حُفظت إعدادات البريد.','ai-route':'حُفظ مسار AI.','disk-settings':'حُفظت ميزانية المساحة.'
}
export async function change(action:string,body:object={}){
 await run(async()=>{
  const r=await request(action,{...ctx,version:view.value?.selected.version,...body})
  if(action==='create'){
   const {project,env}=body as Project
   await router.push({name:'overview',params:{project,env}})
   return
  }
  if(r.secret){
   const input=body as {kind?:string;scopes?:string[];key_id?:string}
   const key=input.key_id?data.value.keys?.find(k=>k.id===input.key_id):undefined
   const meta=(r.secretMeta??r) as {kind?:string;scopes?:string[]}
   const kind=meta.kind||key?.kind||input.kind||(action==='application'?'public':undefined)
   const scopes=meta.scopes||(key?parseList(key.scopes):input.scopes?.filter(s=>s!=='mail.send'||kind==='server'))
   secretMeta.value={kind,scopes,until:Number(r.until)||undefined}
   secretTitle.value=r.until?'رمز لمرة واحدة حتى '+date(Number(r.until)):'انسخ المفتاح الآن'
   secret.value=String(r.secret)
  }
  await refresh()
  if(!secret.value)inform(Object.hasOwn(done,action)?done[action]:'تم الحفظ')
 })
}
export async function choose(project:string,env:string,target=''){
 if(busy.value)return
 const query:Record<string,string>={}
 if(target)query.app=target
 const tab=router.currentRoute.value.query.tab
 if(typeof tab==='string')query.tab=tab
 await router.push({name:ctx.section,params:{project,env},query})
}
export function scopesFor(app:string){return data.value.apps.find(a=>a.slug===app)?.scopes??[]}

export {relTime,isolate,formatBytes,formatQty,formatOf,qtyBytes,pctOf,hasLimit,bytesText,BLOCKED} from './format'
const actions:Record<string,string>={
 create:'أُنشئت البيئة',application:'سُجّلت بيانات التطبيق',settings:'تغيّرت إعدادات البيئة',
 issue:'صدر مفتاح API',rotate:'استُبدل مفتاح API',revoke:'سُحب مفتاح API',
 draft:'حُفظت مسودة الإعدادات',publish:'نُشر إصدار إعدادات',rollback:'استُعيد إصدار إعدادات',
 user:'تغيّرت حالة حساب أو جلساته',file:'تغيّرت الملفات',collection:'حُفظت بنية مجموعة',
 document:'تغيّر مستند',license:'نُفّذت عملية ترخيص','license-policy':'تغيّرت شروط الترخيص',
 backup:'أُنشئت نسخة احتياطية',restore:'استُعيدت بيانات نسخة احتياطية',connector:'تغيّرت إعدادات المزوّد',
 'email-settings':'حُفظت إعدادات البريد','ai-route':'حُفظ مسار AI',notify:'نُشرت رسالة',withdraw:'سُحبت رسالة',
 'disk-settings':'تغيّرت ميزانية القرص',
 'owner-login':'تسجيل دخول المالك','owner-login-failed':'محاولة دخول فاشلة',
 'owner-logout':'تسجيل خروج المالك','owner-logout-all':'خروج من كل الأجهزة','owner-disconnect-session':'فصل جلسة مالك'
}
export function describeAction(action:string):string{return Object.hasOwn(actions,action)?actions[action]:action}
const states:Record<string,string>={ready:'جاهز',pending:'قيد المعالجة',failed:'فشل',active:'نشط',disabled:'متوقف',deleted:'محذوف'}
export function formatState(value:string){return Object.hasOwn(states,value)?states[value]:value}

const platforms:Record<string,string>={android:'أندرويد',ios:'iOS',web:'ويب',macos:'macOS',windows:'ويندوز',linux:'لينكس',server:'خادم',other:'أخرى'}
export const formatPlatform=(v:string)=>Object.hasOwn(platforms,v)?platforms[v]:v
const purposes:Record<string,string>={verify:'تأكيد البريد',reset:'استعادة كلمة المرور',message:'رسالة من التطبيق'}
export const formatPurpose=(v:string)=>Object.hasOwn(purposes,v)?purposes[v]:v
const mailStates:Record<string,string>={accepted:'قُبلت للإرسال',delivered:'سُلّمت',failed:'فشلت',bounced:'ارتدّت',complained:'شكوى',limited:'تجاوزت الحد',queued:'بانتظار الإرسال'}
export const formatMail=(v:string)=>Object.hasOwn(mailStates,v)?mailStates[v]:v
const flagTypes:Record<string,string>={boolean:'تشغيل/إيقاف',number:'رقم',string:'نص',json:'JSON'}
export const formatFlagType=(v:string)=>Object.hasOwn(flagTypes,v)?flagTypes[v]:v

const envNames:Record<string,string>={prod:'إنتاج',test:'اختبار',dev:'تطوير'}
export const formatEnv=(v:string)=>Object.hasOwn(envNames,v)?envNames[v]:v

export const pageInfo:Record<string,{about:string;help:string}>={
 overview:{about:'حالة هذه البيئة في نظرة واحدة.',help:'تجمع هذه الصفحة ما يحتاج انتباهك، واستهلاك اليوم، وحالة الخدمات، وآخر العمليات. تتحدث عند الضغط على زر التحديث.'},
 config:{about:'قيم وميزات يقرؤها التطبيق دون تحديث.',help:'عدّل المسودة أولاً ثم انشرها. لا يرى التطبيق إلا الإصدار المنشور، ويمكنك الرجوع إلى إصدار سابق.'},
 auth:{about:'حسابات مستخدمي تطبيقاتك.',help:'يسجّل المستخدمون من التطبيق نفسه. من هنا تبحث عن حساب وتعلّقه أو تنهي جلساته.'},
 database:{about:'مجموعات ومستندات يحفظها التطبيق.',help:'كل مجموعة لها بنية حقول ثابتة. لا تُعدَّل الحقول بعد حفظ مستندات.'},
 storage:{about:'ملفات التطبيقات على الاستضافة نفسها.',help:'الحد الأقصى للملف الواحد 1 ميبيبايت. ملفات أكبر تحتاج Cloudflare R2.'},
 objects:{about:'ملفات التطبيقات على Cloudflare R2.',help:'تتطلب إعداد المزوّد R2 ومنح التطبيق صلاحيته.'},
 licenses:{about:'تراخيص التفعيل لتطبيقاتك.',help:'يربط الترخيص بجهاز أو بحساب. الرمز يظهر مرة واحدة عند الإصدار.'},
 notifications:{about:'رسائل داخل التطبيق.',help:'يقرأ التطبيق الرسائل النشطة غير المنتهية، ويمكنك سحبها في أي وقت.'},
 email:{about:'رسائل التحقق والاستعادة من التطبيقات.',help:'لكل تطبيق مزوّد وحد في الدقيقة وقوالب. حالة «قُبلت» لا تعني التسليم.'},
 analytics:{about:'استخدام التطبيقات والأحداث والأعطال.',help:'الأرقام يومية بتوقيت UTC لآخر 30 يوماً.'},
 ai:{about:'مسارات نماذج الذكاء الاصطناعي.',help:'لكل مسار نموذج وتسعير. تحدّ المنصة الطلبات والتكلفة لكل تطبيق.'},
 apps:{about:'التطبيقات المسجّلة في هذه البيئة.',help:'لكل تطبيق هوية وصلاحيات وحدود يومية. أصدر له مفتاحاً من صفحة المفاتيح.'},
 providers:{about:'ربط خدمات خارجية مثل R2 وResend.',help:'تُحفظ أسرار المزوّدين مشفّرة ولا تُعرض بعد الحفظ.'},
 keys:{about:'مفاتيح اتصال التطبيقات.',help:'المفتاح العام داخل التطبيق، ومفتاح الخادم سرّي ولا يوضع في تطبيق أبداً.'},
 activity:{about:'سجل العمليات والجلسات والنسخ.',help:'أنشئ نسخة احتياطية قبل أي تغيير كبير. الاستعادة تحتاج إيقاف البيئة.'},
 usage:{about:'المساحة المستخدمة على الاستضافة.',help:'القياس يقرأ ملفات المنصة فقط. أدخل ميزانية الاستضافة للتنبيهات.'},
 settings:{about:'إعدادات المشروع والبيئة.',help:'الإيقاف والتسجيل المفتوح في منطقة الخطر أسفل الصفحة.'}
}
export const sectionTabs:Record<string,{to:string;label:string}[]>={
 storage:[{to:'storage',label:'التخزين المحلي'},{to:'objects',label:'Cloudflare R2'}],
 objects:[{to:'storage',label:'التخزين المحلي'},{to:'objects',label:'Cloudflare R2'}]
}
