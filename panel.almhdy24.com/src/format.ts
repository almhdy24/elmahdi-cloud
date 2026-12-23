// Pure formatting helpers. No Vue, no DOM: usable from the SSR smoke test.
/** Kept as a helper so call sites stay stable; the console is LTR so no isolate is needed. */
export const isolate=(value:string)=>value
/** English digit grouping: 50,000. */
const nf=new Intl.NumberFormat('en-US',{maximumFractionDigits:2})
export const num=(n:number|string)=>{const v=Number(n);return Number.isFinite(v)?nf.format(v):String(n)}
export const hasLimit=(limit:unknown)=>{const n=Number(limit);return limit!==null&&limit!==undefined&&limit!==''&&Number.isFinite(n)&&n>0}
const safe=(n:number)=>Number.isFinite(n)&&n>0?n:0
export function bytesText(bytes:number){
 const b=safe(bytes)
 const index=b>=2**30?3:b>=2**20?2:b>=1024?1:0
 return Number((b/1024**index).toFixed(2))+' '+['B','KiB','MiB','GiB'][index]
}
export const formatBytes=(bytes:number)=>isolate(bytesText(bytes))
/** Server quotas (`local_mb`, `storage_mb`, `ai_daily`, `ai_budget`, `mail_daily`) treat 0 as "nothing allowed", not "no limit". Pass `'blocked'` for those. */
export const BLOCKED='Off (limit is 0)'
/** C5: a 0 limit with nothing used reads just "Off" (not "$0.000000 · Not allowed"). */
const isZero=(v:number|string)=>Number(String(v).replace(/[^0-9.\-]/g,''))===0
/** "used of limit unit". A limit of 0 or none reads "No limit" and has no ratio. */
export function formatQty(used:number|string,limit?:number|string|null,unit='',zero:'open'|'blocked'='open'){
 const u=unit?' '+unit:''
 if(zero==='blocked'&&Number(limit)===0&&limit!==''&&limit!==null)return isZero(used)?'Off':num(used)+u+' · '+BLOCKED
 if(!hasLimit(limit))return num(used)+u+' · No limit'
 return num(used)+' of '+num(limit as number|string)+u
}
/** Same as formatQty for byte counts. */
export function qtyBytes(used:number,limit?:number|null,zero:'open'|'blocked'='open'){
 if(zero==='blocked'&&limit===0)return isZero(used)?'Off':isolate(bytesText(used))+' · '+BLOCKED
 if(!hasLimit(limit))return isolate(bytesText(used))+' · No limit'
 return bytesText(used)+' of '+bytesText(Number(limit))
}
/** "X of Y" phrase. */
export const formatOf=formatQty
/** Percentage of limit, or null when there is no limit (no bar, no percent). */
export const pctOf=(used:number,limit?:number|null):number|null=>hasLimit(limit)?Math.max(0,Number(used)||0)*100/Number(limit):null

/** "5 min ago". `nowSec` is injectable so tests stay deterministic. */
export function relTime(sec:number,nowSec=Math.floor(Date.now()/1000)){
 if(!sec||!Number.isFinite(Number(sec)))return '—'
 const d=Math.max(0,nowSec-sec)
 if(d<45)return 'just now'
 const unit=(n:number,one:string,many:string)=>n+' '+(n===1?one:many)+' ago'
 if(d<3600)return Math.round(d/60)+' min ago'
 if(d<86400)return unit(Math.round(d/3600),'hour','hours')
 if(d<86400*30)return unit(Math.round(d/86400),'day','days')
 return unit(Math.round(d/2592000),'month','months')
}
