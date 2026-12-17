"""Очередь карточек CRM. Только координатор меняет журнал в основном checkout."""

import argparse
import fcntl
import hashlib
import json
import os
from graphlib import TopologicalSorter
from pathlib import Path
import re
import subprocess
import sys
import tempfile


PLAN = Path(__file__).resolve().parent
ROOT = PLAN.parents[1]
JOURNAL = PLAN / "progress.json"


def require(condition, message):
    if not condition:
        raise ValueError(message)


def merge_order(tasks, waves):
    """Фаза учитывает самый ранний результат, которому нужна карточка."""
    priorities = {key: task["phase"] for key, task in tasks.items()}
    for key in sorted(tasks, key=waves.__getitem__, reverse=True):
        for predecessor in tasks[key]["after"]:
            priorities[predecessor] = min(priorities[predecessor], priorities[key])
    return sorted(tasks, key=lambda key: (priorities[key], waves[key]))


def load_plan():
    rows = json.loads((PLAN / "phases/tasks.json").read_text())
    tasks = {row["id"]: row for row in rows}
    require(len(tasks) == len(rows) and tasks, "Пустой реестр или повтор ID")
    graph = {key: task["after"] for key, task in tasks.items()}
    waves = {}
    for key in TopologicalSorter(graph).static_order():
        require(key in tasks, f"Неизвестная зависимость {key}")
        waves[key] = 1 + max((waves[parent] for parent in graph[key]), default=0)

    # При совпадении фазы потребителя и волны порядок tasks.json сохраняется.
    # Общие пути ограничивают слияние, а не подготовку в отдельном worktree.
    previous = {}
    ordered = {}
    for key in merge_order(tasks, waves):
        task = tasks[key]
        executor = task["executor"]
        require(executor["model"] in ("gpt-6.2-sol", "gpt-6.3-astra") and
                executor["reasoning_effort"] in ("medium", "high", "xhigh"),
                f"{key}: проверьте назначение исполнителя")
        task["wave"] = waves[key]
        task["merge_after"] = set(task.get("integrationAfter", []))
        require(task["merge_after"] <= tasks.keys() - {key}, f"{key}: неизвестный вход интеграции")
        for item in task["writeSet"]:
            path = (task["repo"], item["path"])
            if path in previous:
                task["merge_after"].add(previous[path])
            previous[path] = key
        ordered[key] = task
    tuple(TopologicalSorter({key: set(task["after"]) | task["merge_after"] for key, task in ordered.items()}).static_order())
    return ordered


def repository(task):
    if task["repo"] == "flexcrm":
        return ROOT
    return Path.home() / "projects/packages" / task["repo"]


def git(repo, *args):
    return subprocess.check_output(["git", "-C", repo, *args], text=True).strip()


def accepted_ids(tasks, journal):
    accepted = set()
    for key, entry in journal.items():
        require(key in tasks, f"Неизвестная карточка {key}")
        require(entry["state"] in ("active", "blocked", "accepted"), f"{key}: статус")
        if entry["state"] == "accepted":
            require(key in entry["review_group"] and re.fullmatch("[0-9a-f]{40}", entry["commit"]) and
                    re.fullmatch("[0-9a-f]{64}", entry["sha256"]) and entry["review"].strip(),
                    f"{key}: неполная запись приёмки")
            if tasks[key]["repo"] == "flexcrm":
                git(ROOT, "merge-base", "--is-ancestor", entry["commit"], "HEAD")
            accepted.add(key)
    for key in journal:
        missing = set(tasks[key]["after"]) - accepted
        if key in accepted:
            missing.update(tasks[key]["merge_after"] - accepted)
        require(not missing, f"{key}: пропущены входы {sorted(missing)}")
    return accepted


def assignment(task):
    executor = task["executor"]
    return (f"Волна {task['wave']} · {task['id']} · §3, шаги 1–{task['steps']} · "
            f"{executor['model']} {executor['reasoning_effort']} · {task['repo']} · {task['title']}")


def show(tasks, journal, accepted):
    print(f"Принято {len(accepted)}/{len(tasks)} · {git(ROOT, 'rev-parse', '--short', 'HEAD')}")
    for key, task in tasks.items():
        if key in accepted or set(task["after"]) - accepted:
            continue
        entry = journal.get(key, {})
        print(f"{entry.get('state', 'ready')} · {assignment(task)}")
        print(f"  plan/crm-func/{task['file']}")
        pending = task["merge_after"] - accepted
        if pending:
            print("  Только в отдельном worktree. Слияние после", ", ".join(sorted(pending)))
        if "branch" in entry:
            print("  Ветка", entry["branch"])
        if "base" in entry:
            print("  Начало", entry["base"][:12])
        if "review_group" in entry:
            print("  Раунд ревью уже выделен для", ", ".join(entry["review_group"]))
        if "note" in entry:
            print(" ", entry["note"])


def verify_commit(task, journal, commit):
    repo = repository(task)
    require(re.fullmatch("[0-9a-f]{40}", commit), "Нужен полный SHA принятого коммита")
    require(all(row.get("commit") != commit for row in journal.values()), "Коммит уже принят")
    git(repo, "merge-base", "--is-ancestor", journal[task["id"]]["base"], commit + "^")
    git(repo, "merge-base", "--is-ancestor", commit, "HEAD")
    for predecessor in task["merge_after"]:
        git(repo, "merge-base", "--is-ancestor", journal[predecessor]["commit"], commit + "^")
    paths = set(git(repo, "diff", "--no-renames", "--name-only", commit + "^", commit).splitlines())
    allowed = {item["path"] for item in task["writeSet"]}
    require(paths and paths <= allowed, f"Пустой коммит или выход за §2: {sorted(paths - allowed)}")


def verify_report(task, evidence, commit):
    repo = repository(task)
    require(not evidence.is_relative_to(ROOT) and not evidence.is_relative_to(repo),
            "Храните результаты S06 вне checkout")
    raw = evidence.read_bytes()
    report = json.loads(raw)
    subprocess.run(["tools/bin/plan-check", f"--card={PLAN / task['file']}", f"--evidence={evidence}"],
                   cwd=ROOT, env=dict(os.environ, FLEXCRM_PROFILE="m1-mvp"), check=True)
    require(report["task_id"] == task["id"], "Чужая карточка")
    revision = report["revision"]
    if revision != commit:
        # Сводка со ссылкой на проверенный SHA может попасть в Git после прогона.
        require(re.fullmatch("[0-9a-f]{40}", revision), "Неверная ревизия")
        git(repo, "merge-base", "--is-ancestor", revision, commit)
        delta = git(repo, "diff", "--no-renames", "--name-only", revision, commit).splitlines()
        summaries = {item["path"] for item in task["writeSet"] if item["path"].startswith("plan/crm-func/evidence/")}
        require(set(delta) <= summaries,
                "После проверки изменились исходники. Повторите §6 на принятой ревизии")
    require(report["commands"] and all(c["command"].strip() and type(c["exit"]) is int and c["exit"] == 0
                                       for c in report["commands"]),
            "Нет успешного прогона команд §6")
    require(report["artifacts"], "Нет артефактов")
    for artifact in report["artifacts"]:
        path = (evidence.parent / artifact["path"]).resolve()
        require(path.is_relative_to(evidence.parent) and path.is_file() and path.stat().st_size,
                f"Проверьте артефакт {path}")
        with path.open("rb") as source:
            digest = hashlib.file_digest(source, "sha256").hexdigest()
        require(digest == artifact["sha256"], f"Изменён артефакт {path}")
    return dict(revision=revision,
                receipt=f"{evidence.parent.name}/{evidence.name}", sha256=hashlib.sha256(raw).hexdigest())


def start(task, worktree):
    repo = repository(task)
    require(Path(git(repo, "rev-parse", "--show-toplevel")) == repo.resolve(), f"Проверьте корень {repo}")
    base = git(repo, "rev-parse", "HEAD")
    if not worktree:
        return dict(state="active", base=base)

    branch = f"crm-func/{task['id']}"
    path = worktree.resolve()
    require(not path.is_relative_to(repo) and not path.is_relative_to(ROOT), "Выберите путь вне checkout")
    # Повтор после прерывания между git worktree add и сохранением журнала.
    existing = git(repo, "branch", "--list", "--format=%(worktreepath)", branch)
    if existing:
        require(Path(existing).resolve() == path and (path / ".git").is_file(),
                f"Проверьте рабочее дерево {existing}")
        base = git(repo, "merge-base", "HEAD", branch)
    else:
        git(repo, "worktree", "add", "-b", branch, path, base)
    return dict(state="active", base=base, branch=branch)


def reserve_review(keys, tasks, journal):
    require(len(keys) == len(set(keys)), "Повтор ID в группе")
    require(len({tasks[key]["wave"] for key in keys}) == 1, "Объедините карточки одной волны")
    for key in keys:
        entry = journal.get(key, {})
        require(entry.get("state") == "active", f"{key}: нужна активная карточка")
        require("review_group" not in entry, f"{key}: раунд ревью уже выделен")
    for key in keys:
        journal[key]["review_group"] = keys


def update(args, tasks, journal, accepted):
    key = args.id
    task = tasks[key]
    require(key not in accepted, f"{key} уже принята")
    require(set(task["after"]) <= accepted, f"{key}: сначала принять {task['after']}")
    entry = journal.get(key)
    pending = task["merge_after"] - accepted
    if args.action == "start" and not entry:
        require(not pending or args.worktree, f"Нужен --worktree или дождитесь {sorted(pending)}")
        journal[key] = start(task, args.worktree)
        return
    require(entry, f"Сначала start {key}")
    if args.action == "start":
        require(not args.worktree, "Карточка уже начата. Проверьте git worktree list")
        entry["state"] = "active"
        return
    require(args.note.strip(), "Укажите итог и следующий шаг")
    if args.action == "accept":
        require(entry["state"] == "active" and not pending, f"Сверьте статус и очередь {sorted(pending)}")
        require(key in entry.get("review_group", []), f"{key}: включите в групповой review")
        verify_commit(task, journal, args.commit)
        result = verify_report(task, args.evidence.resolve(), args.commit)
        journal[key] = dict(state="accepted", base=entry["base"], commit=args.commit,
                            review_group=entry["review_group"], review=args.note, **result)
    else:
        entry.update(state="blocked" if args.action == "block" else "active", note=args.note)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest="action")
    commands.add_parser("next", help="открытые карточки и порядок слияния")
    assignments = commands.add_parser("assignments", help="исполнители по волнам или для одной фазы")
    assignments.add_argument("phase", nargs="?", type=int)
    review = commands.add_parser("review", help="выделить единственный раунд проверки для группы")
    review.add_argument("ids", nargs="+")
    start = commands.add_parser("start", help="начать или возобновить карточку")
    start.add_argument("id")
    start.add_argument("--worktree", type=Path, help="создать отдельное рабочее дерево по этому пути")
    note = commands.add_parser("note", help="сохранить результат и следующий шаг")
    block = commands.add_parser("block", help="указать препятствие и условие продолжения")
    accept = commands.add_parser("accept", help="проверить коммит и квитанцию после ревью")
    for command in (note, block, accept):
        command.add_argument("id")
        command.add_argument("note")
    accept.add_argument("--commit", required=True)
    accept.add_argument("--evidence", required=True, type=Path)
    args = parser.parse_args()
    tasks = load_plan()
    if args.action == "assignments":
        rows = [task for task in tasks.values() if args.phase is None or task["phase"] == args.phase]
        require(rows, "Нет такой фазы")
        for task in rows:
            print(assignment(task))
        return
    # Один писатель даже при одновременных запусках. Блокируем каталог, файл заменяем целиком.
    directory = os.open(PLAN, os.O_RDONLY)
    try:
        fcntl.flock(directory, fcntl.LOCK_EX)
        journal = json.loads(JOURNAL.read_text())
        accepted = accepted_ids(tasks, journal)
        if args.action in (None, "next"):
            show(tasks, journal, accepted)
            return
        if args.action == "review":
            reserve_review(args.ids, tasks, journal)
        else:
            update(args, tasks, journal, accepted)
        with tempfile.TemporaryDirectory(dir=PLAN) as temp:
            target = Path(temp) / JOURNAL.name
            target.write_text(json.dumps(journal, indent=2, ensure_ascii=False) + "\n")
            target.replace(JOURNAL)
        if args.action == "review":
            print("Один раунд ревью для", ", ".join(args.ids))
        else:
            print(args.id, journal[args.id]["state"])
    finally:
        os.close(directory)


if __name__ == "__main__":
    try:
        main()
    except (ValueError, KeyError, TypeError, OSError, subprocess.CalledProcessError) as error:
        sys.exit(f"Проверьте план и журнал: {error}")
