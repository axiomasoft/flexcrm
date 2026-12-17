# F0.1 · Путь от экрана до данных

**Проверка исходной версии завершена.** Прогон `bfc5513c` на `6eb118cd7167956306a92e53e2a19876bfd4f926` дал 146 успешных проверок local, 88 product и 30 проверок входных ограничений и 4 проверки кэша с ошибками. [Сценарий](../../../frontend/tests/crm-scope.e2e.cjs) фиксирует доступное поведение перед F1.9. Положительные и отрицательные пары по всем четырём типам получены через local. В product прикладные вызовы не дали успешной пары. В частности, HTTP 500 и HTML оболочки означают пробелы в реализации и маршрутизации, а не проверенные отказы по правам.

## Живые результаты

На двух независимых копиях PostgreSQL 19.0 и Redis работали Central, CRM, статическая SPA с live API и [тестовый edge](../../../docker/dev/edge-nginx.conf). В обоих контурах использован один и тот же edge для сравнения с включённым и выключенным Workspace. В product CRM запущена с `APP_ENV=testing` без пароля Workspace. Это тест отключения OfficeRuntime, развёртывание prod и отдельные HTTP-процессы Files и Messenger не квалифицировались. PHP 8.6.0, ParaTest 7.8.6 в штатном образе, Node 26.13.1, Playwright 1.65.2 и Chromium 159.0.8154.6. Доставки оставались в очереди без обработчиков и внешних эффектов.

| Запрос или действие | Ожидание до проверки | Фактический результат |
|---|---|---|
| Обе конфигурации, вход, выбор аккаунта, bootstrap | 200 и подтверждённая область | Четыре синтетических пользователя получили 200. У Анны две компании и две роли в «Севере». После switch-role и смены компании bootstrap подтвердил выбор |
| Local, проект | Анна видит приватный проект, Борис не видит. Новая запись только с правом создания | Для Анны view 200 и проект, создание 200 и повторное чтение с тем же ID. У Бориса 200 и пустая проекция, полностью совпадающая с неизвестным UUID. У Анны в роли сотрудника проект виден, создание 403. Владелец и БД подтвердили отсутствие запрещённой записи |
| Local, задачи | Совпадающие UUID в A и B показывают разные заголовки. Борис видит только своё поручение | У Анны и пользователя «Запада» view 200 и только своя метка. У Бориса одна назначенная задача. Скрытая карточка и неизвестный ID дают одинаковые 200 с пустым массивом. У Анны после смены роли и в «Юге» то же поведение, после возврата исходная запись видна снова. size 1 → 200, 101 → 422 |
| Local, сообщение | История видимой задачи доступна, для скрытой 404 | У Анны thread 200 и ID сообщения. У Бориса и в «Юге» 404 без закрытых полей |
| Local, файл | Папка проекта доступна участнику. Вера читает отдельный документ без права изменения | Drive у Анны 200 с узлом, у Бориса 404. Вера получила document-info 200 и document-session в режиме read, переименование 403, исходное состояние подтверждено повторным чтением, чужой документ 404. Ограничение конкретной исторической ревизии остаётся F3.2 |
| Product, Workspace | Отключённые пути дают 404 | POST view, thread, drive, project, transition дали 404. SPA всё ещё вызывает view при прямом входе и F5, ошибка отображается без данных. F1.9 |
| Product, Projects | Цель GET 200 или 404, POST 201 или 403 | GET у Анны и Бориса, POST у Анны дали 500. [ProjectsEndpointCatalog](../../../modules/crm/Projects/src/Infrastructure/Providers/ProjectsEndpointCatalog.php) создаёт activeCompanyId при пустом visibleCompanyIds. [OperationContext](../../../packages/sdk/src/Operations/OperationContext.php) отклоняет это до операции. Стек подтвердил причину. F2.2 |
| Product, Tasks | Чтение доступного поручения и submit 200, скрытая карточка 404 | В «Севере» и «Западе» GET 403 authorization_denied даже для доступной в local задачи. У Бориса submit 403. В «Юге» GET северной задачи 404. Положительная проверка транспорта и разрешений остаётся F2.4 |
| Product, Messenger и Files | История и узел доступны по разрешению, скрыты от соседа | GET discussions у Анны и Бориса 404 на CRM. По пути Vaulter возвращается HTML SPA 200 у Анны, Бориса и Веры, без содержимого. Повторить с HTTP владельцев и исправленной маршрутизацией в F1.9, F2.1 и F3.1 |

**Обрыв и повтор.** В local после нажатия «На проверку» Playwright дождался подтверждения события `01a28395-b541-7e85-abae-3e2b1dedf8a4` отдельным чтением integration.events и оборвал ответ 200 до доставки браузеру. Владелец, перезагрузка и новая сессия подтвердили review, версия 2 → 3. Повтор исходного тела и изменение действия с тем же Idempotency-Key вернули 409. В транзакции 1766 по одному status_changed и submitted_for_review, по две pending-доставки с нулём попыток. Результат подтверждает защиту версии. Воспроизведение исходного ответа по ключу остаётся F1.9 и F2.4. В product снимки обеих БД до и после совпали по составу компаний, назначений, проектов, документов, сообщений, задач, версиям и событиям сдачи.

**Браузер.** В отдельных контекстах проверены прямой вход без меню и F5. Для скрытого и отсутствующего ID нет заголовка или идентификатора в ответе, DOM, данных, ошибках и метаданных TanStack Query, localStorage и sessionStorage. Проверены не перечисляемые JSON.stringify поля Error.message и Error.cause, включая циклические ссылки. В queryKey явно переданный ID присутствует у обоих запросов. Поле instance документа ошибки учитывается как ввод только при точном совпадении с запрошенным путём. Реальный ответ поиска со старой задачей задержан на две секунды. После подтверждения новой роли старые ключи и данные отсутствовали, повторного показа на кадрах до и после доставки не зафиксировано. Сохранены 14 обезличенных снимков local и 6 product.


## Сверка регистрации и исходников

- `tools/bin/ctx locate Access` и `tools/bin/ctx slice Access --compact` указывают на CRM Access. AST устарел для central, crm, files, ai и отсутствует для messenger, feed. Владельцы и вызовы ниже проверены по исходникам, включая PHP-каталоги за Laravel Closure.
- В [route:list](../examples/contracts/route-list.json) на `4694c8897bc653f048c2502b7de242e9959b7d96` у CRM 336 регистраций без Workspace и 351 с ним. Добавляются десять Workspace и пять внутренних Hub. Команда `git diff --quiet 4694c889..6eb118cd -- apps modules packages contracts docker compose.prod.yaml frontend/app` завершилась с 0. Срез регистрации пригоден для сравнения исходников. На обеих работающих конфигурациях повторено route:list с теми же числами.
- Сопоставлены метод, URI, action, middleware и владелец со [срезом OpenAPI](../examples/contracts/openapi-route-drift.json) и правилами [edge](../specs/EDGE.md). Имена отношений проверены по [каталогу PG19](../examples/db/catalog-tenant.jsonl). Миграции №1 и №4 задают привязку tenant и основу Org/RLS, №36 вызывает установку схемы entity discussions в Messenger.
- Экраны [проекта](../../../Bitrix24/research/projects.md), [задачи](../../../Bitrix24/research/tasks.md), [чата](../../../Bitrix24/research/messenger.md) и [диска](../../../Bitrix24/research/drive.md) задают действия пользователя. Для [строки об оболочке и контексте](../specs/coverage/actions-flex.md) отдельно проверяются прямой вход, F5 и очистка прежнего контекста.

## Общая оболочка и локальный Workspace

Префикс `/api/v1/`. [api_org.php](../../../apps/crm/routes/api_org.php) применяет `api`, `OrgHttpBoundary` и throttle. Bootstrap зарегистрирован в обоих режимах. Сокращение `W` означает `ui/workspace`. [OfficeRuntime::enabled](../../../apps/crm/app/Workspace/OfficeRuntime.php) требует окружение local и истинное `DEV_WORKSPACE_DB_PASSWORD`. При выключении каждый W ниже должен возвращать 404. При включении [WorkspaceController::__invoke](../../../apps/crm/app/Workspace/WorkspaceController.php) требует SPA AccessProof, совпадение компании и активной роли в заголовках (расхождение 409), текущее назначение через WorkspaceAccess. Возвращает no-store. Диск и подготовка проекта требуют локальной конфигурации Files.

| Метод и URI | Обработчик и допуск | Данные и ожидаемый результат |
|---|---|---|
| GET ui/bootstrap | Organization · ShellBootstrapController, действующий AccessProof и пользователь | org.org_users, org.org_company_members, org.org_companies, access.acc_user_role_assignments и acc_roles — представления над таблицами без префиксов org_/acc_. Компании возможны из route meta. 200, tenant, context, navigation, topbar_actions |
| POST auth/switch-role | Access · SwitchRoleController, AccessHttp, доступное назначение | access.acc_active_role_sessions, повторный bootstrap должен подтвердить выбранную роль и компанию |
| POST W/view, project или projects | CRM · readView → ProjectDirectory. Активный проект компании, владелец, участник без external_guest либо all_projects по projects.project.view или метаданным с проверкой deny | projects.projects, projects.project_members, 200 с projects. Для списка total и size |
| POST W/view, task или tasks | CRM · readView → WorkList. tasks.task.view и допустимый проект либо личная задача по авторству, назначению или области компании | tasks.tasks, 200 с tasks. Список содержит counts, total, size. Размер 1–100, 101 → 422 |
| POST W/thread | CRM проверяет messenger.chats.read и видимость subject, затем Messenger · Discussions::handle | messenger.chatom_ent_channels, chatom_ent_messages, entity_channels для задачи. 200 с messages и before, скрытая цель 404. Проект использует chat_space_id |
| POST W/drive | CRM проверяет files.objects.read, затем Files · CompanyDisk::handle → CompanyDrive::find/contents в компании и доступных проектах | files.v_drives, files.v_nodes. 200 с id, path, items или 404 для скрытой папки. Для документа W/document-info проверяет узел |
| POST W/project | CRM · ProjectDirectory::create, projects.project.create. WorkList::registerProject, после транзакции prepareSpace | projects.projects, projects.project_members и tasks.projects с общим ID. 200 с id либо 403 |
| POST W/transition, action submit | CRM · WorkList::transition. Видимость, task_submit из tasks.task.view и разрешения tasks.task.submit либо метаданных с учётом deny. Исполнитель, актуальная version и состояние in_progress | tasks.tasks через tasks.apply_task_transition. 200 с ok, повторное чтение review. Нет права 403, конфликт версии 409 |

[useWorkspace](../../../frontend/app/composables/useWorkspace.ts) отправляет view через workspace и сверяет company. [Session store](../../../frontend/app/stores/session.store.ts) разделяет ключи TanStack по компании, роли, аккаунту, субъекту и эпохам. Очистка при смене роли проверена с ответом в пути. В текущем readView одиночные project и task вызывают выборку без обязательного 404 при пустом результате. Результат 200 с пустым массивом сравнивается с неизвестным ID. Целевой 404 остаётся за F2.2 и F2.4.

## Контур без OfficeRuntime

Пути владельцев существуют независимо от локальной склейки. В последнем столбце указана **статическая** цель [dev](../../../docker/dev/edge-nginx.conf) и [prod](../../../compose.prod.yaml). Фактические результаты на тестовом URL приведены выше. Отказ не запускает второй транспорт.

| Метод и URI | Операция и проверка владельца | Хранение | dev / prod |
|---|---|---|---|
| GET /api/v1/ui/bootstrap | Organization, как выше. В сравнении OpenAPI нет точного совпадения | Org и Access | CRM / CRM |
| POST /api/v1/auth/switch-role | Access, как выше. Сводный контракт предлагает /access/session/switch-role | active_role_sessions | CRM / Central |
| GET /api/v1/tasks/projects/{id}, POST /api/v1/tasks/projects | [ProjectsEndpointCatalog](../../../modules/crm/Projects/src/Infrastructure/Providers/ProjectsEndpointCatalog.php), ProjectsHttpBoundary → GetTaskProjectQuery / CreateProjectAction → ProjectRecordsAdapter → PlanningRecordService. tsk.project.manage, tasks.processes.enabled. getProject 200, createProject 201 с code и name во входе | tasks.tsk_projects → tasks.projects. Запись в projects.projects не подтверждена | CRM / CRM |
| GET /api/v1/tasks/tasks/{id}, POST /api/v1/tasks/{id}/submit | [TasksEndpointCatalog](../../../modules/crm/Tasks/src/Infrastructure/Providers/TasksEndpointCatalog.php), TasksHttpBoundary → GetTaskQuery / SubmitTaskAction → TransitionTaskAction. tsk.task.view / tsk.task.submit, тариф tasks.processes.enabled, исполнитель и version. getTask / submitTask 200 | tasks.tasks, tasks.apply_task_transition | CRM / CRM |
| GET /api/v1/discussions/task/{id}/messages | [EntityDiscussionController::index](../../../modules/messenger/Messenger/src/Presentation/Http/EntityDiscussions/EntityDiscussionController.php) → EntityDiscussionMessages, RequireMessengerAccess, тариф, авторизация сущности и ACL канала. readEntityDiscussion 200, items и next_cursor | messenger.entity_channels, chatom_ent_messages | CRM / CRM |
| GET /api/v1/comms/channels/{channel}/messages | Messenger · MessageController::index → MessengerMessages::list, область канала и членство. readMessages 200. Отдельная история для обычного канала | messenger.channel_scopes, chatom_msg_members, chatom_msg_messages | CRM / Messenger |
| GET /api/vaulter/v1/nodes/{node} | Files · ShowNodeController, активный drive, RequireFilesScope, аутентифицированный субъект и видимость узла. 200. /api/v1/files/nodes/{nodeId} из OpenAPI не зарегистрирован | files.v_nodes, v_node_grants | frontend / CRM |

[Специализированный контракт Tasks](../../../contracts/api/v1/crm/tasks.openapi.yaml) совпадает по методам и URI четырёх операций. В сводном CRM /projects и /tasks/{taskId} не заменяют эти пути. У Workspace нет operationId из OpenAPI. Локальная задача в Chatom и обычный проектный канал требуют раздельных проверок.

## До включения меню

| Владелец и карточка | Условие |
|---|---|
| Оболочка F1.2, Access F1.4 и F1.12 | После смены роли с задержкой две секунды прежние ID и заголовки отсутствуют в DOM и кэше. При прямом входе и F5 видны только подтверждённые панели |
| Транспорт F1.9 | Подтвердить upstream по каждому URL, включая switch-role, discussions и Vaulter. Проверить 404 выключенного Workspace, отсутствие запросов SPA к нему в product и отсутствие fallback |
| Projects F2.2, Tasks F2.4 | Связать оба project ID, проверить чтение после создания и сдачи, нейтральное отсутствие скрытого объекта и 403 видимой операции без права |
| Messenger F2.1, Files F3.1 и F3.2 | Подтвердить доступ к нужной истории, узлу и ограниченной ревизии, отказ соседу. Чтение метаданных документа само по себе не подтверждает выдачу ревизии |

## Воспроизведение на S06

Использовать [порядок подготовки S06](../specs/S06-acceptance.md#fixtures) и внешний runner из архива этой карточки. В `RUNBOOK.md` описан повтор на свежем run ID. В протоколе находятся контрольные суммы скриптов, манифеста без данных входа, полей и кодов HTTP, снимков БД и кадров.

1. Runner создаёт изолированную внутреннюю сеть для каждого контура, открывает только два разных loopback URL. Ключи и кэши раздельны. Из штатного шаблона после 104 миграций создаются две пустые tenant БД. У Central 18 миграций. Для физического имени используется `acc_<первые 16 hex UUID аккаунта>_sim_<run>_test`. В Central остаётся логическое имя `acc_<32 hex>` для ограничения cp_control_routes. Для тестового маршрута TenantRoutePublisher подписывает физическое имя. Guard проверяет testing, разрешённый host, run, OID, процесс и метку владения, затем сверяются marker, incarnation, generation и область bootstrap. Не использовать штатный dev-bootstrap для заполнения рабочих баз.
2. Manifest содержит `environment=testing`, `synthetic=true`, `run_id` из восьми строчных hex-символов, `origins.local`, `origins.product`. В `north`, `south`, `west` заданы account, company и database. Север и Юг принадлежат A, Запад — B. Для `actors.anna|boris|vera|west` заданы email в домене .test, одноразовый password и UUID role. У Анны также есть second.
3. В `objects` заданы UUID project, task, message, folder, file, assigned, revisionNode и метки projectName, northTitle, westTitle, fileName с префиксом S06-. В двух БД одинаковый task UUID задаётся при вставке. На Севере это личная задача другого сотрудника, доступная Анне только в роли руководителя. Южная задача имеет отдельный UUID и заголовок `S06-South-<run>`. В приватном проекте Анны создан документ. Борису назначено отдельное поручение с приёмкой в состоянии in_progress, версия 2. Вере открыт другой документ на чтение.
4. После подготовки проверяются обе привязки и запускается наблюдатель `observer.sh` для local. Он атомарно публикует `$RUN/F0.1/local/submit.json` с полями run, task, event и version по подтверждённой серверной записи. Из frontend с переменными RUN, FLEXCRM_PROFILE=m1-mvp, FLEXCRM_TEST_RUN_ID и CRM_FIXTURE_MANIFEST выполнить по одному разу на свежей выборке.

```sh
CRM_TEST_MODE=local CRM_TEST_BASE_URL="$S06_LOCAL_URL" node tests/crm-scope.e2e.cjs > "$RUN/local.jsonl"
CRM_TEST_MODE=product CRM_TEST_BASE_URL="$S06_PRODUCT_URL" node tests/crm-scope.e2e.cjs > "$RUN/product.jsonl"
```

**Откат.** После проверки владельцев и OID удалены только ресурсы этих двух проектов, включая кластеры на tmpfs, сети, временные ключи и манифест с паролями. Отсутствие контейнеров, сетей и томов подтверждается в teardown.log. Целевые контракты повторно проверяются владельцами и в F10.1.
