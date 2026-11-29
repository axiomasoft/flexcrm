# Промпт для запуска Сессии 2 (Финализация плана FlexCRM после Gemini Deep Research)

> Скопируйте блок ниже целиком и вставьте его в **новую сессию** сразу после того, как перезапишете файлы `plan/research/01..14.txt` результатами исследований Gemini Deep Research.

---

```markdown
/goal Заверши полную архитектурную детализацию плана разработки FlexCRM с нуля в `/home/vostrikov/projects/flexcrm/plan/` на основании результатов Gemini Deep Research, которые теперь записаны в `plan/research/01..14.txt`, доведя план до состояния, полностью готового к запуску разработки роем ИИ-агентов (по эталону `edufy/plan/packs-int` v6.0 + аспектных срезов `FLEX-2`).

## 1. Контекст: что УЖЕ сделано в Сессии 1 (прочитай сразу, не переизобретай!)

В Сессии 1 проведён полный аудит предметной области, всех 19 локальных пакетов экосистемы Axioma (`~/projects/packages/*` + `edufy/.private/agentools-platform` + проектируемый `controllm`), архитектуры и планов Edufy (`core-ench` `S00..S18` + `packs-int` v6.0) и функционального наследия `FLEX-2` (без чтения старого кода FlexCRM — **старый код FlexCRM по-прежнему НЕ смотреть!**).

Все результаты Сессии 1 уже зафиксированы в `/home/vostrikov/projects/flexcrm/plan/`:
1. **Корневые архитектурные документы:**
   - `plan/README.md` — индекс, карта 5 макро-клеток, сводная таблица 11 фаз (76 черновых задач).
   - `plan/00-BRIEF-SYNTHESIS.md` — 100% формализация исходного `brief.txt` и `artifacts/from-edufy-agent.md` (все бизнес-идеи, Backend+API-first MVP без фронтенда, триггер провижининга `flex1.ru` + `provision-sim`, 2-уровневый tenant, переключение ролей, AI/MCP-first, отраслевые вертикали, незыблемые инженерные инварианты).
   - `plan/01-SYSTEM-ARCHITECTURE.md` — 5 макро-клеток (`control-plane`, `crm-core`, `office-files`, `comms-social`, `ai-gateway`), структура папок монорепозитория, стек PHP 8.6 / Laravel 13.8 / PG 19 / Redis 7 / Node 26.13.1 / Packman 0.1.2, Clean Architecture + Deptrac, швы роста.
   - `plan/02-DATA-AND-TENANCY-TOPOLOGY.md` — Control Plane vs выделенные PG 19 БД аккаунтов (`tenant-postgres` + Golden Template), 2-уровневый Tenant (`ExtensionRef` + `ltree` + PG 19 `ENABLE+FORCE RLS`), кросс-аккаунтный пользователь Н1–Н4, карта схем БД и ERD.
   - `plan/03-ACCESS-TARIFFS-AND-ROLES.md` — 6-ступенчатый fail-closed конвейер (`Tariffler` слоты и квоты классов A–D × `AzGuard` + DB динамические роли + переключение активной роли + `Vaulter` иерархический ACL папок/документов).
   - `plan/04-AI-MCP-AND-EXTENSIBILITY.md` — MCP `2026-03-26` (`knowkit/mcp-bridge` + паттерн `corex-operations`/`corex-tools` + `AgenTools` L13 + `vaulter-ai` + `KnowKit` RAG/OCR + `ControLLM` + `AgentHub` Rust sidecar + `Proxyma`), платформа вертикалей (`Construction`), конвергенция `CoreX`/`FlexCMS`, L0–L3 AI-контекст.
   - `plan/05-MASTER-ROADMAP-AND-EXECUTION.md` — граф `phase-00..10`, реестр upstream-PR пакетов, ростер и протокол `executor != reviewer` (OS `:ro` sandbox, `CANDIDATE_SHA`, 5-осевой Aspect-Slice Pass).
2. **Верифицированные технические аудиты (`plan/artifacts/`):**
   - `plan/artifacts/from-edufy-agent.md`
   - `plan/artifacts/packages-ecosystem-audit.md` (все 19 пакетов, конфликты версий PHP/L13/PG19/Packman, реальные SPI/таблицы, upstream PR backlog)
   - `plan/artifacts/edufy-patterns-and-plans-audit.md` (`S00..S18` + `packs-int` v6.0 + матрица Adopt/Adapt/Defer/Drop)
   - `plan/artifacts/legacy-flex2-functional-audit.md` (26 доменов, 50 safety-инвариантов, `D1–D51`, 23 квоты, Carry Forward/Modernize/Drop)
3. **Пред-исследовательские доменные спецификации (`plan/domains/01..06.md`)** и **скелеты 11 фаз (`plan/phases/phase-00..10/PHASE.md`)** с явными чеклистами открытых вопросов.
4. **Новые данные (главный вход Сессии 2):** в `plan/research/01..14.txt` (индекс — `plan/research/INDEX.md`) теперь находятся полные отчёты **Gemini Deep Research** по всем 14 критическим темам (конкурентный бенчмарк, 2-уровневый мультиарендный PG 19 + пулинг/fleet-миграции, гибридный RBAC/ABAC/ReBAC + active role + тарифы, DMS/Vaulter ACL + коллаборация/PDF, CRM Core + заявки, динамические задачи/согласования/смарт-процессы, лента/события/аудит/уведомления, мессенджер/обсуждения сущностей, AI/MCP/RAG, тарифы/биллинг/`AiFina`, вертикали/Строительство, Calendar/Attendance ТК РФ, Edufy-шасси/CI/multi-agent, конвергенция `CoreX`/`FlexCMS` + upstream-PR).

## 2. Ключевые правила работы в Сессии 2

- **Береги собственный контекст!** Обязательно используй параллельных субагентов (research + writer + adversarial reviewer) для чтения крупных отчётов `plan/research/01..14.txt`, синтеза доменных спецификаций, генерации DDL/контрактов и написания карточек задач `PX.Y`.
- **Ноль воды, максимум инженерной точности:** формат Markdown + Mermaid, проверяй все SPI/таблицы/конфиги против реальных пакетов в `~/projects/packages/*` и `plan/artifacts/packages-ecosystem-audit.md`, не выдумывай несуществующих классов.
- **Строго Backend & API-first:** фронтенд по-прежнему вне скоупа (только OpenAPI 3.1 + AsyncAPI 3.0 + MCP контракты и готовность к будущему `apps/web-bff`).
- **Никаких строк `flexcrm` в upstream-пакетах:** все доработки `~/projects/packages/*` в Phase 00 — чистые переиспользуемые SPI/плагины.
- **Не нарушай жёсткие инварианты** из `plan/artifacts/from-edufy-agent.md`, `plan/00-BRIEF-SYNTHESIS.md` и `plan/artifacts/legacy-flex2-functional-audit.md` (5 макро-клеток, PG 19 `ENABLE+FORCE RLS`, 0 IO в TX, RFC 8785 JCS, `pg_try_advisory_xact_lock`, Н1–Н4, 50 safety-инвариантов, Zero-AGPL S3, `executor != reviewer`).

## 3. Что необходимо сделать в Сессии 2 (Пошаговый план финализации)

### Шаг 1. Поглощение и синтез всех 14 отчётов `plan/research/01..14.txt`
- Прочитай параллельными субагентами все 14 файлов `plan/research/01..14.txt`.
- Зафиксируй принятые архитектурные решения по КАЖДОМУ открытому вопросу из `plan/domains/01..06.md` и `plan/phases/phase-00..10/PHASE.md` в новом файле **`plan/DECISIONS.md`** (ADR-001..ADR-0NN с явной ссылкой на конкретное исследование, отвергнутые альтернативы и обоснование).
- Обнови и финализируй корневые документы `plan/01..05` и все доменные спецификации `plan/domains/01..06.md` (убрав статус `Pre-Research` и закрыв все секции «Открытые вопросы»).

### Шаг 2. Сквозной 5-осевой Aspect-Slice Pass (до генерации карточек задач!)
Создай в **`plan/specs/`** 5 сквозных замороженных спецификаций, устраняющих все межмодульные коллизии до начала кодирования:
1. `plan/specs/S01-database-ddl-and-rls-matrix.md` — полная физическая схема БД (Control Plane + Golden Template Tenant DB): все PG-схемы, таблицы, колонки, типы, UUIDv7 PK, индексы (`ltree`, `btree_gist`, `pgvector`, `GIN`), политики `ENABLE+FORCE RLS` (и 8-групповая матрица `Billium`), партиционирование, 4-ролевая модель ACL, ownership (`data-ownership.json`).
2. `plan/specs/S02-e2e-flows-and-provisioning-scenarios.md` — трассировка всех сквозных межклеточных потоков (провижининг `flex1.ru` / `provision-sim`, смена тарифа, переключение активной роли, Заявка→Сделка→Задача→Согласование→Документ→Чат→КП/Счёт, MCP HITL-мутация, Строительный наряд→Смета 421/пр→Внешняя отправка).
3. `plan/specs/S03-contracts-rest-wire-events-mcp.md` — единый реестр без коллизий: публичный REST `/api/v1` (OpenAPI 3.1), внутренние Wire RPC контракты 5 макро-клеток, каталог доменных событий (AsyncAPI 3.0) и полный boundary-free каталог MCP-инструментов (`<module>.<verb>_<noun>`).
4. `plan/specs/S04-access-tariffs-roles-and-dms-acl.md` — замороженная матрица прав, системных и динамических ролей, правил `active_role_id`, тарифных слотов/квот `Tariffler` (классы A–D) и иерархического ACL `Vaulter` + `Chatom` + `SocKit`.
5. `plan/specs/S05-safety-invariants-quotas-and-upstream-prs.md` — единый реестр всех release-blocker инвариантов (Edufy `S00..S18` + `FLEX-2` #1–#50 + новые из Deep Research) с привязкой к автотестам, плюс точные спецификации всех upstream-PR в `~/projects/packages/*` (с проверкой против реального кода пакетов!).

### Шаг 3. Эталонные примеры и манифесты (`plan/examples/`)
По образцу `edufy/plan/packs-int/examples/` создай проверенные против реальных SPI референсные артефакты:
- `plan/examples/config/` — эталонные конфиги Laravel для `tenant`, `azguard`, `tariffler`, `vaulter*`, `chatom`, `sockit`, `billium`, `commerz`, `knowkit`, `agentools`, `proxyma` (с учётом closed Options и `packman.schema.auto_load_migrations = false`).
- `plan/examples/migrations/` — эталонные миграции RLS InitPlan, `public.tenant_binding`, `access`, `org`, `vert_construction`.
- `plan/examples/manifests/` — `service.json` для всех 5 макро-клеток, `private-packages.target.json`, `provision-scenarios.json`.
- `plan/examples/contracts/` — ключевые JSON Schema 2020-12 (вкл. `ProvisionAccountCommand`, `EntitlementSnapshot`, boundary-free `McpTool` пример).

### Шаг 4. Развёртывание всех фаз `phase-00..10` в механические карточки задач `PX.Y-<slug>.md`
Для КАЖДОЙ фазы в `plan/phases/phase-00..10/`:
- Финализируй `PHASE.md` (точная таблица задач, DAG, исполнители, ревьюеры, исполнимый bash Exit Gate с `set -euo pipefail`).
- Создай на каждую задачу отдельную механическую карточку **`PX.Y-<slug>.md`** по 6-секционному контракту (`Метаданные` → `§1 Minimal Reads` → `§2 Locked Write Set` → `§3 Step-by-Step Instructions` → `§4 Mandatory Tests & Negative/RLS/Security Invariants` → `§5 Executable Acceptance Gate Commands` → `§6 Independent Reviewer Checklist`).
- Создай **`plan/EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md`** с полной сводной таблицей всех задач `P0.1..P10.N` (ID, Файл, Репозиторий/Клетка, Зависимости, Исполнитель, Независимый Ревьюер `executor != reviewer`, Гейт, Статус), протоколом `CANDIDATE_SHA` / OS `:ro` review sandbox / Double Review на финальной задаче и готовым `/goal`-промптом для супервизора-оркестратора разработки!

### Шаг 5. Независимый Adversarial Audit плана и закрытие замечаний
- Запусти независимого read-only субагента-аудитора для проверки всего финализированного `plan/` по 4 линзам:
  1. Соответствие всем требованиям `brief.txt` и `from-edufy-agent.md` (0 потерь, 0 нарушений).
  2. Консистентность DDL, SPI пакетов (`~/projects/packages/*`), Deptrac-границ и RLS-матриц.
  3. Отсутствие циклов в графе зависимостей `P0.1..P10.N`, соблюдение `executor != reviewer` и `parallel = 1` внутри `flexcrm`.
  4. Отсутствие битых ссылок, корректность Mermaid-диаграмм и исполнимость всех bash-гейтов.
- Устрани все найденные `Blocker`/`Major`, зафиксируй честный реестр закрытия в **`plan/AUDIT-CLOSURE-LEDGER.md`**, обнови `plan/README.md` и заверши сессию отчётом о готовности плана к старту разработки.
```
