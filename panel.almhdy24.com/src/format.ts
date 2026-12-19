// Pure formatting helpers. No Vue, no DOM: usable from the SSR smoke test.
/** Left-to-right isolate: keeps numbers and units from reordering inside Arabic text. */
export const isolate=(value:string)=>'⁦'+value+'⁩'
export const hasLimit=(limit:unknown)=>{const n=Number(limit);return limit!==null&&limit!==undefined&&limit!==''&&Number.isFinite(n)&&n>0}
const safe=(n:number)=>Number.isFinite(n)&&n>0?n:0
export function bytesText(bytes:number){
 const b=safe(bytes)
 const index=b>=2**30?3:b>=2**20?2:b>=1024?1:0
 return Number((b/1024**index).toFixed(2))+' '+['B','KiB','MiB','GiB'][index]
}
export const formatBytes=(bytes:number)=>isolate(bytesText(bytes))
/** Server quotas (`local_mb`, `storage_mb`, `ai_daily`, `ai_budget`, `mail_daily`) treat 0 as "nothing allowed", not "no limit". Pass `'blocked'` for those. */
export const BLOCKED='غير مسموح (الحد صفر)'
/** "used / limit unit" as one left-to-right unit. A limit of 0 or none reads "بدون حد" and has no ratio. */
export function formatQty(used:number|string,limit?:number|string|null,unit='',zero:'open'|'blocked'='open'){
 const u=unit?' '+unit:''
 if(zero==='blocked'&&Number(limit)===0&&limit!==''&&limit!==null)return isolate(used+u)+' · '+BLOCKED
 if(!hasLimit(limit))return isolate(used+u)+' · بدون حد'
 return isolate(used+' / '+limit+u)
}
/** Same as formatQty for byte counts. */
export function qtyBytes(used:number,limit?:number|null,zero:'open'|'blocked'='open'){
 if(zero==='blocked'&&limit===0)return isolate(bytesText(used))+' · '+BLOCKED
 if(!hasLimit(limit))return isolate(bytesText(used))+' · بدون حد'
 return isolate(bytesText(used)+' / '+bytesText(Number(limit)))
}
/** "X من Y" phrase, still one isolated unit for the numbers. */
export const formatOf=formatQty
/** Percentage of limit, or null when there is no limit (no bar, no percent). */
export const pctOf=(used:number,limit?:number|null):number|null=>hasLimit(limit)?Math.max(0,Number(used)||0)*100/Number(limit):null

/** "قبل 5 دقائق". `nowSec` is injectable so tests stay deterministic. */
export function relTime(sec:number,nowSec=Math.floor(Date.now()/1000)){
 if(!sec||!Number.isFinite(Number(sec)))return '—'
 const d=Math.max(0,nowSec-sec)
 if(d<45)return 'الآن'
 const unit=(n:number,one:string,two:string,few:string,many:string)=>n===1?one:n===2?two:n<=10?n+' '+few:n+' '+many
 if(d<3600)return 'قبل '+unit(Math.round(d/60),'دقيقة','دقيقتين','دقائق','دقيقة')
 if(d<86400)return 'قبل '+unit(Math.round(d/3600),'ساعة','ساعتين','ساعات','ساعة')
 if(d<86400*30)return 'قبل '+unit(Math.round(d/86400),'يوم','يومين','أيام','يوماً')
 return 'قبل '+unit(Math.round(d/2592000),'شهر','شهرين','أشهر','شهراً')
}
