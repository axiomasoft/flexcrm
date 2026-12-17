const $=s=>document.querySelector(s)
const icons={grid:'M3 3h7v7H3z M14 3h7v7h-7z M3 14h7v7H3z M14 14h7v7h-7z',list:'M3 5h1 M8 5h13 M3 12h1 M8 12h13 M3 19h1 M8 19h13',star:'M12 2l3 6 7 1-5 5 1 7-6-3-6 3 1-7-5-5 7-1z',clock:'M12 3a9 9 0 1 1-.1 0 M12 7v5l4 2',folder:'M3 6a2 2 0 0 1 2-2h5l2 3h8a1 1 0 0 1 1 1v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z',sun:'M12 7a5 5 0 1 1-.1 0 M12 1v2 M12 21v2 M1 12h2 M21 12h2 M4 4l1 1 M19 19l1 1 M4 20l1-1 M19 5l1-1',users:'M8 3a4 4 0 1 1-.1 0 M2 20v-1a6 5 0 0 1 12 0v1 M16 4a4 4 0 0 1 0 7 M17 14q5 1 5 6',trash:'M3 6h18 M9 6V3h6v3 M5 6l1 15h12l1-15 M10 10v7 M14 10v7',plus:'M4 12h16 M12 4v16'}
function icon(i,on=false){return `<svg aria-hidden="true" viewBox="0 0 24 24" fill="${on?'currentColor':'none'}" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="${icons[i]}"/></svg>`}
const files=[
 ['Проекты','folder','6 папок','Анна','Сегодня',1],
 ['Договоры','folder','12 файлов','Елена','Вчера',1],
 ['Маркетинг','folder','8 файлов','Вера','Вчера',0],
 ['Расчёт.pdf','pdf','244 КБ','Борис','Сегодня',1],
 ['Бюджет.xlsx','sheet','119 КБ','Анна','Сегодня',0],
 ['План запуска','doc','Документ','Анна','Вчера',1],
 ['Концепция','canvas','Доска','Вера','15 декабря',0],
 ['Обложка.jpg','photo','1,2 МБ','Борис','12 декабря',0],
 ['Протокол','doc','Документ','Анна','11 декабря',0]]
const tabs=['Сведения','Доступ','Версии'], filters=[['folder','Все файлы'],['clock','Недавние'],['star','Избранное'],['users','Доступные мне'],['trash','Корзина']]
let selected=3, view='grid', filter=0, tab=0, step=0
const button=(name,action,active=false)=>`<button data-action="${action}" aria-pressed="${active}" class="${active?'active':''}">${name}</button>`
const preview=f=>`<div class="preview ${f[1]}"><div class="art">${['sheet','pdf','doc'].includes(f[1])?f[0].split('.')[0]:''}</div></div>`
function drive(){
 $('#screen').innerHTML=`<aside><label>Библиотека</label>${filters.map(([ico,n],i)=>button(icon(ico)+n,'filter'+i,i===filter)).join('')}<div class="info">В этом примере можно переключать виды, фильтровать файлы, добавлять их в избранное и смотреть версии.</div></aside>
 <main class="plan fx-vault"><div class="tools"><h1>Диск</h1><button class="primary" data-action="add">${icon('plus')}Добавить</button>
 <input id="search" type="search" aria-label="Поиск по файлам" placeholder="Поиск по файлам"><div class="modes">${['grid','list'].map((m,i)=>`<button data-action="${m}" aria-label="${i?'Список':'Сетка'}" aria-pressed="${view===m}" class="${view===m?'active':''}">${icon(m)}</button>`).join('')}</div></div>
 <div class="workspace"><section class="files surface"><div class="crumb"><button data-action="filter0">Компания</button> / <strong>${filters[filter][1]}</strong><span id="count"></span></div><div id="tiles"></div></section><section aria-label="Сведения о файле" class="surface inspector" id="detail"></section></div></main>`
 $('#search').oninput=()=>paint()
 paint()
}
function paint(){
 const visible=files.map((f,i)=>i).filter(i=>[true,i>2&&i<6,files[i][5],files[i][3]!=='Анна',false][filter]&&files[i][0].toLowerCase().includes($('#search').value.toLowerCase()))
 if(!visible.includes(selected)) {selected=visible[0];tab=0}
 $('#count').textContent=visible.length+' из '+files.length
 $('#tiles').className=visible.length?view:''
 $('#tiles').innerHTML=visible.map(i=>`<button class="tile ${i===selected?'selected':''}" data-action="tile${i}" aria-pressed="${i===selected}">${preview(files[i])}<b>${files[i][0]}</b><small>${files[i][2]} · ${files[i][4]}</small></button>`).join('')||'<p class="empty">Здесь пока пусто</p>'
 detail()
}
function detail(){
 const f=files[selected]
 const el=$('#detail')
 if(!f){el.innerHTML='<p>Выберите другой раздел или измените поиск.</p>';return}
 el.innerHTML=`<div class="flex"><h2>${f[0]}</h2><button aria-label="Избранное" aria-pressed="${!!f[5]}" class="accent" data-action="star">${icon('star',f[5])}</button></div>${preview(f)}
 <div class="tabs">${tabs.map((t,i)=>`<button class="${tab===i?'chosen':''}" aria-pressed="${tab===i}" data-action="tab${i}">${t}</button>`).join('')}</div>
 ${['<dl><dt>Владелец</dt><dd>'+f[3]+'</dd><dt>Изменено</dt><dd>'+f[4]+'</dd><dt>Объём</dt><dd>'+f[2]+'</dd><dt>Доступ</dt><dd>Проект «Демо»</dd></dl>',
 '<dl><dt>'+f[3]+'</dt><dd>Владелец</dd><dt>Проект</dt><dd>Чтение</dd><dt>По ссылке</dt><dd>Закрыто</dd></dl><p>Доступ участников унаследован от папки проекта.</p>',
 f[1]==='folder'?'<p>История версий доступна у файлов внутри папки.</p>':selected===3?'<dl><dt>Версия 2</dt><dd>Сегодня · Борис</dd><dt>Версия 1</dt><dd>Вчера · Борис</dd></dl><p>Вторая версия закреплена в принятом результате.</p>':'<p>Версия 1 · '+f[3]+'</p>'][tab]}
 ${selected===3?'<br><a class="accent" href="#flow">К задаче «Подготовить расчёт» →</a>':''}`
}
const steps=[
 ['Сообщение','Анна','Проект «Демо»','Подготовим расчёт к показу. Борис, добавьте сроки поставки.','Анна выбирает «Создать задачу» в меню сообщения. Проект и ссылка на источник уже заполнены.','Messenger · Chatom','Исходная история остаётся в проекте.','Создать задачу','messenger/6'],
 ['Задача','Анна','Подготовить расчёт к 10:00','Исполнитель — Борис. Нужна проверка результата.','В проекте появилась одна задача. У неё свой чат и собственный состав участников. Борис видит уведомление.','CRM · Tasks','При потере ответа повтор с тем же ключом возвращает эту же задачу.','Назначить встречу','tasks/8'],
 ['Встреча','Анна','Показ проекта · 11:00','Встреча с 11:00 до 11:30. Срок расчёта остался в 10:00.','В календаре два ориентира. Занятость участников появляется только у встречи. Борис открывает задачу и начинает работу.','CRM · Calendar','Перенос встречи не переносит дедлайн задачи.','Сдать версию 1','calendar/4'],
 ['Проверка','Борис','Расчёт.pdf · версия 1','Первая попытка на проверке','Борис прикладывает проверенную ревизию с Диска Vaulter. Анна открывает её из уведомления.','Files → Tasks','Ссылка ведёт к конкретной версии, даже когда документ изменится.','Вернуть на доработку','documents/7'],
 ['Доработка','Анна','Укажите срок поставки','Первая попытка возвращена с комментарием','Поручение снова в работе. Борис видит причину, дополняет документ и сдаёт новую версию.','CRM · Tasks','Обычное сообщение в чате не выполняет действие «Вернуть».','Сдать версию 2','tasks/8'],
 ['Повторная сдача','Борис','Расчёт.pdf · версия 2','Вторая попытка на проверке','Анна сверяет обе версии. Первая попытка хранит исходный файл и причину возврата.','Files → Tasks','Решение из устаревшей вкладки не изменяет текущую попытку.','Принять результат','drive/6'],
 ['Приёмка','Анна','Результат принят','Завершено · 2 попытки','Проект, список задач и календарь показывают одинаковый результат. Дальше администратор отзывает у исполнителя все основания доступа.','Tasks → Notifications','Прочтение уведомления не заменяет приёмку.','Проверить отзыв','notifications/2'],
 ['Отзыв доступа','Администратор','Объект недоступен','Так выглядит повторный вход Бориса','Содержимое закрыто во всех вкладках. По старой ссылке отсутствуют название, файл и история. Для других допущенных пользователей задача сохранена.','Access → все владельцы','При независимом прямом приглашении остаётся только выданный им доступ.','Сначала','company/9']]
function flow(){
 const r=steps[step]
 $('.reference').href='../../../../Bitrix24/index.html#'+r[8]
 $('#screen').innerHTML=`<aside><label>Этапы проверки</label>${steps.map((s,i)=>`<button class="step ${step===i?'current':''}" data-action="step${i}" aria-pressed="${step===i}"><span class="number">${i+1}</span> ${s[0]}</button>`).join('')}</aside>
 <main class="plan"><div class="tools"><h1>От сообщения до приёмки</h1></div><section class="task surface"><div class="flex"><small>Шаг ${step+1} из 8 · ${r[1]}</small><a class="accent" href="${$('.reference').href}">Экран Bitrix24 ↗</a></div>
 <div class="area"><div class="stage"><small>${r[0]}</small><h2>${r[2]}</h2><p>${r[3]}</p><strong class="accent">${r[5]}</strong></div><div><h3>Что видит сотрудник</h3><p>${r[4]}</p><h3>Что проверить</h3><p>${r[6]}</p></div></div>
 <div class="flex"><button data-action="back" ${step===0?'disabled':''}>← Назад</button><button class="primary" data-action="forward">${r[7]} →</button></div></section>
 <section class="task surface" style="margin-top:16px"><h3>История сценария</h3>${steps.slice(0,step+1).reverse().map(s=>`<div class="event"><small>${s[1]}</small><div><b class="accent">${s[0]}</b> · ${s[3]}</div></div>`).join('')}</section></main>`
 $('aside .current').scrollIntoView({block:'nearest',inline:'nearest'})
}
function render(){
 const state=location.hash==='#flow'?'flow':'drive'
 document.querySelectorAll('nav a').forEach(el=>el.classList.toggle('active',el.hash==='#'+state))
 $('.reference').href='../../../../Bitrix24/index.html#drive/1'
 if(state==='flow')flow()
 else drive()
}
$('#theme').innerHTML=icon('sun')
$('#theme').onclick=()=>document.body.classList.toggle('dark')
document.onclick=e=>{
 const btn=e.target.closest('[data-action]')
 if(!btn)return
 const action=btn.dataset.action,i=Number(action.replace(/^\D+/,''))
 if(action.startsWith('tile')){selected=i;tab=0;paint();if(innerWidth<761)$('#detail').scrollIntoView({block:'nearest'})}
 else if(action.startsWith('tab')){tab=i;detail()}
 else if(action.startsWith('filter')){filter=i;drive()}
 else if(action==='star'){files[selected][5]=!files[selected][5];paint()}
 else if(action==='add'){$('#detail').innerHTML='<h2>Добавить</h2><p>Выберите образец. Он останется только до обновления страницы.</p>'+['Папка','Документ','Доска'].map((s,i)=>'<button data-action="new'+i+'">'+s+'</button>').join('');$('#detail').scrollIntoView({block:'nearest'})}
 else if(action.startsWith('new')){selected=files.length;files.push([['Папка','Документ','Доска'][i]+' '+(selected+1),['folder','doc','canvas'][i],'Создано','Анна','Сегодня',0]);filter=tab=0;drive()}
 else if(['list','grid'].includes(action)){const q=$('#search').value;view=action;drive();$('#search').value=q;paint()}
 else if(['forward','back'].includes(action)||action.startsWith('step')){step=action==='forward'?(step+1)%steps.length:action==='back'?Math.max(0,step-1):i;flow()}
 document.querySelector('[data-action="'+action+'"]')?.focus({preventScroll:true})
}
window.onhashchange=render
render()
