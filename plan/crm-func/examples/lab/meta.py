import concurrent.futures, json,subprocess
from pathlib import Path
def run(item):
 k,v=item
 p=json.loads(Path('node_modules/'+k+'/package.json').read_text())
 times=json.loads(subprocess.check_output(['npm','view',k,'time','--json']))
 return k,dict(version=v,license=p.get('license'),released=times.get(v),latestPublication=max(t for s,t in times.items() if s not in ['created','modified']),vue=p.get('peerDependencies',{}).get('vue'),types=p.get('types') or p.get('typings'))
with concurrent.futures.ThreadPoolExecutor(5) as pool:
 Path('versions.json').write_text(json.dumps(dict(pool.map(run,json.load(open('package.json'))['dependencies'].items())),indent=2)+'\n')
