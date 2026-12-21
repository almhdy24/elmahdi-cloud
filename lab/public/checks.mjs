import {tag} from './flows.mjs'
export const base='https://api.almhdy24.com'
const slug=/^[a-z][a-z0-9-]{1,39}$/
export function project({project,app,env,publicKey='',server='',web='',services=null}){
  if(!slug.test(project)||!slug.test(app)||!['test','prod'].includes(env)) throw Error('Enter valid project and app IDs and select Test or Production.')
  if(publicKey&&!/^ecp_[a-f0-9]{64}$/.test(publicKey)) throw Error('Check the public app key.')
  if(server&&!/^ecs_[a-f0-9]{64}$/.test(server)) throw Error('Use a server app key starting with ecs_.')
  if(!server&&!publicKey) throw Error('Choose a config file or paste an app key.')
  if(web&&!/^https:\/\/[a-z0-9.-]+(:[0-9]+)?$/.test(web)) throw Error('Check the registered web origin.')
  return {base,project,app,env,mode:env==='test'?'Test':'Production',publicKey,server,web,services}
}
export function parseConfig(raw){
  let cfg
  try{cfg=JSON.parse(raw)}catch{throw Error('Choose a valid Elmahdi Cloud JSON file.')}
  if(cfg?.kind!=='elmahdi-cloud-app-config'||cfg.version!==1||
    ![cfg.project,cfg.app,cfg.public_key,cfg.platform,cfg.client_id,cfg.generated_at].every(v=>typeof v==='string'&&v)||
    ![cfg.services,cfg.scopes].every(list=>Array.isArray(list)&&list.every(s=>typeof s==='string')))
    throw Error('Choose the app config JSON downloaded from your console.')
  if(![base+'/api/v1/',base+'/api/v1'].includes(cfg.api_base)) throw Error('This file points to a different API. Choose a remote app config.')
  return project({services:cfg.services,project:cfg.project,app:cfg.app,env:cfg.environment,publicKey:cfg.public_key,web:cfg.platform==='web'?cfg.client_id:''})
}
export async function roundTrip(call,kind,{backend='',collection='notes',data}={},progress=()=>{}){
  const file=kind==='file',name=tag()
  if(!file&&(!slug.test(collection)||!data||typeof data!=='object'||Array.isArray(data))) throw Error('Choose an existing collection and enter a sample JSON object.')
  const path=file?'app-storage':'database/'+collection
  const storage=backend?{backend}:{}
  const payload=btoa(name+' remote storage check')
  const created=file?await call(path,storage,{file:{name:name+'.txt',data:payload}}):
    await call(path,{op:'create',data})
  if(!/^[a-f0-9]{32}$/.test(created.id)) throw Error('No test ID returned. Check the API response.')
  const id=created.id
  const driver=file?created.backend:collection
  const remove=file?{backend:driver,op:'delete',id}:{op:'delete',id,revision:created.revision}
  let problem
  try{
    progress('Written. Reading back…')
    const response=await call(path,file?{backend:driver,op:'download',id}:{op:'get',id})
    if(file){
      if(response.binary!==payload) throw Error('Downloaded bytes differ from the upload.')
    }else{
      const doc=response.documents?.find(d=>d.id===id)
      if(!doc||JSON.stringify(doc.data)!==JSON.stringify(data)) throw Error('Document contents differ from the sample.')
    }
  }catch(e){problem=e}
  try{await call(path,remove)}
  catch(e){throw Error((problem?problem.message+' ':'')+'Cleanup failed for '+driver+' ID '+id+'. '+e.message)}
  if(problem)throw Error(problem.message+' Test item removed.')
  return driver+' · Wrote, read back and verified the content, then deleted the test '+(file?'file':'document')+'.'
}
export async function sendCheck(call,to){
  if(!/^[^\s,;<>@]+@[^\s,;<>@]+$/.test(to)) throw Error('Type your email address first.')
  const code=String(100000+crypto.getRandomValues(new Uint32Array(1))[0]%900000)
  const result=await call('mail',{request_id:tag(),to,subject:'Elmahdi Cloud delivery check',text:'Your Lab delivery code is '+code+'. Enter it in the Lab to confirm receipt.'})
  if(!result.id)throw Error('No message ID returned. Check delivery before retrying.')
  return value=>value===code
}

export function diagnostics(config){
  const messages=[]
  if(Array.isArray(config.services)){
    const missing=Object.entries({auth:'Authentication',storage:'Storage',database:'Database',licenses:'Licenses'})
      .filter(([id])=>!config.services.includes(id)).map(([,label])=>label)
    if(missing.length) messages.push('Missing from the exported environment settings — '+missing.join(', ')+'. Check Project settings → Services if these are still disabled.')
  }
  if(!config.server) messages.push('Email needs a server app key with mail.send. Files and documents need a server key or a signed-in app account.')
  return messages.join('\n')
}
