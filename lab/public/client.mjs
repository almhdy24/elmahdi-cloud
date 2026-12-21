import {appRoot,tag} from './flows.mjs'
export function resolve(c,catalog,route){
  const root=appRoot(c)
  const path=route.startsWith('/')?route:route.startsWith('owner/')?'/api/v1/'+route:root+route
  const bases={A:root,E:root.split('/apps/')[0]+'/',O:'/api/v1/owner/',Root:''}
  const clean=path.split('?')[0].replace(/\/licenses\/(trial|admin)-([a-z-]+)$/,'/licenses/$1/$2')
  const row=catalog.find(r=>new RegExp('^'+bases[r.base]+r.path.replace('{app}',c.app).replace(/\{(id|collection)\}/,'[^/]+')+'$').test(clean))
  if(!row) throw Error('Choose a catalog route for the selected target')
  return {row,path}
}
export function client(c,catalog,credentials,post,authorize,report){
  let version
  return async function call(route,input={},options={}){
    const {row,path}=resolve(c,catalog,route)
    const owner=row.base==='O', action=row.path
    const method=options.method||row.methods.split('/').at(-1)
    const headers={...options.headers}
    const body={...input}
    const transport={}
    let key=''
    if(owner){
      if(['revoke','rotate'].includes(action)){
        const keys=await call('owner/view',{section:'keys'})
        if(!keys.body.keys?.some(k=>k.id===body.key_id&&k.app===c.app&&!k.revoked))
          throw Error('Select an active key of this app')
      }
      if(row.input.startsWith('V')&&body.version===undefined&&action!=='trash-purge'){
        if(version===undefined) await call('owner/view',{section:'apps'})
        if(version===undefined) throw Error('Read project version first')
        body.version=version
      }
      Object.assign(body,{project:c.project,env:c.env})
      if(row.auth==='owner+'||action==='login'||action==='file'&&body.op==='delete')
        body.password=credentials.password
      if(credentials.owner) transport['X-Lab-Owner']=credentials.owner
    }else if(row.base==='A' && row.auth!=='signed'){
      key=options.key??credentials[options.kind||(row.auth==='S'?'server':'public')]
      if(key) transport['X-Project-Key']=key
      if(key?.startsWith('ecp_')&&credentials.web) headers.Origin=credentials.web
      const bearer=options.bearer??credentials.access
      if(bearer) transport.Authorization='Bearer '+bearer
      if(/^(push|feedback|licenses|ai)/.test(action)){
        headers['X-Installation-Key']??=credentials.install
        headers['X-Hardware-Fingerprint']??=credentials.fp
      }
    }
    if(method==='POST'&&!Object.keys(headers).some(k=>k.toLowerCase()==='idempotency-key'))
      headers['Idempotency-Key']=tag()
    const q={...c,path,method,headers,body,file:options.file,installation:options.installation,raw:options.raw}
    await authorize(q,row)
    const res=await post(q,transport)
    if(owner && res.status===200){
      if(action==='view') version=res.body.selected.version
      else if(row.input.startsWith('V')) version=undefined
    }
    if(res.status===409) version=undefined
    const ok=(options.expect||[200,201,204,304]).includes(res.status)&&(!options.code||res.body.code===options.code)
    report(row,q,key,res,ok,options)
    return res
  }
}
