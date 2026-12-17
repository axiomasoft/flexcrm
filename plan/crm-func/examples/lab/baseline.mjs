import {openStaticSpa} from './tests/staticSpa.mjs'
import {responses} from './tests/workspaceFixture.mjs'
import { chromium } from 'playwright'
import {writeFileSync} from 'node:fs'
import assert from 'node:assert/strict'
const browser=await chromium.launch()
const runs=[]
try {
 for(const width of [390,1440]) for(let i=0;i<20;i++) {
   const {page,errors,scripts}=await openStaticSpa(browser,responses)
   await page.setViewportSize({width,height:900})
   let calls=[]
   page.on('request',req=>{const key=new URL(req.url()).pathname;if(key.startsWith('/api/'))calls.push(key)})
   const start=performance.now()
   await page.goto('/work/tasks?project=p&status=all')
   const row=page.getByRole('button',{name:/Отчёт за неделю/})
   await row.waitFor()
   const ready=performance.now()
   await row.click()
   const dialog=page.getByRole('dialog',{name:'Задача'})
   await dialog.getByRole('log').waitFor()
   const opened=performance.now()
   await page.keyboard.press('Escape')
   await dialog.waitFor({state:'hidden'})
   const again=performance.now()
   await row.click()
   await dialog.getByRole('log').waitFor()
   const end=performance.now()
   assert.deepEqual(errors,[])
   const nodes=await page.locator('*').count()
   runs.push({width,ready:Math.round(ready-start),first:Math.round(opened-ready),repeat:Math.round(end-again),chunks:scripts.size,nodes,calls})
   if(i===0)await page.screenshot({path:'task-'+width+'.png'})
   await page.context().close()
 }
} finally {writeFileSync('baseline.json',JSON.stringify({browser:browser.version(),runs},null,2)+'\n');await browser.close()}
