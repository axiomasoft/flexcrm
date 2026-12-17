"""Статическая модель существующих location для маршрутов из route:list без HTTP."""
from pathlib import Path
import json
import re
from collections import Counter

root = Path(__file__).resolve().parent
repo = root.parents[2]
snapshot = json.loads((root / 'contracts/route-list.json').read_text())['routes']


def locations(path):
    rules = []
    for mode, pattern, body in re.findall(r'location\s+(?:(=|\^~)\s+)?(/\S*)\s*\{([^}]+)}', (repo / path).read_text()):
        server = re.search(r'([a-z]+)-http:8080|(?<!-)frontend:8080', body)
        if server:
            rules.append((mode == '=', pattern, server[1] or 'frontend'))
    return rules


def actual(rules, path):
    return max(((exact, len(prefix), server) for exact, prefix, server in rules
                if path == prefix or (not exact and path.startswith(prefix))), default=(False, 0, 'unmapped'))[2]


def target(path):
    if path == '/api/v1/auth/switch-role' or path.startswith('/api/v1/auth/tokens/'):
        return 'crm'
    if path.startswith('/api/vaulter/v1/'):
        return 'files'
    if not path.startswith('/api/v1/'):
        return 'ai' if path.startswith(('/api/.well-known/', '/api/mcp')) else None
    segment = path.split('/')[3]
    for owner, names in {'central':'auth identity storefront', 'messenger':'comms discussions notifications realtime',
            'files':'docs files drives sheets templates', 'feed':'audit erasure feed groups polls webhooks',
            'ai':'ai confirmations runs'}.items():
        if segment in names.split():
            return owner
    return 'crm'


if __name__ == '__main__':
    rows, aliases = [], []
    for owner, routes in snapshot.items():
        if owner == 'crm-local':
            continue
        for route in routes:
            path = '/' + route['uri']
            if not path.startswith('/api/'):
                continue
            row = dict(cell=owner, path=path, method=route['method'], name=route['name'])
            if target(path) != owner:
                aliases.append(row)
            else:
                rows.append(row)
    assert len(aliases) == 6 and all('/auth/' in row['path'] for row in aliases), aliases
    output = dict(source='contracts/route-list.json', inactive_for_tenant=aliases, compared=len(rows), profiles={})
    for config in ('docker/dev/edge-nginx.conf','compose.prod.yaml'):
        rules = locations(config)
        assert rules
        delta = [dict(r, actual=actual(rules, r['path'])) for r in rows if actual(rules,r['path'])!=r['cell']]
        output['profiles'][config] = dict(differences=len(delta), byOwner=dict(Counter(r['cell'] for r in delta)), rows=delta)
        print(config, len(rows), len(delta), output['profiles'][config]['byOwner'])
    (root/'contracts/edge-drift.json').write_text(json.dumps(output,indent=2,ensure_ascii=False)+'\n')
