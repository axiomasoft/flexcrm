# Архитектурный аудит экосистемы пакетов Axioma, стратегия конвергенции L1-ядра FlexCRM и FlexCMS и спецификация Upstream-PR Phase 00

Целевой архитектурой для удержания 19 репозиториев Axioma в статусе компактных продуктово-независимых ядер и одновременного снятия восьми блокеров сборки Phase 00 является **Стратегия C (гибридная двухэтапная конвергенция)**: по шестивзвешенной инженерной модели оценки она набирает **9.25 из 10** против **8.75** у полностью нового шасси без переноса примитивов corex и **5.28** у рефакторинга текущего монолитного corex<sup>1</sup>. Вместо рефакторинга перегруженных прикладных модулей corex (corex-access, corex-tenancy, corex-custom-fields, corex-workflow, corex-search, products/flex-crm) фиксируется четырёхуровневый ациклический граф (Packman 0.1.2 → flex-chassis с точечным cherry-pick L1-примитивов corex → 17 доменных пакетов и 9 опциональных мостов → FlexCRM, FlexCMS, Edufy), формально проверенный алгоритмом Кана с лексикографическим разрешением связей: 33 узла, 80 направленных рёбер, 0 циклов, глубина критического пути 3, 0 транзитивных путей от продуктов к списанным модулям corex<sup>1</sup>. Все региональные, отраслевые и продуктовые расширения выносятся за пределы upstream-пакетов через типизированные \#\[Spi\]-порты, Packman-слоты и хост-адаптеры.

Актуализация целевого стека Phase 00 на конец ноября 2026 года выявляет четыре обязательные корректировки параметров выравнивания. Во-первых, **PHP 8.6.0** вышел 19 ноября 2026 года<sup>2</sup>, а исправления предупреждений депрекации PHP 8.6 в Laravel (SORT_LOCALE_STRING, strcoll(), валидатор trim) вошли, по данным Laravel News и разборов релиза, только в **Laravel 13.44** от 25 ноября 2026 года<sup>3</sup>; минимальное ограничение фреймворка в host-приложениях на PHP 8.6 необходимо поднять с ^13.8 до **^13.44** (при удержании \>=8.4 \<8.7 и совместимого с PHP 8.4 синтаксиса во всех shared-пакетах). Во-вторых, **PostgreSQL 19.0** (релиз 19 ноября 2026 года) вводит REPACK (CONCURRENTLY) и WAIT FOR LSN, удваивает значение по умолчанию max_locks_per_transaction до 128 (существующие лимиты необходимо удваивать для сохранения прежней ёмкости), отключает JIT по умолчанию, запрещает \r и \n в именах БД, ролей и табличных пространств, переводит дефолтные индексные opclasses для inet/cidr с btree_gist на GiST с блокировкой pg_upgrade на старых btree_gist-индексах и переключает pg_trgm/FTS на провайдер локали БД<sup>5</sup>, а официальные Docker-образы PG 18/19 используют VOLUME /var/lib/postgresql и PGDATA=/var/lib/postgresql/19/docker<sup>7</sup>. В-третьих, **brick/math ^1.0** унаследовал ломающие изменения 0.15.0 (передача float в of() и арифметические методы вызывает TypeError, удалены константы RoundingMode::HALF_UP в пользу HalfUp, удалены BigDecimal::hasNonZeroFractionalPart() и BigRational::simplified(), а of('2/0') бросает NumberFormatException вместо DivisionByZeroException)<sup>10</sup>, а официальные Linux-сборки **Node.js 26.13.1 LTS («Lithium», поддержка до 30 апреля 2029 года)** динамически линкуются с libatomic.so.1, требуя пакета libatomic1 во всех минимальных контейнерах<sup>13</sup>.

Четвёртая корректировка устраняет расхождение версий **Model Context Protocol (MCP)**: в официальной истории ревизий стандарта (2024-11-05, 2025-03-26, 2025-06-18, 2025-11-25, 2026-07-28) спецификации с датой 2026-03-26 не существует — мартовской ревизией был 2025-03-26, а канонической stateless-спецификацией является **2026-07-28**<sup>17</sup>. Она удалила рукопожатие initialize и сессионный заголовок Mcp-Session-Id, ввела server/discover, обязательные HTTP-заголовки маршрутизации Mcp-Method и Mcp-Name, кэш-подсказки ttlMs/cacheScope и Multi Round-Trip Requests (MRTR)<sup>20</sup>. При выделении knowkit/mcp-bridge (PR-K1) и списании corex-tools (2025-11-25) идентификатор протокола должен быть нормализован на **dual-era 2026-07-28 (основной stateless-режим) + 2025-11-25 (обратная совместимость на период 12-месячного окна депрекации)**, как реализовано в официальном mcp/sdk v0.8+ и laravel/mcp 1.0<sup>22</sup>.

## 1. Инженерный бенчмарк модульных PHP-экосистем и топология исполнения

Разбор архитектуры четырёх зрелых экосистем позволяет точно отделить проверенные паттерны совместного использования CMS/CRM-фундамента от механизмов, неизбежно порождающих монолитный долг.

| **Экосистема** | **Продуктивная модель композиции** | **Корневые ошибки, породившие монолитный долг** | **Прямой перенос и контрмера в Axioma** |
|----|----|----|----|
| **Bitrix Framework** (Site Manager ↔ Bitrix24) | Единый модульный фундамент (/bitrix/modules/\*), пространства имён D7, ORM DataManager, вынос клиентских расширений в /local<sup>26</sup> | Разбухание главного модуля main до 19 разнородных подсистем (от DB/DI/HTTP и ORM до UserTable, Grid и UI-фильтров)<sup>29</sup>; глобальный singleton EventManager с нетипизированными событиями OnBefore\* и мутабельными массивами в init.php<sup>30</sup>; «расширенное ядро» в Bitrix24, где копирование стандартных компонентов ломает обновления<sup>27</sup>; отсутствие границ владения таблицами и независимого SemVer | Разбиение packman 0.1.2 на 8 узких пакетов без доменных сущностей; замена OnBefore\* на статические \#\[Spi\]-порты и WithSlots; гейты TableWriteOwnershipGate и ProviderSizeGate (≤80 строк); разделение учётного CRM-ядра и state-machine событий через transactional outbox<sup>33</sup> |
| **Odoo** (Base + Addons / OCA) | Быстрая сборка CMS, e-commerce, CRM и ERP поверх единого реестра моделей (\_inherit, \_\_manifest\_\_.py, depends)<sup>34</sup> | Runtime monkey-patching методов ядра (SaleOrder.action_confirm = ...), скрыто зависящий от порядка загрузки модулей<sup>37</sup>; хрупкие цепочки \_inherit и XPath-переопределения без статических контрактов<sup>39</sup>; ломкие структурные изменения между мажорными версиями (по данным тестирования OCA-модулей против dev-ветки Odoo 20, слияние ir.model.access и ir.rule массово ломает совместимость)<sup>41</sup> | Полный запрет наследования и runtime-патчинга чужих доменных классов; детерминированная топологическая сортировка Кана с лексикографическим разрешением связей в PluginGraphCompiler<sup>42</sup>; строгие \#\[Api\]/#\[Spi\]/#\[Internal\] контракты |
| **Symfony / Sylius / API Platform 4+** | Гексагональные порты и адаптеры (Domain ← Infrastructure), необязательные headless-мосты без правки ядра (паттерн JoliMediaSyliusBundle)<sup>44</sup>; единый Command Bus для /api и /mcp (apip-ddd)<sup>46</sup>; Symfony BC Promise и roave/backward-compatibility-check<sup>47</sup>; monorepo subtree-split через splitsh/lite<sup>49</sup> | Протечка схемы БД в публичный API при прямом экспорте ORM-сущностей через плоский \#\[ApiResource\]<sup>51</sup>; выпуск пустых тегов для неизменённых пакетов при наивном сплите монорепо<sup>52</sup> | Изолированные опциональные мосты (commerz-vaulter-bridge, vaulter-azguard, sockit-chatom-bridge); единый OperationInvoker для REST и MCP; deptrac + roave/backward-compatibility-check в CI; ограничение @experimental максимум 1–2 минорными релизами и запрет в LTS<sup>47</sup> |
| **Laravel 13 + Filament 5 + Spatie** | Панельные плагины с ленивым boot() только внутри активной панели<sup>53</sup>; унифицированные UI-схемы<sup>54</sup>; явная публикация миграций publishesMigrations() вместо безусловной загрузки<sup>55</sup> | Неуправляемое автообнаружение провайдеров через PackageManifest::build() из installed.json<sup>57</sup>; утечка синглтонов и статического состояния в Octane<sup>59</sup>; блокировка пула PHP-FPM на долгоживущих SSE-соединениях<sup>61</sup> | Обязательный extra.laravel.dont-discover: \["\*"\]; 17-й статический гейт запрета безусловного loadMigrationsFrom(); разделение синхронного FPM-контура и выделенного SSE-relay |

### Архитектурное разрешение конфликта PHP-FPM, Octane/Fibers и SSE

Системный блокер №7 (tenant v1 запрещает Octane/Fibers и требует PHP-FPM с pm.max_requests=1 для poison-safety, тогда как corex/agentools ориентированы на Octane, а vaulter-ai удерживает SSE + PG LISTEN/NOTIFY внутри FPM) не снимается переходом на PHP 8.6. RFC *True Async* был отозван авторами 22 июля 2026 года, а добавленное в PHP 8.6 API Io\Poll предоставляет только низкоуровневый мультиплексор epoll/kqueue для event-loop библиотек вроде ReactPHP и AMPHP, не меняя синхронную модель FPM<sup>2</sup>.

Сохранение синхронного HTTP-контура на **PHP-FPM без PDO::ATTR_PERSISTENT** является единственно безопасным решением для tenant v1 по двум причинам. Во-первых, в долгоживущих воркерах Octane разделяемые между запросами роутер, DatabaseManager, синглтоны и статические свойства создают высокий риск межтенантной утечки состояния, причём даже spatie/laravel-multitenancy v4 прямо запрещает параллельные Fibers и корутины с переключением тенанта в одном процессе<sup>59</sup>. Во-вторых, как показано в инженерном анализе эксплуатации PHP-FPM с PostgreSQL, включение PDO::ATTR_PERSISTENT =\> true открывает пять режимов сбоя: осиротевшие транзакции (молчаливый откат записей следующего запроса), утечку сессионных pg_advisory_lock(), межтенантную утечку SET search_path, наследование work_mem/statement_timeout/RLS-переменных и накопление PREPARE/LISTEN/временных таблиц<sup>65</sup>.

Одновременно удержание SSE-стримов vaulter-ai в пуле PHP-FPM структурно ведёт к отказу сервиса: каждый подключённый клиент навечно занимает один FPM-воркер и одно прямое TCP-соединение к PostgreSQL для LISTEN/NOTIFY (несовместимое с PgBouncer в режиме transaction pooling), из-за чего при 20–50 активных SSE-клиентах на пуле сопоставимого размера все обычные HTTP-запросы падают с 504 Gateway Timeout<sup>61</sup>. Целевая топология разделяет два контура: основной транзакционный трафик обслуживает Nginx + PHP-FPM (с SafeTenantRuntime и ConnectionHygiene::resetAll() через DISCARD ALL на прямых соединениях или строго транзакционный SET LOCAL за PgBouncer<sup>68</sup>), а все долгоживущие потоки (vaulter-ai SSE, live-обновления chatom, LLM-стриминг) выносятся в выделенный non-blocking relay (существующий Rust-сервис agenthub, Node-хаб vaulter-collaboration или специализированный relay по паттерну Mercure / pg-event-server, держащий ровно 1 LISTEN-соединение на БД с поддержкой Last-Event-ID и X-Accel-Buffering: no)<sup>62</sup>. Для автономных FPM-only инсталляций vaulter-ai обязан предоставлять резервный транспорт short-lived cursor polling.

Кроме того, при переводе пакетов на **PHP 8.6.0** и **Laravel 13.44** необходимо учесть три новых runtime-инварианта: (1) новые безопасные дефолты сессий PHP 8.6 (session.cookie_samesite = Lax, cookie_httponly = 1, use_strict_mode = 1) требуют явного SameSite=None; Secure для кросс-сайтовых POST-коллбэков платёжных шлюзов и SAML SSO<sup>2</sup>; (2) функции fclose(), file_put_contents() и copy() в PHP 8.6 возвращают false при сбое сброса буфера или закрытия потока вместо тихого игнорирования — файловые драйверы vaulter обязаны явно проверять возвращаемое значение<sup>2</sup>; (3) в Laravel 13 опция cache.serializable_classes по умолчанию равна false, поэтому любые кэшируемые объекты (AzGuard, EntitlementSnapshot, agentools, knowkit) должны храниться как скалярные массивы/JSON либо быть явно перечислены в allowlist<sup>73</sup>.

## 2. Ациклический граф зависимостей экосистемы Axioma (4 уровня)

Граф ниже охватывает все 19 репозиториев Axioma (с расщеплением corex на cherry-pick L1 и списанный L2), выделяемое шасси flex-chassis, 9 опциональных мостов/сабпакетов и 3 продукта-потребителя.

> Фрагмент кода
>
> flowchart TB\
> classDef adopt fill:#e6f4ea,stroke:#137333,stroke-width:1.5px,color:#111111\
> classDef upgrade fill:#e8f0fe,stroke:#1a73e8,stroke-width:1.5px,color:#111111\
> classDef cherry fill:#fef7e0,stroke:#b06000,stroke-width:1.5px,color:#111111\
> classDef deprecate fill:#fce8e6,stroke:#c5221f,stroke-width:1.5px,stroke-dasharray: 5 5,color:#111111\
> classDef product fill:#f3e8fd,stroke:#7627bb,stroke-width:2px,color:#111111\
> \
> subgraph L0\["Level 0: Packman 0.1.2 Spine"\]\
> PM\["packman (8 pkgs, packages/core) \[Adopt + Minor PR: auto_load_migrations + Gate 17\]"\]:::adopt\
> end\
> \
> subgraph L1\["Level 1: Shared L1 Kernel and Chassis"\]\
> CH\["flex-chassis (kernel, wire, outbox, runtime, testing) \[Adopt / Extract Stage 2\]"\]:::adopt\
> CX_KEEP\["corex L1 primitives (BaseModel, sys_settings, sys_audit_log, OperationInvoker, Wakeup) \[Cherry-Pick\]"\]:::cherry\
> CX_SKIP\["corex legacy L2 (access, tenancy, custom-fields, workflow, search, tools MCP, flex/crm) \[Deprecate/Skip\]"\]:::deprecate\
> end\
> \
> subgraph L2A\["Level 2A: Core Domain Packages (16 PHP Repos + 1 Rust Sidecar)"\]\
> TNT\["tenant (4 pkgs) \[Upgrade PR: PR-T1 search_path + PHP 8.6 + PG19\]"\]:::upgrade\
> AZG\["azguard (5 pkgs) \[Upgrade PR: PR-A1 salt + read-conn + PHP 8.6\]"\]:::upgrade\
> TRF\["tariffler (4 pkgs) \[Upgrade PR: 3 WTs + D6 + PR-1..7 + S21\]"\]:::upgrade\
> BLM\["billium (4 pkgs, PHP ^8.6) \[Upgrade PR: PR-0..2 + PM 0.1.2\]"\]:::upgrade\
> CMZ\["commerz (12 pkgs) \[Upgrade PR: brick/math ^1.0 + ORD-01 + PM 0.1.2\]"\]:::upgrade\
> CLM\["controllm (4 pkgs, PHP ^8.6) \[Adopt: 100% reuse\]"\]:::adopt\
> VLT\["vaulter (8 pkgs) \[Upgrade PR: NodeDeletionGuard + PHP 8.6\]"\]:::upgrade\
> VCO\["vaulter-collaboration \[Upgrade PR: 8-file UUID + PHP 8.6\]"\]:::upgrade\
> VSH\["vaulter-sheets \[Upgrade PR: 8-file UUID + proj + CWE-1236\]"\]:::upgrade\
> VED\["vaulter-editor-pro \[Upgrade PR: tenant_id + Template/PDF SPI\]"\]:::upgrade\
> VAI\["vaulter-ai \[Upgrade PR: S21 2 providers + tenant_id + journal\]"\]:::upgrade\
> CHT\["chatom (8 pkgs) \[Upgrade PR: PM 0.1.2 + v1.0.0 + GDPR\]"\]:::upgrade\
> SCK\["sockit (5 pkgs, alpha) \[Upgrade PR: 4 Edufy PRs + PHP 8.6\]"\]:::upgrade\
> AGT\["agentools (6 pkgs) \[Upgrade PR: PR-AG1 L13 + rm Edufy + OpenAI\]"\]:::upgrade\
> KNW\["knowkit (11 pkgs) \[Upgrade PR: PR-K1 L13 + PHP 8.6\]"\]:::upgrade\
> PXM\["proxyma (2 pkgs) \[Upgrade PR: PHP 8.6 + PG19 + PM 0.1.2\]"\]:::upgrade\
> AHB\["agenthub (7 Rust crates) \[Adopt Sidecar: HTTP/SSE\]"\]:::adopt\
> end\
> \
> subgraph L2B\["Level 2B: Optional Cross-Package Bridges and Plugins"\]\
> AZD\["azguard-dynamic-roles \[Upgrade PR: PR-A2 DB roles\]"\]:::upgrade\
> VAZ\["vaulter-azguard \[Upgrade PR: PR-V1 SubjectEnumerator\]"\]:::upgrade\
> CTB\["controllm-tariffler \[Adopt\]"\]:::adopt\
> KCH\["knowkit-chatom \[Adopt: L13\]"\]:::adopt\
> KMC\["knowkit-mcp-bridge \[Upgrade PR: PR-K1 Stateless MCP 2026-07-28 Slot\]"\]:::upgrade\
> SCB\["sockit-chatom-bridge \[Upgrade PR: Comments Bridge\]"\]:::upgrade\
> CVB\["commerz-vaulter-bridge \[Planned Optional Bridge\]"\]:::upgrade\
> CAB\["commerz-azguard-bridge \[Planned Optional Bridge\]"\]:::upgrade\
> CBB\["commerz-billium-bridge \[Planned Optional Bridge\]"\]:::upgrade\
> end\
> \
> subgraph L3\["Level 3: Host Consumer Products (Host Adapters and Regional Drivers)"\]\
> FCRM\["FlexCRM (DB/acct + L2 RLS + AI CRM + Verticals)"\]:::product\
> FCMS\["FlexCMS (CMS + Portals + DAM + E-com)"\]:::product\
> EDUFY\["Edufy (14-Cell Multi-Schema EdTech)"\]:::product\
> end\
> \
> PM --\> CH\
> PM --\> CX_KEEP\
> PM --\> CX_SKIP\
> \
> PM --\> TNT\
> PM --\> AZG\
> PM --\> TRF\
> PM --\> BLM\
> PM --\> CMZ\
> PM --\> CLM\
> PM --\> VLT\
> PM --\> CHT\
> PM --\> SCK\
> PM --\> AGT\
> PM --\> KNW\
> PM --\> PXM\
> \
> VLT --\> VCO\
> VLT --\> VSH\
> VLT --\> VED\
> VLT --\> VAI\
> \
> AHB -. "HTTP/SSE ModelTransport" .-\> AGT\
> \
> AZG --\> AZD\
> VLT --\> VAZ\
> AZG --\> VAZ\
> CLM --\> CTB\
> TRF --\> CTB\
> KNW --\> KCH\
> CHT --\> KCH\
> KNW --\> KMC\
> PM --\> KMC\
> SCK --\> SCB\
> CHT --\> SCB\
> CMZ --\> CVB\
> VLT --\> CVB\
> CMZ --\> CAB\
> AZG --\> CAB\
> CMZ --\> CBB\
> BLM --\> CBB\
> \
> CH --\> FCRM\
> CX_KEEP --\> FCRM\
> TNT --\> FCRM\
> AZD --\> FCRM\
> TRF --\> FCRM\
> BLM --\> FCRM\
> CMZ --\> FCRM\
> CTB --\> FCRM\
> VAZ --\> FCRM\
> VCO --\> FCRM\
> VSH --\> FCRM\
> VED --\> FCRM\
> VAI --\> FCRM\
> KCH --\> FCRM\
> KMC --\> FCRM\
> SCB --\> FCRM\
> AGT --\> FCRM\
> PXM --\> FCRM\
> \
> CH --\> FCMS\
> TNT --\> FCMS\
> AZD --\> FCMS\
> TRF --\> FCMS\
> BLM --\> FCMS\
> CVB --\> FCMS\
> CAB --\> FCMS\
> CBB --\> FCMS\
> VAZ --\> FCMS\
> VED --\> FCMS\
> SCB --\> FCMS\
> KMC --\> FCMS\
> PXM --\> FCMS\
> \
> CH --\> EDUFY\
> TNT --\> EDUFY\
> AZG --\> EDUFY\
> CTB --\> EDUFY\
> BLM --\> EDUFY\
> CMZ --\> EDUFY\
> VAZ --\> EDUFY\
> VAI --\> EDUFY\
> KCH --\> EDUFY\
> SCK --\> EDUFY\
> AGT --\> EDUFY\
> PXM --\> EDUFY

Проверка транзитивного BFS-замыкания графа подтверждает изоляцию потребителей: FlexCRM собирает 26 upstream-узлов, FlexCMS — 20, Edufy — 19, при нулевом числе путей к corex-deprecated<sup>1</sup>. Между узлами уровня L2A отсутствуют горизонтальные связи (за исключением монорепо-семейства vaulter → vaulter-\*); все межпакетные интеграции вынесены в уровень L2B, что обеспечивает независимое версионирование, тестирование и сборку каждого доменного ядра.

## 3. Стратегия общего L1-ядра FlexCMS и FlexCRM, судьба CoreX и унификация MCP

### Сравнительная матрица стратегий конвергенции A, B и C

Выбор целевой стратегии выполнен по авторской шестикритериальной инженерной рубрике (сумма весов 1.00, оценки по шкале 1–10; метод расчёта — взвешенная сумма Σ вес × оценка)<sup>1</sup>:

| **Критерий (Вес)** | **Стратегия A: Рефакторинг corex** | **Стратегия B: Чистое flex-chassis поверх Packman + Edufy** | **Стратегия C: Гибридная 2-этапная конвергенция** |
|----|----|----|----|
| **Zero-Leakage и чистота L1** (0.25) | **6.0** — высокий риск остаточной связности из сшитого L1 (NON-003) и 112 таблиц | **9.5** — чистый фундамент поверх S00..S18, но риск повторного изобретения L1-аудита и шины операций | **9.2** — чистое ядро flex-chassis + перенос только отобранных L1-примитивов corex без легаси |
| **Срок выхода FlexCRM MVP, Phase 00–02** (0.20) | **4.0** — расщепление corex и устранение RDY-01..10 задерживают старт продукта на несколько спринтов | **8.5** — быстрый старт, но накладные расходы на повторную реализацию sys_audit_log/sys_settings/OperationInvoker | **9.0** — минимальный критический путь: шасси в монорепо на MVP + точечный перенос проверенных L1-примитивов |
| **Совместимость с FlexCMS** (0.20) | **5.5** — corex перекошен в CRM/tenancy и навязывает ненужную схему CMS-порталам | **8.0** — клеточное шасси подходит, но не хватает готовых L1-настроек и единого operation bus | **9.5** — одинаково точно покрывает и FlexCMS (i18n-страницы/URL, DAM, Commerz, panels), и FlexCRM (L2 холдинг, AI, verticals) |
| **Риск миграций и регрессий** (0.15) | **4.5** — высокий риск сломать существующих потребителей corex и унаследовать устаревшие квитанции RDY-02 | **8.5** — изоляция от corex, но расхождение контрактов операций с corex-operations | **9.0** — corex L2 жёстко отсечён через conflict, фиксы RDY-02/04/05/08 встроены с первого дня |
| **Соответствие 17 гейтам Packman 0.1.2** (0.10) | **6.5** — переписывание inline type: package пинов и провайдеров \>80 строк | **9.5** — нативная совместимость со всеми гейтами с первого коммита | **9.5** — переносимые L1-классы рефакторятся строго под 17 гейтов и PHP 8.4–8.6 |
| **Совокупная стоимость владения 3–5 лет** (0.10) | **5.5** — длительная поддержка двух конкурирующих моделей доступа и тенантинга | **8.5** — чистое шасси, но часть corex зависает в бессрочном сопровождении | **9.5** — единый L1-стек для 3+ продуктов, полный вывод corex в архив на этапе 2 |
| **Взвешенный итог** | **5.28 / 10 (Отклонить)** | **8.75 / 10 (Запасной)** | **9.25 / 10 (Принять)** |

Проверка расчёта: Стратегия A = 6.0×0.25 + 4.0×0.20 + 5.5×0.20 + 4.5×0.15 + 6.5×0.10 + 5.5×0.10 = 5.275 (5.28); Стратегия B = 9.5×0.25 + 8.5×0.20 + 8.0×0.20 + 8.5×0.15 + 9.5×0.10 + 8.5×0.10 = 8.75; Стратегия C = 9.2×0.25 + 9.0×0.20 + 9.5×0.20 + 9.0×0.15 + 9.5×0.10 + 9.5×0.10 = 9.25<sup>1</sup>.

### Двухэтапная конвергенция и матрица распределения примитивов

На **Этапе 1 (Phase 00–02, MVP FlexCRM)** пять пакетов шасси packages/{kernel,wire,outbox,runtime,testing} разрабатываются внутри монорепо FlexCRM, но сразу под финальными Composer-именами (axiomasoft/flex-\*), финальными пространствами имён Axioma\Flex\\ и строгим CI-запретом на ссылки к App\\ или продуктовым литералам. Сильные L1-примитивы corex (BaseModel с PG 19 DEFAULT uuidv7(), sys_settings, sys_audit_log с bigserial seq + BRIN, sys_feature_flags, OperationHandler/OperationInvoker, CloudEvents outbox, WakeupScheduler) переносятся выборочным cherry-pick с немедленным закрытием RDY-04, RDY-05, RDY-08 и RDY-02. Проблемные пакеты corex (corex-access, corex-tenancy, corex-custom-fields, corex-workflow, corex-search, corex-media, corex-tasks, corex-tools, products/flex-crm) фиксируются в режиме заморозки (security-only) и жёстко блокируются секцией conflict в composer.json всех новых продуктов. На **Этапе 2 (старт FlexCMS / Phase 03)** каталог packages/\* выносится через splitsh/lite в самостоятельный репозиторий axiomasoft/flex-chassis (v1.0.0), а FlexCRM, FlexCMS и Edufy переходят на его SemVer-теги из приватного реестра без единого изменения use-импортов<sup>49</sup>.

| **Слой / Пакет** | **Размещаемые примитивы и контракты** | **Потребление в FlexCRM** | **Потребление в FlexCMS** | **Потребление в Edufy** |
|----|----|----|----|----|
| **packman 0.1.2** | 4-уровневый DAG, PluginGraphCompiler (Kahn sort), 10 фасетов With\*, packman-schema (auto_load_migrations = false), packman-panels, sys_saved_view\*, 17 гейтов | Spine, клетки, панели, слоты вертикалей | Spine, админ-панели CMS и портала (packman-panels), сохранённые виды | Spine, 14 клеток |
| **flex-chassis/kernel** | BaseModel (PG 19 DEFAULT uuidv7()), ScopeDescriptor (W3, 0 литералов), продуктово-нейтральный LtreePathCodec, sys_settings, sys_feature_flags, sys_audit_log (bigserial seq + BRIN) | Базовые модели, аудит, настройки; LtreePathCodec обслуживает org_departments | Базовые модели, аудит, настройки; LtreePathCodec обслуживает дерево i18n-страниц, URL и категорий | Базовые модели 14 клеток, аудит, флаги |
| **flex-chassis/wire** | DomainOperationDescriptor, OperationHandler, OperationInvoker (валидация + AzGuard + аудит + идемпотентность + фикс RDY-04), единая проекция в REST/OpenAPI и MCP | Единая шина операций CRM, задач и вертикалей (UI + API + агенты) | Единая шина операций CMS, публикаций, витрины и AI-редактора контента | Единая шина операций EdTech и AI-тьютора |
| **flex-chassis/outbox** | CloudEvents 1.0 transactional outbox (FOR UPDATE SKIP LOCKED), WakeupDriver/WakeupScheduler, дедупликатор<sup>75</sup> | Доставка событий в биллинг, поиск, AI, Commerz | Инвалидация кэша страниц, CDN purge, вебхуки заказов | Межклеточные события |
| **flex-chassis/runtime и testing** | Bootstrap под dont-discover: \["\*"\], валидатор installed.json (RDY-05), cold-install harness, PG 19 фикстуры (WAIT FOR LSN, multi-schema) | FPM-изоляция и регрессия L1/L2 RLS | Multi-site/SaaS runtime и изоляция кэшей/тем | Multi-schema PG 19 harness |
| **Строго вне L1 (Domain / Host)** | Конкретная таблица sys_departments, кастомные поля, workflow-движок, поиск, CRM/CMS-сущности | Хост FlexCRM (org_companies/org_departments + RLS, CRM-ядро, вертикали) | Хост FlexCMS (i18n-страницы, URL-роутер, SEO, темы, витрина Commerz, DAM Vaulter) | Хост Edufy (LMS, расписание, биллинг курсов) |

Принципиальное отличие от ошибки Bitrix main состоит в том, что таблица sys_departments из corex **не переносится** в flex-chassis/kernel. Вместо неё в ядре закрепляется чистый SQL/PHP-примитив LtreePathCodec и LtreeHierarchyBehavior: FlexCRM строит на нём иерархию подразделений холдинга, а FlexCMS — дерево мультиязычных страниц и рубрик без единой чужой CRM-таблицы в базе CMS.

### Устранение дубля MCP-серверов: единый конвейер REST/OpenAPI и Stateless MCP 2026-07-28

Сосуществование corex-tools (2025-11-25) и knowkit/mcp-bridge завершается полным списанием corex-tools и построением единого конвейера операций по образцу API Platform 4 (apip-ddd), где REST-контроллеры и MCP-инструменты вызывают один и тот же OperationInvoker<sup>46</sup>:

> Фрагмент кода
>
> sequenceDiagram\
> autonumber\
> participant REST as HTTP REST OpenAPI Client\
> participant MCP as Stateless MCP Client 2026-07-28\
> participant BRIDGE as knowkit mcp-bridge StatelessMcpServer\
> participant REG as CanonicalToolRegistry Packman Slot\
> participant INV as flex-chassis wire OperationInvoker\
> participant BDG as BudgetGuard RDY-04 Fixed\
> participant AZG as AzGuard with active_role_id Salt\
> participant HND as Domain OperationHandler\
> \
> MCP-\>\>BRIDGE: POST /mcp with Headers Mcp-Method, Mcp-Name and JSON-RPC body\
> BRIDGE-\>\>BRIDGE: Verify Mcp-Method and Mcp-Name match JSON-RPC body else HTTP 400 or -32020\
> BRIDGE-\>\>REG: Resolve CanonicalTool by name with deterministic ordering and ttlMs\
> REG--\>\>BRIDGE: DomainOperationDescriptor\
> BRIDGE-\>\>INV: invoke operationId, payload, ExecutionContext ActorKind Agent\
> \
> REST-\>\>INV: invoke operationId, payload, ExecutionContext ActorKind User\
> \
> INV-\>\>BDG: consume BudgetScopeKey tenant, ActorKind, actorId, operationId\
> BDG--\>\>INV: Allowed with isolated user and agent buckets\
> INV-\>\>AZG: authorize actor, permission, resource, active_role_id\
> AZG--\>\>INV: Permit\
> INV-\>\>HND: handle typedCommand\
> HND--\>\>INV: OperationResult plus Outbox Events plus Audit Seq\
> INV--\>\>BRIDGE: Structured Output JSON Schema 2020-12\
> INV--\>\>REST: HTTP 200 or 201 JSON Response\
> BRIDGE--\>\>MCP: JSON-RPC Result with resultType complete or input_required

Четыре обязательных инварианта единого MCP-контура закрывают все выявленные риски безопасности и масштабирования. Во-первых, для предотвращения подмены маршрутизации (header spoofing) шлюз и StatelessMcpServer сверяют обязательные заголовки Mcp-Method и Mcp-Name с полями method и params.name тела JSON-RPC, немедленно отклоняя несовпадение кодом HTTP 400 или ошибкой спецификации MCP из диапазона -32020 до вызова OperationInvoker<sup>19</sup>. Во-вторых, фикс RDY-04 вшивает дискриминатор ActorKind (user \| agent \| system) и delegationRunId в BudgetScopeKey, полностью исключая ситуацию, когда автономный агент исчерпывает rate-limit или квоту живого пользователя. В-третьих, ответ tools/list всегда отсортирован детерминированно и возвращает ttlMs и cacheScope (global \| tenant \| principal), позволяя клиентам кэшировать каталог инструментов, стабилизировать prompt-кэш LLM и балансировать /mcp через обычный round-robin балансировщик без Redis-сессий<sup>20</sup>. В-четвёртых, knowkit/mcp-bridge работает в dual-era режиме (2026-07-28 с server/discover и MRTR resultType: "input_required" + fallback на 2025-11-25 для старых клиентов)<sup>20</sup>.

## 4. Спецификация Upstream-PR, PHP 8.6 SPI-интерфейсов и Packman-слотов

**Дисциплина версий PHP в SPI-контрактах:** все shared-пакеты (packman, tenant, azguard, vaulter\*, knowkit, commerz, tariffler, chatom, sockit, agentools, proxyma) объявляют "php": "\>=8.4 \<8.7". Представленные ниже интерфейсы и DTO полностью свободны от депрекаций PHP 8.6.0<sup>2</sup>, проходят строгий Zero-Leakage Audit (0 продуктовых и региональных литералов) и одновременно компилируются на PHP 8.4/8.5/8.6. Узковерсионный синтаксис PHP 8.5/8.6 (#\[\NoDiscard\], clone(\$this, \[...\]), \Time\Duration, SortDirection, readonly property defaults<sup>2</sup>) разрешён только в ^8.6-only репозиториях (billium, controllm, host-приложения).

### 4.1. tenant (PR-T1): безопасный multi-schema search_path в DatabaseFacility

Жёсткое принуждение SET search_path TO public в DatabaseFacility ломает мультисхемные БД аккаунтов (FlexCRM, FlexCMS, Edufy), но прямая подстановка пользовательских или конфигурационных строк в SET search_path создаёт уязвимость search_path hijacking (CVE-2018-1058)<sup>80</sup>. В PR-T1 объект-значение SearchPathSpec пропускает каждое имя схемы через строгий allowlist /^\[a-z\_\]\[a-z0-9\_\]{0,62}\$/ (автоматически блокируя \r/\n по правилам PG 19<sup>5</sup>, \$user, кавычки, а также любые схемы с префиксом pg\_, включая pg_temp и pg_catalog). Поскольку pg_catalog намеренно не добавляется в список после пользовательских схем, PostgreSQL ищет встроенные функции в pg_catalog в первую очередь, а исключение pg_temp лишает атакующего возможности перехватить разрешение объектов через временные таблицы<sup>80</sup>. Одновременно PostgresBindingVerifier явно квалифицирует public.tenant_binding и pg_catalog.pg_roles, проверка NOSUPERUSER + NOBYPASSRLS выполняется fail-closed при каждом подключении<sup>82</sup>, а restore(), verify() и ConnectionHygiene::resetAll() возвращают исходный search_path (RESET search_path / DISCARD ALL)<sup>65</sup>.

> PHP
>
> \<?php\
> \
> declare(strict_types=1);\
> \
> namespace Axioma\Tenant\Postgres\Contracts;\
> \
> use Axioma\Packman\Attributes\Api;\
> use Axioma\Packman\Attributes\Spi;\
> use Axioma\Tenant\Contracts\TenantContext;\
> use InvalidArgumentException;\
> \
> \#\[Api\]\
> enum SearchPathScope: string\
> {\
> case Session = 'session';\
> case TransactionLocal = 'transaction_local';\
> }\
> \
> \#\[Api\]\
> final readonly class SearchPathSpec\
> {\
> private const string IDENTIFIER_PATTERN = '/^\[a-z\_\]\[a-z0-9\_\]{0,62}\$/';\
> \
> /\*\* @var non-empty-list\<string\> \*/\
> public array \$schemas;\
> \
> /\*\*\
> \* @param non-empty-list\<string\> \$schemas\
> \*/\
> public function \_\_construct(\
> array \$schemas,\
> public bool \$appendPublicFallback = true,\
> ) {\
> \$normalized = \[\];\
> foreach (\$schemas as \$schema) {\
> if (!self::isSafeSchemaIdentifier(\$schema)) {\
> throw new InvalidArgumentException(\
> sprintf('Unsafe PostgreSQL schema identifier "%s" in SearchPathSpec.', \$schema),\
> );\
> }\
> if (!in_array(\$schema, \$normalized, true)) {\
> \$normalized\[\] = \$schema;\
> }\
> }\
> \
> if (\$this-\>appendPublicFallback && !in_array('public', \$normalized, true)) {\
> \$normalized\[\] = 'public';\
> }\
> \
> if (\$normalized === \[\]) {\
> throw new InvalidArgumentException('SearchPathSpec requires at least one schema.');\
> }\
> \
> \$this-\>schemas = \$normalized;\
> }\
> \
> public static function publicOnly(): self\
> {\
> return new self(\['public'\], appendPublicFallback: false);\
> }\
> \
> public static function isSafeSchemaIdentifier(string \$identifier): bool\
> {\
> if (preg_match(self::IDENTIFIER_PATTERN, \$identifier) !== 1) {\
> return false;\
> }\
> \
> return !str_starts_with(\$identifier, 'pg\_');\
> }\
> \
> public function toSqlIdentifierList(): string\
> {\
> \$quoted = array_map(\
> static fn (string \$schema): string =\> '"' . str_replace('"', '""', \$schema) . '"',\
> \$this-\>schemas,\
> );\
> \
> return implode(', ', \$quoted);\
> }\
> }\
> \
> \#\[Spi\]\
> interface SearchPathPolicy\
> {\
> public function resolveFor(TenantContext \$context, string \$connectionName): SearchPathSpec;\
> }\
> \
> \#\[Api\]\
> final readonly class DatabaseFacilityOptions\
> {\
> public function \_\_construct(\
> public ?SearchPathPolicy \$searchPathPolicy = null,\
> public SearchPathScope \$searchPathScope = SearchPathScope::Session,\
> public bool \$enforceNoBypassRls = true,\
> public bool \$verifyQualifiedPublicBinding = true,\
> public bool \$resetOnRestore = true,\
> ) {}\
> }

При searchPathPolicy === null DatabaseFacility применяет SearchPathSpec::publicOnly(), сохраняя 100% обратную совместимость со всеми существующими потребителями.

### 4.2. azguard (PR-A1, PR-A2): контекстная соль кэша, read-connection и DB-динамические роли

PR-A1 добавляет два тонких \#\[Spi\]-порта в azguard-core без единого изменения существующих публичных сигнатур. DecisionCacheContextContributor позволяет хосту примешивать произвольные контекстные измерения (активную роль active_role_id в FlexCRM, активный сайт/канал в FlexCMS) в ключ кэша решений через сортировку ключей, length-prefixed кодирование и hash('sha256', ...), исключая перекрёстное загрязнение кэша между ролями одного субъекта. AuthorityConnectionResolver устраняет ошибку authority_transaction в DB-per-tenant системах, возвращая изолированное read-only клонированное соединение к текущей БД тенанта (default_transaction_read_only = on), чтобы проверка прав внутри открытой write-транзакции никогда не зависела от её состояния.

> PHP
>
> \<?php\
> \
> declare(strict_types=1);\
> \
> namespace Axioma\AzGuard\Contracts;\
> \
> use Axioma\Packman\Attributes\Api;\
> use Axioma\Packman\Attributes\Spi;\
> \
> \#\[Api\]\
> final readonly class AuthorizationSubject\
> {\
> public function \_\_construct(\
> public string \$type,\
> public string \$id,\
> public ?string \$scopeKey = null,\
> ) {}\
> }\
> \
> \#\[Spi\]\
> interface DecisionCacheContextContributor\
> {\
> /\*\*\
> \* Stable namespace prefix matching /^\[a-z\]\[a-z0-9\_\]{1,31}\$/.\
> \*/\
> public function dimensionNamespace(): string;\
> \
> /\*\*\
> \* Deterministic scalar context dimensions salted into the decision cache key.\
> \*\
> \* @return array\<string, string\|int\|bool\|null\>\
> \*/\
> public function contribute(AuthorizationSubject \$subject): array;\
> }\
> \
> \#\[Api\]\
> final readonly class AuthorityReadConnection\
> {\
> /\*\*\
> \* @param array\<string, mixed\> \$runtimeOverrides\
> \*/\
> public function \_\_construct(\
> public string \$connectionName,\
> public bool \$enforceReadOnlySession = true,\
> public array \$runtimeOverrides = \[\],\
> ) {}\
> }\
> \
> \#\[Spi\]\
> interface AuthorityConnectionResolver\
> {\
> public function resolveReadConnection(?string \$scopeKey = null): AuthorityReadConnection;\
> }

По PR-A2 принимается решение реализовать хранимые в БД роли как **отдельный опциональный сабпакет axiomasoft/azguard-dynamic-roles**, а не перегружать базовый DatabaseSource в azguard-core. Потребители со статическими PHP-ролями BaseRole (Edufy) не несут накладных расходов на три дополнительные таблицы (azg_dynamic_roles, azg_dynamic_role_permissions, azg_subject_dynamic_roles) и лишние JOIN-ы, тогда как FlexCRM и FlexCMS получают единый нативный драйвер DatabaseDynamicRoleSource, который реализует оба контракта ProvidesGrants и FiltersQueries (полная противоположность обходу MatrixPermission::Evaluate в corex-access). Инвалидация кэша за O(1) при массовом изменении прав роли обеспечивается связкой инкремента azg_subject_revisions (при назначении/снятии роли) и регистрации внутреннего DecisionCacheContextContributor, подмешивающего currentCatalogRevision() в соль ключа кэша. Опциональный DynamicRoleActivationFilter позволяет хосту сузить стандартное OR-объединение всех ролей субъекта до единственной активной роли без протечки логики сессии в azguard.

> PHP
>
> \<?php\
> \
> declare(strict_types=1);\
> \
> namespace Axioma\AzGuard\DynamicRoles\Contracts;\
> \
> use Axioma\AzGuard\Contracts\AuthorizationSubject;\
> use Axioma\AzGuard\Contracts\FiltersQueries;\
> use Axioma\AzGuard\Contracts\ProvidesGrants;\
> use Axioma\Packman\Attributes\Api;\
> use Axioma\Packman\Attributes\Spi;\
> \
> \#\[Api\]\
> final readonly class DynamicRoleGrant\
> {\
> /\*\*\
> \* @param list\<string\> \$permissions\
> \* @param array\<string, string\|int\|bool\|null\> \$constraints\
> \*/\
> public function \_\_construct(\
> public string \$roleId,\
> public string \$roleCode,\
> public int \$roleRevision,\
> public array \$permissions,\
> public array \$constraints = \[\],\
> ) {}\
> }\
> \
> \#\[Spi\]\
> interface DynamicRoleActivationFilter\
> {\
> /\*\*\
> \* Returns narrowed role IDs for the current context, or null to preserve additive OR semantics.\
> \*\
> \* @param list\<string\> \$assignedRoleIds\
> \* @return list\<string\>\|null\
> \*/\
> public function filterActiveRoleIds(\
> AuthorizationSubject \$subject,\
> array \$assignedRoleIds,\
> ): ?array;\
> }\
> \
> \#\[Spi\]\
> interface DynamicRoleStore\
> {\
> /\*\*\
> \* @return list\<DynamicRoleGrant\>\
> \*/\
> public function findGrantsForSubject(AuthorizationSubject \$subject): array;\
> \
> /\*\*\
> \* Atomically replaces role permissions and increments catalog revision inside one TX.\
> \*\
> \* @param list\<string\> \$permissions\
> \*/\
> public function syncRolePermissions(string \$roleId, array \$permissions): int;\
> \
> public function assignRole(AuthorizationSubject \$subject, string \$roleId): int;\
> \
> public function revokeRole(AuthorizationSubject \$subject, string \$roleId): int;\
> \
> public function currentCatalogRevision(?string \$scopeKey = null): int;\
> }\
> \
> \#\[Api\]\
> interface DatabaseDynamicRoleSource extends ProvidesGrants, FiltersQueries\
> {\
> public function store(): DynamicRoleStore;\
> \
> public function activationFilter(): ?DynamicRoleActivationFilter;\
> }

### 4.3. vaulter\* (PR-V1, Legal Hold, вердикт по deny-грантам и 4 сателлита)

В vaulter-azguard (PR-V1) контракт SubjectEnumerator (расширяющий EnumeratesRoleSubjects) полностью заменяет NonEnumeratingPermissionDriver: адаптер получает канонический список всех субъектов авторизации актора (principal, роли, группы, организационные единицы) для выдачи ACL-грантов на папки и файлы в FlexCRM и FlexCMS без единого доменного термина в коде vaulter\*. В базовом vaulter вводится NodeDeletionGuard — превентивный \#\[Spi\]-порт, вызываемый на всех пяти путях удаления (trash, purge, batch_delete, recursive_folder_delete, version_purge) и транслирующий любое вето в NodeDeletionLockedException → HTTP 423 Locked (RFC 4918)<sup>86</sup>. Хост-приложение подключает политику хранения первичных учётных документов по ст. 29 402-ФЗ (не менее 5 лет после отчётного года)<sup>87</sup> или судебный Legal Hold на уровне хост-адаптера.

> PHP
>
> \<?php\
> \
> declare(strict_types=1);\
> \
> namespace Axioma\Vaulter\AzGuard\Contracts;\
> \
> use Axioma\Packman\Attributes\Api;\
> use Axioma\Packman\Attributes\Spi;\
> use Axioma\Vaulter\Drive\Contracts\EnumeratesRoleSubjects;\
> \
> \#\[Api\]\
> final readonly class SubjectIdentity\
> {\
> public function \_\_construct(\
> public string \$kind,\
> public string \$identifier,\
> ) {}\
> \
> public function canonicalKey(): string\
> {\
> return \$this-\>kind . ':' . \$this-\>identifier;\
> }\
> }\
> \
> \#\[Spi\]\
> interface SubjectEnumerator extends EnumeratesRoleSubjects\
> {\
> /\*\*\
> \* Enumerates all effective authorization subjects (principal, roles, groups, units)\
> \* for the given actor within the active scope.\
> \*\
> \* @return non-empty-list\<SubjectIdentity\>\
> \*/\
> public function enumerateForActor(string \$actorId, ?string \$scopeKey = null): array;\
> \
> public function exists(SubjectIdentity \$subject, ?string \$scopeKey = null): bool;\
> }
>
> PHP
>
> \<?php\
> \
> declare(strict_types=1);\
> \
> namespace Axioma\Vaulter\Drive\Contracts;\
> \
> use Axioma\Packman\Attributes\Api;\
> use Axioma\Packman\Attributes\Spi;\
> use DateTimeImmutable;\
> \
> \#\[Api\]\
> enum DeletionOperation: string\
> {\
> case Trash = 'trash';\
> case Purge = 'purge';\
> case BatchDelete = 'batch_delete';\
> case RecursiveFolderDelete = 'recursive_folder_delete';\
> case VersionPurge = 'version_purge';\
> }\
> \
> \#\[Api\]\
> final readonly class DeletionVeto\
> {\
> public function \_\_construct(\
> public string \$nodeId,\
> public string \$policyCode,\
> public string \$reason,\
> public ?DateTimeImmutable \$lockedUntil = null,\
> public int \$httpStatus = 423,\
> ) {}\
> }\
> \
> \#\[Spi\]\
> interface NodeDeletionGuard\
> {\
> /\*\*\
> \* Evaluates target nodes (including descendants for recursive operations).\
> \* Return an empty list to allow deletion.\
> \*\
> \* @param non-empty-list\<string\> \$nodeIds\
> \* @return list\<DeletionVeto\>\
> \*/\
> public function evaluate(\
> array \$nodeIds,\
> DeletionOperation \$operation,\
> string \$actorId,\
> ?string \$scopeKey = null,\
> ): array;\
> }

**Архитектурный вердикт по явным deny-грантам в Vaulter\Drive\Access\AccessResolver:** **отклонить внедрение явных deny-грантов и сохранить монотонную аддитивную модель с флагом restrictInheritance.** Этот выбор напрямую подтверждается эволюцией Google Drive (в феврале 2026 года Google упразднил выборочное снятие унаследованных прав на отдельных элементах, оставив строгое каскадное наследование и Limited Access с inheritedPermissionsDisabled = true)<sup>89</sup> и практикой эксплуатации иерархических ACL в NTFS и Zanzibar<sup>91</sup>.

| **Инженерный фактор** | **Монотонная модель + restrictInheritance (Принято)** | **Явные deny-гранты в дереве (Отклонено)** |
|----|----|----|
| **Обход дерева (P99 Latency)** | Ранний выход (early-exit): подъём по предкам останавливается, как только собрана требуемая маска прав или достигнут restrictInheritance = true | Обязательный полный проход до корня дерева и проверка всех групп актора ради обнаружения перебивающего deny<sup>92</sup> |
| **SQL-фильтрация листингов и поиска** | Позитивный индексированный EXISTS (...) semi-join | Тяжёлый AND NOT EXISTS (...) anti-join по всем предкам и субъектам из SubjectEnumerator, деградирующий селективность индексов |
| **Кэш и v_collaboration_permission_versions** | Инвалидация ограничена поддеревом узла; добавление в группу строго монотонно расширяет доступ | Установка deny на родительской папке или включение пользователя в группу с deny запускает массовый fan-out пересчёт v_collaboration_permission_versions по активным комнатам и усиливает риск stale-чтений (проблема «new enemy» в Zanzibar)<sup>91</sup> |
| **Аудит и сопровождение** | Конфиденциальная подпапка изолируется флагом restrictInheritance = true и явным белым списком субъектов<sup>89</sup> | Неочевидные конфликты приоритетов Explicit Deny \> Explicit Allow \> Inherited Deny \> Inherited Allow; стандарты администрирования прямо не рекомендуют deny на деревьях папок<sup>92</sup> |

Глобальные бизнес-запреты (Legal Hold, карантин антивируса, DLP-запрет записи/выгрузки) реализуются ортогональными \#\[Spi\]-политиками (NodeDeletionGuard, ContentProtectionPolicy), не усложняя граф ACL.

По четырём сателлитам vaulter\* формируются следующие точечные PR. В **vaulter-editor-pro (PR-VE1)** устраняется приведение нецелочисленного tenant_id в ExchangeOperations.php:966-968, подключается обязательная проверка ContentProtectionPolicy на write-путях и публикуются два продуктово-нейтральных SPI-порта (DocumentTemplateRenderer и DocumentExporter), отделяющие ядро редактора от конкретного движка рендеринга PDF (что особенно важно с учётом отставания старых PDF-библиотек вроде mPDF от PHP 8.6<sup>96</sup>).

> PHP
>
> \<?php\
> \
> declare(strict_types=1);\
> \
> namespace Axioma\Vaulter\EditorPro\Contracts;\
> \
> use Axioma\Packman\Attributes\Api;\
> use Axioma\Packman\Attributes\Spi;\
> \
> \#\[Api\]\
> enum DocumentExportFormat: string\
> {\
> case Pdf = 'pdf';\
> case Docx = 'docx';\
> case Html = 'html';\
> case Markdown = 'markdown';\
> }\
> \
> \#\[Api\]\
> final readonly class TemplateRenderRequest\
> {\
> /\*\*\
> \* @param array\<string, mixed\> \$variables\
> \*/\
> public function \_\_construct(\
> public string \$templateNodeId,\
> public array \$variables,\
> public string \$locale = 'en',\
> public bool \$strictPlaceholders = true,\
> ) {}\
> }\
> \
> \#\[Api\]\
> final readonly class RenderedDocument\
> {\
> /\*\*\
> \* @param list\<string\> \$unresolvedPlaceholders\
> \*/\
> public function \_\_construct(\
> public string \$mimeType,\
> public string \$binaryContent,\
> public string \$sha256,\
> public array \$unresolvedPlaceholders = \[\],\
> ) {}\
> }\
> \
> \#\[Api\]\
> final readonly class DocumentExportOptions\
> {\
> /\*\*\
> \* @param array\<string, scalar\|null\> \$metadata\
> \*/\
> public function \_\_construct(\
> public DocumentExportFormat \$format,\
> public string \$pageSize = 'A4',\
> public string \$orientation = 'portrait',\
> public ?string \$watermarkText = null,\
> public array \$metadata = \[\],\
> ) {}\
> }\
> \
> \#\[Spi\]\
> interface DocumentTemplateRenderer\
> {\
> public function supportsMimeType(string \$mimeType): bool;\
> \
> public function render(TemplateRenderRequest \$request): RenderedDocument;\
> }\
> \
> \#\[Spi\]\
> interface DocumentExporter\
> {\
> public function supports(string \$sourceMimeType, DocumentExportFormat \$targetFormat): bool;\
> \
> public function export(\
> string \$sourceBinary,\
> string \$sourceMimeType,\
> DocumentExportOptions \$options,\
> ): RenderedDocument;\
> }

В **vaulter-sheets (PR-VS1)** выполняется 8-файловый UUID-фикс (SheetsSchema, 3 SQL-файла, 3 писателя с заменой ?? 0, 2 воркера с удалением '0'/0 sentinels), внедряется идемпотентный SheetProjectionWorker для 7 существующих таблиц v_sheets_projection\_\* (отслеживание монотонного last_projected_revision на workbook_id, пакетный INSERT ... ON CONFLICT DO UPDATE, команда транзакционной перестройки sheets:projections:rebuild --workbook={uuid} и DLQ при битом AST формулы) и добавляется нейтрализатор CSV Formula Injection (**CWE-1236**) по методике OWASP WSTG 2026<sup>97</sup>. Нейтрализатор проверяет каждую текстовую ячейку на опасные стартовые символы =, +, -, @, \t (0x09), \r (0x0D), \n (0x0A), \| и их полноширинные Unicode-аналоги (＝, ＋, －, ＠), включая варианты после лидирующего пробела или табуляции, применяет строгое RFC 4180 квотирование против cell-breakout и поддерживает три режима CsvFormulaMitigationMode: дефолтный ExcelResistantTab (префикс \t внутри двойных кавычек "\t=1+1", устойчивый к сценарию «Открыть → Сохранить → Переоткрыть» в Microsoft Excel, где одиночный апостроф может утрачиваться)<sup>97</sup>, SingleQuote и явный opt-in RawTyped для машинных пайплайнов. В **vaulter-collaboration (PR-VC1)** проводится 8-файловый фикс VAULTER_HOST_KEYS=uuid (StrictRoomSchema, CollaborationSchema, CollaborationHub, CommandJournal, RoomOwnership, CommandActor, HubCommandController, SQL), исключающий тихий даунгрейд со strict на standard. В **vaulter-ai (PR-VA1)** оба провайдера (OfficeServiceProvider, DocumentsAiServiceProvider) переводятся под SchemaMigrationGuard, в v_ai_dispatches добавляется колонка tenant_id с миграцией backfill и индексом (tenant_id, created_at), live-команды расширяются операциями journal для текста и таблиц, а потоковый транспорт абстрагируется под внешний SSE-relay / cursor polling.

### 4.4. Packman, flex-chassis/wire и KnowKit: единый слот операций и MCP

Ниже приведены канонические контракты packman-schema (формализация auto_load_migrations = false), flex-chassis/wire (фикс RDY-04 и унифицированное описание доменной операции) и knowkit/mcp-bridge (Packman Slot knowkit.mcp.tools поверх StatelessMcpServer 2026-07-28).

> PHP
>
> \<?php\
> \
> declare(strict_types=1);\
> \
> namespace Axioma\Packman\Schema;\
> \
> use Axioma\Packman\Attributes\Api;\
> use Illuminate\Contracts\Config\Repository as ConfigRepository;\
> \
> \#\[Api\]\
> final readonly class SchemaMigrationGuard\
> {\
> public const string CONFIG_KEY = 'packman.schema.auto_load_migrations';\
> \
> public function \_\_construct(\
> private ConfigRepository \$config,\
> ) {}\
> \
> /\*\*\
> \* Fail-closed default: returns false unless the host explicitly opts into\
> \* automatic Laravel migration loading in config/packman-schema.php.\
> \*/\
> public function shouldAutoLoad(?string \$packageId = null): bool\
> {\
> \$setting = \$this-\>config-\>get(self::CONFIG_KEY, false);\
> \
> if (is_bool(\$setting)) {\
> return \$setting;\
> }\
> \
> if (is_array(\$setting) && \$packageId !== null) {\
> return (bool) (\$setting\[\$packageId\] ?? false);\
> }\
> \
> return false;\
> }\
> }
>
> PHP
>
> \<?php\
> \
> declare(strict_types=1);\
> \
> namespace Axioma\Flex\Wire\Contracts;\
> \
> use Axioma\Packman\Attributes\Api;\
> use Axioma\Packman\Attributes\Spi;\
> \
> \#\[Api\]\
> enum ActorKind: string\
> {\
> case User = 'user';\
> case Agent = 'agent';\
> case System = 'system';\
> }\
> \
> \#\[Api\]\
> final readonly class BudgetScopeKey\
> {\
> /\*\*\
> \* Fixes RDY-04: isolates rate-limit and cost budget buckets across\
> \* human users, autonomous agents, and background system workers.\
> \*/\
> public function \_\_construct(\
> public string \$tenantScope,\
> public ActorKind \$actorKind,\
> public string \$actorId,\
> public string \$operationId,\
> public ?string \$delegationRunId = null,\
> ) {}\
> \
> public function toCacheKey(): string\
> {\
> return sprintf(\
> 'op_budget:%s:%s:%s:%s:%s',\
> \$this-\>tenantScope,\
> \$this-\>actorKind-\>value,\
> \$this-\>actorId,\
> \$this-\>operationId,\
> \$this-\>delegationRunId ?? 'direct',\
> );\
> }\
> }\
> \
> \#\[Api\]\
> final readonly class DomainOperationDescriptor\
> {\
> /\*\*\
> \* @param array\<string, mixed\> \$inputJsonSchema JSON Schema 2020-12\
> \* @param array\<string, mixed\> \$outputJsonSchema JSON Schema 2020-12\
> \* @param list\<string\> \$requiredPermissions\
> \*/\
> public function \_\_construct(\
> public string \$operationId,\
> public string \$summary,\
> public string \$description,\
> public array \$inputJsonSchema,\
> public array \$outputJsonSchema,\
> public array \$requiredPermissions,\
> public bool \$readOnlyHint = false,\
> public bool \$destructiveHint = false,\
> public bool \$idempotentHint = false,\
> public bool \$exposeViaRest = true,\
> public bool \$exposeViaMcp = false,\
> public ?string \$httpMethod = null,\
> public ?string \$httpPath = null,\
> ) {}\
> }\
> \
> \#\[Api\]\
> final readonly class ExecutionContext\
> {\
> public function \_\_construct(\
> public string \$tenantScope,\
> public ActorKind \$actorKind,\
> public string \$actorId,\
> public string \$correlationId,\
> public ?string \$idempotencyKey = null,\
> public ?string \$delegationRunId = null,\
> ) {}\
> }\
> \
> \#\[Spi\]\
> interface OperationInvoker\
> {\
> /\*\*\
> \* Single execution pipeline serving HTTP REST/OpenAPI and Stateless MCP.\
> \*\
> \* @param array\<string, mixed\> \$input\
> \* @return array\<string, mixed\>\
> \*/\
> public function invoke(\
> string \$operationId,\
> array \$input,\
> ExecutionContext \$context,\
> ): array;\
> }
>
> PHP
>
> \<?php\
> \
> declare(strict_types=1);\
> \
> namespace Axioma\KnowKit\McpBridge\Contracts;\
> \
> use Axioma\Packman\Attributes\Api;\
> use Axioma\Packman\Attributes\Spi;\
> \
> \#\[Api\]\
> enum McpCacheScope: string\
> {\
> case Global = 'global';\
> case Tenant = 'tenant';\
> case Principal = 'principal';\
> case None = 'none';\
> }\
> \
> \#\[Api\]\
> final readonly class McpToolDefinition\
> {\
> /\*\*\
> \* @param array\<string, mixed\> \$inputSchema JSON Schema 2020-12\
> \* @param array\<string, mixed\>\|null \$outputSchema JSON Schema 2020-12\
> \*/\
> public function \_\_construct(\
> public string \$name,\
> public string \$description,\
> public array \$inputSchema,\
> public ?array \$outputSchema = null,\
> public bool \$readOnlyHint = false,\
> public bool \$destructiveHint = false,\
> public bool \$idempotentHint = false,\
> public int \$listCacheTtlMs = 60_000,\
> public McpCacheScope \$cacheScope = McpCacheScope::Tenant,\
> ) {}\
> }\
> \
> \#\[Api\]\
> final readonly class McpCallResult\
> {\
> /\*\*\
> \* Supports MCP 2026-07-28 stateless MRTR ("complete" \| "input_required").\
> \*\
> \* @param array\<string, mixed\>\|list\<mixed\>\|null \$structuredContent\
> \* @param list\<array\<string, mixed\>\> \$inputRequests\
> \*/\
> public function \_\_construct(\
> public string \$resultType,\
> public mixed \$structuredContent = null,\
> public string \$textFallback = '',\
> public array \$inputRequests = \[\],\
> public bool \$isError = false,\
> ) {}\
> }\
> \
> /\*\*\
> \* Packman Slot ID: "knowkit.mcp.tools"\
> \* Contributes tools into boundary-free CanonicalToolRegistry.\
> \*/\
> \#\[Spi\]\
> interface McpToolContributor\
> {\
> public const string SLOT_ID = 'knowkit.mcp.tools';\
> \
> /\*\*\
> \* @return list\<McpToolDefinition\>\
> \*/\
> public function describeTools(): array;\
> \
> /\*\*\
> \* @param array\<string, mixed\> \$arguments\
> \* @param array\<string, mixed\> \$meta Request \_meta (protocolVersion, clientInfo, inputResponses)\
> \*/\
> public function executeTool(\
> string \$toolName,\
> array \$arguments,\
> array \$meta,\
> ): McpCallResult;\
> }

Адаптер WireOperationMcpContributor (живущий на границе flex-chassis/wire и knowkit/mcp-bridge) регистрируется в Packman-слоте McpToolContributor::SLOT_ID, проецирует все DomainOperationDescriptor с флагом \$exposeViaMcp === true в McpToolDefinition и маршрутизирует executeTool() прямо в OperationInvoker::invoke() с ActorKind::Agent.

### 4.5. Консолидация остальных PR Phase 00

Для **tariffler** критичен строгий порядок очистки трёх worktrees до старта PR-бэклога:

1.  Провести аудит 13 грязных файлов в work/E7.1, оформить их чистыми атомарными коммитами с прогоном bin/packman gate.

2.  Выровнять отставшую ветку main, перенеся недостающие коммиты E2.3, E3.5 и E4.4.

3.  Последовательно отребейзить и влить work/E4.2 → work/E7.1 → work/E7.2 в main с полным прогоном PG 19 CI.

4.  Закрыть S21 в трёх провайдерах (TarifflerServiceProvider, SponsorshipServiceProvider, QuotasServiceProvider) через SchemaMigrationGuard, внедрить D6 total physical lock order — детерминированную сортировку ключей (scope_id, pool_id, period_key) перед SELECT ... FOR UPDATE с SET LOCAL lock_timeout и ретраем на SQLSTATE 40P01<sup>75</sup> — и влить Edufy PR-1..PR-7 (decideMany, spillover, sublimits, FundingCalendar, PoolMode::Capacity, split-phase prepare()/executePrepared(), исключающий удержание строчных блокировок во время сетевых I/O-вызовов<sup>75</sup>) плюс периоды quarterly/annual, выпустив базовый тег v0.1.0.

В **billium** первоочередной PR-0 (P0) заменяет все 2 214 захардкоженных ссылок public.billium\_\* на конфигурируемый валидированный SchemaQualifier и обязательно патчит два скрытых системных класса — LockSet.php (строки 133, 137) и OnlineDdl.php (строки 48, 60 и indexStatus()), где обращения к pg_catalog неявно предполагают схему public. Следом PR-1 добавляет календарный профиль 2027-01 и абстрактную учётную единицу credit, PR-2 вводит нейтральные типы первичных документов DocumentType::Act, DocumentType::UniversalTransfer, опциональный DocumentType::Proforma и таблицу billium_document_delivery (151 → 152 таблицы), а зависимость packman поднимается с 0.1.1 до 0.1.2 при сохранении PHP ^8.6 и PG \>=19.

В **commerz** выполняются переход на brick/math ^1.0 (удаление float-аргументов и замена RoundingMode::HALF_UP на HalfUp<sup>10</sup>), выравнивание packman на 0.1.2, реализация multi-seller ORD-01 (cart_placements + order_groups), поддержка двойного режима schema_scope = tenant\|central и стабилизация \#\[Spi\]-портов под будущие опциональные мосты commerz-azguard, commerz-vaulter и commerz-billium. В **agentools (PR-AG1)** сабпакет agentools/platform-laravel обновляется на Laravel ^13.0 (проверка PreventRequestForgery, Cache::touch(), serializable_classes<sup>73</sup>) и PHP \>=8.4 \<8.7, физически удаляется Edufy-утечка Host/EducationApi.php, а в agentools/platform-model-adapter добавляется OpenAiCompatibleTransport / AgentHubTransport наряду с Anthropic. В **knowkit (PR-K1)** пакет knowkit/laravel выравнивается с knowkit/chatom на Laravel ^13.0 и PHP \>=8.4 \<8.7, а knowkit/mcp-bridge переводится на McpToolContributor и dual-era MCP 2026-07-28. Завершают фазу **chatom** (PHP \<8.7, Packman 0.1.2, явный "axiomasoft/chatom": "1.0.0" в options.versions, опциональный subject-level GDPR-оркестратор поверх MessagePurgeMemberV2 и pruner chatom_agent_reply\_\*), **sockit** (PHP \<8.7, 4 Edufy PR — Posts::readMany, OutboxResourceGuard, Posts::erase с body = NULL, non-public schema — плюс новый опциональный мост sockit-chatom-bridge, подключаемый в хостах под feature-flag до закрытия alpha-фаз P6–P9) и **proxyma** (PHP \<8.7, Packman 0.1.2 и квалификация на PG 19 с обязательной проверкой отсутствия btree_gist индексов на inet/cidr<sup>5</sup>).

### 4.6. Граница Host-Only (строго вне upstream-пакетов)

В 19 upstream-репозиториях Axioma категорически запрещено размещать региональные, фискальные, платёжные и отраслевые реализации: платёжные драйверы YooKassa, T-Bank, CloudPayments, фискализацию 54-ФЗ (АТОЛ, CloudKassir), логистику СДЭК/Boxberry, расчёт российских налоговых режимов (базовая ставка НДС 22% с 1 января 2026 года и спецставки УСН 5%/7% с ежегодно индексируемыми порогами доходов — 20 / 272.5 / 490.5 млн ₽ в 2026 году и 20 / 288.25 / 518.85 млн ₽ в 2027 году<sup>102</sup>) и печатные PDF-формы счетов и УПД. Эти драйверы размещаются в хост-приложении или отдельном приватном пакете региональных драйверов, реализующем нейтральные SPI billium, commerz и vaulter-editor-pro. Аналогично строго на уровне хоста остаются конкретная оргмодель L2 холдинга (org_companies/org_departments и product-stage Facility с SET LOCAL), биллинговый клей flex1.ru (FlexCrmAuthorityVerifier, кэш EntitlementSnapshot по policy_epoch, локальные счётчики high-cardinality entity caps, релей BillableFeed → Billium usage.fact.v2), а также специфичные CRM-связки (msg_entity_channels, профили дисков crm_entity/vertical_object, реализации Commerz\CustomerDirectory/SellableProvider, Proxyma\OwnerAuthority Joint Claim и сметный контур 421/пр).

## 5. Мастер-таблица Upstream PR Backlog Phase 00

| **Репозиторий** | **PR ID** | **Точные файлы / классы / SPI** | **BC-совместимость** | **Выгодоприобретатели** | **Блокирующий CI-тест приёмки** |
|----|----|----|----|----|----|
| **packman** | PR-PM1 | packman-schema: config/packman-schema.php (auto_load_migrations =\> false), SchemaMigrationGuard; packman-core: 17-й гейт MigrationLoadingGate + ZeroLeakageGate | Minor (0.1.3), fail-closed default false с явным opt-in для standalone-тестов | FlexCRM, FlexCMS, Edufy | Негативный planted-violation тест для MigrationLoadingGate и ZeroLeakageGate; транзитивный тест packman-panels → packman-schema с S21 = 0 утечек |
| **corex** | PR-CX0 | Cherry-pick L1 в flex-chassis (BaseModel, sys_settings, sys_audit_log, OperationInvoker с фиксом RDY-04 BudgetScopeKey, WakeupScheduler); deprecation-маркеры на L2-модулях и corex-tools | BC для старых потребителей corex; новые хосты блокируют L2 через conflict | FlexCRM, FlexCMS | Тест RDY-04: исчерпание квоты ActorKind::Agent не влияет на ActorKind::User при том же tenant + operationId |
| **tenant** | PR-T1 | DatabaseFacility, DatabaseFacilityOptions, PostgresBindingVerifier, ConnectionHygiene::resetAll(), SearchPathSpec, SearchPathPolicy, composer.json (\>=8.4 \<8.7) | 100% BC (SearchPathSpec::publicOnly() при searchPathPolicy === null) | FlexCRM, FlexCMS, Edufy | PG 19 CI: multi-schema запрос + public.tenant_binding anti-shadowing тест + SQLi/CRLF rejection + fail-closed на BYPASSRLS и SUPERUSER |
| **azguard** | PR-A1 | DecisionCacheKeyBuilder, DecisionCacheContextContributor SPI, AuthorityConnectionResolver SPI, SchemaMigrationGuard, PHP \>=8.4 \<8.7 | 100% BC (пустой список контрибьюторов и дефолтный статический резолвер) | FlexCRM, FlexCMS, Edufy | Тест переключения active_role_id без cache poisoning + проверка прав внутри открытой write-TX (0 ошибок authority_transaction) |
| **azguard** | PR-A2 | Новый опциональный сабпакет axiomasoft/azguard-dynamic-roles: DynamicRoleStore, DynamicRoleActivationFilter, DatabaseDynamicRoleSource (ProvidesGrants + FiltersQueries), 3 таблицы azg_dynamic\_\* | 100% BC (opt-in сабпакет, 0 влияния на azguard-core) | FlexCRM, FlexCMS | Тест мутации прав роли с мгновенной инвалидацией через azg_subject_revisions/catalog revision + SQL pushdown тест FiltersQueries |
| **tariffler** | PR-1..PR-7 (+ Merge) | Слияние work/E4.2, work/E7.1, work/E7.2 → main (v0.1.0); S21 guard в 3 провайдерах (Tariffler, Sponsorship, Quotas); D6 lock order; decideMany, spillover, sublimits, FundingCalendar, PoolMode::Capacity, prepare/executePrepared, quarterly/annual | Minor 0.1.0 (аддитивный API) | FlexCRM, FlexCMS, Edufy | Stress-тест 16 параллельных транзакций на перекрёстных пулах в PG 19 (0 deadlocks 40P01); runtime-тест S21 (auto_load_migrations = false) |
| **billium** | PR-0 (P0) | SchemaQualifier на 2 214 ссылках public.billium\_\* + патчи LockSet.php:133,137 и OnlineDdl.php:48,60,indexStatus(); packman 0.1.2 | 100% BC (дефолтная схема public) | FlexCRM, FlexCMS, Edufy | Полный прогон test suite billium в PG 19 с REVOKE ALL ON SCHEMA public FROM app_role и размещением таблиц в схеме billing_cell |
| **billium** | PR-1, PR-2 | Профиль 2027-01 + unit credit; DocumentType::Act, UniversalTransfer, Proforma, таблица billium_document_delivery (151 → 152) | 100% BC (аддитивные enum-кейсы и новая таблица) | FlexCRM, FlexCMS, Edufy | Тест тарификации credit-фактов usage.fact.v2 в периоде 2027-01 и state-machine доставки Act/UniversalTransfer |
| **commerz** | PR-CM1 (ORD-01) | Апгрейд brick/math ^1.0 (удаление float и RoundingMode::HALF_UP → HalfUp); cart_placements + order_groups; \`schema_scope = tenant | central; packman 0.1.2\` | Minor 0.x / Major \>=1.0 (BC-break brick/math 1.0) | FlexCRM, FlexCMS, Edufy |
| **controllm** | Adopt | Без upstream-PR (contracts, core, tariffler, testkit уже на PHP ^8.6, L13, PG 19, Packman 0.1.2) | 100% BC (immutable pin) | FlexCRM, Edufy | Cold-install smoke-тест связки controllm-tariffler с tariffler v0.1.0 |
| **vaulter** | PR-V1 | vaulter: NodeDeletionGuard SPI + HTTP 423 на 5 путях удаления; vaulter-azguard: SubjectEnumerator (EnumeratesRoleSubjects) вместо NonEnumeratingPermissionDriver; PHP \>=8.4 \<8.7 | 100% BC (пустые guards = разрешено; fallback на user:{id}) | FlexCRM, FlexCMS, Edufy | Тест HTTP 423 Locked на всех 5 путях удаления + ACL-тест не-user субъекта (unit:\*/role:\*) с restrictInheritance = true |
| **vaulter-collaboration** | PR-VC1 | 8-файловый фикс VAULTER_HOST_KEYS=uuid (StrictRoomSchema, CollaborationSchema, CollaborationHub, CommandJournal, RoomOwnership, CommandActor, HubCommandController, SQL); PHP \>=8.4 \<8.7 | 100% BC (сохраняет int-режим, чинит uuid-режим) | FlexCRM | E2E-тест VAULTER_HOST_KEYS=uuid с ассертом mode === 'strict' (падение при любом даунгрейде на standard) |
| **vaulter-sheets** | PR-VS1 | 8-файловый UUID-фикс (SheetsSchema, 3 SQL, 3 писателя, 2 воркера); SheetProjectionWorker (7 таблиц v_sheets_projection\_\*); нейтрализатор CWE-1236; PHP \>=8.4 \<8.7 | 100% BC | FlexCRM | UUID round-trip тест + idempotent projection rebuild + матрица OWASP CWE-1236 (=, +, -, @, \t, \r, \n, full-width ＝, cell breakout) |
| **vaulter-editor-pro** | PR-VE1 | Фикс non-int tenant_id (ExchangeOperations.php:966-968); ContentProtectionPolicy на write-путях; DocumentTemplateRenderer + DocumentExporter SPI; PHP \>=8.4 \<8.7 | 100% BC | FlexCRM, FlexCMS | Тест UUID tenant_id в ExchangeOperations + write-block тест ContentProtectionPolicy + контрактный тест SPI шаблонизатора/PDF |
| **vaulter-ai** | PR-VA1 | SchemaMigrationGuard в OfficeServiceProvider и DocumentsAiServiceProvider; tenant_id в v_ai_dispatches; live-команды journal (текст/таблицы); абстракция SSE/polling; PHP \>=8.4 \<8.7 | 100% BC (миграция с backfill) | FlexCRM, Edufy | Runtime-тест S21 (auto_load_migrations = false) + tenant-isolation тест v_ai_dispatches + live-команды journal |
| **chatom** | PR-CH1 | PHP \>=8.4 \<8.7; packman 0.1.2; явный SemVer 1.0.0; опц. subject-level GDPR-оркестратор поверх MessagePurgeMemberV2 + pruner chatom_agent_reply\_\* | 100% BC (1.1.0) | FlexCRM, FlexCMS, Edufy | Cold-install без dev-main + GDPR erasure тест с обнулением PII + ретеншн-тест pruner |
| **sockit** | PR-SK1 | PHP \>=8.4 \<8.7; 4 Edufy PR (Posts::readMany, OutboxResourceGuard, Posts::erase body = NULL, non-public schema); новый мост sockit-chatom-bridge | Minor 0.x (alpha, feature-flagged) | FlexCRM, FlexCMS, Edufy | Multi-schema тест + Posts::erase (body IS NULL) + интеграционный тест sockit-chatom-bridge |
| **agentools** | PR-AG1 | agentools/platform-laravel → Laravel ^13.0 + PHP \>=8.4 \<8.7; удаление Host/EducationApi.php; OpenAiCompatibleTransport/AgentHubTransport в platform-model-adapter | Major (L12 drop) или 0.x minor | FlexCRM, Edufy | Laravel 13.44 + PHP 8.6.0 testbench + ZeroLeakageGate (0 совпадений EducationApi) + HTTP/SSE mock тест AgentHubTransport |
| **knowkit** | PR-K1 | knowkit/laravel → Laravel ^13.0 + PHP \>=8.4 \<8.7; knowkit/mcp-bridge: слот McpToolContributor, StatelessMcpServer (2026-07-28 + 2025-11-25 fallback) | Major (L12 drop) или 0.x minor | FlexCRM, FlexCMS, Edufy | Dual-era MCP conformance тест (server/discover, tools/list с ttlMs, отклонение подмены Mcp-Method/Mcp-Name, 0 Mcp-Session-Id) |
| **proxyma** | PR-PX1 | PHP \>=8.4 \<8.7; packman 0.1.2; PG 19 CI (аудит inet/cidr opclasses) | 100% BC | FlexCRM, FlexCMS, Edufy | Полный прогон test suite в PG 19 + проверка отсутствия btree_gist индексов на inet/cidr |
| **agenthub** | Adopt Sidecar | Внешний Rust-сервис (HTTP/SSE CLI/LLM пул + SmetaValidator 421/пр), не PHP-пакет | Контракт OpenAI/SSE HTTP API | FlexCRM, Edufy | Контрактный интеграционный тест AgentHubTransport (streaming SSE + timeout/cancel) |

## 6. Decision Tree: Upstream Core, Optional Bridge/Plugin и Host Adapter

Каждое предлагаемое изменение в экосистеме проходит формальное дерево решений из четырёх бинарных проверок на нейтральность, межпакетную связность, масштаб переиспользования и стоимость владения:

> Фрагмент кода
>
> flowchart TD\
> Q1{"1. Домен, юрисдикция и терминология на 100% нейтральны?"}\
> Q1 -- "Нет (РФ-налоги, 421/пр, специфика CRM, CMS или EdTech)" --\> HOST\["Host Adapter или приватный Regional Driver Pack"\]\
> Q1 -- "Да (универсальная механика)" --\> Q2{"2. Требуется связка 2 или более независимых пакетов L2A?"}\
> Q2 -- "Да" --\> BRIDGE\["Optional Bridge Package (L2B, 0 прямой связности в L2A)"\]\
> Q2 -- "Нет (в пределах 1 пакета)" --\> Q3{"3. Закрывает инвариант безопасности/расширяемости или нужен 2+ продуктам?"}\
> Q3 -- "Нет (нужно только 1 продукту)" --\> HOST\
> Q3 -- "Да" --\> Q4{"4. Вводит новые таблицы, тяжёлые зависимости или опциональный runtime?"}\
> Q4 -- "Нет (тонкий SPI-порт, багфикс или базовый примитив)" --\> CORE\["Upstream Core (SPI Port или Core Primitive)"\]\
> Q4 -- "Да (доп. таблицы/воркеры, не нужны всем)" --\> PLUGIN\["Optional Subpackage или Packman Plugin (L2B)"\]

### Прогон 10 реальных кейсов через Decision Tree

| **\#** | **Кейс** | **Результат прохождения Q1–Q4** | **Итоговое размещение** | **Точная точка привязки** | **Влияние на связность и TCO** |
|----|----|----|----|----|----|
| 1 | **РФ НДС 22% / 54-ФЗ / YooKassa** | Провал Q1 (локальная юрисдикция РФ и внешние провайдеры<sup>102</sup>) | **Host Adapter** (или приватный региональный драйвер-пак) | Реализация нейтральных SPI TaxCalculator, PaymentGateway, FiscalReceiptProvider в хосте | Ежегодные изменения лимитов УСН 5%/7%<sup>102</sup> и API банков не вызывают релизов ядра billium/commerz |
| 2 | **402-ФЗ Legal Hold (NodeDeletionGuard)** | Механизм вето: Q1=Да, Q2=Нет, Q3=Да, Q4=Нет; норма 5 лет по ст. 29 402-ФЗ<sup>87</sup>: Q1=Нет | **SPI в Upstream Core + политика в Host Adapter** | NodeDeletionGuard + HTTP 423 в vaulter; AccountingRetention402FzGuard в хосте | vaulter гарантирует невозможность обхода на 5 путях удаления, а каждый продукт подключает свои регуляторные правила |
| 3 | **Переключение активной роли (active_role_id)** | Контекстная соль и фильтр: Q1=Да, Q3=Да, Q4=Нет; хранение active_role_id в сессии: Q1=Нет | **SPI в Upstream Core + резолвер в Host Adapter** | DecisionCacheContextContributor в azguard, DynamicRoleActivationFilter в azguard-dynamic-roles; middleware в FlexCRM | Ноль CRM-терминологии в azguard; FlexCMS переиспользует тот же SPI для соли кэша по site_id |
| 4 | **DB-динамические роли (azguard-dynamic-roles)** | Q1=Да, Q2=Нет, Q3=Да (FlexCRM + FlexCMS), Q4=Да (3 новые таблицы) | **Optional Subpackage / Plugin (L2B)** | axiomasoft/azguard-dynamic-roles (ProvidesGrants + FiltersQueries + azg_subject_revisions) | Edufy остаётся на лёгких PHP BaseRole без лишней схемы; FlexCRM и FlexCMS полностью заменяют corex-access |
| 5 | **Шаблонизатор договоров + PDF-экспорт** | Порты: Q1=Да, Q3=Да, Q4=Нет; движок Gotenberg/Chromium: Q4=Да; тексты договоров: Q1=Нет | **SPI в Core + движок в Plugin + шаблоны в Host** | DocumentTemplateRenderer + DocumentExporter в vaulter-editor-pro; адаптер рендерера как плагин; шаблоны в хосте | Устраняет зависимость ядра от конкретного PDF-движка и изолирует риск несовместимости старых PDF-библиотек с PHP 8.6<sup>96</sup> |
| 6 | **Полиморфная привязка Chatom к сущностям (HasDiscussion)** | Универсальный контракт ссылки (owner_type, owner_id) нейтрален; msg_entity_channels и CRM-ACL — продуктовые | **Chassis Trait (flex-chassis) + Host Adapter** | Полиморфный контракт в chatom / trait в flex-chassis; msg_entity_channels в FlexCRM | chatom остаётся headless-мессенджером; FlexCMS (обсуждения заказов/страниц) и FlexCRM (Entity Spaces) делят один механизм |
| 7 | **L2 холдинг ltree + PG RLS** | LtreePathCodec и SearchPathPolicy: Q1=Да, Q3=Да; таблицы org_companies/org_departments и RLS-политики: Q1=Нет | **Примитивы в Chassis/tenant + оргмодель в Host** | LtreePathCodec в flex-chassis/kernel, PR-T1 в tenant; org\_\* и product-stage Facility (SET LOCAL) в FlexCRM | Исключает повторение ошибки corex-tenancy (19 жёстких таблиц root\_\*); FlexCMS строит на LtreePathCodec дерево URL |
| 8 | **Строительные сметы 421/пр** | Провал Q1 (отраслевая вертикаль и российский норматив Минстроя) | **Host Adapter (Vertical) + External Sidecar** | Вертикальный модуль FlexCRM → HTTP-клиент к agenthub (SmetaValidator) | Абсолютный ноль отраслевого кода в 18 PHP-пакетах и flex-chassis |
| 9 | **Tariffler → Billium overage relay** | Нейтральный релей: Q1=Да, Q2=Да (2 пакета L2A); тарифная сетка flex1.ru и policy_epoch: Q1=Нет | **Optional Bridge + Host Glue** | Нейтральный tariffler-billium-bridge (при появлении 2-го потребителя); FlexCrmAuthorityVerifier и EntitlementSnapshot в FlexCRM | Нулевая прямая Composer-зависимость между tariffler и billium; деградация биллинга не блокирует квотирование |
| 10 | **Commerz ↔ Vaulter / AzGuard / Billium мосты** | Q1=Да, Q2=Да (классическая композиция независимых L2A-ядер) | **Optional Bridges (L2B)** | commerz-vaulter-bridge, commerz-azguard-bridge, commerz-billium-bridge | Повторяет эталон Sylius (JoliMediaSyliusBundle<sup>44</sup>): commerz (113 таблиц, 0 tenant_id) остаётся самодостаточным |

## 7. Packman 0.1.2 Governance, Composer и кросс-продуктовый CI-регламент

### 7.1. Формализация packman.schema.auto_load_migrations и 17-й статический гейт

Для закрытия системного пробела S21 в axiomasoft/packman-schema (PR-PM1) формально объявляется ключ 'auto_load_migrations' =\> false в config/packman-schema.php и класс SchemaMigrationGuard (см. раздел 4.4), что исключает незапланированную автозагрузку миграций даже при транзитивном подключении packman-schema через packman-panels. Дополнительно в bin/packman gate вводится **17-й статический гейт MigrationLoadingGate** (вместе с подпроверкой **ZeroLeakageGate**), реализованный как AST-правило на nikic/php-parser / PHPStan custom rule<sup>105</sup>. Гейт анализирует все классы-наследники Illuminate\Support\ServiceProvider и Packman\ModuleServiceProvider и блокирует сборку при любом вызове \$this-\>loadMigrationsFrom(...) вне явной условной проверки SchemaMigrationGuard::shouldAutoLoad(...) или (bool) config('packman.schema.auto_load_migrations', false), а также запрещает DDL-вызовы вне database/migrations/ и WithSchema. ZeroLeakageGate проверяет AST-идентификаторы, строковые литералы, пути файлов и конфиги всех upstream-пакетов на отсутствие запрещённых продуктовых и региональных токенов (flexcrm, flex_crm, edufy, flexcms, flex_cms, construction, school, smeta, 402fz, yookassa). Каждый новый гейт в CI верифицируется на преднамеренном фикстуре-нарушении (planted violation), подтверждающем переход гейта в RED<sup>107</sup>.

### 7.2. Устранение разрыва 4 стадий готовности (RDY-01..RDY-10) и пошаговый регламент релиза

Системные дефекты продюсера (RDY-02, RDY-05, RDY-08) возникают, когда локальная готовность исходников пакета приравнивается к готовности холодной установки у потребителя. Единый четырёхстадийный конвейер закрывает этот разрыв для всех 19 репозиториев:

> Фрагмент кода
>
> flowchart LR\
> S1\["Stage 1: Producer PR (PHP 8.4-8.6, PG19, 17 Gates, BC Check, No-Skip RDY-08)"\]\
> S2\["Stage 2: Candidate Artifact (splitsh/lite, validate --strict, Signed Receipt RDY-02)"\]\
> S3\["Stage 3: Cold-Installed Qualification (PHP 8.6.0, L13.44, PG19, Node 26.13.1 + libatomic1: FlexCRM + FlexCMS + Edufy)"\]\
> S4\["Stage 4: Stable SemVer Release (Immutable Git Tag -\> Private Registry -\> Consumer Lockfile PR)"\]\
> \
> S1 -- "17 Gates + 0 skipped" --\> S2\
> S2 -- "5 fail-closed fetch-private checks" --\> S3\
> S3 -- "All 3 consumers GREEN" --\> S4\
> S1 -. "Fail" .-\> R1\["Block Merge"\]\
> S3 -. "Consumer Regression" .-\> R2\["Reject Candidate"\]

Пошаговый регламент выпуска любого upstream-изменения:

1.  **Stage 1 — Проверка продюсера:** запуск тестовой матрицы PHP (8.4, 8.5, 8.6.0 для shared-пакетов; 8.6.0 для billium/controllm), PostgreSQL 19.0 (том /var/lib/postgresql<sup>7</sup>) и Node 26.13.1 + libatomic1 (для vaulter\*/chatom)<sup>14</sup>; прогон всех 17 гейтов bin/packman gate; запуск roave/backward-compatibility-check относительно последнего SemVer-тега для \>=1.0 пакетов<sup>48</sup>; закрытие RDY-08 обязательными флагами PHPUnit --fail-on-skipped --fail-on-incomplete --fail-on-deprecation --fail-on-risky (запрет маркеров «отложенных тестов»).

2.  **Stage 2 — Сборка кандидата и квитанция:** для мультипакетных монорепо выполняется splitsh/lite с пропуском неизменённых сабпакетов (исключая выпуск пустых тегов<sup>50</sup>); генерируется подписанная квитанция release-receipt.json с точным Git SHA, SHA-256 дерева файлов, версиями PHP/PG/Packman и дайджестом тестового прогона (закрывает RDY-02); инструмент fetch-private применяет все 5 fail-closed проверок (запрет path-traversal и symlink-escape, наличие коммита в истории, чистый source worktree, точное совпадение HEAD с пином, сверка (subdir, package_name) с composer.json).

3.  **Stage 3 — Холодная кросс-продуктовая квалификация:** параллельный fan-out в чистых Docker-контейнерах FlexCRM, FlexCMS и Edufy устанавливает кандидата строго командой COMPOSER_MIRROR_PATH_REPOS=1 composer update \<target-pkgs\> --with-all-dependencies<sup>109</sup>; валидатор flex-chassis/runtime проверяет целостность vendor/composer/installed.json и отсутствие dev-main (RDY-05); прогоняются runtime-гейт S21 (migrate --pretend подтверждает 0 незарегистрированных миграций при auto_load_migrations = false), проверка extra.laravel.dont-discover === \["\*"\] и сквозные smoke-тесты всех затронутых продуктов.

4.  **Stage 4 — Публикация тега и обновление потребителей:** только при статусе GREEN во всех затронутых продуктах создаётся immutable Git-тег vX.Y.Z, пересобирается индекс приватного Composer-реестра и автоматически открываются PR обновления composer.lock в FlexCRM, FlexCMS и Edufy.

### 7.3. Стратегия Composer-дистрибуции, SemVer и выноса flex-chassis

На переходном этапе **Phase 00–01** используется связка private-packages.json + закалённый fetch-private + BFS-замыкание всех транзитивных path-репозиториев с явным указанием SemVer в options.versions (включая "axiomasoft/chatom": "1.0.0", без 'dev-main' и без inline type: package)<sup>111</sup> и обязательным COMPOSER_MIRROR_PATH_REPOS=1 (физическое копирование файлов вместо симлинков для воспроизводимости Docker/CI)<sup>109</sup>. Начиная с **Phase 02 (3+ продукта)** экосистема переводится на приватный Composer v2 реестр (/p2/%package%.json + ZIP-архивы релизов): управляемый **Private Packagist** (вебхуки, мониторинг CVE, командные ACL<sup>113</sup>) либо self-hosted **Satis / Repman / Pricore** на собственной инфраструктуре (статические ZIP-снимки, отсутствие vendor lock-in и полная автономность сборок от доступности Git-хоста<sup>115</sup>). В composer.json каждого продукта приватный реестр объявляется первым с "canonical": true и "only": \["axiomasoft/\*"\], что полностью блокирует атаки dependency confusion со стороны публичного Packagist<sup>118</sup>.

Политика SemVer при массовых платформенных апгрейдах подчиняется правилам **Symfony BC Promise**<sup>47</sup>: расширение верхней границы (php \>=8.4 \<8.6 → \>=8.4 \<8.7, packman 0.1.1 → 0.1.2 без поломки API) и добавление новых \#\[Spi\]-портов выпускаются как **MINOR** (0.x.0 → 0.(x+1).0 или 1.0.0 → 1.1.0); отказ от Laravel 12 (agentools, knowkit), поднятие минимума до PHP ^8.6 или переход на несовместимый brick/math ^1.0 требуют **MAJOR** (2.0.0) для стабильных \>=1.0 пакетов и документированного **MINOR** с UPGRADING.md для 0.x-линии. В \>=1.0 пакетах запрещено добавлять, удалять или менять сигнатуры методов существующих \#\[Api\]/#\[Spi\]-интерфейсов в минорных релизах<sup>47</sup>; расширение проводится через новый саб-интерфейс или дополнительный SPI-порт, а устаревшие контракты маркируются \#\[\Deprecated\] с минимальным окном сопровождения 12 месяцев (по аналогии с политикой MCP PHP SDK<sup>119</sup>).

Безболезненный вынос packages/{kernel,wire,outbox,runtime,testing} из монорепо FlexCRM в общий репозиторий axiomasoft/flex-chassis обеспечивается тремя шагами:

1.  С первого коммита каждый из пяти каталогов имеет собственный composer.json с финальным именем axiomasoft/flex-{kernel,wire,outbox,runtime,testing}, финальным PSR-4 Axioma\Flex\\, нулевыми зависимостями на app/ и явным "0.1.0" в options.versions.

2.  В CI FlexCRM работают deptrac и ZeroLeakageGate, блокирующие любой импорт из App\\ или продуктовых клеток внутрь packages/\*.

3.  При запуске FlexCMS выполняется splitsh/lite из FlexCRM/packages/\* в репозиторий axiomasoft/flex-chassis, ставится тег v1.0.0, а локальные path-записи в FlexCRM/composer.json заменяются на одну запись приватного Composer-реестра без единой правки use-импортов в коде продукта.

### 7.4. Чек-лист запрещённых антипаттернов (CI Fail-Closed)

| **Антипаттерн** | **Инженерный риск** | **Автоматический блокирующий гейт** |
|----|----|----|
| **composer update --lock** | Перезаписывает content-hash без пересчёта графа зависимостей и скрывает рассинхрон composer.lock<sup>110</sup> | Запрет в CI/Makefile + composer validate --strict |
| **Пины 'dev-main' или inline type: package** | Невоспроизводимые сборки, обход SemVer и поломка BFS-замыкания | Статический аудит composer.json + валидатор installed.json (RDY-05) |
| **Безусловный \$this-\>loadMigrationsFrom()** | Неконтролируемый запуск миграций чужих пакетов в неверной схеме PG (S21) | 17-й гейт MigrationLoadingGate + runtime-гейт S21 |
| **Отсутствие "dont-discover": \["\*"\]** | Недетерминированная регистрация провайдеров из installed.json в обход PluginGraphCompiler<sup>58</sup> | ConfigCompositionGate в bin/packman gate |
| **Симлинки path-репо в CI без COMPOSER_MIRROR_PATH_REPOS=1** | Попадание некоммиченных файлов и поломка путей внутри контейнеров<sup>109</sup> | Обязательный COMPOSER_MIRROR_PATH_REPOS=1 + 5 проверок fetch-private |
| **Продуктовые или региональные литералы в upstream** | Блокировка переиспользования пакета между FlexCRM, FlexCMS и Edufy (инцидент Host/EducationApi.php) | ZeroLeakageGate в bin/packman gate |
| **Прямая интерполяция в SET search_path или PDO::ATTR_PERSISTENT =\> true** | CVE-2018-1058 search_path hijacking и 5 режимов межтенантной утечки состояния PG под FPM<sup>65</sup> | Allowlist SearchPathSpec + RuntimeGlobalsGate + тест ConnectionHygiene |
| **Явные deny-гранты в дереве папок Vaulter** | Утрата early-exit, деградация SQL-поиска и штормы инвалидации v_collaboration_permission_versions | Архитектурный запрет в AccessResolver (только монотонное наследование + restrictInheritance) |
| **SSE-циклы с LISTEN/NOTIFY в основном пуле PHP-FPM** | Голодание пула FPM (504 Gateway Timeout) и исчерпание соединений PG<sup>61</sup> | Вынос SSE в dedicated relay sidecar + жёсткий request_terminate_timeout в основном FPM-пуле |
| **Отложенные тесты со статусом PASS (RDY-08)** | Ложнозелёная квалификация сломанного пакета перед релизом | Обязательные флаги PHPUnit --fail-on-skipped --fail-on-incomplete --fail-on-deprecation |

#### Источники

1.  [<u>unknown_url</u>](http://docs.google.com/unknown_url)

2.  PHP 8.6 Release Announcement, [<u>https://www.php.net/releases/8.6/en.php</u>](https://www.php.net/releases/8.6/en.php)

3.  Laravel Release Cycle: Versions, Support Policy, and Dates, [<u>https://laravel-news.com/laravel-releases</u>](https://laravel-news.com/laravel-releases)

4.  [<u>https://www.ignathedev.com/en/blog/laravel-13-44-form-request-model-lookups</u>](https://www.ignathedev.com/en/blog/laravel-13-44-form-request-model-lookups)

5.  PostgreSQL 19.0 Release Notes, [<u>https://www.postgresql.org/docs/release/19.0/</u>](https://www.postgresql.org/docs/release/19.0/)

6.  PostgreSQL 19 on ClickHouse Managed Postgres, from day one, [<u>https://clickhouse.com/blog/postgresql-19-on-clickhouse-managed-postgres-from-day-one</u>](https://clickhouse.com/blog/postgresql-19-on-clickhouse-managed-postgres-from-day-one)

7.  postgres - Official Image - Docker Hub, [<u>https://hub.docker.com/\_/postgres</u>](https://hub.docker.com/_/postgres)

8.  Postgres Docker: The Complete 2026 Guide - DB Pro Blog, [<u>https://www.dbpro.app/blog/postgres-docker</u>](https://www.dbpro.app/blog/postgres-docker)

9.  Postgres 18 moved PGDATA, and my warning about it was wrong, [<u>https://hupden.com/blog/postgres-18-moved-pgdata-and-my-warning-was-wrong</u>](https://hupden.com/blog/postgres-18-moved-pgdata-and-my-warning-was-wrong)

10. math/CHANGELOG.md at main · brick/math - GitHub, [<u>https://github.com/brick/math/blob/master/CHANGELOG.md</u>](https://github.com/brick/math/blob/master/CHANGELOG.md)

11. Disallow float inputs · Issue \#105 · brick/math - GitHub, [<u>https://github.com/brick/math/issues/105</u>](https://github.com/brick/math/issues/105)

12. brick/math reaches 1.0.0 : r/PHP - Reddit, [<u>https://www.reddit.com/r/PHP/comments/1webd40/brickmath_reaches_100/</u>](https://www.reddit.com/r/PHP/comments/1webd40/brickmath_reaches_100/)

13. Node.js 26 LTS Adds a Modern Date API and Support to 2029, [<u>https://privatedevops.com/news/nodejs-26-lts</u>](https://privatedevops.com/news/nodejs-26-lts)

14. Node.js 26 LTS: What's New and How to Upgrade, [<u>https://iotdigitaltwinplm.com/node-js-26-lts-what-s-new-breaking-changes-and-how-to-upgrade-from-node-22-and-24-2026/</u>](https://iotdigitaltwinplm.com/node-js-26-lts-what-s-new-breaking-changes-and-how-to-upgrade-from-node-22-and-24-2026/)

15. How to Install NVM and Node.js on Debian 13 & 12 - TecAdmin, [<u>https://tecadmin.net/install-nvm-on-debian/</u>](https://tecadmin.net/install-nvm-on-debian/)

16. managed Node 26 install fails silently on minimal Ubuntu (exit 127, [<u>https://github.com/NousResearch/hermes-agent/issues/87460</u>](https://github.com/NousResearch/hermes-agent/issues/87460)

17. Releases · modelcontextprotocol/modelcontextprotocol - GitHub, [<u>https://github.com/modelcontextprotocol/modelcontextprotocol/releases</u>](https://github.com/modelcontextprotocol/modelcontextprotocol/releases)

18. What Is MCP? The Model Context Protocol Explained (2026), [<u>https://mcp.so/blog/what-is-mcp</u>](https://mcp.so/blog/what-is-mcp)

19. Model Context Protocol (MCP) Explained: Messages, Transports, Auth, [<u>https://safeguard.sh/resources/blog/model-context-protocol-mcp-explained-messages-transports-and-authorization</u>](https://safeguard.sh/resources/blog/model-context-protocol-mcp-explained-messages-transports-and-authorization)

20. [<u>https://blog.modelcontextprotocol.io/posts/2026-07-28/</u>](https://blog.modelcontextprotocol.io/posts/2026-07-28/)

21. MCP in 2026: What We Hoped vs. What Happened \| Pento AI, [<u>https://www.pento.ai/blog/mcp-in-2026-what-changed</u>](https://www.pento.ai/blog/mcp-in-2026-what-changed)

22. MCP Goes Stateless: What the 2026-07-28 Spec Changes and How, [<u>https://betterstack.com/community/guides/ai/mcp-stateless/</u>](https://betterstack.com/community/guides/ai/mcp-stateless/)

23. Laravel MCP 1.0 Is Released - Laravel News, [<u>https://laravel-news.com/laravel-mcp-1-0</u>](https://laravel-news.com/laravel-mcp-1-0)

24. Releases · modelcontextprotocol/php-sdk - GitHub, [<u>https://github.com/modelcontextprotocol/php-sdk/releases</u>](https://github.com/modelcontextprotocol/php-sdk/releases)

25. Examples - MCP PHP SDK, [<u>https://php.sdk.modelcontextprotocol.io/examples/</u>](https://php.sdk.modelcontextprotocol.io/examples/)

26. Понимание ядра D7 в Битрикс: отличия, примеры, преимущества, [<u>https://sendev.ru/blog/1c-bitrix/ponimanie-bitriks-d7/</u>](https://sendev.ru/blog/1c-bitrix/ponimanie-bitriks-d7/)

27. [<u>https://habr.com/ru/articles/502372/</u>](https://habr.com/ru/articles/502372/)

28. [<u>https://docs.1c-bitrix.ru/pages/framework/architecture.html</u>](https://docs.1c-bitrix.ru/pages/framework/architecture.html)

29. [<u>https://docs.1c-bitrix.ru/pages/api-reference/main/index.html</u>](https://docs.1c-bitrix.ru/pages/api-reference/main/index.html)

30. События в D7 ORM: OnBeforeAdd, OnAfterUpdate и другие, [<u>https://goroshcko.ru/razrabotka/1c-bitrix/sobytija-v-d7-orm-onbeforeadd-onafterupdate-i-drugie-polnyj-kontrol-nad-dannymi/</u>](https://goroshcko.ru/razrabotka/1c-bitrix/sobytija-v-d7-orm-onbeforeadd-onafterupdate-i-drugie-polnyj-kontrol-nad-dannymi/)

31. Главный модуль:События:OnBeforeEventAdd - 1С-Битрикс, [<u>https://dev.1c-bitrix.ru/api_help/main/events/onbeforeeventadd.php</u>](https://dev.1c-bitrix.ru/api_help/main/events/onbeforeeventadd.php)

32. События - Bitrix24: Книга разработчика, [<u>https://bx24devbook.website.yandexcloud.net/Razrabotka/Tehnologii/Sobytia.html</u>](https://bx24devbook.website.yandexcloud.net/Razrabotka/Tehnologii/Sobytia.html)

33. [<u>https://habr.com/ru/articles/1021044/</u>](https://habr.com/ru/articles/1021044/)

34. How to customize an existing module in Odoo: A comprehensive guide, [<u>https://medium.com/zen8labs/how-to-customize-an-existing-module-in-odoo-a-comprehensive-guide-fe0b768ca0aa</u>](https://medium.com/zen8labs/how-to-customize-an-existing-module-in-odoo-a-comprehensive-guide-fe0b768ca0aa)

35. Modular Architecture in Odoo: Designing Custom Modules for Long, [<u>https://4devnet.com/modular-architecture-in-odoo-designing-custom-modules-for-long-term-scalability/</u>](https://4devnet.com/modular-architecture-in-odoo-designing-custom-modules-for-long-term-scalability/)

36. How to Build a Custom Odoo Module: Step-by-Step, [<u>https://www.mastersoftwaresolutions.com/how-to-build-a-custom-odoo-module/</u>](https://www.mastersoftwaresolutions.com/how-to-build-a-custom-odoo-module/)

37. Monkey Patching in Odoo - Medium, [<u>https://medium.com/@niralchaudhary9/monkey-patching-in-odoo-fc09e8b98188</u>](https://medium.com/@niralchaudhary9/monkey-patching-in-odoo-fc09e8b98188)

38. What is Monkey Patching & How It Can Be Applied in Odoo 18, [<u>https://www.cybrosys.com/blog/what-is-monkey-patching-how-it-can-be-applied-in-odoo-18</u>](https://www.cybrosys.com/blog/what-is-monkey-patching-how-it-can-be-applied-in-odoo-18)

39. Is Odoo Customization Upgrade-Safe? What Developers Must Know, [<u>https://nerithonx.com/blog/is-odoo-customization-upgrade-safe/</u>](https://nerithonx.com/blog/is-odoo-customization-upgrade-safe/)

40. Why Odoo Migrations Fail \| Bobby Bernier, [<u>https://bobbybernier.co.uk/blog/odoo-migration-failures/</u>](https://bobbybernier.co.uk/blog/odoo-migration-failures/)

41. PSA for anyone porting OCA modules: ir.model.access and ir.rule, [<u>https://www.reddit.com/r/Odoo/comments/1wiqmw3/psa_for_anyone_porting_oca_modules_irmodelaccess/</u>](https://www.reddit.com/r/Odoo/comments/1wiqmw3/psa_for_anyone_porting_oca_modules_irmodelaccess/)

42. Kahn's Algorithm for Topological Sorting \| by Robert David Hernandez, [<u>https://medium.com/@robhernandez5/kahns-algorithm-for-topological-sorting-26f29f2eaf48</u>](https://medium.com/@robhernandez5/kahns-algorithm-for-topological-sorting-26f29f2eaf48)

43. Topological Sort - USACO Guide, [<u>https://usaco.guide/gold/toposort</u>](https://usaco.guide/gold/toposort)

44. JoliMediaSyliusBundle, a New Bridge for Your Sylius Projects, [<u>https://jolicode.com/blog/jolimediasyliusbundle-a-new-bridge-for-your-sylius-projects</u>](https://jolicode.com/blog/jolimediasyliusbundle-a-new-bridge-for-your-sylius-projects)

45. aligundogdu/symfony-hexagonal-skill: Claude Code plugin ... - GitHub, [<u>https://github.com/aligundogdu/symfony-hexagonal-skill</u>](https://github.com/aligundogdu/symfony-hexagonal-skill)

46. GitHub - mtarld/apip-ddd: An example of hexagonal API Platform 4, [<u>https://github.com/mtarld/apip-ddd</u>](https://github.com/mtarld/apip-ddd)

47. Our Backward Compatibility Promise (Symfony Docs), [<u>https://symfony.com/doc/current/contributing/code/bc.html</u>](https://symfony.com/doc/current/contributing/code/bc.html)

48. Backward Compatibility Promise - Patchlevel, [<u>https://patchlevel.dev/backward-compatibility-promise</u>](https://patchlevel.dev/backward-compatibility-promise)

49. Hosting all your PHP packages together in a monorepo, [<u>https://blog.logrocket.com/hosting-all-your-php-packages-together-in-a-monorepo/</u>](https://blog.logrocket.com/hosting-all-your-php-packages-together-in-a-monorepo/)

50. GitHub - splitsh/lite: Split a repository to read-only standalone, [<u>https://github.com/splitsh/lite</u>](https://github.com/splitsh/lite)

51. speedBB/docs/design/2026-10-04-symfony-api-platform-migration, [<u>https://git.24unix.net/tracer/speedBB/src/commit/d0367c7c01a20ae90ce6710c979fe7c543f7ad35/docs/design/2026-10-04-symfony-api-platform-migration-design.md</u>](https://git.24unix.net/tracer/speedBB/src/commit/d0367c7c01a20ae90ce6710c979fe7c543f7ad35/docs/design/2026-10-04-symfony-api-platform-migration-design.md)

52. Symfony packages are not tagged anymore when nothing changes, [<u>https://symfony.com/blog/symfony-packages-are-not-tagged-anymore-when-nothing-changes-between-versions</u>](https://symfony.com/blog/symfony-packages-are-not-tagged-anymore-when-nothing-changes-between-versions)

53. Plugin development - Plugins - Documentation - Version 5.x - Filament, [<u>https://filamentphp.com/docs/5.x/plugins/panel-plugins</u>](https://filamentphp.com/docs/5.x/plugins/panel-plugins)

54. Filament 5: What's New and How I Use It, [<u>https://www.interokedigital.co.uk/blog/filament-5-production/</u>](https://www.interokedigital.co.uk/blog/filament-5-production/)

55. Registering Database Migrations in Laravel Packages, [<u>https://www.vincentschmalbach.com/registering-database-migrations-in-laravel-packages/</u>](https://www.vincentschmalbach.com/registering-database-migrations-in-laravel-packages/)

56. Illuminate\Database\MigrationServiceProvider - Laravel API, [<u>https://api.laravel.com/docs/master/Illuminate/Database/MigrationServiceProvider.html</u>](https://api.laravel.com/docs/master/Illuminate/Database/MigrationServiceProvider.html)

57. How Laravel package auto-discovery work \| by Abdullah zahid, [<u>https://medium.com/@joy2362/how-laravel-package-auto-discovery-work-a72838396abe</u>](https://medium.com/@joy2362/how-laravel-package-auto-discovery-work-a72838396abe)

58. Allow php packages to register services and dr commands - Drupal, [<u>https://www.drupal.org/project/drupal/issues/3626804</u>](https://www.drupal.org/project/drupal/issues/3626804)

59. Laravel Octane: State Leakage & Memory Management, [<u>https://msaied.com/articles/octane-worker-lifecycle-state-leakage-and-memory-management-in-production-2</u>](https://msaied.com/articles/octane-worker-lifecycle-state-leakage-and-memory-management-in-production-2)

60. Laravel Octane in 2026: Which Server & How to Avoid Leaks, [<u>https://redberry.international/what-is-octane-in-laravel-things-to-know/</u>](https://redberry.international/what-is-octane-in-laravel-things-to-know/)

61. SSE and PHP-FPM: why it breaks under load \| Odilon Hugonnot, [<u>https://www.web-developpeur.com/en/blog/sse-php-fpm-chatbox-workers</u>](https://www.web-developpeur.com/en/blog/sse-php-fpm-chatbox-workers)

62. Master Server-Sent Events (SSE) in Symfony 7.4 - DEV Community, [<u>https://dev.to/mattleads/master-server-sent-events-sse-in-symfony-74-15co</u>](https://dev.to/mattleads/master-server-sent-events-sse-in-symfony-74-15co)

63. PHP 8.6 erschienen am 19.11.2026 - Dennis Schwenker-Sanders, [<u>https://d-schwenker.de/blog/php-8-6-true-async-und-partial-function-application</u>](https://d-schwenker.de/blog/php-8-6-true-async-und-partial-function-application)

64. Using Laravel Octane \| laravel-multitenancy - Spatie, [<u>https://spatie.be/docs/laravel-multitenancy/v4/advanced-usage/using-laravel-octane</u>](https://spatie.be/docs/laravel-multitenancy/v4/advanced-usage/using-laravel-octane)

65. [<u>https://goldlapel.com/grounds/connection-pooling/php-fpm-postgres-connection-exhaustion</u>](https://goldlapel.com/grounds/connection-pooling/php-fpm-postgres-connection-exhaustion)

66. Postgres LISTEN/NOTIFY: How It Works, Limits and Examples (2026), [<u>https://encore.dev/articles/postgres-listen-notify</u>](https://encore.dev/articles/postgres-listen-notify)

67. Use Postgres LISTEN/NOTIFY + Server-Sent Events - Atomic Spin, [<u>https://spin.atomicobject.com/postgres-listen-notify-events/</u>](https://spin.atomicobject.com/postgres-listen-notify-events/)

68. The Deep End - The Build, [<u>https://thebuild.com/blog/the-deep-end/</u>](https://thebuild.com/blog/the-deep-end/)

69. PgBouncer Transaction Mode: What Leaks Between Clients \| Seedfast, [<u>https://seedfa.st/blog/pgbouncer-transaction-mode</u>](https://seedfa.st/blog/pgbouncer-transaction-mode)

70. Server-Sent Events (SSE) for real-time updates, [<u>https://docs.galaxyproject.org/en/latest/admin/sse_updates.html</u>](https://docs.galaxyproject.org/en/latest/admin/sse_updates.html)

71. Real-Time Notifications with Server-Sent Events and Postgres, [<u>https://www.ugolin-olle.com/writings/backend/server-sent-events-postgres?lang=en</u>](https://www.ugolin-olle.com/writings/backend/server-sent-events-postgres?lang=en)

72. 3liz/pg-event-server: Dispatch Postgres NOTIFY as SSE notifications, [<u>https://github.com/3liz/pg-event-server</u>](https://github.com/3liz/pg-event-server)

73. Upgrade Guide \| Laravel 13.x - The clean stack for Artisans and agents, [<u>https://laravel.com/framework/docs/upgrade</u>](https://laravel.com/framework/docs/upgrade)

74. Laravel 13: New Features, PHP Version & Upgrade Guide (2026), [<u>https://laracopilot.com/blog/laravel-13/</u>](https://laracopilot.com/blog/laravel-13/)

75. PostgreSQL FOR UPDATE, SKIP LOCKED, Advisory Locks in .NET, [<u>https://milanjovanovic.tech/blog/pessimistic-locking-ef-core-postgresql</u>](https://milanjovanovic.tech/blog/pessimistic-locking-ef-core-postgresql)

76. MCP goes stateless with headers. Do you need an MCP-native data, [<u>https://agentgateway.dev/blog/2026-07-21-stateless-mcp-still-needs-mcp-native-dataplane/</u>](https://agentgateway.dev/blog/2026-07-21-stateless-mcp-still-needs-mcp-native-dataplane/)

77. MCP 2026-07-28: Stateless, Production-Ready, and Not Replaced, [<u>https://techchase.de/en/blog/mcp-stateless-2026</u>](https://techchase.de/en/blog/mcp-stateless-2026)

78. PHP 8.4 and 8.5 Features You Should Actually Use, [<u>https://www.rohitsaini1328.com/blog/php-8-4-and-8-5-features-you-should-actually-use/</u>](https://www.rohitsaini1328.com/blog/php-8-4-and-8-5-features-you-should-actually-use/)

79. What's New in PHP 8.5 - DEV Community, [<u>https://dev.to/itsmestevieg/whats-new-in-php-85-2hff</u>](https://dev.to/itsmestevieg/whats-new-in-php-85-2hff)

80. A Guide to CVE-2018-1058: Protect Your Search Path, [<u>https://wiki.postgresql.org/wiki/A_Guide_to_CVE-2018-1058%3A_Protect_Your_Search_Path</u>](https://wiki.postgresql.org/wiki/A_Guide_to_CVE-2018-1058%3A_Protect_Your_Search_Path)

81. search_path Hijacking: the PostgreSQL Attack That Turns SELECT, [<u>https://ofriperetz.dev/articles/searchpath-hijacking-postgresql-attack</u>](https://ofriperetz.dev/articles/searchpath-hijacking-postgresql-attack)

82. Multi-tenancy in NestJS + Prisma 7 with Postgres Row Level, [<u>https://dev.to/anas_faleh/multi-tenancy-in-nestjs-prisma-7-with-postgres-row-level-security-done-right-36e0</u>](https://dev.to/anas_faleh/multi-tenancy-in-nestjs-prisma-7-with-postgres-row-level-security-done-right-36e0)

83. pgrls/pgrls: Static analyzer for Postgres Row-Level Security — 67 lint, [<u>https://github.com/pgrls/pgrls</u>](https://github.com/pgrls/pgrls)

84. PostgreSQL row-level security: the fundamentals, and how I use it as, [<u>https://mguarinos.com/posts/2026/11/13/postgres-row-level-security/</u>](https://mguarinos.com/posts/2026/11/13/postgres-row-level-security/)

85. How I Built a PostgreSQL SSO Proxy from Scratch - sathwick, [<u>https://sathwick.xyz/blog/postgres-sso</u>](https://sathwick.xyz/blog/postgres-sso)

86. HTTP Status Codes: The Full List, Explained - Quackyard, [<u>https://quackyard.com/tools/http-status-codes</u>](https://quackyard.com/tools/http-status-codes)

87. Объектное хранилище для 1С, SAP и СЭД: бэкапы и архивы, [<u>https://cloud.vk.ru/blog/obektnoe-khranilishche-dlya-1s-sap-i-sed/</u>](https://cloud.vk.ru/blog/obektnoe-khranilishche-dlya-1s-sap-i-sed/)

88. Материалы - НИЯУ МИФИ, [<u>https://lib-repository.mephi.ru/conferences_mephi/2024_finansovaya_bezopasnost_novie_gorizonti.pdf</u>](https://lib-repository.mephi.ru/conferences_mephi/2024_finansovaya_bezopasnost_novie_gorizonti.pdf)

89. Google Drive Permission Changes: A Guide - CloudM, [<u>https://www.cloudm.io/blog/google-drive-permission-changes</u>](https://www.cloudm.io/blog/google-drive-permission-changes)

90. Google Drive Folder Permissions & Subfolder Sharing - Fast.io, [<u>https://fast.io/resources/google-drive-folder-permissions/</u>](https://fast.io/resources/google-drive-folder-permissions/)

91. Google Zanzibar Explained: The Authorization Model Behind, [<u>https://guptadeepak.com/ciam-compass/guides/zanzibar-explained/</u>](https://guptadeepak.com/ciam-compass/guides/zanzibar-explained/)

92. NTFS Permissions Guide: 15 Best Practices - tenfold Security, [<u>https://www.tenfold-security.com/en/set-ntfs-permissions/</u>](https://www.tenfold-security.com/en/set-ntfs-permissions/)

93. NTFS Permissions and ACL Management: A Practical Guide for File, [<u>https://www.myworkdrive.com/blog/ntfs-permissions-acl-management</u>](https://www.myworkdrive.com/blog/ntfs-permissions-acl-management)

94. When it comes to share permissions, do you think utilizing "Deny, [<u>https://www.reddit.com/r/sysadmin/comments/r0nv73/when_it_comes_to_share_permissions_do_you_think/</u>](https://www.reddit.com/r/sysadmin/comments/r0nv73/when_it_comes_to_share_permissions_do_you_think/)

95. What Is Google Zanzibar? Definition & Examples, [<u>https://nhimg.org/glossary/google-zanzibar/</u>](https://nhimg.org/glossary/google-zanzibar/)

96. PHP 8.6: Neuerungen, Breaking Changes und Upgrade-Anleitung, [<u>https://ucar-solutions.de/allgemein/php-8-6-neuerungen-upgrade-anleitung</u>](https://ucar-solutions.de/allgemein/php-8-6-neuerungen-upgrade-anleitung)

97. WSTG - Latest - OWASP Web Security Testing Guide, [<u>https://wstg.owasp.org/latest/4-Web_Application_Security_Testing/07-Injection/21-CSV_Injection/</u>](https://wstg.owasp.org/latest/4-Web_Application_Security_Testing/07-Injection/21-CSV_Injection/)

98. Testing for CSV Injection, [<u>https://pentest.y-security.de/Web%20Security%20Testing%20Guide/2026/07-Input_Validation_Testing/21-Testing_for_CSV_Injection/</u>](https://pentest.y-security.de/Web%20Security%20Testing%20Guide/2026/07-Input_Validation_Testing/21-Testing_for_CSV_Injection/)

99. CSV Injection (Formula Injection) Guide - SecPortal, [<u>https://secportal.io/vulnerabilities/csv-injection</u>](https://secportal.io/vulnerabilities/csv-injection)

100. Deadlock Detection & Prevention - Gapcheck, [<u>http://gapcheck.dev/term/deadlock-detection-and-prevention</u>](http://gapcheck.dev/term/deadlock-detection-and-prevention)

101. Database Concurrency - SysDesPro, [<u>https://sysdespro.com/@team4dev/database-concurrency</u>](https://sysdespro.com/@team4dev/database-concurrency)

102. Как применять правило 5 и 7 процентов по НДС в 2026-2027 году, [<u>https://www.rnk.ru/article/215653-pravilo-5-i-7-protsentov-nds</u>](https://www.rnk.ru/article/215653-pravilo-5-i-7-protsentov-nds)

103. НДС на УСН в 2026: выбор ставки 5%, 7% или 22%, [<u>https://sapelkin.ru/blog/nds-na-usn-putevoditel-po-perekhodu-v-2026-godu/</u>](https://sapelkin.ru/blog/nds-na-usn-putevoditel-po-perekhodu-v-2026-godu/)

104. Ставки НДС в 2027 году: изменения для ООО и ИП - Главбух, [<u>https://www.glavbukh.ru/art/392097-stavki-nds-v-2027-godu-dlya-izmeneniya</u>](https://www.glavbukh.ru/art/392097-stavki-nds-v-2027-godu-dlya-izmeneniya)

105. Custom Rules \| PHPStan, [<u>https://phpstan.org/developing-extensions/rules</u>](https://phpstan.org/developing-extensions/rules)

106. phpstan-disallowed-calls/docs/custom-rules.md at main - GitHub, [<u>https://github.com/spaze/phpstan-disallowed-calls/blob/main/docs/custom-rules.md</u>](https://github.com/spaze/phpstan-disallowed-calls/blob/main/docs/custom-rules.md)

107. PHPStan First: The Gate Order I Use for AI-Written PHP Code, [<u>https://dev.to/iamirondev/phpstan-first-the-gate-order-i-use-for-ai-written-php-code-5055</u>](https://dev.to/iamirondev/phpstan-first-the-gate-order-i-use-for-ai-written-php-code-5055)

108. sfere-laravel-sdk/docs/ci-cd.md at main - GitHub, [<u>https://github.com/sfere-io/sfere-laravel-sdk/blob/main/docs/ci-cd.md</u>](https://github.com/sfere-io/sfere-laravel-sdk/blob/main/docs/ci-cd.md)

109. Disabling symlinks for local Composer package repositories - Drupal, [<u>https://www.drupal.org/docs/develop/using-composer/disabling-symlinks-for-local-composer-package-repositories</u>](https://www.drupal.org/docs/develop/using-composer/disabling-symlinks-for-local-composer-package-repositories)

110. [<u>https://getcomposer.org/doc/03-cli.md</u>](https://getcomposer.org/doc/03-cli.md)

111. [<u>https://getcomposer.org/doc/05-repositories.md</u>](https://getcomposer.org/doc/05-repositories.md)

112. Force PHP composer to create relative, not absolute, symlinks of, [<u>https://stackoverflow.com/questions/61889883/force-php-composer-to-create-relative-not-absolute-symlinks-of-local-repositor</u>](https://stackoverflow.com/questions/61889883/force-php-composer-to-create-relative-not-absolute-symlinks-of-local-repositor)

113. Satis vs Private Packagist, [<u>https://packagist.com/features/satis-vs-packagist</u>](https://packagist.com/features/satis-vs-packagist)

114. Packagist vs Private Composer Repository for PHP Package, [<u>https://underconstructionpage.com/composer-packagist-403-forbidden-packagist-vs-private-composer-repository-for-php-package-management/</u>](https://underconstructionpage.com/composer-packagist-403-forbidden-packagist-vs-private-composer-repository-for-php-package-management/)

115. Satis (Composer) - Static Composer Repository \| TN:DEV - TYPONiels, [<u>https://www.typoniels.dev/tech/technologien/satis/</u>](https://www.typoniels.dev/tech/technologien/satis/)

116. PHP Composer Private Packages via Satis and Repman \| 2026 Guide, [<u>https://kokil.com.np/blog/php-composer-private-packages-via-satis-and-repman</u>](https://kokil.com.np/blog/php-composer-private-packages-via-satis-and-repman)

117. Pricore vs Private Packagist — Comparison, [<u>https://pricore.dev/vs/private-packagist/</u>](https://pricore.dev/vs/private-packagist/)

118. Repository priorities - Composer, [<u>https://getcomposer.org/doc/articles/repository-priorities.md</u>](https://getcomposer.org/doc/articles/repository-priorities.md)

119. Deprecation policy - MCP PHP SDK, [<u>https://php.sdk.modelcontextprotocol.io/deprecation-policy/</u>](https://php.sdk.modelcontextprotocol.io/deprecation-policy/)
