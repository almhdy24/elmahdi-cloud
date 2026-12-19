import assert from 'node:assert/strict'
import {execFileSync} from 'node:child_process'
import fs from 'node:fs'
const dir=process.cwd()+'/../_snapshots/waraqatak-browser',root=dir+'/root'+process.env.PREFIX
if(process.platform==='android')Object.defineProperty(process,'platform',{value:'linux'})
const {chromium}=await import(dir+'/node_modules/playwright/index.mjs')
const browser=await chromium.launch({executablePath:root+'/lib/chromium/headless_shell',args:['--disable-dev-shm-usage','--disable-background-networking'],env:{...process.env,LD_LIBRARY_PATH:root+'/lib:'+root+'/lib/chromium'}})
const p=await browser.newPage({viewport:{width:1280,height:800}})
p.setDefaultTimeout(5000)
p.on('pageerror',e=>console.error(e.message))
try {
 await p.goto('http://127.0.0.1:8787/')
 await p.waitForSelector('#signin',{timeout:15000})
 assert.ok(await p.evaluate(()=>!!document.querySelector('#app').__vue_app__))
 console.log('Vue',await p.evaluate(()=>document.querySelector('#app').__vue_app__.version),p.url(),await p.locator('h1').textContent())
} finally {await browser.close()}
