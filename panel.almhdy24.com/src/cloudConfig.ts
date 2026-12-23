// App config files (see docs/CLOUD-CONFIG.md). Built in the browser from data already on screen: the console stores only the key
// hash, so a file can be made only while the public key is shown. Pure functions, no imports: the UI harness unit-tests them.

export const CONFIG_VERSION=1
export const CONFIG_KIND='elmahdi-cloud-app-config'
export const SERVER_ONLY_SCOPES=['mail.send','licenses.manage']
export const CONFIG_SERVICES=['config','auth','database','storage','licenses']
export const CONFIG_PLATFORMS=['android','ios','macos','web','windows','linux','other']
const slug=/^[a-z][a-z0-9-]{1,39}$/
const publicKey=/^ecp_[a-f0-9]{64}$/

export class ConfigError extends Error{}

export interface ConfigInput {
 project:string;environment:string;app:string;platform:string;client:string;origin?:string
 apiBase:string;key:string;services:string[];scopes:string[];now?:Date
}
export interface CloudConfigFile {
 version:number;kind:string;project:string;environment:string;app:string;platform:string;client_id:string
 api_base:string;public_key:string;services:string[];scopes:string[];generated_at:string
}

// ----- identity checks (same rules as the server, as sentences) --------------------------------------------------------
export const packageRule=/^[A-Za-z][A-Za-z0-9_]*(\.[A-Za-z][A-Za-z0-9_]*)+$/
export const bundleRule=/^[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)+$/
export const originRule=/^https:\/\/[a-z0-9.-]+(:[0-9]{1,5})?$/
/** '' when the value is fine or empty (empty is handled by `required`), otherwise a sentence for the owner. */
export function identityProblem(platform:string,value:string):string{
 if(!value)return ''
 if(platform==='android')return packageRule.test(value)?'':'A package name has at least two parts separated by dots, like com.example.app. Letters, digits and underscores only.'
 if(platform==='ios'||platform==='macos')return bundleRule.test(value)?'':'A bundle ID has at least two parts separated by dots, like com.example.app. Letters, digits and hyphens only.'
 if(platform==='web'){
  if(!originRule.test(value))return 'Use the origin only: https, the host and an optional port, no path. Example: https://app.example.org'
  try{new URL(value)}catch{return 'That is not a valid URL.'}
  return ''
 }
 return value.length>180?'Use at most 180 characters.':''
}
export const identityLabel=(platform:string)=>platform==='android'?'Package name':platform==='ios'||platform==='macos'?'Bundle ID':platform==='web'?'Origin':'Client ID'
export const identityExample=(platform:string)=>platform==='android'||platform==='ios'||platform==='macos'?'com.example.my-app':platform==='web'?'https://my-app.example.org':'my-app'

// ----- scopes and services ---------------------------------------------------------------------------------------------
export function serviceForScope(scope:string):string{
 if(scope==='auth.start'||scope==='backup.use')return 'auth'
 if(scope.startsWith('documents.'))return 'database'
 if(scope.startsWith('files.')||scope.startsWith('objects.'))return 'storage'
 if(scope.startsWith('licenses.')||scope==='sync.use')return 'licenses'
 if(scope==='config.read'||scope==='flags.read')return 'config'
 return ''
}
/** Services the chosen scopes need that are switched off in the environment. */
export function missingServices(scopes:string[],enabled:string[]):string[]{
 return [...new Set(scopes.map(serviceForScope).filter(s=>s&&!enabled.includes(s)))]
}
export const presets=[
 {label:'Remote Config only',scopes:['config.read','flags.read']},
 {label:'App with accounts and data',scopes:['config.read','flags.read','auth.start','documents.read','documents.write','files.read','files.write']},
 {label:'Config, messages and crash reports',scopes:['config.read','flags.read','notices.read','events.write','crash.write']},
 {label:'With licenses',scopes:['config.read','auth.start','licenses.use']},
 {label:'With feedback',scopes:['config.read','flags.read','feedback.write']},
 {label:'With accounts and cloud backup',scopes:['config.read','auth.start','backup.use']}
]

// ----- the file --------------------------------------------------------------------------------------------------------
export function fileName(platform:string):string{
 return platform==='android'?'elmahdi-services.json':platform==='ios'||platform==='macos'?'ElmahdiCloud-Info.json':'elmahdi-config.json'
}
export function placement(platform:string):string{
 if(platform==='android')return 'Put it in assets/ and list it under flutter: assets: in pubspec.yaml (native Android apps: app/src/main/assets/).'
 if(platform==='ios'||platform==='macos')return 'Add it to the Runner target (Copy Bundle Resources), or list it under flutter: assets: in a Flutter app.'
 if(platform==='web')return 'Serve it next to your page, for example /elmahdi-config.json. It holds only the public key.'
 return 'Ship it as an asset of the app, or read it from a path you choose. It holds only the public key.'
}

/** Builds the config object. Refuses a server key, an unknown platform, a bad key shape or a bad API base. */
export function buildConfig(i:ConfigInput):CloudConfigFile{
 if(typeof i.key!=='string'||!i.key)throw new ConfigError('There is no key to put in the file.')
 if(i.key.startsWith('ecs_'))throw new ConfigError('A server key never goes into a config file. Use a public key (ecp_).')
 if(!publicKey.test(i.key))throw new ConfigError('The key is not a public key (ecp_ followed by 64 hex characters).')
 if(i.platform==='server')throw new ConfigError('Server apps use a server key from your server, never a file shipped with an app.')
 if(!CONFIG_PLATFORMS.includes(i.platform))throw new ConfigError('Unknown platform.')
 for(const [label,v] of [['project',i.project],['environment',i.environment],['app',i.app]] as const)if(!slug.test(v))throw new ConfigError('The '+label+' ID is not valid.')
 const client=i.platform==='web'?(i.origin||i.client):i.client
 if(!client||client.length>180)throw new ConfigError('The app has no '+identityLabel(i.platform).toLowerCase()+'.')
 const problem=identityProblem(i.platform,client)
 if(problem)throw new ConfigError(problem)
 if(!/^https:\/\/[^\s/]+\/api\/v1\/$/.test(i.apiBase)&&!/^http:\/\/(127\.0\.0\.1|localhost)(:[0-9]{1,5})?\/api\/v1\/$/.test(i.apiBase))throw new ConfigError('The API base URL is not valid.')
 const scopes=[...new Set((i.scopes||[]).filter(s=>typeof s==='string'&&/^[a-z]+(\.[a-z]+)+$/.test(s)&&!SERVER_ONLY_SCOPES.includes(s)))].sort()
 const services=CONFIG_SERVICES.filter(s=>(i.services||[]).includes(s))
 return {version:CONFIG_VERSION,kind:CONFIG_KIND,project:i.project,environment:i.environment,app:i.app,platform:i.platform,client_id:client,
  api_base:i.apiBase,public_key:i.key,services,scopes,generated_at:(i.now??new Date()).toISOString()}
}

export const serialize=(c:CloudConfigFile)=>JSON.stringify(c,null,2)+'\n'

/** Strict reader, the same rules as CloudConfig.fromJson in the Dart SDK. Used to check what the builder wrote. */
export function parseConfig(text:string):CloudConfigFile{
 let raw:unknown
 try{raw=JSON.parse(text)}catch{throw new ConfigError('The file is not valid JSON.')}
 if(!raw||typeof raw!=='object'||Array.isArray(raw))throw new ConfigError('The file must hold one JSON object.')
 const o=raw as Record<string,unknown>
 if(o.version!==CONFIG_VERSION)throw new ConfigError('Unsupported config version.')
 for(const k of ['kind','project','environment','app','platform','client_id','api_base','public_key','generated_at'])if(typeof o[k]!=='string'||!o[k])throw new ConfigError('Missing field: '+k)
 for(const k of ['services','scopes'])if(!Array.isArray(o[k])||(o[k] as unknown[]).some(x=>typeof x!=='string'))throw new ConfigError('Missing field: '+k)
 if(o.kind!==CONFIG_KIND)throw new ConfigError('This is not an Elmahdi Cloud config file.')
 if(String(o.public_key).startsWith('ecs_'))throw new ConfigError('A server key is not allowed in a config file.')
 if(!publicKey.test(String(o.public_key)))throw new ConfigError('The key is not a public key.')
 return o as unknown as CloudConfigFile
}

/** Text for the web snippet: reads the file and calls the app's config route with the public key. */
export function webSnippet(c:CloudConfigFile):string{
 return `<script type="module">
const config = await (await fetch('/${fileName('web')}')).json()
const base = config.api_base + 'projects/' + config.project + '/envs/' + config.environment + '/apps/' + config.app + '/'
const res = await fetch(base + 'config', {headers: {'X-Project-Key': config.public_key}})
console.log(await res.json())
</script>`
}

/** Dart: read the bundled file, then make a client from it. */
export function dartSnippet(c:CloudConfigFile):string{
 const asset=c.platform==='android'?'assets/'+fileName('android'):c.platform==='ios'||c.platform==='macos'?'assets/'+fileName('ios'):'assets/'+fileName('other')
 return `import 'package:flutter/services.dart' show rootBundle;
import 'package:elmahdi_cloud/elmahdi_cloud.dart';
import 'package:elmahdi_cloud/elmahdi_cloud_app.dart';

final config = CloudConfig.fromJson(await rootBundle.loadString('${asset}'));
final cloud = CloudApp.fromConfig(config, version: '1.0.0');
final settings = await cloud.config();`
}
