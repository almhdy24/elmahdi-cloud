import {featureContext} from './featureContext'
// Feedback inbox: state and calls for the Feedback page. Uses request() from api.ts and adds nothing to its exports.
// Owner actions: feedback-list, feedback-get, feedback-update, feedback-reply, feedback-delete, feedback-export (docs/FEEDBACK.md).
import {reactive,watch} from 'vue'
import {api,ctx,request,inform,friendly} from './api'

export interface Reply {n:number;created:number;body:string;mailed:boolean}
export interface TicketFile {id:string;name:string;mime:string;bytes:number;image:boolean;path:string;query:string;expires:number}
export interface Ticket {id:string;app:string;kind:string;status:string;created:number;updated:number;preview?:string;message?:string;contact:string;app_version:string;platform:string;locale?:string;
 unread:boolean;replies:number;attachments:number;labels:string[];account:boolean;extra?:Record<string,string>;note?:string;installation?:string;reply_list?:Reply[];files?:TicketFile[]}
export interface Limits {message_bytes:number;files:number;file_bytes:number;reply_bytes:number;note_bytes:number;labels:number}
export interface Counts {new:number;open:number;resolved:number;spam:number;unread:number}

/** Defaults match docs/FEEDBACK.md. The server sends its own numbers with every list and they replace these. */
export const defaultLimits:Limits={message_bytes:4000,files:3,file_bytes:1048576,reply_bytes:2000,note_bytes:2000,labels:10}
export const kinds:Record<string,string>={bug:'Bug',idea:'Idea',question:'Question',other:'Other'}
export const statuses:Record<string,string>={new:'New',open:'Open',resolved:'Resolved',spam:'Spam'}
export type Tone='ok'|'warn'|'danger'|'info'|'neutral'
export const statusTone=(s:string):Tone=>({new:'info',open:'warn',resolved:'ok',spam:'neutral'} as Record<string,Tone>)[s]||'neutral'
export const kindWord=(k:string)=>Object.hasOwn(kinds,k)?kinds[k]:String(k||'')
export const statusWord=(s:string)=>Object.hasOwn(statuses,s)?statuses[s]:String(s||'')
export const bytes=(s:unknown)=>typeof s==='string'?new TextEncoder().encode(s).length:0
export const feedbackState=reactive<{tickets:Ticket[];more:boolean;counts:Counts;limits:Limits;loading:boolean;loaded:boolean;problem:string;
 filters:{status:string;kind:string;app:string;search:string;unread:boolean};detail:Ticket|null;detailProblem:string;working:boolean}>({
 tickets:[],more:false,counts:{new:0,open:0,resolved:0,spam:0,unread:0},limits:{...defaultLimits},loading:false,loaded:false,problem:'',
 filters:{status:'',kind:'',app:'',search:'',unread:false},detail:null,detailProblem:'',working:false})
export const feedbackContext=featureContext(feedbackState)

watch(()=>feedbackState.filters.app,app=>{
 feedbackContext.reset(app,{filters:feedbackState.filters})
},{flush:'sync'})
const scoped=()=>({project:ctx.project||undefined,env:ctx.env||undefined})
const num=(v:unknown)=>Number.isFinite(Number(v))?Number(v):0
const list=<T>(v:unknown):T[]=>Array.isArray(v)?v as T[]:[]
const record=(v:unknown)=>v&&typeof v==='object'&&!Array.isArray(v)?v as Record<string,unknown>:{}

/** Every field the page reads gets a safe default, so an older or newer API never breaks the render. */
export function normalizeTicket(raw:unknown):Ticket{
 const t=record(raw)
 return {id:String(t.id??''),app:String(t.app??''),kind:String(t.kind??'other'),status:String(t.status??'new'),created:num(t.created),updated:num(t.updated),
  preview:typeof t.preview==='string'?t.preview:undefined,message:typeof t.message==='string'?t.message:undefined,contact:typeof t.contact==='string'?t.contact:'',
  app_version:typeof t.app_version==='string'?t.app_version:'',platform:typeof t.platform==='string'?t.platform:'',locale:typeof t.locale==='string'?t.locale:'',
  unread:!!t.unread,replies:num(t.replies),attachments:num(t.attachments),labels:list<string>(t.labels).filter(x=>typeof x==='string'),account:!!t.account,
  extra:Object.fromEntries(Object.entries(record(t.extra)).map(([k,v])=>[k,String(v)])),note:typeof t.note==='string'?t.note:'',installation:typeof t.installation==='string'?t.installation:'',
  reply_list:list<Record<string,unknown>>(t.reply_list).map(r=>({n:num(r.n),created:num(r.created),body:String(r.body??''),mailed:!!r.mailed})),
  files:list<Record<string,unknown>>(t.files).map(f=>({id:String(f.id??''),name:String(f.name??''),mime:String(f.mime??''),bytes:num(f.bytes),image:!!f.image,path:String(f.path??''),query:String(f.query??''),expires:num(f.expires)}))}
}
function limits(raw:unknown){const l=record(raw);for(const k of Object.keys(defaultLimits) as (keyof Limits)[])if(Number.isFinite(l[k]))feedbackState.limits[k]=Number(l[k])}
function counts(raw:unknown){const c=record(raw);for(const k of ['new','open','resolved','spam','unread'] as (keyof Counts)[])feedbackState.counts[k]=num(c[k])}

/** The signed link of one attachment. It works for 5 minutes, so it is built when the ticket is opened and never stored. */
export function fileUrl(f:TicketFile):string{
 return /^feedback-files\/[a-f0-9]{32}\/[a-z][a-z0-9-]{1,39}$/.test(f.path)&&/^\?expires=\d+&sig=[a-f0-9]{64}$/.test(f.query)
  ?api+'projects/'+encodeURIComponent(ctx.project)+'/envs/'+encodeURIComponent(ctx.env)+'/'+f.path+f.query:''
}
export const sizeText=(n:number)=>n>=1048576?(n/1048576).toFixed(1)+' MiB':n>=1024?Math.round(n/1024)+' KiB':num(n)+' B'

function filterBody(){
 const f=feedbackState.filters
 return {...(f.status?{status:f.status}:{}),...(f.kind?{kind:f.kind}:{}),...(f.app?{app:f.app}:{}),...(f.search.trim()?{search:f.search.trim()}:{}),...(f.unread?{unread:true}:{})}
}

export async function loadTickets(append=false){
 const current=feedbackContext.begin('list')
 feedbackState.loading=true;feedbackState.problem=''
 try{
  const offset=append?feedbackState.tickets.length:0
  const r=record(await request('feedback-list',{...scoped(),...filterBody(),limit:25,offset}))
  if(!current())return
  const rows=list(r.tickets).map(normalizeTicket)
  feedbackState.tickets=append?[...feedbackState.tickets,...rows]:rows
  feedbackState.more=!!r.more;limits(r.limits);counts(r.counts);feedbackState.loaded=true
 }catch(e){if(current())feedbackState.problem=friendly(e)}
 finally{if(current())feedbackState.loading=false}
}

export async function openTicket(id:string){
 const current=feedbackContext.begin('detail')
 feedbackState.detailProblem='';feedbackState.working=true
 try{
  const r=record(await request('feedback-get',{...scoped(),id}))
  if(!current())return
  const t=normalizeTicket(r.ticket)
  feedbackState.detail=t
  const row=feedbackState.tickets.find(x=>x.id===id)
  if(row&&row.unread){row.unread=false;feedbackState.counts.unread=Math.max(0,feedbackState.counts.unread-1)}
 }catch(e){if(current())feedbackState.detailProblem=friendly(e)}
 finally{if(current())feedbackState.working=false}
}
export function closeTicket(){feedbackContext.begin('detail');feedbackState.working=false;feedbackState.detail=null;feedbackState.detailProblem=''}

function adopt(raw:unknown){
 const t=normalizeTicket(record(raw).ticket)
 feedbackState.detail=t
 const i=feedbackState.tickets.findIndex(x=>x.id===t.id)
 if(i>=0)feedbackState.tickets[i]={...t,preview:(t.message||'').slice(0,160)}
 return t
}
export async function updateTicket(id:string,patch:{status?:string;labels?:string[];note?:string;unread?:boolean}):Promise<boolean>{
 const current=feedbackContext.begin('detail')
 feedbackState.detailProblem='';feedbackState.working=true
 try{const r=await request('feedback-update',{...scoped(),id,...patch});if(!current())return false;adopt(r);void loadTickets();inform('Feedback updated.');return true}
 catch(e){if(current())feedbackState.detailProblem=friendly(e);return false}
 finally{if(current())feedbackState.working=false}
}
export async function sendReply(id:string,body:string,notify:boolean):Promise<boolean>{
 const current=feedbackContext.begin('detail')
 feedbackState.detailProblem='';feedbackState.working=true
 try{
  const r=record(await request('feedback-reply',{...scoped(),id,body,notify},{'Idempotency-Key':'ui-'+Array.from(crypto.getRandomValues(new Uint8Array(12)),b=>b.toString(16).padStart(2,'0')).join('')}))
  if(!current())return false
  adopt(r);void loadTickets()
  const mail=String(r.mail||'')
  inform(mail==='sent'?'Reply saved and emailed.':mail==='skipped'||!mail?'Reply saved. The person sees it in the app.':'Reply saved. The email was not sent ('+mail.replace(/_/g,' ')+').')
  return true
 }catch(e){if(current())feedbackState.detailProblem=friendly(e);return false}
 finally{if(current())feedbackState.working=false}
}
export async function deleteTicket(id:string,password:string){
 const current=feedbackContext.capture()
 await request('feedback-delete',{...scoped(),id,password})
 if(!current())return
 closeTicket();inform('Feedback deleted permanently.');await loadTickets()
}
/** One page of the current filter as pretty JSON, for the Export button. */
export async function exportJson(offset=0):Promise<string>{
 const current=feedbackContext.capture()
 const r=await request('feedback-export',{...scoped(),...filterBody(),limit:50,offset})
 if(!current())return ''
 return JSON.stringify(record(r).export??{},null,2)
}

export function snippet(project:string,env:string,app:string):string{
 return `import 'package:elmahdi_cloud/elmahdi_cloud_feedback.dart';

final feedback = CloudFeedback(
  project: '${project}',
  environment: '${env}',
  app: '${app}',
  publicKey: 'ecp_...',
  installationKey: installationKey, // 64 hex characters, stored by your app
);

final ticket = await feedback.send(
  kind: FeedbackKind.bug,
  message: 'The app closes when I open settings.',
  contact: 'me@example.com', // optional
  appVersion: '1.0.0',
  platform: 'android',
  attachments: [FeedbackFile.fromBytes('screenshot.png', bytes)],
);
final mine = await feedback.mine();`
}
