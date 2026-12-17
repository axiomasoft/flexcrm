import { chromium } from '../../../frontend/node_modules/playwright/index.mjs'
import { readFileSync, writeFileSync } from 'node:fs'

const browser=await chromium.launch()
try {
  const page=await browser.newPage()
  await page.route(/https?:.*/, route=>route.abort())
  await page.addScriptTag({path:process.env.MERMAID_JS})
  await page.evaluate(()=>mermaid.initialize({
    startOnLoad:false, securityLevel:'strict', theme:'neutral', fontFamily:'DejaVu Sans',
    deterministicIds:true,deterministicIDSeed:'crm-20261217', flowchart:{htmlLabels:false}
  }))
  for (const [id, source] of Object.entries(JSON.parse(readFileSync(0,'utf-8')))) {
    try {
      const svg=await page.evaluate(async ([id,source])=>(await mermaid.render('m'+id, source)).svg,[id,source])
      writeFileSync(new URL('./diagrams/'+id+'.svg',import.meta.url),svg)
    } catch (e) {console.error(id,source);throw e}
  }
}finally{await browser.close()}
