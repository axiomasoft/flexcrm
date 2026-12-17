"""Связать шаги с входами операций и точными фрагментами проверенного DDL."""
import json
import re
from pathlib import Path

here = Path(__file__).resolve().parent
root = here.parent
out = here / 'records'
out.mkdir(exist_ok=True)
tasks = json.loads((root / 'phases/tasks.json').read_text())


def anchor(task):
    return task['id'].lower().replace('.', '-')


def numbers(phase):
    return f'F{phase:02}'


def write(name, lines):
    (out / (name + '.md')).write_text('\n'.join(lines).strip() + '\n')


def block(label, title):
    return ['', f'<a name="{label}"></a>', '', '## ' + title, '']


def origin(task):
    tag = numbers(task['phase'])
    return (f"[Карточка {task['id']}](../../{task['file']}) · [Критерии](../../{task['file']}#accept) · "
            f"[Зависимости и контракты](../../specs/trace/{tag}.md#{anchor(task)})")


def operations():
    contracts, fixtures = {}, {}
    for file in sorted((root / 'specs/api').glob('F*.md')):
        for line in file.read_text().splitlines():
            if not re.match(r'^\| \[?F\d', line):
                continue
            row = [x.strip() for x in line.strip('|').split('|', 4)]
            ids = re.findall(r'`([^`]+)`', row[1])
            if len(ids) < 2:
                continue
            op = ids[-1]
            assert op not in contracts, op
            row[4] = re.sub(r'\]\((?!https?:|#)', '](../../specs/api/', row[4])
            contracts[op] = (file.stem, row)
        for obj in json.loads((here / f'contracts/{file.stem}.json').read_text())['examples']:
            fixtures[obj['operationId']] = obj
    covered = set()
    for phase in range(1, 10):
        tag = numbers(phase)
        lines = [f'# {tag} · проверка операций по шагам', '',
            f'[Операции](../../specs/api/{tag}.md) · [Ошибки и повтор](../../specs/api/README.md) · '
            '[События](../../specs/api/realtime.md) · [Внутренние вызовы](../../specs/api/interapp.md)', '',
            'Выберите шаг. В нём перечислены используемые операции. Для дополнений Б+ JSON показывает изменяемые поля, полную исходную форму берите из действующего контракта. Условия отказа относятся к отдельным прогонам. Образцы синтетические.']
        links, back = {}, {}
        for task in tasks:
            if task['phase'] != phase:
                continue
            for i, ids in enumerate(task['stepOperations'], 1):
                if not ids:
                    continue
                key = f'{anchor(task)}-s{i}'
                lines += block(key, task['id'] + f' · шаг {i}') + [origin(task), '']
                for op in ids:
                    target = links.setdefault(op, f'op-{len(links)+1:03}')
                    back.setdefault(op, []).append(f"[{task['id']} · {i}](#{key})")
                    row = contracts[op][1]
                    lines.append(f'- [{op}](#{target}) · {row[2]} · {row[3]}')
                if task['id'] in ('F2.2', 'F9.5', 'F3.4', 'F2.3', 'F8.4'):
                    lines += ['', '[Примеры взаимодействия ячеек](../contracts/interapp.json) · [Допуск к проекту](../../specs/EDGE.md#project-scope)']
        for op, key in links.items():
            covered.add(op)
            file, row = contracts[op]
            lines += block(key, op)
            lines += [row[1] + ' · ' + row[2], '', row[3], '', row[4], '',
                f'[Спецификация {file}](../../specs/api/{file}.md) · вернуться к шагу ' + ', '.join(back[op]), '']
            if op in fixtures:
                obj = {k:v for k,v in fixtures[op].items() if k not in ('cards','status','handler','owner')}
                lines += [f'[Набор {file}](../contracts/{file}.json)', '', '```json',
                          json.dumps(obj, ensure_ascii=False, indent=2), '```']
            else:
                assert row[0].endswith(' · Б'), (op, row[0])
                lines += ['Без изменения формата. Сверить метод, маршрут, обработчик и middleware с [регистрацией](../contracts/route-list.json) и [расхождениями OpenAPI](../contracts/openapi-route-drift.json). Проверить ответ для разрешённой роли и отказ при отзыве по [матрице](../../specs/S05-access.md).']
        write(tag, lines)
    assert covered == set(contracts)


def migrations():
    lines = ['# Миграции по карточкам', '',
        '[Порядок выкладки и возврата](../../specs/data/rollout.md) · [Границы данных](../../specs/data/tables.md) · [Эксперимент PostgreSQL](../db/README.md)', '',
        'Здесь собраны фрагменты [expand.sql](../db/expand.sql), включённых им файлов и отдельная [проба возврата F7.3](../contracts/order-return.sql). Номера строк относятся к соответствующему исходнику. Для воспроизведения использовать полный изолированный replay с проверкой БД, ролей и политик. Фрагменты не запускаются отдельно. В продукте применять версионированную миграцию только владельца и обновлять манифест. Старый читатель работает до снятия N−1. Возврат приложения сохраняет строки, журнал и спорные исходы.', '',
        ' · '.join(f"[{t['id']}](#{anchor(t)})" for t in tasks if t['ddl'])]
    sql = (here / 'db/expand.sql').read_text().splitlines()
    chunks = {}
    pattern = r'^(?:CREATE (?:TABLE|VIEW)|ALTER TABLE) ([a-z0-9_]+\.[a-z0-9_]+)'
    starts = [(i, m[1]) for i, row in enumerate(sql) if (m := re.match(pattern, row))
              and not (row.startswith('ALTER') and m[1] in ('sites.sites','sites.pages','tasks.result_attempts'))]
    for j,(start,name) in enumerate(starts):
        end = starts[j+1][0] if j+1 < len(starts) else len(sql)
        for z in range(start, end):
            if sql[z].startswith(('RESET ROLE', 'SET LOCAL ROLE', '-- F', '-- Адаптеры авторизации')):
                end = z
                break
        if name == 'sites.sites':
            start = next(i for i,s in enumerate(sql) if s.startswith('CREATE SCHEMA sites'))
        while not sql[end-1].strip():
            end -= 1
        chunks[name] = ('expand.sql', start, end, sql[start:end])
    for key, file in [('org.remove_company_member_v1','org-member-removal.sql'),
                      ('messenger.channel_scopes','project-channel-expand.sql'),('feed.project_group_scopes','project-feed-scopes.sql'),('feed.publication_intents','feed-publication-worker.sql'),('crm.operation_intents','crm-intents.sql')]:
        code = (here / 'db' / file).read_text().splitlines()
        chunks[key] = (file, 0, len(code), code)
    extra_sql = (here / 'contracts/order-return.sql').read_text().splitlines()
    start = extra_sql.index('SET LOCAL ROLE crm_core_owner;')
    end = extra_sql.index('RESET ROLE;') + 1
    chunks['crm.read_commerce_order_return_v1'] = ('../contracts/order-return.sql',start,end,extra_sql[start:end])
    used = set()
    for t in tasks:
        if not t['ddl']:
            continue
        lines += block(anchor(t), t['id'] + ' · ' + t['title'])
        lines += [origin(t), '', 'Владелец · ' + t['owner'], '']
        lines += ['- `' + item['path'] + '`' for item in t['writeSet'] if '/database/migrations/' in item['path']]
        lines += ['', '[RLS и GRANT](../db/policies.sql) · [Проверки](../db/verify.sql) · [Проверки после ревью](../db/verify-review.sql) · [Запросы](../db/queries.sql)']
        extra = {'F2.2': '[Порядок CREATE INDEX CONCURRENTLY и VALIDATE](../db/production-order.sql) · [Приёмка под ролью Messenger](../db/verify-project-channel.sql) · [Попытка одновременной публикации и архива](../db/verify-project-feed-race.sh)', 'F4.2': '[Планировщик сигналов](../db/personal-reminder-worker.sql)',
                 'F5.1': '[Выдача и подтверждение публикации](../db/feed-publication-worker.sql) · [Права записи и повторная проверка](../db/project-feed-host-write.sql) · [Делегированная квитанция](../db/standard-feed-host-write.sql) · [Ограниченные права Central](../db/feed-audience-reader-grants.sql) · [Создание поверхности отдела](../db/feed-department-provisioning.sql) · [Приёмка создания](../db/verify-department-surface-provision.sql) · [Операция в холдинге](../db/verify-holding-feed-scope.sql) · [Отдел и группа](../db/verify-feed-targets.sql) · [Синтетический прогон](../db/verify-standard-feed-worker.sql)',
                 'F7.7': '[Порядок для заполненной таблицы](../db/production-order.sql) заменяет построение индекса в транзакции лабораторного примера.',
                 'F3.4': 'Расширение CHECK из [F2.4](#f2-4) входит в блок result_files. Сначала проверить читателя, затем включить запись файлового результата.',
                 'F1.10': 'Для org.company_members меняется разрешённый путь изменения через функцию. Состав столбцов сохраняется.'}
        if t['id'] in extra:
            lines += ['', extra[t['id']]]
        for name in t['ddl']:
            if name == 'org.company_members' or (name == 'tasks.result_attempts' and t['id'] == 'F3.4'):
                continue
            assert name not in used
            used.add(name)
            file, start, end, code = chunks[name]
            url = '../contracts/order-return.sql' if file.startswith('../contracts/') else '../db/' + file
            lines += ['', f'**`{name}`** · [{Path(file).name}]({url}) · строки {start+1}–{end}', '', '```sql', *code, '```']
    assert used == set(chunks), set(chunks) - used
    write('migrations', lines)


if __name__ == '__main__':
    operations()
    migrations()
