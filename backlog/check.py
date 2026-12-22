"""Проверка карточек и сборка навигатора. Запуск из любого каталога."""
import argparse
import json
import re
from collections import defaultdict
from pathlib import Path
from graphlib import TopologicalSorter

HERE = Path(__file__).resolve().parent
ROOT = HERE.parent
APP = ROOT / 'frontend/app'
PLAN = ROOT / 'plan/crm-func'
COVERAGE = PLAN / 'specs/coverage'
SHELL = ROOT / 'modules/crm/Organization/src/Presentation/Http/Controllers/ShellBootstrapController.php'
MOCK = APP / 'core/api/mockTransport.ts'


def require(condition, message):
    if not condition:
        raise SystemExit(message)


def menu(path):
    return set(re.findall(r"(?:route' => |route: )'(/[^']+)'", path.read_text()))


def scenarios():
    result = {}
    for path in COVERAGE.glob('actions-*.md'):
        lines = path.read_text().splitlines() + ['']
        for number, line in enumerate(lines, 1):
            if not line.startswith('| ') or lines[number].startswith('|---'):
                continue
            name, scope = line.split('|')[1:3]
            kind = re.search('План|Отложить|Рекомендация', scope).group()
            if kind != 'Отложить' and 'отлож' in scope.lower():
                kind += ' частично'
            result[f'{path.name}#L{number}'] = (kind, name.split(' ·')[0].strip().replace(';', ','))
    return result


def main(write):
    pages = {}
    for path in (APP / 'pages').rglob('*.vue'):
        route = '/' + path.relative_to(APP / 'pages').with_suffix('').as_posix()
        pages[route.removesuffix('/index') or '/'] = path
    live, mock = menu(SHELL), menu(MOCK)
    expected = scenarios()
    tasks = {item['id']: item['file'] for item in json.loads((PLAN / 'phases/tasks.json').read_text())}
    cards, deps, actions = {}, {}, {}
    routes = defaultdict(list)
    waves = sorted(HERE.glob('wave-*.md'))
    content = ''
    for wave in waves:
        text = wave.read_text()
        content += text
        for match in re.finditer(r'^## (UI-\d+)\n\n### ([^\n]+)\n\n([^\n]+)\n(.*?)(?=^## UI-|\Z)', text, re.S | re.M):
            key, title, meta, body = match.groups()
            require(key not in cards, f'Повтор {key}')
            cards[key] = (wave.name, title, meta.split(' · ')[0])
            for label in ('Входы', 'После', 'Большой экран.', 'Телефон.', 'Проверка.', 'Код', 'Связанные работы'):
                require(f'**{label}**' in body, f'{key} отсутствует {label}')
            inputs = re.search(r'\*\*Входы\*\* (.+)', body)[1]
            for route in re.findall(r'`([^`]+)`', inputs):
                routes[route].append(key)
            deps[key] = re.findall(r'\[(UI-\d+)\]', body)
            for fid, path in re.findall(r'\[(F[\d.]+)\]\(../plan/crm-func/([^)]+)\)', body):
                require(tasks.get(fid) == path, f'{key} проверьте {fid}')
            for ref, kind, name in re.findall(r'coverage/(actions-[\w-]+.md#L\d+)\) \| (.+?) \| (.+?) \|$', body, re.M):
                require(ref not in actions, f'Два владельца сценария {ref}')
                actions[ref] = (kind, name)

    require(len(cards) == content.count('\n## UI-'), 'Проверьте заголовки задач')
    require(actions == expected, 'Проверьте строки или статусы сценариев ' +
            str(sorted(k for k in actions.keys() | expected.keys() if actions.get(k) != expected.get(k))))
    require(not (set().union(*deps.values()) - cards.keys()), 'Неизвестная зависимость')
    order = list(TopologicalSorter(deps).static_order())
    require(set(order) - set().union(*deps.values()) == {'UI-69'}, 'Не все работы входят в итоговую проверку')
    inventory = pages.keys() | live | mock
    require(not (inventory - routes.keys()), f'Без задачи {inventory - routes.keys()}')
    features = {str(f.relative_to(ROOT)) for f in (APP / 'features').rglob('*.vue')}
    missing = features - set(re.findall(r'\.\./(frontend/app/features/[^)]+.vue)', content))
    require(not missing, f'Компоненты без привязки {missing}')
    frames = set(re.findall(r'Bitrix24/screens/([\w-]+.webp)', (COVERAGE / 'frames.md').read_text()))
    require(frames == set(re.findall(r'Bitrix24/screens/([\w-]+.webp)', content)), 'Проверьте состав кадров')

    def link(key):
        return f'[{key}]({cards[key][0]}#{key.lower()})'

    rows = ['# Навигатор по страницам', '', '[Порядок работ](README.md) · [Все задачи](#задачи)', '',
            f'Файлы страниц — {len(pages)} · адреса серверного меню — {len(live)} · адреса тестового меню — {len(mock)}. '
            f'С учётом пересечений в реестре {len(inventory)} путей и шаблонов. Ниже добавлены также отдельные состояния интерфейса.', '',
            '«Меню» отражает исходный код конфигурации. Доступ конкретному сотруднику зависит от компании и прав. '
            'Прочерк в колонке страницы означает отсутствие отдельного файла для точного адреса. '
            'Такой адрес может обслуживать общий маршрут или вложенный экран.', '',
            '| Путь или состояние | Страница Nuxt | Меню | Задачи |', '|---|---|---|---|']
    for route in sorted(routes):
        page = pages.get(route)
        source = f'[{page.name}](../{page.relative_to(ROOT)})' if page else '—'
        nav = ' + '.join(k for k, collection in [('Сервер', live), ('Тест', mock)] if route in collection) or '—'
        rows.append(f'| `{route}` | {source} | {nav} | {" · ".join(map(link, routes[route]))} |')
    rows.extend(['', '## Задачи', '', '| Код | Волна | Приоритет | Результат | После |', '|---|---|---|---|---|'])
    for key, (wave, title, priority) in cards.items():
        rows.append(f'| {link(key)} | {wave[5:-3]} | {priority} | {title} | {" · ".join(map(link, deps[key])) or "Старт"} |')
    index = HERE / 'routes.md'
    result = '\n'.join(rows) + '\n'
    if write:
        index.write_text(result)
    require(index.read_text() == result, 'Обновите навигатор через --write')
    for doc in HERE.glob('*.md'):
        for target in re.findall(r'\]\(([^)]+)\)', doc.read_text()):
            path, _, anchor = target.partition('#')
            if not path or (path.startswith('../Bitrix24/') and not (ROOT / 'Bitrix24/screens').exists()):
                continue
            require((HERE / path).is_file(), f'{doc.name} отсутствует {path}')
            if anchor.startswith('ui-'):
                require(cards[anchor.upper()][0] == path, f'{doc.name} неправильная ссылка {target}')
    print(f'Проверено задач {len(cards)}, страниц {len(pages)}, адресов меню {len(live)}/{len(mock)}, '
          f'уникальных путей и шаблонов {len(inventory)}, компонентов {len(features)}, кадров {len(frames)}, сценариев {len(actions)}.')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--write', action='store_true', help='Обновить routes.md')
    main(parser.parse_args().write)
