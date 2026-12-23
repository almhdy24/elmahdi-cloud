import {ref, shallowRef, computed, reactive} from 'vue'
import type {Router} from 'vue-router'
import {errors} from './messages'
import {titles,done,actions,states,platforms,purposes,mailStates,flagTypes,envNames,pageInfo,sectionTabs,scopeInfo} from './labels'
export {titles,pageInfo,sectionTabs,scopeInfo}
export const local=location.hostname==='127.0.0.1'
// Development only: screenshots and tests may point the local console at another local API (for example the disposable one on 8789).
const devApi=()=>{try{return import.meta.env.DEV?localStorage.getItem('cloud.api'):null}catch{return null}}
export const api=(local?(devApi()||'http://127.0.0.1:8788'):'https://api.almhdy24.com')+'/api/v1/'
import type {StorageBudget} from './storageBudget'
export type Dict=Record<string,unknown>
export interface Project {project:string;env:string;name:string;enabled:number;services:string[];version:number;revision:number;draft:string;description:string;quota:number;registration:boolean}
export interface App {lifecycle?:{state:'archived'|'pending_delete';changed:number;purge_after:number|null}|null;slug:string;name:string;platform:string;client:string;origin:string;enabled:number;share_data:number;share_auth:number;scopes:string[];daily:number;ai_daily:number;ai_budget:number;mail_daily:number;default_storage:string|null;allowed_backends:string[];local_mb:number;storage_mb:number}
export interface Usage {app:string;metric:string;day:string;count:number;cost:number;failures:number;units_in:number;units_out:number}
export interface License {id:string;label:string;subject:string|null;features:string[];mode:string;status:string;seats:number;expires:number|null;revoked:number|null;devices:{id:string;name:string;created:number}[];code_until:number|null;hardware:string;created:number}
export interface TrialSetting {app:string;enabled:boolean;days:number;features:string[]}
export interface Trial {id:string;app:string;device:string;hardware:boolean;subject:string|null;features:string[];started:number;expires:number;status:string}
export interface Metrics {requests:number;events:number;ai:number;cost:number;failures:number;input:number;output:number}
/** Event insights (D5 to D8), present once the server has the tables. */
export interface Insights {active:{day:string;active:number;new:number}[];uniques:{name:string;uniques:number}[];props:{prop:string;value:string;count:number}[];
 versions:{version:string;count:number}[];retention:{day:string;size:number;d1:number|null;d7:number|null}[];funnel:{name:string;count:number}[]}
export interface Report {insights?:Insights;event:string;daily:{day:string;app:string;count:number}[];from:string;to:string;today:string;minimum:string;app:string;offset:number;more:boolean;rows:(Metrics&{app:string;day:string})[];events:{name:string;total:number;latest:string}[];environments:(Metrics&{env:string})[]}
export type Templates=Record<'reset'|'verify'|'message',{subject:string;text:string}>
export interface MailConfig {app:string;provider:string;sender:string;per_minute:number;retries:number;templates:Templates}
export interface View {
 storage_budget:StorageBudget|null
 alerts?:{email:string}
 templates:Templates;email_settings:MailConfig[];suppressed:number
 deliveries:{app:string;purpose:string;provider:string;status:string;attempts:number;created:number;updated:number}[]
 mail_usage:{app:string;status:string;total:number}[]
 report:Report
 selected:Project;projects:Pick<Project,"project"|"env"|"name">[];apps:App[];allowed_scopes:string[]
 history:{revision:number;reason:string;created:number}[];published:string
 crashes?:{app:string;fingerprint:string;message:string;stack:string;version:string;platform:string;total:number;first:number;last:number}[]
 users:{id:string;name:string;email:string;active:number;verified:number;created:number}[];searched?:string
 keys:{id:string;app:string;kind:string;scopes:string;created:number;revoked:number;label?:string;last_used?:number|null}[];key_labels?:boolean
 usage:Usage[];audit:{id?:number;action:string;created:number}[];logs:View['audit'];logs_more?:boolean;keys_active:number
 providers:{service:string;enabled:number;settings:Record<string,string>;updated:number}[]
 routes:{app:string;alias:string;model:string;provider:string;price_in:number;price_out:number;max_output:number;enabled:number}[]
 remote:{app:string;bytes:number;files:number}[]
 notices:{id:number;title:string;body:string;app:string;active:number;expires:number}[]
 objects:{id:string;app:string;bytes:number;name:string;state:string;created:number}[]
 licenses:License[];trial_settings:TrialSetting[];trials:Trial[];more:boolean;events:{label:string;action:string;created:number}[]
 collection_count:number;local_usage:{bytes:number;files:number};backup?:{created:number;bytes:number;digest?:string}|null;backups?:{created:number;bytes:number;digest:string}[];bytes:number;used:number
 backup_stores:BackupStore[];backup_sets:BackupSet[]
 private_stores:{app:string;name:string;users:number;documents:number;files:number}[]
 files:{id:string;name:string;public:number;folder:string;bytes:number}[]
 collections:{name:string;schema_json:string;version:number;indexes:string[];unique:string[]}[];documents:{data:Dict;subject:string;id:string;revision:number}[];next?:string|null
}
const listKeys=['allowed_scopes','history','users','keys','usage','audit','logs','providers','routes','remote','notices','objects','licenses','trial_settings','trials','events','files','collections','documents','crashes','backups','backup_stores','backup_sets','private_stores','deliveries','mail_usage','email_settings','projects','apps'] as const
/** One data store of the environment: the shared store (app null) or an app that keeps its data private. */
export type BackupStore={app:string|null;name:string;has_data:boolean;backup:{created:number;bytes:number}|null}
export type BackupCounts={users:number;documents:number;files:number;bytes:number}
export type BackupSet={app:string|null;name:string;live:BackupCounts;backups:(BackupCounts&{created:number;digest:string})[]}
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
 const sb=v.storage_budget as {figures?:unknown;settings?:unknown}|null|undefined
 if(!sb||typeof sb!=='object'||!sb.figures||!sb.settings)v.storage_budget=null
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
/** An error whose message is written for the owner. Anything else is replaced by a generic line. */
export class UiError extends Error{}
export function friendly(e:unknown):string{
 if(e instanceof SyntaxError)return 'The JSON is not valid. Check its syntax.'
 return e instanceof UiError?e.message:'The operation failed. Try again.'
}
export const fault=ref<{detail:string}|null>(null)
export function reportFault(e:unknown){fault.value={detail:e instanceof Error?(e.stack||e.message).slice(0,800):String(e).slice(0,800)}}
export const paletteOpen=ref(false)
export type Density='comfortable'|'compact'
export const density=ref<Density>((()=>{try{return localStorage.getItem('cloud.density')==='compact'?'compact':'comfortable'}catch{return'comfortable'}})())
export function setDensity(v:Density){density.value=v;try{localStorage.setItem('cloud.density',v)}catch{/* optional */}}
export const errorStatus=ref(0)
export const creating=ref<''|'project'|'env'>(''),sessionLost=ref(false),refreshing=ref(false),dialogCount=ref(0),errorCode=ref(''),lastRefresh=ref(0)
let router:Router
export function bindRouter(instance:Router){router=instance}
export const validSlug=(v:unknown):v is string=>typeof v==='string'&&/^[a-z][a-z0-9-]{1,39}$/.test(v)
// Live field checks. They return '' when the value is fine or empty (empty is handled by `required`), otherwise a sentence for the owner.
export const idRule='Lowercase letters, digits and hyphens. Starts with a letter. 2 to 40 characters.'
export function idProblem(v:string,example='my-app'):string{
 if(!v||/^[a-z][a-z0-9-]{1,39}$/.test(v))return ""
 if(/[A-Z]/.test(v))return 'Use lowercase letters only. Example: '+example
 if(/^[^a-z]/.test(v))return 'Start with a lowercase letter. Example: '+example
 if(v.length<2)return 'Use at least 2 characters. Example: '+example
 if(v.length>40)return 'Use at most 40 characters.'
 return 'Use only letters a to z, digits and hyphens (no spaces or underscores). Example: '+example
}
export const versionRule=/^\d{1,6}(\.\d{1,6}){0,3}$/
export const versionProblem=(v:string)=>!v||versionRule.test(v)?'':'Use numbers and dots, like 1.2.0'
export const featureRule=/^[a-z][a-z0-9_]{0,39}$/
export const featureProblem=(v:string)=>!v||featureRule.test(v)?'':'Use lowercase letters, digits and underscores, starting with a letter. Example: pro_export'
export const scopeRule=/^[a-z]+(\.[a-z]+)+$/
export const scopeProblem=(v:string)=>!v||scopeRule.test(v)?'':'A scope looks like documents.read'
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
export const secretMeta=ref<{kind?:string;scopes?:string[];until?:number;app?:string}>()
export function forgetSecret(){secret.value='';secretTitle.value='';secretMeta.value=undefined}
const fmtDate=new Intl.DateTimeFormat('en-US',{year:'numeric',month:'short',day:'numeric',hour:'2-digit',minute:'2-digit',timeZone:'Africa/Khartoum',hourCycle:'h23'})
const fmtClock=new Intl.DateTimeFormat('en-US',{hour:'2-digit',minute:'2-digit',timeZone:'Africa/Khartoum',hourCycle:'h23'})
/** Any value that is not a plausible timestamp prints a dash instead of throwing a RangeError. */
const validDate=(ms:number)=>Number.isFinite(ms)&&Math.abs(ms)<=8.64e15
export const date=(time:number)=>time&&validDate(time*1000)?fmtDate.format(new Date(time*1000)):'—'
export const isoTime=(sec:number)=>sec&&validDate(sec*1000)?new Date(sec*1000).toISOString():''
export const clock=(ms:number)=>ms&&validDate(ms)?fmtClock.format(new Date(ms)):''
export const tzLabel='GMT+2, Khartoum'
export const usd=(micro:number)=>'$'+((Number(micro)||0)/1e6).toFixed(6)
export const service=(key:string)=>p.value.services.includes(key)
let timer=0,epoch=0
/** An optional Undo-style action on the toast. It stays 8 s instead of 3.6 s so a phone user can reach it. */
export const toastAction=ref<{label:string;run:()=>void|Promise<unknown>}|null>(null)
export function inform(message:string,tone:'ok'|'danger'='ok',action?:{label:string;run:()=>void|Promise<unknown>}){
 toast.value=message;toastTone.value=tone;toastAction.value=action??null;clearTimeout(timer)
 timer=window.setTimeout(()=>{toast.value='';toastAction.value=null},action?8000:3600)
}
export function dismissToast(){clearTimeout(timer);toast.value='';toastAction.value=null}
export function clear(){session.value=false;sessionLost.value=false;refreshing.value=false;error.value='';errorCode.value='';epoch++;forgetSecret();view.value=undefined;loading.value=false;Object.assign(ctx,{project:'',env:'',target:''});resetPage()}
export function resetPage(){Object.assign(ctx,{collection:'',after:'',search:'',offset:0})}
/** Used when the server (or a proxy in front of it) answers without a JSON error envelope. */
const statusCodes:Record<number,string>={401:'session',413:'too_large',429:'too_many',502:'unavailable',503:'unavailable',504:'unavailable'}
/** Downloads one backup (of the shared store, or of the app named by `target`) through the owner session and password, checks its SHA-256 against the digest the owner chose, then offers it as a file. */
export async function downloadBackup(digest:string,password:string,target:string|null=null):Promise<void>{
 let res:Response
 try{res=await fetch(api+'owner/backup-download',{credentials:'include',method:'POST',headers:{'X-Cloud-Console':'1','Content-Type':'application/json'},body:JSON.stringify({project:ctx.project,env:ctx.env,digest,password,...(target?{target}:{})}),signal:AbortSignal.timeout(180000)})}
 catch{errorCode.value='network';errorStatus.value=0;throw new UiError('Could not reach the server. Check your connection and try again.')}
 if(!res.ok){
  if(res.status===401&&session.value)sessionLost.value=true
  const raw=await res.json().catch(()=>null) as {code?:string}|null
  const code=String(raw?.code||statusCodes[res.status]||'')
  errorCode.value=code;errorStatus.value=res.status
  throw new UiError(errors[code]||'The download failed. Try again, and share the error code if it keeps happening.')
 }
 const blob=await res.blob()
 const sum=Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',await blob.arrayBuffer())),b=>b.toString(16).padStart(2,'0')).join('')
 if(sum!==digest){errorCode.value='checksum';throw new UiError('The downloaded file did not match its checksum and was discarded. Try again.')}
 const name=/filename="([^"]+)"/.exec(res.headers.get('Content-Disposition')||'')?.[1]||'backup.sqlite'
 const url=URL.createObjectURL(blob),a=document.createElement('a')
 a.href=url;a.download=name;document.body.appendChild(a);a.click();a.remove()
 setTimeout(()=>URL.revokeObjectURL(url),60000)
}
export async function request<T=Dict>(action:string,body:object={},headers:Record<string,string>={}):Promise<T>{
 let res:Response
 try{res=await fetch(api+'owner/'+action,{credentials:'include',method:'POST',headers:{'X-Cloud-Console':'1','Content-Type':'application/json',...headers},body:JSON.stringify(body),signal:AbortSignal.timeout(20000)})}
 catch{errorCode.value='network';errorStatus.value=0;throw new UiError('Could not reach the server. Check your connection and try again.')}
 const raw:unknown=await res.json().catch(()=>null)
 const result=(raw&&typeof raw==='object'&&!Array.isArray(raw)?raw:{}) as Dict&{ok?:boolean;code?:string;details?:{retry_after?:number}}
 if(res.status===401&&session.value)sessionLost.value=true
 if(result.ok!==true){
  const code=String(result.code||statusCodes[res.status]||'')
  errorCode.value=code;errorStatus.value=res.status
  const wait=Math.round(Number(res.headers.get('Retry-After')||result.details?.retry_after))
  if(code==='too_many'&&wait>0&&wait<=3600)throw new UiError('Rate limit reached. Try again in '+wait+' s.')
  throw new UiError(errors[code]||'The request failed. Try again, and share the error code if it keeps happening.')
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
export async function refreshAfterSave(){
 const pending=refresh()
 const id=epoch
 await pending
 if(id!==epoch)return false
 if(!error.value)return true
 error.value='Saved, but the page could not be refreshed. '+error.value
 dismissToast()
 return false
}
export function parseJsonField(text:string,field:string){
 try{return JSON.parse(text)}
 catch{
  errorCode.value=''
  error.value=field+' contains invalid JSON. Check the syntax and try again.'
  throw new UiError(error.value)
 }
}
export async function run(work:()=>Promise<unknown>){
 if(busy.value)return
 busy.value=true;error.value='';errorCode.value=''
 try{return await work()}catch(e){error.value=friendly(e);throw e}
 finally{busy.value=false}
}
export async function change(action:string,body:object={},headers:Record<string,string>={}){
 await run(async()=>{
  const r=await request(action,{...ctx,version:view.value?.selected.version,...body},headers)
  if(action==='create'){
   const {project,env}=body as Project
   await router.push({name:'overview',params:{project,env}})
   return
  }
  if(r.secret){
   const input=body as {kind?:string;scopes?:string[];key_id?:string;app?:string}
   const key=input.key_id?data.value.keys?.find(k=>k.id===input.key_id):undefined
   const meta=(r.secretMeta??r) as {kind?:string;scopes?:string[]}
   const kind=meta.kind||key?.kind||input.kind||(action==='application'?'public':undefined)
   const scopes=meta.scopes||(key?parseList(key.scopes):input.scopes?.filter(s=>s!=='mail.send'||kind==='server'))
   secretMeta.value={kind,scopes,until:Number(r.until)||undefined,app:key?.app||input.app||undefined}
   secretTitle.value=r.until?'One-time code, valid until '+date(Number(r.until)):'Copy the key now'
   secret.value=String(r.secret)
  }
  if(await refreshAfterSave()&&!secret.value)inform(Object.hasOwn(done,action)?done[action]:'Saved.')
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

export {relTime,isolate,num,formatBytes,formatQty,formatOf,qtyBytes,pctOf,hasLimit,bytesText,BLOCKED} from './format'
export function describeAction(action:string):string{
 if(typeof action!=='string')return action
 if(Object.hasOwn(actions,action))return actions[action]
 // Owner-level Trash rows carry the item: "trash-purge:my-app/prod".
 // Some rows carry more parts: "app-archive:temp-app", "license-api:issue:<key id>".
 const [head,...rest]=action.split(':')
 return rest.length&&Object.hasOwn(actions,head)?actions[head]+' · '+rest.join(' · '):action
}
export interface TrashItem {project:string;env:string;name:string;trashed_at:number;purge_after:number;days_left:number;purging:boolean;erasable_at:number;bytes:number;remote_files:number}
export interface TrashList {items:TrashItem[];schema_outdated:boolean;retention_days:number}
export function formatState(value:string){return Object.hasOwn(states,value)?states[value]:value}

export const formatPlatform=(v:string)=>Object.hasOwn(platforms,v)?platforms[v]:v
export const formatPurpose=(v:string)=>Object.hasOwn(purposes,v)?purposes[v]:v
export const formatMail=(v:string)=>Object.hasOwn(mailStates,v)?mailStates[v]:v
export const formatFlagType=(v:string)=>Object.hasOwn(flagTypes,v)?flagTypes[v]:v

export const formatEnv=(v:string)=>Object.hasOwn(envNames,v)?envNames[v]:v

