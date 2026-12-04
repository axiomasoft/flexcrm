# Универсальные паттерны высокоскоростной мульти-агентной оркестрации (`Supervisor + Stage 0 Scout + <1s Runner + Pipelining`)

> **Назначение:** переносимый инженерный справочник и готовый каркас скриптов (`sup.sh` + `fast-phpunit.php`), выработанный и проверенный на реальной телеметрии выполнения 57 карточек `plan-new/`. Все схемы ниже **не привязаны к домену CRM** и напрямую применимы в любом крупном монорепозитории или микросервисном проекте (`PHP/Laravel`, `TypeScript/Node`, `Go`, `Python`, `Rust`).

---

## 1. Семь ключевых ускорителей конвейера (без потери качества и строгости ревью)

### Паттерн 1. Опережающий `Stage 0 Context Scout` на дешёвой модели (`gemini-4-hydrogen-low`)
- **Проблема:** дорогая исполнительная модель (`carbon-high` / `neon-xhigh` / `opus`) тратит первые `8–15 минут` и десятки вызовов поиска на разведку путей, неймспейсов, сигнатур конструкторов, атрибутов и `seq`-номеров миграций.
- **Решение:** запускать легковесных read-only разведчиков (`--model gemini-4-hydrogen-low --mode plan --print-timeout 360s`) **пачкой на 1–2 фазы вперёд**, пока идут текущие карточки.
- **Что класть в `logs/<TASK>-context-brief.md`:**
  1. Проверенные реальные пути всех `EDIT`-файлов из `§2` (например, `Infrastructure/*ModuleManifest.php` vs `Presentation/Manifest/*ModuleManifest.php`).
  2. Точные сигнатуры интерфейсов, VO, конструкторов и атрибутов из смежных модулей и вендорных пакетов.
  3. Текущий максимальный `seq` миграций и имена слоёв в `deptrac.yaml`.
  4. **Живое обогащение (`Live SDK Enrichment`):** если карточка `N` создаёт новый SDK/контракт, перед стартом зависимых `N+1..N+k` дописать в их бриф реальные сигнатуры из коммита `N`.
- **Эффект:** исполнитель `Stage 1` читает ровно **2 файла** (`карточку + готовый бриф`) и с первой минуты пишет код.

### Паттерн 2. Межкарточный и межфазовый конвейер (`Speculative & DAG Pipelining`)
- **Проблема:** строго последовательное ожидание `Stage 1 -> Review R1 -> Stage 2b -> Review R2 -> Merge` простаивает на каждом цикле ревью (`10–25 мин`).
- **Решение (два уровня параллелизма в изолированных `git worktree`):**
  1. **Спекулятивный старт `N+1` во время ревью `N`:** как только `Stage 1` карточки `N` создал чистый коммит `CANDIDATE_N`, супервизор **одновременно** запускает независимое `:ro` ревью `N` **и** создаёт `worktree` для `N+1` поверх `flexcrm/candidate-N` (включая переход через границу фаз, например `E10.1` поверх кандидата `E9.5`!). Когда `N` получает финальный `APPROVED` и вливается в `main`, ветка `N+1` за `0.2s` пересаживается через `git rebase --onto main <OLD_CANDIDATE_N>`.
  2. **Параллельное исполнение независимых ветвей DAG:** карточки с общим предком и непересекающейся бизнес-логикой (`E9.2 ∥ E9.3`, `E10.3 ∥ E10.4`) выполняются одновременно в отдельных `worktree`. Предсказуемые аддитивные пересечения в общих реестрах (`composer.json`, `deptrac.yaml`, `tenant-migrations.json`, `*ModuleManifest.php`) разрешаются детерминированным скриптом супервизора при ребейзе с пересчётом непрерывных `seq`.

### Паттерн 3. Единый `< 1s` Zero-Vendor Тест-Раннер (`sup.sh test` + `fast-phpunit.php`)
- **Проблема (главный скрытый тормоз worktree-архитектуры):** в изолированных `git worktree` обычно нет установленного `vendor/` (или его установка весит гигабайты и ломается о приватные пакеты). Без готового раннера каждый агент-исполнитель тратит **`10–15 минут` и `30–50` вызовов `run_command`**, изобретая с нуля одноразовые `php -r` автозагрузчики, полифиллы `mb_*` и стабы PHPUnit.
- **Решение:** супервизор один раз кладёт в `${SUPERVISOR_STATE_DIR}` общий раннер `fast-phpunit.php` и команду `sup.sh test <worktree> <TestFile.php ...>`, которая за **`0.5–1.5 секунды`** в read-only контейнере:
  1. собирает единую карту `PSR-4` (`autoload` + `autoload-dev`) из всех `composer.json` текущего `worktree` и локальных клонов приватных пакетов (`/ax_packages:ro`);
  2. подключает сторонние библиотеки и PHPUnit напрямую из `composer/autoload_psr4.php` и `autoload_classmap.php` донорского `vendor` (`/sova_vendor:ro`), **отфильтровывая** проектные префиксы донора и его `autoload_files.php` (чтобы не цеплять чужие `app/helpers.php`);
  3. исполняет все `test*` и `#[Test]` методы с поддержкой `setUp`/`tearDown`, `expectException`, `expectExceptionMessage` и возвращает ненулевой код при `failed > 0 || skipped > 0`.
- **Правило в промпте исполнителя:** жёсткий запрет запускать `vendor/bin/phpunit` или писать свои автозагрузчики — только вызов `sup.sh test "$PWD" ...`.

### Паттерн 4. Вшитый Pre-Flight Чеклист Первого Прохода (`R1 First-Pass Anti-Blocker Injection`)
- **Проблема:** независимые ревьюеры из карточки в карточку возвращают код на `Stage 2b` (`+10–20 мин`) по одним и тем же 6 системным классам ошибок.
- **Решение:** зашивать эти 6 инвариантов прямо в шаблон генерации промпта `Stage 1` (`run-stage1-fast`):
  1. **Fail-Closed зависимости (`S11`/`S05`):** никаких опциональных `= null` портов безопасности/аудита/outbox/JTI/replay с тихим пропуском проверки — требовать зависимость в конструкторе или немедленно бросать доменную ошибку.
  2. **Разделение идемпотентности и HITL-подтверждения (`CF-19`/`S02`):** никогда не подменять `ConfirmationGate` (`approvalTicket`) ключом `idempotencyKey`; проверять криптографическую привязку тикета к каноническому `RFC 8785 JCS SHA-256(toolName, arguments)` и отвергать дубликаты JSON-ключей до каноникализации.
  3. **Атомарный Replay-Claim и Outbox Fencing (`S01`/`S06`/`S03`):** атомарно захватывать `(tenant_id, webhook_id | jti | operation_id)` **до** побочных эффектов; инкрементировать `fence_token = fence_token + 1, locked_until = NULL` при переходах статусов; проверять монотонный дедлайн **до** захвата строк и на каждой итерации; потреблять все `#[\NoDiscard]` возвраты в коде и тестах (`$_ = ...`).
  4. **Чистота типов PHPStan L8+:** не писать избыточных `is_string()` / `is_array()` поверх уже типизированных возвратов (`function.alreadyNarrowedType`).
  5. **Нейтральность слоёв (`S17`/Deptrac):** `0` продуктовых литералов в neutral chassis (`packages/*`), `0` вертикальных литералов в ядре домена и `skip_violations: {}` в Deptrac.
  6. **Честная квалификация БД (`S18`):** `0` вызовов `markTestSkipped()`; при наличии `*_TEST_PG_DSN` ошибки `PDOException` должны падать громко, а не глушиться.

### Паттерн 5. Фокусное `:ro` Ревью + `Supervisor Ground-Truth Note` (`<= 3–5 мин`)
- **Проблема:** ревьюер начинает бродить по всему репозиторию на 15 минут или выдвигает ложные замечания, не зная ограничений соседних закрытых контрактов (например, разрешённых enum-значений в общей JSON Schema или 3-сегментного regex роутов).
- **Решение:**
  1. Экспортировать код строго через `git archive` в отдельную директорию без `.git` вместе с готовым файлом `<TASK>-r1.diff`.
  2. В `Round 1` ревьюер читает **только** карточку и `.diff`; в `Round 2+` (Delta Review) — **только** предыдущий вердикт и дельта-дифф `<TASK>-r2.diff`.
  3. Прикладывать короткий блок `Supervisor Ground-Truth Note` с проверенными фактами репозитория (реальные пути канонических манифестов, regex роутов, enum-ограничения locked-схем), чтобы ревьюер тратил 100% внимания на реальные баги безопасности и логики.

### Паттерн 6. Матрица маршрутизации моделей и сохранения `executor != reviewer`
- **Правило распределения по стоимости/скорости:**
  - `Stage 0 (Scout)`: `gemini-4-hydrogen-low` (`plan`, `<= 3 мин`).
  - `Stage 1 (Механика, CRUD, адаптеры, сьюты)`: `gemini-4-hydrogen-high` (`12–18 мин`).
  - `Stage 1 (Сложная безопасность, криптография, PG RLS, SDK)`: `gemini-4-neon-xhigh` (`20–25 мин`, в `2.5×` быстрее `carbon-high` и даёт высокий процент `APPROVED` с первого раунда) либо `carbon-high` / `opus`.
  - `Stage 2b (Точечный фикс по готовому списку блокеров)`: `gemini-4-hydrogen-high` (`3–8 мин` с `sup.sh test`), **кроме** карточек с Dual/Triple Review, где один из ревьюеров принадлежит семейству `hydrogen` — там `Stage 2b` остаётся на семействе исходного исполнителя, чтобы сохранить 100% разведение `executor != all reviewers`!
  - **Продолжение при `print-timeout`:** если крупный шаг упёрся в лимит времени, модифицировав 70–90% файлов в `worktree`, **не откатывать** прогресс — запускать короткий `cont`-шаг той же моделью с инструкцией проверить `git status` и доделать только оставшиеся файлы + `sup.sh test`.

### Паттерн 7. Гигиена хоста и Docker-вызовов
1. **Защита от сна ОС (WSL2 / Windows / Linux):** проверить на хосте `powercfg.exe /q SCHEME_CURRENT SUB_SLEEP` (`STANDBYIDLE = 0`, `HIBERNATEIDLE = 0` от сети; гашение монитора `VIDEOIDLE` не останавливает WSL2).
2. **Никаких root-файлов и gitignored-артефактов:** любые генераторы (`manifest-compile` и др.) запускать в Docker строго с `-u "$(id -u):$(id -g)"`; проверки `php -l`, `naming-lint`, `sup.sh test` монтировать как `:ro`; запретить `git add -f` для gitignored кэшей, если файл явно не входит в `§2`.
3. **Материализация приватных апстрим-пакетов:** заранее склонировать все приватные пакеты из манифеста пинов по точным commit SHA в единый каталог хоста (`/home/vostrikov/projects/packages/*`), чтобы ни исполнитель, ни тест-раннер не зависели от сетевого доступа к приватным реестрам.

---

## 2. Эталонный каркас `sup.sh` и `fast-phpunit.php` для переноса в новые проекты

### A. Скрипт быстрого PHPUnit-раннера без локального `vendor/` (`fast-phpunit.php`)

```php
<?php

declare(strict_types=1);

/**
 * Shared <2s PHP 8.6 test runner for isolated git worktrees.
 * Mounts:
 *   /work         -> worktree root (:ro)
 *   /sup          -> supervisor state dir (:ro)
 *   /ax_packages  -> local upstream private packages dir (:ro)
 *   /donor_vendor -> any host vendor/ dir containing PHPUnit & polyfills (:ro)
 */
if (is_file('/sup/mb_polyfill.php')) {
    require_once '/sup/mb_polyfill.php';
}

$psr4 = [];
$classmap = [];
$composerFiles = array_merge(
    ['/work/composer.json', '/work/tools/composer.json'],
    glob('/work/packages/*/composer.json') ?: [],
    glob('/work/modules/*/composer.json') ?: [],
    glob('/work/modules/*/*/composer.json') ?: [],
    glob('/work/apps/*/composer.json') ?: [],
    glob('/ax_packages/*/composer.json') ?: [],
    glob('/ax_packages/*/packages/*/composer.json') ?: [],
);

foreach ($composerFiles as $cf) {
    if (!is_file($cf)) {
        continue;
    }
    $dir = dirname($cf);
    $meta = json_decode((string) file_get_contents($cf), true);
    if (!is_array($meta)) {
        continue;
    }
    foreach (['autoload', 'autoload-dev'] as $sec) {
        foreach (($meta[$sec]['psr-4'] ?? []) as $prefix => $paths) {
            foreach ((array) $paths as $rel) {
                $psr4[$prefix][] = rtrim($dir . '/' . trim((string) $rel, '/'), '/') . '/';
            }
        }
    }
}

if (is_file('/donor_vendor/composer/autoload_psr4.php')) {
    $donorPsr4 = require '/donor_vendor/composer/autoload_psr4.php';
    foreach ($donorPsr4 as $prefix => $dirs) {
        if (str_starts_with($prefix, 'App\\') || str_starts_with($prefix, 'Tests\\')
            || str_starts_with($prefix, 'Database\\') || str_starts_with($prefix, 'AxiomaSoft\\')
            || str_starts_with($prefix, 'FlexCrm\\')) {
            continue;
        }
        foreach ($dirs as $d) {
            if (str_starts_with($d, '/donor_vendor/') && is_dir($d)) {
                $psr4[$prefix][] = rtrim($d, '/') . '/';
            }
        }
    }
}
if (is_file('/donor_vendor/composer/autoload_classmap.php')) {
    $donorMap = require '/donor_vendor/composer/autoload_classmap.php';
    foreach ($donorMap as $cls => $file) {
        if (str_starts_with($file, '/donor_vendor/') && is_file($file)
            && !str_starts_with($cls, 'AxiomaSoft\\') && !str_starts_with($cls, 'FlexCrm\\')) {
            $classmap[$cls] = $file;
        }
    }
}

uksort($psr4, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

spl_autoload_register(static function (string $class) use ($psr4, $classmap): void {
    foreach ($psr4 as $prefix => $dirs) {
        if (str_starts_with($class, $prefix)) {
            $rel = str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            foreach ($dirs as $d) {
                $f = $d . $rel;
                if (is_file($f)) {
                    require_once $f;
                    return;
                }
            }
        }
    }
    if (isset($classmap[$class])) {
        require_once $classmap[$class];
    }
}, true, true);

if (is_file('/donor_vendor/symfony/polyfill-mbstring/bootstrap.php')) {
    require_once '/donor_vendor/symfony/polyfill-mbstring/bootstrap.php';
}

$testFiles = array_slice($argv, 1);
if ($testFiles === []) {
    fwrite(STDERR, "Usage: php /sup/fast-phpunit.php <TestFile.php ...>\n");
    exit(2);
}

$passed = $failed = $skipped = 0;
foreach ($testFiles as $tf) {
    $full = str_starts_with($tf, '/') ? $tf : '/work/' . ltrim($tf, '/');
    if (!is_file($full)) {
        fwrite(STDERR, "[ERR] Test file not found: {$tf}\n");
        $failed++;
        continue;
    }
    $before = get_declared_classes();
    require_once $full;
    foreach (array_diff(get_declared_classes(), $before) as $cls) {
        $ref = new ReflectionClass($cls);
        if ($ref->isAbstract() || !$ref->isSubclassOf(\PHPUnit\Framework\TestCase::class)) {
            continue;
        }
        foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
            $isTest = str_starts_with($m->getName(), 'test')
                || array_filter($m->getAttributes(), static fn ($a) => str_ends_with($a->getName(), 'Test')) !== [];
            if (!$isTest || $m->getNumberOfRequiredParameters() > 0) {
                continue;
            }
            $inst = $ref->newInstance($m->getName());
            $setUp = $ref->hasMethod('setUp') ? $ref->getMethod('setUp') : null;
            $tearDown = $ref->hasMethod('tearDown') ? $ref->getMethod('tearDown') : null;
            $expExcProp = new ReflectionProperty(\PHPUnit\Framework\TestCase::class, 'expectedException');
            $expMsgProp = new ReflectionProperty(\PHPUnit\Framework\TestCase::class, 'expectedExceptionMessage');
            try {
                $setUp?->invoke($inst);
                try {
                    $m->invoke($inst);
                    if (($expExc = $expExcProp->getValue($inst)) !== null) {
                        throw new RuntimeException("Failed asserting that exception of type {$expExc} is thrown.");
                    }
                    echo "[PASS] {$cls}::{$m->getName()}\n";
                    $passed++;
                } catch (\PHPUnit\Framework\SkippedTest|\PHPUnit\Framework\IncompleteTestError $sk) {
                    echo "[SKIP] {$cls}::{$m->getName()}: {$sk->getMessage()}\n";
                    $skipped++;
                } catch (Throwable $e) {
                    $expExc = $expExcProp->getValue($inst);
                    $expMsg = $expMsgProp->getValue($inst);
                    if (is_string($expExc) && is_a($e, $expExc)
                        && (!is_string($expMsg) || $expMsg === '' || str_contains($e->getMessage(), $expMsg))) {
                        echo "[PASS] {$cls}::{$m->getName()} (caught expected {$expExc})\n";
                        $passed++;
                    } else {
                        throw $e;
                    }
                } finally {
                    $tearDown?->invoke($inst);
                }
            } catch (Throwable $err) {
                fwrite(STDERR, "[FAIL] {$cls}::{$m->getName()}: " . $err::class . ": {$err->getMessage()} at {$err->getFile()}:{$err->getLine()}\n");
                $failed++;
            }
        }
    }
}

echo "FAST_PHPUNIT_SUMMARY: passed={$passed} failed={$failed} skipped={$skipped}\n";
exit(($failed > 0 || $skipped > 0) ? 1 : 0);
```

### B. Ключевые команды супервизора (`sup.sh`)

```bash
#!/usr/bin/env bash
set -euo pipefail

STATE_DIR="${SUPERVISOR_STATE_DIR:-$HOME/.local/state/project-supervisor}"
REPO_DIR="${PROJECT_REPO_DIR:-$PWD}"
PACKAGES_DIR="${UPSTREAM_PACKAGES_DIR:-$HOME/projects/packages}"
DONOR_VENDOR_DIR="${DONOR_VENDOR_DIR:-$HOME/projects/sova/vendor}"
PHP_IMAGE="${PHP_DOCKER_IMAGE:-php:8.6-fpm-trixie}"

cmd="${1:-}"; shift || true
case "$cmd" in
  worktree-add)
    task="$1"; base="${2:-main}"
    git -C "$REPO_DIR" worktree add -b "candidate-${task}" "${STATE_DIR}/worktrees/${task}" "$base"
    ;;
  test)
    target="$1"; shift
    wt="$([ "$target" = "main" ] && echo "$REPO_DIR" || ([ -d "$target" ] && echo "$target" || echo "${STATE_DIR}/worktrees/${target}"))"
    docker run --rm \
      -v "${wt}:/work:ro" -v "${STATE_DIR}:/sup:ro" \
      -v "${PACKAGES_DIR}:/ax_packages:ro" -v "${DONOR_VENDOR_DIR}:/donor_vendor:ro" \
      -w /work "$PHP_IMAGE" php /sup/fast-phpunit.php "$@"
    ;;
  run-scout)
    task="$1"; card="$2"; workdir="${3:-$REPO_DIR}"
    cd "$workdir"
    exec agy -p "Stage 0 Context Scout for ${task}: read ${card}, targeted §1 specs, and verify exact existing §2 file paths and collaborator/vendor signatures. Output a dense Markdown brief so Stage 1 writes code immediately without repo search." \
      --model gemini-4-hydrogen-low --mode plan --output-format text \
      --dangerously-skip-permissions --print-timeout 360s \
      > "${STATE_DIR}/logs/${task}-context-brief.md" 2> "${STATE_DIR}/logs/${task}-scout.err"
    ;;
  archive-review)
    task="$1"; round="$2"; base_sha="$3"; head_sha="$4"
    wt="${STATE_DIR}/worktrees/${task}"
    rev_dir="${STATE_DIR}/reviews/${task}-${round}"
    rm -rf "$rev_dir" && mkdir -p "$rev_dir"
    git -C "$wt" archive "$head_sha" | tar -x -C "$rev_dir"
    git -C "$wt" diff "${base_sha}..${head_sha}" > "${STATE_DIR}/reviews/${task}-${round}.diff"
    ;;
esac
```
