"""Обновление навигации, графа и карт исполнения. Запуск из любого каталога."""
from pathlib import Path
from collections import defaultdict
from graphlib import TopologicalSorter
from itertools import combinations
import json
import re
import runpy

root = Path(__file__).resolve().parents[1]
phase_root = root / 'phases'
tasks = json.loads((phase_root / 'tasks.json').read_text())
items = {t['id']:t for t in tasks}
graph = {i:set(t['after']) for i,t in items.items()}
order = list(TopologicalSorter(graph).static_order())
assert set(order)==set(items)
wave, chain, ancestor = {}, {}, {}
for k in order:
    deps = items[k]['after']
    chain[k] = max((chain[p] for p in deps),key=len,default=[]) + [k]
    wave[k] = len(chain[k])
    ancestor[k]=graph[k].union(*(ancestor[i] for i in deps))
merge_order = runpy.run_path(str(root / 'progress.py'))['merge_order']
merge = merge_order(items, wave)
def link(k,prefix='../',full=False):
    return '['+k+(' · '+items[k]['title'] if full else '')+']('+prefix+items[k]['file']+')'
def links(ids,prefix='../'):
    return ', '.join(link(i,prefix) for i in ids) or '—'
def anchor(k):
    return k.lower().replace('.','-')
def doc(path,lines):
    path.parent.mkdir(parents=True,exist_ok=True)
    path.write_text('\n'.join(lines).strip()+'\n')
def acceptance(k):
    content=(root/items[k]['file']).read_text()
    return content.split('## §5.')[1].split('\n\n')[1].replace('|','∣')
def columns(row):
    return [c.strip() for c in row.split('|')[1:-1]]
operations=defaultdict(list)
for path in sorted((root/'specs/api').glob('F*.md')):
    for line in path.read_text().splitlines():
        if not re.match(r'^\| \[?F\d',line):continue
        row=columns(line)
        cards=list(dict.fromkeys(re.findall(r'F\d+\.\d+',row[0])))
        parts=re.findall(r'`([^`]+)`',row[1])
        if len(parts)<2:continue
        for k in cards:operations[k].append((parts[-1],row,path.stem))
actions=defaultdict(list)
for file in sorted((root/'specs/coverage').glob('actions-*.md')):
    for line in file.read_text().splitlines():
        if not line.startswith('| '):continue
        row=columns(line)
        if len(row)!=3:continue
        for k in set(re.findall(r'F\d+\.\d+',row[1])):
            assert k in items,(k,file)
            actions[k].append((file.name,row))
writers=defaultdict(list)
for k in merge:
    for w in items[k]['writeSet']:
        writers[(items[k]['repo'],w['path'])].append(k)
collisions={f:ids for f,ids in writers.items() if any(a not in ancestor[b] for a,b in combinations(ids,2))}
dag=['# Зависимости и порядок интеграции','',
     '[Карточки](README.md) · [Машиночитаемые границы](tasks.json) · [Готовность](../READINESS.md)','',
     'Длина максимальной цепочки при одинаковой единице труда — **'+str(max(wave.values()))+'**. Это нижняя граница по зависимостям. Время реализации и ожидание публикации пакетов не измерены. Одна из самых длинных цепочек проходит через следующие работы.','',
     ' → '.join(link(i) for i in chain['F10.3']),'',
     '## Волны разработки','',
     'Номер волны равен единице плюс максимальный номер предшественника. Работа может начаться, как только все её входы приняты. Общий файл в таблице ниже означает параллельную подготовку в разных ветках и последовательное слияние. При одном рабочем каталоге выполнять пересекающиеся задачи по очереди. Непересекающиеся ветки можно объединять независимо.','',
     '| Волна | В порядке слияния | Независимые наборы файлов внутри волны |','|---|---|---|']
for n in range(1,max(wave.values())+1):
    ids=[k for k in merge if wave[k]==n]
    groups=[]
    for k in ids:
        for group in groups:
            if all(not (k in v and any(x in v for x in group)) for v in collisions.values()):
                group.append(k)
                break
        else:groups.append([k])
    dag.append(f'| {n} | {links(ids)} | '+' / '.join(', '.join(g) for g in groups)+' |')
dag+=['','## Общие файлы без полного порядка в графе','',
      f'Для {len(collisions)} путей могут встретиться ветви без прямой или транзитивной зависимости. Для каждого общего файла сначала учитывается самая ранняя фаза карточки или её транзитивного потребителя, затем волна и порядок в tasks.json. Номера волн и зависимости карточек сохраняются. Перед слиянием второй ветви пересобрать изменения поверх первой, сохранить обе регистрации, проверить уникальность путей, operationId и кодов разрешений. Для миграций пересчитать seq, depends_on и SHA в реестре без перезаписи уже применённых записей. Lock-файлы пересобрать штатным менеджером после объединения manifest. Повторить §6 обеих карточек и все затронутые тесты N−1.','',
      '| Репозиторий и путь | Последовательность слияния |','|---|---|']
for (repo,path),ids in sorted(collisions.items()):dag.append(f'| `{repo}/{path}` | {links(ids)} |')
dag+=['','## Контроль первого среза','','F4.3 замыкает беседу, постановку, проверку, файлы, уведомления, роль и календарь. Для подтверждения взять '+links(items['F4.3']['after'])+' и все их входы. Склад, раннее чтение обращений, конструктор сайтов и основание подписи имеют собственные входы. F10.3 достижима только после приёмки всех веток.']
doc(phase_root/'DAG.md',dag)
phases=sorted(phase_root.glob('*/PHASE.md'))
index=['# Исполняемые карточки','',f'В {len(phases)} фазах {len(items)} задачи. [Волны и общие файлы](DAG.md) · [Данные для планировщика](tasks.json) · [Допуск к старту](../READINESS.md).']
ready=['# Готовность к исполнению','',
       'Состояние на ревизии `4694c889`. Оценивается подготовка задания. Реализация и квалификация отдельных функций ещё не проходили. Срезы и пробные измерения можно повторить до появления стенда. Условие начала продуктовой работы — принятые входы из графа.','',
       '[Наблюдения фазы 00](specs/S00-baseline.md) · [Проверки и ограничения](REVIEW.md) · [Граф](phases/DAG.md) · [Решения и открытые вопросы](specs/DECISIONS.md)','',
       '**Стартовать с [F0.1](phases/phase-00-baseline/F0.1.md)**. После приёмки доступны параллельно F0.2 и F0.3. Волна означает зависимость, длительность в днях не задана. Передача следующему агенту требует записанных результатов §6, включая отрицательные случаи.','',
       'Для выбранной компании обязательна [проверка границ](specs/SCOPE.md#qualification) в F1.12 до обновления зависимостей F1.7. [Проба Packman](examples/scope/packman-proof.json) показала различие ключей аккаунта и компании. Работающий HTTP, Wire, доставка worker, прежний клиент и оба Hub пока не квалифицированы. Для неподтверждённой ветви сохранять закрытый режим.','',
       '| Фаза | Статус | Условие выхода |','|---|---|---|']
headings=[]
for p,phase in enumerate(phases):
    title=phase.read_text().splitlines()[0][2:]
    ids=[k for k,t in items.items() if t['phase']==p]
    headings.append(title)
    result=phase.read_text().splitlines()[2]
    targets=' '.join(result.split('**')[2:]).strip()
    if p==1:targets='Смена роли и повторное открытие стека безопасны. Проверены три пакета, транспорт, жизненный цикл членства и изоляция каждой компании.'
    if p==7:targets='Воспроизводимы движения склада, проверка котировки Commerz, сегменты и тестовая доставка с учётом отзыва согласия.'
    if p==10:targets='Пройдены F01–F15, N−1, нагрузка и восстановление. Подписана полная квитанция кандидата.'
    status={0:'Частично измерена',1:'По входам и публикациям',5:'Публикация ждёт выпуска SocKit, остальные ветви по входам',7:'Котировка ждёт выпуска Commerz, остальные задачи по входам',10:'Допуск закрыт'}.get(p,'Спроектирована, ждёт входов')
    ready.append(f'| [{title}]({phase.relative_to(root)}) · {len(ids)} | {status} | {targets} |')
    outside=[k for k in merge if k not in ids and any(k in graph[x] for x in ids)]
    details=['# '+title,'','**Результат.** '+targets,'','Входы из других фаз · '+links(outside,'../../')+'.' if outside else 'Старт с фиксации исходной ревизии.','',
             f'[Интерфейсы и данные по каждой задаче](../../specs/trace/F{p:02}.md) · [Волны](../DAG.md) · [Допуск](../../READINESS.md)','',
             '| Работа | После | Что показать |','|---|---|---|']
    index+=['',f'## [{title}]({phase.parent.name}/PHASE.md)','',targets,'','| Карточка | Результат | После |','|---|---|---|']
    trace=[f'# {title} · связи исполнения','',
      f'[Фаза](../../phases/{phase.parent.name}/PHASE.md) · [Действующая схема](../data/existing.md) · [Новые таблицы](../data/tables.md) · [Перенос и откат](../data/rollout.md) · [API](../api/README.md) · [Проверки](../S06-acceptance.md)','',
      'Для каждого шага §3 использовать подмножество операций по действию и владельцу. Строки с пометкой Б используют существующий контракт, Б+ обозначает расширение, П проектирует новую регистрацию. Согласовать срок действия ключа, обработку 409 и исход после 202 по [протоколу](../api/async.md). Для UI учитывать [состояния и размеры](../ui/screens.md). Встроенные проверки из матрицы дополняют §5, явно отложенные ветви проверяются на отсутствие обещанной команды до выполнения указанного условия.']
    if p in (0,10):
        trace[-1]='Задачи этой фазы используют [снимок регистрации](../ROUTES.md), [лабораторию](../../examples/lab/README.md), [кластер](../../examples/db/README.md) и [контрольный протокол](../S06-acceptance.md). Собственных HTTP-операций нет. Для фазы 00 отдельно записывать отсутствующее поведение. Для фазы 10 те же отклонения блокируют допуск.'
    for k in ids:
        t=items[k]
        details.append(f'| [{k} · {t["title"]}]({k}.md) | {links(t["after"],"../../")} | {acceptance(k)} |')
        index.append(f'| {link(k)} | {t["title"]} | {links(t["after"])} |')
        trace+=['',f'<a name="{anchor(k)}"></a>','',f'## {k} · {t["title"]}','',
          f'{link(k,"../../")} · {t["owner"]} · [Спецификация](../../{t["reference"]}) · [Пример](../../{t["example"]}) · [Приёмка](../../{t["file"]}#accept)','',
          t['baseline'],'','Входы · '+links(t['after'],'../../')+'.']
        mig=[f['path'] for f in t['writeSet'] if '/database/migrations/' in f['path']]
        if mig:
            trace+=['','Изменения схемы — '+', '.join('`'+s+'`' for s in t['ddl'])+f'. [SQL](../../examples/records/migrations.md#{anchor(k)}) · [Политики](../../examples/db/policies.sql) · [Отрицательные пробы](../../examples/db/verify.sql).','']+['- `'+m+'`' for m in mig]
        else:
            trace+=['','Своей миграции нет. Используются контракты исходного среза и принятых входов.']
        if t['migrationSources']:trace+=['','Действующие источники · '+', '.join('['+Path(x).stem[18:]+'](../../../../'+x+')' for x in t['migrationSources'])+'.']
        expected=[]
        if operations[k]:
            trace+=['','| Связь с HTTP | Модуль и вход | DTO и результат |','|---|---|---|']
            for op,row,name in operations[k]:
                expected.append(op)
                trace.append('| ['+row[0].split(' · ')[-1]+f' · `{op}`](../api/{name}.md) | '+row[2]+' | '+row[3]+' |')
        assert expected==t['operations'],(k,'Регистрация операций не синхронизирована')
        if actions[k]:
            trace+=['','| Действие | Источник и статус | Проверка |','|---|---|---|']
            for fname,row in actions[k]:
                trace.append('| '+row[0]+' | '+row[1]+' · [матрица](../coverage/'+fname+') | '+row[2]+' |')
        trace+=['','**Выход для следующей карточки.** '+acceptance(k)+' Результат приложить вместе с доказательствами §6 и отрицательным тестом.']
    doc(root/'specs/trace'/f'F{p:02}.md',trace)
    doc(phase,details+['','[Все фазы](../README.md) · [Проверки](../../specs/S06-acceptance.md)'])
doc(phase_root/'README.md',index)
for p,title in enumerate(headings):
    ready+=['','## '+title,'']
    for k,t in items.items():
        if t['phase']!=p:continue
        status={'F5.7':'После сверки точного Git-дерева SocKit в F0.2','F5.8':'После опубликованного SHA SocKit и F1.7, до F2.2','F5.1':'После F5.8, барьера F2.2 и остальных входов','F1.12':'Проверить активные интеграции по профилям доступа после F1.4','F1.11':'После подтверждения привязки и проверки ролей на PG19','F7.8':'После сверки SHA Commerz на старте F0.2','F7.9':'После публикации проверенного изменения Commerz','F0.1':'Начинать с проверки на двух аккаунтах','F0.2':'Инвентаризация выполнена, нужна репетиция N−1','F0.3':'Есть малый замер, нужна полная серия','F1.7':'Ждёт F1.12, три опубликованных SHA и связанный тест HostTenantResolver','F10.1':'Нужен утверждённый N−1','F10.2':'Нужны квалификационные прогоны','F10.3':'Заблокирована до подписания доказательств'}.get(k,'Спроектирована, после приёмки входов')
        ready+=[f'<a name="{anchor(k)}"></a>','',f'### {k} · {t["title"]}','',f'**{status}.** {link(k,"")} · волна {wave[k]} · [связи и критерии](specs/trace/F{p:02}.md#{anchor(k)}).','',t['baseline'],'','Входы · '+links(t['after'],'')+'. '+acceptance(k).replace('](../../',']('),'']
doc(root/'READINESS.md',ready)
print(f'{len(tasks)} карточки, {max(wave.values())} волн, {len(collisions)} общих путей, {sum(t["steps"] for t in tasks)} шагов')

runpy.run_path(str(root/'examples/records.py'),run_name='__main__')
