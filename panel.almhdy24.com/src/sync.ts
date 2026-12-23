import {featureContext} from './featureContext'
// Sync relay: state and calls for the Sync page. Owner actions sync-stats, sync-settings, sync-switches, sync-group-delete, sync-link (docs/SYNC_RELAY.md).
// The relay holds sealed data it cannot read: the page shows counts, sizes and truncated group ids only.
import {reactive} from 'vue'
import {ctx,request,friendly} from './api'

export interface SyncSwitches {sync_enabled:boolean;relay_enabled:boolean;min_protocol:number|null}
export interface SyncSettings {retention_days:number;group_quota_mb:number;app_quota_mb:number}
export interface SyncGroup {ref:number;id:string;devices:number;revoked:number;bytes:number;entries:number;head:number;floor:number;snapshot:boolean;created:number;last:number}
export interface SyncTotals {groups:number;devices:number;revoked:number;bytes:number;requests_today:number;errors_today:number;requests_7d:number;errors_7d:number;bytes_in_7d:number;bytes_out_7d:number}
export type SyncRanges=Record<keyof SyncSettings,[number,number,number]>
/** Sync link (contract 8.0): host = the app whose groups this app joins; guests = apps that join this app's groups. */
export interface SyncLink {host:string|null;guests:string[];ownDevices:number}

export const defaultSettings:SyncSettings={retention_days:30,group_quota_mb:256,app_quota_mb:512}
export const defaultRanges:SyncRanges={retention_days:[30,1,365],group_quota_mb:[256,16,1024],app_quota_mb:[512,16,4096]}
const emptyTotals:SyncTotals={groups:0,devices:0,revoked:0,bytes:0,requests_today:0,errors_today:0,requests_7d:0,errors_7d:0,bytes_in_7d:0,bytes_out_7d:0}

export const syncState=reactive<{app:string;loading:boolean;loaded:boolean;problem:string;scope:{app:boolean;keys:number};
 switches:{effective:SyncSwitches;published:Record<string,{value:unknown;rules:number}>};settings:SyncSettings;ranges:SyncRanges;
 totals:SyncTotals;groups:SyncGroup[];lastPurge:number|null;crypto:string;link:SyncLink}>({
 app:'',loading:false,loaded:false,problem:'',scope:{app:false,keys:0},
 switches:{effective:{sync_enabled:false,relay_enabled:false,min_protocol:1},published:{}},settings:{...defaultSettings},ranges:{...defaultRanges},
 totals:{...emptyTotals},groups:[],lastPurge:null,crypto:'',link:{host:null,guests:[],ownDevices:0}})
export const syncContext=featureContext(syncState)

const record=(v:unknown)=>v&&typeof v==='object'&&!Array.isArray(v)?v as Record<string,unknown>:{}
const num=(v:unknown,d=0)=>Number.isFinite(Number(v))?Number(v):d
const scoped=()=>({project:ctx.project||undefined,env:ctx.env||undefined})

/** What the server will refuse, said before the owner presses Save. */
export function settingsProblem(s:SyncSettings,r:SyncRanges):string{
 const names:Record<keyof SyncSettings,string>={retention_days:'Retention',group_quota_mb:'Quota per group',app_quota_mb:'Quota for the whole app'}
 for(const k of Object.keys(names) as (keyof SyncSettings)[]){
  const [,min,max]=r[k]
  if(!Number.isInteger(s[k])||s[k]<min||s[k]>max)return names[k]+' must be a whole number between '+min+' and '+max+'.'
 }
 if(s.app_quota_mb<s.group_quota_mb)return 'Quota for the whole app must be at least the quota per group.'
 return ''
}

export async function loadSync(app:string){
 const current=syncContext.begin('stats',app)
 if(!app)return
 syncState.loading=true;syncState.problem='';syncState.app=app
 try{
  const r=record(await request('sync-stats',{...scoped(),app}))
  if(!current())return
  const sc=record(r.scope),sw=record(r.switches),eff=record(sw.effective),st=record(r.settings),t=record(r.totals)
  syncState.scope={app:sc.app===true,keys:num(sc.keys)}
  syncState.switches={effective:{sync_enabled:eff.sync_enabled===true,relay_enabled:eff.relay_enabled===true,min_protocol:eff.min_protocol===null?null:num(eff.min_protocol,1)},
   published:record(sw.published) as Record<string,{value:unknown;rules:number}>}
  syncState.settings={retention_days:num(st.retention_days,30),group_quota_mb:num(st.group_quota_mb,256),app_quota_mb:num(st.app_quota_mb,512)}
  const rg=record(r.ranges)
  for(const k of Object.keys(defaultRanges) as (keyof SyncSettings)[])syncState.ranges[k]=Array.isArray(rg[k])&&rg[k].length===3?rg[k] as [number,number,number]:defaultRanges[k]
  syncState.totals={...emptyTotals,...Object.fromEntries(Object.keys(emptyTotals).map(k=>[k,num(t[k])]))} as SyncTotals
  syncState.groups=(Array.isArray(r.groups)?r.groups:[]).map(x=>{const g=record(x);return {ref:num(g.ref),id:String(g.id??''),devices:num(g.devices),revoked:num(g.revoked),
   bytes:num(g.bytes),entries:num(g.entries),head:num(g.head),floor:num(g.floor),snapshot:g.snapshot===true,created:num(g.created),last:num(g.last)}})
  syncState.lastPurge=r.last_purge?num(r.last_purge):null
  syncState.crypto=String(r.crypto??'')
  const l=record(r.link)
  syncState.link={host:typeof l.host==='string'?l.host:null,guests:Array.isArray(l.guests)?l.guests.map(String):[],ownDevices:num(l.own_devices)}
  syncState.loaded=true
 }catch(e){if(current())syncState.problem=friendly(e)}
 finally{if(current())syncState.loading=false}
}

export function snippet(project:string,env:string,app:string):string{
 return `// Relay base for the waraqatak_sync package (RelayHttpClient.appBase).
final appBase = Uri.parse(
  'https://api.almhdy24.com/api/v1/projects/${project}/envs/${env}/apps/${app}/',
);
// X-Project-Key: a public key of this app that holds sync.use.
// X-Installation-Key: the installation key used for the license check.`
}
