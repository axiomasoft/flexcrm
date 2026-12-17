import { chromium } from '../../../frontend/node_modules/playwright/index.mjs'
import assert from 'node:assert/strict'
import { existsSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

const book = new URL('../index.html',import.meta.url).href
const demo = new URL('./ui/index.html',import.meta.url).href
const browser = await chromium.launch()
const errors=[]
try {
  const page=await browser.newPage()
  page.setDefaultTimeout(4000)
  page.on('pageerror', e=>errors.push(String(e)))
  page.on('request',req=>{if(!req.url().startsWith('file://'))errors.push(req.url())})
  page.on('requestfailed',req=>errors.push(req.url()+" "+req.failure().errorText))
  await page.goto(book)
  const { docs,nav }=await page.locator('#book').evaluate(el=>JSON.parse(el.textContent))
  assert.equal(new Set(nav.flatMap(([,items])=>items.map(([k])=>k))).size,Object.keys(docs).length)
  const shots=new Set()
  let anchors=0,images=0,links=0
  const files=new Set()
  const diagrams=Object.values(docs).reduce((n,d)=>n+(d.html.match(/<figure class="scheme"/g)||[]).length,0)
  assert(diagrams>=8)
  assert.match(await page.locator('header').innerText(),/64 задачи/)
  for (const [,group] of nav) for (const [k] of group) assert(Object.hasOwn(docs,k),k)
  for(const sel of ['header a','#hero a','aside .brand']){
    for(const item of await page.locator(sel).all()){
      const path=await item.getAttribute('href')
      if(path.startsWith('#'))assert(Object.hasOwn(docs,path.slice(1)),path)
      else assert(existsSync(fileURLToPath(new URL(path,book))),path)
    }
  }
  await page.locator('#hero a[href$="studio.html#task"]').click()
  assert.match(page.url(),/studio\.html#task$/)
  await page.locator('[data-action="submit-result"]').first().waitFor({state:'visible'})
  await page.goto(book)
  for(const key of Object.keys(docs)){
    const navLink=page.locator('nav a[href="#'+key+'"]')
    await navLink.click()
    await page.waitForFunction(title=>document.title===title+' · FlexCRM',docs[key].title)
    await page.locator('article img').evaluateAll(async images=>{
      await Promise.all(images.map(async img=>{
        img.loading='eager'
        await img.decode()
        if (!img.naturalWidth) throw new Error(img.src)
      }))
    })
    for(const src of await page.locator('article img').evaluateAll(nodes=>nodes.map(i=>i.src))){images++;if(src.endsWith('.webp'))shots.add(src)}
    const pageLinks=await page.locator('article a').evaluateAll(nodes=>nodes.map(a=>a.getAttribute('href')))
    for (const u of pageLinks){
      links++
      if(u.includes('#'))anchors++
      if(!u.startsWith('#')&&!u.startsWith('http'))files.add(u.split('#')[0])
      if(u.startsWith('#')){
        const [route,section]=u.slice(1).split('#')
        assert(Object.hasOwn(docs,route),u)
        if(section)assert(docs[route].html.includes('id="'+section+'"'),u)
      }
      else if(!/^(https?:|mailto:)/.test(u))assert(existsSync(fileURLToPath(new URL(u,book))),u)
    }
  }
  assert.equal(shots.size,118)
  await page.goto(book+'#phases/phase-03-office/F3.4')
  await page.locator('article a[href*="records/F03#f3-4-s"]').first().click()
  await page.waitForFunction(()=>document.querySelector('[id^="f3-4-s"]')!==null)
  await page.locator('article h2[id^="f3-4-s"] + p + ul a').first().click()
  await page.waitForFunction(()=>location.hash.includes('#op-'))
  await page.goto(book+'#specs/S02-interactions')
  await page.getByRole('link',{name:'F07. Рассылка'}).click()
  await page.waitForFunction(()=>document.querySelector('#f07')?.getBoundingClientRect().top<=25)
  await page.goto(book+'#specs/S01-database')
  assert(await page.locator('article figure.scheme svg').count()>=1)
  await page.getByRole('searchbox').fill('crm.operation_intents')
  assert(await page.locator('#search a').count()>5)
  await page.getByRole('searchbox').fill('F3.1')
  await page.locator('#search a').first().click()
  await page.waitForFunction(()=>document.querySelector('article h1').textContent.startsWith('F3.1'))
  await page.locator('article img').evaluateAll(nodes=>Promise.all(nodes.map(img=>{img.loading='eager';return img.decode()})))
  const checkWidth=async()=>assert(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth+1), page.url()+' page overflow')
  const simulator=new URL('./scope/workspace.html',import.meta.url).href
  await page.goto(book)
  await page.locator('#hero a[href*="workspace.html"]').click()
  await page.locator('#title').waitFor()
  const cases=await page.evaluate(()=>workspaceFixtures.cases)
  assert.equal(cases.length,48)
  for(const [id,,expected] of cases){
    await page.locator('#choose').selectOption(id)
    await page.waitForFunction(id=>JSON.parse(document.querySelector('#payload').textContent).id===id,id)
    assert.equal(await page.locator('#result').innerText(),expected?'Доступ разрешён':'Доступ закрыт')
    assert(Object.hasOwn(docs,(await page.locator('#link').getAttribute('href')).split('#')[1]))
    assert(!(await page.locator('main').innerText()).includes('undefined'))
    if(expected){
      await page.locator('#revoke').click()
      assert.equal(await page.locator('#result').innerText(),'Доступ закрыт')
      await page.locator('#revoke').click()
      assert.equal(await page.locator('#result').innerText(),'Доступ разрешён')
    }
  }
  for(const width of [390,768,1280,1440,1920]){
    await page.setViewportSize({width,height:900})
    for(const id of ['README','specs/SCOPE','specs/PLUGINS','specs/S01-database','specs/ROUTES','phases/README','phases/phase-03-office/F3.1']){
      await page.goto(book+'#'+id)
      await page.waitForFunction(title=>document.title===title+' · FlexCRM',docs[id].title)
      await page.locator('article img').evaluateAll(nodes=>Promise.all(nodes.map(img=>{img.loading='eager';return img.decode()})))
      await checkWidth()
    }
    await page.goto(book+'#examples/records/migrations#f5-1')
    await page.waitForFunction(()=>!!document.querySelector('#f5-1')&&document.querySelector('#f5-1').getBoundingClientRect().top<=25)
    await checkWidth()
    if(width<861){
      await page.locator('#menu').click()
      await page.getByRole('searchbox').fill('F1.11')
      await page.locator('#search a').first().click()
      await page.waitForFunction(()=>document.querySelector('article h1').textContent.startsWith('F1.11'))
      await page.locator('article img').evaluateAll(nodes=>Promise.all(nodes.map(img=>{img.loading='eager';return img.decode()})))
      assert(!await page.locator('aside').isVisible())
    }
    await page.goto(simulator+'#project-doc')
    await page.locator('#next').click()
    await page.waitForFunction(()=>location.hash==='#missing-grant')
    await page.locator('summary').click()
    await checkWidth()
    await page.locator('#back').click()
    await page.waitForFunction(()=>location.hash==='#project-doc')
    await page.goto(new URL('./ui/observed.html',import.meta.url).href)
    assert.equal(await page.locator('figure').count(),3)
    await checkWidth()
    await page.goto(demo)
    await checkWidth()
    const click=action=>page.locator('[data-action="'+action+'"]').click()
    await click('list')
    await page.getByRole('searchbox').fill('Расчёт')
    assert.equal(await page.locator('.tile').count(),1)
    await click('grid')
    assert.equal(await page.locator('.tile').count(),1)
    await click('tab1')
    assert.match(await page.locator('#detail').innerText(),/Чтение/)
    await click('tab2')
    assert.match(await page.locator('#detail').innerText(),/Версия 2/)
    await click('star')
    await click('filter2')
    assert.equal(await page.locator('[data-action=tile3]').count(),0)
    await click('filter4')
    assert.equal(await page.locator('.tile').count(),0)
    await click('add')
    await click('new1')
    assert.equal(await page.locator('.tile').count(),10)
    await page.locator('#theme').click()
    await checkWidth()
    await page.goto(demo+'#flow')
    for(let i=0;i<8;i++){
      await page.locator('[data-action="step'+i+'"][aria-pressed=true]').waitFor({state:'attached'})
      await checkWidth()
      await click('forward')
    }
    await page.locator('[data-action=step0][aria-pressed=true]').waitFor({state:'attached'})
    await click('step3')
    await click('back')
    assert.match(await page.locator('main').innerText(),/Шаг 3 из 8/)
  }
  for (const name of ['task-390.png','task-1440.png']){
    await page.goto(new URL('./lab/'+name,import.meta.url).href)
    await page.locator('img').evaluate(i=>i.decode())
  }
  console.log({diagrams,links,anchors,files:files.size,images,shots:shots.size,workspaceCases:cases.length})
  assert.deepEqual(errors,[])
  console.log('OK · '+Object.keys(docs).length+' страниц · поиск и локальные ссылки · 5 ширин · Диск · 8 переходов · нет внешних запросов')
}finally{await browser.close()}
