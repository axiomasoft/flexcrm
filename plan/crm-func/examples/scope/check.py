"""Проверка логики ожидаемых результатов. Не загружает и не сертифицирует код CRM."""
import json
from itertools import product
from pathlib import Path

fixture = json.loads(Path(__file__).with_name('cases.json').read_text())
required = ('membership', 'assigned', 'permission', 'entitlement', 'current', 'resource')


def permitted(x):
    if not all(x[flag] is True for flag in required):
        return False
    if not x['actor'] or not x['role'] or x['account'] not in fixture['accounts']:
        return False
    if not x['database'] == x['account'] == x['targetAccount']:
        return False
    tree = fixture['accounts'][x['account']]
    if x['active'] not in tree or x['active'] != x['bound'] or x['active'] not in x['visible']:
        return False
    if x['requestedField'] not in x['fields']:
        return False
    domain, mode, target = x['domain'], x['mode'], x['target']
    if x['projectRequired'] and x['projectMember'] is not True:
        return False
    if domain == 'ai' and x.get('delegated') is not True:
        return False
    if domain == 'files' and x['nodeGrant'] is not True:
        return False
    if domain == 'feed' and x.get('audience') == 'holding':
        return (target is None and mode == 'holding_all' and x.get('holdingGrant') is True
                and x['operation'] == 'read')
    if mode == 'scoped':
        return target == x['active']
    if mode not in ('holding_subtree', 'holding_all') or x.get('holdingGrant') is not True:
        return False
    if domain != 'sales' or x['operation'] not in ('read', 'aggregate'):
        return False
    if target not in tree or target not in x['visible']:
        return False
    if mode == 'holding_all':
        return True
    # У текущего примера корень подтверждённой ветки совпадает с выбранной компанией.
    # Независимо сверяем актуальное дерево и набор, полученный для назначения.
    if target not in (x.get('branch') or []):
        return False
    visited = set()
    while target in tree and target not in visited:
        visited.add(target)
        if target == x['active']:
            return True
        target = tree[target]
    return False


seen, controls = set(), 0
for name, delta, expected in fixture['cases']:
    assert name not in seen
    seen.add(name)
    args = fixture['base'] | delta
    assert permitted(args) is expected, name
    for flag in required:
        assert not permitted(args | {flag: False}), (name, flag)
        controls += 1
    if expected:
        for invalid in ({'role': None}, {'actor': None}, {'active': None, 'bound': None}, {'visible': []}):
            assert not permitted(args | invalid), (name, invalid)
            controls += 1

by_id = {name: fixture['base'] | delta for name, delta, _ in fixture['cases']}
for name, delta in [
    ('read-own-subtree', {'target': 'C', 'branch': ['B', 'C', 'D']}),
    ('read-own-subtree', {'branch': None}),
    ('read-own-subtree', {'holdingGrant': 'false'}),
    ('holding-announcement', {'mode': 'scoped', 'target': 'B'}),
    ('project-doc', {'projectMember': 'false'}),
    ('project-doc', {'nodeGrant': 'false'}),
    ('ai-intersection', {'delegated': 'false'}),
]:
    assert not permitted(by_id[name] | delta), (name, delta)
    controls += 1
# Контрпример к независимому объединению оснований. Нужна одна полная пара.
pairs = {('B', 'project-1'), ('C', 'project-2')}
for company, item in product(('B', 'C'), ('project-1', 'project-2')):
    result = any(c == company and p == item for c,p in pairs)
    assert result == ((company, item) in pairs)
    # Добавление обязательного условия может только сузить этот набор.
    restricted = {(c,p) for c,p in pairs if p == 'project-1'}
    assert restricted <= pairs
    assert ((company,item) in restricted) == (company == 'B' and item == 'project-1')
    controls += 1
print(f'{len(seen)} ожидаемых исходов, {controls} дополнительных проверок. Модель, без HTTP и SQL.')
