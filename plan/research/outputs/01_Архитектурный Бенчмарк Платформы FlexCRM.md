# Инженерно-архитектурный бенчмарк и спецификация Фазы 2 для FlexCRM

Настоящая спецификация фиксирует эталонную декомпозицию доменов, аудит границ 5 макро-клеток, PostgreSQL 19 DDL универсальных ассоциаций, матрицу владения 5 сквозными слоями, протокол отраслевых вертикалей и AI-native/MCP-first контракт для прямого переноса в 01-SYSTEM-ARCHITECTURE.md, domains/02 и Phase 04. Для закрытых проприетарных систем (Bitrix24, amoCRM/Kommo, HubSpot, Salesforce) подтверждённые сведения из официальной документации, API и инженерных разборов маркированы как \[Факт\], а архитектурные реконструкции — как \[Вывод\].

По результатам технического аудита зафиксированного стека выявлены 4 несоответствия версий и регуляторных стандартов, подлежащих исправлению в спецификациях Фазы 2 до генерации кода. Во-первых, официальная таблица поддержки Laravel 13 изначально фиксировала диапазон PHP 8.3–8.5<sup>1</sup>, тогда как поддержка PHP 8.6 (релиз 19.11.2026) была добавлена только в Laravel 13.44 (25.11.2026, по данным Laravel News и релиз-обзоров сообщества)<sup>2</sup>; нижнюю границу в composer.json требуется поднять с ^13.8 до ^13.44, используя атрибут \#\[\NoDiscard\] (введён в PHP 8.5) и Pdo\Pgsql::ATTR_DISABLE_PREPARES вместо устаревших с PHP 8.5 констант PDO::PGSQL\_\*<sup>4</sup>. Во-вторых, официальные релизы спецификации MCP на ноябрь 2026 года включают пять версий: 2024-11-05, 2025-03-26, 2025-06-18, 2025-11-25 и полностью stateless-ревизию 2026-07-28 (SEP-2575 server/discover, SEP-2243 заголовки Mcp-Method/Mcp-Name, вынос Tasks в официальное расширение)<sup>7</sup>; дата 2026-03-26 в спецификации knowkit (mcp-bridge) соответствует уставу рабочей группы MCP Server Card<sup>11</sup> и ошибочным вторичным ссылкам на 2025-03-26<sup>12</sup>, поэтому в apps/ai-gateway требуется заложить согласование 2026-07-28 (primary stateless) с fallback на 2025-11-25<sup>10</sup>. В-третьих, PostgreSQL 19 поверх возможностей PG 18 (uuidv7(), AIO, Skip Scan, RETURNING OLD/NEW, temporal WITHOUT OVERLAPS) добавляет REPACK (CONCURRENTLY) (онлайн-реорганизация таблиц без блокировки чтений/записей), pg_plan_advice/pg_stash_advice, автоскейлинг AIO-воркеров, ускоренные проверки FK и параллельный autovacuum индексов<sup>14</sup> — эти механизмы напрямую закрывают риски MVCC-bloat в Outbox и crm_relations. В-четвёртых, по 152-ФЗ (с поправками 2025 года, Приказом РКН об обезличивании № 83110 от 31.07.2025 и 265-ФЗ от 26.07.2026) в профильной комплаенс-практике обратимая подстановка меток при сохранённой таблице соответствий (ai_pii_map) квалифицируется как псевдонимизация (данные остаются ПДн для оператора), а не обезличивание<sup>17</sup>; для трансграничной отправки контекстов в зарубежные LLM одной таблицы ai_pii_map недостаточно — необходима маршрутизация PII-контекстов через proxyma-core строго на локализованные в РФ LLM-провайдеры с договором поручения либо в on-prem agenthub<sup>19</sup>.

## 1. Сравнительная инженерная матрица 9 систем

Анализ охватывает 9 референсных платформ по 14 архитектурным осям (таблицы 1.1 и 1.2). Параллельная лицензионная и CVE-верификация подтвердила обоснованность Zero-AGPL/Zero-Royalty CI-запретов FlexCRM: minio/minio распространяется под GNU AGPLv3 (исходный репозиторий заархивирован 25.04.2026)<sup>22</sup>; dunglas/mercure Hub лицензирован под AGPL-3.0<sup>24</sup>; пакет xlsx на npm заморожен на версии 0.18.5 с неисправленными CVE-2023-30533 (Prototype Pollution) и CVE-2024-22363 (ReDoS)<sup>25</sup>; mammoth подвержен CVE-2025-11849 (Directory Traversal через r:link в .docx до 1.11.0) и pre-CVE DoS/Path Traversal уязвимостям 2026 года<sup>27</sup>; @univerjs-pro/\* требует коммерческой лицензии поверх Apache-2.0 OSS-ядра<sup>29</sup>; гео-датасеты OpenStreetMap под ODbL накладывают Share-Alike на производные БД, а публичный Nominatim запрещает коммерческий реселлинг и автодополнение<sup>31</sup>.

### Таблица 1.1. Сравнительная матрица: оси (a) Доменная декомпозиция — (g) Разведение активностей и процессов

| **Система** | **(a) Доменная декомпозиция** | **(b) Изоляция модулей и владение таблицами** | **(c) Расширяемость и вертикали** | **(d) Унификация связей (Associations/Relations)** | **(e) Разведение Timeline / Messenger / Comments / Audit** | **(f) Files/DMS vs Attachments** | **(g) Разведение CRM Activities / Tasks / Approvals / Workflows** |
|----|----|----|----|----|----|----|----|
| **Bitrix24** | \[Факт\] Единый PHP-монолит: CRM, Задачи, Диск, Мессенджер (im), Живая лента (socialnetwork), БП (bizproc), Сайты/Магазин (sale, iblock)<sup>34</sup>. | \[Факт\] Модули разнесены по каталогам, но работают в общей БД MySQL/MariaDB без границ владения; допускаются прямые JOIN и обход прав 'CHECK_PERMISSIONS' =\> 'N'<sup>35</sup>. \[Вывод\] Кросс-модульная связность блокирует независимые релизы. | \[Факт\] Смарт-процессы (SPA b_crm_dynamic_items\_{ID}), REST-маркетплейс, локальные D7-модули в /local/<sup>35</sup>. | \[Факт\] Разрозненные таблицы привязок (Binding\DealContactTable), строковые UF-ссылки и b_crm_timeline_bind<sup>39</sup>. \[Вывод\] Единого типизированного графа связей нет. | \[Факт\] Фрагментация: b_crm_timeline (CRM), b_im_message (чаты), b_sonet_log (лента), b_event_log (аудит 1–15 ГБ по оценке интеграторов)<sup>40</sup>. | \[Факт\] Общая b_file + слой Диска b_disk_object; прямое SQL-удаление из b_file ломает CRM и Диск, накапливаются орфаны<sup>42</sup>. | \[Факт\] 4 перекрывающиеся сущности: Дела CRM (b_crm_act), Задачи (tasks), Задания БП, Роботы стадий; гонки и потеря контекста между роботами и БП<sup>44</sup>. |
| **amoCRM / Kommo** | \[Факт\] Узкая sales-CRM: Сделки (Leads), Контакты, Компании, Задачи, Списки/Каталоги, Омниканальный инбокс, Salesbot<sup>47</sup>. | \[Факт\] Закрытый SaaS с аккаунтом на поддомене<sup>49</sup>. \[Вывод\] Плоская CRM-схема без офисных доменов и клеточной изоляции. | \[Факт\] Виджеты маркетплейса, API v4 (лимит 7 RPS, до 250 записей/запрос, до 10 списков, 100 вебхуков)<sup>47</sup>. Подключаемых вертикалей нет. | \[Факт\] Жёсткий граф Lead \<-\> Contact \<-\> Company \<-\> Catalog; пользовательских типизированных M2M-ролей нет<sup>47</sup>. | \[Факт\] Единая карточка-лента (Notes + Events + Chats API)<sup>47</sup>. Нет корпоративного мессенджера, новостной ленты и отдельного compliance-аудита. | \[Факт\] Файловые вложения в карточке/чате (триал 10 ГБ)<sup>49</sup>; нет иерархического DMS, версий, таблиц и коллаборативных документов. | \[Факт\] Простые задачи-напоминания + линейный Digital Pipeline / Salesbot; отсутствуют DAG, соисполнители, согласования и BPM<sup>47</sup>. |
| **Odoo** (v18–20) | \[Факт\] Модульный ERP/CRM-монолит (50+ приложений: CRM, Sales, Project, Documents, Accounting, Inventory) на едином ORM и PG<sup>52</sup>. | \[Факт\] Общая БД; \_inherit без \_name модифицирует чужие модели и таблицы in-place, разрушая Data Ownership<sup>54</sup>. | \[Факт\] Декларативные Python/XML-аддоны (\_\_manifest\_\_.py), Studio; мажорные апгрейды требуют OpenUpgrade pre/post-скриптов<sup>57</sup>. | \[Факт\] Стандартные Many2one / One2many / Many2many + полиморфный Reference и делегирование \_inherits (последнее не рекомендуется документацией)<sup>56</sup>. | \[Факт\] Миксин mail.thread сводит переписку, заметки, трекинг полей и подписки в единую разрастающуюся таблицу mail_message<sup>60</sup>. | \[Факт\] Единый ir.attachment (filestore + ссылки); модуль Documents добавляет теги/папки, но таблица ir.attachment тяжело кэшируется<sup>52</sup>. | \[Факт\] mail.activity.mixin (дела) отделён от project.task и Automated Actions; нет единого DAG/FSM-шасси<sup>60</sup>. |
| **Twenty** (v1–v2) | \[Факт\] API-first CRM (People, Companies, Opportunities, Notes, Tasks, Email/Calendar sync, Workflows) на NestJS + PG<sup>65</sup>. | \[Факт\] Схема core (fieldMetadata, core.workspace) + отдельная PG-схема workspace\_{uuid} на каждый воркспейс; разделения на сервисные клетки нет<sup>66</sup>. | \[Факт\] Runtime Custom Objects + динамическая сборка GraphQL/REST API + twenty-apps манифесты (defineWorkflow, defineAgent, defineSkill, defineApplicationRole)<sup>66</sup>. | \[Факт\] relation поля + opt-in morphRelation (core-team-issues#2808) + M2M; зафиксированы баги рассинхрона метаданных relation: null (#29367)<sup>71</sup>. | \[Факт\] Раздельные Notes, messageThread, calendarEventTarget, event-logs; нет корпоративного мессенджера и ленты компании<sup>65</sup>. | \[Факт\] Объект attachment + S3/local storage (лимит загрузки CLI 100 MiB); нет иерархического DMS, прав на папки и коллаборативных документов/таблиц<sup>68</sup>. | \[Факт\] Плоские Tasks + визуальные Workflows (триггеры привязаны к 1 объекту, нет глубоких кросс-объектных триггеров \#14217)<sup>65</sup>. Нет DAG и согласований. |
| **EspoCRM** (v8–v10) | \[Факт\] Metadata-driven PHP CRM (Account, Contact, Lead, Opportunity, Case, Email, Calendar, Tasks, Portal) без DMS и мессенджера<sup>76</sup>. | \[Факт\] Единая БД; декларативное расширение в custom/Espo/Modules/\* без monkey-patching ядра, но все модули живут в общей схеме<sup>76</sup>. | \[Факт\] JSON-метаданные (entityDefs, scopes, entityAcl) + EntityManager + Rebuild (Doctrine DBAL ALTER TABLE)<sup>76</sup>. | \[Факт\] Декларативные links в entityDefs (1:M, M:M, полиморфный Link-Parent) с физическими таблицами связей<sup>76</sup>. | \[Факт\] Stream поверх сущности Note (подписки, посты, аудит полей, письма); очистка аудита завязана на флаг Stream (#3176)<sup>78</sup>. Нет мессенджера и корп. ленты. | \[Факт\] Таблица attachment + сущность Document (подключается в Stream-посты); нет совместного редактирования, таблиц и иерархии ACL<sup>78</sup>. | \[Факт\] Базовые Tasks/Meetings/Calls; Workflows и полноценный BPMN 2.0 движок вынесены в платный Advanced Pack<sup>82</sup>. |
| **HubSpot** | \[Факт\] Модульная Customer Platform: Smart CRM + Marketing, Sales, Service, Content, Data, Revenue и Agent Hubs<sup>85</sup>. | \[Факт\] Закрытый SaaS с версионируемыми доменными API (2026-03, 2026-09)<sup>87</sup>. \[Вывод\] Внутренняя сервис-ориентированная декомпозиция. | \[Факт\] Custom Objects (только Enterprise: 10 типов, 1M записей в общем пуле), App Cards, mcp-server компонент (2026.09)<sup>89</sup>. | \[Факт\] Эталон Associations v4 / 2026-03: HUBSPOT_DEFINED и USER_DEFINED метки (single/paired inverseLabel, до 50/пару) + лимиты кардинальности<sup>87</sup>. | \[Факт\] Слой Engagements (Calls/Emails/Meetings/Notes/Tasks/Communications) + Timeline Events API + отдельный Audit Log<sup>93</sup>. Нет корп. мессенджера. | \[Факт\] Files API + строковые hs_attachment_ids (через ; в заметках)<sup>97</sup>; нет корп. DMS, таблиц и real-time соавторства. | \[Факт\] Engagements разделены по типам объектов; Workflows по хабам; нет DAG-задач, строительного/производственного контура и кворумных согласований<sup>94</sup>. |
| **Salesforce** | \[Факт\] Enterprise PaaS + Clouds (Sales, Service, Data 360, Experience, Agentforce 360) поверх Force.com<sup>99</sup>. | \[Факт\] Shared DB, Shared Schema (MT_Fields, MT_Data, MT_Indexes, MT_Clobs) с логической изоляцией OrgID и governor limits<sup>99</sup>. | \[Факт\] Custom Objects (\_\_c) + Second-Generation Managed Packages (2GP) с неймспейсами и Manageability Rules<sup>104</sup>. | \[Факт\] Lookup, Master-Detail, Junction Objects + полиморфные WhoId/WhatId (WhoId жёстко ограничен Lead/Contact)<sup>105</sup>. | \[Факт\] Chatter (FeedItem) + ActivityHistory + Field History / Audit; нет корпоративного мессенджера реального времени<sup>108</sup>. | \[Факт\] Эталон Salesforce Files: ContentDocument + ContentVersion + ContentDocumentLink (права \`V | C |
| **Linear / Plane** | \[Факт\] Трекер задач/проектов: Workspace -\> Team/Project -\> Work Item (Issue), Cycles, Modules, Initiatives, Views, Triage/Intake<sup>113</sup>. | \[Факт\] Plane: Django ASGI монолит + PG/Redis<sup>116</sup>. Linear: GraphQL API + локальный клиентский sync-движок<sup>117</sup>. | \[Факт\] Linear: GraphQL, Webhooks, OAuth Agents без кастомных объектов<sup>117</sup>. Plane: Work Item Types, Custom Properties, Custom Relations (Enterprise)<sup>120</sup>. | \[Факт\] IssueRelation: blocks/blocked_by, duplicate, relates_to; в Plane — FS/SS/FF зависимости + направленные inward/outward custom relations<sup>121</sup>. | \[Факт\] Комментарии + IssueHistory/IssueStateSpan (схлопывание правок первых 3 мин в Linear) + Inbox<sup>117</sup>. Нет CRM-таймлайна и корп. мессенджера. | \[Факт\] Защищённые auth-вложения + в Plane Wiki Pages (редактор блоков и Office-файлы)<sup>114</sup>. Нет CRM-связанного DMS. | \[Факт\] Эталон FSM: 5–6 системных групп статусов (\`triage |
| **Notion** | \[Факт\] Универсальный граф блоков: Pages, Collections (Databases), Views (Table/Board/Timeline/Calendar), Teamspaces<sup>127</sup>. | \[Факт\] Шардированный PG (32 хоста -\> 480 схем-шардов по workspace_id, транзитивная ко-локация с block) + Debezium/Hudi Data Lake<sup>127</sup>. | \[Факт\] Пользовательские базы данных, формулы, REST API, Notion Agents; нет компилируемых вертикальных модулей и строгих реляционных схем<sup>128</sup>. | \[Факт\] Массив content\[\] (рендер) отделён от parent (права) + Relation-свойства между коллекциями<sup>129</sup>. | \[Факт\] Комментарии на блоках + фоновые снапшоты версий и MessageStore<sup>129</sup>. Нет CRM-таймлайна, мессенджера и юридического аудита. | \[Факт\] Блочный документ как единая сущность + вложения; нет CAS/Legal Hold, DOCX-шаблонов договоров, Excel-ядра с формулами смет. | \[Факт\] Базы данных имитируют задачи/CRM без транзакционных FSM-инвариантов, строгих FK, кворумных согласований и финансовой точности<sup>128</sup>. |

### Таблица 1.2. Сравнительная матрица: оси (h) Кастомные поля — (n) Фатальный антипаттерн

| **Система** | **(h) Кастомные поля и Смарт-процессы** | **(i) Оргструктура / Холдинг** | **(j) Модель прав** | **(k) Тарифное гейтирование** | **(l) AI / MCP-нативность** | **(m) Главный паттерн для заимствования** | **(n) Главный фатальный антипаттерн** |
|----|----|----|----|----|----|----|----|
| **Bitrix24** | \[Факт\] UF-поля в b_uts\_\* / b_utm\_\* без автоиндексов; SPA генерируют физические b_crm_dynamic_items\_{ID}<sup>37</sup>. | \[Факт\] Иерархия отделов компании, но без нативного L2-холдинга с RLS-изоляцией юрлиц на уровне БД<sup>133</sup>. | \[Факт\] 4+ несовместимых контура: CRM-роли, TaskAccessController, права Диска по папкам/отделам, b_sonet_log_right; переключения активной роли нет<sup>135</sup>. | \[Факт\] Монолитные тарифы + подписка «BitrixGPT + Маркетплейс»; облачный лимит активных БП (до 10 на элемент CRM)<sup>45</sup>. | \[Факт\] CoPilot/Marta + MCP Server/Hub (2026); в коробке потолок 600 req/ч на всех; миграция от function calling к mcp-cli<sup>142</sup>. | Цельная среда «CRM + Цифровой офис» + вынос инструментов в динамический per-user MCP-каталог (mcp-cli)<sup>144</sup>. | Неиндексируемые EAV b_uts\_\*/b_utm\_\* + 4 несовместимых ACL-движка + синхронные OnAfter\* и конфликтующие роботы/БП без Outbox<sup>39</sup>. |
| **amoCRM / Kommo** | \[Факт\] Кастомные поля custom_fields_values (до 40 при complex add), до 50 воронок, до 10 списков; смарт-процессов нет<sup>49</sup>. | \[Факт\] Плоские группы пользователей; иерархии холдинга/филиалов нет<sup>147</sup>. | \[Факт\] Цветовая матрица (Нет / Свои / Группа / Все) + права на этапы воронки + скрытие полей по этапам; переключения роли нет<sup>147</sup>. | \[Факт\] Квоты на сиденье (Base: 2500 сделок, 12500 контактов/компаний с 01.06.2026); превышение блокирует доступ к новым сделкам<sup>150</sup>. | \[Факт\] Встроенный AI-агент чатов (до 100 источников; с 01.06.2026 отключён на новом Base) и сторонние MCP-обёртки поверх API v4 (лимит 7 RPS)<sup>49</sup>. | Низкое трение карточки-таймлайна с омниканальной перепиской и обязательными полями на смену стадии<sup>47</sup>. | Отсутствие Цифрового офиса, жёсткий лимит 7 RPS с баном IP (403) и жёсткая блокировка операций при превышении квоты записей<sup>49</sup>. |
| **Odoo** (v18–20) | \[Факт\] Физические колонки PG через Python ORM / Studio; рассинхрон кода и схемы вызывает краш RPC<sup>54</sup>. | \[Факт\] Multi-company (company_id, \_check_company_auto, межкомпанейские потоки в v20), но без ltree RLS на уровне PG<sup>53</sup>. | \[Факт\] ir.model.access (CRUD по группам) + ir.rule (глобальные правила пересекаются через AND, оборачивают ORM-запросы дополнительными фильтрами/JOIN); частый обход через sudo()<sup>62</sup>. | \[Факт\] Community vs Enterprise + оплата за пользователя + IAP-кредиты для всех AI-функций (v20)<sup>53</sup>. | \[Факт\] Odoo 20: AI Agents + ai.skill + нативный ai_mcp (read-only по умолчанию; по обзору интегратора Much Consulting, запись работает без HITL и без audit log)<sup>53</sup>. | Сквозная цепочка CRM -\> КП/Sales -\> Проекты -\> Документы и декларативное расширение возможностей сущностей<sup>53</sup>. | ORM monkey-patching (\_inherit in-place), ломающий Data Ownership, порождающий кризисы OpenUpgrade и деградацию SQL-планов ir.rule<sup>56</sup>. |
| **Twenty** (v1–v2) | \[Факт\] Физические таблицы и колонки в workspace\_{uuid} из fieldMetadata с DDL-блокировкой при апгрейде; 20+ типов полей<sup>66</sup>. | \[Факт\] Один воркспейс без холдинговой иерархии ltree и без переключения активной роли<sup>66</sup>. | \[Факт\] Роли с каскадом All Objects -\> Object -\> Field + Row-Level Permissions (Organization plan) + отдельные роли для API Keys и AI Agents<sup>159</sup>. | \[Факт\] Pro vs Organization (кастомные роли и RLS в Cloud только на Organization; AI-роли на любом плане)<sup>158</sup>. | \[Факт\] Нативный managed MCP Server (OAuth, read/write, кастомные объекты) + встроенные AI Agents с собственными ролями<sup>159</sup>. | Чистая метамодель Objects/Fields/Relations + явное назначение отдельных ролей AI-агентам и API-ключам<sup>66</sup>. | Schema-per-workspace в одной БД (деградация catcache при 1000–2000 схемах<sup>161</sup>) и хрупкость динамических workspace-миграций<sup>66</sup>. |
| **EspoCRM** (v8–v10) | \[Факт\] Физические колонки/таблицы через JSON entityDefs + Rebuild (Doctrine DBAL ALTER TABLE, риск лимита строки 8126 Б и блокировок)<sup>77</sup>. | \[Факт\] Команды (Teams) + Порталы; нет дерева холдинга и L1/L2 мультиарендности (автор прямо не рекомендует shared-DB multi-tenancy)<sup>77</sup>. | \[Факт\] Roles + Teams + Field/Link-Level Security (entityAcl: \`forbidden | internal | onlyAdmin | readOnly | nonAdminReadOnly\`); переключения роли нет<sup>78</sup>. |
| **HubSpot** | \[Факт\] До 1000 custom properties/объект (до 3000 за доплату); Custom Objects только Enterprise (10 типов / 1M записей в пуле)<sup>89</sup>. | \[Факт\] Multi-account management (до 30 порталов в Enterprise) + Teams; единой БД-иерархии холдинга нет<sup>86</sup>. | \[Факт\] Seat-based (Core / Sales / Service / View-Only) + объектные/командные права + флаг Sensitive Data<sup>169</sup>. | \[Факт\] Эталон ортогональных хабов (Sales/Service/Marketing/Data/Revenue) + платные Limit Increase + HubSpot Credits (\$0.01/кредит)<sup>85</sup>. | \[Факт\] Remote MCP (GA 04.2026, OAuth 2.1 PKCE) + Developer MCP + Breeze; нет delete, запись до 10 шт. в Claude, Sensitive Data блокирует всю историю активностей<sup>96</sup>. | Модель Labeled Associations (paired labels + cardinality limits) + ортогональное тарифное гейтирование по хабам<sup>85</sup>. | Жёсткий потолок кастомных объектов/ассоциаций (batch read режет 500 assoc/ID без пагинации), отсутствие delete и слепота MCP при Sensitive Data<sup>89</sup>. |
| **Salesforce** | \[Факт\] Метаданные MT_Fields + пивот-индексы MT_Indexes и MT_Clobs (по архитектурному разбору cirra.ai, ~500 flex-колонок Value0..Value500 в MT_Data)<sup>99</sup>. | \[Факт\] Role Hierarchy + Enterprise Territory Management + Multi-Org стратегии<sup>174</sup>. | \[Факт\] Многослойная: OWD + Profiles + Permission Sets + Sharing Rules (\*Share таблицы) + Restriction Rules<sup>174</sup>. | \[Факт\] Лицензии Clouds + Edition limits + Agentforce Flex Credits (€500 / 100k, 20 кредитов/действие)<sup>101</sup>. | \[Факт\] Agentforce (Atlas ReAct loop) + Trust Layer; потолки (20–100 агентов, 10–15 субагентов, память 6 ходов), выполнение под Agent User<sup>101</sup>. | Неймспейсы 2GP Managed Packages + трёхуровневый DMS (ContentDocument/Version/Link с Inferred ACL) + Restriction Rules<sup>104</sup>. | Data Skew (\>10k дочерних записей -\> UNABLE_TO_LOCK_ROW и пересчёт \*Share) + коллизия ReAct-цикла с синхронными governor limits<sup>111</sup>. |
| **Linear / Plane** | \[Факт\] Plane: типизированные custom properties на Work Item Type (вкл. Formula); Linear: Labels/Templates без кастомных объектов<sup>113</sup>. | \[Факт\] Workspace -\> Teams (в Linear есть Private Sub-teams с режимами \`Restricted | Private\`); юрлиц/холдинга нет<sup>180</sup>. | \[Факт\] Workspace Owner/Admin/Member/Guest + приватность Project/Team<sup>180</sup>. | \[Факт\] Free / Pro / Business / Enterprise (Timeline Dependencies и Custom Relations в Plane — Pro/Enterprise)<sup>121</sup>. | \[Факт\] Linear MCP (mcp.linear.app/mcp, OAuth 2.1, права пользователя) + Triage Intelligence; Plane AI + Agents/MCP (у CE 404 на v2 relations \#185)<sup>114</sup>. | Семантические группы FSM-статусов (\`triage |
| **Notion** | \[Факт\] Динамические свойства JSON-подобного block.properties без строгих БД-ограничений и типов FK<sup>128</sup>. | \[Факт\] Workspace -\> Teamspaces -\> вложенные Pages; нет юрлиц, филиалов и динамического переключения ролей<sup>130</sup>. | \[Факт\] Наследование вверх по дереву parent до корня воркспейса; расчёт ACL требует обхода предков (высокая стоимость на масштабе)<sup>129</sup>. | \[Факт\] Free / Plus / Business / Enterprise (Enterprise — SSO, аудит, расширенные права Teamspaces)<sup>132</sup>. | \[Факт\] Hosted Streamable HTTP MCP (mcp.notion.com/mcp) + Notion Agents; по аудиту AccuroAI — полные права OAuth-пользователя, риск LLM01:2025, нет read-only режима<sup>132</sup>. | Мультипредставления (Saved Views: Table/Board/Timeline/Calendar) поверх одной коллекции + стабильный UUID каждого блока<sup>128</sup>. | Вычисление прав обходом дерева предков на лету (таймауты на аналитике/AI) + отсутствие транзакционных FSM/ACID-инвариантов учёта<sup>128</sup>. |

## 2. Каталог Топ-15 архитектурных антипаттернов конкурентов и жёсткие контрмеры FlexCRM

Таблица 2.1 фиксирует 16 подтверждённых системных отказов конкурентов на масштабе 100k–10M строк и 50+ модулей с привязкой к конкретным инвариантам, пакетам и автоматическим CI-гейтам FlexCRM.

| **№** | **Антипаттерн** | **Конкурент** | **Механизм отказа на масштабе (100k–10M строк, 50+ модулей)** | **Конкретный инвариант / пакет / CI-гейт FlexCRM** |
|----|----|----|----|----|
| 1 | **EAV-таблицы пользовательских полей без автоиндексов и implicit LIKE / SELECT \*** | Bitrix24 (b_uts\_\*, b_utm\_\*, D7 ORM)<sup>39</sup> | По инженерному разбору OTUS, уже на 50k сделок фильтрация по UF\_\* вызывает type = ALL (full table scan), implicit SELECT \* принудительно джойнит b_uts\_\*, страница из 50 сделок порождает 200–300 SQL-запросов, а фильтр без = генерирует LIKE (в 3–5× медленнее)<sup>39</sup>. | Строгая типизация базовых и вертикальных колонок в PG 19 + JSONB с GIN (jsonb_path_ops) (в 2–3× компактнее jsonb_ops и быстрее на @\> по бенчмаркам PG 18.6 и 100k-тесту<sup>187</sup>) + expression B-tree индексы для горячих кастомных полей; запрет implicit query builder / N+1 через Larastan (noImplicitQueryBuilderCall)<sup>189</sup> и ShipMonk<sup>190</sup>. |
| 2 | **ORM monkey-patching (\_inherit in-place)** | Odoo<sup>54</sup> | Несколько модулей инжектируют колонки, NOT NULL и переопределения методов в одну таблицу (res_partner, product_product); при обновлении возникает рассинхрон кода и БД, коллизия миграций и блокирующий OpenUpgrade с ручными pre-migrate.py<sup>54</sup>. | Абсолютный запрет мутации таблиц чужих модулей и клеток; 1 модуль = 1 изолированная схема/префикс (vert\_\<slug\>); связь с ядром строго через crm_relations и ExtensionRef; контроль через Deptrac (0 baseline) + packman.schema.auto_load_migrations = false. |
| 3 | **Дублирование «Дела CRM ≠ Задачи ≠ Задания БП» и перегрузка полиморфных Task/Event** | Bitrix24 (b_crm_act vs tasks vs БП), Salesforce (WhoId/WhatId)<sup>44</sup> | Пользователь получает 3 несинхронизированных списка рабочих действий; искажается учёт KPI и загрузки; WhoId в Salesforce жёстко ограничен Lead/Contact и не масштабируется на кастомные объекты<sup>107</sup>. | Жёсткое 7-сущностное разведение (Раздел 5): crm_activities (внешние касания) ≠ tsk_tasks (внутреннее исполнение, DAG \`FS |
| 4 | **Фрагментация чатов, комментариев карточки и новостной ленты** | Bitrix24 (b_im_message vs b_crm_timeline vs b_sonet_log), Odoo (mail_message)<sup>40</sup> | В Bitrix24 b_im_message (\>2 ГБ) и b_crm_timeline разъезжаются, контекст сделки теряется в личных чатах<sup>191</sup>; в Odoo обратная крайность — разрастание mail_message (\>1M строк) замедляет списки до 30+ сек (по данным ECOSIRE)<sup>62</sup>. | Канонический Universal Glue (Раздел 4): строгое разведение crm.crm_timeline (только TimelineWriter), comms.msg_entity_channels (Chatom Entity Spaces), social.sck_posts (SocKit + requires_ack) и audit.sys_audit_log. |
| 5 | **Зоопарк несовместимых движков прав доступа** | Bitrix24 (CRM ≠ Задачи ≠ Диск ≠ Лента), Notion (обход дерева предков на лету)<sup>130</sup> | Администратор настраивает права в 4 разных контурах; смена отдела/роли требует пересчёта b_sonet_log_right (INNER JOIN b_user_access)<sup>192</sup>; в Notion обход предков на сотнях миллиардов блоков вызывает таймауты в аналитике и AI<sup>130</sup>. | Единое ядро AzGuard 2.0 (7 табл.) + динамические роли в БД с переключением активной роли (active_role_id) + L2 ltree (gist_ltree_ops(siglen=100) — ускорение \>10× на практических тестах<sup>193</sup>) + PG 19 FORCE ROW LEVEL SECURITY + Outbox ACL-проекция в office-files/comms-social; запрет corex-access. |
| 6 | **Синхронное исполнение автоматизации и I/O внутри HTTP-транзакции** | Bitrix24 (Роботы, OnAfterCrmDealUpdate), Salesforce (Apex ReAct 100 SOQL / 150 DML)<sup>39</sup> | Пакетное обновление 100 сделок запускает обработчики 100 раз синхронно, забивая пул PHP-FPM (max_children reached, 502/504)<sup>36</sup>; в Salesforce ReAct-цикл выбивает System.LimitException: Too many SOQL queries: 101<sup>111</sup>. | Инвариант шасси: **0 сетевого и файлового I/O внутри DB::transaction()**; WireClient::refuseInsideTransaction() бросает исключение в runtime; все фоновые реакции, роботы и SLA идут через Transactional Outbox + FencedConsumer и WakeupDriver. |
| 7 | **Data Skew, каскадные пересчёты таблиц шаринга и тяжёлые ir.rule** | Salesforce (AccountShare/OpportunityShare \>10k), Odoo (ir.rule)<sup>62</sup> | При \>10k дочерних записей на 1 Account или Owner в Salesforce DML блокирует родителя (UNABLE_TO_LOCK_ROW) и запускает долгий пересчёт \*Share<sup>179</sup>; в Odoo наслоение ir.rule и multi-company фильтров меняет SQL-планы PG<sup>62</sup>. | Отказ от материализованных per-record \*Share-таблиц на CRM-сущностях: изоляция по company_id в PG 19 RLS через лидирующую колонку индекса (Index Cond: 0.014–0.018 ms на равенстве, 0.047–0.049 ms на = ANY при COUNT по бенчмарку Keplaris на PG 18.7, 1M строк<sup>196</sup>); 0 неявных блокировок родителя; стабилизация планов через pg_plan_advice PG 19<sup>16</sup>. |
| 8 | **Дублирование бинарных файлов и ломка ссылочной целостности хранилища** | Bitrix24 (b_file vs b_disk_object), EspoCRM (attachment vs Document)<sup>42</sup> | Файлы дублируются между чатами, письмами и диском; в Bitrix24 прямое удаление из b_file рушит CRM и Диск, а орфаны раздувают /upload/ и БД на десятки ГБ<sup>36</sup>. | Единый CAS-слой Vaulter (apps/office-files, Zero-AGPL S3 с If-None-Match: "\*", ext-sodium 4 MiB, ClamAV \>=1.5.5, Legal Hold); chatom_attachments хранит только pointer (v_blob_id, v_node_id), промоушен на диск выполняется без копирования байтов. |
| 9 | **Смешение системного аудита, бизнес-таймлайна и логов процессов** | Bitrix24 (b_event_log 1–15 ГБ, b_bp_tracking), EspoCRM (Note Stream = аудит)<sup>36</sup> | Логи вытесняют горячие данные из InnoDB buffer pool (hit rate \< 99%), очистка таблиц уничтожает комплаенс-аудит или историю сделок<sup>36</sup>; в EspoCRM отключение Stream меняет политику очистки аудита<sup>81</sup>. | Строгое разделение схем и retention: audit.sys_audit_log (append-only, bigserial seq, timestamptz(6), BRIN pages_per_range=32 — 232 KiB против 214 MiB B-tree на 10M строк, ~945× компактнее по бенчмарку PG 18.6<sup>187</sup>, без UPDATE/DELETE для \*\_runtime) vs crm.crm_timeline. |
| 10 | **Жёсткая привязка к Лидам или отсутствие разделения Заявка / Сделка** | Bitrix24 (Лид vs Сделка vs SPA), amoCRM/Kommo (всё = Lead/Deal)<sup>34</sup> | Некоммерческие обращения, внутренние заявки (стройка/АХО) и спам засоряют воронку продаж, искажают конверсию и плодят костыльные воронки<sup>197</sup>. | crm_requests (универсальный triage-инбокс заявок) всегда существует отдельно от crm_deals; crm_leads присутствует в схеме БД всегда, но управляется флагом crm.lead_mode = false по умолчанию (без миграции схемы при активации). |
| 11 | **Runtime-DDL миграции и schema-per-workspace catalog bloat** | EspoCRM (Rebuild DBAL ALTER TABLE), Twenty (workspace\_{uuid} схемы в одной БД)<sup>66</sup> | ALTER TABLE в EspoCRM берёт ACCESS EXCLUSIVE lock, падает на ColumnDiff DBAL и упирается в лимит строки MySQL 8126 Б<sup>79</sup>; schema-per-tenant в одной БД деградирует PG catcache уже на 1,000–2,000 схемах (по оценке Buengener Software)<sup>161</sup>, а обрыв init оставляет пустую core-схему<sup>68</sup>. | 2-уровневая мультиарендность: L1 = физическая БД acc\_\<hex\> на аккаунт (tenant-postgres, 0 catcache bloat между клиентами), L2 = ltree внутри БД; 0 runtime ALTER TABLE от действий админа тенанта (кастомные поля = типизированный JSONB, смарт-процессы = office_ops.sp_records). |
| 12 | **Обход и деградация PostgreSQL RLS на масштабе** | Кастомные SaaS на PostgreSQL + PgBouncer (бенчмарк Keplaris PG 18.7, 1M строк; гайд Buengener Software)<sup>161</sup> | Подключение под owner/superuser молча обходит RLS; SET вместо SET LOCAL в transaction pooling вызывает **Session Pollution** (утечку тенанта); unwrapped VOLATILE PL/pgSQL даёт 531.0 ms против 17.2 ms на whale-тенанте (~31×); IN (34.8 ms) и EXISTS (128.2 ms) в RLS проигрывают = ANY(ARRAY(...)) (0.049 ms) в 710–2616×; non-leakproof lower(email) срывается в Seq Scan (96.9 ms vs 0.010 ms); индекс без лидирующего tenant_id замедляет top-20 с 0.018 ms до 5.353 ms (~297×)<sup>161</sup>. | ENABLE + FORCE ROW LEVEL SECURITY на всех L2-таблицах; strict non-superuser \*\_runtime роли; SET LOCAL / set_config(..., true) строго внутри BEGIN...COMMIT; лидирующая колонка company_id во всех индексах; InitPlan (SELECT ...) и = ANY(...) без IN/EXISTS; преднормализованные stored-колонки вместо lower() в WHERE; Pdo\Pgsql::ATTR_DISABLE_PREPARES =\> true и 0 pg_advisory_lock (шов PgBouncer). |
| 13 | **Неатомарный Dual-Write и гонки Outbox-диспетчера** | Bitrix24 (отсутствие Outbox), наивные PG-очереди с FOR UPDATE SKIP LOCKED<sup>145</sup> | Сбой между сменой статуса и отправкой события ломает SLA<sup>145</sup>; удержание транзакции на время HTTP I/O замораживает xmin и раздувает MVCC-bloat, а публикация после COMMIT без fencing token порождает дубли<sup>199</sup>. | Transactional Outbox в локальной TX + цикл claim (increment lease_version) -\> COMMIT -\> WireClient (RFC 8785 JCS jcs-sha256-v1:) -\> fenced finalize; FencedConsumer (MAX_ATTEMPTS = 12, out_of_order_deferrals, Equal Jitter); DELETE доставленных строк + PG 19 REPACK (CONCURRENTLY)<sup>16</sup>. |
| 14 | **Агенты/кроны на пользовательских хитах и разрозненные per-module cron** | Bitrix24 (b_agent на хитах), Odoo (перекрывающиеся cron-воркеры)<sup>36</sup> | Выполнение агентов на пользовательских хитах сжигает PHP-FPM воркеры и ведёт к лавине 502; десятки модульных кронов конкурируют за коннекты БД и не имеют единого мониторинга лага<sup>36</sup>. | Единый **WakeupDriver** (0 per-module cron, CI-запрет независимых schedule-задач в модулях); выделенные CLI-воркеры с SIGTERM graceful drain; все SLA/RRULE/sweep таймеры регистрируются как wakeup-задания. |
| 15 | **«Прикрученный сбоку» AI/Copilot: Tool Hell, Confused Deputy и 152-ФЗ** | Bitrix24 (Marta -\> Tool Hell), Salesforce (Agent User), Odoo 20 (ai_mcp), HubSpot/Notion MCP<sup>53</sup> | Статический каталог всех инструментов заливает контекст LLM и раскрывает недоступные операции<sup>144</sup>; сервисный Agent User порождает Confused Deputy<sup>177</sup>; запись без HITL/аудита ломает данные<sup>53</sup>; утечка/передача ПДн в зарубежные LLM грозит штрафами по КоАП ст. 13.11 (3–15 млн ₽, повторно 1–3% выручки, не менее 20 млн ₽ — по комплаенс-разбору 152-ФЗ)<sup>19</sup>. | Единый OperationInvoker (REST OpenAPI 3.1 == MCP); динамическая выдача инструментов строго по Dual-Narrowing; 2-фазный ConfirmationGate (agentools\*); ai_pii_map + RU-маршрутизация LLM в proxyma-core; обязательная запись agent_id + actor_identity_id в audit.sys_audit_log. |
| 16 | **Авто-слияние контактов и UNIQUE-ловушка на телефонах/ИНН** | Типовые CRM-интеграции и наивные дедупликаторы | Автоматическое слияние по номеру колл-центра или общему ИНН филиалов склеивает разные контрагенты и рушит юридическую атрибуцию договоров; жёсткий UNIQUE блокирует ввод филиалов или общих корпоративных телефонов. | Carry-Forward H1–H4: кросс-БД ключ строго identity_id; **абсолютный запрет авто-слияния по телефону/email** (только candidate suggestions + ручное подтверждение); phone, inn(12), kpp(9), ogrn(15) явно **БЕЗ UNIQUE** (только не-уникальные B-tree/pg_trgm индексы); 0 /register внутри CRM (D40). |

## 3. Критический аудит 5 макро-клеток FlexCRM и эталонная Context Map

Стресс-тест 5-клеточной топологии (apps/control-plane, apps/crm-core, apps/office-files, apps/comms-social, apps/ai-gateway) выявил 7 критических точек риска. Наиболее острый количественный риск — межклеточный Wire RPC fan-out при проверке прав сущностей из apps/office-files и apps/comms-social. Ниже приведена \[Аналитическая модель\] (не продакшен-замер FlexCRM) при допущениях intra-VPC Wire RPC (PHP-FPM + Nginx + PG 19 RLS + RFC 8785 JCS/HMAC): P50 = 4.5 ms, P95 = 12.0 ms, P99 = 28.0 ms, маржинальная стоимость 1 сущности в batch-запросе = 0.15 ms, локальная PG 19 ACL-проекция = 0.8 ms база + 0.02 ms/строку (базовый индексный lookup откалиброван к бенчмарку Keplaris на PG 18.7 RLS ~0.015 ms<sup>196</sup>).

| **Сценарий проверки прав для N сущностей (office-files / comms-social к crm-core)** | **N+1 Sync Wire RPC P95 (ms)** | **Batch 1-RPC (authorize-batch) P95 (ms)** | **Local Outbox ACL Projection (PG 19) P95 (ms)** |
|----|----|----|----|
| N = 1 (открытие 1 документа или канала) | 12.0 | 12.15 | 0.82 |
| N = 10 (виджет карточки) | 120.0 | 13.50 | 1.00 |
| N = 50 (листинг папки Vaulter / инбокс Chatom) | 600.0 | 19.50 | 1.80 |
| N = 200 (массовая выборка / поиск) | 2400.0 | 42.00 | 4.80 |

В той же аналитической модели для синхронной цепочки из k межклеточных Wire-хопов при доступности каждой клетки 99.95% составная доступность деградирует как 0.9995^k: 1 хоп = 99.9500% (262.8 мин/год, P99 ~28 ms), 2 хопа = 99.9000% (525.5 мин/год, P99 ~56 ms), 3 хопа = 99.8501% (788.0 мин/год, P99 ~84 ms), 4 хопа = 99.8001% (1050.4 мин/год, P99 ~112 ms). Отсюда фиксируется жёсткий инвариант: **максимальная глубина синхронного Wire-вызова в MVP — не более 2 хопов (k \<= 2)**, а все списочные чтения в office-files и comms-social работают исключительно по локальной Outbox ACL-проекции с контролем active_role_epoch.

### Эталонная Context Map (Upstream / Downstream, Wire RPC и Outbox-потоки)

> Фрагмент кода
>
> flowchart TB\
> EXT\["External Clients - REST OpenAPI 3.1 / MCP Stateless 2026-07-28 / flex1.ru"\]\
> \
> subgraph CP\["apps/control-plane - Central DB flexcrm_control"\]\
> CP_PROV\["Provisioning + GlobalIdentity (identity_id)"\]\
> CP_TAR\["Entitlements (Tariffler 29 tbl) + SaasBilling (Billium 152 tbl)"\]\
> CP_AI\["AiMetering (Controllm 15-state ledger)"\]\
> end\
> \
> subgraph TDB\["Dedicated Tenant DB acc_hex - L1 Isolation / PG 19 FORCE RLS L2 company_id"\]\
> subgraph CORE\["apps/crm-core - 4-Layer Clean Architecture"\]\
> L0\["Layer 0 Foundation: OrgStructure (org ltree) + AccessControl (access AzGuard 2.0)"\]\
> L1\["Layer 1 Work and CRM: Crm (crm) + Tasks (tasks) + Calendar and DynamicProcesses (office_ops)"\]\
> L2\["Layer 2 Extensions: TenantCommerce (commerce Commerz) + Attendance (office_ops TK RF T-13)"\]\
> L3\["Layer 3 Isolated Verticals: VerticalHost / Construction (vert_construction)"\]\
> L3 --\>\|"Contracts Ports Only (RelationRegistryPort, AuthzPort)"\| L1\
> L3 --\>\|"Contracts Ports Only"\| L0\
> L2 --\>\|"DealQuoteAnchorPort / OrgTreePort"\| L1\
> L2 --\>\|"OrgTreePort / AuthzPort"\| L0\
> L1 --\>\|"OrgTreePort / AuthzPort"\| L0\
> end\
> \
> subgraph FILES\["apps/office-files - Schema files + S3 CAS + Node 26 Sidecars"\]\
> F_VAULT\["DocumentVault (Vaulter + ext-sodium + ClamAV + Legal Hold)"\]\
> F_COLLAB\["OfficeCollab (Hocuspocus v4/Yjs) + Spreadsheets (Univer OSS 1.5.2) + DOCX CLI"\]\
> F_ACL\["Local ACL Projection (files.v_entity_acl_cache)"\]\
> end\
> \
> subgraph COMMS\["apps/comms-social - Schemas comms, social, audit + Reverb WS"\]\
> M_CHAT\["Messenger + EntityDiscussions (Chatom 1.0 RC)"\]\
> M_FEED\["CompanyFeed (CompanyFeedStorePort via SocKit or Chatom fallback)"\]\
> M_AUD\["EventsAudit (audit.sys_audit_log BRIN) + Notifications"\]\
> M_ACL\["Local ACL Projection (comms.msg_entity_acl_projection)"\]\
> end\
> \
> subgraph AIGW\["apps/ai-gateway - Schema ai + Sidecars"\]\
> A_HUB\["McpHub (KnowKit mcp-bridge) + AgentRuntime (Agentools ConfirmationGate)"\]\
> A_RAG\["KnowledgeRag (pgvector ACL-prefilter + Docling/Tesseract)"\]\
> A_BRIDGE\["OfficeAiBridge (vaulter-ai stateless proposals)"\]\
> A_EGRESS\["ExternalEgress (Proxyma GCRA/SSRF/152-FZ) + Rust agenthub (bwrap + SmetaValidator 421pr)"\]\
> end\
> end\
> \
> EXT --\>\|"HTTPS REST / OpenAPI 3.1"\| CORE\
> EXT --\>\|"MCP Streamable HTTP OAuth 2.1"\| A_HUB\
> EXT --\>\|"Provisioning Trigger / CLI provision-sim"\| CP_PROV\
> \
> CP_TAR --\>\|"Outbox Push: Signed EntitlementSnapshot (Redis 7 + tenant_binding)"\| CORE\
> CP_TAR --\>\|"Outbox Push: Signed EntitlementSnapshot"\| FILES\
> CP_TAR --\>\|"Outbox Push: Signed EntitlementSnapshot"\| COMMS\
> CP_TAR --\>\|"Outbox Push: Signed EntitlementSnapshot"\| A_HUB\
> \
> A_HUB --\>\|"Wire RPC (1 hop, OperationInvoker + Dual-Narrowing)"\| CORE\
> A_BRIDGE --\>\|"Wire RPC: GetDocumentReadSnapshot / ApplyDocumentProposal"\| F_VAULT\
> A_HUB --\>\|"Wire RPC: Joint Claim Batch Token Reserve"\| CP_AI\
> \
> F_VAULT --\>\|"Wire RPC (Write/Stale-Epoch Only): authorize-batch"\| L0\
> M_CHAT --\>\|"Wire RPC (Write/Stale-Epoch Only): authorize-batch"\| L0\
> M_CHAT --\>\|"Wire RPC: CreateUploadSession / BindBlobPointer"\| F_VAULT\
> \
> CORE --\>\|"Outbox + FencedConsumer: entity_acl_changed, record_deleted"\| F_ACL\
> CORE --\>\|"Outbox + FencedConsumer: entity_acl_changed, entity_events"\| M_ACL\
> CORE --\>\|"Outbox + FencedConsumer: audit_event_emitted"\| M_AUD\
> CORE --\>\|"Outbox + FencedConsumer: rag_document_upserted, smeta_validation_requested"\| A_RAG\
> CORE --\>\|"Outbox + FencedConsumer: smeta_validation_requested (async 0 3-hop chain)"\| A_EGRESS\
> A_EGRESS --\>\|"Outbox + FencedConsumer: smeta_validation_completed"\| L3\
> FILES --\>\|"Outbox + FencedConsumer: doc_version_published, audit_event_emitted"\| A_RAG\
> FILES --\>\|"Outbox + FencedConsumer: audit_event_emitted"\| M_AUD\
> COMMS --\>\|"Outbox + FencedConsumer: message_pinned_to_timeline"\| L1\
> A_HUB --\>\|"Outbox + FencedConsumer: ai_tool_audit_event"\| M_AUD

### Таблица 3.1. Выявленные дефекты границ 5 макро-клеток и обязательные корректировки

| **Дефект / Риск границы** | **Затронутые клетки и модули** | **Механизм отказа при масштабе** | **Жёсткая корректировка архитектуры и CI-контроль** |
|----|----|----|----|
| **1. Риск «мини-монолита» и циклов внутри apps/crm-core** | Crm, Tasks, DynamicProcesses, Calendar, Attendance, TenantCommerce, OrgStructure, AccessControl, VerticalHost | Прямые импорты моделей Crm \<-\> Tasks \<-\> TenantCommerce создают циклический граф, ломают отключаемость модулей по Tariffler и воспроизводят монолит Bitrix24/Odoo. | 4-слойная иерархия внутриклеточных зависимостей (L3 Verticals -\> L2 Extensions -\> L1 Work/CRM -\> L0 Org/Access); между модулями одного слоя (Crm, Tasks, DynamicProcesses) — **0 прямых импортов**, взаимодействие строго через Contracts (EntityRef, RelationRegistryPort, EntityExistencePort, TimelineWriterPort) и локальные доменные события. CI-гейт: вертикальный и горизонтальный Deptrac (0 baseline). |
| **2. N+1 Wire RPC fan-out при проверке прав из office-files и comms-social** | apps/office-files, apps/comms-social -\> apps/crm-core (AccessControl) | Проверка прав на 50 документов/каналов отдельными Wire RPC даёт P95 ~600 ms (2400 ms на 200), истощает пул PHP-FPM crm-core и снижает доступность. | Read-листинги работают строго по локальным таблицам-проекциям (files.v_entity_acl_cache, comms.msg_entity_acl_projection, P95 ~1.8 ms на 50 строк), обновляемым через Outbox + FencedConsumer. Write-действия и устаревший active_role_epoch вызывают POST /internal/wire/v1/access/authorize-batch (1 RPC до 200 EntityRef, P95 ~19.5 ms). **0 кросс-схемных SQL JOIN в access.\***: роли files_runtime и comms_runtime лишены USAGE на схему access. |
| **3. Размытая граница vaulter-ai между office-files и ai-gateway** | apps/office-files (Vaulter, Hocuspocus, Univer) \<-\> apps/ai-gateway (OfficeAiBridge) | Прямое чтение S3 или запись в files.v\_\* со стороны ai-gateway обходят ext-sodium шифрование, Legal Hold, Yjs CRDT-консистентность и границы владения. | apps/office-files — единственный владелец S3 CAS, расшифровки, Hocuspocus Yjs и Univer. apps/ai-gateway запрашивает GetDocumentReadSnapshot (1 Wire-хоп), формирует DocumentEditProposal с base_doc_version и после ConfirmationGate отправляет идемпотентную Wire-команду ApplyDocumentProposal в apps/office-files. |
| **4. 3-хоповая синхронная цепочка при валидации смет 421/пр** | apps/crm-core (vert_construction) -\> apps/ai-gateway (agenthub) -\> apps/office-files (Vaulter) | Синхронная проверка XML-сметы .gge через 3 клетки держит HTTP-воркер открытым, пробивает лимит k \<= 2 и снижает доступность до 99.85%. | Перевести валидацию смет 421/пр в асинхронный Outbox-цикл (202 Accepted + construction.smeta_validation_requested -\> agenthub забирает срез файла 1 хопом из office-files, прогоняет SmetaValidator в bwrap -\> возвращает событие construction.smeta_validation_completed в vert_construction). |
| **5. Захват владения сущностями со стороны commerz\* (113 таблиц)** | apps/crm-core: Crm \<-\> TenantCommerce (commerz\* schema_scope=tenant) | Дублирование клиентской базы и заказов commerz\* с crm_companies/crm_deals порождает рассинхрон (как b_sale_order vs b_crm_deal в Bitrix24). | Crm — единственный Source of Truth по crm_companies, crm_contacts, crm_deals. TenantCommerce (commerce.\*) владеет каталогом, прайсами и B2bQuotes, хранит только слабую ссылку crm_deal_id + связь primary_quote в crm_relations. Сумма сделки обновляется событием commerce.quote_accepted в bigint (минорные единицы). |
| **6. Синхронное бутылочное горлышко к apps/control-plane (Tariffler / Controllm)** | 4 data-plane клетки -\> apps/control-plane | Синхронный опрос flexcrm_control на каждый HTTP-запрос превращает Control Plane в SPOF и удваивает латентность. | apps/control-plane пушит подписанный EntitlementSnapshot (plan, app:\*, addon:\*, квоты A–D, version) в Redis 7 + fallback-кэш в public.tenant_binding. Токены класса C/D (controllm) списываются батчевым pre-allocation (Joint Claim в proxyma-core с асинхронным reconcile). |
| **7. Риск нестабильности sockit\* (pre-1.0 alpha)** | apps/comms-social (CompanyFeed) | Ломающие изменения sockit\* до 1.0 сорвут стабилизацию OpenAPI 3.1 контрактов MVP. | Закрыть sockit\* интерфейсом CompanyFeedStorePort в modules/CompanyFeed с готовым fallback-адаптером на chatom (announcement-каналы + собственная таблица social.feed_acknowledgments для requires_ack). В OpenAPI 3.1 публикуются только DTO CompanyFeed. |

## 4. Каноническая модель 5 сквозных «клеевых» примитивов (The Universal Glue Pattern)

Жёсткое разведение 5 слоёв устраняет конфликт Bitrix24, Odoo и EspoCRM между бизнес-лентой сущности, чатами, корпоративными новостями, юридическим аудитом и файлами.

### Таблица 4.1. Матрица владения 5 сквозных примитивов

| **Слой** | **PG-схема и канонические таблицы** | **Source of Truth (Клетка / Модуль)** | **Write Path (Единственный канал записи)** | **Read Path** | **ACL Source** | **Retention / GDPR / 152-ФЗ** | **Запрещённые прямые записи** |
|----|----|----|----|----|----|----|----|
| **1. CRM Timeline** | crm.crm_timeline + crm.crm_timeline_targets | apps/crm-core / Crm | Строго через сервис **TimelineWriter** (внутренний вызов в crm-core или Outbox-потребитель для событий из office-files, comms-social, vert\_\*). | Композитный индекс (company_id, target_type, target_id, occurred_at DESC, id DESC); мультитаргетинг (1 звонок отображается в Контакте, Компании и Сделке). | Наследуется от ACL целевой сущности target_ref (AzGuard + PG 19 RLS company_id). | Бизнес-retention по политике тенанта; по 152-ФЗ удаление субъекта затирает PII-фрагменты payload с сохранением факта события (tombstone). | Запрещена прямая запись из Tasks, TenantCommerce, Verticals, Chatom, Vaulter минуя TimelineWriter; запрещено писать сырые чат-реплики и системные GET/auth-логи. |
| **2. Entity Discussions** | comms.msg_entity_channels поверх Chatom Entity Spaces (36 табл.) | apps/comms-social / EntityDiscussions | OperationInvoker -\> Chatom API (POST /messages, треды, реакции, @mentions) + real-time push через laravel/reverb (за интерфейсом ChatEventWakeup). | Чтение канала по (company_id, entity_type, entity_id) с cursor-пагинацией по UUIDv7. | Локальная проекция comms.msg_entity_acl_projection (Outbox из AzGuard); на запись и при смене active_role_epoch — authorize-batch в crm-core. | Retention переписки по политике тенанта; по 152-ФЗ — редакция PII-тела сообщения с сохранением структуры треда. | Запрещена автозапись каждого чат-сообщения в crm_timeline (только сводка/pin по явному действию); запрещено хранение бинарных вложений внутри comms (только pointer на Vaulter). |
| **3. Company Feed** | social.sck_posts + social.feed_acknowledgments (requires_ack) | apps/comms-social / CompanyFeed (CompanyFeedStorePort) | OperationInvoker -\> CompanyFeed (таргетинг на ltree-ветку org.org_units, компанию, роль или список identity_id; флаг requires_ack). | Выборка по пересечению активного ltree-пути пользователя, company_id и active_role_id. | AzGuard (feed.publish, feed.read) + скоупинг по ltree оргструктуры. | Хранение квитанций feed_acknowledgments (identity_id, acked_at, post_version_hash) 3–5 лет (трудовой/регламентный комплаенс). | Запрещено смешивать новостную ленту с crm_timeline и EntityDiscussions; запрещена правка requires_ack поста без инкремента версии и сохранения истории подтверждений. |
| **4. System Audit Log** | audit.sys_audit_log (append-only, bigserial seq, timestamptz(6), BRIN pages_per_range = 32) | apps/comms-social / EventsAudit | Асинхронный Outbox-приёмник от всех 5 клеток + локальный append внутри comms-social. Роль audit_writer имеет строго **INSERT**, 0 UPDATE/DELETE. | Диапазонное чтение по created_at через BRIN (232 KiB на 10M строк против 214 MiB B-tree — ~945× компактнее по бенчмарку PG 18.6<sup>187</sup>) + фильтры company_id, actor_identity_id, agent_id, entity_ref. | Строго привилегированное право audit.read в AzGuard (отдельно от CRM-ролей) + RLS company_id. | WORM-неизменяемость (Legal Hold); ротация только месячным партиционированием (DROP PARTITION после архивации в WORM S3); 152-ФЗ: в payload только diff-ключи и хэши, 0 секретов и открытых полных ПДн. | **Абсолютный запрет UPDATE/DELETE** для всех \*\_runtime ролей (PG GRANT + триггер RAISE EXCEPTION); запрещено использовать sys_audit_log как UI-таймлайн карточки CRM. |
| **5. Files & Documents** | files.v\_\* (74 табл. Vaulter + host doc\_\*) + files.v_drives (personal \| company \| crm_entity \| vertical_object) vs comms.chatom_attachments | apps/office-files / DocumentVault | 2-шаговый upload через apps/office-files -\> ClamAV \>=1.5.5 -\> ext-sodium 4 MiB chunk encryption -\> Zero-AGPL S3 (If-None-Match: "\*") -\> запись v_node/v_blob. chatom_attachments хранит **только pointer (v_blob_id, v_node_id)**. | Метаданные из files.v\_\*, потоковая расшифровка в office-files, коллаборация в Hocuspocus v4/Yjs (strict_profile) и Univer OSS 1.5.2. | Иерархический ACL папок v_drives (компания / отдел ltree / роль / персоны / personal) + для crm_entity/vertical_object режим Inferred (паттерн Salesforce ContentDocumentLink<sup>109</sup>) по v_entity_acl_cache. | Legal Hold (физический запрет purge в S3 и БД), версионирование, крипто-шреддинг при GDPR/152-ФЗ удалении ключа или блоба при refcount = 0. | Запрещена прямая запись в S3 из любых клеток кроме apps/office-files; запрещено копирование байтов в chatom (Promote-to-Drive создаёт только v_node на существующий v_blob_id); запрещён обход ClamAV. |

### Сквозной поток через 5 клеток и 5 клеевых примитивов

> Фрагмент кода
>
> sequenceDiagram\
> autonumber\
> participant API as Client / MCP\
> participant CRM as crm-core: Crm, Tasks, Proc\
> participant COM as crm-core: TenantCommerce\
> participant VERT as crm-core: vert_construction\
> participant FILES as office-files: Vaulter\
> participant CHAT as comms-social: Chatom and Audit\
> \
> API-\>\>CRM: POST /crm/requests (create inbound request)\
> CRM-\>\>CRM: TX: insert crm_requests + TimelineWriter + Outbox(request.created, audit)\
> CRM--\>\>CHAT: Outbox to audit.sys_audit_log (append seq)\
> \
> API-\>\>CRM: POST /crm/requests/{id}/convert-to-deal\
> CRM-\>\>CRM: TX: StateMachine::fire(converted) + create crm_deals + crm_relations(origin_request) + TimelineWriter + Outbox\
> CRM--\>\>FILES: Outbox to files.v_entity_acl_cache + lazy-provision v_drive(crm_entity)\
> CRM--\>\>CHAT: Outbox to comms.msg_entity_acl_projection + audit.sys_audit_log\
> \
> API-\>\>CRM: POST /tasks + POST /processes/approvals (linked to deal)\
> CRM-\>\>CRM: TX: create tsk_tasks (assignee_id, DAG) + proc_instances + crm_relations + WakeupDriver SLA + TimelineWriter\
> \
> API-\>\>FILES: POST /files/nodes (upload Contract or Smeta draft to crm_entity drive)\
> FILES-\>\>FILES: ClamAV scan, ext-sodium 4MiB, S3 CAS If-None-Match, insert v_node + Outbox(file.uploaded)\
> FILES--\>\>CRM: Outbox to crm_relations(attached_document) + TimelineWriter(doc_added)\
> FILES--\>\>CHAT: Outbox to audit.sys_audit_log\
> \
> API-\>\>CHAT: POST /comms/entity-channels/crm_deal/{id}/messages (with attachment)\
> CHAT-\>\>FILES: Wire RPC (1 hop): CreateUploadSession / BindBlobPointer (0 byte duplication)\
> FILES--\>\>CHAT: Return v_blob_id pointer\
> CHAT-\>\>CHAT: TX: save Chatom message + chatom_attachments(v_blob_id) + Reverb WS push + audit\
> \
> API-\>\>COM: POST /commerce/quotes (create B2bQuote for deal)\
> COM-\>\>COM: TX: insert cmz_quote (bigint minor units) + crm_relations(primary_quote) + Outbox(quote.accepted)\
> COM--\>\>CRM: Local Event to update deal amount + TimelineWriter(quote_accepted)\
> \
> API-\>\>VERT: POST /verticals/construction/work-orders (requires Tariffler slot app:construction)\
> VERT-\>\>VERT: TX: check AzGuard + create cns_work_order + crm_relations(source_deal) + Outbox(work_order.created)\
> VERT--\>\>FILES: Outbox to provision v_drive(vertical_object) for site docs and 421pr smeta\
> VERT--\>\>CHAT: Outbox to create Entity Space + audit.sys_audit_log

## 5. Точная граница Core CRM vs Tasks vs CRM Activities vs Dynamic Processes / Approvals vs Calendar

Разделение 7 сущностей исключает перекрытие Дел CRM, Задач и Заданий БП (Bitrix24<sup>44</sup>) и жёсткие ограничения WhoId (Salesforce<sup>107</sup>).

### ER-диаграмма связей 7 сущностей

> Фрагмент кода
>
> erDiagram\
> crm_companies \|\|--o{ crm_contacts : "employed_at via crm_relations"\
> crm_companies \|\|--o{ crm_requests : "optional anchor"\
> crm_companies \|\|--o{ crm_deals : "primary_account"\
> \
> crm_requests \|\|--o\| crm_leads : "optional qualify if lead_mode=true"\
> crm_requests \|\|--o\| crm_deals : "converts_to via crm_relations"\
> crm_leads \|\|--o\| crm_deals : "converts_to via crm_relations"\
> \
> crm_deals \|\|--o{ crm_activities : "external client touches"\
> crm_contacts \|\|--o{ crm_activities : "participant"\
> crm_requests \|\|--o{ crm_activities : "pre-deal communication"\
> \
> crm_activities \|\|--o\| cal_events : "atomic 1:1 MeetingPairService"\
> tsk_tasks \|\|--o{ tsk_tasks : "DAG FS/SS/FF/SF via tsk_dependencies"\
> tsk_tasks \|\|--o{ cal_events : "optional timebox block"\
> \
> proc_instances \|\|--\|{ proc_approval_steps : "sequential or parallel quorum steps"\
> proc_approval_steps \|\|--o{ tsk_tasks : "spawns rework task on reject"\
> \
> crm_relations }o--\|\| crm_requests : "polymorphic ref"\
> crm_relations }o--\|\| crm_leads : "polymorphic ref"\
> crm_relations }o--\|\| crm_deals : "polymorphic ref"\
> crm_relations }o--\|\| tsk_tasks : "polymorphic ref"\
> crm_relations }o--\|\| proc_instances : "target_ref or guard anchor"\
> crm_relations }o--\|\| cal_events : "optional linked context"

### Таблица 5.1. Правила создания, FSM-статусов и триггеров переходов для 7 сущностей

| **Сущность** | **PG-схема и Владелец** | **Семантическая граница создания** | **Типизированные группы FSM (StateMachine::fire)** | **Ключевые триггеры переходов и интеграции** | **Жёсткие инварианты и запрещённые смешения** |
|----|----|----|----|----|----|
| **1. crm_requests** | crm / Crm | Любое входящее обращение (сайт, звонок, инбокс, email) или внутренняя сервисная заявка **до** решения о коммерческой сделке (модель Linear/Plane Triage<sup>126</sup>). | new (triage) -\> in_review -\> qualified / resolved / converted / rejected / duplicate | Омниканальный webhook, форма, API/MCP; переход в converted атомарно создаёт crm_deal (или crm_lead при lead_mode=true, либо tsk_task/vert\_\*) и фиксирует crm_relations(origin_request). | **Запрещено** авто-создавать crm_deal на каждое сырое обращение; **запрещено** авто-слияние контактов по телефону/email при создании заявки (Carry-Forward H2). |
| **2. crm_leads** | crm / Crm | Только при crm.lead_mode = true (по умолчанию **false**), когда клиент использует отдельный маркетинговый предквалификационный конвейер. | new -\> working -\> qualified -\> converted / disqualified | При crm.lead_mode = false таблица существует в схеме crm, но REST/MCP операции leads.\* возвращают 409 feature_disabled и скрываются из MCP tools/list. Конвертация атомарно связывает Company + Contact + Deal. | **Запрещено** условно дропать или пропускать миграцию crm_leads (Single Max Codebase); при lead_mode = false поток идёт напрямую crm_requests -\> crm_deals. |
| **3. crm_deals** | crm / Crm | Только подтверждённый коммерческий интерес с мультиворонкой, суммой (bigint минорных единиц + ISO валюта) и датой закрытия. | Кастомные стадии crm_stages, строго сгруппированные в системные классы open \| won \| lost | StateMachine::fire проверяет обязательные поля стадии и статус proc_instance (Approval Guard); переход в won публикует crm.deal_won в Outbox (TenantCommerce, VerticalHost, Tasks). | **Запрещено** вести внутренний документооборот, АХО-заявки и стройнаряды как crm_deals; 0 float в денежных полях. |
| **4. crm_activities** | crm / Crm | Только **внешнее клиентское касание**: звонок (inbound/outbound), встреча с клиентом, email-письмо, диалог внешнего инбокса. | planned -\> completed / no_show / canceled | Создаётся менеджером, телефонией, email-адаптером или через MeetingPairService. Завершение пишет событие в crm_timeline через TimelineWriter. | **Запрещено** добавлять в crm_activities DAG-зависимости, соисполнителей, чек-листы, рекуррентность и KPI-задачи (зона tsk_tasks). |
| **5. tsk_tasks** | tasks / Tasks | Любое **внутреннее исполнение работы** (подготовка договора, выезд, расчёт сметы, поручение), связываемое с 0..N объектами через crm_relations. | 6 системных групп (эталон Linear/Plane<sup>125</sup>): triage \| backlog \| unstarted \| started \| completed \| canceled; кастомные статусы внутри групп | Зависимости DAG (FS \| SS \| FF \| SF) с проверкой ацикличности (recursive CTE на запись) и каскадным сдвигом дат (паттерн Plane<sup>123</sup>); повторы **instance-first** по RFC 5545 RRULE (анкер scheduled \| completion<sup>203</sup>) через **WakeupDriver**. | **Сдача, закрытие и KPI считаются строго по одному assignee_id** (никогда по co_assignees или watchers); запрещено заменять шаг согласования обычной задачей (создаётся только явная задача rework при отклонении). |
| **6. proc_instances / proc_approval_steps** | office_ops / DynamicProcesses | Запуск формализованного согласования (договор, скидка, бюджет, смета, закупка) или пользовательского смарт-процесса (cst\_\<slug\>). | Instance: draft \| running \| waiting_approval \| approved \| rejected \| canceled. Step: pending \| active \| approved \| rejected \| delegated \| escalated \| skipped | Старт фиксирует неизменяемый снапшот определения (proc_definition_version_id, паттерн EspoCRM BPM<sup>83</sup>); последовательные/параллельные шлюзы + кворум (all \| any \| quorum_n); эскалации через WakeupDriver; завершение публикует proc.instance_completed -\> снимает guard с StateMachine::fire. | **Запрещено** мутировать граф запущенного proc_instance задним числом; запрещено синхронное исполнение внешних HTTP-вызовов в транзакции шага. |
| **7. cal_events** | office_ops / Calendar | Временной слот сотрудника, команды или ресурса (переговорная, техника, выезд), включая CalDAV/ICS. | tentative \| confirmed \| canceled | Клиентская встреча создаётся/меняется/отменяется **строго через атомарный MeetingPairService** (одна локальная TX crm-core: парная мутация cal_events + crm_activities(type='meeting') + crm_relations). Анти-овербукинг ресурсов через PG 18/19 WITHOUT OVERLAPS / btree_gist<sup>15</sup>. | **Запрещено** синхронизировать клиентскую встречу асинхронными двусторонними вебхуками (риск эхо-петель<sup>206</sup>); личные слоты календаря не засоряют crm_activities и crm_timeline. |

## 6. Универсальная модель типизированных связей (Labeled Associations) на PostgreSQL 19

Синтез **HubSpot Associations v4 / 2026-03** (SYSTEM_DEFINED/USER_DEFINED метки, single symmetric vs paired asymmetric inverse_role, лимиты кардинальности)<sup>87</sup>, **Salesforce ContentDocumentLink** (слабые полиморфные ссылки без каскадной блокировки родителя \>10k)<sup>109</sup> и **Twenty morphRelation** (явный opt-in разрешённых пар типов)<sup>72</sup> реализуется двумя таблицами в схеме crm выделенной БД аккаунта (acc\_\<hex\>).

Для **асимметричных** ролей (is_symmetric = false, например crm_deal -\> cmz_quote с ролью primary_quote и обратной quoted_deal) хранится **ровно одна каноническая направленная строка** (паттерн Plane v2<sup>207</sup>), а обратный обход обслуживается реверсным индексом idx_crm_relations_reverse с подстановкой inverse_role из crm_relation_defs. Для **симметричных** ролей (is_symmetric = true, например related_to) CHECK-ограничение с COLLATE "C" гарантирует байтово-детерминированное упорядочивание (source_type, source_id) \< (target_type, target_id), идентичное PHP strcmp() и исключающее дубли (A,B) / (B,A) на уровне СУБД. Композитный FK (company_id, relation_def_id, source_type, target_type, relation_role, is_symmetric) исключает дрейф между метаданными и рёбрами без триггеров. Раздельные RLS-политики (FOR SELECT, FOR INSERT, FOR UPDATE, FOR DELETE вместо FOR ALL) устраняют OR-слияние пермиссивных политик на SELECT, сохраняя прямой Index Scan по лидирующему company_id.

По \[Аналитической модели\] хранения (строка ~216 Б + 3 основных B-tree индекса pk, uq_forward, idx_reverse с коэффициентом fillfactor/overhead 1.35x ~367 Б/строка): 100,000 связей = **55.6 MiB** (Heap 20.6 + 3 Indexes 35.0), 1,000,000 связей = **556.2 MiB** (Heap 206.0 + 3 Indexes 350.2; вспомогательный idx_crm_relations_def_active добавляет ~41 MiB/1M, а частичные индексы orphans/gc в штатном режиме близки к 0), 10,000,000 связей = **5.43 GiB** (Heap 2.01 GiB + 3 Indexes 3.42 GiB).

### Готовый PostgreSQL 19 SQL DDL (crm.crm_relation_defs и crm.crm_relations)

> SQL
>
> -- Требует: PostgreSQL 19, схема crm, non-superuser роль crm_runtime.\
> -- Контекст RLS устанавливается строго через SET LOCAL / set_config(..., true) внутри BEGIN...COMMIT.\
> \
> CREATE TABLE crm.crm_relation_defs (\
> company_id uuid NOT NULL,\
> id uuid NOT NULL DEFAULT uuidv7(),\
> category varchar(16) COLLATE "C" NOT NULL,\
> owner_module varchar(64) COLLATE "C" NOT NULL,\
> source_type varchar(64) COLLATE "C" NOT NULL,\
> target_type varchar(64) COLLATE "C" NOT NULL,\
> relation_role varchar(64) COLLATE "C" NOT NULL,\
> inverse_role varchar(64) COLLATE "C" NOT NULL,\
> is_symmetric boolean NOT NULL DEFAULT false,\
> max_source_to_target integer NULL,\
> max_target_to_source integer NULL,\
> is_active boolean NOT NULL DEFAULT true,\
> created_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> updated_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> \
> CONSTRAINT pk_crm_relation_defs\
> PRIMARY KEY (company_id, id),\
> CONSTRAINT uq_crm_relation_defs_canonical\
> UNIQUE (company_id, source_type, target_type, relation_role),\
> -- Композитная уникальность для бестриггерного FK-контроля дрейфа метаданных из crm_relations\
> CONSTRAINT uq_crm_relation_defs_fk_target\
> UNIQUE (company_id, id, source_type, target_type, relation_role, is_symmetric),\
> CONSTRAINT chk_crm_rel_defs_category\
> CHECK (category IN ('SYSTEM_DEFINED', 'USER_DEFINED')),\
> CONSTRAINT chk_crm_rel_defs_identifiers\
> CHECK (\
> source_type ~ '^\[a-z\]\[a-z0-9\_.:\]{1,62}\$'\
> AND target_type ~ '^\[a-z\]\[a-z0-9\_.:\]{1,62}\$'\
> AND relation_role ~ '^\[a-z\]\[a-z0-9\_\]{1,62}\$'\
> AND inverse_role ~ '^\[a-z\]\[a-z0-9\_\]{1,62}\$'\
> ),\
> CONSTRAINT chk_crm_rel_defs_symmetry\
> CHECK (\
> (is_symmetric = false)\
> OR (is_symmetric = true AND relation_role = inverse_role AND source_type \<= target_type)\
> ),\
> CONSTRAINT chk_crm_rel_defs_limits\
> CHECK (\
> (max_source_to_target IS NULL OR max_source_to_target BETWEEN 1 AND 10000)\
> AND (max_target_to_source IS NULL OR max_target_to_source BETWEEN 1 AND 10000)\
> )\
> );\
> \
> CREATE TABLE crm.crm_relations (\
> company_id uuid NOT NULL,\
> id uuid NOT NULL DEFAULT uuidv7(),\
> relation_def_id uuid NOT NULL,\
> source_type varchar(64) COLLATE "C" NOT NULL,\
> source_id uuid NOT NULL,\
> target_type varchar(64) COLLATE "C" NOT NULL,\
> target_id uuid NOT NULL,\
> relation_role varchar(64) COLLATE "C" NOT NULL,\
> is_symmetric boolean NOT NULL DEFAULT false,\
> sort_order integer NOT NULL DEFAULT 0,\
> metadata jsonb NOT NULL DEFAULT '{}'::jsonb,\
> created_by uuid NOT NULL, -- строго global identity_id (Carry-Forward H1)\
> created_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> orphaned_at timestamptz(6) NULL,\
> deleted_at timestamptz(6) NULL,\
> \
> CONSTRAINT pk_crm_relations\
> PRIMARY KEY (company_id, id),\
> -- Гарантирует совпадение company_id, пары типов, роли и симметрии с crm_relation_defs без триггеров\
> CONSTRAINT fk_crm_relations_def_integrity\
> FOREIGN KEY (company_id, relation_def_id, source_type, target_type, relation_role, is_symmetric)\
> REFERENCES crm.crm_relation_defs (company_id, id, source_type, target_type, relation_role, is_symmetric)\
> ON DELETE RESTRICT,\
> CONSTRAINT chk_crm_relations_no_self_loop\
> CHECK (NOT (source_type = target_type AND source_id = target_id)),\
> -- Каноническое байтовое упорядочивание симметричных пар (совпадает с PHP strcmp и RFC 9562 UUID order)\
> CONSTRAINT chk_crm_relations_symmetric_order\
> CHECK (\
> NOT is_symmetric\
> OR (source_type \< target_type)\
> OR (source_type = target_type AND source_id \< target_id)\
> ),\
> CONSTRAINT chk_crm_relations_identifiers\
> CHECK (\
> source_type ~ '^\[a-z\]\[a-z0-9\_.:\]{1,62}\$'\
> AND target_type ~ '^\[a-z\]\[a-z0-9\_.:\]{1,62}\$'\
> AND relation_role ~ '^\[a-z\]\[a-z0-9\_\]{1,62}\$'\
> ),\
> CONSTRAINT chk_crm_relations_metadata_bounded\
> CHECK (jsonb_typeof(metadata) = 'object' AND octet_length(metadata::text) \<= 4096)\
> );\
> \
> -- 1) Прямое чтение + уникальность активной связи (company_id лидирует для RLS Index Cond; PG 18/19 Skip Scan)\
> CREATE UNIQUE INDEX uq_crm_relations_forward\
> ON crm.crm_relations (company_id, source_type, source_id, relation_role, target_type, target_id)\
> WHERE deleted_at IS NULL;\
> \
> -- 2) Обратное двустороннее чтение (все сущности, указывающие на target)\
> CREATE INDEX idx_crm_relations_reverse\
> ON crm.crm_relations (company_id, target_type, target_id, relation_role, source_type, source_id)\
> WHERE deleted_at IS NULL;\
> \
> -- 3) Индекс для быстрого ON DELETE RESTRICT при удалении определения связи (исключает Seq Scan)\
> CREATE INDEX idx_crm_relations_def_active\
> ON crm.crm_relations (company_id, relation_def_id)\
> WHERE deleted_at IS NULL;\
> \
> -- 4) Частичный индекс для двухпроходного integrity_sweep_relations\
> CREATE INDEX idx_crm_relations_orphans\
> ON crm.crm_relations (company_id, orphaned_at, id)\
> WHERE orphaned_at IS NOT NULL AND deleted_at IS NULL;\
> \
> -- 5) Частичный индекс для батчевой физической зачистки soft-deleted строк\
> CREATE INDEX idx_crm_relations_gc\
> ON crm.crm_relations (deleted_at)\
> WHERE deleted_at IS NOT NULL;\
> \
> ALTER TABLE crm.crm_relation_defs ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE crm.crm_relation_defs FORCE ROW LEVEL SECURITY;\
> \
> ALTER TABLE crm.crm_relations ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE crm.crm_relations FORCE ROW LEVEL SECURITY;\
> \
> -- Раздельные политики (SELECT vs INSERT/UPDATE/DELETE) исключают OR-слияние пермиссивных политик на SELECT.\
> -- InitPlan (SELECT ...) вычисляется 1 раз на запрос; = ANY(...) на SELECT поддерживает режим холдинга.\
> CREATE POLICY rls_crm_relation_defs_select ON crm.crm_relation_defs\
> FOR SELECT TO crm_runtime\
> USING (\
> company_id = ANY(\
> (SELECT COALESCE(\
> string_to_array(NULLIF(current_setting('app.allowed_company_ids', true), ''), ',')::uuid\[\],\
> ARRAY\[\]::uuid\[\]\
> ))\
> )\
> );\
> \
> CREATE POLICY rls_crm_relation_defs_insert ON crm.crm_relation_defs\
> FOR INSERT TO crm_runtime\
> WITH CHECK (company_id = (SELECT NULLIF(current_setting('app.current_company_id', true), '')::uuid));\
> \
> CREATE POLICY rls_crm_relation_defs_update ON crm.crm_relation_defs\
> FOR UPDATE TO crm_runtime\
> USING (company_id = (SELECT NULLIF(current_setting('app.current_company_id', true), '')::uuid))\
> WITH CHECK (company_id = (SELECT NULLIF(current_setting('app.current_company_id', true), '')::uuid));\
> \
> CREATE POLICY rls_crm_relation_defs_delete ON crm.crm_relation_defs\
> FOR DELETE TO crm_runtime\
> USING (company_id = (SELECT NULLIF(current_setting('app.current_company_id', true), '')::uuid));\
> \
> CREATE POLICY rls_crm_relations_select ON crm.crm_relations\
> FOR SELECT TO crm_runtime\
> USING (\
> company_id = ANY(\
> (SELECT COALESCE(\
> string_to_array(NULLIF(current_setting('app.allowed_company_ids', true), ''), ',')::uuid\[\],\
> ARRAY\[\]::uuid\[\]\
> ))\
> )\
> );\
> \
> CREATE POLICY rls_crm_relations_insert ON crm.crm_relations\
> FOR INSERT TO crm_runtime\
> WITH CHECK (company_id = (SELECT NULLIF(current_setting('app.current_company_id', true), '')::uuid));\
> \
> CREATE POLICY rls_crm_relations_update ON crm.crm_relations\
> FOR UPDATE TO crm_runtime\
> USING (company_id = (SELECT NULLIF(current_setting('app.current_company_id', true), '')::uuid))\
> WITH CHECK (company_id = (SELECT NULLIF(current_setting('app.current_company_id', true), '')::uuid));\
> \
> CREATE POLICY rls_crm_relations_delete ON crm.crm_relations\
> FOR DELETE TO crm_runtime\
> USING (company_id = (SELECT NULLIF(current_setting('app.current_company_id', true), '')::uuid));\
> \
> REVOKE ALL ON crm.crm_relation_defs, crm.crm_relations FROM PUBLIC;\
> GRANT SELECT, INSERT, UPDATE, DELETE ON crm.crm_relation_defs, crm.crm_relations TO crm_runtime;

При выполнении однокомпанейских упорядоченных выборок (LIMIT 20) слой репозитория добавляет явный предикат WHERE company_id = \$activeCompanyId, чтобы исключить bitmap scan от = ANY(...) (0.312 ms) и выйти на чистый B-tree Index Scan (0.014–0.016 ms по бенчмарку Keplaris PG 18.7<sup>196</sup>). Проверка лимитов кардинальности (max_source_to_target, max_target_to_source) выполняется в транзакции записи под транзакционным замком \`pg_try_advisory_xact_lock(hashtextextended(company_id \|

\| ':' \| \| source_type \| \| ':' \| \| source_id \| \| ':' \| \| relation_role, 0))с немедленным возвратом409 command_in_progress\` при конкуренции (0 сессионных замков, полная совместимость с будущим PgBouncer<sup>209</sup>).

### Протокол асинхронной очистки сирот (\*.record_deleted и integrity_sweep_relations)

1.  **Событийный контур (\*.record_deleted):** каждый домен-владелец (Crm, Tasks, DynamicProcesses, TenantCommerce, VerticalHost, DocumentVault, EntityDiscussions) при удалении сущности атомарно пишет в Transactional Outbox событие \*.record_deleted (company_id, entity_type, entity_id, fencing_version, hard_delete).

2.  **Обработчик RelationCleanupConsumer (FencedConsumer, MAX_ATTEMPTS = 12, Equal Jitter):** потребляет \*.record_deleted и пакетами по 1000 строк проставляет deleted_at = clock_timestamp() на всех записях crm_relations, где (company_id, source_type, source_id) или (company_id, target_type, target_id) совпадает с удалённой сущностью (по uq_crm_relations_forward и idx_crm_relations_reverse); при нарушении порядка событий срабатывает out_of_order_deferrals.

3.  **Двухпроходная сверка integrity_sweep_relations (единый WakeupDriver):** запускается раз в 24 часа cursor-пакетами по 500 уникальных (entity_type, entity_id) — локальные типы crm-core проверяются батчевым SQL через EntityExistencePort, внешние клетки (v_node, msg_channel) проверяются 1 Batch Wire RPC POST /internal/wire/v1/entities/exists-batch. На Проходе 1 отсутствующим ссылкам выставляется orphaned_at = clock_timestamp() (24-часовое окно защиты от гонок восстановления/репликации); на Проходе 2 (orphaned_at \< now() - interval '24 hours') подтверждённые сироты переводятся в deleted_at = clock_timestamp() с агрегированной записью в audit.sys_audit_log и инкрементом flexcrm_relations_orphans_purged_total.

4.  **Физический GC и анти-bloat:** батчевый DELETE записей с deleted_at \< now() - interval '30 days' по idx_crm_relations_gc с плановым обслуживанием через PG 19 REPACK (CONCURRENTLY)<sup>16</sup>.

## 7. Архитектура Single Max Codebase + Tariff-Gated Runtime + Vertical Apps vs Custom Smart Processes

### Таблица 7.1. Trade-off Matrix моделей расширяемости и вертикализации

| **Критерий** | **Salesforce 2GP Managed Packages** | **HubSpot Hubs + Custom Objects** | **Odoo Modules (\_inherit)** | **FlexCRM: Single Max Codebase + Tariffler + packman-modules** |
|----|----|----|----|----|
| **Изоляция кода и БД** | Неймспейс ns\_\_Object\_\_c в shared MT_Data + Manageability Rules. | Закрытый SaaS; пул до 10 Custom Objects / 1M записей (Enterprise). | Нет изоляции БД: \_inherit мутирует чужие таблицы in-place. | Выделенная PG-схема vert\_\<slug\> в Tenant DB + 0 обратных ссылок в ядре (Deptrac 0 baseline + ChassisProductLiteralTest). |
| **Деплой и миграции** | Разные версии пакетов у подписчиков; сложная матрица совместимости. | Единый SaaS-релиз без отраслевого backend-кода. | Фрагментация версий аддонов; тяжёлые мажорные миграции (OpenUpgrade). | Единый immutable-образ (Single Max Codebase); синхронные CI-миграции (packman.schema.auto_load_migrations = false). |
| **Тарифное гейтирование** | Лицензии Clouds + Edition limits. | Ортогональные хабы (Sales/Service/Data/Revenue) + платные Limit Increase. | Community vs Enterprise + сиденья. | Ортогональные слоты Tariffler (plan, app:construction, app:tenant_commerce, app:attendance, addon:ai_pack) + квоты A–D в runtime. |
| **Компромисс и стоимость владения** | Высокая сложность администрирования и governor limits. | Непригодно для глубокой отраслевой логики (сметы 421/пр, DAG, ТК РФ). | Комбинаторный взрыв конфликтов при \>20 модулях. | Нулевой комбинаторный взрыв кода; цена — строгая дисциплина SPI, Outbox и запрет прямых SQL JOIN crm \<-\> vert\_\*. |

### Контракт подключения отраслевой вертикали (эталон modules/verticals/Construction, схема vert_construction)

Инвариант **0 упоминаний конкретных отраслей в packages/\* и modules/crm-core/\*** фиксируется двумя CI-гейтами: Deptrac (0 baseline) запрещает импорт Modules\Verticals\\ из слоёв Layer 0–2 и других клеток, а **ChassisProductLiteralTest** сканирует AST и строковые литералы в packages/\*, базовых модулях crm-core и остальных 4 клетках, проваливая сборку при обнаружении отраслевых токенов (construction, cns\_, smeta, 421pr, work_order, ks2, ks3). Подключение вертикали к платформе выполняется декларативно через VerticalManifest (packman-modules) по 6 точкам SPI:

1.  **Tariffler (apps/control-plane):** вертикаль объявляет обязательный слот slot = 'app:construction' и квоты классов A–D; middleware RequireTariffSlot('app:construction') блокирует REST/MCP вызовы с 402/403 при неактивном слоте.

2.  **AzGuard (access):** регистрирует доменные разрешения (construction.site.\*, construction.work_order.\*, construction.smeta.validate, construction.egress.send) через PermissionCatalogProvider SPI; пользовательские динамические роли и переключение активной роли (Администратор vs Сметчик vs Прораб) работают без модификации AccessControl.

3.  **Tasks и DynamicProcesses:** регистрирует типы сущностей (cns_site, cns_request, cns_work_order, cns_estimate) в EntityTypeRegistry и базовые SYSTEM_DEFINED определения связей в crm_relation_defs; согласование сметы создаёт proc_instance с target_ref = cns_estimate:\<uuid\>, а завершение proc.instance_completed инициирует StateMachine::fire внутри vert_construction.

4.  **Vaulter (apps/office-files):** асинхронно запрашивает создание диска профиля vertical_object (owner_ref = cns_site:\<uuid\>), подключает шаблоны Univer OSS 1.5.2 и DOCX CLI (КС-2, КС-3, ЛСР), а валидацию смет по Приказу Минстроя №421/пр (в ред. №551/пр, №30/пр от 23.01.2025 и №42/пр от 04.02.2026; ФСНБ-2022; XML .gge Главгосэкспертизы<sup>211</sup>) запускает асинхронно через Outbox в Rust sidecar agenthub (SmetaValidator в bwrap).

5.  **Chatom (apps/comms-social):** при создании cns_site / cns_work_order инициирует Entity Space в comms.msg_entity_channels с Inferred ACL из локальной проекции.

6.  **McpHub (apps/ai-gateway):** вертикальные Operation-классы регистрируются в OperationInvoker с метаданным tariff_slot = 'app:construction' и автоматически скрываются из server/discover / tools/list при неактивном слоте.

### Дерево решений: Custom Fields (JSONB) vs Smart Process (cst\_\<slug\>) vs Vertical App (vert\_\<slug\>)

> Фрагмент кода
>
> flowchart TD\
> Q1\["Новая бизнес-сущность или атрибуты под компанию"\] --\> Q2{"Нужен собственный жизненный цикл (FSM) и отдельная карточка/таймлайн?"}\
> Q2 --\>\|"Нет - только атрибуты существующей сущности"\| OPT_CF\["JSONB Custom Fields + Expression/GIN(jsonb_path_ops) индексы"\]\
> Q2 --\>\|"Да"\| Q3{"Нужны компилируемая доменная логика, строгий SQL DDL, валидаторы (421pr), внешние протоколы или тиражирование на отрасль?"}\
> Q3 --\>\|"Нет - уникальная таблица/канбан/маршрут одного клиента"\| Q4{"Превышает порог: \>500k строк, сложные финансовые инварианты или sidecar-расчёты?"}\
> Q4 --\>\|"Нет"\| OPT_SP\["Dynamic Smart Process (office_ops: cst_slug + proc_instances + crm_relations)"\]\
> Q4 --\>\|"Да"\| OPT_VERT\["Изолированная вертикаль (vert_slug + packman-modules + Tariffler slot app:slug)"\]\
> Q3 --\>\|"Да"\| OPT_VERT

| **Измерение** | **Custom Fields (JSONB)** | **Dynamic Smart Process (cst\_\<slug\>)** | **Isolated Vertical App (vert\_\<slug\>)** |
|----|----|----|----|
| **Хранение в PG 19** | custom_fields jsonb в таблице сущности + GIN (jsonb_path_ops) + expression B-tree на горячие ключи<sup>188</sup>. | Типизированные записи в office_ops.sp_records (entity_def_id, stage_id, payload jsonb) без runtime ALTER TABLE. | Изолированная PG-схема vert\_\<slug\> с нативными строго типизированными таблицами, bigint-деньгами и CHECK-инвариантами. |
| **Автор конфигурации** | Админ тенанта через API (no-code). | Админ тенанта через конструктор смарт-процессов (no-code). | Команда FlexCRM / партнёрский SDK (packman-modules, compile-time CI). |
| **Потолок масштаба** | До 50–100 кастомных полей на объект (контроль ширины/размера jsonb). | До ~500k записей на тенанта; типовые FSM-стадии и согласования proc_instances. | 10M+ записей, специализированные индексы, Rust/Node sidecars (SmetaValidator), внешние госсервисы и ЭДО. |
| **Тарифное гейтирование** | Квота числа полей в слоте plan. | Квота типов и записей смарт-процессов в слоте plan. | Ортогональный слот Tariffler (slot = 'app:\<slug\>'). |

## 8. AI-Native / MCP-First требования с Дня 1 и стратегия конвергенции с FlexCMS

### Инженерная аутопсия «прикрученных сбоку Copilot-ов» конкурентов

| **Система** | **Архитектурный провал AI/Copilot-слоя** | **Инженерное последствие для Enterprise и 152-ФЗ** |
|----|----|----|
| **Bitrix24** (Marta / CoPilot -\> MCP)<sup>142</sup> | Старт с хардкод Python function calling (редеплой монолитного AI-сервиса на каждую фичу), заливка глобального каталога инструментов в промпт без per-user фильтрации (Tool Hell), переполнение контекста большими JSON-ответами (пришлось внедрять mcp-cli и выгрузку на диск)<sup>144</sup>. | Фрагментация контекста и деградация точности LLM; в коробке жёсткий лимит 600 запросов/час на весь портал<sup>142</sup>; самописный подписанный User ID в раннем MCP потребовал постоянных переделок под стандартную авторизацию<sup>144</sup>. |
| **amoCRM / Kommo** (Kommo AI + сторонние MCP)<sup>49</sup> | Встроенный AI ограничен чатами и 100 источниками (с 01.06.2026 отключён на новом Base)<sup>49</sup>; нативного MCP-сервера нет, внешние коннекторы работают поверх REST API v4 с лимитом 7 RPS и IP-баном 403<sup>49</sup>. | Невозможность агентной оркестрации документов, задач, согласований и смет; отсутствие встроенного HITL, Dual-Narrowing и 152-ФЗ шлюза. |
| **Salesforce** (Agentforce / Einstein)<sup>101</sup> | ReAct-цикл Atlas упирается в синхронные governor limits (100 SOQL, 150 DML, 6 МБ heap), рабочую память 6 ходов и структурные потолки (20–100 агентов, 10–15 субагентов)<sup>111</sup>; выполнение запросов к данным идёт под сервисным Agent User даже после OTP-подтверждения личности<sup>177</sup>. | Классическая уязвимость **Confused Deputy** и oversharing через grounding<sup>101</sup>; массовые LimitException при многошаговых рассуждениях<sup>194</sup>. |
| **HubSpot** (Remote MCP + Breeze)<sup>96</sup> | GA MCP-сервер лишён delete/очистки полей, режет bulk-запись до 10 записей в Claude, не имеет векторного поиска и workflow-инструментов; флаг Sensitive Data полностью блокирует историю звонков/писем/встреч/заметок/задач в MCP; у Breeze нет read-only профиля отдельно от прав пользователя<sup>96</sup>. | При включённой защите чувствительных данных агент «слепнет» по всей клиентской истории, а без неё — не поддаётся тонкому read-only сужению. |
| **Odoo 20 (ai_mcp) и Notion MCP**<sup>53</sup> | В Odoo 20 (по обзору Much Consulting) при включении write-действий ai_mcp меняет записи без HITL-подтверждения и без audit log<sup>53</sup>; в Notion MCP OAuth-токен даёт полный охват прав пользователя без документированного read-only режима (риски LLM01:2025 Prompt Injection и LLM06:2025 массового удаления по аудиту AccuroAI)<sup>132</sup>. | Неконтролируемые мутации и эксфильтрация данных при инъекции промпта из расшаренной страницы или комментария клиента. |

### Обязательный доменный контракт КАЖДОГО модуля FlexCRM (Day-1 AI/MCP Checklist)

1.  **Единый OperationInvoker (REST OpenAPI 3.1 == MCP 2026-07-28 / 2025-11-25):** 0 дублирования логики между HTTP-контроллерами и MCP-инструментами; каждая операция оформляется классом Operation (паттерн corex-operations/corex-tools, без установки запрещённых пакетов corex-\*) со строгой JSON Schema (CI-гейт oasdiff<sup>218</sup>), ключом идемпотентности RFC 8785 JCS jcs-sha256-v1: в varchar(96)<sup>219</sup>, MCP Tool Annotations (readOnly, destructive, idempotent, openWorld<sup>221</sup>) и tariff_slot. В knowkit (mcp-bridge) целевую версию протокола обновить с плановой метки 2026-03-26 на официальную stateless-спецификацию 2026-07-28 (server/discover, сверка заголовков Mcp-Method/Mcp-Name против JSON-RPC тела<sup>9</sup>) с fallback на 2025-11-25 и OAuth 2.1 + PKCE + RFC 8707 Resource Indicators (защита от token replay<sup>202</sup>).

2.  **Boundary-Free схемы и защита от Tool Hell:** строгий запрет «комбайн-инструментов» (раздельные read- и write-операции<sup>222</sup>); при \> 25 доступных пользователю инструментов McpHub отдаёт только мета-инструменты динамического обнаружения (discover_domain_tools, describe_tool_schema — синтез уроков Bitrix24 mcp-cli<sup>144</sup> и Cloudflare Context Optimization<sup>223</sup>); ответы \> 16 KiB автоматически выгружаются во временный v_node в Vaulter с возвратом summary + v_node_id.

3.  Dual-Narrowing авторизация (0 Confused Deputy<sup>202</sup>): итоговые права каждого AI/MCP-вызова вычисляются как строгое пересечение 5 контуров — AzGuard(ActiveRole(actor_identity_id)) ∩ AgentProfileGrant(agent_id) ∩ OAuthTokenScope(RFC 8707) ∩ TarifflerActiveSlots(tenant) ∩ PG19_RLS(company_id); агент никогда не расширяет права пользователя, а любой вызов (включая отклонённые 403) пишется в audit.sys_audit_log с actor_identity_id, active_role_id, agent_id, tool_name, jcs_hash, outcome<sup>222</sup>.

4.  **Двухфазный ConfirmationGate (agentools\*):** операции с destructive = true, openWorld = true, финансовые мутации и пакетные правки (\> 5 записей) исполняются строго в 2 фазы — Фаза 1 (Propose) выполняет dry_run, строит diff, вычисляет RFC 8785 JCS дайджест аргументов (jcs-sha256-v1:...) и выдаёт confirmation_token (TTL 15 мин); Фаза 2 (Commit) принимает подписанное подтверждение авторизованного человека с совпадающим jcs-sha256-v1 дайджестом и исполняет команду через WireClient под pg_try_advisory_xact_lock.

5.  **152-ФЗ / 265-ФЗ защита ПДн (ai_pii_map + гео-маршрутизация proxyma-core):** каждое поле с ПДн в DTO маркируется \#\[PiiField(category: 'fio\|phone\|email\|inn\|passport')\]; ExternalEgress (proxyma-core) выполняет детерминированную + NER-замену с хранением ai.ai_pii_map строго в локальной RU Tenant DB (шифрование, TTL \<= 24 ч) и жёстко маршрутизирует любой запрос с непустой ai_pii_map исключительно в RU-локализованные LLM с договором поручения либо в on-prem agenthub; выход на зарубежные LLM допускается только после необратимого удаления ПДн (пустая ai_pii_map) или при комплаенс-флаге тенанта rkn_cross_border_certified = true<sup>18</sup>.

6.  **События для KnowKit RAG с Pre-Filter ACL:** все индексируемые сущности (Crm, Tasks, CompanyFeed, Vaulter, Verticals) публикуют \*.rag_document_upserted и \*.rag_document_deleted с массивом acl_principals (company:\<uuid\>, org_ltree:\<path\>, owner:\<id\>, role:\<id\>); векторный поиск в pgvector (ai.rag_chunks) фильтрует acl_principals && \$user_active_principals **до** top-K ранжирования.

7.  **vaulter-ai Proposals для документов и таблиц:** OfficeAiBridge никогда не мутирует Yjs-документ или Univer-таблицу напрямую — возвращает типизированный DocumentEditProposal (target_node_id, base_doc_version, ops), который проходит ConfirmationGate и применяется исключительно в apps/office-files с оптимистичной проверкой версии.

### Стратегия конвергенции общего ядра FlexCRM ↔ FlexCMS ↔ Edufy

В отличие от 1С-Битрикс (БУС ↔ Битрикс24), где общая база модулей привела к монолиту MySQL, глобальным хукам init.php и протечке iblock в CRM<sup>35</sup>, платформа Axioma разделяет **Upstream SPI/Packages (shared, 0 продуктовой доменной логики)** и **Product Host Glue**. Интеграция между продуктами (заказы/формы из FlexCMS в FlexCRM) идёт строго через OpenAPI 3.1 + Transactional Outbox Webhooks (0 общих таблиц БД).

### Таблица 8.1. Распределение Upstream Axioma SPI/Plugins vs FlexCRM Host Glue

| **Компонент / Слой** | **Upstream Axioma SPI / Packages (Shared: FlexCRM ↔ FlexCMS ↔ Edufy)** | **FlexCRM Host Glue (apps/\*, modules/\*)** | **Граница изоляции и CI-проверка** |
|----|----|----|----|
| **Модульное шасси и шина** | axiomasoft/packman\* (0.1.2: core, plugins, schema, modules, panels, devtools, testkit), packages/{kernel,wire,outbox,runtime,testing} (WireClient, RFC 8785 JCS, FencedConsumer, WakeupDriver). | Реестр 5 макро-клеток, packman.schema.auto_load_migrations = false, tools/bin/provision-sim, host-маршруты и агрегатор OpenAPI 3.1. | ChassisProductLiteralTest: 0 упоминаний crm, cms, edufy, construction внутри packman\* и packages/\*. |
| **Мультиарендность и RLS** | tenant (tenant-postgres, laravel-pg-database, ExtensionRef) — переключение L1 БД аккаунта, SET LOCAL, Pdo\Pgsql::ATTR_DISABLE_PREPARES. | L2-контекст холдинга (org.org_units ltree, app.current_company_id, app.allowed_company_ids, public.tenant_binding), привязка к провижинингу flex1.ru. | 0 кросс-БД FK; FORCE ROW LEVEL SECURITY на всех L2-таблицах; полный отказ от corex-tenancy. |
| **Авторизация и роли** | azguard\* (2.0, 7 табл.) — движок динамических ролей, прав, политик и скоупов. | Механизм **переключения активной роли** (active_role_id + active_role_epoch), маппинг ltree, каталог прав CRM/Tasks/Verticals, Outbox-проекция ACL в office-files/comms-social. | Отказ от corex-access; Deptrac и PG GRANT запрещают доступ к access.\* из других клеток. |
| **Тарификация, Биллинг и AI-учёт** | tariffler\* (29 табл. слотов/квот A–D), billium\* (152 табл. AR + AccountingMapper -\> AiFina), controllm\* (15-state AI ledger). | Таксономия слотов FlexCRM (plan, app:construction, app:tenant_commerce, app:attendance, addon:ai_pack), подписанный EntitlementSnapshot в Redis 7, интеграция оплаты flex1.ru. | apps/control-plane владеет flexcrm_control; data-plane клетки только читают кэш и выполняют batch Joint Claim. |
| **Коммерция (Каталог, КП, Заказы)** | commerz\* (113 табл., B2bQuotes, dual-mode: central storefront для FlexCMS/flex1.ru и schema_scope=tenant для FlexCRM). | TenantCommerce адаптер (DealQuoteAnchorPort), связь cmz_quote \<-\> crm_deal через crm_relations, синхронизация сумм (bigint) и событий КП в TimelineWriter. | commerz\* не знает о Crm; для FlexCMS работает автономно, обмениваясь заказами по REST/Outbox. |
| **Документооборот, Коллаборация, Таблицы** | vaulter\* (core/media/drive/docs, ext-sodium 4 MiB, ClamAV, Legal Hold), vaulter-collaboration (Hocuspocus v4/Yjs strict_profile), vaulter-sheets (Univer OSS 1.5.2), vaulter-editor-pro (DOCX CLI), vaulter-ai. | Профили дисков personal\|company\|crm_entity\|vertical_object, host-таблицы doc\_\* (шаблоны договоров, КС-2/КС-3), files.v_entity_acl_cache, интеграция OfficeAiBridge proposals. | Zero-AGPL/Zero-Royalty CI-гейт (бан @tiptap-pro/\*, @univerjs-pro/\*, xlsx, mammoth, minio/minio, ODbL). |
| **Коммуникации, Лента и Аудит** | chatom\* (1.0 RC, 36 табл., DM/каналы/треды/Spaces), sockit\* (pre-1.0 alpha), L1-паттерны corex (sys_audit_log, sys_settings, BaseModel UUIDv7). | EntityDiscussions (msg_entity_channels + msg_entity_acl_projection), CompanyFeedStorePort (requires_ack + fallback на chatom), ChatEventWakeup поверх Reverb, EventsAudit (BRIN audit.sys_audit_log). | 0 байтов вложений в chatom (pointer на Vaulter); отказ от dunglas/mercure и тяжёлых модулей corex-\*. |
| **AI-Native / MCP-First слой** | knowkit\* (mcp-bridge stateless MCP 2026-07-28/2025-11-25, pgvector, Docling/Tesseract), agentools\* (ToolPort, 2-фазный ConfirmationGate), proxyma-core (GCRA/SSRF/Joint Claim), Rust agenthub (LLM pool + bwrap), паттерн OperationInvoker. | McpHub (Dual-Narrowing с active_role_id и Tariffler), ai_pii_map + RU 152-ФЗ маршрутизация, OfficeAiBridge, отраслевые валидаторы в agenthub (SmetaValidator 421/пр для Construction). | 100% мутирующих REST/MCP операций через единый OperationInvoker + oasdiff + negative RBAC-тесты в CI. |
| **Базовые домены продукта и Вертикали** | Отсутствуют в Upstream (0 продуктовой логики в общих пакетах). | OrgStructure, Crm (7-сущностное ядро, crm_relations, TimelineWriter), Tasks (DAG + instance-first RRULE), DynamicProcesses, Calendar (MeetingPairService), Attendance (ТК РФ / Т-13, 0 surveillance), modules/verticals/Construction (vert_construction). | Полная независимость релизов и БД FlexCRM, FlexCMS и Edufy; переиспользование строго через версионированные пакеты Axioma. |

## 9. Верифицированные первоисточники, RFC и репозитории

| **Категория** | **Проверенные источники (документация, исходники, RFC, CVE, бенчмарки)** |
|----|----|
| **Odoo** | ORM API & \_inherit/\_inherits: https://www.odoo.com/documentation/20.0/developer/reference/backend/orm.html<sup>56</sup>; Mixins: https://www.odoo.com/documentation/20.0/developer/reference/backend/mixins.html<sup>224</sup>; OpenUpgrade API: https://oca.github.io/openupgradelib/API.html<sup>225</sup> |
| **Twenty CRM** | Objects & Data Model: https://docs.twenty.com/user-guide/data-model/capabilities/objects<sup>65</sup>; Permissions & AI Roles: https://docs.twenty.com/user-guide/permissions-access/capabilities/permissions<sup>159</sup>; Apps Sync: https://docs.twenty.com/developers/extend/apps/operations/sync-and-recovery<sup>70</sup>; Morph Relations opt-in: https://github.com/twentyhq/core-team-issues/issues/2808<sup>72</sup>; Metadata relation bug: https://github.com/twentyhq/twenty/issues/29367<sup>71</sup> |
| **EspoCRM** | Metadata: https://docs.espocrm.com/development/metadata/<sup>76</sup>; Entity ACL (FLS): https://docs.espocrm.com/development/metadata/entity-acl/<sup>164</sup>; Stream: https://docs.espocrm.com/user-guide/stream/<sup>78</sup>; BPMN 2.0: https://docs.espocrm.com/administration/bpm/<sup>83</sup>; Audit/Stream issue: https://github.com/espocrm/espocrm/issues/3176<sup>81</sup> |
| **Linear & Plane** | Linear GraphQL: https://linear.app/developers/graphql<sup>117</sup>; Conceptual Model: https://linear.app/docs/conceptual-model<sup>113</sup>; Private Teams: https://linear.app/docs/private-teams<sup>180</sup>; Linear MCP: https://linear.app/docs/mcp<sup>226</sup>; Plane States: https://docs.plane.so/core-concepts/issues/states<sup>126</sup>; Plane DAG Dependencies: https://docs.plane.so/core-concepts/issues/timeline-dependency<sup>123</sup>; Plane Custom Relations: https://docs.plane.so/work-items/custom-relations<sup>121</sup>; Plane CE MCP Relations gap: https://github.com/makeplane/plane-mcp-server/issues/185<sup>184</sup> |
| **Bitrix24 & amoCRM/Kommo** | Bitrix D7 Timeline: https://dev.1c-bitrix.ru/api_d7/bitrix/crm/timeline/timelineentry.php<sup>40</sup>; Bitrix MCP Engineering Postmortem: https://habr.com/ru/companies/bitrix/articles/1065214/<sup>144</sup>; Bitrix24 50k EAV/D7 Analysis: https://habr.com/ru/companies/otus/articles/1029706/<sup>39</sup>; Kommo API v4 Limits: https://developers.kommo.com/docs/limitations<sup>49</sup> |
| **HubSpot, Salesforce & Notion** | HubSpot Associations 2026-03: https://developers.hubspot.com/docs/api-reference/2026-03/crm/associations/associations-schema/guide<sup>87</sup>; HubSpot Remote MCP: https://developers.hubspot.com/docs/apps/developer-platform/build-apps/integrate-with-the-remote-hubspot-mcp-server<sup>170</sup>; Salesforce Multitenant Architecture: https://architect.salesforce.com/docs/architect/fundamentals/guide/platform-multitenant-architecture.html<sup>99</sup>; Salesforce Files: https://help.salesforce.com/s/articleView?id=005314319&language=en_US&type=1<sup>109</sup>; Salesforce 2GP Packaging: https://developer.salesforce.com/docs/platform/pkg2-dev/guide/packaging-packageable-components.html<sup>104</sup>; Salesforce Data Skew: https://developer.salesforce.com/docs/platform/draes/guide/draes-object-relationships-parent-child-data-skew.html<sup>227</sup>; Notion Block Model / Sharding / Data Lake: https://www.notion.com/blog/data-model-behind-notion<sup>129</sup>, https://www.notion.com/blog/sharding-postgres-at-notion<sup>127</sup>, https://www.notion.com/blog/building-and-scaling-notions-data-lake<sup>130</sup> |
| **Стандарты, СУБД, PHP/Laravel и CI** | RFC 8785 JCS: https://www.rfc-editor.org/info/rfc8785/<sup>220</sup>; RFC 5545 RRULE: https://datatracker.ietf.org/doc/html/rfc5545<sup>228</sup>; MCP Specification: https://modelcontextprotocol.info/specification/<sup>7</sup>; PostgreSQL 18 & 19 Releases: https://www.postgresql.org/docs/18/release-18.html<sup>14</sup>, https://www.postgresql.org/docs/current/release-19.html<sup>16</sup>; PG RLS Docs & PG 18.7 Benchmark: https://www.postgresql.org/docs/current/ddl-rowsecurity.html<sup>229</sup>, https://keplaris.com/blogs/postgres-rls-performance<sup>196</sup>; PHP Pdo\Pgsql & 8.5 Features: https://www.php.net/manual/en/class.pdo-pgsql.php<sup>230</sup>, https://www.php.net/manual/en/migration85.new-features.php<sup>5</sup>; Laravel Releases: https://laravel.com/framework/docs/releases<sup>1</sup>; CI Tools: https://github.com/oasdiff/oasdiff<sup>218</sup>, https://github.com/larastan/larastan/blob/3.x/docs/rules.md<sup>189</sup>, https://github.com/shipmonk-rnd/phpstan-rules<sup>190</sup> |
| **Лицензии и CVE (Zero-AGPL/Zero-Royalty)** | SheetJS CVE-2023-30533: https://www.cve.org/CVERecord?id=CVE-2023-30533<sup>26</sup>; Mammoth CVE-2025-11849: https://www.cve.org/CVERecord?id=CVE-2025-11849<sup>27</sup>; MinIO AGPLv3 Archive: https://github.com/minio/minio/issues/19808<sup>23</sup>; Mercure AGPLv3: https://mercure.rocks/docs/reference/license<sup>24</sup>; Univer Apache-2.0: https://github.com/dream-num/univer<sup>29</sup>; OSM ODbL Legal FAQ: https://osmfoundation.org/wiki/Licence/Licence_and_Legal_FAQ<sup>31</sup> |

#### Источники

1.  Release Notes \| Laravel 13.x - The clean stack for Artisans and agents, [<u>https://laravel.com/framework/docs/releases</u>](https://laravel.com/framework/docs/releases)

2.  PHP 8.6 is released! - Laravel News, [<u>https://laravel-news.com/php-8-6-release-day</u>](https://laravel-news.com/php-8-6-release-day)

3.  PHP 8.6 Is Here: Six Features You Will Actually Use in Laravel, [<u>https://www.ignathedev.com/en/blog/php-8-6-new-features-laravel</u>](https://www.ignathedev.com/en/blog/php-8-6-new-features-laravel)

4.  PostgreSQL PDO Driver (PDO_PGSQL) - PHP, [<u>https://www.php.net/manual/en/ref.pdo-pgsql.php</u>](https://www.php.net/manual/en/ref.pdo-pgsql.php)

5.  New Features - Manual - PHP, [<u>https://www.php.net/manual/en/migration85.new-features.php</u>](https://www.php.net/manual/en/migration85.new-features.php)

6.  Deprecated Features - Manual - PHP, [<u>https://www.php.net/manual/en/migration85.deprecated.php</u>](https://www.php.net/manual/en/migration85.deprecated.php)

7.  Model Context Protocol Specification, [<u>https://modelcontextprotocol.info/specification/</u>](https://modelcontextprotocol.info/specification/)

8.  MCP Specification Version History and Changelog - eSEOspace, [<u>https://eseospace.com/blog/mcp-specification-changelog/</u>](https://eseospace.com/blog/mcp-specification-changelog/)

9.  The Future is Stateless: MCP 2026 Draft Spec Arrives in MCP Toolbox, [<u>https://medium.com/google-cloud/the-future-is-stateless-mcp-2026-draft-spec-arrives-in-mcp-toolbox-1c993fe00a28</u>](https://medium.com/google-cloud/the-future-is-stateless-mcp-2026-draft-spec-arrives-in-mcp-toolbox-1c993fe00a28)

10. MCP Timeline: Launch, Linux Foundation and Every Spec Revision, [<u>https://mcptest.io/learn/mcp-protocol-timeline</u>](https://mcptest.io/learn/mcp-protocol-timeline)

11. Server Card Charter - Model Context Protocol, [<u>https://modelcontextprotocol.io/community/working-groups/server-card</u>](https://modelcontextprotocol.io/community/working-groups/server-card)

12. SSE vs Streamable HTTP: Why MCP Switched Transport Protocols, [<u>https://brightdata.com/blog/ai/sse-vs-streamable-http</u>](https://brightdata.com/blog/ai/sse-vs-streamable-http)

13. feat: Support MCP spec revision 2026-07-28 · Issue \#3952 - GitHub, [<u>https://github.com/docker/docker-agent/issues/3952</u>](https://github.com/docker/docker-agent/issues/3952)

14. Documentation: 18: E.7. Release 18 - PostgreSQL, [<u>https://www.postgresql.org/docs/18/release-18.html</u>](https://www.postgresql.org/docs/18/release-18.html)

15. PostgreSQL 18 Features That Matter, and What PostgreSQL 19 Is, [<u>https://medium.com/@antoniodipinto/postgresql-18-features-that-matter-and-what-postgresql-19-is-adding-70e4c8bd5b7d</u>](https://medium.com/@antoniodipinto/postgresql-18-features-that-matter-and-what-postgresql-19-is-adding-70e4c8bd5b7d)

16. Documentation: 19: E.1. Release 19 - PostgreSQL, [<u>https://www.postgresql.org/docs/current/release-19.html</u>](https://www.postgresql.org/docs/current/release-19.html)

17. С 1 сентября 2025 года подлежат применению новые, [<u>https://www.consultant.ru/law/hotdocs/90337.html</u>](https://www.consultant.ru/law/hotdocs/90337.html)

18. Ужесточена трансграничная передача персональных данных., [<u>https://www.garant.ru/hotlaw/federal/2181149/</u>](https://www.garant.ru/hotlaw/federal/2181149/)

19. Нейросети и 152-ФЗ в 2026: какие данные отправлять в ChatGPT, [<u>https://dnateam.ru/blog/neyroseti-i-152-fz-kakie-dannye-mozhno-otpravlyat-v-chatgpt-yandexgpt-i-gigachat/</u>](https://dnateam.ru/blog/neyroseti-i-152-fz-kakie-dannye-mozhno-otpravlyat-v-chatgpt-yandexgpt-i-gigachat/)

20. 152-ФЗ о персональных данных с изменениями на 2026, [<u>https://1ps.ru/blog/dirs/2025/kak-ne-popast-na-millionyi-razbiraem-novyie-trebovaniya-po-obrabotke-personalnyix-dannyix/</u>](https://1ps.ru/blog/dirs/2025/kak-ne-popast-na-millionyi-razbiraem-novyie-trebovaniya-po-obrabotke-personalnyix-dannyix/)

21. Трансграничная передача персональных данных в 2025 году, [<u>https://4rome.ru/blog/transgranichnaya-peredacha-personalnykh-dannykh-v-2025-godu-kak-izbezhat-shtrafov-i-sokhranit-doveri/</u>](https://4rome.ru/blog/transgranichnaya-peredacha-personalnykh-dannykh-v-2025-godu-kak-izbezhat-shtrafov-i-sokhranit-doveri/)

22. spcl/minio-archive - GitHub, [<u>https://github.com/spcl/minio-archive</u>](https://github.com/spcl/minio-archive)

23. About Minio deployment and the AGPLv3 license. \#19808 - GitHub, [<u>https://github.com/minio/minio/issues/19808</u>](https://github.com/minio/minio/issues/19808)

24. Mercure.rocks hub license: AGPL-3.0 and commercial options, [<u>https://mercure.rocks/docs/reference/license</u>](https://mercure.rocks/docs/reference/license)

25. npm xlsx: Security Review and Safe Usage (SheetJS) - Safeguard.sh, [<u>https://safeguard.sh/resources/blog/npm-xlsx</u>](https://safeguard.sh/resources/blog/npm-xlsx)

26. CVE-2023-30533 - CVE Record, [<u>https://www.cve.org/CVERecord?id=CVE-2023-30533</u>](https://www.cve.org/CVERecord?id=CVE-2023-30533)

27. CVE-2025-11849 - CVE Record, [<u>https://www.cve.org/CVERecord?id=CVE-2025-11849</u>](https://www.cve.org/CVERecord?id=CVE-2025-11849)

28. mammoth - npm package \| Aikido Intel, [<u>https://intel.aikido.dev/packages/npm/mammoth</u>](https://intel.aikido.dev/packages/npm/mammoth)

29. dream-num/univer: Build your own AI office with Univer Office SDK, [<u>https://github.com/dream-num/univer</u>](https://github.com/dream-num/univer)

30. univer-workspace \| The Open Source Drop, [<u>https://www.opensourcedrop.com/tools/dream-num/univer-workspace</u>](https://www.opensourcedrop.com/tools/dream-num/univer-workspace)

31. Licence/Licence and Legal FAQ - OpenStreetMap Foundation, [<u>https://osmfoundation.org/wiki/Licence/Licence_and_Legal_FAQ</u>](https://osmfoundation.org/wiki/Licence/Licence_and_Legal_FAQ)

32. Nominatim Usage Policy (aka Geocoding Policy) - OSMF Operations, [<u>https://operations.osmfoundation.org/policies/nominatim/</u>](https://operations.osmfoundation.org/policies/nominatim/)

33. Potential violation of ODbL · Issue \#11138 · organicmaps ... - GitHub, [<u>https://github.com/organicmaps/organicmaps/issues/11138</u>](https://github.com/organicmaps/organicmaps/issues/11138)

34. Смарт-процесс или сделка в Битрикс24 \| ЛИДКОМ - lidkom, [<u>https://lidkom.ru/smart-process-ili-sdelka/</u>](https://lidkom.ru/smart-process-ili-sdelka/)

35. Не так страшен Битрикс24, как о нем говорят: практический опыт, [<u>https://habr.com/ru/companies/kislorod/articles/904166/</u>](https://habr.com/ru/companies/kislorod/articles/904166/)

36. Битрикс24 тормозит: 10 причин и план действий, [<u>https://itforprof.com/platformy/bitriks24-tormozit/</u>](https://itforprof.com/platformy/bitriks24-tormozit/)

37. Описание - Bitrix24: Книга разработчика, [<u>https://bx24devbook.website.yandexcloud.net/Modul_CRM/Smart_processy/Opisanie.html</u>](https://bx24devbook.website.yandexcloud.net/Modul_CRM/Smart_processy/Opisanie.html)

38. Классы::TypeTable - 1С-Битрикс, [<u>https://dev.1c-bitrix.ru/api_d7/bitrix/crm/dynamic/lib/typetable.php</u>](https://dev.1c-bitrix.ru/api_d7/bitrix/crm/dynamic/lib/typetable.php)

39. [<u>https://habr.com/ru/companies/otus/articles/1029706/</u>](https://habr.com/ru/companies/otus/articles/1029706/)

40. Timeline::TimelineEntry - 1С-Битрикс, [<u>https://dev.1c-bitrix.ru/api_d7/bitrix/crm/timeline/timelineentry.php</u>](https://dev.1c-bitrix.ru/api_d7/bitrix/crm/timeline/timelineentry.php)

41. Быстро удаляем все таблицы в базе данный - Веб-студия КоЛайн, [<u>https://colain.ru/articles/infokoding/bystro-udalyaem-vse-tablitsy-v-baze-dannyy/</u>](https://colain.ru/articles/infokoding/bystro-udalyaem-vse-tablitsy-v-baze-dannyy/)

42. База данных Битрикс24 разрослась? Почему ваш портал, [<u>https://solar.bi/blog/bitrix24/baza-dannykh-bitriks24-razroslas-pochemu-vash-portal-tormozit-i-kak-eto-ispravit-za-vykhodnye/</u>](https://solar.bi/blog/bitrix24/baza-dannykh-bitriks24-razroslas-pochemu-vash-portal-tormozit-i-kak-eto-ispravit-za-vykhodnye/)

43. Как выборочно переместить файлы модуля «Диск» Битрикс 24 в, [<u>https://vc.ru/dev/3031096-peremeshchenie-faylov-zapisi-zvonkov-v-bitrix-24-na-otdelnyy-disk</u>](https://vc.ru/dev/3031096-peremeshchenie-faylov-zapisi-zvonkov-v-bitrix-24-na-otdelnyy-disk)

44. Автоматические задания БП (Сделки, лиды, смарт-процессы), [<u>https://www.bitrix24.ru/apps/app/intogroup.avtomaticheskie_zadaniya_bp_sdelki_lidy_smart_protsesy/</u>](https://www.bitrix24.ru/apps/app/intogroup.avtomaticheskie_zadaniya_bp_sdelki_lidy_smart_protsesy/)

45. [<u>https://habr.com/ru/companies/otus/articles/1018096/</u>](https://habr.com/ru/companies/otus/articles/1018096/)

46. Полезное - 7sites - внедрение Битрикс24, [<u>https://7sites.ru/news/poleznoe/</u>](https://7sites.ru/news/poleznoe/)

47. Kommo API & Integrations: Connect Kommo to Your Tools, [<u>https://logautomate.com/blog/kommo-api-integrations</u>](https://logautomate.com/blog/kommo-api-integrations)

48. Custom fields list of a catalog - Kommo for developers, [<u>https://developers.kommo.com/reference/custom-fields-list-of-list</u>](https://developers.kommo.com/reference/custom-fields-list-of-list)

49. Limitations - Kommo for developers, [<u>https://developers.kommo.com/docs/limitations</u>](https://developers.kommo.com/docs/limitations)

50. Lead Capture - Kommo for developers, [<u>https://developers.kommo.com/docs/lead-capture</u>](https://developers.kommo.com/docs/lead-capture)

51. Kommo (amoCRM) Implementation - QazMarketing.kz, [<u>https://qazmarketing.kz/en/kommo-implementation/</u>](https://qazmarketing.kz/en/kommo-implementation/)

52. PostgreSQL Tuning for Odoo (2026 Guide) - OEC.sh, [<u>https://oec.sh/blog/postgresql-tuning-odoo</u>](https://oec.sh/blog/postgresql-tuning-odoo)

53. Meet Odoo 20 \| New Features, AI Updates & Release Highlights, [<u>https://muchconsulting.com/blog/odoo-2/odoo-20-186</u>](https://muchconsulting.com/blog/odoo-2/odoo-20-186)

54. inheritance problem - Odoo, [<u>https://www.odoo.com/forum/help-1/inheritance-problem-290229</u>](https://www.odoo.com/forum/help-1/inheritance-problem-290229)

55. Odoo 15 Inherit "product.product" get issue bad query: ALTER, [<u>https://www.odoo.com/forum/help-1/odoo-15-inherit-product-product-get-issue-bad-query-alter-table-product-product-alter-column-base-unit-count-drop-not-null-200652</u>](https://www.odoo.com/forum/help-1/odoo-15-inherit-product-product-get-issue-bad-query-alter-table-product-product-alter-column-base-unit-count-drop-not-null-200652)

56. [<u>https://www.odoo.com/documentation/20.0/developer/reference/backend/orm.html</u>](https://www.odoo.com/documentation/20.0/developer/reference/backend/orm.html)

57. Odoo + Cursor AI: Vibe Code Your ERP (2026) \| OEC.sh Guides, [<u>https://oec.sh/guides/odoo-cursor</u>](https://oec.sh/guides/odoo-cursor)

58. Migrate Custom Modules to Odoo 19 Safely - Octura Solutions, [<u>https://octurasolutions.com/resources/odoo-19-module-migration-scripts-upgrade-custom-modules-across-versions</u>](https://octurasolutions.com/resources/odoo-19-module-migration-scripts-upgrade-custom-modules-across-versions)

59. odoo-openupgrade-wizard - PyPI, [<u>https://pypi.org/project/odoo-openupgrade-wizard/</u>](https://pypi.org/project/odoo-openupgrade-wizard/)

60. What Are Key Mixins & Classes in Odoo 18 - Cybrosys Technologies, [<u>https://www.cybrosys.com/blog/what-are-key-mixins-and-classes-in-odoo-18</u>](https://www.cybrosys.com/blog/what-are-key-mixins-and-classes-in-odoo-18)

61. Everything You Need to Know About Mixins in Odoo 19, [<u>https://www.cybrosys.com/blog/everything-you-need-to-know-about-mixins-in-odoo-19</u>](https://www.cybrosys.com/blog/everything-you-need-to-know-about-mixins-in-odoo-19)

62. Odoo Slow List View on Large Table — How to Fix It in 2026, [<u>https://ecosire.com/blog/odoo-fix-slow-list-view-large-table</u>](https://ecosire.com/blog/odoo-fix-slow-list-view-large-table)

63. Slow Deletes on Large Relational Models - Odoo, [<u>https://www.odoo.com/forum/help-1/odoo-performance-discussion-slow-deletes-on-large-relational-models-301821</u>](https://www.odoo.com/forum/help-1/odoo-performance-discussion-slow-deletes-on-large-relational-models-301821)

64. Odoo 20 AI Features: What They Actually Do - AAKoryx Consulting, [<u>https://www.aakoryx.com/insights/odoo-20-ai-features</u>](https://www.aakoryx.com/insights/odoo-20-ai-features)

65. Objects - Twenty Documentation, [<u>https://docs.twenty.com/user-guide/data-model/capabilities/objects</u>](https://docs.twenty.com/user-guide/data-model/capabilities/objects)

66. Twenty: Building a CRM where the data model is runtime, not code, [<u>https://www.codeline.co/thoughts/repo-review/2024/twenty-open-source-crm</u>](https://www.codeline.co/thoughts/repo-review/2024/twenty-open-source-crm)

67. Key Features - Twenty Documentation, [<u>https://docs.twenty.com/getting-started/key-features</u>](https://docs.twenty.com/getting-started/key-features)

68. Twenty CRM - Helm chart - Artifact Hub, [<u>https://artifacthub.io/packages/helm/twentycrm/twentycrm</u>](https://artifacthub.io/packages/helm/twentycrm/twentycrm)

69. CLI for Twenty CRM with 100% API coverage - GitHub, [<u>https://github.com/salmonumbrella/twenty-cli</u>](https://github.com/salmonumbrella/twenty-cli)

70. Syncing & recovery - Twenty Documentation, [<u>https://docs.twenty.com/developers/extend/apps/operations/sync-and-recovery</u>](https://docs.twenty.com/developers/extend/apps/operations/sync-and-recovery)

71. Self-hosted Twenty v2.54.0: CRM unusable after upgrade, frontend, [<u>https://github.com/twentyhq/twenty/issues/29367</u>](https://github.com/twentyhq/twenty/issues/29367)

72. Support opt-in custom objects on existing morph junction relations, [<u>https://github.com/twentyhq/core-team-issues/issues/2808</u>](https://github.com/twentyhq/core-team-issues/issues/2808)

73. Many to Many relation type · Issue \#796 · twentyhq/core-team-issues, [<u>https://github.com/twentyhq/core-team-issues/issues/796</u>](https://github.com/twentyhq/core-team-issues/issues/796)

74. Upgrade advice for early adopters · Issue \#23225 · twentyhq/twenty, [<u>https://github.com/twentyhq/twenty/issues/23225</u>](https://github.com/twentyhq/twenty/issues/23225)

75. \[Workflow\] Create Record update is not reliable (not a bug) \#14217, [<u>https://github.com/twentyhq/twenty/issues/14217</u>](https://github.com/twentyhq/twenty/issues/14217)

76. Metadata - EspoCRM Documentation, [<u>https://docs.espocrm.com/development/metadata/</u>](https://docs.espocrm.com/development/metadata/)

77. Custom Entity Type - EspoCRM Documentation, [<u>https://docs.espocrm.com/development/custom-entity-type/</u>](https://docs.espocrm.com/development/custom-entity-type/)

78. Stream - EspoCRM Documentation, [<u>https://docs.espocrm.com/user-guide/stream/</u>](https://docs.espocrm.com/user-guide/stream/)

79. Upgrade 10.0.12 -\> 10.1.1 from the UI fails - EspoCRM Forum, [<u>https://forum.espocrm.com/forum/installation-and-upgrade-help/128608-upgrade-10-0-12-10-1-1-from-the-ui-fails</u>](https://forum.espocrm.com/forum/installation-and-upgrade-help/128608-upgrade-10-0-12-10-1-1-from-the-ui-fails)

80. Advanced Pack Release Notes - EspoCRM, [<u>https://www.espocrm.com/extensions/advanced-pack/release-notes/</u>](https://www.espocrm.com/extensions/advanced-pack/release-notes/)

81. Entity Manager: Parameter to preserve audit log · Issue \#3176 - GitHub, [<u>https://github.com/espocrm/espocrm/issues/3176</u>](https://github.com/espocrm/espocrm/issues/3176)

82. Workflows - EspoCRM Documentation, [<u>https://docs.espocrm.com/administration/workflows/</u>](https://docs.espocrm.com/administration/workflows/)

83. Business Process Management - EspoCRM Documentation, [<u>https://docs.espocrm.com/administration/bpm/</u>](https://docs.espocrm.com/administration/bpm/)

84. Business Process Management (BPM) - EspoCRM, [<u>https://www.espocrm.com/features/bpm/</u>](https://www.espocrm.com/features/bpm/)

85. Sales Software Pricing - HubSpot, [<u>https://www.hubspot.com/pricing/sales</u>](https://www.hubspot.com/pricing/sales)

86. Customer Platform Pricing - HubSpot, [<u>https://www.hubspot.com/pricing/suite</u>](https://www.hubspot.com/pricing/suite)

87. Configure associations - HubSpot docs, [<u>https://developers.hubspot.com/docs/api-reference/2026-03/crm/associations/associations-schema/guide</u>](https://developers.hubspot.com/docs/api-reference/2026-03/crm/associations/associations-schema/guide)

88. Custom Object Records API - HubSpot docs, [<u>https://developers.hubspot.com/docs/api-reference/latest/crm/objects/custom-objects/guide</u>](https://developers.hubspot.com/docs/api-reference/latest/crm/objects/custom-objects/guide)

89. HubSpot custom object limits by plan - Oneprofile, [<u>https://www.getoneprofile.ai/tools/hubspot-custom-object-limits</u>](https://www.getoneprofile.ai/tools/hubspot-custom-object-limits)

90. HubSpot MCP Server and Breeze Agent Builder Guide 2026 - Insyrge, [<u>https://insyrge.com/blogs/hubspot-mcp-server-and-breeze-agent-builder-guide-2026</u>](https://insyrge.com/blogs/hubspot-mcp-server-and-breeze-agent-builder-guide-2026)

91. Set limits for record associations - HubSpot Knowledge Base, [<u>https://knowledge.hubspot.com/object-settings/set-limits-for-record-associations</u>](https://knowledge.hubspot.com/object-settings/set-limits-for-record-associations)

92. HubSpot Association Labels: API Guide, Limits & Tiers, [<u>https://triotechsystems.com/blog/association-labels-in-hubspot-a-guide-for-developers/</u>](https://triotechsystems.com/blog/association-labels-in-hubspot-a-guide-for-developers/)

93. API usage guidelines and limits - HubSpot docs, [<u>https://developers.hubspot.com/docs/developer-tooling/platform/usage-guidelines</u>](https://developers.hubspot.com/docs/developer-tooling/platform/usage-guidelines)

94. /crm/v3/objects/engagements Endpoint - APIs & Integrations, [<u>https://community.hubspot.com/t/crm-v3-objects-engagements-endpoint/142301</u>](https://community.hubspot.com/t/crm-v3-objects-engagements-endpoint/142301)

95. Engagements \| Communications - HubSpot docs, [<u>https://developers.hubspot.com/docs/api-reference/legacy/crm/objects/communications/guide</u>](https://developers.hubspot.com/docs/api-reference/legacy/crm/objects/communications/guide)

96. HubSpot MCP Server: 4 Limits to Know Before You Connect, [<u>https://fluidcrm.io/blog/hubspot-mcp/</u>](https://fluidcrm.io/blog/hubspot-mcp/)

97. Activities \| Notes - HubSpot docs, [<u>https://developers.hubspot.com/docs/api-reference/legacy/crm/activities/notes/guide</u>](https://developers.hubspot.com/docs/api-reference/legacy/crm/activities/notes/guide)

98. Engagement (Meetings, Notes, Calls, etc.) - APIs & Integrations, [<u>https://community.hubspot.com/t/engagement-meetings-notes-calls-etc/129585</u>](https://community.hubspot.com/t/engagement-meetings-notes-calls-etc/129585)

99. Platform Multitenant Architecture \| Get Started with Fundamentals, [<u>https://architect.salesforce.com/docs/architect/fundamentals/guide/platform-multitenant-architecture.html</u>](https://architect.salesforce.com/docs/architect/fundamentals/guide/platform-multitenant-architecture.html)

100. Multi Tenant Architecture - developer.force.com, [<u>https://developer.salesforce.com/ja/wiki/multi_tenant_architecture</u>](https://developer.salesforce.com/ja/wiki/multi_tenant_architecture)

101. Agentforce: Pricing, Trust Layer and Governance - SysArt, [<u>https://sysart.consulting/insights/agentforce-governance/</u>](https://sysart.consulting/insights/agentforce-governance/)

102. Salesforce Database Architecture: A Multi-Tenant Deep Dive \| Cirra AI, [<u>https://cirra.ai/articles/salesforce-database-architecture-explained</u>](https://cirra.ai/articles/salesforce-database-architecture-explained)

103. Multi-Tenant Optimization in Salesforce Cloud: A Dynamic Resource, [<u>https://www.ijsat.org/papers/2024/4/6071.pdf</u>](https://www.ijsat.org/papers/2024/4/6071.pdf)

104. Components Available in Second-Generation Managed Packages, [<u>https://developer.salesforce.com/docs/platform/pkg2-dev/guide/packaging-packageable-components.html</u>](https://developer.salesforce.com/docs/platform/pkg2-dev/guide/packaging-packageable-components.html)

105. Salesforce Data Skew Optimization Guide - dgt27, [<u>https://dgt27.com/blog/salesforce-data-skew/</u>](https://dgt27.com/blog/salesforce-data-skew/)

106. Create a Formula field on the Activity object for Report groupings, [<u>https://help.salesforce.com/s/articleView?id=000397158&language=en_US&type=1</u>](https://help.salesforce.com/s/articleView?id=000397158&language=en_US&type=1)

107. Relate WhoId on a task Record with a new custom object, [<u>https://salesforce.stackexchange.com/questions/391234/relate-whoid-on-a-task-record-with-a-new-custom-object</u>](https://salesforce.stackexchange.com/questions/391234/relate-whoid-on-a-task-record-with-a-new-custom-object)

108. FeedItem \| Object Reference for the Salesforce Platform, [<u>https://developer.salesforce.com/docs/platform/object-reference/references/standard-objects/object-feeditem.html</u>](https://developer.salesforce.com/docs/platform/object-reference/references/standard-objects/object-feeditem.html)

109. ContentDocument, ContentVersion & ContentDocumentLink, [<u>https://help.salesforce.com/s/articleView?id=005314319&language=en_US&type=1</u>](https://help.salesforce.com/s/articleView?id=005314319&language=en_US&type=1)

110. Agentforce at scale: Fix limits, timeouts & data issues - Atrium AI, [<u>https://atrium.ai/resources/agentforce-limitations-developer-workarounds/</u>](https://atrium.ai/resources/agentforce-limitations-developer-workarounds/)

111. Concepts – Linear Docs, [<u>https://linear.app/docs/conceptual-model</u>](https://linear.app/docs/conceptual-model)

112. Plane Docs \| Plane, [<u>https://docs.plane.so/</u>](https://docs.plane.so/)

113. Choosing Plane Projects, Modules, Cycles, and Initiatives by what, [<u>https://dev.to/hirodeath/choosing-plane-projects-modules-cycles-and-initiatives-by-what-needs-to-be-finished-1666</u>](https://dev.to/hirodeath/choosing-plane-projects-modules-cycles-and-initiatives-by-what-needs-to-be-finished-1666)

114. Users erratically getting CancelledError with Django ASGI, [<u>https://stackoverflow.com/questions/74013921/users-erratically-getting-cancellederror-with-django-asgi</u>](https://stackoverflow.com/questions/74013921/users-erratically-getting-cancellederror-with-django-asgi)

115. Getting started – Linear Developers, [<u>https://linear.app/developers/graphql</u>](https://linear.app/developers/graphql)

116. How Linear's Sync Engine Works: The Architecture Behind, [<u>https://daily.dev/posts/s3vvxcqaa</u>](https://daily.dev/posts/s3vvxcqaa)

117. Interaction Best Practices – Linear Developers, [<u>https://linear.app/developers/agent-best-practices</u>](https://linear.app/developers/agent-best-practices)

118. Work item properties - Plane Docs, [<u>https://docs.plane.so/work-items/work-item-properties</u>](https://docs.plane.so/work-items/work-item-properties)

119. Define relation types for work items - Plane Docs, [<u>https://docs.plane.so/work-items/custom-relations</u>](https://docs.plane.so/work-items/custom-relations)

120. Linear Integration - Agent Jam, [<u>https://www.agentjam.co/integrations/linear</u>](https://www.agentjam.co/integrations/linear)

121. Create and manage timeline dependencies in Plane, [<u>https://docs.plane.so/core-concepts/issues/timeline-dependency</u>](https://docs.plane.so/core-concepts/issues/timeline-dependency)

122. Schema \| Linear API@current - Apollo Studio, [<u>https://studio.apollographql.com/public/Linear-API/variant/current/schema/reference/objects/WorkflowState?query=users</u>](https://studio.apollographql.com/public/Linear-API/variant/current/schema/reference/objects/WorkflowState?query=users)

123. Schema \| Linear API@current - Apollo Studio, [<u>https://studio.apollographql.com/public/Linear-API/variant/current/schema/reference/objects/mutation</u>](https://studio.apollographql.com/public/Linear-API/variant/current/schema/reference/objects/mutation)

124. Work Item States - Plane Docs, [<u>https://docs.plane.so/core-concepts/issues/states</u>](https://docs.plane.so/core-concepts/issues/states)

125. Herding elephants: Lessons learned from sharding Postgres at Notion, [<u>https://www.notion.com/blog/sharding-postgres-at-notion</u>](https://www.notion.com/blog/sharding-postgres-at-notion)

126. How Notion Stores Pages, Blocks and Databases, [<u>https://www.benjamindickman.com/blog/how-notion-stores-pages-blocks-and-databases/</u>](https://www.benjamindickman.com/blog/how-notion-stores-pages-blocks-and-databases/)

127. The data model behind Notion's flexibility, [<u>https://www.notion.com/blog/data-model-behind-notion</u>](https://www.notion.com/blog/data-model-behind-notion)

128. Building and scaling Notion's data lake, [<u>https://www.notion.com/blog/building-and-scaling-notions-data-lake</u>](https://www.notion.com/blog/building-and-scaling-notions-data-lake)

129. The Great Re-shard: adding Postgres capacity (again) with ... - Notion, [<u>https://www.notion.com/blog/the-great-re-shard</u>](https://www.notion.com/blog/the-great-re-shard)

130. Is the Notion MCP safe? Risks, permissions and safe setup - AccuroAI, [<u>https://accuroai.co/mcp-servers/notion</u>](https://accuroai.co/mcp-servers/notion)

131. Как настроить права доступа к структуре компании - Поддержка24, [<u>https://helpdesk.bitrix24.ru/open/23274718/</u>](https://helpdesk.bitrix24.ru/open/23274718/)

132. Проблемы с доступом после изменения структуры компании, [<u>https://helpdesk.bitrix24.ru/open/1820477/</u>](https://helpdesk.bitrix24.ru/open/1820477/)

133. Права доступа к задачам в Битрикс24 в 2026: инструкция по, [<u>https://b24.org.ru/prava-dostupa-k-zadacham-v-bitriks24-v-2025/</u>](https://b24.org.ru/prava-dostupa-k-zadacham-v-bitriks24-v-2025/)

134. Настройка прав доступа в Bitrix24: лучшие практики для больших, [<u>https://techin.by/blog/nastroyka-prav-dostupa-v-bitrix24-luchshie-praktiki-dlya-bolshikh-i-malykh-komand/</u>](https://techin.by/blog/nastroyka-prav-dostupa-v-bitrix24-luchshie-praktiki-dlya-bolshikh-i-malykh-komand/)

135. Как настроить права доступа к делам в CRM - Поддержка24, [<u>https://helpdesk.bitrix24.ru/open/27844326/</u>](https://helpdesk.bitrix24.ru/open/27844326/)

136. Задачи:Access - 1С-Битрикс, [<u>https://dev.1c-bitrix.ru/api_d7/bitrix/tasks/access/index.php</u>](https://dev.1c-bitrix.ru/api_d7/bitrix/tasks/access/index.php)

137. Исходный файл C:/bitrix/modules/socialnetwork/lib ... - 1C-Bitrix, [<u>https://www.doc.budagov.ru/logright_8php_source.html</u>](https://www.doc.budagov.ru/logright_8php_source.html)

138. AI-агенты в Битрикс24: настройка, сценарии и применение в 2026, [<u>https://b24.infoservice.ru/blog/ai-agenty-v-bitriks24-v-2026-godu</u>](https://b24.infoservice.ru/blog/ai-agenty-v-bitriks24-v-2026-godu)

139. Ограничение на запуск бизнес-процессов в CRM - Поддержка24, [<u>https://helpdesk.bitrix24.ru/open/22314594/</u>](https://helpdesk.bitrix24.ru/open/22314594/)

140. Ограничение на количество запросов к BitrixGPT в коробочной, [<u>https://helpdesk.bitrix24.ru/open/24736310/</u>](https://helpdesk.bitrix24.ru/open/24736310/)

141. [<u>https://helpdesk.bitrix24.ru/open/27050746/</u>](https://helpdesk.bitrix24.ru/open/27050746/)

142. [<u>https://habr.com/ru/companies/bitrix/articles/1065214/</u>](https://habr.com/ru/companies/bitrix/articles/1065214/)

143. [<u>https://habr.com/ru/articles/1021044/</u>](https://habr.com/ru/articles/1021044/)

144. Custom fields and field groups - Kommo for developers, [<u>https://developers.kommo.com/reference/custom-fields</u>](https://developers.kommo.com/reference/custom-fields)

145. Set permissions and access levels in Kommo, [<u>https://support.kommo.com/docs/set-permissions</u>](https://support.kommo.com/docs/set-permissions)

146. Set up user permissions for pipelines - Kommo Knowledge base, [<u>https://support.kommo.com/docs/set-up-user-permissions-for-pipeline</u>](https://support.kommo.com/docs/set-up-user-permissions-for-pipeline)

147. Поля и группы полей - amoCRM, [<u>https://www.amocrm.ru/developers/content/crm_platform/custom-fields</u>](https://www.amocrm.ru/developers/content/crm_platform/custom-fields)

148. Kommo plans limits overview, [<u>https://support.kommo.com/docs/plans-limits</u>](https://support.kommo.com/docs/plans-limits)

149. Быстрые настройки \| Лимиты - YouTube, [<u>https://www.youtube.com/watch?v=YXNc_4f5s-I</u>](https://www.youtube.com/watch?v=YXNc_4f5s-I)

150. Kommo MCP Connector for Claude, ChatGPT & Copilot, [<u>https://anythingmcp.com/marketplace/kommo</u>](https://anythingmcp.com/marketplace/kommo)

151. Kommo MCP Server: Leads, Contacts and Tasks - AnythingMCP, [<u>https://anythingmcp.com/guides/kommo-to-mcp</u>](https://anythingmcp.com/guides/kommo-to-mcp)

152. Обязательные поля в amoCRM: как настроить и контролировать, [<u>https://amoprofi.ru/blog/obyazatelnye-polya-v-amocrm</u>](https://amoprofi.ru/blog/obyazatelnye-polya-v-amocrm)

153. Odoo Performance Optimization Guide: ORM, PostgreSQL ... - Ksolves, [<u>https://www.ksolves.com/blog/odoo/odoo-performance-optimization-guide</u>](https://www.ksolves.com/blog/odoo/odoo-performance-optimization-guide)

154. Security in Odoo — Odoo 17.0 documentation, [<u>https://www.odoo.com/documentation/17.0/th/developer/reference/backend/security.html</u>](https://www.odoo.com/documentation/17.0/th/developer/reference/backend/security.html)

155. What's New in Odoo 20 AI? Key Features and Updates, [<u>https://www.cybrosys.com/blog/whats-new-in-odoo-20-ai-key-features-and-updates</u>](https://www.cybrosys.com/blog/whats-new-in-odoo-20-ai-key-features-and-updates)

156. Permissions & Access - Twenty Documentation, [<u>https://docs.twenty.com/user-guide/permissions-access/overview</u>](https://docs.twenty.com/user-guide/permissions-access/overview)

157. Permissions - Twenty Documentation, [<u>https://docs.twenty.com/user-guide/permissions-access/capabilities/permissions</u>](https://docs.twenty.com/user-guide/permissions-access/capabilities/permissions)

158. Twenty CRM MCP: How it Works & Best Alternatives, [<u>https://www.folk.app/articles/twenty-crm-mcp</u>](https://www.folk.app/articles/twenty-crm-mcp)

159. [<u>https://www.buengener-software.de/blog/postgresql-multi-tenant-rls-7-best-practices</u>](https://www.buengener-software.de/blog/postgresql-multi-tenant-rls-7-best-practices)

160. Error while rebuilding database. See log file for details., [<u>https://forum.espocrm.com/forum/international-support/deutschsprachiger-support/89650-error-while-rebuilding-database-see-log-file-for-details</u>](https://forum.espocrm.com/forum/international-support/deutschsprachiger-support/89650-error-while-rebuilding-database-see-log-file-for-details)

161. Implementing multi-tenancy in espocrm, [<u>https://forum.espocrm.com/forum/developer-help/93561-implementing-multi-tenancy-in-espocrm</u>](https://forum.espocrm.com/forum/developer-help/93561-implementing-multi-tenancy-in-espocrm)

162. entityAcl - EspoCRM Documentation, [<u>https://docs.espocrm.com/development/metadata/entity-acl/</u>](https://docs.espocrm.com/development/metadata/entity-acl/)

163. Database pg_depend update failes - EspoCRM Forum, [<u>https://forum.espocrm.com/forum/installation-and-upgrade-help/128558-database-pg_depend-update-failes</u>](https://forum.espocrm.com/forum/installation-and-upgrade-help/128558-database-pg_depend-update-failes)

164. PostgreSQL : Documentation: 9.4: ALTER TABLE, [<u>https://postgrespro.com/docs/postgresql/9.4/sql-altertable</u>](https://postgrespro.com/docs/postgresql/9.4/sql-altertable)

165. HubSpot Pricing 2026: Preise pro Hub, Seat und Bundle - mauttec, [<u>https://mauttec.de/blog/hubspot-pricing/</u>](https://mauttec.de/blog/hubspot-pricing/)

166. Integrate AI tools with the HubSpot MCP server, [<u>https://developers.hubspot.com/docs/apps/developer-platform/build-apps/integrate-with-the-remote-hubspot-mcp-server</u>](https://developers.hubspot.com/docs/apps/developer-platform/build-apps/integrate-with-the-remote-hubspot-mcp-server)

167. HubSpot CRM pricing: What each tier actually costs in 2026 - Clarify, [<u>https://www.clarify.ai/blog/hubspot-crm-pricing</u>](https://www.clarify.ai/blog/hubspot-crm-pricing)

168. HubSpot makes its remote MCP server generally available with write, [<u>https://forgex.ai/news/hubspot-makes-its-remote-mcp-server-generally-available</u>](https://forgex.ai/news/hubspot-makes-its-remote-mcp-server-generally-available)

169. Limit for association count per object id for the batch read, [<u>https://community.hubspot.com/t/limit-for-association-count-per-object-id-for-the-batch-read-associations-endpoint/134271</u>](https://community.hubspot.com/t/limit-for-association-count-per-object-id-for-the-batch-read-associations-endpoint/134271)

170. Restriction Rules - Salesforce Help, [<u>https://help.salesforce.com/s/articleView?language=en_US&id=platform.security_restriction_rule.htm&type=5</u>](https://help.salesforce.com/s/articleView?language=en_US&id=platform.security_restriction_rule.htm&type=5)

171. OpportunityShare \| Object Reference for the Salesforce Platform, [<u>https://developer.salesforce.com/docs/platform/object-reference/references/standard-objects/object-opportunityshare.html</u>](https://developer.salesforce.com/docs/platform/object-reference/references/standard-objects/object-opportunityshare.html)

172. agents, subagents, actions, and the governor-limit collision, [<u>https://mindblaze.ai/blog/agentforce-limits-governor-collision/</u>](https://mindblaze.ai/blog/agentforce-limits-governor-collision/)

173. Agentforce Permissions Explained: Agent Users, Access, and Security, [<u>https://www.salesforceben.com/agentforce-permissions-explained-agent-users-access-and-security/</u>](https://www.salesforceben.com/agentforce-permissions-explained-agent-users-access-and-security/)

174. Data Skew in Salesforce - Why it Matters, [<u>https://www.salesforceben.com/data-skew-in-salesforce-why-it-matters/</u>](https://www.salesforceben.com/data-skew-in-salesforce-why-it-matters/)

175. Salesforce Data Skew - LevelUpSalesforce, [<u>https://levelupsalesforce.com/salesforce-data-skew</u>](https://levelupsalesforce.com/salesforce-data-skew)

176. Private teams – Linear Docs, [<u>https://linear.app/docs/private-teams</u>](https://linear.app/docs/private-teams)

177. Manage projects - Plane Docs, [<u>https://docs.plane.so/core-concepts/projects/overview</u>](https://docs.plane.so/core-concepts/projects/overview)

178. Triage – Linear Docs, [<u>https://linear.app/docs/triage</u>](https://linear.app/docs/triage)

179. Linear MCP: Sync Linear Tickets to Your AI Coding Agent - Unblocked, [<u>https://getunblocked.com/blog/linear-mcp/</u>](https://getunblocked.com/blog/linear-mcp/)

180. which self-hosted Plane CE doesn't expose — older /relations, [<u>https://github.com/makeplane/plane-mcp-server/issues/185</u>](https://github.com/makeplane/plane-mcp-server/issues/185)

181. Security best practices for Agent connections \| Notion Help, [<u>https://www.notion.com/help/security-best-practices-for-agent-connections</u>](https://www.notion.com/help/security-best-practices-for-agent-connections)

182. Use Notion with AI via MCP \| CompanyGPT - innFactory AI Consulting, [<u>https://innfactory.ai/en/services/companygpt/integrations/notion/</u>](https://innfactory.ai/en/services/companygpt/integrations/notion/)

183. PostgreSQL Indexes: Which Type to Use (10M-Row Benchmark), [<u>https://www.alekseialeinikov.com/en/blog/topics/data/postgres-index-types-which-to-use-btree-gin-brin-benchmark</u>](https://www.alekseialeinikov.com/en/blog/topics/data/postgres-index-types-which-to-use-btree-gin-brin-benchmark)

184. PostgreSQL JSONB GIN Indexes: Why Your Queries Are Slow (And, [<u>https://dev.to/polliog/postgresql-jsonb-gin-indexes-why-your-queries-are-slow-and-how-to-fix-them-12a0</u>](https://dev.to/polliog/postgresql-jsonb-gin-indexes-why-your-queries-are-slow-and-how-to-fix-them-12a0)

185. larastan/docs/rules.md at 3.x - GitHub, [<u>https://github.com/larastan/larastan/blob/3.x/docs/rules.md</u>](https://github.com/larastan/larastan/blob/3.x/docs/rules.md)

186. Various extra strict PHPStan rules we found useful in ShipMonk., [<u>https://github.com/shipmonk-rnd/phpstan-rules</u>](https://github.com/shipmonk-rnd/phpstan-rules)

187. Оптимизация всех таблиц бд mysql через консоль - 1С-Битрикс, [<u>https://dev.1c-bitrix.ru/community/forums/forum23/topic99875/</u>](https://dev.1c-bitrix.ru/community/forums/forum23/topic99875/)

188. Тяжелые запросы в mysql — Admin — Форум - Linux.org.ru, [<u>https://www.linux.org.ru/forum/admin/7747037</u>](https://www.linux.org.ru/forum/admin/7747037)

189. Postgresql Ltree performance much worse with GisT index, [<u>https://stackoverflow.com/questions/76352277/postgresql-ltree-performance-much-worse-with-gist-index</u>](https://stackoverflow.com/questions/76352277/postgresql-ltree-performance-much-worse-with-gist-index)

190. ‍♀️ Passing the Baton: Outsmarting Governor Limits with Agentforce, [<u>https://medium.com/@hareesh.achanta/%EF%B8%8F-passing-the-baton-outsmarting-governor-limits-with-agentforce-1257c220de85</u>](https://medium.com/@hareesh.achanta/%EF%B8%8F-passing-the-baton-outsmarting-governor-limits-with-agentforce-1257c220de85)

191. Designing Record Access for Enterprise Scale - Salesforce, [<u>https://resources.docs.salesforce.com/latest/latest/en-us/sfdc/pdf/draes.pdf</u>](https://resources.docs.salesforce.com/latest/latest/en-us/sfdc/pdf/draes.pdf)

192. [<u>https://keplaris.com/blogs/postgres-rls-performance</u>](https://keplaris.com/blogs/postgres-rls-performance)

193. Когда нужен смарт-процесс Битрикс24, а когда хватит задачи, [<u>https://shtab-it.ru/blog/smart-processy-bitriks24/</u>](https://shtab-it.ru/blog/smart-processy-bitriks24/)

194. RLS sounds great until it isn't - PlanetScale, [<u>https://planetscale.com/blog/rls-sounds-great-until-it-isnt</u>](https://planetscale.com/blog/rls-sounds-great-until-it-isnt)

195. the SKIP LOCKED Pitfall, Leases and Fencing Tokens (PostgreSQL), [<u>https://tomodahinata.com/en/blog/outbox-dispatcher-skip-locked-lease-fencing-token-guide</u>](https://tomodahinata.com/en/blog/outbox-dispatcher-skip-locked-lease-fencing-token-guide)

196. Transactional Outbox: a Postgres Ledger, Not a Queue, [<u>https://tiarebalbi.com/en/blog/the-transactional-outbox-is-not-a-queue</u>](https://tiarebalbi.com/en/blog/the-transactional-outbox-is-not-a-queue)

197. Odoo performance: why Odoo is slow and how to fix it - Odotify, [<u>https://odotify.com/blog/odoo-slow-performance/</u>](https://odotify.com/blog/odoo-slow-performance/)

198. AI agent authorization and access control - Vectra AI, [<u>https://www.vectra.ai/topics/ai-agent-authorization</u>](https://www.vectra.ai/topics/ai-agent-authorization)

199. 4\. Recurrence - TaskNotes documentation, [<u>http://tasknotes.dev/spec/04-recurrence/</u>](http://tasknotes.dev/spec/04-recurrence/)

200. 3.8.5.3. Recurrence Rule - iCalendar.org, [<u>https://icalendar.org/iCalendar-RFC-5545/3-8-5-3-recurrence-rule.html</u>](https://icalendar.org/iCalendar-RFC-5545/3-8-5-3-recurrence-rule.html)

201. What's New in PostgreSQL 18 & 19 \| Postgres Edinburgh 2026, [<u>https://vyruss.org/computing/slides/postgresedi/postgresedi_oct_2026_Whats-New-in-PostgreSQL-18-and-19-Elizabeth-Christensen.pdf</u>](https://vyruss.org/computing/slides/postgresedi/postgresedi_oct_2026_Whats-New-in-PostgreSQL-18-and-19-Elizabeth-Christensen.pdf)

202. The Architect's Guide to Bi-Directional API Sync (Without Infinite, [<u>https://truto.one/blog/the-architects-guide-to-bi-directional-api-sync-without-infinite-loops/</u>](https://truto.one/blog/the-architects-guide-to-bi-directional-api-sync-without-infinite-loops/)

203. Work item dependencies overview - Plane Developer Documentation, [<u>https://developers.plane.so/api-reference/v2/work-item-dependencies/overview</u>](https://developers.plane.so/api-reference/v2/work-item-dependencies/overview)

204. Create a work item dependency - Plane Developer Documentation, [<u>https://developers.plane.so/api-reference/v2/work-item-dependencies/create-work-item-dependency</u>](https://developers.plane.so/api-reference/v2/work-item-dependencies/create-work-item-dependency)

205. Documentation: 9.1: System Administration Functions - PostgreSQL, [<u>https://www.postgresql.org/docs/9.1/functions-admin.html</u>](https://www.postgresql.org/docs/9.1/functions-admin.html)

206. PgBouncer, Prepared Statements, and Picking the Right Pool Mode, [<u>https://mikepultz.com/2026/09/pgbouncer-prepared-statements-and-picking-the-right-pool-mode/</u>](https://mikepultz.com/2026/09/pgbouncer-prepared-statements-and-picking-the-right-pool-mode/)

207. Приказ Министерства строительства и жилищно-коммунального, [<u>https://www.garant.ru/products/ipo/prime/doc/413464928/</u>](https://www.garant.ru/products/ipo/prime/doc/413464928/)

208. Практические аспекты перехода на ресурсно-индексный метод., [<u>https://gge.ru/upload/iblock/794/92acz8epmks86x2w4uprfhor2atic6dy/2_3-L.A.-Dyukarev-\_Prakticheskie-aspekty-perekhoda-na-resursno_indeksnyy-metod.-Osobennosti-proverki-dostovernosti-opredeleniya-smetnoy-stoimosti\_.pdf</u>](https://gge.ru/upload/iblock/794/92acz8epmks86x2w4uprfhor2atic6dy/2_3-L.A.-Dyukarev-_Prakticheskie-aspekty-perekhoda-na-resursno_indeksnyy-metod.-Osobennosti-proverki-dostovernosti-opredeleniya-smetnoy-stoimosti_.pdf)

209. Ресурсно-индексный метод - Онлайн справка, [<u>https://help.grandsmeta.ru/resursno-indeksnyj-metod</u>](https://help.grandsmeta.ru/resursno-indeksnyj-metod)

210. Приказ Минстроя России от 23 января 2025 г. №30/пр «, [<u>https://general-smeta.ru/dokumenty-dlya-smetchika/pisma-i-prikazy-minstroya-gosstroya/2497-prikaz-minstroya-rossii-ot-23-yanvarya-2025-g-30-pr-o-vnesenii-izmenenij-v-metodiku-421-pr.html</u>](https://general-smeta.ru/dokumenty-dlya-smetchika/pisma-i-prikazy-minstroya-gosstroya/2497-prikaz-minstroya-rossii-ot-23-yanvarya-2025-g-30-pr-o-vnesenii-izmenenij-v-metodiku-421-pr.html)

211. 3.1.13.2. Особенности создания ресурсной сметы по методике 421, [<u>https://www.1smet.ru/base/section_3/3-1-grand-smeta/3-1-13-resursnyy-sposob-rascheta-i-ego-variatsii/3-1-13-2-osobennosti-sozdaniya-resursnoy-smety-po-metodike-421/</u>](https://www.1smet.ru/base/section_3/3-1-grand-smeta/3-1-13-resursnyy-sposob-rascheta-i-ego-variatsii/3-1-13-2-osobennosti-sozdaniya-resursnoy-smety-po-metodike-421/)

212. HubSpot MCP server: setup, tools and limits - Jetstack AI, [<u>https://jetstack.ai/guides/hubspot-mcp-server/</u>](https://jetstack.ai/guides/hubspot-mcp-server/)

213. Breeze AI assistant: Anyone have ideas to make it read-only?, [<u>https://community.hubspot.com/t/breeze-ai-assistant-anyone-have-ideas-to-make-it-read-only/161012</u>](https://community.hubspot.com/t/breeze-ai-assistant-anyone-have-ideas-to-make-it-read-only/161012)

214. GitHub - oasdiff/oasdiff: OpenAPI Diff and Breaking Changes, [<u>https://github.com/oasdiff/oasdiff</u>](https://github.com/oasdiff/oasdiff)

215. \[Architecture\] Replace custom canonical JSON hashing with RFC, [<u>https://github.com/morluto/flameox/issues/193</u>](https://github.com/morluto/flameox/issues/193)

216. RFC 8785: JSON Canonicalization Scheme (JCS), [<u>https://www.rfc-editor.org/info/rfc8785/</u>](https://www.rfc-editor.org/info/rfc8785/)

217. Agent Interoperability Protocols 2026: MCP, A2A, ACP and the Path, [<u>https://zylos.ai/research/2026-03-26-agent-interoperability-protocols-mcp-a2a-acp-convergence/</u>](https://zylos.ai/research/2026-03-26-agent-interoperability-protocols-mcp-a2a-acp-convergence/)

218. MCP Access Control: Per-Tool RBAC for AI Agents (2026), [<u>https://gingerlabs.ai/blog/mcp-access-control-per-tool-rbac-ai-agents</u>](https://gingerlabs.ai/blog/mcp-access-control-per-tool-rbac-ai-agents)

219. Context optimization for MCP server portals · Changelog, [<u>https://developers.cloudflare.com/changelog/post/2026-03-26-mcp-portal-context-optimization/</u>](https://developers.cloudflare.com/changelog/post/2026-03-26-mcp-portal-context-optimization/)

220. Mixins and Useful Classes — Odoo 20.0 documentation, [<u>https://www.odoo.com/documentation/20.0/developer/reference/backend/mixins.html</u>](https://www.odoo.com/documentation/20.0/developer/reference/backend/mixins.html)

221. OpenUpgrade Library 0.1.dev1+g4c99e7833 documentation, [<u>https://oca.github.io/openupgradelib/API.html</u>](https://oca.github.io/openupgradelib/API.html)

222. MCP server – Linear Docs, [<u>https://linear.app/docs/mcp</u>](https://linear.app/docs/mcp)

223. Parent-Child Data Skew - Salesforce Developers, [<u>https://developer.salesforce.com/docs/platform/draes/guide/draes-object-relationships-parent-child-data-skew.html</u>](https://developer.salesforce.com/docs/platform/draes/guide/draes-object-relationships-parent-child-data-skew.html)

224. RFC 5545 - Internet Calendaring and Scheduling Core Object, [<u>https://datatracker.ietf.org/doc/html/rfc5545</u>](https://datatracker.ietf.org/doc/html/rfc5545)

225. Documentation: 19: 5.10. Row Security Policies - PostgreSQL, [<u>https://www.postgresql.org/docs/current/ddl-rowsecurity.html</u>](https://www.postgresql.org/docs/current/ddl-rowsecurity.html)

226. Pdo\Pgsql - Manual - PHP, [<u>https://www.php.net/manual/en/class.pdo-pgsql.php</u>](https://www.php.net/manual/en/class.pdo-pgsql.php)
