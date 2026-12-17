"""Проверка карточек, контрактов, графа и охвата без запуска приложения."""

import json
import re
import runpy
import subprocess
import sys
from collections import Counter, defaultdict
from functools import cache
from graphlib import CycleError, TopologicalSorter
from itertools import combinations
from pathlib import Path
from urllib.parse import unquote, urlsplit

ROOT = Path(__file__).resolve().parents[1]
REPO = ROOT.parents[1]
TASK_ID = r"F\d+\.\d+"
CARD_LINK = re.compile(r"\[(" + TASK_ID + r")(?: · [^\]]+)?\]\(([^)]+)\)")
LINK = re.compile(r"\[([^\]]+)\]\(([^)]+)\)")
SEPARATOR = re.compile(r"\|(?:[ :\-]+\|)+")
COMMERZ_PIN = "ac7044d4cdcc866d4e66193e8e21aa86983a30df"
PACKAGE_LABELS = {
    "chatom": "Chatom",
    "vaulter": "Vaulter",
    "vaulter-collaboration": "Vaulter Collaboration",
    "commerz": "Commerz",
    "sockit": "Sockit",
}


def read(path):
    return path.read_text(encoding="utf-8")


def load(path):
    return json.loads(read(path))


def anchor(task_id):
    return task_id.lower().replace(".", "-")


def target(source, href):
    path = unquote(urlsplit(href).path)
    return (source.parent / path).resolve() if path else source.resolve()


def table_rows(path):
    rows = read(path).splitlines()
    for i, row in enumerate(rows):
        if not row.startswith("| ") or i + 1 < len(rows) and SEPARATOR.fullmatch(rows[i + 1]):
            continue
        yield [cell.strip() for cell in row.strip("|").split("|")]


def keys(links):
    return [task_id for task_id, _ in CARD_LINK.findall(links)]


@cache
def blocks(path):
    parts = re.split(r'^<a name="([^"]+)"></a>\s*$', read(path), flags=re.M)
    return dict(zip(parts[1::2], parts[2::2]))


def git(repo, *args):
    return subprocess.check_output(["git", "-C", str(repo), *args], text=True, stderr=subprocess.PIPE).strip()


class Audit:
    def __init__(self):
        self.errors = []

    def require(self, condition, message):
        if not condition:
            self.errors.append(message)
        return bool(condition)

    def equal(self, actual, expected, label):
        if isinstance(actual, set) and isinstance(expected, set) and actual != expected:
            self.errors.append(f"{label}: нет {sorted(expected - actual)}, лишние {sorted(actual - expected)}")
        else:
            self.require(actual == expected, f"{label}: ожидалось {expected!r}, получено {actual!r}")

    def linked_cards(self, source, line, tasks, expected, label):
        links = CARD_LINK.findall(line)
        self.equal([task_id for task_id, _ in links], expected, label)
        for task_id, href in links:
            if task_id in tasks:
                self.equal(target(source, href), (ROOT / tasks[task_id]["file"]).resolve(), f"{label} → {task_id}")


def package_files(audit, tasks):
    uses = {task["repo"] for task in tasks.values()} - {"flexcrm"}
    manifest = {entry["id"]: entry for entry in load(REPO / "architecture/manifests/private-packages.json")["repositories"]}
    summary = {row[0]: row for row in table_rows(ROOT / "specs/packages/AUDIT.md")
               if len(row) == 3 and row[0] in PACKAGE_LABELS.values()
               and re.fullmatch(r"`[a-f0-9]{40}`", row[1])}
    released = {}
    bases = {}
    for package in sorted(uses):
        if not audit.require(package in PACKAGE_LABELS and package in manifest, f"Непроверенный репозиторий {package}"):
            continue
        path = Path.home() / "projects/packages" / package
        entry = manifest[package]
        audit.equal(Path(entry["local_path"]).expanduser(), path, f"{package} checkout")
        row = summary.get(PACKAGE_LABELS[package], ["", "", ""])
        pin = entry["commit"]
        audit.equal(row[1], f"`{pin}`", f"{package} pin в AUDIT.md")
        if package == "commerz":
            audit.equal(pin, COMMERZ_PIN, "Commerz pin")
        # A workstation branch can lack the published commit. Only read an exact, pinned Git tree.
        if package == "sockit":
            try:
                git(path, "cat-file", "-e", f"{pin}^{{commit}}")
            except (OSError, subprocess.CalledProcessError):
                path = REPO / ".private-vendor" / package
                audit.equal(git(path,"rev-parse","--show-toplevel"),str(path.resolve()),"SocKit Git checkout")
        try:
            audit.equal(git(path, "rev-parse", f"{pin}^{{tree}}"), entry["tree_sha256"], f"{package} дерево pin")
            released[package] = (path, pin, set(git(path, "ls-tree", "-r", "--name-only", pin).splitlines()))
            bases[package] = set(re.findall(r"`([a-f0-9]{40})`", row[2]))
        except (OSError, subprocess.CalledProcessError) as error:
            audit.errors.append(f"{package}: отсутствует checkout или закреплённый объект {pin}: {error}")
    for task_id, task in tasks.items():
        package = task["repo"]
        if package not in released:
            continue
        path, pin, paths = released[package]
        text = read(ROOT / task["file"])
        if package == "commerz":
            audit.require(COMMERZ_PIN in text, f"{task_id}: в карточке не зафиксирована база Commerz")
        candidate = re.search(r"База реализации[^.]*?\bна ([a-f0-9]{40})\b", text)
        if candidate and package != "commerz":
            base = candidate[1]
            if audit.require(base == pin or base in bases[package], f"{task_id}: база {base} отсутствует в AUDIT.md"):
                try:
                    git(path, "merge-base", "--is-ancestor", pin, base)
                    paths = set(git(path, "ls-tree", "-r", "--name-only", base).splitlines())
                except subprocess.CalledProcessError:
                    audit.errors.append(f"{task_id}: база {base} отсутствует или не содержит pin {pin}")
        yield task_id, paths


def check_graph(audit, tasks):
    graph = {task_id: set(task["after"]) for task_id, task in tasks.items()}
    for task_id, deps in graph.items():
        audit.equal(len(deps), len(tasks[task_id]["after"]), f"{task_id} повтор входа")
        audit.equal(deps - tasks.keys(), set(), f"{task_id} неизвестные входы")
    if any(deps - tasks.keys() for deps in graph.values()):
        return None
    try:
        ordered = tuple(TopologicalSorter(graph).static_order())
    except CycleError as error:
        audit.errors.append(f"Цикл входов: {error.args[-1]}")
        return None

    ancestors, waves = {}, {}
    for task_id in ordered:
        deps = graph[task_id]
        ancestors[task_id] = deps.union(*(ancestors[dep] for dep in deps))
        waves[task_id] = 1 + max((waves[dep] for dep in deps), default=0)
    audit.equal(ancestors["F10.3"], set(tasks) - {"F10.3"}, "F10.3 транзитивные входы")
    critical = {
        "F4.3": {"F2.4", "F3.3", "F3.4", "F3.6", "F4.2"},
        "F1.7": {"F1.5", "F1.6", "F1.8", "F1.12"},
        "F7.9": {"F7.8"},
        "F5.8": {"F5.7", "F1.7"},
        "F2.2": {"F5.8"},
        "F5.1": {"F2.2", "F5.8"},
        "F8.2": {"F8.5"},
        "F9.2": {"F9.5"},
        "F9.4": {"F9.2", "F9.3"},
    }
    for task_id, deps in critical.items():
        audit.equal(deps - ancestors[task_id], set(), f"{task_id} обязательные транзитивные входы")
    for task_id, unrelated in (("F6.1", "F5.3"), ("F7.2", "F7.1"), ("F8.1", "F7.4")):
        audit.require(unrelated not in ancestors[task_id], f"{task_id} излишне зависит от {unrelated}")
    return ordered, ancestors, waves


def check_started_card(audit, task, entry):
    """Сверяем CREATE с деревом до начала карточки, даже если результат уже в HEAD."""
    task_id = task["id"]
    base = entry.get("base", "")
    accepted = entry.get("state") == "accepted"
    commit = entry.get("commit", "") if accepted else "HEAD"
    if not audit.require(entry.get("state") in ("active", "blocked", "accepted")
                         and isinstance(base, str) and re.fullmatch("[0-9a-f]{40}", base)
                         and (not accepted or isinstance(commit, str) and re.fullmatch("[0-9a-f]{40}", commit)),
                         f"{task_id} неверная запись progress.json"):
        return set()
    allowed = {item["path"] for item in task["writeSet"]}
    creates = {item["path"] for item in task["writeSet"] if item["mode"] == "CREATE"}
    try:
        git(REPO, "merge-base", "--is-ancestor", base, commit + "^" if accepted else "HEAD")
        existing = set(git(REPO, "ls-tree", "--name-only", base, "--", *creates).splitlines()) if creates else set()
        if accepted:
            git(REPO, "merge-base", "--is-ancestor", commit, "HEAD")
            changes = git(REPO, "diff", "--name-status", "--no-renames", commit + "^", commit)
            status = {path: mode for mode, path in (line.split("\t", 1) for line in changes.splitlines())}
            audit.require(status and status.keys() <= allowed,
                          f"{task_id} пустой коммит или выход за §2: {sorted(status.keys() - allowed)}")
            for path in creates:
                audit.require(status.get(path) == "A" and (REPO / path).is_file(),
                              f"{task_id} не подтверждён CREATE: {path}")
        return creates - existing
    except (OSError, subprocess.CalledProcessError) as error:
        audit.errors.append(f"{task_id} не удалось проверить историю карточки: {error}")
        return set()


def check_writes_and_merge(audit, tasks, ordered, ancestors, waves):
    git_paths = dict(package_files(audit, tasks))
    journal = load(ROOT / "progress.json")
    planned = {(task["repo"], item["path"]) for task in tasks.values()
               for item in task["writeSet"] if item["mode"] == "CREATE"}
    creators = {}
    paths_by_card = {}
    for task_id in ordered:
        task = tasks[task_id]
        started = task["repo"] == "flexcrm" and task_id in journal
        fresh = check_started_card(audit, task, journal[task_id]) if started else set()
        files = paths_by_card.setdefault(task_id, set())
        for item in task["writeSet"]:
            mode, path = item["mode"], item["path"]
            key = (task["repo"], path)
            audit.require(key not in files, f"{task_id} повтор §2: {path}")
            files.add(key)
            relative = Path(path)
            if not audit.require(not relative.is_absolute() and ".." not in relative.parts and path != "",
                                 f"{task_id} путь §2 вне репозитория: {path}"):
                continue
            if key[0] == "flexcrm":
                exists = (REPO / relative).is_file()
            elif task_id in git_paths:
                exists = path in git_paths[task_id]
            else:
                continue
            if mode == "CREATE":
                audit.require(path in fresh if started else not exists,
                              f"{task_id} CREATE уже существующего файла: {key}")
                audit.require(key not in creators, f"{task_id} повтор CREATE после {creators.get(key)}: {key}")
                creators[key] = task_id
            elif mode == "EDIT":
                audit.require(creators.get(key) in ancestors[task_id] if key in planned else exists,
                              f"{task_id} EDIT без исходного файла или входа CREATE: {key}")
            else:
                audit.errors.append(f"{task_id} неожиданный режим §2: {item}")

    merge_order = runpy.run_path(str(ROOT / "progress.py"))["merge_order"]
    merge = merge_order(tasks, waves)
    by_path = defaultdict(list)
    by_wave = defaultdict(list)
    for task_id in merge:
        by_wave[waves[task_id]].append(task_id)
        for repo, path in paths_by_card[task_id]:
            by_path[f"{repo}/{path}"].append(task_id)
    collisions = {path: ids for path, ids in by_path.items()
                  if any(a not in ancestors[b] for a, b in combinations(ids, 2))}
    dag = ROOT / "phases/DAG.md"
    recorded_waves, recorded_collisions = {}, {}
    for row in table_rows(dag):
        if row[0].isdigit():
            wave = int(row[0])
            audit.require(wave not in recorded_waves, f"DAG повтор волны {wave}")
            recorded_waves[wave] = keys(row[1])
            audit.linked_cards(dag, row[1], tasks, by_wave.get(wave, []), f"DAG волна {wave}")
            groups = [part.split(", ") for part in row[2].split(" / ")]
            audit.equal(Counter(card for group in groups for card in group), Counter(by_wave.get(wave, [])),
                        f"DAG независимые группы волны {wave}")
            for group in groups:
                for a, b in combinations(group, 2):
                    audit.equal(paths_by_card.get(a, set()) & paths_by_card.get(b, set()), set(),
                                f"DAG волна {wave} пересечение {a} и {b}")
        elif row[0].startswith("`"):
            path = row[0].strip("`")
            audit.require(path not in recorded_collisions, f"DAG повтор пути {path}")
            recorded_collisions[path] = keys(row[1])
            audit.linked_cards(dag, row[1], tasks, collisions.get(path, []), f"DAG {path}")
    audit.equal(set(recorded_waves), set(by_wave), "DAG перечень волн")
    audit.equal(set(recorded_collisions), set(collisions), "DAG пересекающиеся пути")
    return len(collisions)


def check_contracts(audit, tasks):
    expected = defaultdict(list)
    seen = set()
    for file in sorted((ROOT / "specs/api").glob("F*.md")):
        examples = load(ROOT / f"examples/contracts/{file.stem}.json")["examples"]
        fixtures = {item["operationId"]: item for item in examples}
        audit.equal(len(fixtures), len(examples), f"{file.name} уникальность JSON operationId")
        for row in table_rows(file):
            if not re.match(r"\[?F\d", row[0]):
                continue
            operation = re.findall(r"`([^`]+)`", row[1])
            if not audit.require(len(operation) >= 2, f"{file.name} нет пути или ID операции: {row[1]}"):
                continue
            route, operation_id = operation[0], operation[-1]
            audit.require(operation_id not in seen, f"{file.name} дубликат {operation_id}")
            seen.add(operation_id)
            owners = keys(row[0])
            if not owners:
                owners = re.findall(TASK_ID, row[0])
            for owner in dict.fromkeys(owners):
                audit.require(owner in tasks, f"{file.name} неизвестная карточка {owner}")
                expected[owner].append(operation_id)
            status = row[0].rsplit(" · ", 1)[-1]
            fixture = fixtures.pop(operation_id, None)
            if fixture is None:
                audit.equal(status, "Б", f"{file.name} {operation_id} без JSON-примера")
                continue
            label = f"{file.name} {operation_id}"
            audit.equal(status, fixture["status"], f"{label} статус примера")
            audit.equal(route, f"{fixture['method']} {fixture['path']}", f"{label} маршрут примера")
            request = fixture.get("request", fixture.get("requestDelta", {}))
            audit.equal(set(request.get("pathParams", {})), set(re.findall(r"{([^}]+)}", fixture["path"])),
                        f"{label} параметры маршрута")
            audit.equal({entry["id"] for entry in fixture["cards"]}, set(owners), f"{label} карточки примера")
            for entry in fixture["cards"]:
                if entry["id"] in tasks:
                    audit.equal(entry["file"], tasks[entry["id"]]["file"], f"{label} файл {entry['id']}")
            audit.require(bool(fixture.get("negativeExamples")), f"{label} отсутствует отрицательный пример")
        audit.equal(set(fixtures), set(), f"{file.name} JSON-примеры без API")
    for task_id, task in tasks.items():
        audit.equal(task["operations"], expected[task_id], f"{task_id} операции в tasks.json")
    return len(seen)


def check_sections(audit, task, tasks, successors, migration_ids, atlas):
    task_id = task["id"]
    marker = anchor(task_id)
    tag = f"F{task['phase']:02}"
    path = ROOT / task["file"]
    text = read(path)
    audit.equal(text.splitlines()[0], f"# {task_id} · {task['title']}", f"{task_id} заголовок")
    parts = re.split(r"^## §(\d)\.[^\n]*\n", text, flags=re.M)
    if not audit.require(parts[1::2] == list("0123456"), f"{task_id} нужны упорядоченные §0–6"):
        return
    sections = parts[2::2]
    first = re.search(r"^После (.*?)\. Следом (.*?)\.$", sections[0], re.M)
    if first:
        audit.linked_cards(path, first[1], tasks, task["after"], f"{task_id} §0 входы")
        audit.linked_cards(path, first[2], tasks, successors[task_id], f"{task_id} §0 потребители")
    else:
        audit.require(not task["after"] and "Следом " in sections[0], f"{task_id} §0 порядок")
        audit.linked_cards(path, sections[0].split("Следом ", 1)[-1], tasks,
                          successors[task_id], f"{task_id} §0 потребители")
    for key in ("example", "reference"):
        href = urlsplit(task[key])
        audit.require(bool(href.path) and (ROOT / unquote(href.path)).is_file(),
                      f"{task_id} {key} файл отсутствует: {task[key]}")
        audit.require((ROOT / unquote(href.path)).resolve() in
                      {target(path, ref) for _, ref in LINK.findall(sections[1])},
                      f"{task_id} §1 не ссылается на tasks.json {key}: {task[key]}")
    for title, href in LINK.findall(sections[1]):
        if not urlsplit(href).scheme:
            audit.require(target(path, href).is_file(), f"{task_id} §1 отсутствует {title}: {href}")
    audit.require(bool(re.search(r"^- \[", sections[1], re.M)), f"{task_id} §1 нет прикладного источника")
    actual_sources = []
    for label, href in LINK.findall(sections[1]):
        if label.startswith("№") and label[1:].isdigit():
            source = target(path, href).relative_to(REPO).as_posix()
            actual_sources.append(source)
            audit.equal(migration_ids.get(int(label[1:])), source, f"{task_id} миграция {label}")
    audit.equal(Counter(actual_sources), Counter(task["migrationSources"]), f"{task_id} migrationSources")
    write_set = [{"mode": mode, "path": file} for mode, file in
                 re.findall(r"^- (EDIT|CREATE) `([^`]+)`$", sections[2], re.M)]
    audit.require(bool(write_set), f"{task_id} пустой §2")
    audit.equal(write_set, task["writeSet"], f"{task_id} §2 и tasks.json")
    if task["repo"] != "flexcrm":
        audit.require(f"`~/projects/packages/{task['repo']}`" in sections[2], f"{task_id} §2 репозиторий пакета")
    audit.require('<a name="accept"></a>' in sections[4] and sections[5].strip(),
                  f"{task_id} отсутствует приёмка")
    trace_path = ROOT / f"specs/trace/{tag}.md"
    trace = blocks(trace_path).get(marker, "")
    if audit.require(bool(trace), f"{task_id} отсутствует в {trace_path.name}"):
        inputs = next((line for line in trace.splitlines() if line.startswith("Входы ·")), "")
        audit.linked_cards(trace_path, inputs, tasks, task["after"], f"{task_id} входы trace")
        traced = re.findall(r"^\| \[[^\n]*?`([^`]+)`\]\(\.\./api/", trace, re.M)
        audit.equal(traced, task["operations"], f"{task_id} операции trace")
        changes = next((line for line in trace.splitlines() if line.startswith("Изменения схемы — ")), "")
        audit.equal(re.findall(r"`([^`]+)`", changes), task["ddl"], f"{task_id} DDL trace")
        migration_files = re.findall(r"^- `([^\n]*?/database/migrations/[^\n]*?)`$", trace, re.M)
        planned_migrations = [item["path"] for item in task["writeSet"] if "/database/migrations/" in item["path"]]
        audit.equal(migration_files, planned_migrations if task["ddl"] else [], f"{task_id} миграции trace")
    frames = []
    for group, number in re.findall(r"Bitrix24/index.html#([\w-]+)/(\d+)", sections[1]):
        pos = int(number) - 1
        if audit.require(group in atlas and 0 <= pos < len(atlas[group]["frames"]),
                         f"{task_id} неизвестный кадр {group}/{number}"):
            frames.append(atlas[group]["frames"][pos][0])
    audit.equal(frames, task["screens"], f"{task_id} кадры §1")
    check_steps(audit, path, task, sections[3], trace_path)


def check_steps(audit, path, task, section, trace_path):
    task_id = task["id"]
    marker = anchor(task_id)
    tag = f"F{task['phase']:02}"
    steps = re.findall(r"^(\d+)\. (\S[^\n]*)\n([^\n]*)", section, re.M)
    audit.equal([int(index) for index, _, _ in steps], list(range(1, task["steps"] + 1)), f"{task_id} шаги §3")
    audit.equal(len(task["stepOperations"]), task["steps"], f"{task_id} длина stepOperations")
    audit.equal(set().union(*map(set, task["stepOperations"])), set(task["operations"]), f"{task_id} охват операций шагами")
    for i, ((_, _, link_line), operations) in enumerate(zip(steps, task["stepOperations"]), start=1):
        label = f"{task_id} §3 шаг {i}"
        pairs = LINK.findall(link_line)
        refs = {title.split(" · ", 1)[0]: href for title, href in pairs}
        for title, href in pairs:
            audit.require(target(path, href).is_file(), f"{label} отсутствует {title}: {href}")
        spec = refs.get(f"Шаг {i}")
        audit.require(bool(spec) and target(path, spec).is_relative_to(ROOT / "specs"), f"{label} спецификация")
        flow = refs.get("вход и результат", "")
        audit.equal((target(path, flow), urlsplit(flow).fragment), (trace_path, marker), f"{label} вход и результат")
        audit.equal(refs.get("проверка"), "#accept", f"{label} приёмка")
        audit.equal(len(operations), len(set(operations)), f"{label} повтор ID операции")
        example = refs.get("пример", "")
        if operations:
            records_file = ROOT / f"examples/records/{tag}.md"
            step_fragment = f"{marker}-s{i}"
            audit.equal((target(path, example), urlsplit(example).fragment), (records_file, step_fragment), f"{label} ссылка на примеры операций")
            if records_file.is_file():
                records = blocks(records_file)
                step = records.get(step_fragment, "")
                used = re.findall(r"^- \[([^\]]+)\]\(#(op-\d+)\)", step, re.M)
                audit.equal([op for op, _ in used], operations, f"{label} stepOperations и запись шага")
                for op, ref in used:
                    audit.require(bool(re.search(r"^## " + re.escape(op) + r"$", records.get(ref, ""), re.M)),
                                  f"{label} неверная ссылка {op} → {ref}")
        else:
            audit.require(bool(example) and target(path, example).is_relative_to(ROOT / "examples"),
                          f"{label} прикладной пример")
        if task["ddl"]:
            migration = next((href for title, href in pairs if title.startswith("Миграция ")), "")
            ddl_file = ROOT / "examples/records/migrations.md"
            audit.equal((target(path, migration), urlsplit(migration).fragment), (ddl_file, marker), f"{label} DDL")
            if ddl_file.is_file():
                audit.require(marker in blocks(ddl_file), f"{label} блок миграции отсутствует")
            audit.equal(target(path, refs.get("RLS", "")), ROOT / "examples/db/policies.sql", f"{label} RLS")
        else:
            audit.require(any(title in {"схема", "токены"} or title.startswith("миграция ") for title, _ in pairs),
                          f"{label} схема данных")


def check_coverage(audit, tasks, atlas):
    source_ids = set(re.findall(r"^\| ([A-E]\d) ", read(REPO / "Bitrix24/flex/PLAN.md"), re.M))
    audit.equal(len(source_ids), 20, "исходные работы")
    audit.equal({source for task in tasks.values() for source in task["source"]} - {"Q"}, source_ids, "охват исходных работ")
    overview = ROOT / "specs/COVERAGE.md"
    expected = source_ids | {"Q"}
    rows = [row for row in table_rows(overview) if len(row) == 3 and row[0] in expected]
    audit.equal(Counter(row[0] for row in rows), Counter({key: 1 for key in expected}), "сводная матрица")
    for key, _, links in rows:
        mapped = [task_id for task_id, task in tasks.items() if key in task["source"]]
        audit.linked_cards(overview, links, tasks, mapped, f"сводная матрица {key}")
    for task_id, task in tasks.items():
        audit.require("`" + " ".join(task["source"]) + "`" in read(ROOT / task['file']).split('## §1.')[0],
                      f"{task_id} исходные работы в §0")
    screens = {file.stem for file in (REPO / "Bitrix24/screens").glob("*.webp")}
    audit.equal(len(screens), 118, "изображения WEBP")
    audit.equal({frame[0] for group in atlas.values() for frame in group.get("frames", [])}, screens, "атлас кадров")
    audit.equal({screen for task in tasks.values() for screen in task["screens"]}, screens, "охват кадров карточками")
    audit.equal({filename.stem for filename in (REPO / "Bitrix24/research").glob("*.md")},
                {screen.split("-")[0] for screen in screens}, "источники атласа")
    frames = ROOT / "specs/coverage/frames.md"
    mapped_screens = re.findall(r"/screens/([^#/\s]+)\.webp\)", read(frames))
    audit.equal(Counter(mapped_screens), Counter({screen: 1 for screen in screens}), "матрица кадров")
    flows = [flow for file in (ROOT / "specs/flows").glob("*.md")
             for flow in re.findall(r"^## (F\d\d)\.", read(file), re.M)]
    audit.equal(Counter(flows), Counter(f"F{i:02}" for i in range(1, 16)), "сквозные сценарии")
    status_counts = Counter()
    mixed = 0
    count = 0
    for path in sorted((ROOT / "specs/coverage").glob("actions-*.md")):
        for i, row in enumerate(table_rows(path), 1):
            count += 1
            if not audit.require(len(row) == 3 and all(row), f"{path.name} строка {i} неполная"):
                continue
            label = f"{path.name} строка {i}"
            status = re.match(r"^(План|Отложить|Рекомендация)\b", row[1])
            if audit.require(status, f"{label} нет статуса"):
                status_counts[status[1]] += 1
                mixed += int(status[1] == "План" and "Отложить" in row[1])
            refs = CARD_LINK.findall(row[1])
            cards = {card for card, href in refs if urlsplit(href).path.endswith(f"/{card}.md")}
            traces = {card for card, href in refs if urlsplit(href).fragment == anchor(card) and "/trace/" in href}
            audit.require(bool(cards), f"{label} не называет карточку")
            audit.equal(cards - tasks.keys(), set(), f"{label} карточки")
            audit.equal(traces, cards, f"{label} ссылки в trace")
            source_roots = (REPO / "Bitrix24", ROOT / "specs")
            audit.require(any(target(path, href).is_file() and
                              any(target(path, href).is_relative_to(root) for root in source_roots)
                              for _, href in LINK.findall(row[0])), f"{label} нет прикладного источника")
    audit.equal(count, 200, "матрица действий")
    audit.equal(status_counts, Counter({"План": 172, "Отложить": 18, "Рекомендация": 10}),
                "сводка статусов в coverage/actions.md")
    audit.equal(mixed, 3, "плановые строки с отложенной частью")


def check_ddl(audit, tasks):
    db = ROOT / "examples/db"
    sources = {}
    pending = [db / "expand.sql"]
    while pending:
        path = pending.pop()
        if path in sources:
            continue
        if not audit.require(path.is_relative_to(db) and path.is_file(), f"DDL отсутствует: {path}"):
            continue
        sources[path] = read(path)
        pending.extend((path.parent / ref).resolve() for ref in
                       re.findall(r"^\s*\\ir\s+([^\s]+)", sources[path], re.M))
    audit.require(db / "crm-intents.sql" in sources, "expand.sql не включает crm-intents.sql")
    extra = ROOT / "examples/contracts/order-return.sql"
    sources[extra] = read(extra)
    sql = "\n".join(sources.values())
    tables = re.findall(r"^CREATE TABLE\s+([a-z_][a-z_0-9]*\.[a-z_][a-z_0-9]*)", sql, re.M)
    audit.equal(len(tables), 33, "CREATE TABLE")
    audit.equal(len(set(tables)), len(tables), "уникальность новых таблиц")
    ddl = {name for task in tasks.values() for name in task["ddl"]}
    audit.equal(set(tables) - ddl, set(), "новые таблицы без карточки")
    known = set(re.findall(r"^(?:CREATE (?:TABLE|VIEW|FUNCTION)|ALTER TABLE)\s+([a-z_][a-z_0-9]*\.[a-z_][a-z_0-9]*)",
                           sql, re.M))
    audit.equal(ddl - known - {"org.company_members"}, set(), "DDL карточек без фрагмента")
    dictionary = read(ROOT / "specs/data/tables.md")
    names = set(re.findall(r"^(?:\| )?`([a-z_][a-z_0-9]*\.[a-z_][a-z_0-9]*)`", dictionary, re.M))
    audit.equal(set(tables) - names, set(), "новые таблицы без описания")
    record_path = ROOT / "examples/records/migrations.md"
    snippets = re.compile(r'^\*\*`([^`]+)`\*\* · \[[^\]]+\]\(([^)]+)\) · строки (\d+)–(\d+)\n\n```sql\n(.*?)\n```$',
                          re.M | re.S)
    for task_id, task in tasks.items():
        if not task["ddl"]:
            continue
        expected = set(task["ddl"]) - {"org.company_members"}
        if task_id == "F3.4":
            # The replacement CHECK is part of the result_files block, after F2.4.
            expected.discard("tasks.result_attempts")
        rendered = snippets.findall(blocks(record_path).get(anchor(task_id), ""))
        audit.equal(Counter(name for name, *_ in rendered), Counter({name: 1 for name in expected}),
                    f"{task_id} выписки DDL")
        for name, href, start, end, quote in rendered:
            path = target(record_path, href)
            source = sources.get(path)
            if not audit.require(source is not None, f"{task_id} DDL {name} вне expand.sql: {href}"):
                continue
            lines = source.splitlines()
            first, last = int(start), int(end)
            audit.require(1 <= first <= last <= len(lines) and quote.splitlines() == lines[first - 1:last],
                          f"{task_id} устаревшая выписка {name} из {href}, строки {start}–{end}")


def check_replays(audit):
    examples = load(ROOT / "examples/contracts/operations.json")["examples"]
    cases = {item.get("command", item.get("event", item.get("view"))): item for item in examples}
    audit.equal(len(examples), 6, "сквозные примеры операций")
    audit.equal(len(cases), len(examples), "уникальность сквозных примеров")
    submit = cases["Tasks.RecordResult"]
    event = cases["task.result.submitted"]
    evidence = cases["DocumentTemplates.RecordSigningEvidence"]
    transition = cases["Workflows.AdvanceSigningParty"]
    audit.equal(event["operation_id"], submit["operation_id"], "событие сохраняет ID сдачи")
    audit.equal(event["attempt_no"], submit["expected"]["first"]["attempt_no"], "событие сохраняет номер попытки")
    audit.equal(transition["evidence_ref"], evidence["expected"]["evidence_ref"], "ссылка на квитанцию Files")
    audit.equal(transition["digest"], evidence["digest"], "digest доказательства у обеих сторон")
    audit.equal(evidence["expected"]["party_write_count"], 0, "Files не меняет сторону Workflows")


def main():
    audit = Audit()
    entries = load(ROOT / "phases/tasks.json")
    tasks = {task["id"]: task for task in entries}
    audit.equal(len(entries), 64, "число карточек")
    audit.equal(len(tasks), len(entries), "уникальность ID")
    audit.equal(sum(task["steps"] for task in entries), 195, "число шагов")
    phases = list((ROOT / "phases").glob("*/PHASE.md"))
    audit.equal({task["phase"] for task in entries}, set(range(11)), "номера фаз")
    audit.equal(len(phases), 11, "число сводок фаз")
    counts = Counter(task["phase"] for task in entries)
    summary = read(ROOT / "README.md")
    title = f"{len(phases)} фаз, {len(tasks)} карточки, {sum(t['steps'] for t in entries)} шагов"
    audit.require(title in summary, "README заголовок")
    for p in phases:
        phase = int(p.parent.name.split('-')[1])
        row = next((r for r in table_rows(ROOT/'README.md') if str(p.relative_to(ROOT)) in r[0]), None)
        audit.require(row and row[-1] == str(counts[phase]), f"{phase} счётчик карточек в README")
    runner = load(ROOT / "examples/packages/sockit-runner.json")
    audit.equal(runner["baseline"], next(t["commit"] for t in load(REPO / "architecture/manifests/private-packages.json")["repositories"] if t["id"] == "sockit"), "SocKit SHA")
    audit.require(set(runner["tasks"]) <= tasks.keys(), "SocKit задачи")
    audit.equal(runner["expected"]["invariant"], dict(before=0,local=1,after=0,remote=0,lazyResults=0,admissionAtDepthOne=0), "SocKit транзакции")
    audit.equal({ROOT / task["file"] for task in entries}, set((ROOT / "phases").glob("*/F*.md")), "файлы карточек")
    successors = {task_id: [other for other in tasks if task_id in tasks[other]["after"]] for task_id in tasks}
    manifest = load(REPO / "architecture/manifests/tenant-migrations.json")["migrations"]
    migration_ids = {row["seq"]: row["path"] for row in manifest}
    atlas = json.loads(re.search(r'id="data"[^>]*>(.+?)</script>', read(REPO / "Bitrix24/index.html"), re.S)[1])

    graph = check_graph(audit, tasks)
    collisions = check_writes_and_merge(audit, tasks, *graph) if graph else 0
    check_coverage(audit, tasks, atlas)
    check_ddl(audit, tasks)
    check_replays(audit)
    operations = check_contracts(audit, tasks)

    for path in [*phases, ROOT / "phases/README.md"]:
        registered = defaultdict(list)
        for row in table_rows(path):
            found = CARD_LINK.match(row[0])
            if found:
                registered[found[1]].append(row)
        task_ids = set(tasks) if path.name == "README.md" else {task_id for task_id, task in tasks.items()
                                                               if (ROOT / task["file"]).parent == path.parent}
        audit.equal(set(registered), task_ids, f"{path.relative_to(ROOT)} перечень карточек")
        for task_id in task_ids & registered.keys():
            rows = registered[task_id]
            audit.equal(len(rows), 1, f"{path.parent.name} повтор {task_id}")
            row = rows[0]
            dependencies = row[2] if path.name == "README.md" else row[1]
            audit.linked_cards(path, row[0], tasks, [task_id], f"{path.parent.name} ссылка {task_id}")
            audit.linked_cards(path, dependencies, tasks, tasks[task_id]["after"], f"{path.parent.name} входы {task_id}")
    for task in entries:
        path = ROOT / task["file"]
        if not path.is_file():
            continue
        check_sections(audit, task, tasks, successors, migration_ids, atlas)
        command = [str(REPO / "tools/bin/plan-check"), f"--card={path.relative_to(REPO)}"]
        attempt = subprocess.run(command, cwd=REPO, capture_output=True, text=True, check=False)
        if audit.require(attempt.returncode == 0, f"{task['id']} plan-check: {(attempt.stderr or attempt.stdout).strip()}"):
            receipt = json.loads(attempt.stdout)
            audit.require(receipt.get("passed") is True and receipt.get("task_cards") == 1, f"{task['id']} неверная квитанция plan-check")
    if audit.errors:
        for error in audit.errors:
            print(f"Ошибка: {error}", file=sys.stderr)
        return 1
    print(f"OK · 11 фаз · 64 карточки · 195 шагов · {operations} операций · {collisions} пересечений · "
          "33 таблицы · 15 сценариев · 200 действий · 118 кадров")
    return 0


if __name__ == "__main__":
    sys.exit(main())
