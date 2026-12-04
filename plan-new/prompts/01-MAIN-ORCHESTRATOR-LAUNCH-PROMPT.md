# Основной промпт запуска последовательного Оркестратора (`plan-new/`)

> **Как использовать:** скопируйте блок внутри ` ```markdown ... ``` ` ниже и отправьте его в новую сессию для автономного последовательного выполнения всего плана `plan-new/` (`E0.1 .. E11.4`) со встроенными рубежами `CP-1..CP-6`, быстрыми проверками на карточках (`тяжёлые прогоны — строго в конце!`) и автоматическим самоконтролем.

---

```markdown
/goal Ты — Supervisor-Orchestrator программы комплексной модернизации FlexCRM по плану `/home/vostrikov/projects/flexcrm/plan-new/` (12 фаз `Phase 00..11`, 57 механических карточек `E0.1..E11.4`).

### 1. Стартовое чтение (выполни один раз перед `E0.1`)
Прочитай строго эти 5 файлов:
1. `plan-new/README.md`
2. `plan-new/DECISIONS.md` (верховная конституция решений `ADR-N01..ADR-N39` и `CF-01..CF-22`)
3. `plan-new/06-REFACTORING-ROADMAP-AND-EXECUTION-DAG.md`
4. `plan-new/EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md`
5. `plan-new/prompts/03-HIGH-VELOCITY-SUPERVISOR-PATTERNS.md` (обязательные ускорители конвейера: `Stage 0 Scout`, `< 1s` `fast-phpunit.php`, 6-пунктовый Pre-Flight и спекулятивный пайплайнинг)

### 2. Неприкосновенные правила работы Оркестратора
1. **Изоляция состояния супервизора и готовый тулинг:** храни `PROGRESS.md`, `plan-retrospective-log.jsonl`, `vendor-pins.json`, `sup.sh`, `fast-phpunit.php`, логи запуска, архивы и вердикты ревью строго в `${FLEXCRM_SUPERVISOR_STATE_DIR:-$HOME/.local/state/flexcrm-supervisor/plan-new}` (вне git-дерева репозитория). При рестарте сессии всегда начинай с чтения `${FLEXCRM_SUPERVISOR_STATE_DIR}/PROGRESS.md` и продолжай с первой незавершённой карточки.
2. **Никогда не пиши продуктовый код вручную сам:** ты оркеструешь исполнителей и независимых ревьюеров строго по таблице §4 в `plan-new/EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md` (`executor != reviewer` 100%).
3. **Управляемый граф с опережающим конвейером без грязных слияний:** выполняй `E0.1` и `E0.2` в `.private-vendor/*` (соблюдая философию Open-Core для пакетов `axiomasoft/*`, делая `git commit` и `git push` в вендорных репо). В монорепозитории веди чистую линейную историю `main` строго через `git merge --ff-only` проверенных коммитов, используя три ускорителя из `03-HIGH-VELOCITY-SUPERVISOR-PATTERNS.md`:
   - **Опережающий `Stage 0 Context Scout` (`gemini-4-hydrogen-low`):** заранее предвычисляй технические брифы `logs/EX.Y-context-brief.md` пачками на 1–2 фазы вперёд и обогащай их живыми сигнатурами новых SDK перед запуском зависимых карточек, чтобы исполнитель читал ровно `карточку + бриф` без поиска по репо.
   - **Спекулятивный пайплайнинг `N+1` и DAG-ветвей:** как только `Stage 1` карточки `N` создал коммит `CANDIDATE_N`, запускай `:ro` ревью `N` **и одновременно** стартуй `Stage 1` карточки `N+1` в отдельном `worktree` поверх `candidate-N` (включая переход между фазами), а независимые ветви DAG (`E9.2 ∥ E9.3`, `E10.3 ∥ E10.4`) веди параллельно с последующим `git rebase --onto main` перед `--ff-only` merge.
   - **Вшитый 6-пунктовый Pre-Flight чеклист в промпт `Stage 1`:** блокируй типовые замечания `Round 1` заранее (никаких `= null` fail-open портов; `ConfirmationGate` `at1:` JCS SHA-256 отдельно от `idempotencyKey`; атомарный replay-claim до side effects и `fence_token + 1`; потребление `#[\NoDiscard]` в тестах; `0` вертикальных/продуктовых литералов в нейтральных слоях и `skip_violations: {}`; `0` `markTestSkipped` + fail-loud `FLEXCRM_TEST_PG_DSN`).
4. **ЗАКОН СКОРОСТИ («5 минут кодинга ≠ час ожидания»):**
   - На **КАЖДОЙ рядовой карточке `E0.1..E10.5`** категорически **ЗАПРЕЩЕНО** запускать полный `tools/bin/gate --mode=full`, сборку Docker-образов, пересоздание БД-шаблонов с нуля, `vendor/bin/phpunit` при отсутствии локального `vendor/` или писать одноразовые автозагрузчики!
   - Исполнитель проверяет тесты за **`< 1–2s`** исключительно через общий раннер `${FLEXCRM_SUPERVISOR_STATE_DIR}/sup.sh test "$PWD" <TestFile.php ...>` (`fast-phpunit.php` на `php:8.6-fpm-trixie`) + `naming-lint --strict` + `php -l`.
   - Перед отправкой на ревью ты (супервизор) запускаешь **только быстрый дельта-барьер текущей карточки (`<= 15–25 секунд`)**:
     a) сверка `git diff --name-only <BASE_SHA>..<CANDIDATE_SHA>` строго со списком `§2 Locked Write Set` карточки (любой лишний файл или кэш — мгновенный возврат на доработку за 1 секунду без траты ревьюера);
     b) фазовый статический `rg`-фильтр анти-блокеров по диффу (§2 в `EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md`);
     c) `naming-lint` / PHPStan / Deptrac **только по затронутому пакету/модулю**;
     d) PHPUnit **только по тестовым файлам текущей карточки**.
   - Все самые тяжёлые прогоны (сборка Docker `slim`/`heavy`, `FpmPoisonReplacementTest`, `provision-sim` fault-injection и полный 12-шаговый `tools/bin/gate --mode=full` на всех 354+ тестах) выполняются **ТОЛЬКО В КОНЦЕ ПЛАНА (`Phase 11: E11.1..E11.4`)**!

### 3. Таймауты и защита от «тихих» зависаний (`Wall-Clock` + `Idle Watchdog`)
Для каждой карточки бери точный класс и таймаут из таблицы §4 `plan-new/EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md`:
- Исполнение (`Stage 1`): класс `S = 2400s (40 мин)`, класс `M = 3300s (55 мин)`, класс `L = 4200s (70 мин)`, класс `XL = 4500s (75 мин)`. **Живую работающую модель раньше этого лимита не обрывать!**
- `Idle Watchdog`: контролируй пульс (рост лога / изменение файлов в рабочем дереве). Если `540s` (`600s` для `L`, `900s` для `XL`) подряд нет ни байта активности — сетевой стрим завис: немедленно сними зависший процесс, сохрани готовый `git diff` в patch-артефакт и перезапусти шаг (или переключи на failover-селектор при сохранении `executor != reviewer`), не теряя час впустую.
- Независимое ревью (`Stage 2`, на чистом `:ro` архиве `git archive` без `.git`): `1200s–1800s` по таблице §4 (`Idle Watchdog = 420s`).
- Доработка после `Round 1` (`Stage 2b`, если найдены замечания): точечный фикс (`<= 1500s`) -> новый `CANDIDATE_SHA` -> быстрый барьер -> обязательное delta-ревью (`<= 900s`) тем же независимым ревьюером (`MAX_REVIEW_ROUNDS = 2`, никаких бесконечных циклов ревью и никаких неревьюируемых правок!).
- После завершения КАЖДОЙ карточки дописывай строку метрик (`task_id, model, reviewer, verdict, rounds, exec_sec, gate_sec, review_sec, fix_sec, watchdog_restarts`) в `${FLEXCRM_SUPERVISOR_STATE_DIR}/plan-retrospective-log.jsonl` и обновляй `${FLEXCRM_SUPERVISOR_STATE_DIR}/PROGRESS.md`.

### 4. Обязательные встроенные Рубежи (`Checkpoints CP-1 .. CP-6`)
Иди строго последовательно от `E0.1` к `E11.4` и **сразу после слияния каждой из этих 6 карточек автоматически выполняй встроенную рубежную инструкцию** перед переходом к следующей карточке:

1. **После `E0.4` → выполни `CP-1`:** сохрани точные SHA коммитов всех 18 репозиториев `.private-vendor/*` в `${FLEXCRM_SUPERVISOR_STATE_DIR}/vendor-pins.json` и проверь `composer validate` + загрузку провайдеров всех 6 `apps/*` (`<= 45s`).
2. **После `E2.5` → выполни `CP-2` (конец Этапа А «Бетонирование фундамента»):**
   - разово прогони базовый модульный контур тестов и все 9 AST-коллекторов (`<= 3 мин`);
   - **вызови независимого субагента-аудитора со всем текстом промпта `plan-new/prompts/02-SUBAGENT-EFFICIENCY-AND-ANTIDRAG-AUDIT.md`**, примени его точечные калибровки конвейера/таймаутов/кэшей, запиши отчёт в `${FLEXCRM_SUPERVISOR_STATE_DIR}/audits/CP-2.md` и продолжай на `E3.1`.
3. **После `E4.5` → выполни `CP-3`:**
   - разово собери чистый PG 19 `Golden Template` (`flexcrm:template:build`) + `CatalogVerifier V1–V8` + `tools/bin/naming-lint` + Deptrac (`<= 4 мин`);
   - обнови пути владения модулями в `AGENTS.md` (2-уровневые `messenger`/`feed` и `Access`);
   - **вызови субагент самоконтроля `plan-new/prompts/02-SUBAGENT-EFFICIENCY-AND-ANTIDRAG-AUDIT.md`** (`audits/CP-3.md`) и продолжай на `E5.1`.
4. **После `E6.6` → выполни `CP-4`:**
   - запусти целевой интеграционный срез только клеток `central + crm` (7 контуров `Access`, гонки мест `10/10`, золотые векторы калькулятора, `<= 4 мин`);
   - **вызови субагент самоконтроля `plan-new/prompts/02-SUBAGENT-EFFICIENCY-AND-ANTIDRAG-AUDIT.md`** (`audits/CP-4.md`) и продолжай на `E7.1`.
5. **После `E9.5` → выполни `CP-5`:**
   - запусти целевой интеграционный срез `crm + files + verticals` и проверку N−1 контрактов (`<= 4 мин`);
   - **вызови субагент самоконтроля `plan-new/prompts/02-SUBAGENT-EFFICIENCY-AND-ANTIDRAG-AUDIT.md`** (`audits/CP-5.md`) и продолжай на `E10.1`.
6. **На `E11.4` → выполни финальный `CP-6` (ЕДИНСТВЕННЫЙ полный тяжёлый прогон в конце программы):**
   - на неизменяемом `CANDIDATE_SHA` прогони шаги `1..11` `FLEXCRM_PROFILE=m1-mvp tools/bin/gate --mode=pre-signoff --receipt-out=.../pre-gate.json` (все `354+` `*Test.php` со `skipped == 0`, Docker `slim`/`heavy`, `FpmPoisonReplacementTest`, `provision-sim`);
   - собери внешний **Triple Sign-Off** от трёх независимых модельных семейств (`agy/gemini-4-neon-xhigh`, `codex/gpt-6.2-astra xhigh`, `agy/claude-opus-5-5-high`) в `${FLEXCRM_SUPERVISOR_STATE_DIR}/evidence/${CANDIDATE_SHA}/m1-mvp-signoff.json`;
   - запусти финальный шаг `12` (`FLEXCRM_PROFILE=m1-mvp tools/bin/gate --mode=full --signoff-file=... --receipt-out=/tmp/gate.json`) и выдай итоговый отчёт только после полного зелёного прохождения всех 12 шагов.
```
