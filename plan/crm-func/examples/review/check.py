"""Sanity checks for recorded review coverage and package experiments. No service access."""
from pathlib import Path
import json
import hashlib
import re
from collections import Counter

root = Path(__file__).resolve().parents[2]


def load(name):
    return json.loads((root / name).read_text())


receipt = load('examples/review/antigravity.json')
tasks = load('phases/tasks.json')
ids = {t['id'] for t in tasks}
named = receipt['supplied_cards_named_in_reply']
assert ids == set(named)
assert receipt['model'] == 'gemini-4-neon-xhigh' and receipt['effort'] == 'xhigh'
runs = {r['topic']: r for r in receipt['reviews']}
assert len(runs) == receipt['completed_topics']
assert all(r['exit'] != 0 for r in receipt['failed_attempts'])
submitted, unchanged = set(), set()
for topic, run in runs.items():
    assert run['exit'] == 0 and run['answer'] > 250 and re.fullmatch('[0-9a-f]{64}', run['answer_sha256'])
    for filename,digest in run['files'].items():
        path = (root / filename).resolve()
        assert path.is_relative_to(root) and re.fullmatch('[0-9a-f]{64}', digest)
        submitted.add(filename)
        if path.is_file() and hashlib.sha256(path.read_bytes()).hexdigest() == digest:
            unchanged.add(filename)
for task in tasks:
    assert named[task['id']] and all(
        task['file'] in runs[t]['files'] and task['id'] in runs[t]['supplied_cards_named_in_reply']
        for t in named[task['id']]
    )
for f in root.rglob('*.md'):
    if f.name != 'REVIEW.md' and f.parent != root / 'examples/records':
        assert str(f.relative_to(root)) in submitted, f
assert all('cards-%02d' % i in runs for i in range(11))
assert {'tenant-azguard-vaulter','workspace-integrated','tenant-final-integrity','edge-calls','project-final',
        'neon-workspace-conclusion', 'tenant-final-cards'} <= runs.keys()
assert len(submitted) == receipt['unique_paths']
print(f'{len(runs)} сохранённых ответов. {len(named)} карточки упомянуты в ответах на переданные тексты. '
      f'{len(unchanged)}/{len(submitted)} путей совпадают с одной из проверявшихся редакций по SHA-256.')

proof = load('examples/scope/azguard-proof.json')
for key in ('flexcrm_pins', 'published_refs'):
    v = proof[key]
    assert v['result'] | {'php':'8.5.12'} == v['result_php85']
    assert v['result'] | {'php':'8.6.0'} == v['result_php86']
    assert v['result']['package_sources'] == 'verified'
packman = load('examples/scope/packman-proof.json')
assert packman['result'] | {'php':'8.6.0'} == packman['result_php86']
companies = packman['result']['companies']
assert len({x['active_company'] for x in companies}) == 2
for x in companies:
    assert x['packman_http_context'] == packman['result']['account']
    assert x['packman_http_context'] != x['active_company'] == x['host_owned_job_context'] == x['flexcrm_http_context']
    assert x['other_company_job_rejected'] and x['account_key_job_rejected']
vault = load('examples/scope/vaulter-proof.json')
assert len(vault['result']) == 18 and all(s.startswith('OK ') for s in vault['result'])
assert not vault['after_implementation']['qualified']
db = load('examples/db/receipt.json')
assert db['revision'] == receipt['revision'] == proof['revision']
assert db['checks']['candidate_ddl_created_tables'] == db['checks']['candidate_ddl_enable_force_rls_tables'] == 33
tables = [item for filename in ('expand.sql', 'crm-intents.sql', 'project-feed-scopes.sql', 'feed-publication-worker.sql')
          for item in re.findall(r'^CREATE TABLE (\w+\.\w+)\s*\(', (root/'examples/db'/filename).read_text(), re.M)]
assert len(tables) == len(set(tables)) == 33
assert Counter(t.split('.')[0] for t in tables) == dict(tasks=3, calendar=1, commerce=2, sales=7, sites=8,
                                                        workflows=6, crm=1, files=2, feed=3)
assert {t for t in tables if t.startswith('files.')} == {'files.recent_nodes','files.signing_evidence'}
assert db['checks']['f2_2_project_feed_race']['final_write_state'] == 'archived'
for audience in next(row for row in load('examples/contracts/F05.json')['examples'] if row['operationId']=='publishFeedPost')['audienceCases']:
    result = db['checks']['f5_1_standard_feed_host_commit'][audience['body']['surface']]
    assert result['announcement_targets'] == audience['expected']['targets']
    assert all(result[field] == 1 for field in ('host_posts', 'package_bindings', 'outbox_events', 'subject_links'))
for dataset in ('tenant', 'central'):
    path = root / 'examples/db' / ('catalog-' + dataset + '.jsonl')
    assert hashlib.sha256(path.read_bytes()).hexdigest() == db['datasets'][dataset]['catalog_sha256']
print('Проверены сохранённые результаты Tenant, AzGuard, Vaulter, Packman и SHA каталогов PG19. Это проверка артефактов.')

# The rendered examples duplicate registered request/response data. Compare their complete JSON,
# including all negative outcomes, rather than only testing the existence of an anchor.
fixtures = {row['operationId']:row for phase in range(1,10)
            for row in load(f'examples/contracts/F{phase:02d}.json')['examples']}
covered = set()
for phase in range(1,10):
    tag = 'F%02d' % phase
    operations = {op for task in tasks if task['phase'] == phase for step in task['stepOperations'] for op in step}
    # A consumer may reuse an operation registered by another phase.
    raw = [fixtures[op] for op in operations if op in fixtures]
    covered.update(operations.intersection(fixtures))
    docs = (root/f'examples/records/{tag}.md').read_text()
    rendered = [json.loads(body) for body in re.findall(r'```json\n(.*?)\n```', docs, re.S)]
    def key(obj):
        return json.dumps(obj, sort_keys=True, ensure_ascii=False)
    assert Counter(map(key, rendered)) == Counter(
        key({k:v for k,v in obj.items() if k not in ('cards','status','handler','owner')}) for obj in raw
    ), tag
assert covered == set(fixtures)
print('Все примеры запросов и ответов в материалах по шагам соответствуют исходным JSON.')

# Match the isolated replay to the exact SQL and manifests that produced these observations.
pg = load('examples/review/pg19.json')
assert pg['revision'] == db['revision'] and pg['exit_code'] == 0
for name, key in [('tenant-migrations', 'manifest_sha256'), ('private-packages', 'private_packages_manifest_sha256')]:
    path = root.parents[1] / 'architecture/manifests' / (name + '.json')
    assert hashlib.sha256(path.read_bytes()).hexdigest() == db[key], path
inputs = [f for f in (root / 'examples/db').iterdir() if f.suffix in ('.sql', '.sh')]
inputs += [root / 'examples/scope/tenant.sql', root / 'examples/contracts/order-return.sql']
assert pg['input_sha256'] == {str(f.relative_to(root)): hashlib.sha256(f.read_bytes()).hexdigest() for f in inputs}
assert pg['catalog_sha256'] == {key: value['catalog_sha256'] for key, value in db['datasets'].items()}
assert set(pg['checks']) == {'candidate_ddl_created_tables', 'candidate_ddl_enable_force_rls_tables',
                              'candidate_ddl_altered_existing_tables'}
assert pg['checks'] == {name: db['checks'][name] for name in pg['checks']}
c = pg['counts']
assert c['holding-origin-count'] == c['checkout-replay-count'] == ['1|t']
assert c['standard-feed-host-count'] == [
    'company.feed|1|1|1|1|2', 'dept.feed|1|1|1|1|1',
    'group.feed|1|1|1|1|1', 'holding.feed|1|1|1|1|0'
]
assert c['project-feed-race'] == ['archive_after_package_lock|55P03', 'package_after_archive_lock|55P03',
                                  'host_after_archive_lock|55P03','sockit_post_rows_and_host_projection|2|1|archived']
assert len(c['rollout']) == 5 and all(set(row.split('|')[1:]) == {'t'} for row in c['rollout'])
for key in ('scope', 'holding-origin', 'department-provision', 'project-channel', 'verify', 'http-roles'):
    assert c[key] and all(c[key])
print(f'Повтор PG19 соответствует {len(inputs)} входным файлам, двум манифестам и обоим каталогам.')

# The runner is installed once, publication extends it after the read-only admission test.
def card_text(task):
    return (root / next(t['file'] for t in tasks if t['id'] == task)).read_text()

spec = (root / 'specs/packages/SOCKIT.md').read_text()
files = re.findall(r'^\| (CREATE|EDIT) \| `([^`]+)` \|$', spec, re.M)
expected = re.findall(r'^- (CREATE|EDIT) `([^`]+)`', card_text('F5.8'), re.M)
assert len(files) == 15 and Counter(files) == Counter(expected)
for name in ('SocKitBindings.php', 'FeedOwnerTransactionRunner.php'):
    task = card_text('F5.1')
    path = next(path for _, path in files if path.endswith('/' + name))
    assert '- EDIT `' + path + '`' in task
    assert name in task.split('## §3.')[1].split('## §4.')[0] and spec.count(path) >= 2
print('F5.8 и F5.1 согласованы с контрактом SocKit по файлам подключения и повторным изменениям.')


event = load('examples/scope/feed-event-proof.json')
assert event['php'] == '8.6.0' and set(event['results']) == {'company.feed', 'dept.feed', 'group.feed', 'holding.feed'}
assert len({x['active_company'] for x in event['results'].values()}) == 1
for surface, out in event['results'].items():
    company = out['active_company']
    assert company and company != '90000000-0000-7000-8000-000000000001'
    if surface == 'holding.feed':
        assert out['event_scope'] is None and out['event_origin'] == ['account', '90000000-0000-7000-8000-000000000001']
    else:
        assert out['event_scope'] == company and out['event_origin'] == ['company', company]
assert '#event-scope' in card_text('F5.1') and 'flexcrm.company_id' in spec and 'origin_company_id' in spec
for path in ('Repositories/PgFeedEvents.php', 'SocKit/SocKitResourceAuthority.php'):
    full = 'modules/feed/Feed/src/Infrastructure/' + path
    assert full in spec.split('name="runner-profiles"')[1].split('name="scope-frame"')[0]
    assert '- EDIT `' + full + '`' in card_text('F5.1')
assert 'Для scoped publish отказать' not in spec
print('Во всех четырёх примерах сохранена компания. Для холдинга область события пуста, источник — аккаунт.')

