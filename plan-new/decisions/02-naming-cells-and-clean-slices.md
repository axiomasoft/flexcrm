# Кластер 02: Стандарт Нейминга, Чистоты Кода и Топологии 6 Клеток (ADR-N07 … ADR-N10)

> **Документ:** `plan-new/decisions/02-naming-cells-and-clean-slices.md`
> **Статус:** Принято и заморожено консилиумом. Опирается на [DECISIONS.md](file:///home/vostrikov/projects/flexcrm/plan-new/DECISIONS.md) и [02-NAMING-AND-CLEAN-CODE-STANDARD.md](file:///home/vostrikov/projects/flexcrm/plan-new/02-NAMING-AND-CLEAN-CODE-STANDARD.md).

---

## 0. Карта кластера

```mermaid
flowchart LR
    N07["ADR-N07<br/>Топология 6 клеток<br/>разведение messenger / feed<br/>33 роли PG"]
    N08["ADR-N08<br/>modules/cell/Module/src<br/>переименование модулей"]
    N09["ADR-N09<br/>Биективный словарь<br/>идентификаторов"]
    N10["ADR-N10<br/>5-шаговое переименование<br/>Rector + security_invoker VIEW<br/>N-1 + naming-lint"]
    N07 -->|"клетка = 1-й сегмент пути"| N08
    N07 -->|"роли и схемы по владельцу"| N09
    N08 -->|"имя модуля = ключ словаря"| N09
    N09 -->|"правила naming-lint"| N10
    N08 -->|"карта переименований"| N10
    N10 -.->|"гейт S13 / S14 / S15"| GATE["tools/bin/gate"]
```

| ADR | Что фиксирует | Конфликты, которые закрывает | Правила AGENTS.md |
|---|---|---|---|
| **N07** | 6 макро-клеток, полное физическое разведение `messenger` и `feed`, 33 роли PG 19 | Удаление `apps/comms`, `comms_social_*`, `comms.*` | S07, S10, S15, S17 |
| **N08** | Двухуровневая раскладка модулей и вертикалей, полный реестр модулей и переименования без тавтологий | CF-02, CF-03, CF-05 | S14, S15 |
| **N09** | Единый биективный словарь: интерфейсы, схемы, GUC, заголовки, MCP, слоты и коды ошибок | CF-04, CF-06, CF-07, CF-08, CF-09, CF-10, CF-12 | S02, S07, S08, S11 |
| **N10** | Безопасная пятишаговая миграция имён: expand → alias → migrate → contract | CF-10 (окно N−1) | S01, S04, S09, S13, S14, S21 |

---

# ADR-N07 · Финальная топология 6 клеток и полное разведение `messenger` / `feed`

**Статус:** Принято, заморожено консилиумом.
**Решение в одной строке:** платформа состоит ровно из 6 макро-клеток `central`, `crm`, `files`, `messenger`, `feed`, `ai`. Клетки `messenger` и `feed` разведены физически по семи осям: роли PG, схемы, Redis, очереди, секреты, Docker-образы, контракты. Ролевая модель кластера PG 19 зафиксирована на 33 ролях (6 канонических префиксов × 5 должностных ролей + 3 узкие служебные роли).

## N07.1 Контекст: дефекты и риски на HEAD `47ff495`

| # | Наблюдение | Источник | Почему это дефект |
|---|---|---|---|
| D1 | Модули мессенджера, уведомлений, ленты и аудита лежат плоско: `modules/{messenger,notifications,feed,audit}/src` | `AGENTS.md`, `DECISIONS.md` §1 (Hard Ban) | Клетка не читается из пути. Коллекторы AST и `ctx slice` не могут однозначно определить владельца (S14, S15) |
| D2 | В ранних планах и черновиках встречаются общие для `messenger` и `feed` сущности: `apps/comms`, `comms-social`, схема `comms.*`, роли `comms_social_*`, MCP-префикс `comms_` | `DECISIONS.md` §1 («6 макро-клеток», «Роли кластера», «PG 19 схемы», «MCP») | Одна роль или схема на две клетки означает общий радиус поражения: компрометация `feed` открывает переписку `messenger`. Независимые релизы и откаты невозможны |
| D3 | Альтернативные имена клеток `control-plane`, `crm-core`, `office-files`, `ai-gateway` в путях и пакетах | `DECISIONS.md` §1 (Hard Ban) | Несколько имён у одной клетки ломают биекцию ADR-N09 и множат алиасы в CI |
| D4 | Риск попадания исходников соседних клеток в Docker-образ | `DECISIONS.md` §1 (Hard Ban) | Нарушает S10 (неизменяемые контейнеры с минимальными правами) и раздувает поверхность атаки |
| D5 | Членство `*_migrator` в `*_maintenance` и `BYPASSRLS` у `runtime` / `worker` | `DECISIONS.md` §1 («Роли кластера», Hard Ban) | Повышение привилегий и обход RLS (S07, S08) |

## N07.2 Решение

### N07.2.1 Шесть клеток: канонические координаты, схемы и модули

| Клетка | Каталог | Composer | PSR-4 | Префикс ролей PG 19 | Принадлежащие схемы | Модули клетки |
|---|---|---|---|---|---|---|
| `central` | `apps/central` | `flexcrm/app-central` | `App\` | `cp` | Контур `flexcrm_control`: `provisioning`, `identity`, `entitlements`, `billing`, `ai_metering`, `marketplace`, `integration`, `meta`, `ext` | `Provisioning`, `Identity`, `Entitlements`, `AiMetering`, `Billing` |
| `crm` | `apps/crm` | `flexcrm/app-crm` | `App\` | `crm_core` | Контур `acc_<hex>`: `org`, `access`, `settings`, `entities`, `views`, `projects`, `boards`, `smart_process`, `workflows`, `sales`, `tasks`, `calendar`, `attendance`, `commerce`, `mod`, `vert_<slug>`, а также базовые `meta`, `ext`, `integration` | `Organization`, `Access`, `Settings`, `EntityDirectory`, `SavedViews`, `Projects`, `Boards`, `Sales`, `SmartProcesses`, `Workflows`, `Tasks`, `Calendar`, `Attendance`, `Commerce`, `VerticalHost`, `Marketing` *(резерв)* + `modules/verticals/{Construction,Hospitality,Clinics,Logistics}` |
| `files` | `apps/files` | `flexcrm/app-files` | `App\` | `office_files` | Контур `acc_<hex>`: `files` | `DocumentVault`, `Collab`, `Spreadsheets`, `DocumentTemplates` |
| `messenger` | `apps/messenger` | `flexcrm/app-messenger` | `App\` | `messenger` | Контур `acc_<hex>`: `messenger`, `notifications` | `Messenger`, `Notifications` |
| `feed` | `apps/feed` | `flexcrm/app-feed` | `App\` | `feed` | Контур `acc_<hex>`: `feed`, `audit` | `Feed`, `Audit` |
| `ai` | `apps/ai` | `flexcrm/app-ai` | `App\` | `ai_gateway` | Контур `acc_<hex>`: `ai`, `ai_agt`, `ai_knk`, `ai_pxm` | `AgentRuntime`, `ExternalEgress`, `McpHub`, `KnowledgeRag`, `OfficeAiBridge` |

> [!NOTE]
> **Каноническое владение схемами в обоих контурах БД (1 схема = 1 владелец):**
> - В управляющей БД `flexcrm_control` все схемы (`provisioning`, `identity`, `entitlements`, `billing`, `ai_metering`, `marketplace`, `integration`, `meta`, `ext`) принадлежат `cp_owner` (клетка `central`).
> - В тенантной БД `acc_<hex>` базовые инфраструктурные схемы `meta` (включая `meta.schema_migrations`), `ext` и базовая `integration` принадлежат `crm_core_owner`, а все модульные схемы принадлежат `*_owner`-роли клетки соответствующего модуля (`crm_core_owner` для модулей `crm` и вертикалей, `office_files_owner` для `files`, `messenger_owner` для `messenger` и `notifications`, `feed_owner` для `feed` и `audit`, `ai_gateway_owner` для `ai`, `ai_agt`, `ai_knk`, `ai_pxm`). В `public` допускается только маркер `public.tenant_binding` при `REVOKE CREATE ON SCHEMA public FROM PUBLIC`.

```mermaid
flowchart TB
    subgraph EDGE["net-edge"]
        GW["Ingress / Reverb :8081"]
    end
    subgraph MESH["net-mesh: Wire HTTP RPC, FlexCrm-* подпись"]
        C["central<br/>roles cp_*"]
        R["crm<br/>roles crm_core_*"]
        F["files<br/>roles office_files_*"]
        M["messenger<br/>roles messenger_*"]
        FD["feed<br/>roles feed_*"]
        A["ai<br/>roles ai_gateway_*"]
    end
    subgraph DATA["net-data, internal"]
        CTRL[("flexcrm_control<br/>cp_owner")]
        ACC[("acc_hex: модульные схемы по клеткам<br/>meta, ext, integration -> crm_core_owner<br/>+ public.tenant_binding")]
        RM[("Redis messenger")]
        RF[("Redis feed")]
    end
    GW --> C & R & F & M & FD & A
    C --> CTRL
    R & F & M & FD & A --> ACC
    M --> RM
    FD --> RF
    M <-->|"только Wire + outbox"| FD
```

### N07.2.2 Полное физическое разведение `messenger` и `feed`

Клетки `messenger` и `feed` полностью разводятся по семи независимым осям:

| Ось | `messenger` | `feed` | Инвариант изоляции |
|---|---|---|---|
| Роли PG | `messenger_{owner,migrator,maintenance,runtime,worker}` | `feed_{owner,migrator,maintenance,runtime,worker}` | Роль одной клетки не имеет `USAGE` на схемы другой и не состоит в её ролях |
| Схемы | `messenger`, `notifications` | `feed`, `audit` | `pg_namespace.nspowner` = `<cell>_owner` своей клетки |
| Redis | Отдельный инстанс или изолированный ACL-пользователь, ключи `{accountId}` | Свой инстанс или изолированный ACL-пользователь | Нет общего ACL-пользователя и пересекающихся префиксов ключей |
| Очереди и outbox | Свои очереди, воркеры и outbox | Свои очереди, воркеры и outbox | Воркер клетки получает только свои intents (S06 fencing) |
| Секреты | Свой ключ HMAC для Wire, свой DSN, свой Redis ACL | Свой ключ HMAC для Wire, свой DSN, свой Redis ACL | Ротация секретов одной клетки не затрагивает другую |
| Docker-образ | `cell-slim`: `apps/messenger` + `modules/messenger/**` + `packages/*` | `cell-slim`: `apps/feed` + `modules/feed/**` + `packages/*` | В образе 0 файлов чужих `apps/*` и `modules/<other-cell>/*` (S10) |
| Контракты | `contracts/messenger/` | `contracts/feed/` | Обмен только через подписанный Wire и события outbox, 0 общих таблиц и 0 cross-schema `SELECT` |

```mermaid
flowchart LR
    subgraph MSG["Клетка messenger"]
        MA["apps/messenger"] --> MM["modules/messenger/Messenger<br/>modules/messenger/Notifications"]
        MM --> MS[("schemas: messenger, notifications")]
        MM --> MQ["queues + outbox messenger"]
        MM --> MR[("Redis messenger")]
    end
    subgraph FED["Клетка feed"]
        FA["apps/feed"] --> FM["modules/feed/Feed<br/>modules/feed/Audit"]
        FM --> FS[("schemas: feed, audit")]
        FM --> FQ["queues + outbox feed"]
        FM --> FR[("Redis feed")]
    end
    MQ -- "Wire POST /internal/v1/feed/..." --> FA
    FQ -- "Wire POST /internal/v1/messenger/..." --> MA
    MS -. "запрещено: общий доступ" .- FS
```

### N07.2.3 Тридцать три фиксированные роли кластера PG 19

Единственным источником ролевой топологии является `ClusterRoleCatalog`. Кластер PG 19 содержит ровно **33 фиксированные роли**:
- **30 ролей клеток:** 6 канонических префиксов (`cp`, `crm_core`, `office_files`, `messenger`, `feed`, `ai_gateway`) × 5 должностных ролей (`owner`, `migrator`, `maintenance`, `runtime`, `worker`).
- **3 узкие служебные роли:** `org_tree_reader`, `flexcrm_archiver`, `flexcrm_replicator`.

| Роль | Назначение | `LOGIN` | `BYPASSRLS` | Ограничения и инварианты |
|---|---|---|---|---|
| `<p>_owner` | Владеет схемами и объектами своей клетки | Нет | Нет | Источник `SECURITY DEFINER` функций с закреплённым `SET search_path = pg_catalog, <owned_schema>, pg_temp` без `public` (S07) |
| `<p>_migrator` | Выполняет DDL через `SET ROLE <p>_owner` | Да | Нет | **Не состоит** в `<p>_maintenance` |
| `<p>_maintenance` | `VACUUM`, `ANALYZE`, `REINDEX` через привилегию PG 19 `MAINTAIN` (ADR-N34) | Да | Нет | DML на пользовательские таблицы не разрешён |
| `<p>_runtime` | DML веб-запросов, `SET LOCAL flexcrm.*` | Да | Нет | Подчиняется `ENABLE + FORCE RLS`, `search_path = pg_catalog` |
| `<p>_worker` | Outbox, очереди, планировщик | Да | Нет | Подчиняется `ENABLE + FORCE RLS`, `search_path = pg_catalog` |
| `org_tree_reader` | Узкое чтение орг-дерева `ltree` | Да | Нет | Только `SELECT` на проекцию дерева `org` |
| `flexcrm_archiver` | Архивирование и purge под контролем custody и PITR (S12) | Да | Нет | Без прав на DDL; работает только через проверенные custody/PITR процедуры |
| `flexcrm_replicator` | Логическая и физическая репликация | Да | Нет | `REPLICATION`, без DML на таблицы данных |

### N07.2.4 Изоляция Composer и контейнеров

1. Внутри `packages/*` и `modules/*/*` запрещены локальные каталоги `vendor/` и ручные автозагрузчики `spl_autoload_register` (`packages/kernel/vendor/` и `packages/runtime/src/bootstrap.php` подлежат удалению).
2. Заброшенный каталог `apps/comms/` удаляется полностью.
3. В `autoload_psr4.php` одной клетки физически отсутствуют классы модулей другой клетки (`apps/feed` не видит классы `crm` или `messenger`).
4. Prod-сборка образа выполняет:
   `COMPOSER_MIRROR_PATH_REPOS=1 composer install --working-dir=apps/<cell> --no-dev --prefer-dist --classmap-authoritative`
5. CLI `tools/bin/workspace lock:verify-consistent` проверяет синхронность версий сторонних пакетов между всеми 6 `apps/*/composer.lock`, наличие `"php": "^8.6"`, `"dont-discover": ["*"]` и отсутствие `SHADOW_DEPENDENCY` / `DEV_DEPENDENCY_IN_PROD` в `composer-dependency-analyser`.

## N07.3 Точные контракты и регулярные выражения

```regex
# Имя клетки (одновременно сегмент apps/ и modules/)
^(central|crm|files|messenger|feed|ai)$

# Composer-пакет клетки
^flexcrm/app-(central|crm|files|messenger|feed|ai)$

# 33 роли кластера: ровно 33 совпадения в pg_roles
^(?:(?:cp|crm_core|office_files|messenger|feed|ai_gateway)_(?:owner|migrator|maintenance|runtime|worker)|org_tree_reader|flexcrm_archiver|flexcrm_replicator)$

# Запрещённые токены топологии (поиск по apps/, modules/, contracts/, docker/, architecture/manifests/)
\b(?:apps/comms|control-plane|crm-core|office-files|comms-social|ai-gateway|comms_social_[a-z]+|comms\.[a-z_]+)\b
```

Канонические SQL-инварианты:

```sql
-- I1. Ровно 33 роли кластера
SELECT count(*) = 33 FROM pg_roles
WHERE rolname ~ '^(?:(?:cp|crm_core|office_files|messenger|feed|ai_gateway)_(?:owner|migrator|maintenance|runtime|worker)|org_tree_reader|flexcrm_archiver|flexcrm_replicator)$';

-- I2. Ни у одной runtime- или worker-роли нет BYPASSRLS
SELECT rolname FROM pg_roles
WHERE rolname ~ '_(runtime|worker)$' AND rolbypassrls;          -- ожидается 0 строк

-- I3. Ни один migrator не состоит в maintenance
SELECT r.rolname, m.rolname FROM pg_auth_members am
JOIN pg_roles r ON r.oid = am.member
JOIN pg_roles m ON m.oid = am.roleid
WHERE r.rolname ~ '_migrator$' AND m.rolname ~ '_maintenance$';  -- 0 строк

-- I4. Схемы messenger и feed не пересекаются по привилегиям
SELECT n.nspname, g.grantee FROM pg_namespace n,
LATERAL aclexplode(n.nspacl) a JOIN pg_roles g ON g.oid = a.grantee
WHERE (n.nspname IN ('messenger','notifications') AND g.rolname LIKE 'feed\_%')
   OR (n.nspname IN ('feed','audit') AND g.rolname LIKE 'messenger\_%'); -- 0 строк

-- I5. В acc_<hex> базовые схемы meta, ext, integration принадлежат crm_core_owner,
-- а каждая модульная схема принадлежит *_owner своей клетки
SELECT n.nspname, r.rolname AS owner
FROM pg_namespace n
JOIN pg_roles r ON r.oid = n.nspowner
WHERE n.nspname NOT LIKE 'pg_%' AND n.nspname <> 'information_schema';
```

## N07.4 Отвергнутые альтернативы

| Альтернатива | Почему отвергнута |
|---|---|
| Единая клетка `apps/comms` (мессенджер + лента) | Hard Ban. Общий радиус поражения, общий релизный цикл и общая роль `comms_social_*` |
| Общие роли `comms_social_*` при раздельных схемах | Hard Ban. Раздельные схемы без раздельных ролей не дают изоляции: `GRANT` у роли общий |
| Общая схема `comms.*` с RLS по типу записи | Hard Ban. Нарушает закон «1 схема = 1 владелец», RLS не заменяет границу владения |
| Имена `control-plane`, `crm-core`, `office-files`, `ai-gateway` для каталогов и пакетов | Hard Ban. Ломают биекцию ADR-N09. Физические имена `cp`, `crm_core`, `office_files`, `ai_gateway` закреплены исключительно за префиксами ролей PG 19 в `ClusterRoleCatalog` |
| Монорепо-образ с исходниками всех клеток | Hard Ban и нарушение S10 |
| Более 6 клеток (вынос `notifications` или `audit` в отдельные сервисы) | Лишние сетевые переходы и просадка дедлайн-бюджетов Wire (`>= 201ms` у caller). `Notifications` структурно принадлежит `messenger`, `Audit` — `feed` |

## N07.5 Последствия

- Независимые деплой, откат и ротация секретов для `messenger` и `feed`. Радиус поражения ограничен одной клеткой.
- Владение однозначно выводится из пути, схемы и роли, поэтому `S15` и `tools/bin/ctx locate` дают детерминированный ответ.
- Межклеточные чтения идут только через подписанный Wire или outbox, что требует батчинга (`EntityAuthority` до 100 элементов, ADR-N12).
- 33 роли требуют 33 изолированных наборов секретов, генерируемых и валидируемых строго из `ClusterRoleCatalog`.

## N07.6 Критерии верификации

| # | Проверка | Как проверить | Порог |
|---|---|---|---|
| V-N07-1 | Каталог `apps/` содержит ровно 6 клеток | `ls apps/` сравнить с regex клетки; отсутствие `apps/comms/` | 6 из 6, 0 лишних |
| V-N07-2 | Composer-имена и синхронность lock-файлов | `tools/bin/workspace lock:verify-consistent` + `composer validate` | 100% |
| V-N07-3 | 33 роли PG 19 и инварианты I1–I5 | Выполнение SQL-проверок I1–I5 на стенде PG 19 (`flexcrm_control` и `acc_<hex>`) | 100% совпадение |
| V-N07-4 | Разведение Redis и очередей | Проверка конфигов `apps/{messenger,feed}/config/*` на разные DSN и ACL | 0 общих |
| V-N07-5 | Чистота Docker-образов | Список файлов образа против allowlist клетки | 0 чужих путей |
| V-N07-6 | Нет запрещённых токенов | `tools/bin/naming-lint` (правило `topology.banned_tokens`) | 0 нарушений |
| V-N07-7 | Контракты разделены | Существуют `contracts/messenger/` и `contracts/feed/`, нет cross-ссылок на схемы | 0 нарушений |

---

# ADR-N08 · Двухуровневая раскладка `modules/<cell>/<Module>/src` и переименование модулей

**Статус:** Принято.
**Решение в одной строке:** любой продуктовый модуль лежит строго на 2 уровнях вложенности в `modules/<cell>/<Module>/src/{Domain,Application,Infrastructure,Presentation}`, имеет PSR-4 `FlexCrm\Modules\<Module>\` (клетка в namespace **не** кодируется) и Composer `flexcrm/mod-<kebab-slug>`. Вертикали лежат в `modules/verticals/<Vertical>/src/...`, PSR-4 `FlexCrm\Verticals\<Vertical>\`, Composer `flexcrm/vertical-<kebab-slug>`.

## N08.1 Контекст: дефекты на HEAD `47ff495`

| # | Дефект | Источник |
|---|---|---|
| D1 | Плоские `modules/{messenger,notifications,feed,audit}/src`: отсутствует уровень `<Module>` | `DECISIONS.md` §1 (Hard Ban), `AGENTS.md` |
| D2 | Конкурирующие схемы namespace в отчётах: `FlexCrm\<Cell>\<Mod>\` против `FlexCrm\Modules\<Mod>\` | CF-02 |
| D3 | Конкурирующие имена Composer: `flexcrm/cell-*` против `flexcrm/app-*` / `flexcrm/mod-*` | CF-03 |
| D4 | Смесь архетипов сценариев: `*Operation::handle()`, `*CommandHandler`, `*QueryHandler` и голые глаголы | CF-05, `DECISIONS.md` §1 («Классы сценариев») |
| D5 | Бессмысленная вложенность `Infrastructure/Persistence/Http/` и 41+ транспортных/HTTP/MCP файлов внутри `Infrastructure/` | `DECISIONS.md` §1 (Hard Ban), `02-NAMING-AND-CLEAN-CODE-STANDARD.md` §3.4 |
| D6 | Тавтологии и избыточные префиксы в именах модулей: `Crm` внутри клетки `crm`, `AccessControl`, `SaasBilling`, `GlobalIdentity`, `OrgStructure`, `TenantCommerce`, `OfficeCollab`, `DynamicProcesses` | `DECISIONS.md` ADR-N08 |
| D7 | Прямые импорты `Vertical → Vertical` и `Core Module → Vertical` (`cns.*` внутри `Access` / `DocumentVault`) | `DECISIONS.md` §1 («Раскладка вертикалей») |
| D8 | AST-коллекторы не поддерживали двухуровневые модули и `Infrastructure/Persistence/Http/` | ADR-N35 (S14) |

## N08.2 Решение

### N08.2.1 Каноническое дерево модуля (`Adaptive Clean Slice`)

```text
modules/<cell>/<Module>/                 # или modules/verticals/<Vertical>/
├── composer.json                        # <= 60 LOC; зависит только от flex-kernel, flex-sdk, модулей своей клетки (или Contracts crm для вертикалей)
├── database/
│   └── migrations/                      # Packman SchemaSet (auto_load_migrations = false)
├── resources/
│   └── schemas/                         # Дополнительные JSON Schema / Blueprints
├── tests/
│   ├── Unit/
│   ├── Contract/
│   └── Feature/
└── src/
    ├── <Module>Manifest.php             # Реализует ModuleManifest (или VerticalModuleContract); <= 250 LOC; 0 I/O и состояния
    ├── Contracts/                       # <= 120 LOC на файл; виден только модулям СВОЕЙ клетки; межмодульный шов (in-tx-allowlist.json)
    │   ├── <Role>.php                   # Чистое ролевое имя интерфейса без *Port/*Interface/*Contract
    │   └── Dto/                         # final readonly DTO для межмодульных контрактов
    ├── Domain/                          # @deptrac-internal; чистый PHP 8.6 + AllowedDomainLibraries; 0 Laravel/PDO/Redis/HTTP
    │   ├── Contracts/                   # Чистые интерфейсы репозиториев и доменных контрактов (DealRepository)
    │   ├── Models/                      # Агрегаты и сущности (final class Deal, без суффикса Entity)
    │   ├── ValueObjects/                # final readonly class (Money, QuietHours, без VO)
    │   ├── Enums/                       # BackedEnum без суффикса Enum (DealStatus)
    │   ├── Events/                      # Доменные события (<Entity><PastParticiple>: DealStageChanged)
    │   ├── Policies/                    # final readonly class <Concept>Policy (методы can*/assert*)
    │   ├── Services/                    # final readonly class <Concept>{Calculator,Matcher,Evaluator}
    │   └── Problems/                    # Ровно 1 класс: final class <Module>Problem extends DomainProblem
    ├── Application/                     # @deptrac-internal; сценарии и координация; 0 прямого SQL/HTTP
    │   ├── Contracts/                   # Исходящие интерфейсы-шлюзы (EgressGateway, TariffGate, DigestMailer, UploadSessionStore)
    │   ├── Actions/                     # Мутации: <VerbNoun>Action::execute(<VerbNoun>Input $in, OperationContext $ctx): <VerbNoun>Output (#[\NoDiscard])
    │   ├── Queries/                     # Чтение: <Get|List|Search|Check|Resolve|Find><Noun>Query::execute(...) (#[\NoDiscard])
    │   ├── Services/                    # Координаторы: <Concept>Service
    │   ├── Dtos/                        # final readonly class <UseCase>{Input,Output,Item}
    │   ├── Listeners/                   # <Verb><Noun>On<Event>Listener::handle()
    │   ├── Projectors/                  # <ReadModel>Projector::on<Event>()
    │   └── Jobs/                        # <Verb><Noun>Job (#[Queue], #[Tries], #[Timeout])
    ├── Infrastructure/                  # @deptrac-internal; СТРОГО исходящие (driven) адаптеры; 0 Controller/Request/Routes/Mcp
    │   ├── Persistence/                 # Pg<Aggregate>Repository, Eloquent/<Entity>Record
    │   ├── Adapters/                    # <TechOrVendor><Contract> (ProxymaEgressGateway, WireEntityAuthority, RedisAclCache)
    │   ├── Outbox/                      # Реализации outbox-публикаторов / консьюмеров
    │   ├── Mappers/                     # Внутренние SQL-гидраторы (final readonly class)
    │   └── Providers/                   # Максимум 1 <Module>ServiceProvider.php (<= 150 LOC) только для вендорных движков
    └── Presentation/                    # @deptrac-internal; СТРОГО входящие (driving) адаптеры; запрещён импорт Infrastructure\
        ├── Http/{Controllers,Requests,Resources,Routes}/   # Только для потоковых/нестандартных протоколов (TUS, Hocuspocus, SSE/Stream)
        ├── Wire/                        # Нестандартные Wire-адаптеры (стандартные автогенерируются из #[ExposeWire])
        ├── Mcp/                         # Нестандартные MCP-адаптеры (стандартные автогенерируются из #[ExposeMcp])
        ├── Broadcast/                   # Reverb ChannelAuthorizer
        └── Console/                     # Artisan CLI команды (напр. SyncSheetsTariffCommand)
```

```mermaid
flowchart TB
    P["Presentation<br/>REST · Wire · MCP · Stream<br/>из #[ExposeRest|Wire|Mcp]"] --> APP
    subgraph APP["Application"]
        ACT["Actions: VerbNounAction::execute"]
        QRY["Queries: Get|List|SearchNounQuery::execute"]
        SVC["Services: *Service"]
        ACON["Contracts"]
    end
    APP --> DOM
    subgraph DOM["Domain"]
        ENT["Models / ValueObjects / Events / Problems"]
        DCON["Contracts: DealRepository ..."]
    end
    INF["Infrastructure<br/>PgDealRepository · WireEntityAuthority · RedisAclCache"] -. "implements" .-> DCON
    INF -. "implements" .-> ACON
```

**Матрица использования `interface` против `final readonly class`:**
- **Обязателен `interface`** (строго чистое ролевое имя без суффиксов):
  1. Репозиторий транзакционного агрегата (`Domain/Contracts/DealRepository`, 1 на агрегат).
  2. Узкий Read-Query интерфейс (CQRS Fast-Track, `Application/Contracts/`).
  3. Межмодульный шов в `src/Contracts/` (под контролем `in-tx-allowlist.json`).
  4. Внешний сетевой/файловый I/O шлюз (точка вызова `ExternalIoGuard::assertOutsideTransaction()`).
  5. Адаптер к `.private-vendor/*` (`Vaulter*`, `Chatom`, `SocKit`, `Commerz`, `Proxyma`, `Tariffler`, `AzGuard`).
- **Строго `final readonly class` без интерфейса:**
  1. Доменные политики и калькуляторы (`Domain/Policies/`, `Domain/Services/`).
  2. Сценарии `*Action`, `*Query`, `*Service` (`Application/{Actions,Queries,Services}/`).
  3. Внутренние SQL-гидраторы и мапперы (`Infrastructure/Mappers/`).

**Исправление `tools/deptrac/layers.yaml`:**
В прежнем `layers.yaml` слой `Presentation` не имел доступа к `ChassisRuntimeWireOutbox` и имел доступ к `Infrastructure`, что спровоцировало помещение 21 контроллера, 8 реквестов, 7 роут-файлов и 10 MCP-контрибьюторов в `Infrastructure/`. В новом `tools/deptrac/layers.yaml`:
- Шасси разделено на `ChassisTransportRuntime` (`packages/wire` + транспортная часть `packages/runtime`) и `ChassisPersistenceOutbox` (`packages/outbox` + `Database`/`Outbox` часть `packages/runtime`).
- `Presentation` получает доступ к `[Application, Domain, Contracts, ChassisKernel, FlexSdk, ChassisTransportRuntime, Framework, AllowedDomainLibraries]`.
- Ребро **`Presentation -> Infrastructure` удалено полностью**.
- Парный `tools/deptrac/cells.yaml` запрещает кросс-клеточные импорты между 6 клетками и ограничивает `modules/verticals/*` зависимостями только от `FlexSdk` и `Contracts` модулей клетки `crm`.

### N08.2.2 Сигнатуры сценариев

```php
// Мутация
#[Operation(/* … */), ExposeRest(/* … */), ExposeWire(/* … */), ExposeMcp(/* … */)]
final readonly class MoveDealStageAction
{
    #[\NoDiscard]
    public function execute(MoveDealStageInput $in, OperationContext $ctx): MoveDealStageOutput { /* … */ }
}

// Чтение
#[Operation(/* … */), ExposeRest(/* … */), ExposeMcp(/* … */)]
final readonly class ListDealsQuery
{
    #[\NoDiscard]
    public function execute(ListDealsInput $in, OperationContext $ctx): ListDealsOutput { /* … */ }
}
```

Бизнес-логика не дублируется в Controller, Wire и MCP. Все три транспорта генерируются декларативно из атрибутов `FlexCrm\Sdk\Operation\*` через build-time `ManifestCompiler` / `ops-compile` и `OperationPipeline` (`Tx0 -> Tx1 -> Tx0`, ADR-N02, ADR-N03). Входная валидация `#[FromRoute]` / `#[FromQuery]` и лексический анти-граничный фильтр выполняются через `StrictJsonLexicalGuard` и `*Input` DTO; передача route/query-ключа в REST JSON body отвергается с `400`.

### N08.2.3 Полный реестр модулей всех 6 клеток и переименования без тавтологий

#### Полная таблица модулей и вертикалей монорепозитория

| Клетка | Было (`HEAD = 47ff495`) | Стало (`plan-new`) | Composer | Корневой PHP Namespace | `<domain>` | Схема PG | Действие |
|---|---|---|---|---|---|---|---|
| `central` | `modules/central/Provisioning` | `modules/central/Provisioning` | `flexcrm/mod-provisioning` | `FlexCrm\Modules\Provisioning\` | `provisioning` | `provisioning` | Добавить `composer.json` и `Manifest` |
| `central` | `modules/central/GlobalIdentity` | `modules/central/Identity` | `flexcrm/mod-identity` | `FlexCrm\Modules\Identity\` | `identity` | `identity` | Переименовать (убрать `Global`) |
| `central` | `modules/central/Entitlements` | `modules/central/Entitlements` | `flexcrm/mod-entitlements` | `FlexCrm\Modules\Entitlements\` | `entitlements` | `entitlements` | Добавить `composer.json` и `Manifest` |
| `central` | `modules/central/AiMetering` | `modules/central/AiMetering` | `flexcrm/mod-ai-metering` | `FlexCrm\Modules\AiMetering\` | `ai_metering` | `ai_metering` | Добавить `composer.json` и `Manifest` |
| `central` | `modules/central/SaasBilling` | `modules/central/Billing` | `flexcrm/mod-billing` | `FlexCrm\Modules\Billing\` | `billing` | `billing` | Переименовать (убрать `Saas`); сохранить N−1 `AiFinaExportPort` |
| `crm` | `modules/crm/OrgStructure` | `modules/crm/Organization` | `flexcrm/mod-organization` | `FlexCrm\Modules\Organization\` | `org` | `org` | Переименовать; вынести настройки в `Settings` |
| `crm` | `AccessControl` *(ранее `modules/crm/Access`)* | `modules/crm/Access` | `flexcrm/mod-access` | `FlexCrm\Modules\Access\` | `access` | `access` | Переименование `AccessControl -> Access`; убрать `SystemRoleCatalogDefinition` в пользу SPI `AzGuard` |
| `crm` | *(внутри `OrgStructure`)* | `modules/crm/Settings` | `flexcrm/mod-settings` | `FlexCrm\Modules\Settings\` | `settings` | `settings` | Выделение 7-уровневого каскада + Outbox-репликации |
| `crm` | *(разбросано по модулям)* | `modules/crm/EntityDirectory` | `flexcrm/mod-entity-directory` | `FlexCrm\Modules\EntityDirectory\` | `entities` | `entities` | Выделение `EntityAuthority`, `entity_links`, `EntityTypeRegistry` |
| `crm` | *(внутри `Tasks`)* | `modules/crm/SavedViews` | `flexcrm/mod-saved-views` | `FlexCrm\Modules\SavedViews\` | `views` | `views` | Выделение платформенного движка сохранённых представлений |
| `crm` | *(внутри `Tasks` / в плане)* | `modules/crm/Projects` | `flexcrm/mod-projects` | `FlexCrm\Modules\Projects\` | `projects` | `projects` | Выделение `ProjectSpaces` с автосвязкой Задач, Диска, Чата и Ленты |
| `crm` | *(внутри модулей)* | `modules/crm/Boards` | `flexcrm/mod-boards` | `FlexCrm\Modules\Boards\` | `boards` | `boards` | Выделение универсальных досок + LexoRank Base-62 + `Automation` |
| `crm` | `modules/crm/Crm` | `modules/crm/Sales` | `flexcrm/mod-sales` | `FlexCrm\Modules\Sales\` | `sales` | `sales` | Убрать тавтологию `crm.crm.*` |
| `crm` | `modules/crm/DynamicProcesses` | `modules/crm/SmartProcesses` | `flexcrm/mod-smart-processes` | `FlexCrm\Modules\SmartProcesses\` | `smart_process` | `smart_process` | Сплит конструктора сущностей (`0` runtime DDL) |
| `crm` | `modules/crm/DynamicProcesses` | `modules/crm/Workflows` | `flexcrm/mod-workflows` | `FlexCrm\Modules\Workflows\` | `workflows` | `workflows` | Сплит графового BPM-движка согласований |
| `crm` | `modules/crm/Tasks` | `modules/crm/Tasks` | `flexcrm/mod-tasks` | `FlexCrm\Modules\Tasks\` | `tasks` | `tasks` | Вынести `WakeupDriver`, `SavedViews`, `WorkCalendar` |
| `crm` | `modules/crm/Calendar` | `modules/crm/Calendar` | `flexcrm/mod-calendar` | `FlexCrm\Modules\Calendar\` | `calendar` | `calendar` | Принять владение `work_calendars` (РФ) |
| `crm` | `modules/crm/Attendance` | `modules/crm/Attendance` | `flexcrm/mod-attendance` | `FlexCrm\Modules\Attendance\` | `attendance` | `attendance` | Замена префикса `att.*` → `attendance.*` |
| `crm` | `modules/crm/TenantCommerce` | `modules/crm/Commerce` | `flexcrm/mod-commerce` | `FlexCrm\Modules\Commerce\` | `commerce` | `commerce` | Переименовать (убрать `Tenant`) |
| `crm` | `modules/crm/VerticalHost` | `modules/crm/VerticalHost` | `flexcrm/mod-vertical-host` | `FlexCrm\Modules\VerticalHost\` | `vertical_host` | `mod` | Единый `app-manifest.v2` и `AppPlacements` |
| `crm` | *(резерв)* | `modules/crm/Marketing` | `flexcrm/mod-marketing` | `FlexCrm\Modules\Marketing\` | `marketing` | — | Замена префикса `mkg.*` → `marketing.*` |
| `files` | `modules/files/DocumentVault` | `modules/files/DocumentVault` | `flexcrm/mod-document-vault` | `FlexCrm\Modules\DocumentVault\` | `files` | `files` | Починить PSR-4 у 2 классов `Vaulter` |
| `files` | `modules/files/OfficeCollab` | `modules/files/Collab` | `flexcrm/mod-collab` | `FlexCrm\Modules\Collab\` | `collab` | `files` | Переименовать (убрать `Office`) |
| `files` | `modules/files/Spreadsheets` | `modules/files/Spreadsheets` | `flexcrm/mod-spreadsheets` | `FlexCrm\Modules\Spreadsheets\` | `sheets` | `files` | Перенести CLI-команду из `apps/files/bootstrap/providers.php` |
| `files` | `modules/files/DocumentTemplates` | `modules/files/DocumentTemplates` | `flexcrm/mod-document-templates` | `FlexCrm\Modules\DocumentTemplates\` | `templates` | `files` | Убрать контроллеры из `Infrastructure/` |
| `messenger` | `modules/messenger` *(плоский)* | `modules/messenger/Messenger` | `flexcrm/mod-messenger` | `FlexCrm\Modules\Messenger\` | `messenger` | `messenger` | Поднять на 2-й уровень + вернуть `Erasure` из `audit` |
| `messenger` | `modules/notifications` *(плоский)* | `modules/messenger/Notifications` | `flexcrm/mod-notifications` | `FlexCrm\Modules\Notifications\` | `notifications` | `notifications` | Поднять на 2-й уровень + перенести `audit.ntf_*` в `notifications` |
| `feed` | `modules/feed` *(плоский)* | `modules/feed/Feed` | `flexcrm/mod-feed` | `FlexCrm\Modules\Feed\` | `feed` | `feed` | Поднять на 2-й уровень; переименовать `social` → `feed` |
| `feed` | `modules/audit` *(плоский)* | `modules/feed/Audit` | `flexcrm/mod-audit` | `FlexCrm\Modules\Audit\` | `audit` | `audit` | Поднять на 2-й уровень (передать `Erasure` в `Messenger`) |
| `ai` | `modules/ai/AgentRuntime` | `modules/ai/AgentRuntime` | `flexcrm/mod-agent-runtime` | `FlexCrm\Modules\AgentRuntime\` | `agents` | `ai`, `ai_agt` | Добавить `composer.json` и `Manifest` |
| `ai` | `modules/ai/ExternalEgress` | `modules/ai/ExternalEgress` | `flexcrm/mod-external-egress` | `FlexCrm\Modules\ExternalEgress\` | `egress` | `ai_pxm` | Добавить `composer.json` и `Manifest` |
| `ai` | `modules/ai/McpHub` | `modules/ai/McpHub` | `flexcrm/mod-mcp-hub` | `FlexCrm\Modules\McpHub\` | `mcp` | `ai` | Перенести MCP в `OperationPipeline` |
| `ai` | `modules/ai/KnowledgeRag` | `modules/ai/KnowledgeRag` | `flexcrm/mod-knowledge-rag` | `FlexCrm\Modules\KnowledgeRag\` | `knowledge` | `ai_knk` | Добавить `composer.json` и `Manifest` |
| `ai` | `modules/ai/OfficeAiBridge` | `modules/ai/OfficeAiBridge` | `flexcrm/mod-office-ai-bridge` | `FlexCrm\Modules\OfficeAiBridge\` | `office_ai` | `ai` | Добавить `composer.json` и `Manifest` |
| `verticals` | `modules/verticals/Construction` (+ план) | `modules/verticals/{Construction,Hospitality,Clinics,Logistics}` | `flexcrm/vertical-{construction,hospitality,clinics,logistics}` | `FlexCrm\Verticals\{Construction,Hospitality,Clinics,Logistics}\` | `construction`, `hospitality`, `clinics`, `logistics` | `vert_<slug>` | Замена `cns.*` → `construction.*`, `hotel.*` → `hospitality.*`; внешнее 1st-party `iFina` (`aifina`) интегрируется через `FederatedModuleContract` |

#### Карта переименований и переноса плоских модулей

```mermaid
flowchart LR
    Crm --> Sales
    OrgStructure --> Organization
    AccessControl --> Access
    DynamicProcesses --> SmartProcesses
    DynamicProcesses --> Workflows
    TenantCommerce --> Commerce
    OfficeCollab --> Collab
    GlobalIdentity --> Identity
    SaasBilling --> Billing
    FM["modules/messenger/src"] --> FM2["modules/messenger/Messenger/src"]
    FN["modules/notifications/src"] --> FN2["modules/messenger/Notifications/src"]
    FF["modules/feed/src"] --> FF2["modules/feed/Feed/src"]
    FA["modules/audit/src"] --> FA2["modules/feed/Audit/src"]
```

> [!WARNING]
> Расщепление `DynamicProcesses → SmartProcesses + Workflows` — это **не** переименование, а разделение классов по доменной ответственности (конструктор сущностей против графового BPM-движка). Rector в автоматическом режиме его не выполнит: в карточке задачи (§2 write set) задаётся явная карта «класс → целевой модуль» с проверкой отсутствия циклов DAG (ADR-N15, ADR-N25).

#### Консолидация 54 классов ошибок в `DomainProblem`

Каждый модуль содержит **ровно один** `final class <Module>Problem extends DomainProblem` в `src/Domain/Problems/` с закрытым конструктором и статическими фабриками (`AiMeteringProblem`, `EntitlementsProblem`, `IdentityProblem`, `ProvisioningProblem`, `BillingProblem`, `AccessProblem`, `OrganizationProblem`, `SettingsProblem`, `EntityDirectoryProblem`, `SavedViewsProblem`, `ProjectsProblem`, `BoardsProblem`, `SalesProblem`, `SmartProcessesProblem`, `WorkflowsProblem`, `TasksProblem`, `CalendarProblem`, `AttendanceProblem`, `CommerceProblem`, `VerticalHostProblem`, `DocumentVaultProblem`, `CollabProblem`, `SpreadsheetsProblem`, `DocumentTemplatesProblem`, `MessengerProblem`, `NotificationsProblem`, `FeedProblem`, `AuditProblem`, `ConstructionProblem` и т.д.). Локальные `Render*Problem` и дублирующие HTTP-обёртки удаляются в пользу единого `ProblemProjector`. Исключения в `packages/{kernel,outbox,wire}` наследуют `DomainProblem` без продуктовых литералов (S17) и с сохранением N−1 алиасов шасси.

### N08.2.4 Правила зависимостей (Deptrac 3.0, ADR-N35)

- `Module → Module` внутри одной клетки разрешено только через `Contracts/` (`Domain/Contracts`, `Application/Contracts`, `src/Contracts/` с контролем `in-tx-allowlist.json`) или `FlexCrm\Sdk\*`.
- `Vertical → Vertical` и `Core Module → Vertical` запрещены. Вертикаль подключается к ядру через дескрипторы `packages/sdk` (права, настройки, вертикали), а не через импорт.
- `modules/** → apps/**` запрещено. Клетка (`App\`) собирает модули, обратная зависимость не допускается.
- `packages/{kernel,wire,outbox,runtime,testing}` не видят `modules/**` и `FlexCrm\*` (S17).

## N08.3 Контракты и регулярные выражения

```regex
# Путь файла продуктового модуля
^modules/(?:central|crm|files|messenger|feed|ai)/[A-Z][a-zA-Z0-9]+/src/(?:Contracts|Domain|Application|Infrastructure|Presentation)(?:/[A-Z][a-zA-Z0-9]+)*\.php$

# Путь файла вертикали
^modules/verticals/[A-Z][a-zA-Z0-9]+/src/(?:Contracts|Domain|Application|Infrastructure|Presentation)(?:/[A-Z][a-zA-Z0-9]+)*\.php$

# Запрет плоской раскладки: src сразу под клеткой
^modules/(?:central|crm|files|messenger|feed|ai|notifications|audit)/src/

# Запрет бессмысленной вложенности
/Infrastructure/Persistence/Http/

# PSR-4 префиксы (ключи autoload.psr-4)
^FlexCrm\\Modules\\[A-Z][a-zA-Z0-9]*\\$
^FlexCrm\\Verticals\\[A-Z][a-zA-Z0-9]*\\$

# Запрет клетки в namespace модуля (CF-02)
^FlexCrm\\(?:Central|Crm|Files|Messenger|Feed|Ai)\\

# Composer
^flexcrm/mod-[a-z][a-z0-9]*(?:-[a-z0-9]+)*$
^flexcrm/vertical-[a-z][a-z0-9]*(?:-[a-z0-9]+)*$

# Классы сценариев и запрещённые суффиксы
^[A-Z][a-zA-Z0-9]+Action$                                # Application/Actions/
^(?:Get|List|Search|Check|Resolve|Find)[A-Z][a-zA-Z0-9]+Query$ # Application/Queries/
^[A-Z][a-zA-Z0-9]+Service$                               # Application/Services/
^[A-Z][a-zA-Z0-9]+(?:Input|Output|Item)$                 # Application/Dtos/
(?:Operation|CommandHandler|QueryHandler)$               # запрещённые суффиксы
```

Инвариант соответствия: для каждого модуля значение `<Module>` в пути равно сегменту `<Module>` в PSR-4, а `<kebab-slug>` равен `kebab(<Module>)` (`SmartProcesses → smart-processes`, `Access → access`).

## N08.4 Отвергнутые альтернативы

| Альтернатива | Почему отвергнута |
|---|---|
| `FlexCrm\<Cell>\<Module>\` | CF-02. Перенос модуля между клетками ломал бы FQCN и сериализованные ссылки. Клетка — это свойство развёртывания, а не идентичности кода |
| Плоские `modules/<name>/src` | Hard Ban. Владелец не выводится из пути (S15) |
| Трёхуровневая раскладка `modules/<cell>/<group>/<Module>` | Лишний уровень без информации и рост длины путей. Канон — строго 2 уровня |
| Composer `flexcrm/cell-*` | CF-03. Канон — `flexcrm/app-<cell>` |
| CQRS с шиной (`*CommandHandler`, `*QueryHandler`) | CF-05. Скрытая диспетчеризация мешает AST-коллекторам и контролю `#[\NoDiscard]` (S03) |
| `*Operation::handle()` | CF-05. Конфликтует по терминологии с `OperationDefinition` из SDK |
| Сохранить `Crm`, `AccessControl`, `SaasBilling` ради меньшего диффа | Тавтологии и длинные префиксы создают неоднозначность в MCP-доменах, схемах и путях |

## N08.5 Критерии верификации

| # | Проверка | Порог |
|---|---|---|
| V-N08-1 | Каждый PHP-файл в `modules/**` подходит под regex пути модуля или вертикали | 100% |
| V-N08-2 | 0 файлов под `modules/<x>/src/` (плоская раскладка) и 0 в `Infrastructure/Persistence/Http/` | 0 |
| V-N08-3 | `autoload.psr-4` каждого `modules/**/composer.json` равен ровно одному каноническому префиксу | 100% |
| V-N08-4 | 0 классов с запрещёнными суффиксами; все `*Action::execute` / `*Query::execute` помечены `#[\NoDiscard]` | 0 / 100% |
| V-N08-5 | Старые имена `Crm`, `AccessControl`, `OrgStructure`, `DynamicProcesses`, `TenantCommerce`, `OfficeCollab`, `GlobalIdentity`, `SaasBilling` отсутствуют в FQCN (кроме N−1 алиасов из ADR-N10) | 0 |
| V-N08-6 | Deptrac: 0 нарушений слоёв `Modules`, `Verticals`, `Apps`, `Packages`, `VendorDomainPackages` | 0 |
| V-N08-7 | `tools/bin/ctx slice <Module> --compact` даёт непустой срез для каждого модуля | 100% |
| V-N08-8 | Все 9 AST-коллекторов видят двухуровневые модули, факты по ячейкам свежие и полные (S14) | 100% |

---

# ADR-N09 · Биективный словарь идентификаторов

**Статус:** Принято.
**Решение в одной строке:** каждое понятие (модуль, клетка, операция, право, слот, ошибка) имеет **ровно одно** каноническое написание на каждом слое, а обратное отображение из любого идентификатора в владельца однозначно. Канон замыкает оси: чистые ролевые интерфейсы, схемы PG по владельцу, GUC `flexcrm.*`, заголовки `FlexCrm-*` без `X-`, имена MCP `<domain>_<verb>_<noun>` не длиннее 64 символов и без точек.

## N09.1 Контекст: дефекты на HEAD `47ff495`

| # | Ось | Дефект | Источник |
|---|---|---|---|
| D1 | Интерфейсы | Смесь `*Repository`, `*RepositoryPort`, `*RepositoryInterface` в доменных модулях | CF-04, `DECISIONS.md` §1 |
| D2 | Схемы PG | Общие схемы `sys.*`, `core.*`, `crm_platform.*`, `comms.*`, `social.*`, `office_ops.*`, а также `public.migrations` | CF-06, `DECISIONS.md` §1 |
| D3 | GUC | Префикс `app.*` (`app.tenant_id`, `app.company_id`, `app.current_actor_id`) в ранних черновиках при уже принятом `flexcrm.*` на HEAD | CF-07 |
| D4 | RLS | Голый `current_setting(...)` в политиках и `FOR ALL` без `WITH CHECK` | CF-08 |
| D5 | Wire | Заголовки `X-FlexCrm-*` / `X-Flex-Wire-*`, единый слепой `/operations/invoke`, неподписанный `badRequest()`, `clamp(30, 150)` | CF-10, CF-14, `DECISIONS.md` §1 |
| D6 | MCP | Точки в именах (`sales.move_deal_stage`) и криптичные префиксы `soc_`, `comms_`, `tsk_`, `cns_`, `att_` | CF-09, `DECISIONS.md` §1 |
| D7 | Слоты и фичи | `app:construction:external_seat`, `vaulter.collab`, `attendance.enabled` | CF-12 |
| D8 | Ошибки | Локальные `FeedProblem`, `MessengerProblem`, `CrmProblem`, `RenderVaultProblem` с перевёрнутыми аргументами конструктора | `DECISIONS.md` §1, ADR-N04 |

## N09.2 Решение: словарь по осям

### N09.2.1 Ось «Интерфейсы»

| Зона | Правило | Пример |
|---|---|---|
| `packages/sdk`, `modules/**`, `modules/verticals/**` | Чистое ролевое имя **без** суффиксов `Port` / `Interface` / `Contract` в `Domain/Contracts/` или `Application/Contracts/` | `DealRepository`, `EntityAuthority`, `DigestMailer`, `TariffGate`, `EgressGateway`, `UploadSessionStore` |
| Реализации (`Infrastructure/`) | Технологический или доменный префикс + ролевое имя | `PgDealRepository`, `WireEntityAuthority`, `RedisAclCache`, `ProxymaEgressGateway` |
| `packages/kernel` | Публичные `*Port` **сохраняются** с версионированными алиасами ради стабильности API шасси | `TariffGatePort`, `TenantTransactionPort`, `AuditPort` |
| `.private-vendor/*` | Вендорные FQCN неприкосновенны | — |

### N09.2.2 Ось «Схемы PG 19» (1 схема = 1 владелец)

| Контур | Схемы | Владелец (роль PG 19) |
|---|---|---|
| `flexcrm_control` | `provisioning`, `identity`, `entitlements`, `billing`, `ai_metering`, `marketplace`, `integration`, `meta`, `ext` | `cp_owner` |
| `acc_<hex>` (базовые и ядро CRM) | `org`, `access`, `settings`, `entities`, `views`, `projects`, `boards`, `smart_process`, `workflows`, `sales`, `tasks`, `calendar`, `attendance`, `commerce`, `mod`, `vert_<slug>`, а также `meta`, `ext`, `integration` | `crm_core_owner` |
| `acc_<hex>` (`files`) | `files` | `office_files_owner` |
| `acc_<hex>` (`messenger`) | `messenger`, `notifications` | `messenger_owner` |
| `acc_<hex>` (`feed`) | `feed`, `audit` | `feed_owner` |
| `acc_<hex>` (`ai`) | `ai`, `ai_agt`, `ai_knk`, `ai_pxm` | `ai_gateway_owner` |
| `acc_<hex>` (`public`) | Исключительно маркер `public.tenant_binding` (`REVOKE CREATE ON SCHEMA public FROM PUBLIC`) | Инвариант тенанта |

Канонические таблицы мест и модулей:
- Единственный tenant-реестр пофамильных назначений мест: `access.acc_app_seat_assignments` + `access.acc_seat_pool_caps` (CF-11, владелец `Access` / `crm_core_owner`).
- Реестр инсталляций приложений: `mod.installed_apps` (`VerticalHost` / `crm_core_owner`).
- Таблицы токенизации ПДн и каталогов AI: `ai.ai_pii_map` и консолидированная `ai.ai_catalog_mounts` (`ai_gateway_owner`).
- Вендорные таблицы внутри схемы модуля-владельца сохраняют префикс вендора (`entitlements.trf_*`, `access.azg_*`, `files.v_*`, `commerce.cmz_*`, `feed.sck_*`, `ai_agt.cllm_*`, `ai_pxm.pxm_*`) и помечаются `"ownership": "vendor"` в `data-ownership.json`.
- Host-таблицы именуются чистыми существительными во множественном числе `<= 32` байт без повторения префикса схемы (`sales.deals`, `tasks.tasks`, `tasks.wakeups`, `org.companies`, `messenger.channels`, `notifications.deliveries`).

### N09.2.3 Ось «GUC» и 4-политичный InitPlan RLS

- Закрытый хост-реестр `flexcrm.*`: `flexcrm.account_id`, `flexcrm.active_company_id`, `flexcrm.company_mode`, `flexcrm.visible_company_ids`, `flexcrm.actor_user_id`, `flexcrm.active_role_id`, `flexcrm.org_scope_ltree`, `flexcrm.licensed_slots`, `flexcrm.read_verticals`, `flexcrm.write_verticals`, `flexcrm.correlation_id`, `flexcrm.migration_down_authorized`.
- Плюс 3 изолированных адаптерных GUC: `vaulter.tenant_id`, `messenger.erasure_job`, `meta.migration_cell`.
- Префикс `app.*` запрещён. У всех `*_runtime` и `*_worker` ролей закреплено `search_path = pg_catalog`.
- Установка контекста выполняется только через `SET LOCAL` внутри транзакции после проверки `public.tenant_binding` (S08).
- Через `RlsPolicyBuilder` для каждой tenant-таблицы создаются `ENABLE + FORCE ROW LEVEL SECURITY` и **4 раздельные политики** (`FOR SELECT USING`, `FOR INSERT WITH CHECK`, `FOR UPDATE USING ... WITH CHECK`, `FOR DELETE USING`), каждая использует некоррелированный `(SELECT current_setting('flexcrm....', true))` (`InitPlan`):

```sql
ALTER TABLE sales.deals ENABLE ROW LEVEL SECURITY;
ALTER TABLE sales.deals FORCE  ROW LEVEL SECURITY;

CREATE POLICY deals_tenant_select_rls ON sales.deals FOR SELECT
  USING (company_id = ANY ((SELECT current_setting('flexcrm.visible_company_ids', true))::uuid[]));
CREATE POLICY deals_tenant_insert_rls ON sales.deals FOR INSERT
  WITH CHECK (company_id = (SELECT current_setting('flexcrm.active_company_id', true))::uuid);
CREATE POLICY deals_tenant_update_rls ON sales.deals FOR UPDATE
  USING      (company_id = ANY ((SELECT current_setting('flexcrm.visible_company_ids', true))::uuid[]))
  WITH CHECK (company_id = (SELECT current_setting('flexcrm.active_company_id', true))::uuid);
CREATE POLICY deals_tenant_delete_rls ON sales.deals FOR DELETE
  USING (company_id = (SELECT current_setting('flexcrm.active_company_id', true))::uuid);
```

### N09.2.4 Ось «Wire HTTP RPC»

- URL: `POST /internal/v1/<domain>/<resource>/<kebab-action>`.
- Заголовки строго **`FlexCrm-*` без `X-`**: `FlexCrm-Context`, `FlexCrm-Signature`, `FlexCrm-Content-Digest`, `FlexCrm-Operation-Id`, `FlexCrm-Idempotency-Key`, `FlexCrm-Deadline-Remaining-Ms`, `FlexCrm-Replayed`, `FlexCrm-Contract-Hash`, `FlexCrm-Caller-Cell`, `FlexCrm-Trace-Id` и W3C `traceparent`.
- **Обязательная HMAC-подпись всех 4xx и 5xx ответов** (включая ошибки валидации и `ProblemProjector`).
- Дедлайн-бюджет: caller `>= 201ms`, receiver `>= 151ms` (`150ms` резерв). Это убывающий бюджет родителя, а не `clamp(30, 150)` (CF-14).

### N09.2.5 Ось «MCP»

- Имя тула: `^(?!mcp__)[a-z][a-z0-9_]{2,63}$`, форма `<domain>_<verb>_<noun>`, не длиннее 64 символов, **0 точек** (совместимо с Claude Messages API, OpenAI Codex и Gemini, CF-09). Логический идентификатор операции (`sales.move_deal_stage`) сохраняется в метаданных `x-flexcrm-logical-tool` / `operation_id`, но не в `name`.
- 100% автогенерация из `#[ExposeMcp]` компилятором `ManifestCompiler` / `ops-compile`; статических JSON без исполнимого класса и `*McpToolContributor` классов нет.
- Рекурсивный запрет граничных ключей во всех уровнях JSON Schema и `StrictJsonLexicalGuard`: `tenant_id`, `account_id`, `company_id`, `active_company_id`, `actor_id`, `actor_user_id`, `actor_type`, `active_role_id`, `scope`, `grants`, `host_scope_hash`, `policy_epoch`, `incarnation` (S11).

### N09.2.6 Связанные оси (замыкают словарь)

| Ось | Канонический формат | Примеры | Запрещено |
|---|---|---|---|
| **Права (`capabilities`)** | `<domain>.<singular_resource>.<action>` *(+ `wire.<domain>.<op>`, `webhooks.<domain>.(inbound\|outbound)`)* | `sales.deal.move_stage`, `tasks.task.assign`, `construction.site.view` | `wsp.*`, `tsk.*`, `mkg.*`, `att.*`, `cns.*`, `soc.*`, `crm.crm.*`, гранты `ai.*` в ролях |
| **Настройки** | `<domain>.<group>.<key>` | `sales.pipeline.auto_archive_days` | Разрозненные ключи вне `CoreSettings` |
| **Тарифные слоты** | `(plan\|app\|addon\|pack):<slug>` | `plan:base`, `app:construction`, `app:construction_external`, `app:accounting`, `addon:collab`, `pack:ai_tokens_10m` | `app:construction:external_seat`, `base:plan`, голый `core` |
| **Тарифные фичи/квоты** | `<domain>.<item>.(enabled\|limit\|days)` | `collab.core.enabled`, `construction.seats.limit`, `audit.retention.days` | `vaulter.collab`, `attendance.enabled` (2 сегмента) |
| **Код ошибки v2** | `<domain>.<snake_reason>`, URN `urn:flexcrm:error:<domain>:<reason>` | `sales.deal_not_found`, `urn:flexcrm:error:sales:deal_not_found` | `crm.core.*` (3 сегмента) |
| **Тип сущности** | `EntityTypeKey`: `<domain>.<entity>`, runtime `sp.<slug>` | `sales.deal`, `tasks.task`, `sp.claim` | Старые префиксы без домена |
| **События Outbox / CloudEvents** | Ключ `<domain>.<entity>.<past_participle>.v<N>`, `type`: `io.flexcrm.<key>` | `core.entity.created.v1`, `sales.deal.stage_changed.v1` | Версии без `.vN`, множественное число сущности |
| **REST маршруты (OpenAPI 3.1)** | `/api/v1/<kebab-domain>/<kebab-plural-resource>` *(или `/api/v1/verticals/<slug>/...`)* | `/api/v1/sales/deals/{dealId}/move-stage`, `/api/v1/tasks/{taskId}/assign` | `/api/v1/crm/crm/...`, `PUT` для частичного патча |
| **Principal-Group URN** | `urn:flex:<kind>:<id>:*` | `urn:flex:project:<id>:*`, `urn:flex:org:dept:<id>:*` | Специальные префиксы вне URN-схемы |

> [!NOTE]
> Точка разрешена в кодах ошибок, правах, ключах фич, `EntityTypeKey` и событиях, но **запрещена** в именах MCP. Ограничение MCP вызвано требованиями API моделей Claude, OpenAI и Gemini (CF-09). Биекция `<domain>.<x>` ↔ `<domain>_<x>` задаётся явным словарём, а не механической заменой символа.

### N09.2.7 Биекция как структура данных

Словарь является явной компилируемой таблицей, а не эвристическим правилом, поскольку канон содержит доменные сокращения (`Organization` → `org`, `SmartProcesses` → `smart_process`, `central` → `cp`).

```mermaid
erDiagram
    CELL ||--o{ MODULE : owns
    CELL ||--|{ PG_ROLE : "5 duties"
    MODULE ||--|| PG_SCHEMA : owns
    MODULE ||--|| COMPOSER_PKG : "flexcrm/mod-slug"
    MODULE ||--|| PSR4_PREFIX : "FlexCrm\\Modules\\Module\\"
    MODULE ||--|| DOMAIN_KEY : "wire / mcp / error domain"
    MODULE ||--o{ OPERATION : declares
    OPERATION ||--|| WIRE_URL : "/internal/v1/domain/resource/action"
    OPERATION ||--o| MCP_TOOL : "domain_verb_noun"
    OPERATION ||--o| REST_ROUTE : ExposeRest
    DOMAIN_KEY ||--o{ ERROR_CODE : "domain.snake_reason"
```

Пример записи словаря в `architecture/manifests/naming-dictionary.json` (генерируется `ManifestCompiler`):

```json
{
  "module": "Sales",
  "cell": "crm",
  "path": "modules/crm/Sales",
  "psr4": "FlexCrm\\Modules\\Sales\\",
  "composer": "flexcrm/mod-sales",
  "pg_schema": "sales",
  "domain_key": "sales",
  "pg_role_prefix": "crm_core",
  "operations": [
    {
      "class": "FlexCrm\\Modules\\Sales\\Application\\Actions\\MoveDealStageAction",
      "wire": "POST /internal/v1/sales/deals/move-stage",
      "mcp": "sales_move_deal_stage",
      "error_domain": "sales"
    }
  ]
}
```

Свойство биекции: для каждого уникального столбца `col` (`module`, `path`, `psr4`, `composer`, `domain_key`, а для модулей с собственной схемой — и `pg_schema`) отображение `module ↦ col` инъективно. Дубликат значения в любом инъективном столбце (включая `wire` и `mcp` по операциям) — блокирующая ошибка гейта.

## N09.3 Правила автоматического линтинга `tools/bin/naming-lint`

Все 17 классов правил (`NL-FS-001`..`NL-ERR-017`) исполняются утилитой `tools/bin/naming-lint`:

| ID правила | Область | Каноническая PCRE2-регулярка / условие | Запрещено (Ban) |
|---|---|---|---|
| `NL-FS-001` | Путь модуля / вертикали | `^modules/(?:central\|crm\|files\|messenger\|feed\|ai\|verticals)/[A-Z][a-zA-Z0-9]+/src/(?:Contracts\|Domain\|Application\|Infrastructure\|Presentation)(?:/[A-Z][a-zA-Z0-9]+)*\.php$` | Плоские `modules/{messenger,notifications,feed,audit}/src/...`, `Infrastructure/Persistence/Http/` |
| `NL-COMP-002` | Composer-пакеты | Шасси+SDK: `^axiomasoft/flex-(?:kernel\|wire\|outbox\|runtime\|testing\|sdk)$`; Клетки: `^flexcrm/app-(?:central\|crm\|files\|messenger\|feed\|ai)$`; Модули: `^flexcrm/mod-[a-z][a-z0-9]*(?:-[a-z0-9]+)*$`; Вертикали: `^flexcrm/vertical-[a-z][a-z0-9]*(?:-[a-z0-9]+)*$` | `flexcrm/cell-*`, `flexcrm/crm-*`, `flexcrm/messenger`, `axiomasoft/flex-core-sdk` |
| `NL-PHP-003` | PHP Namespaces | `FlexChassis\*`, `FlexCrm\Sdk\*`, `App\*`, `FlexCrm\Modules\<Module>\*`, `FlexCrm\Verticals\<Vertical>\*` | `FlexCrm\Crm\Tasks\`, `FlexChassis\CoreSdk\`, `FlexCrm\Kernel\`, `FlexCrm\Core\Sdk\` |
| `NL-PHP-004` | Архетипы сценариев и DTO | `*Action::execute`, `(Get\|List\|Search\|Check\|Resolve\|Find)*Query::execute`, `*Service`, `*(Input\|Output\|Item)` | `*Operation`, `*CommandHandler`, `*QueryHandler`, голые глаголы |
| `NL-PHP-005` | Анти-мусор и вендоры в `Domain\|Application` | Запрет `*Manager`, `*Helper`, `*Util*`, `*Common`, `*Base`, `*Handler`, `*Enum`, `*VO`; запрет `Vaulter\|Chatom\|Sockit\|Proxyma\|Tariffler\|Azguard` в `Domain\|Application` | `DealManager`, `DealStatusEnum`, `MoneyVO`, `ProxymaEgress` в `Application/` |
| `NL-PHP-006` | Чистые имена интерфейсов | В `packages/sdk`, `modules/**`, `modules/verticals/**`: `^(?!.*(?:Port\|Interface\|Contract)$)[A-Z][a-zA-Z0-9]+$`; реализации: `^(Pg\|Wire\|Redis\|S3\|Http\|Proxyma\|InMemory)[A-Z][a-zA-Z0-9]*$`; `packages/kernel`: `^[A-Z][A-Za-z0-9]*Port$` | `DealRepositoryPort`, `DealRepositoryInterface`, `DigestMailerPort` в модулях |
| `NL-PG-007` | PG 19 Схемы | `flexcrm_control` и `acc_<hex>` строго по канону (раздел N09.2.2); `vert_[a-z][a-z0-9_]{1,57}` (лимит PG 63 байта); `^acc_[0-9a-f]+$` | `sys.*`, `core.*`, `crm_platform.*`, `comms.*`, `social.*`, `office_ops.*`, `public.migrations` |
| `NL-PG-008` | PG 19 Таблицы и объекты | Host-таблицы `<= 32` байт без повторения префикса схемы; вторичные объекты `<= 63` байт (`_pkey`, `_uk`, `_fk`, `_chk`, `_idx`, `_gin_idx`, `_gist_idx`, `_hnsw_idx`, `_trg`, `_rls`) | `crm_deals`, `tsk_tasks`, `org_companies`, `ntf_deliveries`, `FOR ALL`, `pg_advisory_lock` |
| `NL-PG-009` | PG 19 Функции | `^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*_v[1-9][0-9]*$` + обязательный `SET search_path = pg_catalog, <owned_schema>, pg_temp` у `SECURITY DEFINER` | `appendevt`, `ackdelivery`, `public` в `SECURITY DEFINER search_path` |
| `NL-PG-010` | PG 19 GUC и 33 Роли | GUC: `^flexcrm\.[a-z][a-z0-9_]*$` + `{vaulter.tenant_id, messenger.erasure_job, meta.migration_cell}`; Роли: ровно 33 роли (`cp`, `crm_core`, `office_files`, `messenger`, `feed`, `ai_gateway` × 5 + 3 служебные) | `app.tenant_id`, `app.company_id`, `comms_social_*`, `BYPASSRLS` у `runtime`/`worker` |
| `NL-PG-RLS` | PG 19 RLS-политики | Запрет `(?<!\(SELECT )current_setting\(` и `CREATE POLICY\b[^;]*\bFOR\s+ALL\b`; обязательны `ENABLE` + `FORCE ROW LEVEL SECURITY` и 4 политики | Голый `current_setting(...)`, `FOR ALL` |
| `NL-KEY-011` | Права и Настройки | Права: `<domain>.<resource>.<action>` (+ `wire.*`, `webhooks.*`); Настройки: `^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$` | `wsp.*`, `tsk.*`, `mkg.*`, `att.*`, `cns.*`, `soc.*`, `crm.crm.*`, гранты `ai.*` в ролях |
| `NL-KEY-012` | Тарифные слоты и фичи | Слоты: `^(?:plan\|app\|addon\|pack):[a-z][a-z0-9_]*$`; Фичи: `^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.(?:enabled\|limit\|days)$` | `app:construction:external_seat`, `vaulter.collab`, `attendance.enabled` |
| `NL-EVT-013` | События Outbox / CloudEvents | Ключ `^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.v[1-9][0-9]*$`, `type` `io.flexcrm.<key>` | Версии без `.vN`, множественное число сущности |
| `NL-REST-014` | REST HTTP маршруты | `^/api/v1/(?:verticals/[a-z][a-z0-9-]*/)?[a-z][a-z0-9-]*(?:/(?:[a-z][a-z0-9-]*\|\{[a-z][a-zA-Z0-9]*\}))*$` | `/api/v1/crm/crm/...`, `PUT` для частичного патча |
| `NL-WIRE-015` | Wire RPC URL и заголовки | URL: `^/internal/v1/[a-z][a-z0-9-]*/[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$` (`POST`); Заголовки: `^FlexCrm-(?:Context\|Signature\|Content-Digest\|Operation-Id\|Idempotency-Key\|Deadline-Remaining-Ms\|Replayed\|Contract-Hash\|Caller-Cell\|Trace-Id)$` (+ `traceparent`, `tracestate`) | `X-FlexCrm-*`, `X-Flex-Wire-*`, `^X-`, `/operations/invoke`, неподписанный 4xx/5xx |
| `NL-MCP-016` | Имена MCP-тулов | `^(?!mcp__)(?=.{3,64}$)[a-z][a-z0-9]*_[a-z][a-z0-9]*_[a-z][a-z0-9_]*$` (первый сегмент ∈ `domain_key` словаря) | Точки в имени, `> 64` симв., `mcp__*`, `comms_*`, `soc_*`, `tsk_*`, `cns_*`, `att_*`, `ntf_*`, `hotel_*` |
| `NL-ERR-017` | Коды ошибок, URN и S17 | Код: `^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$`; URN: `^urn:flexcrm:error:[a-z][a-z0-9_]*:[a-z][a-z0-9_]*$`; `S17` бан `(flexcrm\|company_id\|vaulter\|comms\|cns\|aifina)` в `packages/{kernel,wire,outbox,runtime,testing}/src` | `crm.core.*` (3 сегмента), `FeedProblem`/`CrmProblem` с `int $status` в конструкторе, продуктовые литералы в Кольце 0 |

> HTTP-заголовки регистронезависимы (RFC 9110). Правило `NL-WIRE-015` проверяет каноническое написание `FlexCrm-*` в исходниках и манифестах, приёмник сравнивает имена без учёта регистра, а HMAC-подпись покрывает канонизированные имена в нижнем регистре.

## N09.4 Отвергнутые альтернативы

| Альтернатива | Почему отвергнута |
|---|---|
| Суффикс `*Interface` повсюду | CF-04. Избыточный синтаксический шум, нарушает принцип именования по роли |
| Суффикс `*Port` во всех модулях | CF-04. Сохранён только в публичном API `packages/kernel` ради обратной совместимости шасси |
| Общие схемы `sys` / `core` / `crm_platform` | CF-06. Размывает владение и разрушает least-privilege по ролям N07 |
| GUC `app.*` | CF-07. Бесхозное пространство имён, коллизии с вендорными пакетами |
| `FOR ALL` и голый `current_setting` в RLS | CF-08. Отсутствует раздельный `WITH CHECK`, построчное вычисление вместо `InitPlan` |
| `X-FlexCrm-*` / `X-Flex-Wire-*` | CF-10. Префикс `X-` устарел (RFC 6648) |
| Единый `/operations/invoke` | Непрозрачен для WAF, логирования и пооперационных лимитов |
| Точки в именах MCP и префиксы `soc_`, `tsk_`, `att_` | CF-09. Точки несовместимы с ограничениями клиентов Claude/OpenAI/Gemini; криптичные префиксы небиективны с `domain_key` |
| Механическое правило «имя модуля → `snake_case` → схема» | Словарь содержит закреплённые канонические имена (`org`, `smart_process`, `entities`, `views`), поэтому отображение фиксируется явной таблицей |

## N09.5 Критерии верификации

| # | Проверка | Порог |
|---|---|---|
| V-N09-1 | `tools/bin/naming-lint --strict` по всем правилам N09.3 | 0 нарушений (после закрытия окна N−1) |
| V-N09-2 | Биекция словаря: 0 дубликатов в инъективных столбцах; 100% соответствие модулей `modules/**` словарю | 0 коллизий / 100% |
| V-N09-3 | `pg_policies`: 0 строк с `cmd = 'ALL'`; у каждой RLS-таблицы `relforcerowsecurity = true` и ровно 4 политики | 0 / 100% |
| V-N09-4 | В `pg_policies.qual` / `with_check` каждый `current_setting` обёрнут в подзапрос `(SELECT ...)`; `EXPLAIN` подтверждает `InitPlan` | 100% |
| V-N09-5 | Живой ответ Wire 4xx/5xx содержит `FlexCrm-Signature` и проходит верификацию; 0 заголовков `X-*` в ответах | 100% / 0 |
| V-N09-6 | `tools/list` в `McpHub`: все имена проходят `NL-MCP-016`, 0 точек | 100% |
| V-N09-7 | `tools/bin/ctx locate <symbol\|route\|table\|module>` возвращает ровно одного владельца | 100% |

---

# ADR-N10 · Пятишаговая стратегия переименования (Zero-Downtime)

**Статус:** Принято.
**Решение в одной строке:** рефакторинг монорепозитория выполняется строго по паттерну **Expand → Alias → Migrate → Contract** за 5 этапов с сохранением 100% прохождения тестов после каждого шага: Rector AST + Composer `path`, транзакционные обновляемые представления PG 19 `VIEW WITH (security_invoker = true)`, 14-дневное окно N−1 совместимости контрактов и блокирующий CI-гейт `tools/bin/naming-lint --strict`.

## N10.1 Контекст: риски переименования на HEAD `47ff495`

| # | Риск | Чем грозит |
|---|---|---|
| R1 | Массовая замена через `sed` / regex по FQCN, строкам и SQL | Ложные срабатывания в комментариях, вендорном коде (`.private-vendor/*` неприкосновенен) и сериализованных данных |
| R2 | `ALTER SCHEMA … RENAME` без слоя совместимости | Старые воркеры, outbox и задачи в очереди падают на неразрешимых именах (S06) |
| R3 | Представления совместимости без `security_invoker = true` | Представление выполняется с правами владельца (`*_owner`), RLS обходится, тенант A видит данные тенанта B (S08) |
| R4 | Переключение заголовков Wire «одним коммитом» | В смешанном кластере N и N−1 HMAC-подписи не сходятся, межклеточные вызовы отвергаются |
| R5 | DDL, ждущий `ACCESS EXCLUSIVE` без `lock_timeout` | Очередь блокировок и остановка продакшена (S01) |
| R6 | Нетрекаемый `packages/kernel/vendor/` и ручной `spl_autoload_register` | Rector и автолоадер видят разные графы классов (ADR-N05) |
| R7 | Переименование мимо гейта | Дрейф словаря возвращается следующим же PR |

## N10.2 Решение: expand → alias → migrate → contract в пять шагов

```mermaid
flowchart TD
    S1["Шаг 1. Санитария, словарь и baseline<br/>naming-lint --report, ctx locate<br/>0 изменений поведения"]
    S2["Шаг 2. AST-перенос кода и ФС<br/>git mv + Rector + Composer path<br/>N-1 class_alias и Deptrac 3.0"]
    S3["Шаг 3. Expand в БД<br/>ALTER ... SET SCHEMA / RENAME<br/>+ VIEW WITH (security_invoker = true)"]
    S4["Шаг 4. Окно N-1 протоколов<br/>FlexCrm-* / X-FlexCrm-*<br/>MCP LegacyToolAliasMap, ProblemProjector v1"]
    S5["Шаг 5. Contract<br/>удаление VIEW, алиасов, baseline<br/>naming-lint --strict блокирует гейт"]
    S1 --> S2 --> S3 --> S4 --> S5
    S2 -. "откат: git revert" .-> S1
    S3 -. "откат: обратная миграция" .-> S2
    S4 -. "откат: вернуть отправку N-1" .-> S3
    G{{"tools/bin/gate --mode=full<br/>зелёный после каждого шага"}}
    S1 & S2 & S3 & S4 & S5 --- G
```

### Шаг 1. Санитария, инвентаризация и baseline `tools/bin/naming-lint`

- Развернуть `tools/bin/naming-lint` со всеми правилами (`NL-FS-001`..`NL-ERR-017`), сгенерировать словарь (N09.2.7) и временный `architecture/naming-baseline.json`.
- Удалить мёртвый код и мусор: заброшенный `apps/comms/`, нетрекаемый `packages/kernel/vendor/`, ручной `packages/runtime/src/bootstrap.php`; очистить `apps/feed` от зависимостей `Chatom`/`Messenger\*`; перенести глобальные классы из `apps/files/bootstrap/providers.php` в `Spreadsheets\Presentation\Console\SyncSheetsTariffCommand`; удалить дубль `PgOrgSettingsRepository`, объединить `Wakeup/` + `Wakeups/`, починить PSR-4 у 2 классов `Vaulter` в `DocumentVault`.
- Ввести Кольцо 1 `packages/sdk` (`axiomasoft/flex-sdk`) и `CellBootstrap` / `ManifestCompiler` в `packages/runtime`.
- Провести инвентаризацию через `tools/bin/ctx locate` на наличие сериализованных FQCN модулей в outbox, очередях и кеше для точечного формирования `class_alias` на шаге 2.
- **Выход:** словарь, карта переименований, временный baseline. 0 изменений поведения в рантайме.

### Шаг 2. ФС-реструктуризация, Composer `path`, Rector AST и Deptrac 3.0

- Выполнить `git mv` плоских модулей на 2-й уровень (`modules/messenger/{Messenger,Notifications}`, `modules/feed/{Feed,Audit}`), перенос `Erasure` обратно в `Messenger`, переименование модулей (`Crm → Sales`, `AccessControl → Access`, `OrgStructure → Organization`, `TenantCommerce → Commerce`, `OfficeCollab → Collab`, `GlobalIdentity → Identity`, `SaasBilling → Billing`), сплит `DynamicProcesses → SmartProcesses + Workflows` по явной карте классов и выделение `Settings`, `EntityDirectory`, `SavedViews`, `Projects`, `Boards`.
- Запустить **Rector** для детерминированного AST-рефакторинга:
  - `RenameNamespaceRector` / `RenameClassRector` для смены namespace модулей, чистых имён интерфейсов без `*Port`/`*Interface`, переноса 54 классов ошибок в `<Module>Problem extends DomainProblem`;
  - перевод 21 контроллера, 8 реквестов, 7 роут-файлов и 10 MCP-контрибьюторов из `Infrastructure/` в декларативные `*Action`/`*Query` (`OperationPipeline` + `#[\NoDiscard]`) или `Presentation/`;
  - `RenameStringRector` для замены литералов `app.*` GUC на `flexcrm.*`, `X-FlexCrm-*` на `FlexCrm-*`, старых префиксов прав (`wsp.* → org.*`, `cns.* → construction.*` и т.д.) и MCP-имён.
- Обновить `apps/<cell>/composer.json` и `modules/**/composer.json` на строгие локальные `path`-репозитории, выполнить `composer dump-autoload` и перекомпилировать манифесты через `ManifestCompiler`.
- N−1 совместимость классов: публичные `*Port` в `packages/kernel` получают постоянные версионированные алиасы; для модульных FQCN, выявленных на шаге 1 в сериализованных payload'ах outbox и очередей, добавляются временные `class_alias` с пометкой `@deprecated-n1`.
- Проверить контур статического анализа:
  - `tools/bin/workspace lock:verify-consistent`
  - `tools/bin/workspace manifest:compile --verify-clean`
  - `deptrac analyse --config-file=tools/deptrac/layers.yaml --report-uncovered --fail-on-uncovered --no-cache`
  - `deptrac analyse --config-file=tools/deptrac/cells.yaml --no-cache`
  - `phpstan analyse` (L8/L9, 0-baseline + 10/12 архитектурных правил `flexcrm.arch.*`).

### Шаг 3. Expand в БД: PG 19 Transactional DDL + обновляемые `VIEW WITH (security_invoker = true)`

Перенос таблиц выполняется как метаданная операция в `pg_class` (сохраняет `relfilenode`/OID без переписывания данных на диске) в одной транзакции под коротким `lock_timeout` (через `FlexTenantMigration` и журнал `meta.schema_migrations`, 0 вендорных миграций S21):

```sql
BEGIN;
SET LOCAL lock_timeout = '2s';
SET LOCAL statement_timeout = '10s';

CREATE SCHEMA IF NOT EXISTS sales AUTHORIZATION crm_core_owner;

ALTER TABLE crm.crm_deals SET SCHEMA sales;
ALTER TABLE sales.crm_deals RENAME TO deals;
ALTER INDEX sales.crm_deals_pkey RENAME TO deals_pkey;

-- Обновляемый N-1 VIEW с обязательным security_invoker = true (RLS вычисляется от вызывающей роли!)
-- и WITH CASCADED CHECK OPTION для сохранения инвариантов фильтрации при INSERT/UPDATE
CREATE VIEW crm.crm_deals WITH (security_invoker = true) AS
    SELECT id, company_id, department_path, pipeline_id, stage_id, title,
           amount_minor, amount_currency, created_at, updated_at, closed_at
    FROM sales.deals
    WITH CASCADED CHECK OPTION;

GRANT SELECT, INSERT, UPDATE, DELETE ON crm.crm_deals TO crm_core_runtime, crm_core_worker;
GRANT SELECT, INSERT, UPDATE, DELETE ON sales.deals TO crm_core_runtime, crm_core_worker;
COMMENT ON VIEW crm.crm_deals IS 'n1-compat: drop at step 5';
COMMIT;
```

**Обязательные правила шага 3:**
1. Запрещено `SELECT *` внутри `CREATE VIEW` — только явный список колонок и `WITH CASCADED CHECK OPTION`.
2. `security_invoker = true` (PG 19) **обязателен**: гарантирует исполнение `FORCE ROW LEVEL SECURITY` на базовой таблице от имени `*_runtime`/`*_worker`, а не владельца `*_owner`.
3. Все новые и обновлённые политики на целевой таблице создаются исключительно через `RlsPolicyBuilder` (4 раздельные команды + `InitPlan` `(SELECT current_setting('flexcrm....', true))`).
4. При наличии column defaults у представлений переносятся `ALTER VIEW ... ALTER COLUMN id SET DEFAULT uuidv7()`.
5. Старые SQL-функции (`appendevt`, `ackdelivery`, `releasedelivery`, `faildelivery`) временно оставляются тонкими SQL-обёртками, делегирующими в `*_v1`.

### Шаг 4. Окно совместимости N−1 контрактов (Rolling Deploy)

```mermaid
sequenceDiagram
    autonumber
    participant Old as Клетка N-1 (caller)
    participant New as Клетка N (receiver)
    Note over Old,New: Фаза 4a: приёмники принимают оба написания
    Old->>New: POST /internal/v1/... X-FlexCrm-Signature, X-FlexCrm-Context
    New->>New: Адаптер N-1 нормализует в FlexCrm-*, проверяет подпись
    New-->>Old: 2xx или 4xx/5xx, подписанный HMAC
    Note over Old,New: Фаза 4b: все приёмники на N, отправители переходят на FlexCrm-*
    Old->>New: POST ... FlexCrm-Signature, FlexCrm-Contract-Hash
    New-->>Old: подписанный ответ
    Note over New: Оба набора с разными значениями: отказ fail closed (S11)
```

| Канал | Поведение в окне N−1 |
|---|---|
| **Wire-заголовки** | `WireHeaderConfig` принимает `FlexCrm-* ?? X-FlexCrm-*`, подписывая ответ тем форматом, который ожидает вызывающий. Если присутствуют оба набора и значения расходятся — немедленный fail-closed отказ (S11) |
| **Wire URL** | Пооперационные URL канонические (`POST /internal/v1/...`); старые пути (`/internal/v1/crm/crm/...`) проксируются на канонические с инкрементом `flexcrm_legacy_wire_calls_total{route,caller_cell}`. `/operations/invoke` не вводится даже как алиас |
| **`FlexCrm-Contract-Hash`** | `#[AcceptPreviousContractHash(...)]` допускает ровно 1 предыдущий хеш контракта N−1; сравнение по S13 |
| **REST OpenAPI 3.1** | Старые маршруты сохраняются с `deprecated: true` и `Sunset` (`x-sunset`), контролируются `oasdiff breaking --fail-on ERR` |
| **Ошибки** | `ProblemProjector` отдаёт RFC 9457 v2 и N−1 адаптер v1 (ADR-N04) |
| **MCP (`apps/ai`)** | `tools/list` отдаёт **исключительно** канонические underscore-имена; `tools/call` временно транслирует N−1 алиасы через `LegacyToolAliasMap` с метрикой `flexcrm_legacy_mcp_calls_total` |
| **Права, тарифы, события** | `LegacyKeyAliasMap` транслирует `wsp.* → org.*`, `tsk.* → tasks.*`, `vaulter.collab → collab.core.enabled`, сохраняется N−1 `AiFinaExportPort` |
| **GUC** | На HEAD уже используется `flexcrm.*` (CF-07), окно совместимости для `app.*` не требуется; `naming-lint` блокирует любой `app.*` с первого дня |
| **Классы и БД** | Работают точечные `class_alias` (шаг 2) и обновляемые `security_invoker` VIEW (шаг 3) |

### Шаг 5. Contract: окончательное запечатывание

**Критерий допуска:** все счётчики семейства `flexcrm_legacy_*_total == 0` непрерывно в течение **14 суток** в production и 100% зелёный 12-шаговый `tools/bin/gate` (включая все `354+` `*Test.php` без единого `skipped`/`incomplete`):

```sql
BEGIN;
SET LOCAL lock_timeout = '2s';
DROP VIEW IF EXISTS crm.crm_deals;
DROP SCHEMA crm;                         -- без CASCADE: упасть, если схема не пуста
COMMIT;
```

- Удаление N−1 `VIEW`, тонких SQL-обёрток (`appendevt`/`ackdelivery`/`releasedelivery`/`faildelivery`), временных модульных `class_alias`, fallback-чтения `X-FlexCrm-*`, `LegacyKeyAliasMap`, `LegacyToolAliasMap`, deprecated REST-маршрутов и файла `architecture/naming-baseline.json`.
- Публичные `*Port` в `packages/kernel` **остаются** с версионированными алиасами как стабильный API Кольца 0.
- Переключение CI-гейта в жёсткий режим `tools/bin/naming-lint --strict` и фиксация канонического дайджеста `architecture/manifests/*.json` и `contracts/*/mcp-tools.json`.

## N10.3 Контракт `tools/bin/naming-lint`

| Аспект | Контракт |
|---|---|
| Вход | Корень репозитория, словарь `architecture/manifests/naming-dictionary.json`, временный `architecture/naming-baseline.json` (с датой истечения на шагах 1–4) |
| Источник фактов | AST-коллекторы (S14) для PHP, парсер SQL-миграций, манифест Wire и MCP из `ManifestCompiler`. Regex по тексту — только для не-PHP артефактов |
| Режимы | `--report` (шаг 1), `--enforce` (шаги 2–4), `--strict` (шаг 5 и далее), `--json` (машинный отчёт для гейт-квитанции) |
| Выход | Код `0` при нуле нарушений вне allowlist, `1` при нарушениях, `2` при ошибке инфраструктуры (fail closed: незавершённый анализ не считается зелёным) |
| Allowlist | Каждая запись: `rule_id`, `path`, `expires_at`. Просроченная запись сама становится нарушением |
| Скорость | Быстрая локальная проверка `< 2s` на изменённых файлах (ADR-N37), полный прогон в гейте |
| Вызов в гейте | В составе `FLEXCRM_PROFILE=m1-mvp tools/bin/gate --mode=full --receipt-out=/tmp/gate.json` |

## N10.4 Отвергнутые альтернативы

| Альтернатива | Почему отвергнута |
|---|---|
| Big-bang `sed` по монорепо | R1: ложные замены, порча вендорного кода `.private-vendor/*` и сериализованных данных, невозможность пошагового отката |
| Ручной IDE-рефакторинг | Невоспроизводим, не ревьюится как детерминированный diff, не повторяется в рое |
| Представления совместимости без `security_invoker = true` | R3: критическая уязвимость обхода RLS и межтенантной утечки (S08) |
| `INSTEAD OF` триггеры и `SELECT *` на представлениях | Излишний код, потеря явного списка колонок и риск расхождения с `RlsPolicyBuilder` |
| Двойная запись в старую и новую таблицы | Расхождение данных, нарушение S05 и S06, удвоение WAL |
| «Синонимы» объектов через `search_path` | В PostgreSQL нет `CREATE SYNONYM`, а изменение `search_path` нарушает закреплённый `search_path` у `SECURITY DEFINER` (S07) |
| Переключение Wire без окна N−1 | CF-10 прямо требует переходное окно для rolling deploy; одномоментный срез обрушит смешанный кластер |
| Бессрочная совместимость и сохранение алиасов | Вечный хвост алиасов разрушает биекцию ADR-N09 |
| Переименование вендорных FQCN `.private-vendor/*` | Вендорные FQCN неприкосновенны |

## N10.5 Критерии верификации

| # | Проверка | Как проверить | Порог |
|---|---|---|---|
| V-N10-1 | Гейт зелёный после **каждого** шага | `FLEXCRM_PROFILE=m1-mvp tools/bin/gate --mode=full --receipt-out=/tmp/gate.json` | 12/12 шагов, 100% `*Test.php`, 0 skipped |
| V-N10-2 | Все compat VIEW имеют `security_invoker` | `SELECT c.oid::regclass FROM pg_class c WHERE c.relkind='v' AND obj_description(c.oid) LIKE 'n1-compat%' AND NOT coalesce('security_invoker=true' = ANY(c.reloptions), false);` | 0 строк |
| V-N10-3 | RLS через compat VIEW работает | Интеграционный тест: роль `*_runtime`, тенант A, `SELECT` и `UPDATE` через compat VIEW не видят и не меняют строки тенанта B | 0 утечек |
| V-N10-4 | Обновляемость VIEW | `information_schema.views.is_insertable_into = 'YES'` для всех compat VIEW | 100% |
| V-N10-5 | Совместимость N−1 Wire | Контрактный тест: caller N−1 (`X-FlexCrm-*`) против receiver N и наоборот; конфликт значений заголовков даёт отказ | 100% |
| V-N10-6 | Контракты сравнены с N−1 | Сравнение `FlexCrm-Contract-Hash` и `oasdiff breaking --fail-on ERR` с утверждёнными N−1 (S13) | 0 неутверждённых расхождений |
| V-N10-7 | Миграции неблокирующие | Каждая миграция содержит `SET LOCAL lock_timeout`, 0 `pg_advisory_lock` | 100% / 0 |
| V-N10-8 | Чистая БД и апгрейд N−1 | Прогон миграций с нуля и со снимка N−1 даёт идентичную схему (`pg_dump --schema-only`) | Идентично |
| V-N10-9 | Финальное сжатие после 14 суток `flexcrm_legacy_*_total == 0` | После шага 5: 0 compat VIEW, 0 модульных `class_alias`, 0 `X-FlexCrm-*`, удалён `architecture/naming-baseline.json` | 0 |
| V-N10-10 | Rector идемпотентен | Повторный `rector process --dry-run` | 0 изменений |

---

# Сводная Definition of Done Кластера 02

```mermaid
stateDiagram-v2
    [*] --> Baseline: naming-lint --report
    Baseline --> CodeMoved: Rector + git mv + Composer
    CodeMoved --> DbExpanded: SET SCHEMA + VIEW security_invoker
    DbExpanded --> DualProtocol: окно N-1 (14 суток)
    DualProtocol --> Contracted: удаление совместимости
    Contracted --> Enforced: naming-lint --strict в gate
    Enforced --> [*]
    CodeMoved --> Baseline: откат
    DbExpanded --> CodeMoved: откат
    DualProtocol --> DbExpanded: откат
```

| Критерий | ADR | Порог |
|---|---|---|
| 6 макро-клеток, 33 роли PG 19 (6 префиксов `cp`, `crm_core`, `office_files`, `messenger`, `feed`, `ai_gateway` + 3 служебные роли), SQL-инварианты I1–I5 | N07 | 100% |
| Владение схемами `acc_<hex>`: `meta`, `ext`, `integration` → `crm_core_owner`; модульные схемы → `*_owner` клетки модуля | N07, N09 | 100% |
| 0 общих ресурсов `messenger` ↔ `feed` (роли, схемы, Redis, очереди, секреты, образы, контракты) | N07 | 0 |
| 100% файлов `modules/**` в двухуровневой раскладке, полный реестр модулей (вкл. `AccessControl → Access`), 0 старых имён | N08 | 100% / 0 |
| Биекция словаря без коллизий, `ctx locate` однозначен для любого символа, маршрута и таблицы | N09 | 0 коллизий |
| `naming-lint --strict`: 0 нарушений, удалён `architecture/naming-baseline.json` | N09, N10 | 0 |
| RLS: 0 `FOR ALL`, 100% InitPlan, `ENABLE + FORCE RLS` и 4 политики на каждой таблице | N09 | 100% |
| Wire: 0 `X-*`, 100% подписанных 4xx/5xx; MCP: 100% имён по `NL-MCP-016` без точек | N09 | 100% |
| 12-шаговый `tools/bin/gate`, 100% исполнения `*Test.php`, сравнение с N−1 контрактами | N10 | Зелёный |
