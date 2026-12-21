export const scopes='config.read flags.read notices.read events.write crash.write auth.start documents.read documents.write files.read files.write objects.read objects.write licenses.use licenses.manage mail.send ai.use push.register feedback.write backup.use'.split(' ')
export const serverScopes=scopes.filter(s=>!['auth.start','licenses.use','push.register','feedback.write','backup.use'].includes(s))
export function application(app){
  return {app,name:app,platform:'android',client:'com.waraqatak.lab',origin:'',edit:false,enabled:true,
    daily:1500,storage_mb:5,local_mb:5,ai_daily:3,ai_budget:1000,mail_daily:3,
    share_auth:false,share_data:false,scopes,default_storage:'local'}
}
// Browser-only seed. Credentials stay in the same UI transport as manual requests.
export async function seed(ctx,call){
  if(ctx.mode!=='Local'||ctx.env!=='test'||ctx.app!=='waraqatak-lab'||
    new URL(ctx.base).hostname!=='127.0.0.1') throw Error('Select Local and waraqatak-lab')
  const view=()=>call('owner/view',{section:'apps'})
  let state=await call('owner/view',{section:'apps'},{expect:[200,404]})
  if(state.status===404 && state.body.code==='unknown_project'){
    const details={name:'Lab test',description:'Local Lab only'}
    await call('owner/create',details)
    await view()
    await call('owner/settings',{...details,enabled:true,quota:5,registration:true,
      services:['auth','database','storage','licenses','config']})
    state=await view()
  }
  if(!state.body.apps) throw Error('Cannot inspect test environment')
  if(state.body.apps.some(a=>a.slug===ctx.app)) return
  const created=await call('owner/application',application(ctx.app))
  if(created.status===200 && state.body.selected.services.includes('licenses'))
    await call('owner/trial-settings',{app:ctx.app,enabled:true,days:1,features:['pro']})
}
