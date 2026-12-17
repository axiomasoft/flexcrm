import { chromium } from 'playwright'
import { build } from 'esbuild'
import { gzipSync } from 'node:zlib'
import { writeFileSync } from 'node:fs'
import { strict as assert } from 'node:assert'
const browser = await chromium.launch()
const report = { node:process.version, browser:browser.version(), nuxt:[], gzip:{}, interactions:{}, errors:[] }
try {
  const page=await browser.newPage()
  page.on('pageerror',e=>report.errors.push(e.message))
  page.on('console',e=>{if(e.type()==='error') report.errors.push(e.text().slice(0,200))})
  page.setDefaultTimeout(5000)
  for(const width of [390,1440]){
    await page.setViewportSize({width,height:900})
    await page.goto(process.env.URL||'http://127.0.0.1:49197/')
    await page.getByText('Проверить',{exact:true}).click()
    await page.getByText('Готово',{exact:true}).waitFor()
    await page.locator('canvas').first().waitFor()
    await page.waitForFunction(()=>document.body.innerText.includes('Встреча'))
    await page.locator('section').evaluate(el=>{el.scrollTop=el.scrollHeight})
    await page.getByText('9999',{exact:true}).waitFor()
    report.nuxt.push(await page.evaluate(()=>({width:innerWidth, scroll:document.documentElement.scrollWidth,
      rows:document.querySelectorAll('section>div>div').length, canvas:document.querySelectorAll('canvas').length,
      events:document.body.innerText.match(/Встреча/g)?.length, tree:document.body.innerText.includes('Отдел')})))
  }
  const modules={
    calendar:['@fullcalendar/vue3','@fullcalendar/vue3/themes/classic','@fullcalendar/vue3/daygrid','@fullcalendar/vue3/interaction','@fullcalendar/vue3/timegrid','@fullcalendar/vue3/locales/ru'],
    toast:['@toast-ui/calendar'],pdd:['@atlaskit/pragmatic-drag-and-drop/element/adapter'],sortable:['sortablejs'],
    virtual:['@tanstack/vue-virtual'],scroller:['vue-virtual-scroller'],gantt:['frappe-gantt'],dhtmlx:['dhtmlx-gantt'],
    canvas:['vue-konva'],fabric:['fabric'],grapes:['grapesjs'],formkit:['@formkit/vue'],validation:['valibot'],tree:['naive-ui'],treeAlt:['element-plus'],
    charts:['echarts'],chartjs:['chart.js/auto'],editor:['@tiptap/vue-3','@tiptap/starter-kit'],quill:['quill'],
    collab:['yjs','@tiptap/extension-collaboration'],automerge:['@automerge/automerge']
  }
  const pack=(contents,external=[])=>build({stdin:{contents,resolveDir:process.cwd()},external,
    platform:'browser',format:'esm',target:'es2022',write:false, minify:true,bundle:true,
    logLevel:'silent',define:{'process.env.NODE_ENV':'"production"'}})
  for(const [name,imports] of Object.entries(modules)){
    const contents=imports.map((id,i)=>name==='treeAlt'?'export { ElTreeV2 } from "element-plus"':name==='tree'?'export { NTree } from "naive-ui"':('export * as p'+i+' from "'+id+'"')).join('\n')
    try{const b=await pack(contents,['vue']); report.gzip[name]=gzipSync(b.outputFiles[0].contents,{level:9}).length}
    catch(e){report.gzip[name]='build error '+e.errors?.[0]?.text}
  }
  const run=async(name,source)=>{
    await page.goto('about:blank')
    await page.setContent('<!doctype html><meta charset="utf-8"><div id="a"></div><div id="b"></div>')
    const script=(await pack(source)).outputFiles[0].text
    await page.addScriptTag({type:'module',content:script})
    await page.waitForFunction(()=>window.result!==undefined)
    report.interactions[name]=await page.evaluate(()=>window.result)
  }
  await run('gantt',`import Gantt from 'frappe-gantt'
    const t=performance.now()
    const rows=Array.from({length:300},(_,i)=>({id:'i'+i,name:'Строка '+i,start:'2026-12-01',end:'2026-12-03',progress:40}))
    new Gantt('#a',rows,{readonly:true,move_dependencies:false,scroll_to:'start'})
    window.result={bars:document.querySelectorAll('.bar-wrapper').length,nodes:document.querySelectorAll('#a *').length,initMs:performance.now()-t}`)
  await run('editor',`import {Editor} from '@tiptap/vue-3';import StarterKit from '@tiptap/starter-kit'
    const e=new Editor({element:document.getElementById('a'),extensions:[StarterKit],content:'<p>А</p>'})
    e.commands.insertContent('Б');window.result=e.getText();e.destroy()`)
  await run('yjs',`import * as Y from 'yjs'
    const a=new Y.Doc(), b=new Y.Doc();a.getMap().set('A',1);b.getMap().set('B',2)
    const update=Y.encodeStateAsUpdate(a);Y.applyUpdate(a,Y.encodeStateAsUpdate(b));Y.applyUpdate(b,update);Y.applyUpdate(b,update)
    window.result=[a.getMap().size,b.getMap().size,b.getMap().get('A')]`)
  await run('grapes',`import grapes from 'grapesjs'
    const e=grapes.init({container:'#a',storageManager:false,panels:{defaults:[]},components:'<p>Пример</p>'})
    const data=JSON.parse(JSON.stringify(e.getProjectData()));e.setComponents('');e.loadProjectData(data)
    window.result={pages:data.pages.length,roundTrip:e.getHtml().includes('Пример')};e.destroy()`)
  await run('pdd',`import {draggable,dropTargetForElements} from '@atlaskit/pragmatic-drag-and-drop/element/adapter'
    const [a,b]=document.querySelectorAll('div')
    a.textContent='Card';b.textContent='Drop';b.style.marginTop='90px';window.result=0
    const off=draggable({element:a});const stop=dropTargetForElements({element:b,onDrop:()=>window.result++})
    window.stopTest=()=>{off();stop()}`)
  await page.locator('#a').dragTo(page.locator('#b'))
  await page.waitForFunction(()=>window.result===1)
  report.interactions.pdd=await page.evaluate(()=>{window.stopTest();return window.result})
  assert.equal(report.interactions.gantt.bars,300)
  assert.equal(report.interactions.grapes.roundTrip,true)
  assert.deepEqual(report.interactions.yjs,[2,2,1])
  assert.equal(report.interactions.editor.length,2)
  assert(report.nuxt.every(x=>x.rows<=20&&x.tree&&x.events>0&&x.width===x.scroll))
  assert.deepEqual(report.errors,[])
} finally {
  writeFileSync('report.json',JSON.stringify(report,null,2)+'\n')
  await browser.close()
}
