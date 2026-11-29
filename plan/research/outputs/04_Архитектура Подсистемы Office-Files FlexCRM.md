# Архитектурная спецификация подсистемы apps/office-files поверх Vaulter для FlexCRM (Phase 05)

Подсистема цифрового документооборота и офисной коллаборации FlexCRM (apps/office-files, Tenant Plane, выделенная БД аккаунта acc\_\<hex\>, схема PostgreSQL 19 files, 74 активные таблицы v\_\* при vaulter.modules.webhooks = false + host-таблицы doc_legal_holds, doc_templates, doc_template_versions, doc_render_jobs, crm_entity_acl_entries и проекции субъектов ref\_\*) строится вокруг пяти фиксированных архитектурных решений, разблокирующих 03-ACCESS-TARIFFS-AND-ROLES.md, domains/03-digital-office-dms-vaulter-calendar-attendance.md и Phase 05. По ключевой развилке **Q3.1** принимается модель **Google Drive Limited Access (inherit_grants = false) поверх материализованной Closure Table (files.v_node_ancestors с флагом crosses_boundary)**, а upstream-PR PR-V1 с произвольным effect = 'deny' в v_node_grants **отклоняется**. Сохранение строго монотонного побитового OR в final AccessResolver исключает антиджойны на выборке 100k узлов, предотвращает утечки имен файлов в поиске (подтвержденный дефект экспериментальных denials в ownCloud oCIS<sup>1</sup>) и по аналитической модели снижает стоимость MoveNode(5,000) с ~40,000 non-HOT записей в индексах v_nodes (при ltree) до 1 обновления v_nodes и ~4.01 MiB WAL в v_node_ancestors<sup>2</sup>.

Для устранения ловушки NonEnumeratingPermissionDriver в vaulter-azguard вводится продуктово-нейтральный upstream SPI SubjectEnumerator и host-драйвер FlexCrmVaulterPermissionDriver implements PermissionDriver, EnumeratesRoleSubjects, жестко ограничивающий ролевые гранты текущей активной ролью (active_role_id) и использующий локальные проекционные Eloquent-модели (RegisteredSubjectType) при 0 прямых PHP-импортах из apps/crm-core. Мгновенная ревокация live-комнат Hocuspocus v4 (vaulter-collaboration) и Univer OSS 1.5.2 (vaulter-sheets) при switch-role, отзыве гранта, MoveNode и смене ответственного по сделке строится на 4-векторе версий (drive:\<id\>, node:\<id\>, subject:\<user_id\>, global) в v_collaboration_permission_versions, проверке в beforeHandleMessage, серверном fencing в onStoreDocument/CommitJournal (HTTP 409) и патче гонки pending-сокетов Hocuspocus v4 (Issue \#1168<sup>3</sup>).

Генерация печатных форм и PDF (DocumentTemplates) в рамках Zero-Royalty / Zero-AGPL реализуется как двухконтурный изолированный конвейер: **Typst (Apache-2.0)** для регламентных форм РФ (УПД, КС-2, КС-3, счета, сметы) и экспорта TipTap→PDF/A-2b плюс **декларативный Safe OOXML Merge (Node 26, без JS eval/vm) + изолированный LibreOffice headless (\>=26.2.7 / \>=26.8.2, --network none, BlockUntrustedRefererLinks=true, MacroSecurityLevel=4)**<sup>4</sup> для редактируемых юристами .docx-шаблонов договоров. Пробел 7 пустых таблиц v_sheets_projection\_\* закрывается Projection Builder с атомарным переключением v_sheets_projection_heads и 3-ступенчатым обходом Conditional Formatting Shift Gate, комплаенс 402-ФЗ ст. 29 обеспечивается NodeDeletionGuard SPI (HTTP 423, строгий глобальный порядок блокировок T → D → TreeLock → N(ASC) → F(ASC) → R(ASC) → H(ASC) без ON DELETE RESTRICT FK), а хранение, доставка и RAG опираются на Zero-AGPL S3 (SeaweedFS / Ceph RGW с обязательным startup-тестом If-None-Match: "\*")<sup>6</sup>, seekable 4 MiB XChaCha20-Poly1305<sup>2</sup> и Docling (MIT) + pgvector \>=0.8.2 с live-перепроверкой прав в DiscloseEvidenceTool<sup>9</sup>.

## 1. Конкурентный и SOTA-бенчмарк (7 систем и стандартов)

Инженерный разбор семи систем и стандартов фиксирует документированные регрессии, границы масштабирования и CVE 2025–2026 годов, определяющие проектные ограничения apps/office-files.

| **Система / Стандарт** | **Модель ACL / Хранения / Рендера** | **Подтвержденные сильные стороны** | **Критические инженерные дефекты и ограничения** | **Прямой вывод для FlexCRM (apps/office-files)** |
|----|----|----|----|----|
| Google Drive (Zanzibar ReBAC + Limited Access 2025–2026) | Кортежи отношений (Spanner), zookie<sup>11</sup>; с фев. 2025/2026 строгое Expansive Access + Limited Access Folders (inheritedPermissionsDisabled=true)<sup>13</sup> | USENIX ATC '19: триллионы ACL, миллионы req/s, p95 \<10 мс, \>99.999% доступности за 3 года<sup>11</sup>; отказ от выборочного Remove from item упростил иерархию<sup>14</sup> | Limited Access работает только на папках (для файлов нужны wrapper-папки); исключенные видят имена папок (view=metadata)<sup>13</sup>; в OSS ReBAC (OpenFGA ListObjects с таймаутом 3 с, SpiceDB LookupResources) исключения (but not / -) и пагинация деградируют и требуют dual-write синхронизации<sup>17</sup> | Принять inherit_grants = false без DENY, но полностью скрывать закрытые ветки (без view=metadata), сохраняя bypass для Drive override(); не выносить ACL во внешний ReBAC-стор |
| Nextcloud vs ownCloud Infinite Scale (oCIS) | Nextcloud: SQL oc_share + oc_filecache; oCIS: без БД (DecomposedFS, UUID + symlinks + Spaces, Go)<sup>21</sup> | oCIS: MoveNode меняет структуру дерева без копирования блобов<sup>22</sup> | Nextcloud: при ~600 шарах на 600k строк oc_filecache поиск деградирует до ~30 с (Issue \#35776<sup>21</sup>), групповые шары (Circles) утилизируют 100% CPU БД на SELECT DISTINCT (Issue \#170<sup>24</sup>); oCIS: экспериментальные denials не поддерживаются поисковым сервисом, раскрывая имена запрещенных файлов<sup>1</sup> | Отказаться от oc_share-подобных рекурсивных запросов и denials; использовать v_node_ancestors (crosses_boundary = FALSE) как единый индекс для листинга, поиска и RAG |
| Bitrix24 Диск | 3 измерения (Мой диск, Диски групп, Общий диск) + CRM-роли<sup>25</sup> | Разделение личного, проектного и общекорпоративного пространства<sup>26</sup> | По справке Bitrix24 (июль 2026), после смены руководителя или перевода сотрудника права на ранее созданные элементы CRM не пересчитываются до их ручного пересохранения<sup>28</sup>; практика внедрений фиксирует HR-дрейф поименных прав, копирование файлов в CRM вместо ссылок, конфликты локальной синхронизации и потерю файлов на «Моем диске» после 30-дневной корзины<sup>26</sup> | Выдавать права через org_department (ltree-предки в subjectsFor()) и active_role_id; привязывать сделки к crm_entity Drive со ссылками и event-синхронизацией ACL без пересохранения сущностей |
| Notion (Teamspaces + Page Overrides + MessageStore) | Наследование от Teamspace + переопределение на странице вплоть до No access (скрывает из поиска)<sup>29</sup>; long-lived WS к MessageStore<sup>31</sup> | Строгое скрытие No access-узлов из навигации и поиска; запрет гостей и экспорта на уровне Teamspace<sup>29</sup> | Общая уязвимость long-lived WS: авторизация только на handshake оставляет сокет открытым часами после отзыва роли или увольнения, если нет серверного push-отзыва и проверки поколения прав на каждом кадре<sup>32</sup> | Применить Notion-видимость No access для закрытых подпапок + активный server-side push revoke_subject и per-frame проверку вектора permission_version |
| Enterprise DMS (Alfresco / SharePoint Purview / Paperless-ngx) | Alfresco: S3 Object Lock WORM<sup>34</sup>; Purview: Retention Policy vs Label vs Record + Preservation Hold Library<sup>35</sup>; Paperless-ngx: PDF/A + переход на SHA-256 (#12432)<sup>37</sup> | S3 Object Lock COMPLIANCE запрещает раннее удаление даже root-аккаунту<sup>39</sup>; связка SHA-256 + PDF/A + audit trail обеспечивает проверяемый архив<sup>37</sup> | В Purview container-политика не следует за перемещенным файлом, а удаление последнего сайта из static scope откатывает политику удаления на все сайты<sup>36</sup>; один только SHA-256 в Paperless-ngx без WORM не защищает от подмены манифеста<sup>42</sup> | Привязывать Legal Hold в files.doc_legal_holds к UUID узла/ревизии/драйва (следует за MoveNode), enforce через NodeDeletionGuard + S3 Object Lock + замороженный JCS-снапшот рендера |
| Real-Time Collab (Hocuspocus v4 / Yjs + Univer OSS 1.5.2) | Hocuspocus v4: onAuthenticate, beforeHandleMessage, onStoreDocument (debounce до 60 с)<sup>43</sup>; Yjs uint32 clientID<sup>46</sup>; Univer Command/Mutation/RefRange<sup>47</sup> | CRDT без блокировок; разделение Yjs clientID по 2^31 исключает коллизии сервера и браузеров (при случайных uint32 вероятность коллизии 50% наступает уже при ~65k сессий<sup>46</sup>) | Hocuspocus Issue \#752 (нет встроенной ре-авторизации mid-session)<sup>49</sup>; **критический баг v4 Issue \#1168** — closeConnections() игнорирует pending-сокеты в onAuthenticate и loadingDocuments<sup>3</sup>; Univer Issues \#4623/#4785/#1659 — некорректный сдвиг диапазонов CF/валидации при вставке строк/колонок<sup>50</sup> | Ввести реестр pendingClients + проверку в afterLoadDocument, fenced onStoreDocument, коды закрытия 4001/4403/4409/4412 (RFC 6455 §7.4.2<sup>53</sup>) и pre-flight обход CF Shift Gate в @vaulter/sheets-runtime |
| Серверные шаблонизаторы и PDF-рендереры (Typst vs Gotenberg vs OOXML+LO vs WeasyPrint) | Typst (Rust, Apache-2.0); Gotenberg (Go+Chromium+LO); Node OOXML + LibreOffice headless; WeasyPrint (Python, BSD-3)<sup>54</sup> | В mail-merge бенчмарке speedata (Apple M4) Typst рендерит 1 стр. за 105.7 мс и **500 стр. за 157 мс** (0.3 мс/стр., в 55.4x быстрее WeasyPrint); поддерживает PDF/A-2b, table.header(repeat: true) и sandbox без сети<sup>55</sup> | WeasyPrint: 8.672 с на 500 стр.<sup>58</sup>, серия SSRF/LFI CVE (CVE-2025-68616, CVE-2026-49452, CVE-2026-55073)<sup>62</sup>; Gotenberg: тяжелый Chromium/LO стек (образ Chromium 300–500 МБ, ~150+ МБ RAM/инстанс<sup>65</sup>), серия 2026 SSRF/ExifTool CVE (CVE-2026-42595, CVE-2026-42591, CVE-2026-55229, CVE-2026-42590/42589/40281)<sup>4</sup>; docx-templates исполняет JS в Node vm (риск SSTI/RCE)<sup>69</sup>, у docxtemplater расширенные модули платные<sup>70</sup> | Дисквалифицировать WeasyPrint и Gotenberg; использовать Typst для регламентных РФ-форм и TipTap→PDF/A-2b + собственный декларативный OOXML Merge (0 eval/vm) + изолированный LibreOffice \>=26.2.7 (--network none) для .docx клиентов |

## 2. Иерархический ACL на PostgreSQL 19: Арбитраж Q3.1 и структура дерева

### 2.1 Арбитраж Q3.1: Explicit DENY (PR-V1) vs Google Drive Limited Access (inherit_grants = false)

В axiomasoft/vaulter класс Vaulter\Drive\Access\AccessResolver объявлен final, оперирует 12-битной маской прав (View != Download) и закрытым RoleRegistry (previewer, reader, commenter, writer, organizer, owner), накапливая права строго монотонным побитовым OR от целевого узла вверх до первого узла с inherit_grants = false, причем создатель узла не получает неявного owner.

**Архитектурное решение по Q3.1:** **Отклонить upstream-PR PR-V1 (v_node_grants.effect CHECK('allow'\|'deny'))**. Принять **модель Google Drive Limited Access (inherit_grants = false) + материализованную Closure Table (files.v_node_ancestors с флагом crosses_boundary) + структурные роли/группы в subjectsFor()**.

Введение effect = 'deny' ломает фундаментальную монотонность AccessResolver. При политике deny-always-wins запрос списка 100k узлов (ListAccessibleNodes) теряет возможность ограничиваться позитивным EXISTS-полусоединением по индексированным allow-грантам и вынужден выполнять негативный антиджойн (NOT EXISTS) по всем предкам каждого кандидата и всем субъектам актора (user, active_role, company, ltree-предки отделов). Политика closest-node-wins еще тяжелее: она требует вычисления минимальной глубины depth одновременно для allow и deny, порождает неоднозначность коллизий на одном уровне (например, allow отделу vs deny сотруднику vs allow активной роли) и полностью блокирует индексное отсечение. Отказ индустрии от хаотичных точечных запретов подтверждается практикой: в 2025–2026 гг. Google Drive упразднил выборочное снятие унаследованных прав на элементах в пользу строгих границ наследования inheritedPermissionsDisabled = true<sup>13</sup>, экспериментальные denials в ownCloud oCIS привели к утечке имен файлов через поиск<sup>1</sup>, а в SpiceDB/OpenFGA оператор исключения резко ухудшает обратный поиск LookupResources/ListObjects<sup>17</sup>.

В отличие от Google Drive, где исключенные сотрудники видят «серые» имена закрытых папок (view = metadata, capabilities.canListChildren = false<sup>13</sup>), FlexCRM применяет строгую семантику Notion No access: узлы за границей inherit_grants = false без прямого гранта полностью скрыты из листинга, поиска и RAG. Защитой от «бесхозных силосов» служит аудируемый override() в FlexCrmVaulterPermissionDriver (только для активной роли с правом office_files.compliance.break_glass).

### 2.2 Матрица компромиссов на 6 жестких сценариях

| **Сценарий** | **Вариант A: PR-V1 Explicit DENY** | **Вариант B (ВЫБРАН): Limited Access (inherit_grants = false) + v_node_ancestors** | **Победитель и инженерное обоснование** |
|----|----|----|----|
| 1\. Папка компании открыта всем, кроме стажеров | allow(org_company) + deny(acc_role:intern) на корне; негативный антиджойн на всех 100k файлах компании | Гранты на роли штатных сотрудников (без роли стажера) либо выделенный субъект группы доступа в AccessControl, автоматически исключаемый при active_role_id = intern | **Вариант B.** Ноль негативных проверок в hot-path поиска и RAG; смена active_role_id мгновенно меняет видимость |
| 2\. Папка отдела открыта отделу, но 1 конкретный сотрудник исключен | allow(org_department:D) + deny(org_user:U) на папке отдела | Конфиденциальная часть выносится в закрытую подпапку (inherit_grants = false) с явным белым списком; для исключения 1 человека из всей папки отдела создается управляемая подгруппа/роль или inherit_grants = false на папке отдела | **Вариант B.** Исключение 1 человека — редкий кейс, ради которого недопустимо ломать монотонность final AccessResolver и деградировать 99% запросов |
| 3\. Конфиденциальная подпапка «VIP-договоры» внутри папки продаж | deny(org_department:sales) + allow(acc_role:sales_director); при выдаче прав новому отделу на корень продаж возникает **утечка** (fail-open) | access()-\>restrictInheritance(\$vipFolder) (inherit_grants = false) + allow(acc_role:sales_director). Любой новый грант на родителя **физически не пересекает границу** (fail-closed) | **Вариант B.** DENY по природе fail-open к новым родительским грантам; разрыв наследования гарантирует изоляцию |
| 4\. MoveNode поддерева на 5,000 узлов | Пересчет дерева + аудит конфликтов унаследованных deny с новыми предками + массовая ревокация WS | 1 UPDATE в v_nodes + дельта closure (DELETE 20k + INSERT 25k строк, ~4.01 MiB WAL по расчетной модели<sup>2</sup>); crosses_boundary вычисляется формулой без рекурсии; WS-ревокация только по активным journal-комнатам поддерева | **Вариант B.** Вложенные закрытые подпапки сохраняют изоляцию автоматически, индексы v_nodes не фрагментируются |
| 5\. ListAccessibleNodes и поиск по 100k файлам с пагинацией | Невозможен чистый позитивный EXISTS: требуется двойная проверка allow + NOT EXISTS deny (или LATERAL сортировка depth) | Единый SQL с keyset-пагинацией по частичному B-tree индексу v_node_ancestors WHERE crosses_boundary = FALSE + v_node_grants; без N+1 вызовов AccessResolver | **Вариант B.** Предсказуемый Index Only Scan / Nested Loop Semi Join без рекурсивного CTE и антиджойна |
| 6\. Делегирование прав от crm_deal/cns_object в crm_entity/vertical_object Drive | DENY на элементах внутри папки сделки конфликтует с динамической передачей сделки другому менеджеру | Drive-уровень разрешается в FlexCrmVaulterPermissionDriver::resolveDrive() по локальной проекции files.crm_entity_acl_entries; все открытые узлы наследуют права сделки автоматически | **Вариант B.** Смена ответственного по сделке = обновление 1–2 строк проекции + инкремент drive:\<id\>, без переписывания грантов файлов |

### 2.3 Аналитическое сравнение структур дерева на PostgreSQL 19

Для оценки стоимости хранения и переноса использована расчетная модель корпоративного диска: N = 100,000 узлов, средняя глубина avg_depth = 6.5 (включая depth = 0, 7.5 строк closure на узел), перенос поддерева из 5,000 узлов с 4 старыми и 5 новыми предками, 8 индексов на v_nodes<sup>2</sup>. Это расчетные оценки дискового и WAL-профиля, подлежащие верификации через EXPLAIN (ANALYZE, BUFFERS) на нагрузочном стенде PostgreSQL 19.

| **Критерий** | **Closure Table (v_node_ancestors + crosses_boundary)** | **Materialized Path (ltree в v_nodes)** | **Adjacency List (Recursive CTE по parent_id)** | **Внешний ReBAC (SpiceDB / OpenFGA)** |
|----|----|----|----|----|
| Расчетный объем (100k узлов, avg depth 6.5) | 750,000 строк; heap ~68.7 MiB (96 B/строка) + 2 B-tree индекса ~131.3 MiB = **~200.0 MiB**<sup>2</sup> | Колонка ~21 MiB (33 B/уровень × 6.5) + GiST (siglen=64) ~14–15 MiB = ~36 MiB<sup>2</sup> | 0 доп. таблиц (только B-tree на parent_id) | Отдельный кластер/БД + дублирование всех связей<sup>20</sup> |
| Расчетная цена MoveNode(5,000) | **1 UPDATE в v_nodes** + DELETE 20,000 + INSERT 25,000 строк closure (~4.01 MiB WAL); v_nodes и ее pg_trgm/name-индексы не тронуты<sup>2</sup> | **UPDATE всех 5,000 строк v_nodes** → **~40,000 non-HOT записей** в 8 индексах v_nodes + раздувание lossy GiST (требует PG 19 REPACK (CONCURRENTLY) / REINDEX CONCURRENTLY)<sup>2</sup> | 1 UPDATE в v_nodes | 1–5k RPC-операций + проблема dual-write рассинхрона с PG TX<sup>20</sup> |
| Совместимость UUID и индексов | Нативный 16-байтный UUID (точный B-tree) | PG 16+ допускает дефисы в ltree (до 1000 символов/метка)<sup>71</sup>, но GiST-подпись lossy (Rows Removed by Index Recheck) и теряет селективность на длинных путях<sup>73</sup> | Нативный UUID | Строковые идентификаторы |
| Листинг и keyset-пагинация по 100k узлам | **O(log N + K) B-tree** по crosses_boundary = FALSE; кодирует разрывы наследования прямо в индексе | GiST @\>/\<@ не кодирует inherit_grants = false на промежуточных узлах — нужна дополнительная фильтрация | WITH RECURSIVE для каждого кандидата или полная развертка дерева — неприемлемо на 100k | OpenFGA ListObjects тихо обрезает выдачу по 3s deadline<sup>18</sup>; несовместим с SQL ORDER BY + LIMIT |
| Вердикт | **ВЫБРАНО для v_nodes** | Оставить **только** для org_departments (\<10k узлов, редкие реорганизации) | Хранить как первичный parent_id для перестройки closure | **Отклонено** (сетевые хопы, dual-write, деградация списков) |

**Математический инвариант crosses_boundary:** Для каждой пары (ancestor_id = a, descendant_id = d) в files.v_node_ancestors при depth = 0 (a = d) всегда выполняется crosses_boundary = FALSE, а при depth \> 0 (a != d) флаг crosses_boundary = TRUE тогда и только тогда, когда на полуоткрытом пути (a -\> ... -\> d\] (исключая a, включая d) существует хотя бы один узел x с x.inherit_grants = FALSE. Следствия без рекурсии:

1.  При MoveNode(X, P_new) для всех новых кросс-ребер (anc ∈ Anc(P_new), desc ∈ Sub(X)) выполняется тождество crosses_boundary(anc, desc) = crosses_boundary(anc, P_new) OR (NOT X.inherit_grants) OR crosses_boundary(X, desc). Внутренние ребра внутри Sub(X) не меняются; если P_new сам имеет inherit_grants = FALSE, то для anc = P_new (depth = 0) значение crosses_boundary(P_new, P_new) = FALSE, поэтому прямые subtree-гранты на P_new наследуются в X, а гранты предков выше P_new блокируются через crosses_boundary(anc, P_new) = TRUE.

2.  При переключении RestrictInheritance(X, FALSE) для всех (strict_anc(X), sub(X)) устанавливается crosses_boundary = TRUE; при обратном RestrictInheritance(X, TRUE) для всех (anc ∈ Anc(parent(X)), desc ∈ Sub(X)) устанавливается crosses_boundary = crosses_boundary(anc, parent(X)) OR crosses_boundary(X, desc).

### 2.4 Готовый PostgreSQL 19 SQL DDL (v_node_ancestors, RLS, ListAccessibleNodes, WAIT FOR LSN)

RLS-политики оборачивают чтение GUC в (SELECT nullif(current_setting('app.company_id', true), '')::uuid) (InitPlan), а каждый индекс начинается с tenant_id (company_id): по замерам PostgreSQL 18.7 на 1M строк это сводит накладные расходы RLS к статистическому шуму и сохраняет Index Only Scan<sup>79</sup>. Использование пары AS RESTRICTIVE + базовой AS PERMISSIVE гарантирует, что в PostgreSQL RLS никакая будущая аддитивная политика не обойдет изоляцию компании (одна только RESTRICTIVE-политика без хотя бы одной PERMISSIVE блокирует все строки<sup>81</sup>).

> SQL
>
> -- Схема: files (БД аккаунта acc\_\<hex\>, PostgreSQL 19)\
> -- В Laravel-миграции для CREATE INDEX CONCURRENTLY указать: public \$withinTransaction = false;\
> \
> -- 1. Запрет тривиального цикла 1-го порядка на v_nodes\
> ALTER TABLE files.v_nodes\
> ADD CONSTRAINT chk_v_nodes_no_self_parent\
> CHECK (parent_id IS NULL OR parent_id \<\> id);\
> \
> -- Покрывающие индексы на v_nodes и v_node_grants (лидирующий tenant_id обязателен для RLS!)\
> CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_v_nodes_tenant_drive_parent_active\
> ON files.v_nodes (tenant_id, drive_id, parent_id, kind, name, id)\
> WHERE trashed_at IS NULL;\
> \
> -- Частичный индекс для быстрого поиска корневых узлов драйва (parent_id IS NULL)\
> CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_v_nodes_tenant_drive_roots\
> ON files.v_nodes (tenant_id, drive_id, id)\
> INCLUDE (inherit_grants)\
> WHERE parent_id IS NULL AND trashed_at IS NULL;\
> \
> -- Для текстового поиска под RLS: ILIKE не является LEAKPROOF в PG,\
> -- поэтому RLS qual исполняется до ILIKE; композитный GIN (btree_gin) или BitmapAnd с tenant_id обязателен.\
> CREATE EXTENSION IF NOT EXISTS btree_gin;\
> CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_v_nodes_tenant_name_trgm\
> ON files.v_nodes USING gin (tenant_id, name gin_trgm_ops)\
> WHERE trashed_at IS NULL;\
> \
> CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_v_node_grants_tenant_subject_drive\
> ON files.v_node_grants (tenant_id, subject_type, subject_id, drive_id, node_id)\
> INCLUDE (scope, role, expires_at);\
> \
> -- 2. Материализованная Closure Table с флагом разрыва наследования\
> CREATE TABLE files.v_node_ancestors (\
> tenant_id UUID NOT NULL, -- == company_id в контуре RLS FlexCRM\
> drive_id UUID NOT NULL,\
> ancestor_id UUID NOT NULL,\
> descendant_id UUID NOT NULL,\
> depth SMALLINT NOT NULL,\
> crosses_boundary BOOLEAN NOT NULL DEFAULT FALSE,\
> \
> CONSTRAINT pk_v_node_ancestors\
> PRIMARY KEY (tenant_id, drive_id, ancestor_id, descendant_id),\
> CONSTRAINT chk_v_node_ancestors_depth\
> CHECK (depth \>= 0 AND (depth = 0) = (ancestor_id = descendant_id)),\
> CONSTRAINT chk_v_node_ancestors_self_open\
> CHECK (depth \> 0 OR crosses_boundary = FALSE),\
> CONSTRAINT fk_v_node_ancestors_ancestor\
> FOREIGN KEY (ancestor_id) REFERENCES files.v_nodes (id) ON DELETE CASCADE,\
> CONSTRAINT fk_v_node_ancestors_descendant\
> FOREIGN KEY (descendant_id) REFERENCES files.v_nodes (id) ON DELETE CASCADE\
> );\
> \
> -- Открытые потомки предка (для быстрой валидации и ресинка KnowKit)\
> CREATE INDEX idx_v_node_ancestors_open_anc\
> ON files.v_node_ancestors (tenant_id, drive_id, ancestor_id, descendant_id)\
> INCLUDE (depth)\
> WHERE crosses_boundary = FALSE;\
> \
> -- Открытые предки узла (горячий путь AccessResolver и ListAccessibleNodes)\
> CREATE INDEX idx_v_node_ancestors_open_desc\
> ON files.v_node_ancestors (tenant_id, drive_id, descendant_id, ancestor_id)\
> INCLUDE (depth)\
> WHERE crosses_boundary = FALSE;\
> \
> -- Полный обратный индекс (включая crosses_boundary=TRUE) для MoveNode и NodeDeletionGuard\
> CREATE INDEX idx_v_node_ancestors_desc_full\
> ON files.v_node_ancestors (tenant_id, drive_id, descendant_id, ancestor_id)\
> INCLUDE (depth, crosses_boundary);\
> \
> -- 3. ENABLE + FORCE RLS (защита от обхода владельцем таблицы)\
> ALTER TABLE files.v_node_ancestors ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE files.v_node_ancestors FORCE ROW LEVEL SECURITY;\
> \
> CREATE POLICY rls_v_node_ancestors_company_isolation\
> ON files.v_node_ancestors\
> AS RESTRICTIVE\
> FOR ALL\
> USING (tenant_id = (SELECT nullif(current_setting('app.company_id', true), '')::uuid))\
> WITH CHECK (tenant_id = (SELECT nullif(current_setting('app.company_id', true), '')::uuid));\
> \
> -- Обязательная базовая PERMISSIVE-политика в паре с RESTRICTIVE\
> CREATE POLICY rls_v_node_ancestors_permissive\
> ON files.v_node_ancestors\
> AS PERMISSIVE\
> FOR ALL\
> USING (true)\
> WITH CHECK (true);

**SQL-запрос ListAccessibleNodes (поддержка одно- и многокорневых дисков parent_id IS NULL, разделение override() и унаследованного Drive-доступа, экранированный ILIKE + keyset-пагинация):**

> SQL
>
> -- Параметры из FlexCrmVaulterPermissionDriver:\
> -- \$1: company_id (uuid)\
> -- \$2: drive_id (uuid)\
> -- \$3: drive_override_view (boolean) -- true, только если override() дает View (обходит inherit_grants=false)\
> -- \$4: drive_inherited_view (boolean) -- true, если resolveDrive() дает View (уважает inherit_grants=false)\
> -- \$5: subject_types text\[\] -- \['org_user','acc_role','org_company','org_department',...\]\
> -- \$6: subject_ids uuid\[\] -- строго active_role_id, неактивные роли исключены!\
> -- \$7: escaped_search_q text -- NULL или строка с экранированными '\\, '%', '\_'\
> -- \$8: cursor_kind text -- keyset cursor (NULL для 1-й страницы)\
> -- \$9: cursor_name text\
> -- \$10: cursor_id uuid\
> -- \$11: page_limit int -- clamp(1..100)\
> \
> WITH actor_subjects AS (\
> SELECT t AS subject_type, i AS subject_id\
> FROM unnest(\$5::text\[\], \$6::uuid\[\]) AS u(t, i)\
> ),\
> direct_matching_grants AS MATERIALIZED (\
> SELECT g.node_id, g.scope\
> FROM files.v_node_grants g\
> JOIN actor_subjects s\
> ON s.subject_type = g.subject_type\
> AND s.subject_id = g.subject_id\
> WHERE g.tenant_id = \$1\
> AND g.drive_id = \$2\
> AND (g.expires_at IS NULL OR g.expires_at \> now())\
> )\
> SELECT n.id, n.parent_id, n.kind, n.name, n.inherit_grants, n.access_version, n.updated_at\
> FROM files.v_nodes n\
> WHERE n.tenant_id = \$1\
> AND n.drive_id = \$2\
> AND n.trashed_at IS NULL\
> AND (\$7::text IS NULL OR n.name ILIKE '%' \|\| \$7 \|\| '%' ESCAPE '\\)\
> AND (\$8::text IS NULL OR (n.kind, n.name, n.id) \> (\$8, \$9, \$10))\
> AND (\
> -- Ветка 1: Break-glass / Drive override (видит весь драйв независимо от inherit_grants)\
> \$3::boolean = TRUE\
> OR\
> -- Ветка 2: Унаследованный Drive-доступ (от открытого корня с parent_id IS NULL без разрыва)\
> (\
> \$4::boolean = TRUE\
> AND n.inherit_grants = TRUE\
> AND EXISTS (\
> SELECT 1\
> FROM files.v_node_ancestors a\
> JOIN files.v_nodes root_n\
> ON root_n.tenant_id = a.tenant_id\
> AND root_n.drive_id = a.drive_id\
> AND root_n.id = a.ancestor_id\
> WHERE a.tenant_id = \$1\
> AND a.drive_id = \$2\
> AND a.descendant_id = n.id\
> AND a.crosses_boundary = FALSE\
> AND root_n.parent_id IS NULL\
> AND root_n.inherit_grants = TRUE\
> )\
> )\
> OR\
> -- Ветка 3: Прямой Item-грант (depth=0) или открытый Subtree-грант предка\
> EXISTS (\
> SELECT 1\
> FROM files.v_node_ancestors a\
> JOIN direct_matching_grants g ON g.node_id = a.ancestor_id\
> WHERE a.tenant_id = \$1\
> AND a.drive_id = \$2\
> AND a.descendant_id = n.id\
> AND a.crosses_boundary = FALSE\
> AND (g.scope = 'subtree' OR a.depth = 0)\
> )\
> )\
> ORDER BY n.kind ASC, n.name ASC, n.id ASC\
> LIMIT \$11;

**Согласованность read-реплик после мутаций ACL (PostgreSQL 19 WAIT FOR LSN):** После COMMIT любого MoveNode, Grant/Revoke, RestrictInheritance или switch-role primary выполняет SELECT pg_current_wal_insert_lsn()<sup>83</sup> и сохраняет LSN в Redis-ключе flexcrm:acl_lsn:\<company_id\>:\<user_id\> (TTL 15 с). Перед выполнением ListAccessibleNodes на read-реплике клиент валидирует строку по строгому шаблону /^\[0-9A-Fa-f\]{1,8}\\\[0-9A-Fa-f\]{1,8}\$/ (PostgreSQL 19 запрещает bound-параметры \$1 в WAIT FOR LSN<sup>83</sup>) и запускает top-level команду строго до начала транзакции и взятия снимка (нельзя выполнять в функции, DO-блоке или после первого SELECT<sup>83</sup>): WAIT FOR LSN '0/0306EE20' WITH (MODE 'standby_replay', TIMEOUT '200ms', NO_THROW); При возврате timeout или not in recovery запрос без ошибки перенаправляется на primary<sup>84</sup>.

### 2.5 Deadlock-free алгоритмы MoveNode и RestrictInheritance

Все мутации дерева, удаления и Legal Hold соблюдают строгий глобальный линейный порядок блокировок:T (company) → D (v_drives, id ASC) → TreeLock(drive_id) → N (v_nodes, id ASC) → F (v_files, id ASC) → R (v_file_revisions, id ASC) → H (doc_legal_holds, id ASC). Перенос MoveNode строго внутри одного drive_id (междисковый перенос узлов с активным Legal Hold запрещен с кодом 423 Locked).

> SQL
>
> -- ==================== MoveNode(node_id, new_parent_id) ====================\
> -- Внутри BEGIN; SET LOCAL app.company_id = :tenant_id;\
> \
> -- Tier D: защита от конкурентного DeleteDrive\
> SELECT id FROM files.v_drives\
> WHERE tenant_id = :tenant_id AND id = :drive_id\
> FOR KEY SHARE;\
> \
> -- Tier TreeLock: эксклюзивный транзакционный lock топологии драйва\
> -- (pg_advisory_xact_lock полностью совместим с PgBouncer transaction pooling;\
> -- TrashNode/PurgeNode/PlaceLegalHold берут pg_advisory_xact_lock_shared на том же ключе)\
> SELECT pg_advisory_xact_lock(\
> hashtextextended('vaulter:tree:' \|\| :tenant_id::text \|\| ':' \|\| :drive_id::text, 0)\
> );\
> \
> -- Tier N(ASC): блокируем перемещаемый узел, старого и нового родителя в строгом порядке id ASC\
> WITH old_p AS (\
> SELECT parent_id FROM files.v_nodes\
> WHERE tenant_id = :tenant_id AND drive_id = :drive_id AND id = :node_id\
> )\
> SELECT n.id, n.parent_id, n.kind, n.inherit_grants, n.trashed_at\
> FROM files.v_nodes n\
> WHERE n.tenant_id = :tenant_id\
> AND n.drive_id = :drive_id\
> AND (\
> n.id = :node_id\
> OR (:new_parent_id IS NOT NULL AND n.id = :new_parent_id)\
> OR n.id = (SELECT parent_id FROM old_p)\
> )\
> ORDER BY n.id ASC\
> FOR UPDATE;\
> \
> -- Валидация (fail-closed):\
> -- 1) node_id и new_parent_id (если не NULL) существуют в drive_id, trashed_at IS NULL, new_parent.kind = 'folder'.\
> -- 2) Защита от циклов (только если new_parent_id IS NOT NULL):\
> SELECT 1 FROM files.v_node_ancestors\
> WHERE tenant_id = :tenant_id AND drive_id = :drive_id\
> AND ancestor_id = :node_id AND descendant_id = :new_parent_id;\
> -- Найдена строка -\> ROLLBACK (422 CYCLE_DETECTED).\
> \
> -- Обновляем ровно 1 строку v_nodes\
> UPDATE files.v_nodes\
> SET parent_id = :new_parent_id,\
> access_version = access_version + 1,\
> updated_at = now()\
> WHERE tenant_id = :tenant_id AND drive_id = :drive_id AND id = :node_id;\
> \
> -- Удаляем старые кросс-ребра (строгие предки node_id -\> все узлы Sub(node_id))\
> DELETE FROM files.v_node_ancestors a\
> USING files.v_node_ancestors old_anc,\
> files.v_node_ancestors sub\
> WHERE a.tenant_id = :tenant_id\
> AND a.drive_id = :drive_id\
> AND old_anc.tenant_id = :tenant_id\
> AND old_anc.drive_id = :drive_id\
> AND old_anc.descendant_id = :node_id\
> AND old_anc.depth \> 0\
> AND sub.tenant_id = :tenant_id\
> AND sub.drive_id = :drive_id\
> AND sub.ancestor_id = :node_id\
> AND a.ancestor_id = old_anc.ancestor_id\
> AND a.descendant_id = sub.descendant_id;\
> \
> -- Вставляем новые кросс-ребра (только если :new_parent_id IS NOT NULL)\
> INSERT INTO files.v_node_ancestors (\
> tenant_id, drive_id, ancestor_id, descendant_id, depth, crosses_boundary\
> )\
> SELECT\
> :tenant_id,\
> :drive_id,\
> new_anc.ancestor_id,\
> sub.descendant_id,\
> (new_anc.depth + sub.depth + 1)::smallint,\
> (new_anc.crosses_boundary OR (NOT moved.inherit_grants) OR sub.crosses_boundary)\
> FROM files.v_node_ancestors new_anc\
> CROSS JOIN files.v_node_ancestors sub\
> JOIN files.v_nodes moved\
> ON moved.tenant_id = :tenant_id AND moved.id = :node_id\
> WHERE :new_parent_id IS NOT NULL\
> AND new_anc.tenant_id = :tenant_id\
> AND new_anc.drive_id = :drive_id\
> AND new_anc.descendant_id = :new_parent_id\
> AND sub.tenant_id = :tenant_id\
> AND sub.drive_id = :drive_id\
> AND sub.ancestor_id = :node_id;\
> \
> -- Выборка активных live-документов поддерева для WS-ревокации (раздел 4) + запись v_outbox -\> COMMIT;\
> \
> -- ==================== RestrictInheritance(node_id, new_inherit_grants) ====================\
> -- Выполняется под тем же D(FOR KEY SHARE) -\> TreeLock(EXCLUSIVE) -\> N(node_id FOR UPDATE).\
> -- При переходе TRUE -\> FALSE:\
> UPDATE files.v_node_ancestors a\
> SET crosses_boundary = TRUE\
> FROM files.v_node_ancestors anc,\
> files.v_node_ancestors sub\
> WHERE a.tenant_id = :tenant_id AND a.drive_id = :drive_id\
> AND anc.tenant_id = :tenant_id AND anc.drive_id = :drive_id\
> AND anc.descendant_id = :node_id AND anc.depth \> 0\
> AND sub.tenant_id = :tenant_id AND sub.drive_id = :drive_id\
> AND sub.ancestor_id = :node_id\
> AND a.ancestor_id = anc.ancestor_id\
> AND a.descendant_id = sub.descendant_id\
> AND a.crosses_boundary = FALSE;\
> \
> -- При переходе FALSE -\> TRUE (только если у node_id есть parent_id = :parent_id):\
> UPDATE files.v_node_ancestors a\
> SET crosses_boundary = (anc_to_p.crosses_boundary OR sub.crosses_boundary)\
> FROM files.v_node_ancestors anc_to_p,\
> files.v_node_ancestors sub\
> WHERE a.tenant_id = :tenant_id AND a.drive_id = :drive_id\
> AND anc_to_p.tenant_id = :tenant_id AND anc_to_p.drive_id = :drive_id\
> AND anc_to_p.descendant_id = :parent_id\
> AND sub.tenant_id = :tenant_id AND sub.drive_id = :drive_id\
> AND sub.ancestor_id = :node_id\
> AND a.ancestor_id = anc_to_p.ancestor_id\
> AND a.descendant_id = sub.descendant_id;

## 3. Спецификация FlexCrmVaulterPermissionDriver и Upstream-PR SubjectEnumerator

### 3.1 Продуктово-нейтральный Upstream-PR в axiomasoft/vaulter-azguard

В текущей реализации AzGuardPermissionDriver помечен интерфейсом NonEnumeratingPermissionDriver и возвращает только \[Subject::ofModel(\$actor)\], из-за чего любая выдача прав отделу, компании или роли бросает UnenumerableGrantSubjectException. Для сохранения обратной совместимости и нейтральности в vaulter-azguard добавляется SPI-контракт SubjectEnumerator и делегирующий драйвер EnumeratingAzGuardPermissionDriver extends AzGuardPermissionDriver implements EnumeratesRoleSubjects (без маркера NonEnumeratingPermissionDriver), активируемый через конфиг vaulter-azguard.subject_enumerator (не затрагивая закрытые 11 ключей vaulter.php с rejectUnknownKeys()).

> PHP
>
> \<?php\
> \
> declare(strict_types=1);\
> \
> namespace Vaulter\AzGuard\Contracts;\
> \
> use Illuminate\Contracts\Auth\Authenticatable;\
> use Vaulter\Drive\Access\AccessScope;\
> use Vaulter\Drive\Access\Subject;\
> \
> interface SubjectEnumerator\
> {\
> /\*\*\
> \* Возвращает дедуплицированный список Subject, принадлежащих актору\
> \* в текущем контексте запроса. Каждый subjectType обязан быть зарегистрирован\
> \* в Laravel morphMap как реальная Eloquent-модель (RegisteredSubjectType).\
> \*\
> \* @return list\<Subject\>\
> \*/\
> public function enumerateFor(Authenticatable \$actor, AccessScope \$scope): array;\
> }

### 3.2 Host-драйвер FlexCrmVaulterPermissionDriver и проекции субъектов

Из-за запрета на прямые PHP-импорты из apps/crm-core (OrgStructure, AccessControl, Crm, Verticals) и требования Vaulter регистрировать каждый RegisteredSubjectType как реальную Eloquent-модель в Relation::enforceMorphMap(), внутри apps/office-files создаются read-only проекционные таблицы и Eloquent-модели субъектов в схеме files (с ENABLE + FORCE RLS по company_id), обновляемые из Outbox crm-core и через WireClient (jcs-sha256-v1:) строго до входа в DB::transaction(). Все специфичные настройки host-слоя выносятся в config/office-files.php, сохраняя неизменным строгий валидатор rejectUnknownKeys() в vaulter.php.

| **Morph alias (subject_type)** | **Проекционная Eloquent-модель (apps/office-files)** | **Источник истины** | **Правило включения в subjectsFor(\$actor)** |
|----|----|----|----|
| org_user | OrgUserSubjectRef (files.ref_org_users) | OrgStructure + flexcrm:org_scope | Всегда 1 субъект: текущий user_id |
| acc_role | AccRoleSubjectRef (files.ref_acc_roles) | AccessControl + flexcrm:org_scope | **Строго 1 субъект: active_role_id.** Неактивные роли пользователя исключены полностью |
| org_company | OrgCompanySubjectRef (files.ref_org_companies) | OrgStructure + flexcrm:org_scope | Всегда 1 субъект: текущий company_id |
| org_department | OrgDepartmentSubjectRef (files.ref_org_departments, колонка path ltree) | OrgStructure + Outbox | Все активные отделы сотрудника **плюс все их ltree-предки** (грант на родительский департамент sales автоматически открыт подотделу sales.b2b, но грант на sales.b2b не утекает вверх в sales; при флаге руководителя dept_head_scope в org_scope добавляются управляемые подотделы) |

> PHP
>
> \<?php\
> \
> declare(strict_types=1);\
> \
> namespace FlexCrm\OfficeFiles\DocumentVault\Access;\
> \
> use Illuminate\Contracts\Auth\Authenticatable;\
> use Vaulter\Drive\Access\AccessScope;\
> use Vaulter\Drive\Access\DriveDecision;\
> use Vaulter\Drive\Access\EnumeratesRoleSubjects;\
> use Vaulter\Drive\Access\PermissionDriver;\
> use Vaulter\Drive\Access\Subject;\
> \
> final class FlexCrmVaulterPermissionDriver implements PermissionDriver, EnumeratesRoleSubjects\
> {\
> public function \_\_construct(\
> private readonly OrgScopeContextResolver \$orgScope,\
> private readonly DepartmentAncestryCache \$deptCache,\
> private readonly CrmEntityDriveAclResolver \$crmAclResolver,\
> ) {}\
> \
> /\*\* @return list\<Subject\> \*/\
> public function subjectsFor(Authenticatable \$actor, AccessScope \$scope): array\
> {\
> \$ctx = \$this-\>orgScope-\>requireFor(\$actor, \$scope-\>tenantId);\
> \
> // Fail-closed: без валидного active_role_id или при несовпадении company_id — 0 субъектов\
> if (\$ctx-\>companyId !== \$scope-\>tenantId \|\| \$ctx-\>activeRoleId === null) {\
> return \[\];\
> }\
> \
> \$subjects = \[\
> Subject::of('org_user', \$ctx-\>userId),\
> Subject::of('acc_role', \$ctx-\>activeRoleId), // Исключительно активная роль\
> Subject::of('org_company', \$ctx-\>companyId),\
> \];\
> \
> foreach (\$this-\>deptCache-\>ancestorDepartmentIds(\$ctx-\>companyId, \$ctx-\>userId, \$ctx-\>orgEpoch) as \$deptId) {\
> \$subjects\[\] = Subject::of('org_department', \$deptId);\
> }\
> \
> return \$subjects;\
> }\
> \
> public function resolveDrive(Authenticatable \$actor, AccessScope \$scope): DriveDecision\
> {\
> \$ctx = \$this-\>orgScope-\>requireFor(\$actor, \$scope-\>tenantId);\
> \
> if (\$ctx-\>companyId !== \$scope-\>tenantId \|\| \$ctx-\>activeRoleId === null) {\
> return DriveDecision::denyAll();\
> }\
> \
> return match (\$scope-\>driveProfile) {\
> 'personal' =\> \$scope-\>driveOwnerType === 'org_user' && \$scope-\>driveOwnerId === \$ctx-\>userId\
> ? DriveDecision::role('owner')\
> : DriveDecision::none(),\
> \
> 'company' =\> \$ctx-\>hasPermission('office_files.company_drive.manage')\
> ? DriveDecision::role('organizer')\
> : (\$ctx-\>hasPermission('office_files.company_drive.read')\
> ? DriveDecision::none()\
> : DriveDecision::denyAll()),\
> \
> 'crm_entity', 'vertical_object' =\> \$this-\>crmAclResolver-\>resolve(\
> companyId: \$ctx-\>companyId,\
> driveId: \$scope-\>driveId,\
> entityType: \$scope-\>driveOwnerType,\
> entityId: \$scope-\>driveOwnerId,\
> ctx: \$ctx,\
> subjects: \$this-\>subjectsFor(\$actor, \$scope),\
> ),\
> \
> default =\> DriveDecision::none(),\
> };\
> }\
> \
> public function override(Authenticatable \$actor, AccessScope \$scope): ?DriveDecision\
> {\
> \$ctx = \$this-\>orgScope-\>requireFor(\$actor, \$scope-\>tenantId);\
> \
> // Только активная роль с break-glass комплаенс-правом; обычный админ после switch-role получает null\
> if (\$ctx-\>hasPermission('office_files.compliance.break_glass')) {\
> return DriveDecision::role('reader');\
> }\
> \
> return null;\
> }\
> }

### 3.3 Cross-Cell авторизация crm_entity и vertical_object Drives (0 сетевого I/O в транзакции)

Профили crm_entity (crm_deal) и vertical_object (cns_object) разрешаются через локальную таблицу-проекцию files.crm_entity_acl_entries (с ENABLE + FORCE RLS по company_id), что полностью изолирует транзакции apps/office-files от сетевых вызовов apps/crm-core:

> SQL
>
> CREATE TABLE files.crm_entity_acl_entries (\
> company_id UUID NOT NULL,\
> drive_id UUID NOT NULL,\
> entity_type TEXT NOT NULL CHECK (entity_type IN ('crm_deal', 'cns_object')),\
> entity_id UUID NOT NULL,\
> acl_epoch BIGINT NOT NULL,\
> subject_type TEXT NOT NULL CHECK (subject_type IN ('org_user', 'acc_role', 'org_company', 'org_department')),\
> subject_id UUID NOT NULL,\
> vaulter_role TEXT NOT NULL CHECK (vaulter_role IN ('previewer', 'reader', 'commenter', 'writer', 'organizer', 'owner')),\
> updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),\
> \
> CONSTRAINT pk_crm_entity_acl_entries\
> PRIMARY KEY (company_id, drive_id, subject_type, subject_id)\
> );\
> \
> CREATE INDEX idx_crm_entity_acl_entity\
> ON files.crm_entity_acl_entries (company_id, entity_type, entity_id);\
> \
> ALTER TABLE files.crm_entity_acl_entries ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE files.crm_entity_acl_entries FORCE ROW LEVEL SECURITY;\
> \
> CREATE POLICY rls_crm_entity_acl_company ON files.crm_entity_acl_entries AS RESTRICTIVE FOR ALL\
> USING (company_id = (SELECT nullif(current_setting('app.company_id', true), '')::uuid))\
> WITH CHECK (company_id = (SELECT nullif(current_setting('app.company_id', true), '')::uuid));\
> \
> CREATE POLICY rls_crm_entity_acl_allow ON files.crm_entity_acl_entries AS PERMISSIVE FOR ALL\
> USING (true) WITH CHECK (true);

Синхронизация и защита от рассинхрона работают в три шага:

1.  Outbox-события crm.deal.acl_changed, crm.deal.owner_changed, vertical.object.acl_changed из apps/crm-core атомарно переписывают строки files.crm_entity_acl_entries для данного drive_id, инкрементируют v_collaboration_permission_versions для ключей drive:\<drive_id\> и subject:\<removed_user_id\>, а после COMMIT публикуют revoke_subject в Redis vaulter:collab:control.

2.  Если входящий HTTP/MCP-запрос несет в ExtensionRef flexcrm:org_scope более свежий entityAclEpoch или запись для drive_id еще не materialized, middleware CrmEntityAclPrefetcher **строго до старта DB::transaction()** запрашивает актуальный ACL-снимок по WireClient (JCS jcs-sha256-v1:, таймаут 250 мс, fail-closed при ошибке) и фиксирует его в отдельной короткой транзакции.

3.  Внутри FlexCrmVaulterPermissionDriver::resolveDrive() выполняется локальный SELECT vaulter_role по PK (company_id, drive_id, subject_type, subject_id) с выбором максимальной роли по битовой маске (с кэшированием в Redis по ключу acl_epoch).

## 4. Протокол мгновенной WS-ревокации (Hocuspocus Yjs + Univer Sheets) и граница vaulter-ai

### 4.1 Устранение 3 окон гонки и 4-вектор v_collaboration_permission_versions

Долгоживущие WebSocket-соединения авторизуются на handshake и не перепроверяются автоматически<sup>32</sup>. При отзыве прав (отзыв гранта на родительской папке, MoveNode в закрытую папку, switch-role «Админ → Бухгалтер», деактивация пользователя в Control Plane) возникают три критических окна гонки:

1.  **Буферизованный onStoreDocument / CommitJournal:** Hocuspocus по умолчанию откладывает запись Y.Doc (debounce до 60 с<sup>45</sup>), из-за чего правка, отправленная за миллисекунды до switch-role, может долететь до персистенции уже после закрытия сокета.

2.  **Баг pending-сокетов Hocuspocus v4 (Issue \#1168):** Hocuspocus.closeConnections(documentName?) перебирает только this.documents и пропускает сокеты, находящиеся в onAuthenticate или в очереди loadingDocuments, позволяя отозванному клиенту подключиться после завершения onLoadDocument<sup>3</sup>.

3.  **Повторный вход по неистекшему JWT:** HS256 JWT действует до 300s, и клиент после разрыва может переподключиться со старым валидным по exp токеном<sup>33</sup>.

В контуре strict_profile = true (0 байт данных документа в Redis, L7 sticky routing hash(document_id), PG writer lease 15s, разделение Yjs clientID по 2^31 — \[1..2^31-1\] сервер/ИИ и \[2^31..2^32-1\] браузеры<sup>46</sup>, createPresenceGuard, drain.cache_store = 'redis', разделение публичного WSS vaulter-sheets.realtime.url и внутреннего :3101) PermissionVersions::current() расширяется с пары \['drive:\<id\>', 'global'\] до **4-компонентного вектора pv = (drive_v, node_v, subject_v, global_v)**:

| **Ключ scope_key в v_collaboration_permission_versions** | **Триггер инкремента (version = version + 1)** | **Область ревокации** |
|----|----|----|
| drive:\<drive_uuid\> | Смена прав на Drive, обновление crm_entity_acl_entries, массовый MoveNode (\>50 активных комнат в поддереве) | Все комнаты и буферы записи данного диска |
| node:\<document_uuid\> | Изменение/отзыв гранта на узел или его предка, RestrictInheritance, точечный MoveNode (\<=50 активных комнат), постановка Legal Hold | Точечная ревокация конкретных комнат |
| subject:\<user_uuid\> | **switch-role**, смена отдела, отзыв роли, деактивация пользователя в Control Plane | Все открытые комнаты Hocuspocus и Univer данного сотрудника |
| global | Даунгрейд тарифа (vaulter.collab = false / vaulter.sheets = false), аварийный kill-switch компании | Все комнаты компании |

Механика сквозного закрытия всех 3 гонок:

1.  **Выдача JWT (VAULTER_COLLAB_JWT_SECRET, строго отдельный от VAULTER_COLLAB_WEBHOOK_SECRET, exp \<= now + 300s):** Перед выпуском токена проверяется TariffRestriction(vaulter.collab \| vaulter.sheets, exemptsSuperAdmin: false) и актуальный ACL; в claims записываются sub, company_id, active_role_id, drive_id, doc_id, pv: {d, n, s, g}, jti.

2.  **Хранение watermark и публикация (ControlPublisher):** После COMMIT инкремента в PG Laravel обновляет Redis-хэш vaulter:collab:pv:\<company_id\> с TTL 360s (перекрывает максимальный exp = 300s + clock skew<sup>33</sup>) и публикует JSON-событие в Control-Only Pub/Sub vaulter:collab:control.

3.  **Патч Issue \#1168 и per-frame guard в @vaulter/collaboration-hub и @vaulter/sheets-realtime:** В handleConnection ведется карта pendingClients: Map\<socketId, {ws, userId, docId, driveId, pv}\> до завершения onAuthenticate/onLoadDocument. При получении revoke_subject / revoke_node демон обновляет локальный watermark, немедленно закрывает сокеты кодом 4403 одновременно в hocuspocus.documents и pendingClients, а хук afterLoadDocument повторно сверяет connection.pv с watermark до отправки SyncStep1. В beforeHandleMessage на каждый входящий кадр выполняется O(1) проверка localWatermark \> conn.pv (кадр отбрасывается до применения в Y.Doc, сокет рвется с 4403). При рестарте демон гидратирует vaulter:collab:pv:\<company_id\> из Redis/PG до открытия приема трафика (fail-closed<sup>33</sup>).

4.  **Серверный fencing onStoreDocument / CommitJournal / RunWorkbookCommand:** Батч изменений несет список {actor_id, active_role_id, pv} всех авторов, чьи правки вошли в буфер. Внутри PG-транзакции HubCommandController (проверив HMAC VAULTER_COLLAB_WEBHOOK_SECRET) читает v_collaboration_permission_versions под FOR KEY SHARE. Если для любого автора db_version \> batch.pv, изменился active_role_id или утрачено право Edit — Laravel отвечает **HTTP 409 Conflict (STALE_PERMISSION_VERSION)**, не записывая v_collaboration_updates/v_collaboration_heads. Hub уничтожает грязный in-memory Y.Doc, перечитывает чистый head из PG и отправляет оставшимся валидным участникам закрытие 4409 для чистого resync.

> Фрагмент кода
>
> sequenceDiagram\
> autonumber\
> participant Browser as Browser TipTap or Univer\
> participant Core as apps/crm-core Auth and Roles\
> participant Files as apps/office-files Laravel PG 19\
> participant Redis as Redis 7 vaulter:collab:control\
> participant Hub as Node 26 Hub Hocuspocus v4 or Univer\
> \
> Note over Browser,Hub: Active session user U with active_role=Admin and JWT pv d4 n2 s7 g1\
> Browser-\>\>Core: POST /auth/switch-role Admin to Accountant\
> Core-\>\>Files: Outbox or WireClient event role.switched user U Accountant\
> Files-\>\>Files: TX UPDATE v_collaboration_permission_versions SET version=8 WHERE scope_key=subject:U\
> Files-\>\>Redis: HSET vaulter:collab:pv:comp subject:U 8 TTL 360s\
> Files-\>\>Redis: PUBLISH vaulter:collab:control revoke_subject user U min_s 8\
> \
> par Race buffered edit before WS close\
> Browser-\>\>Hub: WS Frame Yjs Update buffered edit\
> Hub-\>\>Hub: onChange schedules debounced onStoreDocument with pv s7\
> and Control channel revocation delivery\
> Redis--\>\>Hub: Event revoke_subject user U min_s 8\
> Hub-\>\>Hub: Update watermark subject:U=8 and close active plus pendingClients\
> Hub--\>\>Browser: WS Close Frame code 4403 permission_revoked\
> end\
> \
> Hub-\>\>Files: POST /internal/collab/store onStoreDocument batch actor U pv s7\
> Files-\>\>Files: TX Verify 4-tuple pv in v_collaboration_permission_versions db s8 gt batch s7\
> Files--\>\>Hub: HTTP 409 STALE_PERMISSION_VERSION Fail-Closed Reject\
> Hub-\>\>Hub: Discard tainted in-memory Y.Doc and reload clean head from PG\
> Hub--\>\>Browser: Valid peers receive WS Close 4409 for clean resync\
> \
> Browser-\>\>Files: POST /collab/token with active_role=Accountant\
> Files-\>\>Files: FlexCrmVaulterPermissionDriver active_role=Accountant denies access\
> Files--\>\>Browser: HTTP 403 Forbidden UI switches to access denied or read-only

### 4.2 Таблица кодов закрытия WebSocket (RFC 6455 §7.4.2) и поведение клиента

Коды 4000–4999 выделены RFC 6455 §7.4.2 под прикладной протокол<sup>53</sup>. В Hocuspocus v4 CloseEvent передает только code и reason<sup>44</sup>, а HocuspocusProviderWebsocket по умолчанию переподключается автоматически (Issues \#566, \#803<sup>88</sup>); клиентский обработчик onClose обязан явно отключать реконнект (shouldConnect = false / disconnect()) на терминальных кодах.

| **Код WS** | **Семантика в vaulter-collaboration / vaulter-sheets** | **Авто-реконнект клиента** | **Обязательное поведение клиента FlexCRM** |
|----|----|----|----|
| 4001 | Невалидный/истекший HS256 JWT, несовпадение active_role_id, ошибка подписи | **Да (1 попытка после рефреша JWT)** | Сбросить кэшированный JWT, запросить свежий через POST /collab/token; при HTTP 401/403 остановить цикл и показать экран ошибки доступа |
| 4403 | Права отозваны (revoke_subject / switch-role / MoveNode / vaulter.collab=false) | **НЕТ (shouldConnect = false)** | Немедленно заблокировать редактор, очистить локальный несохраненный буфер Y.Doc / Univer, запросить GET /nodes/{id}/capabilities; при наличии View переоткрыть read-only с новым JWT, иначе размонтировать документ |
| 4409 | Смена collab_epoch, откат грязного буфера после fenced reject, RestoreRevision, переключение snapshot \<-\> journal | **Да (строго после уничтожения локального состояния)** | Уничтожить локальный Y.Doc / FWorkbook (исключая подмешивание старых векторов), загрузить свежие метаданные и JWT, выполнить чистый SyncStep1 |
| 4412 | Дренаж ноды (drain.cache_store='redis'), потеря PG writer lease 15s, \>32 peers/room в Univer, лимит кадра | **Да (exponential backoff + jitter 1–15 с)** | Показать баннер переподключения, сохранить локальную сессию (если не 4409) и переподключиться по sticky-маршруту hash(document_id) |

### 4.3 Граница apps/office-files ↔ apps/ai-gateway для vaulter-ai

В силу жесткого требования AiDocumentsSchema::assertSameConnectionAsCore() все 20 таблиц v_ai\_\* остаются в БД аккаунта acc\_\<hex\> (схема files) внутри apps/office-files, тогда как apps/ai-gateway функционирует как stateless-шлюз LLM/MCP, взаимодействующий с apps/office-files по WireClient (jcs-sha256-v1:) и McpHub. Поскольку v_ai_dispatches в upstream не имеет tenant_id, host-миграция (и upstream PR) добавляет company_id UUID NOT NULL в files.v_ai_dispatches, заполняет его BEFORE INSERT триггером из v_ai_runs.company_id (с валидацией current_setting('app.company_id', true)), включает ENABLE + FORCE ROW LEVEL SECURITY и составной индекс (company_id, status, available_at).

Вокруг process-global VaulterPluginActivationGate устанавливаются 4 обязательных runtime-барьера:

1.  **HTTP / Queue Request Boundary Middleware:** Внутри ContextRequestBoundary сбрасывает и конфигурирует VaulterPluginActivationGate строго для текущего company_id (с проверкой TariffRestriction(exemptsSuperAdmin: false)), а в finally/terminate() гарантированно обнуляет статический контекст для исключения утечки между запросами в PHP-FPM/воркерах.

2.  **FlexCrmAiHostPolicy:** Enforce квот inputCostMicrosPerMillion и outputCostMicrosPerMillion, read_token \<= 900s, жесткого потолка чтения \<= 20 rows / 16 KiB и запрета доступа без active_role_id.

3.  **Два декоратора CollaborationProtocolDriver:** FencedYjsProtocolDriver (серверный Yjs clientID ∈ \[1..2^31-1\], проверка 4-вектора pv, разрешение в live journal-документах исключительно text.replace_exact@1) и FencedUniverSheetsProtocolDriver (0 прямых AI-записей в live Sheets; только чтение из v_sheets_projection\_\* и генерация proposal-артефактов).

4.  **GatewayLlmPort + ResumableOfficeExecutor + v_ai_run_delegations \<= 900s:** Перед обращением к apps/ai-gateway фиксируется делегация с ttl \<= 900s, привязанная к (company_id, initiator_user_id, active_role_id, pv_vector). При cross-user approval (vaulter.propose_document_edit → v_document_suggestions) ApprovedCommandContextResolver исполняет коммит строго с правами инициатора и повторно проверяет active_role_id и pv_vector на момент коммита.

Вместо PHP-FPM SSE и LISTEN/NOTIFY (которые несовместимы с PgBouncer transaction pooling<sup>90</sup> и исчерпывают пул PHP-FPM<sup>92</sup>) события прогресса AI-run пишутся в Redis Streams vaulter:ai:stream:\<company_id\>:\<run_id\> (TTL 1 ч); клиентский SSE держит event-loop шлюз (apps/ai-gateway с X-Accel-Buffering: no), а PHP-FPM обслуживает только короткие REST-команды и cursor-polling fallback.

## 5. Архитектура DocumentTemplates (Шаблонизатор договоров/актов/смет + Zero-Royalty PDF)

### 5.1 Матрица сравнения 4 стеков по 10 инженерным осям

| **Ось сравнения** | **Typst (Apache-2.0, Rust CLI)** | **Gotenberg (Chromium + LibreOffice)** | **Declarative OOXML Merge + LibreOffice Headless (\>=26.2.7)** | **WeasyPrint (BSD-3, Python)** |
|----|----|----|----|----|
| 1\. Лицензия (Zero-AGPL / Zero-Royalty) | **Apache-2.0** (100% Zero-Royalty)<sup>57</sup> | MIT wrapper + BSD Chromium + MPL-2.0 LO (Zero-AGPL) | MIT XML/ZIP + **MPL-2.0** LibreOffice (без платных модулей docxtemplater<sup>70</sup>) | BSD-3-Clause (Zero-AGPL) |
| 2\. Точность РФ-форм (УПД ММВ-20-3/96@ / 5.03 ЕД-7-26/970@, КС-2/КС-3 Пост. № 100, штамп ЭП ГОСТ Р 7.0.97-2016 п. 5.23) | **Максимальная детерминированность** для УПД, КС-2, КС-3, счетов, смет и штампов ЭП; шрифты PT Astra / Liberation<sup>94</sup> | Хорошая для HTML/CSS и DOCX, но верстка зависит от версии Chromium/шрифтов; Chrome игнорирует CSS target-counter() и string-set<sup>100</sup> | **Максимальная для клиентских договоров Word** (100% сохранение стилей юристов, колонтитулов, автонумерации, редактируемый .docx) | Поддерживает CSS Paged Media (target-counter(), string-set)<sup>100</sup>, но нет .docx и неудобна для плотных форм КС-2/УПД |
| 3\. Многостраничные сметные таблицы | Нативные table.header(repeat: true) и table.footer(repeat: true), breakable, 0.3 мс/стр. в бенчмарке speedata<sup>55</sup> | Warm Chrome ~240 мс на 540 строк (renderscreenshot.com), но тегированный PDF по умолчанию в ~11x тяжелее<sup>100</sup> | Корректный повтор шапок Word (w:tblHeader) и w:cantSplit при экспорте в PDF | **Деградация масштаба:** 540 строк ~1.03 с<sup>100</sup>; 500 стр. = **8.672 с** (в 55.4x медленнее Typst по бенчмарку speedata)<sup>55</sup> |
| 4\. Защита от SSRF / XXE / LFI | **Высокая:** нет сети, нет записи файлов, чтение ограничено --root, нет shell-escape<sup>61</sup> | **Высокий риск (серия 2026 CVE):** CVE-2026-42595 (Chromium URL SSRF + redirect bypass), CVE-2026-42591 и CVE-2026-55229 (LO TargetMode="External" SSRF/LFI мимо Go-прокси), CVE-2026-42590/42589/40281 (ExifTool bypass/rename)<sup>4</sup> | Средняя из коробки, **Высокая после харденинга:** пре-санитайзер OOXML + BlockUntrustedRefererLinks=true + --network none<sup>4</sup> | **Низкая (серия 2025–2026 CVE):** CVE-2025-68616 (redirect bypass), CVE-2026-49452 (CSS presentational_hints SSRF), CVE-2026-55073 (xmp_metadata/stylesheets обход url_fetcher)<sup>62</sup> |
| 5\. Защита от SSTI / RCE / Formula Injection | Вход только через --input JSON; статически запретить plugin( (WASM) из-за класса багов Wasmtime (CVE-2026-115889<sup>106</sup>) | HTML/JS инъекции в Chromium + макросы LO + ExifTool stdin-injection<sup>68</sup> | **Высокая при кастомном AST-парсере:** 0 eval/Node vm (docx-templates отклонен<sup>69</sup>), MacroSecurityLevel=4, удаление DDEAUTO/INCLUDETEXT<sup>5</sup> | Нет JS, но инъекция HTML/CSS атрибутов ведет к SSRF/LFI<sup>64</sup> |
| 6\. RAM / CPU контейнера | 1 статический бинарь Rust без браузера/JVM/Python<sup>94</sup> (точный RSS в доступных бенчмарках не замерялся — профилировать в CI) | Docker-образ Chromium 300–500 МБ, ~150 МБ/браузер + ~30 МБ/стр.<sup>65</sup> + конфиг --chromium-max-memory 1.5–2 ГБ<sup>109</sup> + LO \>1 ГБ на тяжелых файлах<sup>110</sup> | Легкий Node 26 merge-воркер; изолированный LO headless для PDF-фазы требует cgroup-потолок RAM (практика показывает \>1 ГБ на тяжелых таблицах<sup>110</sup>) | Python-рантайм с системными библиотеками Pango/Cairo; отдельный процесс на CLI-рендер<sup>65</sup> |
| 7\. Латентность p95 (бенчмарки с атрибуцией) | Mail-merge speedata (M4): **105.7 мс** (1 стр.) / **157 мс** (500 стр.)<sup>58</sup>; блог uptrack.app: 5–30 мс на счет<sup>94</sup>; книга на RPi 5: 4.6 с<sup>111</sup> | Warm Chromium: 38.7–64.5 мс (fullbleed.dev) / 125–240 мс (renderscreenshot.com), cold 0.70–1.18 с<sup>100</sup>; независимый бенчмарк DOCX→PDF для LO отсутствует — замерять на фикстурах | Независимые бенчмарки DOCX→PDF для LibreOffice headless в открытых замерах не стандартизованы; запускается асинхронно через doc_render_jobs с жестким timeout 60 | CLI cold: 227–335 мс (1 стр.), 629 мс (complex, pdf4.dev), **8.672 с** (500 стр., speedata); warm Python: 78.5–290.7 мс (fullbleed.dev)<sup>58</sup> |
| 8\. Архивный PDF/A-2b (402-ФЗ) и размер | Нативно --pdf-standard a-2b<sup>57</sup>, компактный векторный вывод | Через Ghostscript/LO; Chromium tagged PDF ~11x больше untagged<sup>100</sup> | Нативно через фильтр LO writer_pdf_Export (SelectPdfVersion=2, PDF/A-2b) | Компактный PDF (8–21 KiB на простых документах<sup>65</sup>), PDF/A-3b<sup>62</sup> |
| 9\. Редактирование шаблонов бизнес-пользователями | **Нет** (.typ — текстовый код для системных форм и автогенератора из TipTap<sup>94</sup>) | Только для LO-маршрута; HTML/CSS для Chromium юристам недоступны | **Да (100%):** загрузка и правка .docx в Microsoft Word или vaulter-editor-pro | Нет (HTML/CSS) |
| 10\. Вердикт для FlexCRM | **ВЫБРАНО (Track A):** системные РФ-формы (УПД, КС-2, КС-3, счета, сметы) + TipTap→PDF/A-2b | **ОТКЛОНЕНО:** лишний Chromium + высокая плотность SSRF/ExifTool CVE 2026 | **ВЫБРАНО (Track B):** пользовательские .docx-шаблоны договоров/актов | **ОТКЛОНЕНО:** провал на длинных таблицах + серия SSRF CVE |

### 5.2 Двухконтурный sandboxed-пайплайн и защита от шаблонных атак

> Фрагмент кода
>
> flowchart LR\
> CRM\["CRM Deal or Vertical Object"\] --\>\|"WireClient JCS Snapshot"\| API\["apps/office-files RenderController"\]\
> API --\>\|"TariffRestriction + ACL + JCS Hash"\| JOB\["files.doc_render_jobs (queued)"\]\
> JOB --\>\|"Track A: typst_system / tiptap_typst"\| TYPST\["Typst Sandbox (--network none, --root /work/job, PDF/A-2b)"\]\
> JOB --\>\|"Track B: ooxml_declarative"\| GUARD\["DocxZipArchiveGuard + OOXML Sanitizer"\]\
> GUARD --\> MERGE\["Node 26 Safe Declarative OOXML AST Merge (0 eval/vm)"\]\
> MERGE --\>\|"output_format=docx"\| VAULT\["Vaulter CAS Stage -\> ClamAV -\> S3 If-None-Match -\> Pin"\]\
> MERGE --\>\|"output_format=pdf/pdf_a2b"\| LO\["Hardened LibreOffice \>=26.2.7 (--network none, MacroLevel=4)"\]\
> TYPST --\> VAULT\
> LO --\> VAULT\
> VAULT --\>\|"vaulter:nodeId:revId:blobRef + output_sha256"\| JOB

**Правила безопасности шаблонизатора и рендерера:**

1.  Pre-Ingest и Pre-Render OOXML Sanitizer (защита от атак OOXML/LibreOffice<sup>105</sup>): На этапе загрузки версии шаблона и повторно перед рендером DocxZipArchiveGuard отклоняет архивы с \>2,000 записями, \>50 MiB распакованного объема, коэффициентом сжатия \>100x, path traversal (../), XML DOCTYPE (XXE / Billion Laughs) и шифрованные OLE/CFB-пакеты (EncryptionInfo). Санитайзер вырезает все \_rels/\*.rels с TargetMode="External" (кроме https:// и mailto: гиперссылок), r:link, w:attachedTemplate, поля w:fldSimple/w:instrText с INCLUDEPICTURE, INCLUDETEXT, LINK, DDE, DDEAUTO, а также vbaProject.bin, w:altChunk, w:object и ActiveX.

2.  **Безопасная декларативная грамматика (0 eval, 0 Node vm, 0 raw XML/HTML):** После нормализации разорванных Word-тегов \<w:r\>\<w:t\> внутри одного параграфа/ячейки допускаются исключительно пути переменных {{deal.number}} (\[a-zA-Z0-9\_.\]+ с жестким XML-экранированием), чистые форматтеры (money_ru, date_ru, words_ru), циклы {{#each items}}...{{/each}} (лимит 50,000 итераций, вложенность \<= 8), простые предикаты {{#if deal.has_vat}}...{{else}}...{{/if}} (без вызовов функций) и спец-блок штампа ЭП по п. 5.23 ГОСТ Р 7.0.97-2016 {{@ep_stamp signer}} (фраза «Документ подписан электронной подписью», номер сертификата, ФИО владельца, срок действия<sup>96</sup>). Для Track A (Typst) статический анализатор при загрузке шаблона запрещает директивы plugin( (WASM), чтение путей вне --root и рекурсию глубины \> 32; запуск выполняется с --ignore-system-fonts --font-path /usr/share/fonts/flexcrm --pdf-standard a-2b<sup>57</sup>.

3.  **Изоляция stateless PDF-контейнера:** Контейнер pdf-renderer работает с --network none, --read-only, cap-drop=ALL, no-new-privileges, tmpfs /tmp:size=512m,noexec, cgroup RAM limit 1.5 GiB, уникальным профилем -env:UserInstallation=file:///tmp/lo\_\<job_id\><sup>116</sup>, зашитым registrymodifications.xcu (MacroSecurityLevel = 4, BlockUntrustedRefererLinks = true<sup>4</sup>), сборкой LibreOffice \>=26.2.7 / \>=26.8.2 (закрывающей CVE 2026 года в фильтрах и макросах<sup>5</sup>), жестким timeout 60 и уничтожением процесса после каждой задачи.

4.  **Защита подписанных/сгенерированных ревизий (ContentProtectionPolicy):** Поскольку в vaulter-editor-pro политика ContentProtectionPolicy проверяется только для vaulter-ai (не блокируя человека с правом Edit), сгенерированные PDF-акты и договоры сохраняются как иммутабельные бинарные ревизии v_file_revisions с привязкой к замороженному JCS-снапшоту данных в doc_render_jobs (и при проведении в учете ставятся на Legal Hold 402-ФЗ), а для редактируемых TipTap-договоров планируется upstream PR в vaulter-editor-pro по проверке ContentProtectionPolicy на человеческий Edit защищенных секций.

### 5.3 Готовый PostgreSQL 19 SQL DDL (doc_templates, doc_template_versions, doc_render_jobs)

> SQL
>
> -- Схема: files (БД аккаунта acc\_\<hex\>, PostgreSQL 19)\
> \
> CREATE TABLE files.doc_templates (\
> id UUID PRIMARY KEY DEFAULT uuidv7(),\
> company_id UUID NOT NULL,\
> code TEXT NOT NULL, -- 'contract_supply_rf', 'upd_503', 'ks2_gks100'\
> title TEXT NOT NULL,\
> engine TEXT NOT NULL CHECK (engine IN ('typst_system', 'ooxml_declarative', 'tiptap_typst')),\
> entity_scope TEXT NOT NULL, -- 'crm_deal' \| 'cns_object' \| 'crm_invoice' \| 'generic'\
> is_system BOOLEAN NOT NULL DEFAULT FALSE,\
> is_active BOOLEAN NOT NULL DEFAULT TRUE,\
> active_version_id UUID NULL,\
> created_by_user_id UUID NOT NULL,\
> created_at TIMESTAMPTZ NOT NULL DEFAULT now(),\
> updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),\
> \
> CONSTRAINT uq_doc_templates_company_code UNIQUE (company_id, code)\
> );\
> \
> CREATE TABLE files.doc_template_versions (\
> id UUID PRIMARY KEY DEFAULT uuidv7(),\
> company_id UUID NOT NULL,\
> template_id UUID NOT NULL REFERENCES files.doc_templates (id) ON DELETE CASCADE,\
> version_no INTEGER NOT NULL CHECK (version_no \> 0),\
> -- Логическая ссылка на иммутабельную ревизию шаблона в Vaulter (без ON DELETE RESTRICT FK)\
> source_node_id UUID NOT NULL,\
> source_revision_id UUID NOT NULL,\
> source_blob_sha256 CHAR(64) NOT NULL,\
> schema_variables JSONB NOT NULL DEFAULT '\[\]'::jsonb,\
> sanitizer_report JSONB NOT NULL DEFAULT '{}'::jsonb,\
> created_by_user_id UUID NOT NULL,\
> created_at TIMESTAMPTZ NOT NULL DEFAULT now(),\
> \
> CONSTRAINT uq_doc_template_versions_no UNIQUE (company_id, template_id, version_no)\
> );\
> \
> ALTER TABLE files.doc_templates\
> ADD CONSTRAINT fk_doc_templates_active_version\
> FOREIGN KEY (active_version_id) REFERENCES files.doc_template_versions (id)\
> ON DELETE SET NULL;\
> \
> CREATE TABLE files.doc_render_jobs (\
> id UUID PRIMARY KEY DEFAULT uuidv7(),\
> company_id UUID NOT NULL,\
> idempotency_key TEXT NOT NULL, -- 'jcs-sha256-v1:\<hex\>' (RFC 8785)\
> template_id UUID NOT NULL REFERENCES files.doc_templates (id),\
> template_version_id UUID NOT NULL REFERENCES files.doc_template_versions (id),\
> target_drive_id UUID NOT NULL,\
> target_folder_node_id UUID NOT NULL,\
> output_format TEXT NOT NULL CHECK (output_format IN ('docx', 'pdf', 'pdf_a2b')),\
> status TEXT NOT NULL CHECK (status IN ('queued', 'rendering', 'completed', 'failed')),\
> \
> -- Аудируемый замороженный снапшот сделки/объекта (RFC 8785 JCS)\
> source_entity_type TEXT NULL,\
> source_entity_id UUID NULL,\
> data_snapshot_jcs JSONB NOT NULL,\
> data_snapshot_sha256 CHAR(64) NOT NULL,\
> \
> -- Иммутабельный артефакт в Vaulter: vaulter:{nodeId}:{revisionId}:{blobRef}\
> output_node_id UUID NULL,\
> output_revision_id UUID NULL,\
> output_blob_ref TEXT NULL,\
> output_sha256 CHAR(64) NULL,\
> output_size_bytes BIGINT NULL,\
> \
> requested_by_user_id UUID NOT NULL,\
> requested_active_role UUID NOT NULL,\
> error_code TEXT NULL,\
> error_detail TEXT NULL,\
> started_at TIMESTAMPTZ NULL,\
> finished_at TIMESTAMPTZ NULL,\
> created_at TIMESTAMPTZ NOT NULL DEFAULT now(),\
> \
> CONSTRAINT uq_doc_render_jobs_idempotency UNIQUE (company_id, idempotency_key),\
> CONSTRAINT chk_doc_render_jobs_completed_ref\
> CHECK (\
> status \<\> 'completed'\
> OR (output_node_id IS NOT NULL AND output_revision_id IS NOT NULL AND output_blob_ref IS NOT NULL AND output_sha256 IS NOT NULL)\
> )\
> );\
> \
> CREATE INDEX idx_doc_templates_company_scope ON files.doc_templates (company_id, entity_scope, is_active);\
> CREATE INDEX idx_doc_render_jobs_company_status ON files.doc_render_jobs (company_id, status, created_at);\
> CREATE INDEX idx_doc_render_jobs_company_entity ON files.doc_render_jobs (company_id, source_entity_type, source_entity_id, created_at DESC);\
> \
> DO \$\$\
> DECLARE\
> tbl TEXT;\
> BEGIN\
> FOREACH tbl IN ARRAY ARRAY\['doc_templates', 'doc_template_versions', 'doc_render_jobs'\]\
> LOOP\
> EXECUTE format('ALTER TABLE files.%I ENABLE ROW LEVEL SECURITY', tbl);\
> EXECUTE format('ALTER TABLE files.%I FORCE ROW LEVEL SECURITY', tbl);\
> EXECUTE format($`p`$\
> CREATE POLICY %I ON files.%I AS RESTRICTIVE FOR ALL\
> USING (company_id = (SELECT nullif(current_setting('app.company_id', true), '')::uuid))\
> WITH CHECK (company_id = (SELECT nullif(current_setting('app.company_id', true), '')::uuid))\
> $`p`$, 'rls\_' \|\| tbl \|\| '\_company', tbl);\
> EXECUTE format($`p`$\
> CREATE POLICY %I ON files.%I AS PERMISSIVE FOR ALL USING (true) WITH CHECK (true)\
> $`p`$, 'rls\_' \|\| tbl \|\| '\_allow', tbl);\
> END LOOP;\
> END \$\$;

### 5.4 Upstream PHP/SPI-контракт расширения в vaulter-editor-pro

Наряду с фиксом бага ExchangeOperations.php:966-968 (обнуляющего не-int tenant_id при UUID-ключах) в vaulter-editor-pro вводятся два продуктово-нейтральных SPI-интерфейса для интеграции в v_document_exchange_jobs:

> PHP
>
> \<?php\
> \
> declare(strict_types=1);\
> \
> namespace Vaulter\EditorPro\Contracts;\
> \
> use Vaulter\EditorPro\Exchange\RenderRequest;\
> use Vaulter\EditorPro\Exchange\RenderResult;\
> \
> interface DocumentTemplateRenderer\
> {\
> public function supportsEngine(string \$engine): bool;\
> \
> /\*\*\
> \* Выполняется строго вне DB::transaction() в sandboxed-воркере.\
> \* Возвращает путь к временному файлу результата (DOCX или PDF) и SHA-256.\
> \*/\
> public function render(RenderRequest \$request): RenderResult;\
> }\
> \
> interface DocumentPdfExporter\
> {\
> public function supportsSourceFormat(string \$mimeType): bool;\
> \
> /\*\*\
> \* Экспортирует санитизированный DOCX или TipTap-документ в PDF / PDF/A-2b\
> \* в stateless-контейнере без сетевого доступа (--network none).\
> \*/\
> public function exportToPdf(string \$sourcePath, string \$pdfStandard = 'a-2b', int \$timeoutSeconds = 60): RenderResult;\
> }

## 6. Projection Builder для 7 таблиц v_sheets_projection\_\* (vaulter-sheets) и обход Univer 1.5.2 Shift Gate

### 6.1 Конвейер проектора, распределение по 7 таблицам и защита от Sparse-Sheet Bomb

Projection Builder заполняет все 7 существующих таблиц vaulter-sheets, устраняя декодирование 32 MiB JSON-снапшота IWorkbookData на read-path для MCP vaulter.read_sheet_range и RAG-индексатора KnowKit:

1.  v_sheets_projection_builds — метаданные сборки (id, document_id, state_version, content_sha256, status: building\|ready\|superseded\|failed, truncated, populated_cells_count);

2.  v_sheets_projection_heads — атомарный указатель (tenant_id, document_id) -\> current_build_id с монотонным state_version;

3.  v_sheets_projection_sheets — листы книги (sheet_key, title, sheet_order, max_populated_row, max_populated_col);

4.  v_sheets_projection_tables — логические таблицы/именованные диапазоны, детектируемые по IWorkbookData.resources и связным заголовкам;

5.  v_sheets_projection_columns — колонки с извлеченными заголовками (строка 0 таблицы), доминирующим типом (CellValueType 1–4<sup>117</sup>) и форматом;

6.  v_sheets_projection_rows — непустые строки с row_idx, денормализованным текстовым превью для FTS и хэшем строки;

7.  v_sheets_projection_cells — разреженные непустые ячейки (sheet_id, row_idx, col_idx, value_type, display_text, raw_value, formula).

> Фрагмент кода
>
> flowchart TD\
> CMD\["RunWorkbookCommand / RunWorkbookExchange (exact_base \| rebase_cells \| revalidate_by_id)"\] --\>\|"Commit PG TX + state_version N"\| OUT\["v_outbox: vaulter.sheets.snapshot_committed"\]\
> OUT --\> WORKER\["SheetsProjectionWorker (Node 26 / PHP Queue)"\]\
> WORKER --\> LOAD\["Load Snapshot (\<=512 KiB v_document_payloads OR \<=32 MiB v_blobs CAS)"\]\
> LOAD --\> VERIFY\["Verify RFC 8785 SHA-256 and Check state_version \> heads.state_version"\]\
> VERIFY --\> GUARD{"Sparse-Sheet Bomb Guard (Object.keys only, \<=250k cells, row\<=1M, col\<=16k)"}\
> GUARD --\>\|"Exceeded"\| TRUNC\["Project first 250k populated cells; set truncated=true"\]\
> GUARD --\>\|"Within Cap"\| EXTRACT\["Extract sheets, tables, columns, rows, typed cells (CellValueType 1..4)"\]\
> TRUNC --\> STAGE\["Batch INSERT/COPY under new build_id (status=building)"\]\
> EXTRACT --\> STAGE\
> STAGE --\> SWAP\["Short PG TX: status=ready + Monotonic Atomic Swap v_sheets_projection_heads"\]\
> SWAP --\> EVENT\["Emit v_outbox: vaulter.sheets.projection_ready (for KnowKit)"\]\
> SWAP --\> GC\["Async Sweeper: DELETE superseded builds older than 10 min"\]

**Инварианты консистентности и безопасности:**

1.  **Консистентность при exact_base \| rebase_cells \| revalidate_by_id:** Проектор никогда не применяет дельты команд напрямую; входом служит исключительно зафиксированный в PG/CAS снапшот (document_id, state_version, content_sha256) после COMMIT (с пересчетом формул через child_process.fork, рестарт каждые 50 задач; опционально — offload формульного ядра в Rust-движок IronCalc под двойной лицензией MIT/Apache-2.0<sup>118</sup>). При пакетной нагрузке воркер коалесцирует события в очереди и строит проекцию только для максимального state_version. Для малых книг (\<=256 KiB и \<=1,000 непустых ячеек) проекция строится синхронно перед ответом API; для крупных — асинхронно с fallback на WAIT/чтение текущего build_id с метаданным projection_stale: true.

2.  **Защита от Sparse-Sheet Bomb:** В IWorksheetData.cellData ячейки хранятся как разреженный объект { \[row\]: { \[col\]: { v, t, f, s, p } } }<sup>117</sup>. Проектор строго обходит только присутствующие ключи Object.keys(cellData) (никаких циклов 0..rowCount × 0..colCount) с жесткими лимитами: max_populated_cells = 250,000, max_row_idx = 1,000,000, max_col_idx = 16,384, max_cell_chars = 32,768 (в дополнение к write-лимитам 64 cmd/batch, 10k cells/cmd, 32 MiB snapshot).

3.  **Нейтрализация CSV Formula Injection (OWASP CWE-1236 / ASVS 5.0 V1.2.10):** В upstream-PR для экспорта CSV (vaulter-sheets) каждая ячейка, не имеющая числового типа CellValueType === 2<sup>117</sup>, проверяется после пропуска ведущих пробелов: если первый значащий символ входит в { '=', '+', '-', '@', '\t', '\r', '\0' }<sup>120</sup>, ячейка предваряется одинарным апострофом ' и заключается в двойные кавычки RFC 4180 ("'=cmd\|..."). Числа (CellValueType === 2, включая отрицательные) экспортируются без порчи апострофом<sup>124</sup>.

### 6.2 SQL-паттерн атомарного переключения v_sheets_projection_heads и чтение диапазона

> SQL
>
> -- 1. Короткая транзакция атомарного переключения heads (защита от out-of-order воркеров)\
> BEGIN;\
> SET LOCAL app.company_id = :company_id;\
> \
> UPDATE files.v_sheets_projection_builds\
> SET status = 'ready', finished_at = now()\
> WHERE tenant_id = :company_id AND id = :new_build_id AND status = 'building';\
> \
> INSERT INTO files.v_sheets_projection_heads (\
> tenant_id, document_id, current_build_id, state_version, content_sha256, updated_at\
> )\
> VALUES (\
> :company_id, :document_id, :new_build_id, :source_state_version, :source_content_sha256, now()\
> )\
> ON CONFLICT (tenant_id, document_id)\
> DO UPDATE SET\
> current_build_id = EXCLUDED.current_build_id,\
> state_version = EXCLUDED.state_version,\
> content_sha256 = EXCLUDED.content_sha256,\
> updated_at = now()\
> WHERE files.v_sheets_projection_heads.state_version \< EXCLUDED.state_version\
> RETURNING current_build_id, state_version;\
> \
> UPDATE files.v_sheets_projection_builds\
> SET status = 'superseded'\
> WHERE tenant_id = :company_id\
> AND document_id = :document_id\
> AND status = 'ready'\
> AND id \<\> (\
> SELECT current_build_id FROM files.v_sheets_projection_heads\
> WHERE tenant_id = :company_id AND document_id = :document_id\
> );\
> COMMIT;\
> \
> -- 2. Чтение диапазона для MCP vaulter.read_sheet_range (после онлайн-проверки ACL + active_role_id!)\
> -- Покрывающий индекс:\
> -- CREATE INDEX idx_v_sheets_proj_cells_range\
> -- ON files.v_sheets_projection_cells (tenant_id, build_id, sheet_id, row_idx, col_idx)\
> -- INCLUDE (value_type, display_text, raw_value, formula);\
> SELECT c.row_idx, c.col_idx, c.value_type, c.display_text, c.formula\
> FROM files.v_sheets_projection_heads h\
> JOIN files.v_sheets_projection_sheets s\
> ON s.tenant_id = h.tenant_id\
> AND s.build_id = h.current_build_id\
> AND s.sheet_key = :sheet_key\
> JOIN files.v_sheets_projection_cells c\
> ON c.tenant_id = h.tenant_id\
> AND c.build_id = h.current_build_id\
> AND c.sheet_id = s.id\
> WHERE h.tenant_id = :company_id\
> AND h.document_id = :document_id\
> AND c.row_idx BETWEEN :row_start AND :row_end\
> AND c.col_idx BETWEEN :col_start AND :col_end\
> ORDER BY c.row_idx ASC, c.col_idx ASC\
> LIMIT 10000;

### 6.3 Инженерная стратегия обхода Conditional Formatting Shift Gate в Univer 1.5.2

В Univer OSS 1.5.2 структурные команды insert_rows, delete_rows, insert_cols, delete_cols на листах с правилами SHEET_CONDITIONAL_FORMATTING_PLUGIN подвержены рассинхронизации диапазонов IConditionFormattingRule.ranges (Issues \#4623, \#4785<sup>50</sup>), из-за чего vaulter-sheets держит защитный Shift Gate. В @vaulter/sheets-runtime внедряется 3-ступенчатый pre-flight контроллер:

1.  **Pre-Flight детекция пересечений:** Перед исполнением структурной команды рантайм читает ресурс SHEET_CONDITIONAL_FORMATTING_PLUGIN для targetSheetId и проверяет пересечение rule.ranges\[\] с индексом сдвига idx (range.endRow \>= idx для строк или range.endColumn \>= idx для колонок). При отсутствии пересечений команда исполняется без модификаций.

2.  **Детерминированный авто-сдвиг бесформульных CF-правил:** Если все пересекаемые правила не используют пользовательских A1-формул (highlightCell кроме formula, colorScale, dataBar, iconSet, rank, average, uniqueDuplicate), рантайм сохраняет в памяти список правил с их cfId, приоритетом и stopIfTrue<sup>125</sup>, временно снимает пересекаемые правила из снапшота, выполняет штатную мутацию Univer, детерминированно пересчитывает координаты ranges\[\] (при вставке delta: сдвиг start/end += delta для диапазонов правее/ниже idx, расширение end += delta при вставке внутрь диапазона; при удалении: сжатие или отбрасывание вырожденных диапазонов) и записывает обновленный ресурс обратно в снапшот до расчета RFC 8785 SHA-256.

3.  **Управляемая ошибка API для формульных CF-правил (subType === 'formula'):** Поскольку произвольные формулы в CF содержат смешанные относительные/абсолютные ссылки (\$B2, C\$5:D10), regex-переписывание небезопасно. При пересечении с формульным CF-правилом рантайм возвращает **HTTP 409 Conflict** (code: "CF_SHIFT_GATE_CUSTOM_FORMULA", массив конфликтующих {cfId, ranges, formula}) и допускает повторный вызов только с явным клиентским флагом policy: "detach_conflicting_cf" после подтверждения в UI.

## 7. Legal Hold (402-ФЗ ст. 29) и сквозная крипто-безопасность S3 CAS + Delivery

### 7.1 Legal Hold по 402-ФЗ ст. 29: DDL и строгое доказательство deadlock-freedom

Часть 1 ст. 29 Федерального закона от 06.12.2011 № 402-ФЗ требует хранить первичные учетные документы, регистры и отчетность не менее пяти лет после отчетного года (с учетом более длительных сроков Перечня № 236 и ст. 23 НК РФ), а часть 3 обязывает обеспечить их защиту от изменений<sup>127</sup>. Дата окончания обязательного удержания вычисляется как hold_until = (reportingYear + max(5, N) + 1)-01-01T00:00:00Z (для reportingYear = 2026, N = 5 получаем 2032-01-01T00:00:00Z, покрывающее полные 5 календарных лет 2027..2031<sup>2</sup>). Проверка равенства hold_until вынесена в BEFORE INSERT OR UPDATE триггер (а не в CHECK), так как make_timestamptz() в PostgreSQL помечена STABLE, а не IMMUTABLE.

> SQL
>
> -- Схема: files (БД аккаунта acc\_\<hex\>, PostgreSQL 19)\
> -- Строго 0 ON DELETE RESTRICT FK на таблицы v\_\* (исключает скрытую эскалацию локов)\
> \
> CREATE TABLE files.doc_legal_holds (\
> id UUID PRIMARY KEY DEFAULT uuidv7(),\
> company_id UUID NOT NULL,\
> drive_id UUID NOT NULL, -- денормализован для Tier D и DeleteDrive\
> target_type TEXT NOT NULL CHECK (target_type IN ('drive', 'node', 'file_revision')),\
> target_id UUID NOT NULL,\
> basis_code TEXT NOT NULL CHECK (basis_code IN ('fz402_art29', 'nk_art23', 'hr_archive', 'litigation', 'audit')),\
> case_reference TEXT NULL,\
> reporting_year SMALLINT NULL CHECK (reporting_year IS NULL OR reporting_year BETWEEN 1990 AND 2200),\
> retention_years SMALLINT NULL CHECK (retention_years IS NULL OR retention_years \>= 5),\
> hold_until TIMESTAMPTZ NULL, -- NULL допустим только для бессрочных litigation/audit\
> placed_by_user_id UUID NOT NULL,\
> placed_at TIMESTAMPTZ NOT NULL DEFAULT now(),\
> released_at TIMESTAMPTZ NULL,\
> released_by_user_id UUID NULL,\
> release_reason TEXT NULL,\
> \
> CONSTRAINT chk_legal_hold_statutory_fields CHECK (\
> basis_code NOT IN ('fz402_art29', 'nk_art23', 'hr_archive')\
> OR (reporting_year IS NOT NULL AND retention_years IS NOT NULL AND hold_until IS NOT NULL)\
> ),\
> CONSTRAINT chk_legal_hold_release_fields CHECK (\
> (released_at IS NULL AND released_by_user_id IS NULL AND release_reason IS NULL)\
> OR (released_at IS NOT NULL AND released_by_user_id IS NOT NULL AND length(trim(release_reason)) \>= 10)\
> )\
> );\
> \
> CREATE INDEX idx_doc_legal_holds_active_target\
> ON files.doc_legal_holds (company_id, target_type, target_id, id)\
> WHERE released_at IS NULL;\
> \
> CREATE INDEX idx_doc_legal_holds_active_drive\
> ON files.doc_legal_holds (company_id, drive_id, id)\
> WHERE released_at IS NULL;\
> \
> -- Триггер валидации формулы 402-ФЗ и защиты от модификации/физического удаления\
> CREATE OR REPLACE FUNCTION files.trg_doc_legal_holds_enforce()\
> RETURNS TRIGGER LANGUAGE plpgsql AS \$\$\
> DECLARE\
> expected_until TIMESTAMPTZ;\
> BEGIN\
> IF TG_OP = 'DELETE' THEN\
> RAISE EXCEPTION 'Physical DELETE on files.doc_legal_holds is prohibited (402-FZ Art. 29)'\
> USING ERRCODE = '42501';\
> END IF;\
> \
> IF NEW.basis_code IN ('fz402_art29', 'nk_art23', 'hr_archive') THEN\
> expected_until := make_timestamptz(\
> NEW.reporting_year + GREATEST(5, NEW.retention_years) + 1, 1, 1, 0, 0, 0, 'UTC'\
> );\
> IF NEW.hold_until \< expected_until THEN\
> RAISE EXCEPTION 'hold_until (%) is earlier than statutory minimum (%)', NEW.hold_until, expected_until\
> USING ERRCODE = '22023';\
> END IF;\
> END IF;\
> \
> IF TG_OP = 'UPDATE' THEN\
> IF OLD.released_at IS NOT NULL THEN\
> RAISE EXCEPTION 'Released legal hold row is immutable' USING ERRCODE = '42501';\
> END IF;\
> IF NEW.hold_until IS NOT NULL AND OLD.hold_until IS NOT NULL AND NEW.hold_until \< OLD.hold_until THEN\
> RAISE EXCEPTION 'Cannot shorten hold_until on active legal hold' USING ERRCODE = '42501';\
> END IF;\
> IF NEW.released_at IS NOT NULL\
> AND OLD.basis_code IN ('fz402_art29', 'nk_art23', 'hr_archive')\
> AND OLD.hold_until \> now()\
> AND current_setting('app.legal_hold_break_glass', true) IS DISTINCT FROM 'true' THEN\
> RAISE EXCEPTION 'Cannot release statutory 402-FZ hold prior to hold_until (%)', OLD.hold_until\
> USING ERRCODE = '42501';\
> END IF;\
> END IF;\
> \
> RETURN NEW;\
> END \$\$;\
> \
> CREATE TRIGGER trg_doc_legal_holds_guard\
> BEFORE INSERT OR UPDATE OR DELETE ON files.doc_legal_holds\
> FOR EACH ROW EXECUTE FUNCTION files.trg_doc_legal_holds_enforce();\
> \
> ALTER TABLE files.doc_legal_holds ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE files.doc_legal_holds FORCE ROW LEVEL SECURITY;\
> \
> CREATE POLICY rls_doc_legal_holds_company ON files.doc_legal_holds AS RESTRICTIVE FOR ALL\
> USING (company_id = (SELECT nullif(current_setting('app.company_id', true), '')::uuid))\
> WITH CHECK (company_id = (SELECT nullif(current_setting('app.company_id', true), '')::uuid));\
> \
> CREATE POLICY rls_doc_legal_holds_allow ON files.doc_legal_holds AS PERMISSIVE FOR ALL\
> USING (true) WITH CHECK (true);

**Доказательство отсутствия взаимоблокировок (Deadlock-Freedom):** Определим полный строгий линейный порядок rank(r) = (tier, id) на всех блокируемых ресурсах: T(1) \< D(2) \< TreeLock(3) \< N(4) \< F(5) \< R(6) \< H(7). Любая транзакция (TrashNode, PurgeNode, DeleteDrive, PurgeDriveStepAction::finish, DeleteFileRevision, MoveNode, RestrictInheritance, PlaceLegalHold, ReleaseLegalHold) приобретает блокировки строго в возрастающем порядке (tier, id), причем каждый уровень N, F, R, H блокируется **отдельным запросом с ORDER BY id ASC** (без объединения F и R в один JOIN ... FOR UPDATE, которое нарушило бы глобальный r.id ASC между разными файлами!). PlaceLegalHold берет D(FOR KEY SHARE) → TreeLock(SHARED) → N/F/R(FOR KEY SHARE) → INSERT H, что одновременно устраняет deadlock и TOCTOU-гонку постановки hold на удаляемый объект. Поскольку любое ребро в графе ожидания Wait-For Graph ведет строго к большему rank, образование цикла математически невозможно.

> PHP
>
> \<?php\
> \
> declare(strict_types=1);\
> \
> namespace FlexCrm\OfficeFiles\DocumentVault\Compliance;\
> \
> use Illuminate\Support\Facades\DB;\
> use Vaulter\Drive\Contracts\NodeDeletionGuard;\
> use Vaulter\Drive\Deletion\DeletionContext;\
> use Vaulter\Drive\Deletion\DeletionOperation;\
> use Vaulter\Drive\Exceptions\NodeLockedException; // HTTP 423 Locked\
> \
> final class FlexCrmLegalHoldDeletionGuard implements NodeDeletionGuard\
> {\
> /\*\*\
> \* Вызывается внутри TX удаления на ВСЕХ 5 путях Vaulter:\
> \* 1) TrashNode, 2) PurgeNode, 3) DeleteDrive,\
> \* 4) PurgeDriveStepAction::finish, 5) DeleteFileRevision.\
> \* Порядок локов: T -\> D -\> TreeLock(SHARED) -\> N(ASC) -\> F(ASC) -\> R(ASC) -\> H(ASC).\
> \*/\
> public function assertDeletable(DeletionContext \$ctx): void\
> {\
> \$companyId = \$ctx-\>tenantId;\
> \$driveId = \$ctx-\>driveId;\
> \
> // Tier TreeLock: SHARED сериализует MoveNode, но не тормозит параллельные удаления\
> DB::selectOne(\
> "SELECT pg_advisory_xact_lock_shared(hashtextextended('vaulter:tree:' \|\| ? \|\| ':' \|\| ?, 0))",\
> \[\$companyId, \$driveId\]\
> );\
> \
> \$activeHolds = match (\$ctx-\>operation) {\
> DeletionOperation::DeleteDrive,\
> DeletionOperation::PurgeDriveFinish =\> \$this-\>lockAndFindDriveHolds(\$companyId, \$driveId),\
> \
> DeletionOperation::TrashNode,\
> DeletionOperation::PurgeNode =\> \$this-\>lockAndFindSubtreeHolds(\$companyId, \$driveId, \$ctx-\>nodeId),\
> \
> DeletionOperation::DeleteFileRevision =\> \$this-\>lockAndFindRevisionHolds(\
> \$companyId, \$driveId, \$ctx-\>nodeId, \$ctx-\>fileId, \$ctx-\>revisionId\
> ),\
> };\
> \
> if (\$activeHolds !== \[\]) {\
> throw NodeLockedException::forLegalHolds(\$activeHolds); // HTTP 423\
> }\
> }\
> \
> private function lockAndFindDriveHolds(string \$companyId, string \$driveId): array\
> {\
> return DB::select(\
> "SELECT id, target_type, target_id, basis_code, hold_until\
> FROM files.doc_legal_holds\
> WHERE company_id = ? AND drive_id = ?\
> AND released_at IS NULL\
> AND (hold_until IS NULL OR hold_until \> now())\
> ORDER BY id ASC\
> FOR SHARE",\
> \[\$companyId, \$driveId\]\
> );\
> }\
> \
> private function lockAndFindSubtreeHolds(string \$companyId, string \$driveId, string \$rootNodeId): array\
> {\
> // Tier N(ASC) — отдельный запрос строго по n.id ASC\
> \$nRows = DB::select(\
> "SELECT n.id\
> FROM files.v_node_ancestors a\
> JOIN files.v_nodes n ON n.tenant_id = a.tenant_id AND n.id = a.descendant_id\
> WHERE a.tenant_id = ? AND a.drive_id = ? AND a.ancestor_id = ?\
> ORDER BY n.id ASC\
> FOR UPDATE OF n",\
> \[\$companyId, \$driveId, \$rootNodeId\]\
> );\
> if (\$nRows === \[\]) {\
> return \[\];\
> }\
> \$nArr = '{' . implode(',', array_map(static fn (object \$r): string =\> \$r-\>id, \$nRows)) . '}';\
> \
> // Tier F(ASC) — отдельный запрос строго по f.id ASC\
> \$fRows = DB::select(\
> "SELECT id FROM files.v_files\
> WHERE tenant_id = ? AND node_id = ANY(?::uuid\[\])\
> ORDER BY id ASC\
> FOR UPDATE",\
> \[\$companyId, \$nArr\]\
> );\
> \$fArr = '{' . implode(',', array_map(static fn (object \$r): string =\> \$r-\>id, \$fRows)) . '}';\
> \
> // Tier R(ASC) — отдельный запрос строго по r.id ASC (глобальный порядок ревизий!)\
> \$rRows = \$fRows === \[\] ? \[\] : DB::select(\
> "SELECT id FROM files.v_file_revisions\
> WHERE file_id = ANY(?::uuid\[\])\
> ORDER BY id ASC\
> FOR UPDATE",\
> \[\$fArr\]\
> );\
> \$rArr = '{' . implode(',', array_map(static fn (object \$r): string =\> \$r-\>id, \$rRows)) . '}';\
> \
> // Tier H(ASC) — финальная проверка активных hold\
> return DB::select(\
> "SELECT id, target_type, target_id, basis_code, hold_until\
> FROM files.doc_legal_holds\
> WHERE company_id = ? AND drive_id = ?\
> AND released_at IS NULL\
> AND (hold_until IS NULL OR hold_until \> now())\
> AND (\
> (target_type = 'drive' AND target_id = ?)\
> OR (target_type = 'node' AND target_id = ANY(?::uuid\[\]))\
> OR (target_type = 'file_revision' AND target_id = ANY(?::uuid\[\]))\
> )\
> ORDER BY id ASC\
> FOR SHARE",\
> \[\$companyId, \$driveId, \$driveId, \$nArr, \$rArr\]\
> );\
> }\
> \
> private function lockAndFindRevisionHolds(\
> string \$companyId, string \$driveId, string \$nodeId, string \$fileId, string \$revisionId\
> ): array {\
> DB::select("SELECT id FROM files.v_nodes WHERE tenant_id = ? AND id = ? FOR KEY SHARE", \[\$companyId, \$nodeId\]);\
> DB::select("SELECT id FROM files.v_files WHERE tenant_id = ? AND id = ? FOR KEY SHARE", \[\$companyId, \$fileId\]);\
> DB::select("SELECT id FROM files.v_file_revisions WHERE id = ? FOR UPDATE", \[\$revisionId\]);\
> \
> return DB::select(\
> "SELECT id, target_type, target_id, basis_code, hold_until\
> FROM files.doc_legal_holds\
> WHERE company_id = ? AND drive_id = ?\
> AND released_at IS NULL\
> AND (hold_until IS NULL OR hold_until \> now())\
> AND (\
> (target_type = 'drive' AND target_id = ?)\
> OR (target_type = 'node' AND target_id = ?)\
> OR (target_type = 'file_revision' AND target_id = ?)\
> )\
> ORDER BY id ASC\
> FOR SHARE",\
> \[\$companyId, \$driveId, \$driveId, \$nodeId, \$revisionId\]\
> );\
> }\
> }

### 7.2 Крипто-гигиена S3 CAS, ClamAV zINSTREAM, 4 MiB Seekable Range и Zero-Leak Delivery

**1. Выбор Zero-AGPL S3-хранилища (актуальность на ноябрь 2026):** MinIO дисквалифицирован (AGPL + официальная архивация community-репозитория в феврале 2026 г.<sup>6</sup>); Garage дисквалифицирован по AGPL<sup>6</sup>. Основным self-hosted выбором является **SeaweedFS (Apache-2.0)** — подтверждены PutObject с If-None-Match: "\*" (ответ 412 Precondition Failed), S3 Object Lock и высокая производительность на малых/средних объектах (в инженерных обсуждениях отмечается потолок размера объекта 32 GiB, что перекрывает лимит TUS 5 GiB<sup>6</sup>). Enterprise-альтернатива — **Ceph RGW (LGPL)** с поддержкой Object Lock/PutObjectLegalHold и If-None-Match (обязательна сборка с патчем RHSA-2026:1536 для версионированных бакетов<sup>133</sup>). **RustFS (Apache-2.0)** достиг GA в сентябре 2026<sup>6</sup>, однако сторонний аудит pre-GA сборок фиксировал дефекты ETag-экранирования и падения кластера под 512 потоками<sup>136</sup> — допуск в prod WORM возможен только после прохождения полного CI conformance-теста. Обязательный **Startup Self-Test** в BlobStore при запуске выполняет двойной PutObject с If-None-Match: "\*" на служебный ключ и завершает процесс фатальной ошибкой, если второй запрос не вернул HTTP 412<sup>6</sup>.

**2. Сквозной контур загрузки (Stage → ClamAV → S3 CAS → Pin):** TUS resumable (8 MiB чанки, до 5 GiB) собирает поток в Sha256ContentStore::stage(). Далее ClamAvContentScanner передает поток в clamd \>= 1.5.5 (закрывает ZIP/PDF/PESpin CVE-2026-20337/20338/20339/20345 и гонку STATS<sup>137</sup>) через Unix-сокет командой zINSTREAM\0 чанками 64 KiB (\`uint32_be length \|

\| bytes, терминатор 0x00000000) \[cite: 138, 139, 140\]. Контейнеру clamdвыделяется 4 GiB RAM (базово ~1.2+ GiB, до ~2.4 GiB в пике приConcurrentDatabaseReload yes\[cite: 138, 141\]), включаютсяAlertEncryptedArchive yesиAlertEncryptedDoc yes\[cite: 139\]. ОтветINSTREAM size limit exceeded, таймаут или ERRORникогда не трактуются какclean\[cite: 137, 138, 139\]: файлы сверхStreamMaxLength(например, медиафайлы \>500 MiB) получаютscan_status = 'unscannable_size_limit'(fail-closed для автоматического скачивания без явной политики тенанта). ЗатемSegmentedSecretStreamCipher (ext-sodium crypto_secretstream_xchacha20poly1305) шифрует блоб случайным 32-байтным DEK, обернутым KEK(encryption_key_id) (dedup.scope = 'tenant', AAD = tenant_id \| \| blob_sha256 \| \| segment_index \| \| is_final) \[cite: 8, 142\]. BlobStore::commitStaged()пишет в S3 сIf-None-Match: "\*"\*\*строго внеDB::transaction()\*\* (ответ 412при CAS-дедупликации проверяется поHeadObjectи засчитывается идемпотентно \[cite: 7, 143\]), после чегоBlobPins::pin()выполняется в TX с порядком локовowner -\> blob\`.

**3. Математика seekable HTTP 206 Partial Content Range-чтения 4 MiB сегментов:** Для поддержки произвольных Range-запросов без дешифровки от байта 0 каждый 4 MiB сегмент открытого текста (P = 4,194,304 B) шифруется независимым состоянием secretstream (HEADERBYTES = 24 B, ABYTES = 17 B<sup>2</sup>) с привязкой segment_index в AAD (защита от перестановки и обрезки сегментов). Размер шифротекста полного сегмента составляет C = 24 + 4,194,304 + 17 = 4,194,345 B (+41 B = 0.000978% накладных расходов<sup>2</sup>). Для клиентского запроса Range: bytes=5000000-9000000 (длина 4,000,001 B) вычисляются seg_start = floor(5000000 / 4194304) = 1, seg_end = floor(9000000 / 4194304) = 2, диапазон чтения из S3 bytes=4194345-12583034 (8,388,690 B), после аутентифицированной дешифровки с проверкой AAD отбрасываются первые 5000000 % 4194304 = 805,696 B и клиенту отдаются ровно 4,000,001 B с кодом 206 Partial Content и заголовком Content-Range<sup>2</sup>.

**4. Zero-Leak доставка и готовый Nginx-конфиг location ^~ /\_internal_files/:** ContentDelivery::directUrl() жестко отвергает зашифрованные блобы (wrapped_dek !== null), полностью исключая presigned URL для приватных данных. Зашифрованные блобы выдаются только после онлайн-проверки ACL (Download bit + active_role_id) и scan_status = 'clean' через короткоживущий stream_grant (1..300s) и потоковую дешифровку EncryptedReadStream / StreamedResponse внутри ContextRequestBoundary::send(\$request, \$kernel) на выделенном FPM-пуле php8.6-fpm-stream (чтобы медленные клиенты не истощали основной API-пул<sup>92</sup>). Внутренний X-Accel-Redirect применяется для локальных/временных нешифрованных ассетов и превью с учетом двух критичных нюансов Nginx: директива add_header внутри location сбрасывает все add_header уровня server{} (до Nginx 1.29.3 с add_header_inherit merge<sup>146</sup>), а внешние прокси без proxy_ignore_headers X-Accel-Redirect позволяют атакующему обращаться к internal-локациям (Shopify HackerOne \#1027873<sup>148</sup>).

> Nginx
>
> \# ВНИМАНИЕ: во всех внешних/сторонних proxy_pass ОБЯЗАТЕЛЬНО:\
> \# proxy_ignore_headers X-Accel-Redirect X-Accel-Expires X-Accel-Limit-Rate X-Accel-Buffering;\
> \
> location ^~ /\_internal_files/ {\
> internal; \# Внешний запрос всегда получает 404\
> alias /var/lib/vaulter/delivery/; \# Строго с закрывающим слешем\
> \
> disable_symlinks on; \# Запрет симлинков на любом сегменте пути\
> if_modified_since off;\
> max_ranges 1; \# Поддержка 206 Partial Content с защитой от Range-DoS\
> sendfile on;\
> tcp_nopush on;\
> aio threads;\
> open_file_cache off; \# Исключаем раздачу удаленного/перезаписанного fd\
> \
> \# Дублируем все security-заголовки с always (вкл. 206, 404, 500)\
> add_header Cache-Control "private, no-store" always;\
> add_header Pragma "no-cache" always;\
> add_header X-Content-Type-Options "nosniff" always;\
> add_header Content-Security-Policy "default-src 'none'; sandbox" always;\
> add_header Referrer-Policy "no-referrer" always;\
> add_header Strict-Transport-Security "max-age=63072000; includeSubDomains" always;\
> }\
> \
> \# Выделенный FPM-пул потоковой дешифровки EncryptedReadStream / StreamedResponse\
> location ~ ^/api/v1/files/stream/ {\
> fastcgi_pass unix:/run/php/php8.6-fpm-stream.sock;\
> include fastcgi_params;\
> fastcgi_param SCRIPT_FILENAME \$document_root/index.php;\
> \
> fastcgi_buffering off; \# Обязательно вместе с X-Accel-Buffering: no\
> fastcgi_read_timeout 300s;\
> gzip off; \# Исключает буферизацию и BREACH на потоке\
> \
> add_header Cache-Control "private, no-store" always;\
> add_header X-Content-Type-Options "nosniff" always;\
> add_header Content-Security-Policy "default-src 'none'; sandbox" always;\
> }

**5. Ротация KEK и безопасный GC:** Ротация мастер-ключа (encryption_key_id) выполняется батчами по 500 строк (SELECT ... FROM files.v_blobs WHERE encryption_key_id = :old_kek ORDER BY id FOR UPDATE SKIP LOCKED): расшифровывается 32-байтный wrapped_dek, повторно оборачивается новым KEK с обновленным AAD (\`tenant_id \|

\| blob_id \| \| new_kek_id), буфер очищается через sodium_memzero(\$dek)и обновляются только метаданные в PG при нулевом S3-трафике. Сборщик мусора работает строго приGC_retention_hours \> PITR_window_hours + 48h(например,216hпри PITR168h) в три фазы: Фаза 1 (TX) переводит ref_count = 0, unpinned_at \< now() - interval '216 hours'и без активных hold вgc_state = 'deleting'; Фаза 2 (строго \*\*вне TX\*\*) удаляет объект в S3 (для WORM-блобов 402-ФЗ на S3 Object Lock DeleteObjectвернет403\[cite: 40\]) и подтверждает!exists(); Фаза 3 (TX) удаляет строку v_blobs WHERE id = :id AND gc_state = 'deleting' AND ref_count = 0\`.

## 8. Синхронизация Vaulter ↔ KnowKit RAG / OCR (v_outbox) с онлайн-перепроверкой ACL

Поскольку встроенный FTS vaulter-ai индексирует только paragraph/heading в vaulter/rich-text, мультиформатный поиск и RAG по PDF, DOCX, XLSX, сканам и таблицам Univer Sheets реализуются через event-driven пайплайн v_outbox → knowkit-worker → KnowKit (pgvector) с защитой от утечки данных через эмбеддинги и пост-фильтрацию (OWASP LLM08:2025<sup>10</sup>).

> Фрагмент кода
>
> flowchart LR\
> VTX\["Vaulter PG TX (Scan Clean / Snapshot / Move / Trash / Grant)"\] --\>\|"Same TX"\| OUT\["files.v_outbox"\]\
> OUT --\>\|"At-least-once consumer"\| KW\["knowkit-worker (Python + Docling MIT + Tesseract rus,eng)"\]\
> KW --\>\|"Service stream_grant \<=60s"\| DEC\["EncryptedReadStream (Decrypt 4 MiB)"\]\
> KW --\>\|"Sheets: read SQL"\| PROJ\["v_sheets_projection\_\*"\]\
> DEC --\> DOC\["Docling (Layout + TableFormer + OCR)"\]\
> DOC --\> CHUNK\["R0 / R1 / R2 Semantic Chunking + ancestor_scope_ids"\]\
> PROJ --\> CHUNK\
> CHUNK --\> PGV\["KnowKit pgvector \>=0.8.2 (HNSW + company_id RLS)"\]\
> \
> QUERY\["User or Agent Query (user_id, active_role_id)"\] --\> RET\["pgvector SET LOCAL hnsw.iterative_scan=relaxed_order"\]\
> PGV --\> RET\
> RET --\>\|"Oversampled candidates"\| DISC\["DiscloseEvidenceTool"\]\
> DISC --\>\|"Batch Live ACL Check (active_role_id + WAIT FOR LSN)"\| DRV\["FlexCrmVaulterPermissionDriver"\]\
> DRV --\>\|"Only View-authorized chunks"\| LLM\["Prompt and Citations (0% Leak Rate)"\]

Пайплайн строится на четырех обязательных правилах:

1.  **Локальный мультиформатный парсинг и OCR (Zero-AGPL):** knowkit-worker использует **IBM Docling (лицензия MIT, LF AI & Data, локальное исполнение без облачных вызовов)** с модулями распознавания структуры таблиц TableFormer (по данным профильных инженерных обзоров ~93.6% точности на сложных таблицах, ~1.3 с/стр. на цифровых PDF и ~8 с/стр. на OCR-сканах<sup>9</sup>) и Tesseract (rus,eng, mode=full_page только для страниц без текстового слоя<sup>151</sup>). Таблицы vaulter-sheets читаются напрямую из v_sheets_projection\_\* по актуальному build_id без конвертации в XLSX.

2.  **Предотвращение коллапса Recall в pgvector:** При стандартной пост-фильтрации HNSW (ef_search = 40) и селективности прав 10% выживают ~4 кандидата вместо 10<sup>10</sup>. Обязательна версия pgvector \>= 0.8.2 (закрывает CVE-2026-3172 — переполнение буфера при параллельной сборке HNSW<sup>10</sup>), company_id RLS + партиционирование/индексация по company_id<sup>153</sup> и транзакционный режим SET LOCAL hnsw.iterative_scan = 'relaxed_order'; SET LOCAL hnsw.max_scan_tuples = 20000; с грубым пре-фильтром по ancestor_scope_ids && :coarse_allowed_roots (или точным перебором при узком скоупе \<1% корпуса<sup>10</sup>).

3.  **Онлайн-перепроверка ACL и active_role_id в DiscloseEvidenceTool:** Ни один чанк не передается в LLM, трассировку или цитаты без batch-проверки node_id через FlexCrmVaulterPermissionDriver с учетом текущего **active_role_id** и WAIT FOR LSN (закрывает окно утечки после switch-role и отзыва гранта). Производные/кэшированные ответы, собранные из нескольких документов, видны только субъекту с доступом ко всем исходным документам<sup>10</sup>.

4.  **Мгновенная деиндексация и пересчет скоупов:** События vaulter.node.trashed и vaulter.node.purged немедленно удаляют чанки, эмбеддинги и кэшированные ответы всего поддерева<sup>10</sup>; события vaulter.node.moved и vaulter.inheritance.changed обновляют массив ancestor_scope_ids одним SQL UPDATE из files.v_node_ancestors WHERE crosses_boundary = FALSE.

## 9. Матрица разделения Upstream PRs в vaulter\* vs Host-реализация в apps/office-files

Разделение проведено строго по границе продуктовой нейтральности: универсальные SPI, багфиксы UUID/PHP 8.6 и инфраструктурные механизмы выносятся в upstream axiomasoft/vaulter\*, а доменная специфика FlexCRM (active_role_id, РФ-формы, 402-ФЗ, McpHub, Tariffler) локализуется в apps/office-files.

| **Компонент / Задача** | **Репозиторий Upstream PR (axiomasoft/vaulter\*)** | **Host-реализация в apps/office-files (FlexCRM Glue)** | **Фаза / Приоритет** |
|----|----|----|----|
| Совместимость PHP 8.6 и packman | Все 5 пакетов vaulter\*: расширение composer.json с \>=8.4 \<8.6 до \>=8.4 \<8.7 (PHP 8.6 GA 19.11.2026<sup>155</sup>); защита packman.schema.auto_load_migrations = false | Включение S21 CI-гейта, единый реестр миграций схемы files, "dont-discover": \["\*"\], вынос host-настроек в config/office-files.php (не ломая 11 закрытых ключей vaulter.php rejectUnknownKeys()) | **Phase 00** (блокер) |
| Фиксы UUID-ключей (VAULTER_HOST_KEYS=uuid) | vaulter-collaboration (8 файлов: StrictRoomSchema, CollaborationSchema, CollaborationHub, CommandJournal, RoomOwnership, CommandActor, HubCommandController, SQL docs); vaulter-sheets (8 файлов: SheetsSchema, 3 SQL-шаблона, 3 писателя без ?? 0, RunWorkbookCommand/RunWorkbookExchange без '0'/0); vaulter-editor-pro (ExchangeOperations.php:966-968) | Интеграционные тесты strict_profile = true на UUIDv7-тенантах (контроль отсутствия тихого даунгрейда на standard) | **Phase 00** (блокер) |
| Иерархический ACL и Closure Table (Q3.1) | vaulter: **PR-V1 (DENY) НЕ ВНОСИТЬ**; опциональный PR-V2 (NodeHierarchyIndex SPI + v_node_ancestors с crosses_boundary + deadlock-free хуки MoveNode/RestrictInheritance) | Миграция files.v_node_ancestors + ENABLE/FORCE RLS, ListAccessibleNodes (keyset + PG 19 WAIT FOR LSN), политика No access для закрытых подпапок | **Phase 05.1** |
| Перечисление субъектов и active_role_id | vaulter-azguard: SPI SubjectEnumerator + EnumeratingAzGuardPermissionDriver (убирает NonEnumeratingPermissionDriver и UnenumerableGrantSubjectException) | FlexCrmVaulterPermissionDriver, проекции files.ref_org\_{users,companies,departments} / ref_acc_roles (Relation::enforceMorphMap), files.crm_entity_acl_entries (crm_entity/vertical_object, WireClient jcs-sha256-v1:) | **Phase 05.1** |
| Мгновенная WS-ревокация и патч Hocuspocus v4 | vaulter-collaboration & vaulter-sheets: 4-вектор PermissionVersions, патч pending-сокетов Hocuspocus v4 Issue \#1168<sup>3</sup>, beforeHandleMessage O(1) guard, fenced onStoreDocument/CommitJournal (HTTP 409), коды 4001/4403/4409/4412 | Outbox-подписчики на switch-role, смену прав CRM-сделки, MoveNode, деактивацию пользователя; клиентский onClose (4403 без реконнекта); проверка \`TariffRestriction(vaulter.collab | vaulter.sheets, exemptsSuperAdmin: false)\` при выдаче WS JWT |
| DocumentTemplates + Zero-Royalty PDF | vaulter-editor-pro: SPI DocumentTemplateRenderer & DocumentPdfExporter, расширение ExchangeJobKind, опц. PR по проверке ContentProtectionPolicy для человеческого Edit | Таблицы files.doc_templates, doc_template_versions, doc_render_jobs (RLS + JCS), Track A (Typst PDF/A-2b + РФ-формы УПД/КС-2/КС-3/ЭП ГОСТ Р 7.0.97-2016), Track B (Node 26 Safe Declarative OOXML Merge + санитайзер + --network none LibreOffice \>=26.2.7), проверка vaulter.doc_templates_pdf | **Phase 05.3** |
| v_sheets_projection\_\* + Shift Gate + CWE-1236 | vaulter-sheets: Projection Builder (builds/heads atomic swap, sparse-sheet guard), pre-flight авто-сдвиг бесформульных CF-правил + 409 CF_SHIFT_GATE_CUSTOM_FORMULA для формульных CF, CSV CWE-1236 neutralizer, опц. IronCalc (MIT/Apache-2.0) | Интеграция MCP vaulter.read_sheet_range с v_sheets_projection\_\* + live ACL, подписка KnowKit на vaulter.sheets.projection_ready | **Phase 05.4** |
| Legal Hold (402-ФЗ ст. 29) и Crypto/Delivery | vaulter: SPI NodeDeletionGuard во всех 5 путях удаления (TrashNode, PurgeNode, DeleteDrive, PurgeDriveStepAction::finish, DeleteFileRevision) с HTTP 423; startup self-test S3 If-None-Match: "\*"; независимые 4 MiB сегменты для HTTP 206 Range | Таблица files.doc_legal_holds (без FK на v\_\*, триггер 402-ФЗ и иммутабельности), FlexCrmLegalHoldDeletionGuard, Nginx конфиг /\_internal_files/ + пул php8.6-fpm-stream, ротация KEK, SeaweedFS/Ceph RGW WORM, StorageGauge (storage.gb.max) | **Phase 05.5** |
| vaulter-ai + KnowKit RAG + MCP | vaulter-ai: добавление company_id/tenant_id в v_ai_dispatches, флаг отключения PHP LISTEN/NOTIFY SSE в пользу Redis Streams | 4 runtime-барьера VaulterPluginActivationGate, FlexCrmAiHostPolicy, v_ai_run_delegations \<= 900s, knowkit-worker (Docling MIT + Tesseract + pgvector \>=0.8.2 iterative_scan), DiscloseEvidenceTool live ACL re-check, 7 MCP-инструментов McpHub (search_nodes, read_document_excerpt, read_sheet_range, propose_document_edit, + 2-фазный ConfirmationGate TTL 5m на create_folder, update_node_grant, render_template) | **Phase 05.6** |

#### Источники

1.  FS-like permissions for files stored on oCIS - ownCloud Central, [<u>https://central.owncloud.org/t/fs-like-permissions-for-files-stored-on-ocis/62363</u>](https://central.owncloud.org/t/fs-like-permissions-for-files-stored-on-ocis/62363)

2.  [<u>unknown_url</u>](http://docs.google.com/unknown_url)

3.  [<u>https://github.com/ueberdosis/hocuspocus/issues/1168</u>](https://github.com/ueberdosis/hocuspocus/issues/1168)

4.  CVE-2026-55229: Gotenberg LibreOffice SSRF Vulnerability, [<u>https://www.sentinelone.com/vulnerability-database/cve-2026-55229/</u>](https://www.sentinelone.com/vulnerability-database/cve-2026-55229/)

5.  Security advisories - LibreOffice, [<u>https://www.libreoffice.org/security/</u>](https://www.libreoffice.org/security/)

6.  Choosing Self-Hosted Object Storage for the Lakehouse After MinIO, [<u>https://datalakehousehub.com/blog/self-hosted-object-storage-after-minio/</u>](https://datalakehousehub.com/blog/self-hosted-object-storage-after-minio/)

7.  Object storage requirements \| Exofind, [<u>https://exofind.dev/reference/object-storage/</u>](https://exofind.dev/reference/object-storage/)

8.  Encrypted streams and file encryption \| The Sodium crypto library, [<u>https://libsodium.gitbook.io/doc/secret-key_cryptography/secretstream</u>](https://libsodium.gitbook.io/doc/secret-key_cryptography/secretstream)

9.  docling-project/docling: Get your documents ready for gen AI - GitHub, [<u>https://github.com/docling-project/docling</u>](https://github.com/docling-project/docling)

10. Permission-Aware RAG for Sensitive Company Meetings - Acta Ai, [<u>https://acta.ai/blogs/permission-aware-rag-for-sensitive-meetings</u>](https://acta.ai/blogs/permission-aware-rag-for-sensitive-meetings)

11. Zanzibar: Google's Consistent, Global Authorization System - USENIX, [<u>https://www.usenix.org/conference/atc19/presentation/pang</u>](https://www.usenix.org/conference/atc19/presentation/pang)

12. Zanzibar: Google's Consistent, Global Authorization System \| USENIX, [<u>https://www.usenix.org/system/files/atc19-pang.pdf</u>](https://www.usenix.org/system/files/atc19-pang.pdf)

13. Manage folders with limited and expansive access \| Google Drive, [<u>https://developers.google.com/workspace/drive/api/guides/limited-expansive-access</u>](https://developers.google.com/workspace/drive/api/guides/limited-expansive-access)

14. Google Drive Permission Changes: A Guide - CloudM, [<u>https://www.cloudm.io/blog/google-drive-permission-changes</u>](https://www.cloudm.io/blog/google-drive-permission-changes)

15. Removing sharing permissions from subfolder to group, without, [<u>https://webapps.stackexchange.com/questions/173479/removing-sharing-permissions-from-subfolder-to-group-without-removing-them-from</u>](https://webapps.stackexchange.com/questions/173479/removing-sharing-permissions-from-subfolder-to-group-without-removing-them-from)

16. Google Drive Permission Changes: Migration Impact & Actions, [<u>https://support.cloudm.io/hc/en-us/articles/25266022012188-Google-Drive-Permission-Changes-Migration-Impact-Actions</u>](https://support.cloudm.io/hc/en-us/articles/25266022012188-Google-Drive-Permission-Changes-Migration-Impact-Actions)

17. Fine-Grained Authorisation Guide: Zanzibar, OpenFGA, SpiceDB, [<u>https://nhimg.org/zanzibar-rebac-implementation-guide</u>](https://nhimg.org/zanzibar-rebac-implementation-guide)

18. Add pagination and continuation-token support to ListObjects API, [<u>https://github.com/openfga/openfga/issues/2829/linked_closing_reference?reference_location=REPO_ISSUES_INDEX</u>](https://github.com/openfga/openfga/issues/2829/linked_closing_reference?reference_location=REPO_ISSUES_INDEX)

19. LookupResources performances SpiceDB \#spicedb - Authzed Linen, [<u>https://linen.authzed.com/t/18812850/lookupresources-performances</u>](https://linen.authzed.com/t/18812850/lookupresources-performances)

20. SpiceDB vs Auth0 FGA: Relationship-Based Authorization Compared, [<u>https://sph.sh/en/posts/spicedb-vs-auth0-fga/</u>](https://sph.sh/en/posts/spicedb-vs-auth0-fga/)

21. \[Bug\]: File and tag search slow if a lot of shares present · Issue \#35776, [<u>https://github.com/nextcloud/server/issues/35776</u>](https://github.com/nextcloud/server/issues/35776)

22. Infinite Scale Decomposed FS - ownCloud, [<u>https://owncloud.com/blogs/infinite-scale-decomposed-fs/</u>](https://owncloud.com/blogs/infinite-scale-decomposed-fs/)

23. "Normal" storage backend/driver · Issue \#7126 · owncloud/ocis, [<u>https://github.com/owncloud/ocis/issues/7126</u>](https://github.com/owncloud/ocis/issues/7126)

24. Huge load CPU with undergoing query · Issue \#170 · nextcloud/circles, [<u>https://github.com/nextcloud/circles/issues/170</u>](https://github.com/nextcloud/circles/issues/170)

25. Настройка прав доступа пользователей в Битрикс24 - интерволга, [<u>https://www.intervolga.ru/blog/bitrix24/nastroyka-prav-polzovateley-v-bitriks24/</u>](https://www.intervolga.ru/blog/bitrix24/nastroyka-prav-polzovateley-v-bitriks24/)

26. 6 ошибок миграции в Битрикс24 Диск, из-за которых портал, [<u>https://habr.com/ru/companies/otus/articles/1063768/</u>](https://habr.com/ru/companies/otus/articles/1063768/)

27. Где мои файлы? Разбираемся с Диском в Битрикс24, [<u>https://blog.sozdavatel.ru/course7/</u>](https://blog.sozdavatel.ru/course7/)

28. [<u>https://helpdesk.bitrix24.ru/open/1820477/</u>](https://helpdesk.bitrix24.ru/open/1820477/)

29. Grant the right level of access with teamspaces and groups - Notion, [<u>https://www.notion.com/help/guides/grant-access-teamspaces</u>](https://www.notion.com/help/guides/grant-access-teamspaces)

30. Notion workspaces on mobile \| Notion Help, [<u>https://www.notion.com/help/workspaces-on-mobile</u>](https://www.notion.com/help/workspaces-on-mobile)

31. The data model behind Notion's flexibility, [<u>https://www.notion.com/blog/data-model-behind-notion</u>](https://www.notion.com/blog/data-model-behind-notion)

32. WebSocket Authorisation, Origin Checks and Revocation, [<u>https://safeguard.sh/resources/blog/a-websocket-is-authorised-once-and-lives-for-hours</u>](https://safeguard.sh/resources/blog/a-websocket-is-authorised-once-and-lives-for-hours)

33. Realtime Token Expiry vs Explicit Revocation: Ending Fintech, [<u>https://dev.to/jaxmonroe3187/realtime-token-expiry-vs-explicit-revocation-ending-fintech-socket-access-30c3</u>](https://dev.to/jaxmonroe3187/realtime-token-expiry-vs-explicit-revocation-ending-fintech-socket-access-30c3)

34. Working with Amazon S3 WORM - Working with Amazon ... - Alfresco, [<u>https://docs.hyland.com/r/Alfresco/Alfresco-Governance-Services/23.4/Alfresco-Governance-Services/Using/Working-with-Amazon-S3-WORM</u>](https://docs.hyland.com/r/Alfresco/Alfresco-Governance-Services/23.4/Alfresco-Governance-Services/Using/Working-with-Amazon-S3-WORM)

35. Mastering Legal Hold in Microsoft Purview: What Every IT Admin, [<u>https://www.m365.fm/community/u/mirko-p/blog/mastering-legal-hold-in-microsoft-purview-what-every-it-admin-needs-to-know/</u>](https://www.m365.fm/community/u/mirko-p/blog/mastering-legal-hold-in-microsoft-purview-what-every-it-admin-needs-to-know/)

36. Retention Policy vs Retention Label vs Record in Purview, [<u>https://www.tiagoscarvalho.com/security-compliance/retention-policy-label-record-2026</u>](https://www.tiagoscarvalho.com/security-compliance/retention-policy-label-record-2026)

37. Feature: Transition all checksums to use SHA256 (#12432) - GitHub, [<u>https://github.com/paperless-ngx/paperless-ngx/actions/runs/23611321596</u>](https://github.com/paperless-ngx/paperless-ngx/actions/runs/23611321596)

38. Basic Usage - Paperless-ngx, [<u>https://docs.paperless-ngx.com/usage/</u>](https://docs.paperless-ngx.com/usage/)

39. S3 Object Lock: governance, compliance and legal hold, [<u>https://www.artesca.scality.com/en/glossary/s3-object-lock</u>](https://www.artesca.scality.com/en/glossary/s3-object-lock)

40. S3 Object Lock: governance vs compliance mode explained, [<u>https://safeguard.sh/resources/blog/s3-object-lock-governance-vs-compliance-mode</u>](https://safeguard.sh/resources/blog/s3-object-lock-governance-vs-compliance-mode)

41. Best Platforms for Immutable Audit Trails in 2026 - Pactvera, [<u>https://pactvera.com/best-platforms-for-immutable-audit-trails-in-2026/</u>](https://pactvera.com/best-platforms-for-immutable-audit-trails-in-2026/)

42. \[Feature Request\] Use sha256 instead of md5 for internal checksums, [<u>https://github.com/paperless-ngx/paperless-ngx/discussions/11350</u>](https://github.com/paperless-ngx/paperless-ngx/discussions/11350)

43. Hooks - Hocuspocus - Tiptap, [<u>https://tiptap.dev/docs/hocuspocus/server/hooks</u>](https://tiptap.dev/docs/hocuspocus/server/hooks)

44. hocuspocus/RELEASE_NOTES_V4.md at main - GitHub, [<u>https://github.com/ueberdosis/hocuspocus/blob/main/RELEASE_NOTES_V4.md</u>](https://github.com/ueberdosis/hocuspocus/blob/main/RELEASE_NOTES_V4.md)

45. Configure Hocuspocus Server \| Tiptap Collaboration Docs, [<u>https://tiptap.dev/docs/hocuspocus/server/configuration</u>](https://tiptap.dev/docs/hocuspocus/server/configuration)

46. Globally unique client id - Yjs Community, [<u>https://discuss.yjs.dev/t/globally-unique-client-id/312</u>](https://discuss.yjs.dev/t/globally-unique-client-id/312)

47. dream-num/univer: Build your own AI office with Univer Office SDK, [<u>https://github.com/dream-num/univer</u>](https://github.com/dream-num/univer)

48. univer/README.md at dev - dream-num - GitHub, [<u>https://github.com/dream-num/univer/blob/dev/README.md</u>](https://github.com/dream-num/univer/blob/dev/README.md)

49. Periodic reauthentication \#752 - ueberdosis/hocuspocus - GitHub, [<u>https://github.com/ueberdosis/hocuspocus/issues/752</u>](https://github.com/ueberdosis/hocuspocus/issues/752)

50. Release v0.6.4 · dream-num univer · Discussion \#4797 - GitHub, [<u>https://github.com/dream-num/univer/discussions/4797</u>](https://github.com/dream-num/univer/discussions/4797)

51. [<u>https://github.com/dream-num/univer/issues/4623</u>](https://github.com/dream-num/univer/issues/4623)

52. [<u>https://github.com/dream-num/univer/issues/1659</u>](https://github.com/dream-num/univer/issues/1659)

53. WebSocket Status Codes - Dash Cheat Sheets - Kapeli, [<u>https://kapeli.com/cheat_sheets/WebSocket_Status_Codes.docset/Contents/Resources/Documents/index</u>](https://kapeli.com/cheat_sheets/WebSocket_Status_Codes.docset/Contents/Resources/Documents/index)

54. Gotenberg vs WeasyPrint: a PDF API or a Python renderer?, [<u>https://pdf4.dev/blog/gotenberg-vs-weasyprint</u>](https://pdf4.dev/blog/gotenberg-vs-weasyprint)

55. I benchmarked 6 PDF engines — the fastest is not the one I'd pick, [<u>https://news.speedata.de/2026/02/10/typesetting-benchmark/</u>](https://news.speedata.de/2026/02/10/typesetting-benchmark/)

56. typst vs gotenberg - compare differences and reviews? - LibHunt, [<u>https://www.libhunt.com/compare-typst-vs-gotenberg?ref=compare</u>](https://www.libhunt.com/compare-typst-vs-gotenberg?ref=compare)

57. typst-compile(1) - Arch manual pages, [<u>https://man.archlinux.org/man/extra/typst/typst-compile.1.en</u>](https://man.archlinux.org/man/extra/typst/typst-compile.1.en)

58. speedata/typesetting-benchmark: Compare typesetting speed of sp, [<u>https://github.com/speedata/typesetting-benchmark</u>](https://github.com/speedata/typesetting-benchmark)

59. How to repeat the header (or a modified header) of a multi-page table?, [<u>https://forum.typst.app/t/how-to-repeat-the-header-or-a-modified-header-of-a-multi-page-table/5189</u>](https://forum.typst.app/t/how-to-repeat-the-header-or-a-modified-header-of-a-multi-page-table/5189)

60. Pandoc User's Guide, [<u>https://pandoc.org/demo/example2.html</u>](https://pandoc.org/demo/example2.html)

61. Typst documentation should mention Security Model - General, [<u>https://forum.typst.app/t/typst-documentation-should-mention-security-model/8521</u>](https://forum.typst.app/t/typst-documentation-should-mention-security-model/8521)

62. weasyprint Has Server-Side Request Forgery (SSRF) - GitHub, [<u>https://github.com/advisories/GHSA-jf6q-chmf-3h3v</u>](https://github.com/advisories/GHSA-jf6q-chmf-3h3v)

63. WeasyPrint has a Server-Side Request Forgery (SSRF) Protection, [<u>https://github.com/advisories/GHSA-983w-rhvv-gwmv</u>](https://github.com/advisories/GHSA-983w-rhvv-gwmv)

64. CVE-2026-49452: WeasyPrint SSRF Vulnerability - SentinelOne, [<u>https://www.sentinelone.com/vulnerability-database/cve-2026-49452/</u>](https://www.sentinelone.com/vulnerability-database/cve-2026-49452/)

65. HTML to PDF benchmark 2026: 3 engines timed - PDF4.dev, [<u>https://pdf4.dev/blog/html-to-pdf-benchmark-2026</u>](https://pdf4.dev/blog/html-to-pdf-benchmark-2026)

66. Gotenberg has a Server-Side Request Forgery (SSRF) Issue - GitHub, [<u>https://github.com/advisories/GHSA-rm4c-xj6x-49mw</u>](https://github.com/advisories/GHSA-rm4c-xj6x-49mw)

67. Gotenberg has a Server-Side Request Forgery (SSRF) Issue, [<u>https://advisories.gitlab.com/golang/github.com/gotenberg/gotenberg/v8/CVE-2026-42591/</u>](https://advisories.gitlab.com/golang/github.com/gotenberg/gotenberg/v8/CVE-2026-42591/)

68. NVD Vulnerability Search - NIST, [<u>https://nvd.nist.gov/vuln/search?resultType=records&cpeFilterMode=cpe&cpeName=cpe:2.3:a:thecodingmachine:gotenberg:7.6.0:\*:\*:\*:\*:\*:\*:\*</u>](https://nvd.nist.gov/vuln/search?resultType=records&cpeFilterMode=cpe&cpeName=cpe:2.3:a:thecodingmachine:gotenberg:7.6.0:*:*:*:*:*:*:*)

69. docx-templates - npm, [<u>https://www.npmjs.com/package/docx-templates</u>](https://www.npmjs.com/package/docx-templates)

70. Docxtemplater \| Word, PowerPoint, Excel generation using, [<u>https://docxtemplater.com/</u>](https://docxtemplater.com/)

71. 18: F.22. ltree — hierarchical tree-like data type - PostgreSQL, [<u>https://www.postgresql.org/docs/current/ltree.html</u>](https://www.postgresql.org/docs/current/ltree.html)

72. Storing Trees in SQL: Adjacency List vs ltree vs Closure Table, [<u>https://www.drawdb.app/blog/hierarchical-data-sql</u>](https://www.drawdb.app/blog/hierarchical-data-sql)

73. What is a GiST index in PostgreSQL and when should you use it?, [<u>https://mydba.dev/blog/postgres-gist-index-explained</u>](https://mydba.dev/blog/postgres-gist-index-explained)

74. Postgresql Ltree performance much worse with GisT index, [<u>https://stackoverflow.com/questions/76352277/postgresql-ltree-performance-much-worse-with-gist-index</u>](https://stackoverflow.com/questions/76352277/postgresql-ltree-performance-much-worse-with-gist-index)

75. PostgreSQL index bloat: detection and REINDEX CONCURRENTLY, [<u>https://www.netdata.cloud/guides/postgres/postgres-index-bloat/</u>](https://www.netdata.cloud/guides/postgres/postgres-index-bloat/)

76. [<u>https://www.postgresql.org/about/news/postgresql-19-released-3449/</u>](https://www.postgresql.org/about/news/postgresql-19-released-3449/)

77. ltree support is very incomplete · Issue \#3229 · transact-rs/sqlx, [<u>https://github.com/transact-rs/sqlx/issues/3229</u>](https://github.com/transact-rs/sqlx/issues/3229)

78. Fixing ltree syntax error in Postgres 15 - Casey Primozic, [<u>https://cprimozic.net/notes/posts/ltree-syntax-error/</u>](https://cprimozic.net/notes/posts/ltree-syntax-error/)

79. Does Postgres RLS actually ruin performance? Let's look at the data., [<u>https://dev.to/ashwin_sridhar_koto7/does-postgres-rls-actually-ruin-performance-lets-look-at-the-data-24jf</u>](https://dev.to/ashwin_sridhar_koto7/does-postgres-rls-actually-ruin-performance-lets-look-at-the-data-24jf)

80. Postgres RLS Performance: What Makes a Policy Slow - Keplaris, [<u>https://keplaris.com/blogs/postgres-rls-performance</u>](https://keplaris.com/blogs/postgres-rls-performance)

81. Postgres Row-Level Security: Policies, Pitfalls, Performance, [<u>https://rivestack.io/blog/postgresql-row-level-security</u>](https://rivestack.io/blog/postgresql-row-level-security)

82. PostgreSQL row level security: basics, bypasses and pitfalls, [<u>https://safeguard.sh/resources/blog/postgresql-row-level-security-basics-and-pitfalls</u>](https://safeguard.sh/resources/blog/postgresql-row-level-security-basics-and-pitfalls)

83. PostgreSQL 19 WAIT FOR LSN: read your own writes, tested, [<u>https://www.nihardaily.com/posts/postgresql-19-wait-for-lsn-read-your-own-writes-tested</u>](https://www.nihardaily.com/posts/postgresql-19-wait-for-lsn-read-your-own-writes-tested)

84. PostgreSQL 19 WAIT FOR LSN: Solving Read-Your-Writes, [<u>https://www.c-sharpcorner.com/article/postgresql-19-wait-for-lsn-solving-read-your-writes-consistency-in-net</u>](https://www.c-sharpcorner.com/article/postgresql-19-wait-for-lsn-solving-read-your-writes-consistency-in-net)

85. Documentation: 19: WAIT - PostgreSQL, [<u>https://www.postgresql.org/docs/current/sql-wait.html</u>](https://www.postgresql.org/docs/current/sql-wait.html)

86. Read your writes: WAIT FOR in PostgreSQL 19 - ClickHouse, [<u>https://clickhouse.com/blog/postgresql-19-wait-for-read-your-writes</u>](https://clickhouse.com/blog/postgresql-19-wait-for-read-your-writes)

87. RFC 6455: The WebSocket Protocol, [<u>https://www.rfc-editor.org/info/rfc6455/</u>](https://www.rfc-editor.org/info/rfc6455/)

88. v2 will not reauthenticate upon re-connect · Issue \#566 - GitHub, [<u>https://github.com/ueberdosis/hocuspocus/issues/566</u>](https://github.com/ueberdosis/hocuspocus/issues/566)

89. provider.destroy will reopen connection · Issue \#803 - GitHub, [<u>https://github.com/ueberdosis/hocuspocus/issues/803</u>](https://github.com/ueberdosis/hocuspocus/issues/803)

90. PgBouncer features, [<u>https://www.pgbouncer.org/features.html</u>](https://www.pgbouncer.org/features.html)

91. pgBouncer: Transaction vs Session Pooling - UpSystems.net, [<u>https://upsystems.net/blog/pgbouncer-transaction-vs-session-pooling</u>](https://upsystems.net/blog/pgbouncer-transaction-vs-session-pooling)

92. Do PHP-FPM workers proxy streams to the webserver? - Reddit, [<u>https://www.reddit.com/r/PHP/comments/16ohoeh/do_phpfpm_workers_proxy_streams_to_the_webserver/</u>](https://www.reddit.com/r/PHP/comments/16ohoeh/do_phpfpm_workers_proxy_streams_to_the_webserver/)

93. How I Solved Laravel Streaming Problems by Adding a Small Node, [<u>https://medium.com/@prabathabeysighe001/how-i-solved-laravel-streaming-problems-by-adding-a-small-node-js-microservice-b9a7885fcaf8</u>](https://medium.com/@prabathabeysighe001/how-i-solved-laravel-streaming-problems-by-adding-a-small-node-js-microservice-b9a7885fcaf8)

94. Why We Use Typst for PDF Generation - Uptrack, [<u>https://uptrack.app/blog/typst-for-pdf-generation</u>](https://uptrack.app/blog/typst-for-pdf-generation)

95. Оформление КС-2, КС-3 при выполнении монтажных работ, [<u>https://www.glavbukh.ru/hl/2056708-oformlenie-ks-2-ks-3-pri-vypolnenii-montajnyh-rabot</u>](https://www.glavbukh.ru/hl/2056708-oformlenie-ks-2-ks-3-pri-vypolnenii-montajnyh-rabot)

96. Визуализация электронной подписи с КриптоАРМ ГОСТ 3, [<u>https://cryptoarm.ru/news/electronic-signature-mark/</u>](https://cryptoarm.ru/news/electronic-signature-mark/)

97. 1.8 main, [<u>https://wiki.astralinux.ru/download/attachments/3276917/1.8-main-main.txt?version=1&modificationDate=1722874679113&api=v2</u>](https://wiki.astralinux.ru/download/attachments/3276917/1.8-main-main.txt?version=1&modificationDate=1722874679113&api=v2)

98. УПД с 2026 года: переход, формат, образец и применение, [<u>https://www.business.ru/article/5830-upd-s-2026-goda</u>](https://www.business.ru/article/5830-upd-s-2026-goda)

99. Форма УПД 2026: скачать бланк, образец заполнения, [<u>https://glavkniga.ru/situations/k511708</u>](https://glavkniga.ru/situations/k511708)

100. WeasyPrint vs Chrome PDF: Measured on Four Documents, [<u>https://renderscreenshot.com/compare/weasyprint-vs-chrome-pdf</u>](https://renderscreenshot.com/compare/weasyprint-vs-chrome-pdf)

101. Table - Typst Documentation, [<u>https://typst.app/docs/reference/model/table/</u>](https://typst.app/docs/reference/model/table/)

102. Is a typst file safe? \#2470 - GitHub, [<u>https://github.com/typst/typst/discussions/2470</u>](https://github.com/typst/typst/discussions/2470)

103. Access denied when importing files from a parent directory, even if, [<u>https://github.com/typst/typst/issues/1664</u>](https://github.com/typst/typst/issues/1664)

104. Gotenberg: Server-Side Request Forgery via Chromium URL, [<u>https://github.com/gotenberg/gotenberg/security/advisories/GHSA-chwh-f6gm-r836</u>](https://github.com/gotenberg/gotenberg/security/advisories/GHSA-chwh-f6gm-r836)

105. leandoc/docs/SPEC.md at main - abooodbah - GitHub, [<u>https://github.com/abooodbah/leandoc/blob/main/docs/SPEC.md</u>](https://github.com/abooodbah/leandoc/blob/main/docs/SPEC.md)

106. Wasmtime Vulnerabilities Enable Sandbox Escape and Host Denial, [<u>https://advisory.eventussecurity.com/advisory/wasmtime-vulnerabilities-enable-sandbox-escape-and-host-denial-of-service/</u>](https://advisory.eventussecurity.com/advisory/wasmtime-vulnerabilities-enable-sandbox-escape-and-host-denial-of-service/)

107. Hunting for SSRF Bugs in PDF Generators, [<u>https://www.blackhillsinfosec.com/hunting-for-ssrf-bugs-in-pdf-generators/</u>](https://www.blackhillsinfosec.com/hunting-for-ssrf-bugs-in-pdf-generators/)

108. CVE-2026-55073: WeasyPrint Path Traversal Vulnerability, [<u>https://www.sentinelone.com/vulnerability-database/cve-2026-55073/</u>](https://www.sentinelone.com/vulnerability-database/cve-2026-55073/)

109. Configuration \| Gotenberg, [<u>https://gotenberg.dev/docs/configuration</u>](https://gotenberg.dev/docs/configuration)

110. How does limit/release memory from Libreoffice programicly, [<u>https://ask.libreoffice.org/t/how-does-limit-release-memory-from-libreoffice-programicly-pyuno/119025</u>](https://ask.libreoffice.org/t/how-does-limit-release-memory-from-libreoffice-programicly-pyuno/119025)

111. Why do people say that Typst is much faster than LaTeX? - Reddit, [<u>https://www.reddit.com/r/typst/comments/1usemtp/why_do_people_say_that_typst_is_much_faster_than/</u>](https://www.reddit.com/r/typst/comments/1usemtp/why_do_people_say_that_typst_is_much_faster_than/)

112. Fullbleed vs WeasyPrint and Chromium: PDF comparison, [<u>https://www.fullbleed.dev/blog/fullbleed-weasyprint-chromium-pdf-comparison</u>](https://www.fullbleed.dev/blog/fullbleed-weasyprint-chromium-pdf-comparison)

113. SurfSense/docs/proposals/file-agent/04-runtime-and-packs.md at main, [<u>https://github.com/MODSetter/SurfSense/blob/main/docs/proposals/file-agent/04-runtime-and-packs.md</u>](https://github.com/MODSetter/SurfSense/blob/main/docs/proposals/file-agent/04-runtime-and-packs.md)

114. How Your Regular Microsoft Office File is Open to Manipulation, [<u>https://www.deepinstinct.com/blog/how-your-regular-microsoft-office-file-is-open-to-manipulation</u>](https://www.deepinstinct.com/blog/how-your-regular-microsoft-office-file-is-open-to-manipulation)

115. Подписание PDF со штампом «Подписано электронной подписью, [<u>https://ecp-shop.ru/wiki/primeneniya/pdf-signing/</u>](https://ecp-shop.ru/wiki/primeneniya/pdf-signing/)

116. How To Install LibreOffice on Fedora 45 - idroot, [<u>https://idroot.us/install-libreoffice-fedora-45/</u>](https://idroot.us/install-libreoffice-fedora-45/)

117. Cell Data Structure \| Univer Office SDK, [<u>https://docs.univer.ai/guides/sheets/model/cell-data</u>](https://docs.univer.ai/guides/sheets/model/cell-data)

118. IronCalc - Open-Source Spreadsheet Engine, [<u>https://www.ironcalc.com/</u>](https://www.ironcalc.com/)

119. IronCalc : Open Source Alternative to Microsoft Excel and Google, [<u>https://openalternative.co/ironcalc</u>](https://openalternative.co/ironcalc)

120. CWE-1236: Improper Neutralization of Formula Elements in a CSV File, [<u>https://cwe.mitre.org/data/definitions/1236.html</u>](https://cwe.mitre.org/data/definitions/1236.html)

121. CSV Injection Payload List - GitHub, [<u>https://github.com/payload-box/csv-injection-payload-list</u>](https://github.com/payload-box/csv-injection-payload-list)

122. ASVS 5.0 V1.2.10: Defend Against CSV Formula Injection, [<u>https://safeguard.sh/resources/blog/asvs-5-v1-2-10-csv-formula-injection</u>](https://safeguard.sh/resources/blog/asvs-5-v1-2-10-csv-formula-injection)

123. How to fix CWE-1236(Improper Neutralization of Formula Elements, [<u>https://community.veracode.com/s/question/0D53n0000844oN9CAI/how-to-fix-cwe1236improper-neutralization-of-formula-elements-in-a-csv-file-in-java-code</u>](https://community.veracode.com/s/question/0D53n0000844oN9CAI/how-to-fix-cwe1236improper-neutralization-of-formula-elements-in-a-csv-file-in-java-code)

124. CSV & Formula Injection Code Review Guide \| Secure Coding, [<u>https://www.codereviewlab.com/learning/csv-injection</u>](https://www.codereviewlab.com/learning/csv-injection)

125. Conditional Formatting - Univer Office SDK, [<u>https://docs.univer.ai/guides/sheets/features/conditional-formatting</u>](https://docs.univer.ai/guides/sheets/features/conditional-formatting)

126. Univer 电子表格条件格式内核解析：@univerjs/sheets-conditional, [<u>https://blog.csdn.net/gitblog_00277/article/details/165304944</u>](https://blog.csdn.net/gitblog_00277/article/details/165304944)

127. Статья 29. Хранение документов бухгалтерского учета, [<u>https://www.consultant.ru/document/cons_doc_LAW_122855/eb7eaf7415d317fa9daf978473137c9209c1e1d7/</u>](https://www.consultant.ru/document/cons_doc_LAW_122855/eb7eaf7415d317fa9daf978473137c9209c1e1d7/)

128. Статья 29. Хранение документов бухгалтерского учета - Гарант, [<u>https://base.garant.ru/70103036/7a69fb6632f5876efd3160114758a106/</u>](https://base.garant.ru/70103036/7a69fb6632f5876efd3160114758a106/)

129. Срок хранения бухгалтерских документов в организации 2026, [<u>https://www.naka.ru/statyi/srok-hraneniya-buhgalterskih-dokumentov-v-organizatsii/</u>](https://www.naka.ru/statyi/srok-hraneniya-buhgalterskih-dokumentov-v-organizatsii/)

130. Статья 29 закона О бухгалтерском учете № 402-ФЗ, [<u>https://sudact.ru/law/federalnyi-zakon-ot-06122011-n-402-fz-o/glava-4/statia-29/</u>](https://sudact.ru/law/federalnyi-zakon-ot-06122011-n-402-fz-o/glava-4/statia-29/)

131. Garage – An S3 object store so reliable you can run it outside, [<u>https://news.ycombinator.com/item?id=46326984</u>](https://news.ycombinator.com/item?id=46326984)

132. Releases · seaweedfs/seaweedfs - GitHub, [<u>https://github.com/seaweedfs/seaweedfs/releases</u>](https://github.com/seaweedfs/seaweedfs/releases)

133. Chapter 3. Ceph Object Gateway and the S3 API \| Developer Guide, [<u>https://docs.redhat.com/en/documentation/red_hat_ceph_storage/7/html/developer_guide/ceph-object-gateway-and-the-s3-api</u>](https://docs.redhat.com/en/documentation/red_hat_ceph_storage/7/html/developer_guide/ceph-object-gateway-and-the-s3-api)

134. Object Operations - Ceph Documentation, [<u>https://docs.ceph.com/en/latest/radosgw/s3/objectops/</u>](https://docs.ceph.com/en/latest/radosgw/s3/objectops/)

135. RHSA-2026:1536 - Security Advisory - Red Hat Customer Portal, [<u>https://access.redhat.com/errata/RHSA-2026:1536</u>](https://access.redhat.com/errata/RHSA-2026:1536)

136. RustFS Ring -5 Audit: Alpha Software, Production Dreams - Derails, [<u>https://derails.dev/blog/rustfs-audit-ring-5/</u>](https://derails.dev/blog/rustfs-audit-ring-5/)

137. ClamAV on Ubuntu: 12 Steps, 60 Min \[2026\] - shattered.io, [<u>https://shattered.io/clamav-ubuntu-clamd-freshclam-clamonacc-12-steps-2026/</u>](https://shattered.io/clamav-ubuntu-clamd-freshclam-clamonacc-12-steps-2026/)

138. HTTP Status Codes List: What Each Code Means - Revquix, [<u>https://www.revquix.com/tools/http-status-codes</u>](https://www.revquix.com/tools/http-status-codes)

139. Tuning PHP-FPM for Laravel: Workers, Memory, and Process, [<u>https://deploynix.io/blog/tuning-php-fpm-for-laravel-workers-memory-and-process-management</u>](https://deploynix.io/blog/tuning-php-fpm-for-laravel-workers-memory-and-process-management)

140. Module ngx_http_headers_module - nginx, [<u>https://nginx.org/en/docs/http/ngx_http_headers_module.html</u>](https://nginx.org/en/docs/http/ngx_http_headers_module.html)

141. nginx add_header: why your security headers vanish on errors, [<u>https://safeguard.sh/resources/blog/nginx-add-header-inheritance-and-always-gotcha</u>](https://safeguard.sh/resources/blog/nginx-add-header-inheritance-and-always-gotcha)

142. Shopify \| Report \#1027873 - Ability to potentially hit internal NGINX, [<u>https://hackerone.com/reports/1027873</u>](https://hackerone.com/reports/1027873)

143. Docling: An Efficient Open-Source Toolkit for AI-driven Document, [<u>https://arxiv.org/html/2501.17887v1</u>](https://arxiv.org/html/2501.17887v1)

144. Docling Is Quietly Changing How We Build AI Document Pipelines, [<u>https://medium.com/@sanikachavan1806/docling-is-quietly-changing-how-we-build-ai-document-pipelines-4ee9e6f57164</u>](https://medium.com/@sanikachavan1806/docling-is-quietly-changing-how-we-build-ai-document-pipelines-4ee9e6f57164)

145. Docling Python: A Practical Guide to Processing Files in 2026 - HAQQ, [<u>https://www.haqq.ai/blog/processing-files-with-docling</u>](https://www.haqq.ai/blog/processing-files-with-docling)

146. Hybrid Search Patterns with Postgres and pgvector - Crunchy Data, [<u>https://www.crunchydata.com/blog/hybrid-vector-search</u>](https://www.crunchydata.com/blog/hybrid-vector-search)

147. All You Need to Know about PGVector \| Part 3 — Metadata Filtering, [<u>https://medium.com/@aysebilgegunduz/all-you-need-to-know-about-pgvector-part-3-metadata-filtering-531725da83db</u>](https://medium.com/@aysebilgegunduz/all-you-need-to-know-about-pgvector-part-3-metadata-filtering-531725da83db)

148. Metadata Filtering in RAG Vector Search \| M. Hassan Ahmed, [<u>https://hassanahmed.net/blog/2026-09-01-metadata-filtering-rag-vector-search/</u>](https://hassanahmed.net/blog/2026-09-01-metadata-filtering-rag-vector-search/)

149. PHP 8.6 for Laravel and Filament apps: what to check before you, [<u>https://packstub.dev/guides/php-8-6-laravel-filament</u>](https://packstub.dev/guides/php-8-6-laravel-filament)
