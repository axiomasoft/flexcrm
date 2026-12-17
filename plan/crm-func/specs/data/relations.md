# Связи по владельцам

[Сводная карта](../S01-database.md) · [Существующая схема](existing.md) · [Проектный DDL](../../examples/db/expand.sql)

Сплошные связи ниже обозначают физический FK. Некоторые PK у существующих родителей одиночные с дополнительным scoped UNIQUE; проект использует пару компании и ID там, где она есть. Пунктир в отдельной секции обозначает проверяемую логическую ссылку. На срезе полного шаблона среди непартиционных таблиц межсхемных FK нет. Партиционирование остаётся за действующими владельцами. [Запрос каталога](../../examples/db/catalog.sql)

## CRM · Projects, Tasks, Calendar и CRM-продажи

```mermaid
erDiagram
    PROJECTS_PROJECTS ||--o{ PROJECTS_PROJECT_MEMBERS : project_id
    PROJECTS_PROJECTS ||--o{ PROJECTS_PROJECT_DEPARTMENT_BINDINGS : project_id
    PROJECTS_PROJECTS ||--o{ PROJECTS_PROJECT_ENTITY_LINKS : project_id
    TASKS_PROJECTS o|--o{ TASKS_TASKS : company_project
    TASKS_PROJECTS ||--o{ TASKS_STAGES : company_project
    TASKS_PROJECTS ||--o{ TASKS_SPRINTS : company_project
    TASKS_STAGES o|--o{ TASKS_TASKS : company_project_stage
    TASKS_SPRINTS o|--o{ TASKS_TASKS : company_project_sprint
    TASKS_TASKS ||--o{ TASKS_TASK_TARGETS : company_task
    TASKS_TASKS ||--o| TASKS_TASK_ORIGINS : company_task
    TASKS_TASKS ||--o{ TASKS_RESULT_ATTEMPTS : company_task
    TASKS_RESULT_ATTEMPTS ||--o{ TASKS_RESULT_FILES : company_attempt
    CALENDAR_CALENDARS ||--o{ CALENDAR_EVENTS : company_calendar
    CALENDAR_EVENTS ||--o{ CALENDAR_EVENT_INSTANCES : company_event
    CALENDAR_EVENTS ||--o{ CALENDAR_EVENT_OVERRIDES : company_event
    CALENDAR_EVENTS ||--o{ CALENDAR_REMINDERS : company_event
    SALES_CONTACTS ||--o{ SALES_CONTACT_COMPANY : company_contact
    SALES_COMPANIES ||--o{ SALES_CONTACT_COMPANY : company_counterparty
    SALES_REQUESTS o|--o{ SALES_LEADS : company_source_request
    SALES_REQUESTS o|--o{ SALES_DEALS : company_source_request
    SALES_LEADS o|--o{ SALES_DEALS : company_source_lead
```

`calendar.personal_reminders` имеет логический источник 0..1. Два различимых `projects` остаются в своих контурах. Контакт и контрагент могут иметь несколько связей во времени. У карточек доски источники предметных ID логические, FK позиции ограничены `boards.boards` и `boards.board_columns`.

## Files, Messenger и Feed

```mermaid
erDiagram
    FILES_V_DRIVES ||--o{ FILES_V_NODES : drive_id
    FILES_V_NODES ||--o| FILES_V_DOCUMENTS : node_id
    FILES_V_NODES ||--o{ FILES_V_NODE_USER_STATES : node_id
    FILES_V_DOCUMENTS ||--o{ FILES_V_DOCUMENT_REVISIONS : document_id
    FILES_V_DOCUMENT_REVISIONS o|--o| FILES_V_DOCUMENTS : current_revision
    FILES_V_DOCUMENTS ||--o{ FILES_V_COLLABORATION_HEADS : document_id
    FILES_V_DOCUMENTS ||--o{ FILES_V_COLLABORATION_RECEIPTS : document_id
    FILES_V_FILES ||--o{ FILES_V_FILE_REVISIONS : file_id
    FILES_TEMPLATES ||--o{ FILES_TEMPLATE_VERSIONS : company_template
    FILES_TEMPLATE_VERSIONS ||--o{ FILES_RENDER_JOBS : company_template_revision
    MESSENGER_CHATOM_MSG_CHANNELS ||--o{ MESSENGER_CHATOM_MSG_MESSAGES : channel_id
    MESSENGER_CHATOM_MSG_MESSAGES o|--o{ MESSENGER_CHATOM_MSG_ATTACHMENTS : message_id
    MESSENGER_CHATOM_ENT_CHANNELS ||--o{ MESSENGER_CHATOM_ENT_MESSAGES : channel_id
    MESSENGER_CHATOM_ENT_CHANNELS ||--o| MESSENGER_ENTITY_CHANNELS : channel_id
    MESSENGER_CHATOM_ENT_MESSAGES o|--o{ MESSENGER_CHATOM_ENT_ATTACHMENTS : message_id
    MESSENGER_CHANNEL_SCOPES o|--o{ MESSENGER_ATTACHMENT_INTENTS : channel_id
    MESSENGER_ENTITY_CHANNELS o|--o{ MESSENGER_ATTACHMENT_INTENTS : company_entity_channel
    FEED_POST_META ||--o| FEED_STREAM_ENTRIES : post_id
    FEED_POST_META ||--o{ FEED_POST_SUBJECTS : post_id
    FEED_POST_META ||--o{ FEED_ANNOUNCEMENT_TARGETS : post_id
    FEED_POST_META ||--o{ FEED_ANNOUNCEMENTS_ACK : post_id
    FEED_POST_META ||--o| FEED_POST_DISCUSSIONS : post_id
```

Ссылки Vaulter из `files.recent_nodes` и `files.signing_evidence` проверяются через DocumentVault, а package-компонент документа остаётся переносимым. `feed.publication_intents` логически указывает на канонический пост и постепенно получает подтверждённый ключ SocKit: FK до публикации неприменим. `notifications.notifications` хранит логические ID события, получателя и области. `notifications.preferences` имеет кардинальность одна строка на пару user/category.

## Commerce, Sales и Sites

```mermaid
erDiagram
    COMMERCE_STOCK_DOCUMENTS ||--o{ COMMERCE_STOCK_DOCUMENT_LINES : company_document
    COMMERCE_STOCK_DOCUMENTS o|--o{ COMMERCE_STOCK_DOCUMENTS : reversed_document
    COMMERCE_CMZ_STOCK_ITEMS ||--o{ COMMERCE_CMZ_STOCK_LEVELS : item_id
    COMMERCE_CMZ_STOCK_LOCATIONS ||--o{ COMMERCE_CMZ_STOCK_LEVELS : location_id
    COMMERCE_CMZ_STOCK_LEVELS ||--o{ COMMERCE_CMZ_STOCK_MOVEMENTS : level_id
    COMMERCE_CMZ_STOCK_TRANSFERS ||--o{ COMMERCE_CMZ_STOCK_TRANSFER_LINES : transfer_id
    SALES_SEGMENTS ||--o{ SALES_SEGMENT_MEMBERS : company_segment_rule_version
    SALES_CONTACTS ||--o{ SALES_SEGMENT_MEMBERS : company_recipient
    SALES_MARKETING_CONSENTS ||--o{ SALES_CONSENT_EVIDENCE : company_recipient_list
    SALES_SEGMENTS ||--o{ SALES_CAMPAIGNS : company_segment_rule_version
    SALES_CAMPAIGNS ||--o{ SALES_CAMPAIGN_RUNS : company_campaign
    SALES_SEGMENTS ||--o{ SALES_CAMPAIGN_RUNS : frozen_segment
    SALES_CAMPAIGN_RUNS ||--o{ SALES_CAMPAIGN_RECIPIENTS : company_run
    SALES_MARKETING_DELIVERY_INTENTS o|--o| SALES_CAMPAIGN_RECIPIENTS : company_delivery
    SALES_CAMPAIGN_RECIPIENTS ||--o{ SALES_CAMPAIGN_CLICK_RECEIPTS : company_recipient
    SALES_CAMPAIGN_CLICK_RECEIPTS o|--o{ SALES_REQUESTS : exact_campaign_attribution
    SITES_SITES ||--o{ SITES_PAGES : company_site
    SITES_PAGES ||--o{ SITES_PAGE_VERSIONS : company_site_page
    SITES_PAGE_VERSIONS o|--o| SITES_PAGES : draft_pointer
    SITES_SITES ||--o{ SITES_RELEASES : company_site
    SITES_RELEASES o|--o| SITES_SITES : active_pointer
    SITES_RELEASES ||--o{ SITES_RELEASE_PAGES : company_site_release
    SITES_PAGE_VERSIONS ||--o{ SITES_RELEASE_PAGES : exact_page_revision
    SITES_PAGE_VERSIONS ||--o{ SITES_FORM_VERSIONS : exact_page_revision
    SITES_RELEASE_PAGES ||--o{ SITES_SUBMISSIONS : released_page_id
    SITES_FORM_VERSIONS ||--o{ SITES_SUBMISSIONS : form_for_same_page_revision
    SITES_RELEASES ||--o| SITES_STORE_BINDINGS : released_store
```

У документа может быть несколько неуспешных сторно и не более одного активного по частичному уникальному индексу. У формы и выпуска различимая привязка. В `submissions` два FK удерживают один и тот же `(company_id,site_id,page_id,revision_no)` на обеих сторонах.

## Workflows · КЭДО, подпись, документы

```mermaid
erDiagram
    WORKFLOWS_DEFINITIONS ||--o{ WORKFLOWS_VERSIONS : company_definition
    WORKFLOWS_VERSIONS ||--o{ WORKFLOWS_INSTANCES : exact_version_engine
    WORKFLOWS_INSTANCES ||--o{ WORKFLOWS_SIGNING_ENVELOPES : company_instance
    WORKFLOWS_SIGNING_ENVELOPES o|--o| WORKFLOWS_SIGNING_ENVELOPES : supersedes
    WORKFLOWS_SIGNING_ENVELOPES ||--o{ WORKFLOWS_SIGNING_PARTIES : company_envelope
    WORKFLOWS_SIGNING_PARTIES ||--o{ WORKFLOWS_SIGNING_ATTEMPTS : company_party
    WORKFLOWS_SIGNING_PROFILES ||--o{ WORKFLOWS_SIGNING_ATTEMPTS : pinned_profile
    WORKFLOWS_PERSONNEL_BATCHES o|--o{ WORKFLOWS_PERSONNEL_CASES : company_batch
    WORKFLOWS_INSTANCES o|--o| WORKFLOWS_PERSONNEL_CASES : company_instance
    WORKFLOWS_SIGNING_ENVELOPES o|--o| WORKFLOWS_PERSONNEL_CASES : current_same_case
```

У попытки 0..N квитанций Files, у подтверждённого итога есть принятая квитанция. `workflows.signing_register` является `security_invoker` видом конвертов после выдачи номера. Workflows получает результат проверки через контракт DocumentTemplates.

## Логические ссылки между контурами

| Ссылка | Как подтверждается |
|---|---|
| `projects.projects` → `tasks.projects`, Messenger, Vaulter, Feed | `(company_id, project_id)` и операция регистрации гарантируют согласованную ссылку, смена `acl_epoch` доходит до проекций. К проекту один подготовленный ресурс каждого вида, история операций повторяема. |
| `tasks.task_origins` → Chatom сообщение или фигура Vaulter | У источника 0..N задач. Для сообщения передаётся `(space, channel_id, message_id)` и проверяется разрешение пользователя. Для фигуры передаются `node_id/item_id` и проверенная версия сцены. |
| `tasks.result_files` → File/Document revision; `files.recent_nodes` → Vaulter node | Files сверяет company, node, тип/ID ревизии и состояние защиты. Отозванное право прекращает выдачу, владение попыткой или меткой права доступа к объекту не даёт. |
| `calendar.personal_reminders` → subject и wakeup; `calendar.events` → задачи и дела Sales | Calendar передаёт тип, scope и ID, доставка проверяет актуальную версию сигнала. Встреча и срок задачи независимы. |
| `feed.project_group_scopes` → `projects.projects`, `feed.sck_groups`, `feed.post_meta` | Проект и группа 1:0..1 в одной компании после подтверждённого ensure. У группы 0..N постов. Ссылки логические, PK и UNIQUE хранят локальную кратность. Epoch и state привязки проверяются под общей блокировкой до эффекта SocKit и при фиксации host post. |
| Feed post → SocKit; feed subject → Calendar/Tasks/Sales/Files | Аудитория подтверждается у поста и у цели при чтении, включая company цели для holding. `feed.backend_bindings` связывает канонический пост с одной публикацией на драйвер. |
| `commerce.stock_document_lines` → Commerz | `item_id/location_id/transfer_id` UUID, `movement_id` bigint, receipt `(scope,key)` разрешаются Commerce. Перевод может дать несколько движений, а пересчёт без изменения может дать только квитанцию. |
| `sales.campaigns` → шаблон Files; `sales.consent_evidence` → закрытое доказательство | Ревизия/основание подтверждаются по контракту владельца. Source event и receipt проверяются перед назначением атрибуции. |
| Sites → домен, Commerce и Sales | Отдельная доверенная карта dev ingress подтверждает единственный `host → account/company/site`; таблица `cp_domains` не участвует в этой поставке. У выпуска 0..1 commerce-назначение. У принятой заявки 0..1 подтверждённое обращение Sales, повторы сверяем по мере восстановления. |
| Workflows → Files evidence, Vaulter revisions, Identity и Organization | Принимается факт с проверенными attempt/party/version/digest. Удержание ревизий имеет независимое подтверждение. Кадровая область и разрешение на просмотр вычисляются у владельцев. |

`crm.operation_intents` хранит логические `subject_id/result_ref` и scope команд владельцев. Физических FK к предметным отношениям нет из-за существования намерения до эффектов и отдельного времени жизни квитанции.

F2.2 `messenger.channel_scopes.project_id` хранит логическую ссылку на Projects. Одна строка проекта соответствует максимум одному private channel в своей компании. Существующий физический FK `messenger.channel_scopes.chatom_channel_id → messenger.chatom_msg_channels.id` обеспечивает наличие строки Chatom. Сверка `company/project` и прав выполняется через Projects Wire. [Области Actor и компании](scope.md)
