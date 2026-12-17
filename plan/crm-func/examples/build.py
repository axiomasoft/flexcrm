"""Сборка локальной книги из Markdown и схем. Запускать из любой директории."""
from pathlib import Path
from markdown_it import MarkdownIt
from urllib.parse import unquote
from functools import cache
import html, json, os, re, subprocess

here = Path(__file__).resolve().parent
root = here.parent
fixtures = json.loads((here / 'scope/cases.json').read_text())
(here / 'scope/fixtures.js').write_text('// Автоматически из cases.json через examples/build.py.\nconst workspaceFixtures = ' +
        json.dumps(fixtures, ensure_ascii=False, indent=2) + '\n')
md = MarkdownIt("commonmark", {"html": False}).enable("table")
import hashlib
paths = sorted(root.rglob('*.md'))
def key(file):
    return file.relative_to(root).with_suffix('').as_posix()
titles = {key(p):p.read_text().splitlines()[0].lstrip('# ') for p in paths}
seen=set()
nav=[]
def group(title, prefix, *priority):
    entries=[name for name in priority if name in titles]
    if prefix:entries.extend(t for t in titles if t.startswith(prefix) and t not in seen and t not in entries)
    if entries:
        nav.append((title,[(t,titles[t]) for t in entries]))
        seen.update(entries)
phases = sorted((root / 'phases').glob('*/PHASE.md'))
group('План',None,'README','READINESS','phases/README','phases/DAG','specs/DECISIONS','REVIEW','examples/README')
group('Пользовательские пути','specs/flows/','specs/S02-interactions')
group('Исследование','specs/coverage/','specs/COVERAGE')
group('Интерфейс','specs/ui/','specs/S03-ui','specs/PLUGINS','examples/lab/README')
group('Рабочее пространство',None,'specs/SCOPE','specs/S05-access','specs/data/scope','specs/packages/AZGUARD','specs/packages/VAULTER-SCOPE')
group('Модель данных','specs/data/','specs/S01-database','examples/db/README')
group('Примеры по шагам','examples/records/','examples/records/migrations')
group('Контракты','specs/api/','specs/EDGE','specs/ROUTES','specs/S04-operations','specs/api/README')
group('Экосистема','specs/packages/','specs/CHATOM','specs/VAULTER','specs/ECOSYSTEM')
group('Разработка','specs/S','TASK','specs/README')
group('Карта исполнения','specs/trace/')
for phase in phases:
    group(titles[key(phase)],str(phase.parent.relative_to(root))+'/',key(phase))
group('Справочники','examples/')
group('Остальные материалы',None,*sorted(set(titles)-seen))
assert sum(len(v) for _,v in nav)==len(titles)
diagrams=here/'diagrams'
diagrams.mkdir(exist_ok=True)
def digest(source):
    return hashlib.sha256(source.strip().encode()).hexdigest()[:20]
sources={digest(s):s.strip() for p in paths for s in re.findall(r'```mermaid\n(.*?)```',p.read_text(),re.S)}
missing={k:s for k,s in sources.items() if not (diagrams/(k+'.svg')).is_file()}
if missing:
    assert os.getenv('MERMAID_JS'), 'Для новых схем задайте MERMAID_JS, см. examples/README.md'
    subprocess.run(['node',str(here/'diagrams.mjs')],text=True,input=json.dumps(missing),check=True)
def graph(source):
    svg=(diagrams/(digest(source)+'.svg')).read_text()
    view=re.search(r'viewBox="([^"]+)"',svg)[1].split()
    width=max(620,round(float(view[2])))
    return (f'<figure class="scheme" tabindex="0" aria-label="Схема, доступна прокрутка" style="--width:{width}px">'+svg+
            '</figure><details><summary>Исходный текст Mermaid</summary><pre>'+html.escape(source)+'</pre></details>')
screens=json.loads(re.search('id="data"[^>]*>(.+?)</script>', (root.parents[1]/'Bitrix24/index.html').read_text()).group(1))
external_sections=set()
frame_links=set()
@cache
def external_headings(path):
    source=path.read_text()
    headings={re.sub(r'[^\w -]','',s.lower()).replace(' ','-') for s in re.findall(r'^#+ (.+)$',source,re.M)}
    return headings | set(re.findall(r'<a name="([^"]+)"',source))
def filmstrip(m):
    items=[]
    for name,i in re.findall(r'Bitrix24/index.html#(\w+)/(\d+)',m[0]):
        pic,title,note=screens[name]['frames'][int(i)-1]
        assert (root.parents[1]/f"Bitrix24/screens/{pic}.webp").exists()
        items.append(f'<a href="../../Bitrix24/index.html#{name}/{i}" title="{html.escape(note)}"><img loading="lazy" src="../../Bitrix24/screens/{pic}.webp" alt="{html.escape(title)}">{html.escape(title)}</a>')
    assert items
    return '<p><strong>Сохранённые экраны Bitrix24</strong></p><div class="strip">'+''.join(items)+'</div>'
def render(file):
    source=file.read_text()
    def esc(m):
        return m[0].replace('|',r'\|')
    source='\n'.join(re.sub(r'`[^`]+`',esc,row) if row.startswith('|') and r'\|' not in row else row for row in source.splitlines())+'\n'
    def rewrite(m):
        url=html.unescape(m[1])
        if url.startswith(('https:','http:','mailto:')):return m[0]
        if url.startswith('#'):return 'href="#'+key(file)+unquote(url)+'"'
        path,sep,frag=unquote(url).partition('#')
        dest=Path(os.path.abspath(file.parent/path))
        assert dest.exists() or dest==root/"index.html", (file,url)
        if dest.suffix=='.md' and root in dest.parents:
            return 'href="#'+key(dest)+sep+frag+'"'
        if dest.suffix=='.md' and frag:
            assert frag in external_headings(dest), (file,url)
            external_sections.add((dest,frag))
        if dest==root.parents[1]/'Bitrix24/index.html' and frag:
            group,_,index=frag.partition('/')
            assert group in screens and index.isdigit() and 1<=int(index)<=len(screens[group]['frames']), (file,url)
            frame_links.add((group,int(index)))
        if dest==root/'index.html':return 'href="#'+(frag or 'README')+'"'
        return 'href="'+html.escape(os.path.relpath(dest,root)+sep+frag)+'"'
    body=re.sub('href="([^"]+)"',rewrite,md.render(source))
    body=re.sub(r'<p>&lt;a name=&quot;([\w-]+)&quot;&gt;&lt;/a&gt;</p>\s*(<h[234]>)?',lambda m:m[2][:-1]+' id="'+m[1]+'">' if m[2] else '<span id="'+m[1]+'"></span>',body)
    def slug(m):
        tag,title=m.groups()
        plain=html.unescape(re.sub('<[^>]+>','',title)).lower()
        name=re.sub(r'[^\w -]','',plain,flags=re.UNICODE).replace(' ','-')
        return '<h'+tag+' id="'+name+'">'+title+'</h'+tag+'>'
    body=re.sub(r'<h([234])>(.*?)</h\1>',slug,body)
    body=re.sub('<pre><code class="language-mermaid">(.*?)</code></pre>',lambda m:graph(html.unescape(m[1])),body,flags=re.S)
    body=re.sub('<p>Ориентиры на сохранённых страницах .*?</p>',filmstrip,body)
    body=body.replace('<table>', '<div class="scroll"><table>').replace('</table>', '</table></div>')
    return {'title':titles[key(file)],'html':body}
book={key(p):render(p) for p in paths}
assert frame_links=={(group,i+1) for group,info in screens.items() for i in range(len(info.get('frames',[])))}
print(f'Проверены ссылки на заголовки вне книги ({len(external_sections)}) и состояния атласа ({len(frame_links)}).')
for k,doc in book.items():
    for path in re.findall(r'<a href="#([^"]+)"',doc['html']):
        to,_,anchor=path.partition('#')
        assert to in book and (not anchor or f'id="{anchor}"' in book[to]['html']),(k,path)
page=(here/'reader.html').read_text().replace('<!--COUNT-->',str(len(json.loads((root/'phases/tasks.json').read_text()))))
payload=json.dumps(dict(nav=nav,docs=book),ensure_ascii=False,separators=(',',':')).replace('</','<\\/')
(root/'index.html').write_text(page.replace('<!--CATALOG-->',payload))
print(len(book),'страниц')

