// Пояснения к утверждениям cases.json. Этот пример не принимает решений о доступе в приложении.
const labels = {
  'B-read':['Сделка своей компании','У сотрудника есть назначение в B. Сделка принадлежит B, чтение названия разрешено.'],
  'database-mismatch':['Открылась база другого аккаунта','Tenant останавливает запрос до чтения сделки. Аккаунт A не соответствует базе Z.'],
  'other-account-same-alias':['Одно имя в двух аккаунтах','У другого аккаунта тоже есть компания B. Совпадение имени не подтверждает доступ.'],
  'parent-admin-role':['Администратор головной компании','В P есть полномочия администратора. Для перехода к данным B требуется отдельное основание.'],
  'child-admin-local':['Администратор своей компании','Назначение администратора и разрешённая запись находятся в одной компании B.'],
  'child-admin-parent':['Данные головной компании','Назначение в B не даёт прав на сделки P.'],
  'sibling-admin':['Данные соседней компании','У B и C общий родитель. Назначение администратора B не распространяется на C.'],
  'parent-admin-child':['Сделка дочерней компании','Вложенность D в B сама по себе не даёт права на чтение. Сравните с примером 18.'],
  'binding-mismatch':['В запросе осталась прежняя компания','Активна B, а привязка указывает на C. Требуется восстановить проверенный контекст.'],
  'assignment-revoked':['Роль отозвана','Должность и прежнее членство не заменяют действующее назначение.'],
  'seat-removed':['Функция отключена','Роль подходит, но у аккаунта или сотрудника больше нет права использовать функцию.'],
  'stale-generation':['Изменилась версия прав','Устаревший запрос нельзя исполнить на прежних условиях. Нужно заново проверить полномочия.'],
  'removed-user':['Сотрудник покинул компанию','Старые ссылки и токены не продлевают членство в B.'],
  'direct-link-denied':['Прямая ссылка','Проверка конкретной сделки обязательна даже при известном адресе.'],
  'field-in-sort':['Сортировка по закрытому полю','Пользователю доступно название. Сортировка по скрытой марже также ограничена.'],
  'export-recheck':['Экспорт скрытого поля','Выгрузка не может включить маржу, недоступную в карточке.'],
  'closed-stage':['Сумма по скрытой стадии','В расчёт попадают только доступные записи. Закрытая сделка не влияет на итог.'],
  'read-own-subtree':['Чтение в своей ветке','Есть явное право чтения по ветке B и D. Сделка D входит в подтверждённую область.'],
  'missing-branch':['Ветка не подтверждена','Без достоверного списка дочерних компаний правило не расширяет выдачу.'],
  'empty-is-empty':['Пустой список компаний ветки','Пустая область сохраняется пустой, даже когда в переключателе есть компании.'],
  'outside-branch':['Соседняя ветка','Разрешение действует в B и D. Компания C в эту ветку не входит.'],
  'branch-moved':['Состав ветки изменился','После пересчёта полномочие распространяется только на B. Повтор старой страницы исключает D.'],
  'untrusted-holding':['Запрошен весь холдинг','Режим без подтверждённого права холдинга не расширяет выборку.'],
  'explicit-report':['Отчёт холдинга','Явное право на отчёт и видимость C допускают вклад этой сделки в сумму.'],
  'outside-visible':['Компания исключена из видимости','Даже широкое право на отчёт применяется только к подтверждённому списку.'],
  'no-cross-write':['Правка из отчёта','Для изменения сделки C требуется действующий вход в C и право на изменение.'],
  'system-via-client':['Системный режим из браузера','Пользователь не может выбрать служебную область в запросе.'],
  'no-active':['Компания не выбрана','Перед чтением необходимо восстановить рабочее пространство.'],
  'project-only':['Задача внутри проекта','Участие в проекте действует, задача и рабочее пространство совпадают.'],
  'project-revoked':['Участие в проекте прекращено','Общее членство в компании не восстанавливает доступ к закрытому проекту.'],
  'project-chat':['Чат проекта','Подтверждены связь канала Chatom с проектом и право участника.'],
  'project-channel-alone':['Канал сохранился после исключения','Одной связи с каналом недостаточно. Владелец проекта больше не подтверждает участие.'],
  'project-doc':['Файл проекта','В активной компании B есть и право на проект, и разрешение Vaulter на узел.'],
  'missing-grant':['Есть доступ к проекту','Участие в проекте не заменяет право Vaulter на выбранный узел.'],
  'grant-alone':['Есть доступ к узлу','Vaulter разрешает чтение узла, но право на предмет проекта отсутствует.'],
  'old-revision':['Старая версия на хранении','Обязанность хранить документ не восстанавливает отозванное право на чтение.'],
  'drive-from-holding':['Файл дочерней компании','Даже право отчёта по холдингу не позволяет открыть Диск D из B. Требуется вход в D.'],
  'download-under-same-company':['Скачать файл своей компании','Vaulter проверил право на узел и совпадение активной компании с владельцем.'],
  'old-claim-download':['Старая ссылка на скачивание','После смены полномочий ссылка требует повторной проверки.'],
  'revoked-notification':['Уведомление задержалось','После отзыва доступа к предмету заголовок и содержимое не отправляются.'],
  'revoked-room':['Переподключение редактора','Предыдущий допуск в комнату Collaboration устарел. Требуется новое разрешение.'],
  'export-worker-after-switch':['Подготовленный экспорт','Перед выдачей файла нужно заново подтвердить роль и компанию.'],
  'holding-announcement':['Объявление всего холдинга','Подтверждены режим и аудитория холдинга. Вложения проверяются отдельно.'],
  'missing-audience':['У поста нет аудитории','Пустая компания публикации без явной аудитории холдинга не открывает запись.'],
  'untrusted-worker':['Публикация из очереди','Восстановить назначение автора не удалось. Создавать новый пост нельзя.'],
  'ai-no-delegation':['Инструмент без делегирования','Нужно отдельное разрешение на действие от имени сотрудника.'],
  'ai-revoked':['Изменение прав во время вызова','Делегирование не сохраняет прежний доступ после изменения прав.'],
  'ai-intersection':['Запрос делегированному инструменту','Сотруднику доступны запись и поле, инструмент получил явное право чтения.']
}
const $ = id => document.getElementById(id)
const {base,cases} = workspaceFixtures
const go = {
  files:['03-office','F3.1','Диск'],feed:['05-views','F5.1','Лента'],sales:['06-sales','F6.2','CRM'],
  messenger:['02-collaboration','F2.2','Чат'],tasks:['02-collaboration','F2.3','Задачи'],
  notifications:['03-office','F3.5','Уведомления'],ai:['01-foundation','F1.12','AI']
}
const actions={read:'чтение',aggregate:'итог',sort:'сортировка',export:'выгрузка',write:'изменение',download:'скачивание',subscribe:'подписка',deliver:'доставка',publish:'публикация'}
const modes={scoped:'Выбранная компания',holding_subtree:'Подтверждённая ветка',holding_all:'Холдинг',system:'Служебная'}
const choose=$('choose')
cases.forEach(([id],i)=>choose.add(new Option(String(i+1).padStart(2,'0')+'　'+labels[id][0],id)))
let override=false
function render(){
  const i=choose.selectedIndex, [id,delta,expected]=cases[i]
  const context={...base,...delta}
  const [phase,card,owner]=go[context.domain]
  const target=context.target ? context.targetAccount+' / '+context.target : context.audience==='holding' ? 'Холдинг A' : 'Не указана'
  for(const key of ['P','B','C','D']){
    const node=$(key), active=key===context.active, aimed=context.targetAccount==='A' && key===context.target
    node.classList.toggle('live',active)
    node.classList.toggle('target',aimed)
    node.lastElementChild.textContent=active && aimed ? 'вход и цель' : active ? 'вход' : aimed ? 'цель' : ''
  }
  $('focus').textContent='Рабочее пространство · '+(context.active || 'не выбрано')
  $('role').textContent='Сотрудник U · '+(override || !context.assigned ? 'назначение отозвано' : context.role==='company-admin'?'администратор':'менеджер')
  $('title').textContent=labels[id][0]
  $('number').textContent='Пример '+(i+1)+' из '+cases.length
  $('database').textContent=context.database
  $('area').textContent=modes[context.mode]
  $('target').textContent=target
  $('action').textContent=owner+' · '+actions[context.operation]
  const allow=expected && !override
  $('result').textContent=allow?'Доступ разрешён':'Доступ закрыт'
  $('result').classList.toggle('denied',!allow)
  $('reason').textContent=override ? 'Назначение в активной компании отозвано. Операцию нельзя продолжить по прежней роли.' : labels[id][1]
  $('revoke').disabled=!context.assigned
  $('revoke').textContent=override?'Вернуть пример':context.assigned?'Отозвать назначение':'Назначение отозвано'
  $('revoke').setAttribute('aria-pressed',String(override))
  $('link').href='../../index.html#phases/phase-'+phase+'/'+card
  $('link').textContent='Задача '+card+' →'
  $('payload').textContent=JSON.stringify({id,...context,assigned:context.assigned && !override,expected:allow},null,2)
}
function select(key){
  choose.value=key
  if(choose.selectedIndex<0)choose.selectedIndex=0
  override=false
  render()
}
choose.onchange=()=>{location.hash=choose.value}
$('next').onclick=()=>{location.hash=cases[(choose.selectedIndex+1)%cases.length][0]}
$('back').onclick=()=>{location.hash=cases[(choose.selectedIndex+cases.length-1)%cases.length][0]}
$('revoke').onclick=()=>{override=!override;render()}
window.addEventListener('hashchange',()=>select(location.hash.slice(1)))
select(location.hash.slice(1))

