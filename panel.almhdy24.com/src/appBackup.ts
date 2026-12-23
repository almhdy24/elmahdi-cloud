import {featureContext} from './featureContext'
// App data backups: state and calls for the "App data backups" page. Owner actions backup-settings, backup-stats, backup-purge-user (docs/APP-BACKUP.md).
import {reactive} from 'vue'
import {ctx,request,inform,friendly} from './api'

export interface BackupSettings {enabled:boolean;max_bytes:number;versions:number;user_quota:number;app_quota:number}
export interface BackupTop {user:string;backups:number;names:number;bytes:number;newest:number}
export interface BackupStats {backups:number;users:number;bytes:number;newest:number|null}
export const hardCap=5*1048576
export const defaultSettings:BackupSettings={enabled:true,max_bytes:1048576,versions:3,user_quota:5242880,app_quota:20971520}
export const backupState=reactive<{app:string;settings:BackupSettings;stats:BackupStats;top:BackupTop[];loading:boolean;loaded:boolean;problem:string}>({
 app:'',settings:{...defaultSettings},stats:{backups:0,users:0,bytes:0,newest:null},top:[],loading:false,loaded:false,problem:''})
export const backupContext=featureContext(backupState)

const record=(v:unknown)=>v&&typeof v==='object'&&!Array.isArray(v)?v as Record<string,unknown>:{}
const num=(v:unknown,d=0)=>Number.isFinite(Number(v))?Number(v):d
const scoped=()=>({project:ctx.project||undefined,env:ctx.env||undefined})

export function normalizeSettings(raw:unknown):BackupSettings{
 const s=record(raw)
 return {enabled:s.enabled===undefined?true:!!s.enabled,max_bytes:num(s.max_bytes,defaultSettings.max_bytes),versions:num(s.versions,defaultSettings.versions),
  user_quota:num(s.user_quota,defaultSettings.user_quota),app_quota:num(s.app_quota,defaultSettings.app_quota)}
}

/** What the server will refuse, said before the owner presses Save. Values are in bytes. */
export function settingsProblem(s:BackupSettings):string{
 if(!Number.isInteger(s.max_bytes)||s.max_bytes<1024||s.max_bytes>hardCap)return 'Size per backup must be between 1 KiB and 5 MiB.'
 if(!Number.isInteger(s.versions)||s.versions<1||s.versions>10)return 'Versions kept must be between 1 and 10.'
 if(!Number.isInteger(s.user_quota)||s.user_quota<1024||s.user_quota>1073741824)return 'Quota per user must be between 1 KiB and 1 GiB.'
 if(!Number.isInteger(s.app_quota)||s.app_quota<1024||s.app_quota>1073741824)return 'Quota per app must be between 1 KiB and 1 GiB.'
 if(s.user_quota<s.max_bytes)return 'Quota per user must be at least the size of one backup.'
 if(s.app_quota<s.user_quota)return 'Quota per app must be at least the quota per user.'
 return ''
}

export async function loadBackupStats(app:string){
 const current=backupContext.begin('stats',app)
 if(!app)return
 backupState.loading=true;backupState.problem='';backupState.app=app
 try{
  const r=record(await request('backup-stats',{...scoped(),app}))
  if(!current())return
  backupState.settings=normalizeSettings(r.settings)
  const st=record(r.stats)
  backupState.stats={backups:num(st.backups),users:num(st.users),bytes:num(st.bytes),newest:st.newest?num(st.newest):null}
  backupState.top=(Array.isArray(r.top)?r.top:[]).map(x=>{const t=record(x);return {user:String(t.user??''),backups:num(t.backups),names:num(t.names),bytes:num(t.bytes),newest:num(t.newest)}})
  backupState.loaded=true
 }catch(e){if(current())backupState.problem=friendly(e)}
 finally{if(current())backupState.loading=false}
}
export async function purgeBackups(app:string,user:string,password:string){
 const current=backupContext.capture()
 const r=record(await request('backup-purge-user',{...scoped(),app,user,password}))
 if(!current())return
 inform('Removed '+num(r.removed)+' backup'+(num(r.removed)===1?'':'s')+'.')
 await loadBackupStats(app)
}

export function snippet(project:string,env:string,app:string):string{
 return `import 'package:elmahdi_cloud/elmahdi_cloud_backup.dart';

final backup = CloudBackup(
  auth,                       // the signed-in CloudAuth
  project: '${project}',
  environment: '${env}',
  app: '${app}',
);

// Encrypt on the device first: the server stores the bytes as they are.
final saved = await backup.put(encryptedBytes, name: 'settings', label: appVersion, expectedVersion: lastVersion);
final latest = await backup.get(name: 'settings');   // verifies the checksum
final all = await backup.list();
await backup.delete(name: 'settings');`
}
