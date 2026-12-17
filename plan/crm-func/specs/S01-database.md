# S01. Изменения базы и границы владельцев

[Фактическая схема](data/existing.md) · [Рабочая область и права](data/scope.md) · [Словарь 33 таблиц](data/tables.md) · [Связи по модулям](data/relations.md) · [Переход и откат](data/rollout.md) · [Операции](S04-operations.md)

В ревизии `4694c889` в изолированном PostgreSQL 19.0 штатный сборщик вернул `READY` после 104 миграций tenant. Central отдельно применил 18 миграций. Каталог проверен на клоне `*_test`. Всего 33 новые таблицы по расчёту 31 − 2 + 1 + 1 + 1 + 1. К первому показу F4.3 нужны семь таблиц, включая очередь CRM из F1.11 и привязку группы Feed из F2.2. Сохраняются все таблицы Vaulter. Из плана убраны только две ещё не созданные таблицы-двойники FlexCRM `files.canvas_documents` и `files.canvas_revisions`. F1.11, F2.2, F5.1 и F7.7 добавляют `crm.operation_intents`, `feed.project_group_scopes`, `feed.publication_intents` и `sales.campaign_click_receipts`. F7.7 добавляет три nullable колонки обращения. Пять существующих таблиц получают дополнительные поля. Это `sales.requests`, `messenger.channel_scopes`, `messenger.attachment_intents`, `notifications.preferences` и `calendar.events`. F1.10 меняет операции и политики участников. F9.6 выдаёт номера конвертов подписи и представляет реестр через `security_invoker` view. Эти изменения описаны в проекте и проверены примером DDL на отдельном клоне. [Команды и границы проверки](../examples/db/README.md)

## Ведомость 31 исходного кандидата и дополнения ревью

| Работа и владелец | Исходные кандидаты | Решение после сверки |
|---|---|---|
| F1.1–F1.10 · Organization, Access, Central | — | Приглашение, отзыв и отдельный переход `org.remove_company_member_v1`. Доверенный CRM worker проверяет tenant binding, свежую эпоху и защиту последнего владельца целевой компании, затем завершает членство и повышает scoped epoch. Глобальный revoke/release передать в очередь только при последнем членстве. |
| F1.11 · CRM · инфраструктура операций | `crm.operation_intents` | Добавлена после проверки фактического глобального claim carrier. Протокол привязан к kind, account, активной компании и версии tenant marker. Статус и восстановление потерянного 202 по исходному K и digest доступны инициатору. Право чтения отдельных полей marker устанавливает Central Provisioning, DDL очереди выполняет мигратор CRM. |
| F2.1–F2.2, F2.5 · Projects, Tasks, Messenger | — | Совместить канонический проект, локальную строку Tasks, приглашение, привязку диска и обычного канала. Сущностный канал включается через существующий binding. F2.2 добавляет nullable `messenger.channel_scopes.project_id` и уникальность по компании и проекту для закрытого канала Chatom. Feed получает `feed.project_group_scopes` для локального барьера между архивом и публикацией проектной группы. |
| F2.3–F2.4, F3.4 · Tasks | `tasks.task_origins`, `tasks.result_attempts`, `tasks.result_files` | Сохраняются. Цели Tasks допускают только отдельный перечень типов. F2.4 требует ровно один результат из текста и HTTPS URL; F3.4 заменяет CHECK на отложенный XOR с пакетом ревизий. Сущностный канал использует дополнительную ветвь существующего `messenger.attachment_intents`. |
| F3.1–F3.3 · DocumentVault | `files.recent_nodes` | Сохраняется. В `v_node_user_states` есть звезда, отдельного открытия нет. Для просмотра узлов и файлов используется действующий источник Vaulter. |
| F3.5–F3.6 · Notifications | — | Существующие inbox и delivery intents. `notifications.preferences` получает `channel_modes jsonb` для F3.6 и сохраняет ключ `(user_id,category)`. Учёт канальной матрицы при single/batch enqueue требует отдельной переустановки definer и проверки доставки. |
| F4.1–F4.2 · Calendar | `calendar.personal_reminders` | Сохраняется. У действующих reminders обязательный FK на встречу. Личный сигнал имеет собственную версию, источник необязателен. `calendar.events.all_day_days` задаёт длительность целодневных событий. |
| F5.1–F5.2 · Feed | `feed.post_subjects`, `feed.publication_intents` | Первая сохраняется для упорядоченных проверяемых ссылок, включая `file`, и обратного поиска. Публикация возвращает 202 после записи поверхности, цели, намерения и зашифрованного снимка входа в `feed.publication_intents`. Очередь хранит scope компании или холдинга, компанию инициатора и отдельный lease Feed. Даже для холдинга worker работает в исходной подтверждённой активной компании. Удерживает область поста и компанию цели, включая пост холдинга. |
| F5.3–F5.4 · Boards, Tasks, Calendar | — | Порядок карточек и зависимости уже существуют. Конец плана вычисляется из `planned_start_at` и `estimated_seconds` в рабочем календаре. `due_at` остаётся сроком. |
| F5.5–F5.6 · Collab, DocumentVault | `files.canvas_documents`, `files.canvas_revisions` | Исключены. `flexcrm/canvas` регистрируется как тип Documents. Узел находится в `files.v_nodes`, тип, `schema_version`, `state_version` и указатель `current_revision_id` лежат в `files.v_documents`. Текущее содержимое и sync state лежат в `files.v_document_payloads` и `files.v_document_sync_states`, история — в `files.v_document_revisions`, `files.v_document_revision_payloads` и `files.v_document_revision_sync_states`. Collab сохраняет generation, checkpoint и receipts в `files.v_collaboration_heads`, `files.v_collaboration_updates`, `files.v_collaboration_receipts`. Флаг редактора зависит от доказанной поддержки нового типа и формата в адаптере. |
| F6.1–F6.4, F7.1 · Sales, Commerce | — | Действующие обращения, контакты, контрагенты, сделки, дела, связи предложения и заказа. Поля клиента выдаются проверенными проекциями. |
| F7.2, F7.6, F7.3 · Commerce | `commerce.stock_documents`, `commerce.stock_document_lines` | Сохраняются как основание операции и история сверки. Канонический остаток, движение, перевод и квитанция остаются у Commerz. |
| F7.4–F7.5, F7.7 · Sales | `sales.segments`, `sales.segment_members`, `sales.consent_evidence`, `sales.campaigns`, `sales.campaign_runs`, `sales.campaign_recipients` | Шесть таблиц сохраняются. Существующие consent/suppression/intent переиспользуются. По ревью F7.7 добавляет append-only `sales.campaign_click_receipts` и привязывает `sales.requests` к точной квитанции получателя, при продаже используется существующая цепочка источников Sales. |
| F8.1 · новый модуль Sites в CRM | `sites.sites`, `sites.pages`, `sites.page_versions` | Сохраняются. В действующем каталоге нет владельца редактора/публикаций сайтов. |
| F8.5 · Sites | `sites.releases`, `sites.release_pages` | Сохраняются. Указатель сайта переключает выпуск атомарно. Только доверенная dev ingress map разрешает host в tenant, компанию и сайт перед SQL. Для этой поставки используются тестовые домены, без расширения `provisioning.cp_domains` и без миграции Central. |
| F8.2 · Sites | `sites.form_versions`, `sites.submissions` | Сохраняются. Два физических FK подтверждают форму именно из страницы выбранного выпуска. |
| F8.3–F8.4 · Sites через Commerce и Sales | `sites.store_bindings` | Сохраняется. Выпуск ссылается на подтверждённый магазин, заказ создаёт Commerce. |
| F9.1–F9.4, F9.5–F9.6 · Workflows | `workflows.signing_profiles`, `workflows.signing_envelopes`, `workflows.signing_parties`, `workflows.signing_attempts`, `workflows.personnel_batches`, `workflows.personnel_cases` | Сохраняются. Профиль, конверт, стороны и поля регистрации появляются в F9.1, попытки с двумя сроками в F9.2. F9.6 включает нумерацию и права реестра. |
| F9.5 · DocumentTemplates | `files.signing_evidence` | Сохраняется. Фиксирует результат проверки точной ревизии и неизменяемого доказательства; связь с попыткой через квитанцию Workflows. |
| F10 · все владельцы | — | Существующий журнал и отдельные квитанции испытаний. |

Таблицы физически принадлежат ролям `crm_core_owner` (28), `office_files_owner` (2) и `feed_owner` (3). В CRM за три таблицы отвечает Tasks, за одну Calendar, за две Commerce, за семь Sales, за восемь Sites и за шесть Workflows. Ещё одна нужна инфраструктуре операций CRM. В Files по одной таблице получают DocumentVault и DocumentTemplates. Три таблицы принадлежат Feed. Контракт соседнего владельца применяется также внутри cell. Реквизиты Central и ключи пакетов сохраняют фактические типы. [Манифест владения](../../../architecture/manifests/data-ownership.json)

## Сводная карта

```mermaid
flowchart LR
    O[Organization и Access] -.-> P[Projects]
    P -.-> TP[Tasks · локальный проект]
    TP --> T[Tasks · задача]
    M[Messenger · сообщение] -.-> Q[Tasks · источник]
    T --> Q
    T --> A[Tasks · попытка сдачи]
    A --> E[Tasks · закреплённые версии]
    E -.-> V[Vaulter · узел и ревизии]
    V --> C[Collab · журнал и checkpoint]
    T -.-> CAL[Calendar · встреча и личный сигнал]
    CAL -.-> F[Feed · ссылка публикации]
    FI[Feed · durable intent] -.-> F
    PG[Feed · состояние проектной группы] -.-> F
    CI[CRM · scoped operation intent] -.-> W[Commerce · складской документ]
    T -.-> N[Notifications]
    S[Sites · выпущенная форма] -.-> R[Sales · обращение]
    CR[Sales · получатель запуска] --> R
    R --> D[Sales · сделка]
    D -.-> B[Commerce · предложение и заказ]
    W[Commerce · складской документ] --> L[Commerce · строка]
    L -.-> CMZ[Commerz · движение и квитанция]
    H[Workflows · кадровый пакет] --> K[Workflows · экземпляр сотрудника]
    K --> SE[Workflows · конверт]
    SE --> SP[Workflows · сторона]
    SP --> SA[Workflows · попытка подписи]
    SA -.-> SI[Files · доказательство]
    SI -.-> V
```

Сплошные линии соответствуют физическим FK, направление здесь показывает путь от родителя к зависимой записи или к выбранному текущему указателю. Пунктир показывает контракт. Права на вложение, источник, сотрудника или контрагента нельзя получить только по существующему UUID или связи. [Кардинальности и проверки](data/relations.md)
