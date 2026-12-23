// Storage budget: types and the sentences the console shows about it. Pure functions (no imports from api.ts), unit-tested by the UI harness.
export interface BudgetSettings {enabled:boolean;quota_mb:number|null;reserve_mb:number|null;share_pct:number;margin_mb:number;version:number}
export interface BudgetFigures {enabled:boolean;quota_mb:number|null;reserve_mb:number|null;reserve_auto_mb:number|null;reserve_manual_mb:number|null;pool_mb:number|null;
 granted_mb:number;share_pct:number;margin_mb:number;app_max_mb:number;env_quota_max_mb:number;reason:'legacy'|'no_quota'|'no_measurement'|'budget';backups_worst_mb:number|null}
export interface StorageBudget {settings:BudgetSettings;figures:BudgetFigures;apps:Record<string,number>;new_app_max_mb:number;legacy_max_mb:number;free_mb:number|null;
 disk_total_mb:number|null;measured_at:number|null;external_mb:number;disk_quota_mb:number|null;warnings:string[];slots:number}
export const LEGACY_MAX=20
const mb=(n:number)=>n.toLocaleString('en-US')+' MiB'

/** One short line saying why the maximum is what it is. `own` is the limit the app already has (it does not count against itself). */
export function whyMax(b:StorageBudget|null|undefined,max:number,own=0):string{
 if(!b||b.figures.reason==='legacy')return 'Up to '+mb(LEGACY_MAX)+' per app. Turn on the storage budget in Hosting and disk to allow more.'
 const f=b.figures
 if(f.reason==='no_quota')return 'The budget is on but no hosting quota is set, so the limit stays at '+mb(LEGACY_MAX)+'. Enter your quota in Hosting and disk.'
 if(f.reason==='no_measurement')return 'The budget is on but disk use was never measured and no reserve is set, so the limit stays at '+mb(LEGACY_MAX)+'. Press Measure now in Hosting and disk.'
 const others=Math.max(0,f.granted_mb-own)
 return 'Up to '+mb(max)+': quota '+mb(f.quota_mb??0)+' minus '+mb(f.reserve_mb??0)+' reserved, times '+f.share_pct+'% = '+mb(f.pool_mb??0)+' for app files, minus '+mb(others)+' already granted to other apps.'
}
/** Why the environment quota maximum is what it is. */
export function whyEnvMax(b:StorageBudget|null|undefined):string{
 if(!b||b.figures.reason!=='budget')return 'Up to '+mb(LEGACY_MAX)+' until the storage budget is on.'
 return 'Up to '+mb(b.figures.env_quota_max_mb)+' (the whole file budget). Each app is also held to its own Local limit.'
}
export const warningText:Record<string,string>={
 no_quota:'The budget is on but has no hosting quota.',
 no_measurement:'Disk use was never measured, so the reserve is unknown.',
 stale_measurement:'The last disk measurement is more than 7 days old. Press Measure now.',
 over_budget:'The limits already granted add up to more than the budget. Nothing is changed, but lower a limit before raising another.',
 near_budget:'Almost the whole file budget is already granted to apps.',
 backups_headroom:'If every Local limit is used and backups reach their full size, the disk could pass your quota. Keep large or growing files on Cloudflare R2.',
 free_low:'Free space on the server disk is under your safety margin, so uploads are refused.'}
export const localHint='Local files share the hosting disk with the database and backups, so keep them small: large or growing files belong on Cloudflare R2. There is no automatic fallback if an upload fails. Local files also count against the environment quota (Environment settings) and this limit.'
/** Largest value a field may take without changing a limit the app already has. */
export const fieldMax=(computed:number,current:number)=>Math.max(Number.isFinite(computed)?computed:LEGACY_MAX,Number.isFinite(current)?current:0)
