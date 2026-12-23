import {featureContext} from './featureContext'
// Push notifications: state and calls for the Push tab. Uses request() and refresh() from api.ts and adds nothing to its exports.
import {reactive,ref} from 'vue'
import {ctx,request,refreshAfterSave,view,run,inform,UiError} from './api'

export interface PushMessage {id:string;app:string;created:number;title:string;body:string;link:string;ttl:number;priority:string;audience:Audience;state:string;total:number;targeted:number;accepted:number;failed:number;removed:number;finished:number|null;error:string|null}
export interface PushDevice {id:number;installation:string;platform:string;app_version:string;locale:string;account:string|null;enabled:boolean;created:number;seen:number;token_tail:string}
export interface Audience {type:string;topic?:string;platform?:string;min?:string;max?:string;account?:string;installation?:string}
export interface PushLimits {title_bytes:number;body_bytes:number;data_keys:number;data_bytes:number;link_bytes:number;ttl_min:number;ttl_max:number;ttl_default:number;max_audience:number;chunk:number;sends_per_day:number;recipients_per_day:number;tokens_per_installation:number;topics_per_installation:number}
export interface DeviceSummary {app:string;total:number;enabled:number;opted_out:number;installations:number;platforms:Record<string,number>;topics:{topic:string;count:number}[];devices:PushDevice[];more:boolean}
export interface Preview {audience:number;installations:number;opted_out:number;allowed:boolean}

/** Defaults match docs/PUSH.md. The server sends its own numbers with every reply and they replace these. */
export const defaultLimits:PushLimits={title_bytes:160,body_bytes:1200,data_keys:20,data_bytes:1800,link_bytes:400,ttl_min:60,ttl_max:2419200,ttl_default:86400,max_audience:5000,chunk:200,sends_per_day:50,recipients_per_day:20000,tokens_per_installation:3,topics_per_installation:20}
export const pushState=reactive<{limits:PushLimits;messages:PushMessage[];more:boolean;next:number|null;summary:DeviceSummary|null;preview:Preview|null;current:PushMessage|null;loading:boolean;problem:string}>({
 limits:{...defaultLimits},messages:[],more:false,next:null,summary:null,preview:null,current:null,loading:false,problem:''})
export const pushContext=featureContext(pushState)
export const bytes=(s:unknown)=>typeof s==='string'?new TextEncoder().encode(s).length:0
export const newKey=()=>'ui-'+Array.from(crypto.getRandomValues(new Uint8Array(12)),b=>b.toString(16).padStart(2,'0')).join('')
const scoped=()=>({project:ctx.project||undefined,env:ctx.env||undefined})
const numbers=(o:unknown)=>o&&typeof o==='object'?o as Record<string,unknown>:{}
function limits(r:unknown){const l=numbers(numbers(r).limits);for(const k of Object.keys(defaultLimits) as (keyof PushLimits)[])if(Number.isFinite(l[k]))pushState.limits[k]=Number(l[k])}
const list=<T>(v:unknown):T[]=>Array.isArray(v)?v as T[]:[]

export const stateWord=(s:string)=>({sending:'Sending',done:'Sent',failed:'Failed',cancelled:'Cancelled'} as Record<string,string>)[s]||s

export function audienceText(a:Audience|undefined|null):string{
 if(!a||typeof a!=='object')return 'Unknown'
 switch(a.type){
  case 'all':return 'All devices'
  case 'topic':return 'Topic '+a.topic
  case 'platform':return 'Platform '+a.platform
  case 'version':return 'Version '+[a.min?'from '+a.min:'',a.max?'to '+a.max:'',a.platform?'('+a.platform+')':''].filter(Boolean).join(' ')
  case 'account':return 'Account '+a.account
  case 'installation':return 'One installation'
  default:return String(a.type||'Unknown')
 }
}

export async function loadDevices(app:string,extra:object={}){
 const current=pushContext.begin('devices',app)
 if(!app)return
 try{
  const r=await request<Record<string,unknown>>('push-devices',{...scoped(),app,...extra})
  if(!current())return
  limits(r)
  pushState.summary={app,total:Number(r.total)||0,enabled:Number(r.enabled)||0,opted_out:Number(r.opted_out)||0,installations:Number(r.installations)||0,
   platforms:{...numbers(r.platforms)} as Record<string,number>,topics:list(r.topics),devices:list(r.devices),more:!!r.more}
  pushState.problem=''
 }catch(e){if(current())pushState.problem=e instanceof Error?e.message:'Could not load devices.'}
}
export async function loadMessages(app='',before?:number){
 const current=pushContext.begin('messages',app)
 try{
  const r=await request<Record<string,unknown>>('push-list',{...scoped(),app:app||undefined,before,limit:10})
  if(!current())return
  limits(r)
  const rows=list<PushMessage>(r.messages)
  pushState.messages=before?[...pushState.messages,...rows]:rows
  pushState.more=!!r.more;pushState.next=typeof r.next_before==='number'?r.next_before:null
  pushState.current=pushState.messages.find(m=>m.state==='sending')||null
  pushState.problem=''
 }catch(e){if(current())pushState.problem=e instanceof Error?e.message:'Could not load messages.'}
}
let previewKey=''
export function invalidatePreview(){
 pushContext.begin('preview')
 previewKey=''
 pushState.preview=null
}
export function previewMatches(app:string,audience:Audience){
 return !!pushState.preview?.allowed&&previewKey===JSON.stringify([app,audience])
}
/** Live audience count. Safe to call on every keystroke: only the latest answer is kept. */
export async function dryRun(app:string,audience:Audience){
 invalidatePreview()
 if(!app)return
 const current=pushContext.begin('preview',app)
 const key=JSON.stringify([app,audience])
 try{
  const r=await request<Record<string,unknown>>('push-send',{...scoped(),app,audience,dry_run:true})
  if(!current())return
  limits(r)
  previewKey=key
  pushState.preview={audience:Number(r.audience)||0,installations:Number(r.installations)||0,opted_out:Number(r.opted_out)||0,allowed:!!r.allowed}
 }catch(e){if(current()){pushState.preview=null;pushState.problem=e instanceof Error?e.message:''}}
}

/** Starts a send. The first chunk goes out in this call; while `more` is true the owner presses Continue. */
export async function startSend(body:{app:string;audience:Audience;[key:string]:unknown}){
 if(!previewMatches(body.app,body.audience))throw new UiError('Preview this audience again before sending.')
 const current=pushContext.capture()
 const r=await request<Record<string,unknown>>('push-send',{...scoped(),version:view.value?.selected.version,...body},{'Idempotency-Key':newKey()})
 if(!current())return
 afterChunk(r)
 await refreshAfterSave()   // the project version moved
 return pushState.current
}
export async function continueSend(id:string){
 const current=pushContext.capture()
 const r=await request<Record<string,unknown>>('push-send',{...scoped(),version:view.value?.selected.version,message:id,continue:true},{'Idempotency-Key':newKey()})
 if(!current())return
 afterChunk(r)
}
export async function cancelSend(id:string){
 const current=pushContext.capture()
 const r=await request<Record<string,unknown>>('push-send',{...scoped(),version:view.value?.selected.version,message:id,cancel:true})
 if(!current())return
 afterChunk(r)
}
function afterChunk(r:Record<string,unknown>){
 const m=r.message as PushMessage|undefined
 if(!m||typeof m!=='object')return
 pushState.current=m.state==='sending'?m:null
 const i=pushState.messages.findIndex(x=>x.id===m.id)
 if(i>=0)pushState.messages[i]=m;else pushState.messages.unshift(m)
 if(m.state==='failed')inform('The send stopped: '+(m.error||'failed')+'.','danger')
}
export const working=ref(false)
export async function guarded(work:()=>Promise<unknown>){
 if(working.value)return
 working.value=true
 try{await run(work)}catch(e){if(e instanceof UiError)inform(e.message,'danger');else throw e}finally{working.value=false}
}

// ---- Firebase service-account file ------------------------------------------------------------------------------
export interface ServiceAccount {project_id:string;client_email:string}
/** Checks the shape of a downloaded service-account file in the browser. The server checks it again and rejects a bad key. Returns a sentence, or the identity when fine. */
export function checkServiceAccount(text:string):{problem:string;account?:ServiceAccount}{
 if(!text.trim())return {problem:''}
 let j:unknown
 try{j=JSON.parse(text)}catch{return {problem:'This is not valid JSON. Paste the whole file you downloaded from Firebase.'}}
 const o=numbers(j)
 if(o.type!=='service_account')return {problem:'This file is not a service account key (its type must be service_account).'}
 const project=String(o.project_id||''),email=String(o.client_email||''),key=String(o.private_key||'')
 if(!/^[a-z][a-z0-9-]{3,29}$/.test(project))return {problem:'The project_id is missing or not valid.'}
 if(!/^[a-z0-9][a-z0-9._-]{0,127}@[a-z0-9-]{4,30}\.iam\.gserviceaccount\.com$/.test(email))return {problem:'The client_email must be a service account address ending in .iam.gserviceaccount.com.'}
 if(!key.startsWith('-----BEGIN PRIVATE KEY-----')||!key.includes('-----END PRIVATE KEY-----'))return {problem:'The private_key is missing or not a PKCS#8 key.'}
 if(text.length>16384)return {problem:'The file is larger than expected (16 KB).'}
 return {problem:'',account:{project_id:project,client_email:email}}
}
