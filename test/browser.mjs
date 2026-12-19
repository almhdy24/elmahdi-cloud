import assert from 'node:assert/strict'
import {execFileSync} from 'node:child_process'
import fs from 'node:fs'
const dir=process.cwd()+'/../_snapshots/waraqatak-browser',root=dir+'/root'+process.env.PREFIX
if(process.platform==='android')Object.defineProperty(process,'platform',{value:'linux'})
const {chromium}=await import(dir+'/node_modules/playwright/index.mjs')
const browser=await chromium.launch({executablePath:root+'/lib/chromium/headless_shell',args:['--disable-dev-shm-usage','--disable-background-networking'],env:{...process.env,LD_LIBRARY_PATH:root+'/lib:'+root+'/lib/chromium'}})
const p=await browser.newPage({viewport:{width:1280,height:800}})
p.setDefaultTimeout(22000)
const errors=[]
p.on('requestfailed',r=>console.log('failed',new URL(r.url()).pathname,r.failure()?.errorText));p.on('console',m=>{if(m.type()==='error')console.log(m.text().slice(0,410))})
p.on('pageerror',e=>errors.push(e.message))
await p.route('http://127.0.0.1:8788/**',route=>route.abort())
await p.route('http://127.0.0.1:8787/assets/*.js',async route=>{
 const res=await route.fetch()
 return route.fulfill({response:res,body:(await res.text()).replaceAll('8788','8789')})
})
const navigate=async nav=>{
 if((p.viewportSize()?.width??0)<821)await p.locator('#menu').click()
 await p.locator('[data-nav="'+nav+'"]').click()
 await p.waitForURL('**/#/'+nav)
 await p.locator('#page h1').waitFor()
 assert.equal(await p.locator('#page [role=alert]').count(),0,nav)
 assert(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),nav)
}
const field=n=>p.locator('[name="'+n+'"]')
const act=a=>p.locator('[data-act="'+a+'"]').first().click()
try{
 await p.goto('http://127.0.0.1:8787/')
 await field('password').fill(fs.readFileSync('private/test/LOGIN.txt','utf8').split('\n')[2])
 const otp=execFileSync('php',['-r',String.raw`require "api.almhdy24.com/vendor/autoload.php"; echo (new PragmaRX\Google2FA\Google2FA())->getCurrentOtp((require "private/test/cloud/owner.php")["secret"]);`]).toString()
 await field('otp').fill(otp)
 await p.locator('#signin button').click()
 await p.locator('#switch').waitFor()
 await p.locator('#switch').selectOption('sandbox/dev')
 await p.locator('#env').getByText('dev',{exact:true}).waitFor()
 const navs=await p.locator('nav a').evaluateAll(els=>els.map(el=>el.dataset.nav))
 assert.equal(navs.length,16)
 for(const width of [1280,390]){
  await p.setViewportSize({width,height:850})
  for(const nav of navs){
   await navigate(nav)
   if(nav==='analytics'){
    await p.getByRole('button',{name:'يومياً'}).first().click()
    await p.locator('dialog td').first().waitFor()
    await act('close')
    await p.getByText('open',{exact:true}).first().waitFor()
    await p.screenshot({path:'test/report-'+width+'.png',fullPage:true})
    await p.locator('select[name=app]').selectOption('ios')
    await p.getByRole('button',{name:'تطبيق',exact:true}).click()
    await p.getByText(/لا أحداث مطابقة/).waitFor()
    await p.locator('select[name=app]').selectOption('android')
    await p.getByRole('button',{name:'30 يوماً'}).click()
    await p.getByText('open',{exact:true}).first().waitFor()
   }
   if(nav==='apps'){
    await p.getByRole('button',{name:'تسجيل App',exact:true}).click()
    await field('local').check()
    await field('r2').check()
    await field('default_storage').selectOption('r2')
    assert.equal(await field('default_storage').inputValue(),'r2')
    await act('close')
   }
   if(nav==='settings')assert.equal(await p.locator('#page').getByText(/legacy/i).count(),0)
   if(nav==='storage'){
    await p.getByRole('link',{name:'Cloudflare R2'}).click()
    await p.waitForURL('**/#/objects')
    await p.locator('#page h1').waitFor()
   }
   if(nav==='email'){
    await p.locator('#page td button').first().click()
    await p.getByRole('button',{name:'reset',exact:true}).click()
    assert((await p.locator('dialog textarea').inputValue()).includes('{{code}}'))
    await act('close')
   }
  }
  console.log('PASS 16 Vue pages, Storage tabs, analytics filters, settings, email templates',width)
 }
 await navigate('config')
 await act('flag')
 await field('key').fill('test_'+Date.now())
 await p.locator('#save').click()
 await p.locator('dialog').waitFor({state:'hidden'})
 await act('publish')
 await field('reason').fill('staging')
 await p.locator('#save').click()
 await p.locator('dialog').waitFor({state:'hidden'})
 await navigate('licenses')
 await act('lic-issue')
 await field('label').fill('Staging')
 await field('password').fill(fs.readFileSync('private/test/LOGIN.txt','utf8').split('\n')[2])
 await p.locator('#save').click()
 await field('secret').waitFor()
 assert((await field('secret').inputValue()).startsWith('lic_'))
 await act('close')
 await p.locator('#menu').click()
 await p.locator('footer button').last().click()
 await p.locator('#save').click()
 await p.locator('#signin').waitFor()
 assert.deepEqual(errors,[])
 console.log('PASS protected login, config draft and publish, license issue, logout')
} catch(e){
 console.error(p.url(),errors.map(e=>e.slice(0,100)),(await p.locator('[role=alert]').allTextContents()).map(t=>t.slice(0,80)))
 throw e
}finally{await browser.close()}
