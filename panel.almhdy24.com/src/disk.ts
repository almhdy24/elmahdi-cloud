import {ctx,request} from './api'
export const categories={database:'قواعد البيانات',files:'الملفات المحلية',mail:'البريد',analytics:'التحليلات',backups:'النسخ الاحتياطية',logs:'السجلات',system:'النظام'}
export type Category=keyof typeof categories
export interface Budget{budget_mb:number|null;external_mb:number;warn_pct:number;crit_pct:number;version:number}
export interface Snapshot{
 measured_at:number;duration_ms:number;partial:boolean;timeout:boolean;errors:Category[]
 settings:Budget;total_bytes:number;local_bytes:number
 partition:{free_bytes:number|null;total_bytes:number|null}
 categories:{key:Category;bytes:number;estimate:boolean}[]
 projects:{project:string;env:string;bytes:number;unattributed_bytes:number;by_category:Record<Category,number>
   apps:{slug:string;bytes:number;local_mb:number;storage_mb:number;by_category:Record<Category,number>;estimate:Category[]}[]}[]
 remote:{project:string;env:string;app:string;bytes:number;files:number}[]
 history:{day:string;bytes:number}[]
}
export const mib=1048576
export const percent=(value:number,maximum:number)=>maximum?value*100/maximum:0
export const readDisk=(refresh=false)=>request<Snapshot>('disk',{project:ctx.project,env:ctx.env,refresh})
export const cachedDisk=()=>request<Partial<Snapshot>>('disk',{project:ctx.project,env:ctx.env,cached_only:true})
