import {watch} from 'vue'
import {ctx} from './api'

// Capture only the initial, JSON-compatible defaults. Each request lane keeps its latest reply.
export function featureContext(state:object){
 const defaults=JSON.stringify(state)
 const pending=new Map<string,symbol>()
 let selected='',generation=0
 function reset(app='',keep:object={}){
  generation++;selected=app;pending.clear()
  Object.assign(state,{...JSON.parse(defaults),...keep})
 }
 watch(()=>[ctx.project,ctx.env,ctx.target],()=>reset(),{flush:'sync'})
 function begin(lane:string,app=selected){
  if(app!==selected)reset(app)
  const token=Symbol()
  pending.set(lane,token)
  return ()=>pending.get(lane)===token
 }
 function capture(){
  const id=generation
  return ()=>id===generation
 }
 return {reset,begin,capture}
}
