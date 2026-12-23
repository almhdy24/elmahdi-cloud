// Console screenshots for visual review, CI only (.github/workflows/ui-shots.yml): never on the owner's phone.
// Signs in like the owner (password + TOTP), then captures every section at phone and desktop width, light and dark.
// Usage: PLAYWRIGHT_DIR=<folder with playwright installed> node test/ui-shots.mjs <out dir>
import {execFileSync} from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
const out=process.argv[2]||'shots'
fs.mkdirSync(out,{recursive:true})
const {chromium}=await import(path.join(process.env.PLAYWRIGHT_DIR,'node_modules/playwright/index.mjs'))
const login=fs.readFileSync('private/test/LOGIN.txt','utf8').split('\n')
const otp=()=>execFileSync('php',['-r','require "api.almhdy24.com/vendor/autoload.php"; echo (new PragmaRX\\Google2FA\\Google2FA())->getCurrentOtp((require "private/test/cloud/owner.php")["secret"]);']).toString().trim()
const sections=['overview','apps','keys','config','licenses','auth','database','storage','objects','sync','analytics','notifications','feedback','appbackups','email','ai','providers','usage','activity','settings']
const dark=new Set(['overview','apps','keys','settings'])
const browser=await chromium.launch()
const problems=[]
// Sign in once: a one-time code is accepted only once (replay protection), so every pass reuses this session.
const first=await browser.newContext({viewport:{width:1366,height:900}})
const signin=await first.newPage()
const failed=[];signin.on('requestfailed',r=>failed.push(r.method()+' '+r.url()+' '+(r.failure()?.errorText||'')))
signin.on('console',m=>{if(m.type()==='error')failed.push('console: '+m.text().slice(0,300))})
await signin.goto('http://127.0.0.1:8787/')
await signin.locator('[name="password"]').fill(login[2])
await signin.locator('[name="otp"]').fill(otp())
await signin.locator('#signin [type="submit"], #signin button.primary, #signin button').first().click()
try{await signin.waitForURL(/#\/p\//,{timeout:20000})}
catch(e){
 await signin.screenshot({path:path.join(out,'login-failure.jpg'),fullPage:true,type:'jpeg',quality:60})
 fs.writeFileSync(path.join(out,'login-failure.txt'),'url: '+signin.url()+'\n\n'+(await signin.locator('body').innerText()).slice(0,3000)+'\n\nfailed requests and console errors:\n'+failed.join('\n')+'\n')
 throw e
}
const env=new URL(signin.url()).hash.split('/').slice(2,4).join('/')
const session=await first.storageState()
await first.close()
for(const [name,viewport] of [['desktop',{width:1366,height:900}],['phone',{width:360,height:780}]]){
 for(const scheme of ['light','dark']){
  const ctx=await browser.newContext({viewport,colorScheme:scheme,deviceScaleFactor:1,storageState:session})
  const page=await ctx.newPage()
  page.on('pageerror',e=>problems.push(name+'/'+scheme+': '+e.message))
  for(const s of sections){
   if(scheme==='dark'&&!dark.has(s))continue
   await page.goto('http://127.0.0.1:8787/#/p/'+env+'/'+s)
   await page.waitForLoadState('networkidle').catch(()=>{})
   await page.waitForTimeout(700)
   const wide=await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth+1)
   if(wide)problems.push(name+'/'+scheme+'/'+s+': page scrolls sideways')
   await page.screenshot({path:path.join(out,`${s}-${name}-${scheme}.jpg`),fullPage:true,type:'jpeg',quality:60})
  }
  await ctx.close()
 }
}
await browser.close()
fs.writeFileSync(path.join(out,'problems.txt'),problems.join('\n')+'\n')
console.log(fs.readdirSync(out).filter(f=>f.endsWith('.jpg')).length+' screenshots, '+problems.length+' problems')
