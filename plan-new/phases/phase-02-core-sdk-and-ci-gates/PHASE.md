# Phase 02 — Кольцо 1 `packages/sdk`, `OperationPipeline`, `ManifestCompiler`, 100% CI Gate и 9 AST-коллекторов

> **Каталог фазы:** `plan-new/phases/phase-02-core-sdk-and-ci-gates/`
> **Базовые источники истины:** `plan-new/DECISIONS.md` (`ADR-N01..N06`, `ADR-N09..N13`, `ADR-N17`, `ADR-N19`, `ADR-N24`, `ADR-N35..N37`, `CF-01..CF-12`, `CF-14`, `CF-16`), `plan-new/specs/S01-CORE-SDK-PHP-CONTRACTS.md`, `plan-new/05-RELIABILITY-MIGRATIONS-CI-AND-PROD-RUNTIME.md` (§1.3, §1.4, §5.1–§5.3), `plan-new/06-REFACTORING-ROADMAP-AND-EXECUTION-DAG.md`.
> **Входная зависимость:** полностью зелёная и смерженная `Phase 01` (`E1.5`, `git merge --ff-only`).
> **Выходной разблокируемый узел:** `Phase 03` (`E3.1` — физическое разведение `messenger` и `feed`).

---

## 1. Архитектурная цель фазы

Phase 02 завершает фундамент двухкольцевой архитектуры и переводит репозиторий в режим 100% автоматического архитектурного контроля до начала масштабного рефакторинга клеток и модулей в Phase 03–06:

1. **Кольцо 1 (`packages/sdk`, `axiomasoft/flex-sdk`, PSR-4 `FlexCrm\Sdk\`):** чистый Zero-I/O продуктовый Core SDK (манифесты модулей/вертикалей/федерации, 11 атрибутов PHP 8.6, контекст и дескрипторы операций, контракты `Entity`, `Access`, `Settings` с чистым 7-уровневым `CascadeEvaluator`, `Placements`, ValueObjects; `0` фасадов Laravel, `0` PDO/Redis/HTTP/FS).
2. **Кольцо 0 (`packages/runtime`, `FlexChassis\Runtime\*`, строго `S17`):** нейтральные движки компиляции и исполнения операций — `StrictJsonLexicalGuard` (`S02`), `SchemaCompiler` + `RecursiveBoundarySchemaValidator` (`S11`), AOT `ManifestCompiler` (`bootstrap/cache/flex_manifest.php` `~0.37 мс` + детерминированные `contracts/<cell>/*` с `jcs-sha256-v1:`), 3-фазный `OperationPipeline` (`Tx0 -> Tx1 -> Tx0-post`), единый `ProblemProjector` (RFC 9457 v2 + N−1 + подписанный Wire 4xx/5xx + MCP `isError: true`), `CellBootstrap` (`<= 20 LOC` в каждом `apps/*/bootstrap/app.php`) и `DatabaseConfigFactory`.
3. **100% CI Gate и статическая верификация (`tools/*`):** `tools/bin/naming-lint`, Deptrac `^3.0` (16 слоёв + 5 групп вкл. `VendorDomainPackages`, `--fail-on-uncovered`), PHPStan `2.3.7` Level 8 / Level 9 + **10 кастомных правил (`0-baseline`)**, ремонт всех **9 AST-коллекторов** (`S14`, `PgTableReferenceScanner`, `ManifestPathResolver`, `ExportAstFactsRule` с защитой от Issue `#15659`), `OrphanedTestFileCheck` и 12-шаговый `tools/bin/gate` со 100% прогоном всех `354+` `*Test.php` (`0` skipped, `0` SQLite).

---

## 2. Последовательность исполнения карточек (`parallel = 1`, `git merge --ff-only`)

| ID | Карточка | Слой / Контур | Зависимость | Исполнитель (Primary) | Независимый ревьюер (`executor != reviewer`) |
|---|---|---|---|---|---|
| **`E2.1`** | `E2.1-packages-sdk-manifests-operation-attributes-and-purity.md` | `packages/sdk`, `apps/*/composer.json` | `E1.5` | `agy/claude-opus-5-5-high` | `codex/gpt-6.2-astra (high)` |
| **`E2.2`** | `E2.2-packages-sdk-entity-access-settings-and-placements-contracts.md` | `packages/sdk` | `E2.1` | `agy/claude-opus-5-5-high` | `codex/gpt-6.2-astra (high)` |
| **`E2.3`** | `E2.3-runtime-lexical-json-guard-schema-and-manifest-compiler.md` | `packages/runtime`, `tools/bin` | `E2.2` | `agy/gemini-4-carbon-high` | `codex/gpt-6.2-astra (xhigh)` |
| **`E2.4`** | `E2.4-runtime-operation-pipeline-problem-projector-and-cell-bootstrap.md` | `packages/runtime`, `apps/*/bootstrap/app.php` | `E2.3` | `agy/claude-opus-5-5-high` | `codex/gpt-6.2-astra (xhigh)` |
| **`E2.5`** | `E2.5-naming-lint-deptrac-3-9-ast-collectors-phpstan-l8-and-100pct-gate.md` | `tools/{bin,phpstan,deptrac}`, `packages/kernel`, `phpunit.xml` | `E2.4` | `agy/gemini-4-neon-xhigh` | `codex/gpt-6.2-astra (xhigh)` |

---

## 3. Критерии выхода из Phase 02 (Phase Exit Gate)

- [ ] `composer validate --strict` в корне, в `packages/sdk` и во всех 6 `apps/{central,crm,files,messenger,feed,ai}` завершается с кодом `0`.
- [ ] `grep -rnE '(Illuminate\\|PDO|Redis|curl_|file_get_contents|getenv|fopen|proc_open)' packages/sdk/src/` возвращает **0 совпадений** (`SdkZeroIoPurityTest`).
- [ ] `grep -rniE '(flexcrm|company_id|vaulter|comms|cns|aifina|tariffler|billium|commerz|azguard)' packages/{kernel,wire,outbox,runtime,testing}/src/` возвращает **0 совпадений** (`ChassisProductLiteralTest`, `S17`).
- [ ] Двукратный запуск `tools/bin/manifest-compile` порождает побайтово идентичные `bootstrap/cache/flex_manifest.php` и `contracts/<cell>/{openapi.yaml,wire.json,asyncapi.yaml,mcp-tools.json}` с совпадающим `jcs-sha256-v1:`.
- [ ] Все 6 файлов `apps/{central,crm,files,messenger,feed,ai}/bootstrap/app.php` содержат `<= 20` непустых строк и инициализируют клетку через `FlexChassis\Runtime\Http\CellBootstrap::create(...)`.
- [ ] `tools/vendor/bin/deptrac analyse --config-file=tools/deptrac/layers.yaml --report-uncovered --fail-on-uncovered` проходит с **0 нарушений и 0 непокрытых классов**.
- [ ] `tools/bin/gate --mode=pr-fast` (шаги `01..08`, `< 120s`) и (при наличии acceptance-инфраструктуры) `FLEXCRM_PROFILE=m1-mvp tools/bin/gate --mode=full --receipt-out=/tmp/gate-phase02.json` (шаги `01..12`) завершаются с кодом `0`, покрывая **100% обнаруженных `*Test.php`** (`0` skipped/incomplete, `0` orphaned).
