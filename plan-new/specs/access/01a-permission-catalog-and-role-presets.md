# S05.1a — Закрытый каталог системных/модульных прав `Access` и плагинные пресеты ролей

> **Модульный срез спецификации:** [`../S05-ACCESS-FLS-TARIFF-CATALOG-AND-CALCULATOR.md`](../S05-ACCESS-FLS-TARIFF-CATALOG-AND-CALCULATOR.md) · **Верховная конституция:** [`../../DECISIONS.md`](../../DECISIONS.md)
> *Файл выделен для точечного чтения агентом-исполнителем без загрузки монолитной спецификации.*

---

## 1. Закрытый каталог прав доступа, области назначения и плагинные пресеты ролей

### 1.1. Грамматика ключей, инварианты компиляции и запрет `ai.*` в пользовательских ролях

Каждый ключ права в FlexCRM строго подчиняется правилу **`NL-KEY-011`** (`plan-new/02-NAMING-AND-CLEAN-CODE-STANDARD.md`):
- Продуктовые и системные права: `^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,31}$` (`<domain>.<resource>.<action>`, строго 3 сегмента, ASCII `snake_case`, `<resource>` в единственном числе).
- Инфраструктурные права межклеточного транспорта и вебхуков (выдаются исключительно `WireServicePrincipal` / системным интеграциям, `grantableToCustomRoles = false`):
  - `^wire\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$`
  - `^webhooks\.[a-z][a-z0-9_]*\.(?:inbound|outbound)$`

**Compile-time инварианты `PermissionCatalogCompilationPass` (`ManifestCompiler` → `bootstrap/cache/access_catalog.php` + `architecture/manifests/access-catalog.json`):**
1. **Единый владелец домена (S15):** сегмент `<domain>` обязан принадлежать модулю-контрибьютору в `architecture/manifests/modules.json`. Ни один модуль ядра (`modules/crm/*`) не вправе объявлять или ссылаться на права вертикалей (`construction.*`, `hospitality.*`, `accounting.*`) или федерации (`aifina.*`).
2. **Жёсткая связка `requiresAppSeat` и слота:** `requiresAppSeat === true` допускается **только** при `str_starts_with($tariffSlot, 'app:')`.
3. **Запрет привилегий `ai.*` в пользовательских ролях:** инфраструктурные/рантаймовые ключи (`agents.*`, `egress.*`, `mcp.*`, `knowledge.*`, `office_ai.*`) с `grantableToCustomRoles = false` не могут назначаться в пользовательские роли `access.acc_roles`; доступ к AI-инструментам сужается пересечением пользовательского права целевого бизнес-домена + `EntitlementSnapshot` (`ai.mcp.enabled` / `mcp.write.enabled`) + `ConfirmationGate` (`at1:`).
4. **Запрет легаси-префиксов (Hard Ban):** `wsp.*`, `tsk.*`, `mkg.*`, `att.*`, `cns.*`, `soc.*`, `sp.*`, `proc.*`, `cal.*`, `crm.crm.*`, `comms.*`, `ntf.*`, `office_files.*`, `hotel.*` допускаются исключительно в поле `legacyAliases` на время окна совместимости `N−1` (`S13`).
5. **Обязательная биекция с операциями:** каждый атрибут `#[RequiresPermission('<key>')]` на `*Action` / `*Query` обязан ссылаться на ключ из закрытого каталога ниже.

---

### 1.2. Допустимые области назначения (`AssignmentScopeKind`) и их биекция с решёткой `DataScope` (Poset)

В FlexCRM разделяются два ортогональных измерения скоупинга:
1. **Область назначения роли (`AssignmentScopeKind` — *где* действует роль, привязка в `access.acc_role_assignments`):**
   - `account` — весь аккаунт (все компании холдинга);
   - `company` — конкретная компания холдинга (`scope_company_id`);
   - `department_subtree` — конкретный отдел или поддерево отделов (`scope_ltree` в `org.departments`);
   - `project` — конкретное проектное пространство (`EntityRef('projects.project', $uuid)`);
   - `pipeline` — конкретная воронка / доска (`EntityRef('boards.board', $uuid)` / `sales.pipeline`, + опционально `allowed_stage_ids uuid[]`);
   - `resource` — точечная сущность (`EntityRef('<domain>.<entity>', $uuid)`, напр. `construction.site:<uuid>`, `sales.deal:<uuid>`, `files.node:<uuid>`);
   - `own` — строго собственные записи актора (автор / ответственный / субъект ПДн).
2. **Область видимости данных права внутри роли (`DataScope` — *какие* строки в рамках области назначения доступны):**

| Область назначения (`AssignmentScopeKind`) | Параметр привязки в `access.acc_role_assignments` | Покрываемые значения `DataScope` | Механизм исполнения в `Tx0` / `Tx1` |
|---|---|---|---|
| **`account`** | `scope_kind = 'account'` (`scope_company_id IS NULL`) | `holding_all`, `holding_subtree`, `company`, `department_tree`, `department`, `coassignee`, `own`, `assigned_object` | `visible_company_ids = all_account_companies`; `QueryableAssignmentScopeEvaluator` |
| **`company`** | `scope_kind = 'company'`, `scope_company_id = <uuid>` | `company`, `department_tree`, `department`, `coassignee`, `own`, `assigned_object` | `visible_company_ids = [scope_company_id]`; `company_id = ANY(...)` InitPlan RLS |
| **`department_subtree`** | `scope_kind = 'department_subtree'`, `scope_company_id`, `scope_ltree` | `department_tree`, `department`, `coassignee`, `own` | Адаптивный SQL: `department_id = ANY(...)` (`<= 128` узлов) или `dept_path <@ $ltree` (`> 128`, GiST `siglen=128`) |
| **`project`** | `scope_kind = 'project'`, `resource_ref = 'projects.project:<uuid>'` | `assigned_object`, `coassignee`, `own` | `ResourceScopeResolver` + Principal-Group URN `urn:flex:project:<id>:*` (синхронно в `Tasks`, `Files`, `Messenger`, `Feed`) |
| **`pipeline`** | `scope_kind = 'pipeline'`, `resource_ref = 'boards.board:<uuid>'`, `allowed_stage_ids uuid[]` | `company`, `department_tree`, `department`, `coassignee`, `own`, `assigned_object` | Фильтрация по `board_id` / `pipeline_id` + стадийный забор `stage_id = ANY($allowed_stage_ids)` |
| **`resource`** | `scope_kind = 'resource'`, `resource_ref = '<domain>.<entity>:<uuid>'` | `assigned_object`, `own` | `EntityResourceScopeResolver` + `access.acc_entity_shares` / `files.entity_acl_mirrors` |
| **`own`** | `scope_kind = 'own'` (без расширения на орг-узел) | `own` *(+ `coassignee` только при явном участии)* | `owner_id = (SELECT flexcrm.actor_user_id)` или таблица соисполнителей |

**Анти-эскалационная решётка Poset (`DataScope::covers()`):**
$$\text{HoldingAll} \succ \text{HoldingSubtree} \succ \text{Company} \succ \{\text{DepartmentTree} \succ \text{Department},\; \text{Coassignee},\; \text{AssignedObject}\} \succ \text{Own} \succ \text{None}$$
> **Критический инвариант несравнимости:** `Department` и `Coassignee` **несравнимы** ($\text{Department} \not\succeq \text{Coassignee}$ и $\text{Coassignee} \not\succeq \text{Department}$); `AssignedObject` несравним с `Department` и `Coassignee`. При редактировании роли `AntiEscalationPolicyGuard` проверяет `actor.scope(p)->covers(target.scope(p))` и `actor.fls(p, f)->covers(target.fls(p, f))`; любое нарушение → `403 access.privilege_escalation_denied`.

---

### 1.3. Полный закрытый словарь системных и модульных прав

> **Карта соответствия модулей (`27 базовых HEAD → 33 целевых` в `plan-new/01-TARGET-ARCHITECTURE-AND-CORE-SDK.md` §2 + вертикали + `iFina`):**
> Базовые 27 модулей (`5 central + 9 crm + 4 files + 2 messenger + 2 feed + 5 ai`) в целевой архитектуре расширены до 33 за счёт разделения `DynamicProcesses → SmartProcesses + Workflows` (+1) и выделения 5 платформенных модулей `crm` (`Settings`, `EntityDirectory`, `SavedViews`, `Projects`, `Boards`, +5; резерв `Marketing` показан отдельно). В каталоге ниже перечислены **все 33 целевых модуля (покрывающие 100% из 27 базовых)**, вертикали (`Construction`, `Hospitality`, `Accounting`) и федерация `iFina` (`aifina.*`).
>
> **Обозначения колонок:**
> - **Скоупы (`AssignmentScopeKind`):** `acc` = `account`, `cmp` = `company`, `dept` = `department_subtree`, `prj` = `project`, `pipe` = `pipeline`, `res` = `resource`, `own` = `own`.
> - **Риск (`RiskClass`):** `L` = `low`, `S` = `standard`, `E` = `elevated`, `C` = `critical` (для `C` в AI обязателен 2-фазный `ConfirmationGate` `at1:`, запрещено авто-добавление в существующие роли при апгрейде).
> - **Слот / `AppSeat`:** формат `slot` (`seat:yes|no`).
> - **`SysCap`:** `*` = системная capability (`isSystemCapability = true`, `plan:base`, `requiresAppSeat = false`), заменяет хардкод `'company_owner'`/`'company_admin'`.

#### А. Клетка `apps/central` — Control Plane (5 модулей)

| # | Модуль (`<domain>`) | Ключ права (`<domain>.<resource>.<action>`) | Допустимые области назначения | Риск | Слот (`AppSeat`) | Назначение / N−1 алиас |
|---|---|---|---|---|---|---|
| 1 | `Provisioning` (`provisioning`) | `provisioning.tenant.view` | `acc` | `L` | `plan:base` (`no`) | Статус провижининга и саг тенанта |
| | | `provisioning.tenant.provision` | `acc` | `C` | `plan:base` (`no`) | Запуск провижининга БД `acc_<hex>` (CP-only / Wire) |
| | | `provisioning.tenant.archive` | `acc` | `C` | `plan:base` (`no`) | Архивация и вывод тенанта после PITR/402-ФЗ проверок |
| 2 | `Identity` (`identity`) | `identity.profile.view` | `acc`, `cmp`, `own` | `L` | `plan:base` (`no`) | Просмотр глобального профиля пользователя |
| | | `identity.profile.update` | `own` | `S` | `plan:base` (`no`) | Изменение собственного профиля, MFA, устройств |
| | | `identity.session.revoke` | `acc`, `cmp`, `own` | `E` | `plan:base` (`no`) | Отзыв сессий/PAT (`rev_epoch++`) |
| | | `identity.invitation.manage` | `acc`, `cmp` | `E` | `plan:base` (`no`) | Приглашение сотрудников и внешних пользователей |
| | | `identity.sso.manage` | `acc` | `C` | `plan:base` (`no`) | Настройка корпоративного SSO / OIDC / SAML |
| 3 | `Entitlements` (`entitlements`) | `entitlements.catalog.view` | `acc`, `cmp` | `L` | `plan:base` (`no`) | Чтение каталога тарифов, слотов и прайс-ступеней |
| | | `entitlements.subscription.read` | `acc`, `cmp` | `L` | `plan:base` (`no`) | Просмотр активной подписки, пулов, `grace_state`, лимитов |
| | | `entitlements.apps.manage` **`*`** | `acc` | `C` | `plan:base` (`no`) | Подключение/отключение модулей, вертикалей и апгрейд тарифов |
| | | `entitlements.snapshot.sync` | `acc` | `E` | `plan:base` (`no`) | Принудительная ресинхронизация Ed25519 `EntitlementSnapshot v2` |
| 4 | `Billing` (`billing`) | `billing.invoices.read` | `acc`, `cmp` | `L` | `plan:base` (`no`) | Просмотр счетов `Billium`, чеков 54-ФЗ, УПД 5.03 / УКД 5.02 |
| | | `billing.quote.calculate` | `acc` | `L` | `plan:base` (`no`) | Расчёт и 15-минутная фиксация котировки `TariffPriceCalculator` |
| | | `billing.amendment.create_draft` | `acc` | `C` | `plan:base` (`no`) | Создание черновика изменения подписки (`checkout_url`, no auto-charge) |
| | | `billing.payment_method.manage` | `acc` | `C` | `plan:base` (`no`) | Привязка/удаление платёжных методов и реквизитов юрлица |
| | | `billing.refund.request` | `acc` | `C` | `plan:base` (`no`) | Запрос возврата средств / выпуск УКД 5.02 |
| 5 | `AiMetering` (`ai_metering`) | `ai_metering.usage.read` | `acc`, `cmp`, `dept` | `L` | `plan:base` (`no`) | Просмотр расхода AI-кредитов и детализации `ControLLM` |
| | | `ai_metering.budget.manage` | `acc`, `cmp` | `E` | `plan:base` (`no`) | Управление лимитами/бюджетами AI-кредитов по компаниям и отделам |
| | | `ai_metering.pack.purchase_draft` | `acc` | `C` | `plan:base` (`no`) | Формирование черновика докупки `pack:ai_credits_*` |

#### Б. Клетка `apps/crm` — Platform Ring (10 модулей)

| # | Модуль (`<domain>`) | Ключ права (`<domain>.<resource>.<action>`) | Допустимые области назначения | Риск | Слот (`AppSeat`) | Назначение / N−1 алиас |
|---|---|---|---|---|---|---|
| 6 | `Organization` (`org`) | `org.company.view` | `acc`, `cmp` | `L` | `plan:base` (`no`) | Просмотр карточек компаний холдинга и реквизитов |
| | | `org.company.manage` | `acc`, `cmp` | `C` | `plan:base` (`no`) | Создание/изменение компаний холдинга (`addon:extra_company`) |
| | | `org.department.view` | `acc`, `cmp`, `dept` | `L` | `plan:base` (`no`) | Просмотр дерева оргструктуры (`ltree`) |
| | | `org.department.manage` | `acc`, `cmp`, `dept` | `E` | `plan:base` (`no`) | Изменение подразделений и перенос узлов `ltree` |
| | | `org.member.view` | `acc`, `cmp`, `dept`, `own` | `L` | `plan:base` (`no`) | Справочник сотрудников (`wsp.member.view`) |
| | | `org.member.manage` | `acc`, `cmp`, `dept` | `E` | `plan:base` (`no`) | Приём, перевод, заморозка (`suspended`) сотрудников |
| | | `org.member.remove` | `acc`, `cmp` | `C` | `plan:base` (`no`) | Деактивация сотрудника (`wsp.member.remove` → `releaseAllUserSeats`) |
| | | `org.seats.read` | `acc`, `cmp` | `L` | `plan:base` (`no`) | Просмотр реестра пофамильных мест `access.acc_app_seat_assignments` |
| | | `org.seats.manage` **`*`** | `acc` | `C` | `plan:base` (`no`) | Выдача/отзыв/перенос (`transferAppSeat`), пиннинг (`is_pinned`) мест (`org.seat.manage`) |
| | | `org.account.manage_ownership` **`*`** | `acc` | `C` | `plan:base` (`no`) | Владение аккаунтом; субъект DB-триггера Anti-Lockout (`>= 1` активный владелец) |
| 7 | `Access` (`access`) | `access.catalog.view` | `acc`, `cmp` | `L` | `plan:base` (`no`) | Чтение скомпилированного каталога прав и FLS-полей |
| | | `access.roles.view` | `acc`, `cmp` | `L` | `plan:base` (`no`) | Просмотр системных пресетных и пользовательских ролей |
| | | `access.roles.manage` **`*`** | `acc`, `cmp` | `C` | `plan:base` (`no`) | Создание/правка/удаление ролей и FLS (под `AntiEscalationPolicyGuard`) |
| | | `access.assignments.view` | `acc`, `cmp`, `dept` | `L` | `plan:base` (`no`) | Просмотр назначений ролей на узлы оргструктуры и ресурсы |
| | | `access.assignments.manage` | `acc`, `cmp`, `dept`, `prj` | `C` | `plan:base` (`no`) | Назначение/снятие ролей (с Poset-проверкой и Anti-Lockout) |
| | | `access.share.manage` | `cmp`, `dept`, `prj`, `res` | `E` | `plan:base` (`no`) | Точечный шаринг сущностей (`access.acc_entity_shares`) |
| | | `access.session.switch_role` | `own` | `S` | `plan:base` (`no`) | Переключение собственной единственной активной роли (`role_epoch++`) |
| | | `access.audit.explain` | `acc`, `cmp`, `own` | `L` | `plan:base` (`no`) | Трассировка 7-контурного решения (`access_explain_decision`) |
| 8 | `Settings` (`settings`) | `settings.schema.view` | `acc`, `cmp` | `L` | `plan:base` (`no`) | Чтение каталога настроек модулей (JSON Schema 2020-12) |
| | | `settings.value.read` | `acc`, `cmp`, `dept`, `own` | `L` | `plan:base` (`no`) | Чтение эффективных настроек (секреты не возвращаются в открытом виде) |
| | | `settings.value.update` | `acc`, `cmp`, `dept`, `own` | `E` | `plan:base` (`no`) | Обновление настроек на своём уровне каскада (с учётом `locked_by_parent`) |
| | | `settings.lock.manage` | `acc`, `cmp` | `C` | `plan:base` (`no`) | Установка/снятие принудительных блокировок `locked_by_parent` |
| | | `settings.secret.rotate` | `acc`, `cmp` | `C` | `plan:base` (`no`) | Запись/ротация XChaCha20-Poly1305 секретов настроек |
| 9 | `EntityDirectory` (`entities`) | `entities.type.view` | `acc`, `cmp` | `L` | `plan:base` (`no`) | Чтение реестра типов `EntityTypeRegistry` |
| | | `entities.link.view` | `cmp`, `dept`, `prj`, `res`, `own` | `L` | `plan:base` (`no`) | Просмотр графа связей сущностей (фильтрация по `EntityAuthority`) |
| | | `entities.link.manage` | `cmp`, `dept`, `prj`, `res`, `own` | `S` | `plan:base` (`no`) | Создание/удаление связей между сущностями |
| | | `entities.search.query` | `acc`, `cmp`, `dept`, `own` | `L` | `plan:base` (`no`) | Глобальный анти-оракульный FTS по доступным полям |
| | | `entities.privacy.erase` | `acc`, `cmp` | `C` | `plan:base` (`no`) | Оркестрация удаления/псевдонимизации ПДн по 152-ФЗ (с проверкой 402-ФЗ) |
| 10 | `SavedViews` (`views`) | `views.view.read` | `acc`, `cmp`, `dept`, `prj`, `own` | `L` | `plan:base` (`no`) | Использование личных и расшаренных представлений (с FLS Anti-Oracle) |
| | | `views.view.manage_own` | `own` | `S` | `plan:base` (`no`) | Создание/изменение/удаление собственных сохранённых видов |
| | | `views.view.publish_shared` | `acc`, `cmp`, `dept`, `prj` | `E` | `plan:base` (`no`) | Публикация общих видов на компанию, отдел или проект |
| 11 | `Projects` (`projects`) | `projects.project.view` | `acc`, `cmp`, `dept`, `prj`, `own` | `L` | `plan:base` (`no`) | Просмотр карточек проектов и дашбордов `ProjectSpaces` |
| | | `projects.project.create` | `acc`, `cmp`, `dept` | `S` | `plan:base` (`no`) | Создание проектного пространства (+ автосвязка Диска/Чата/Ленты) |
| | | `projects.project.update` | `acc`, `cmp`, `dept`, `prj`, `own` | `S` | `plan:base` (`no`) | Изменение параметров, сроков и статусов проекта |
| | | `projects.project.archive` | `acc`, `cmp`, `dept`, `prj` | `E` | `plan:base` (`no`) | Архивация/закрытие проекта |
| | | `projects.member.manage` | `acc`, `cmp`, `dept`, `prj` | `E` | `plan:base` (`no`) | Управление участниками и ролями внутри `urn:flex:project:<id>:*` |
| 12 | `Boards` (`boards`) *(+ стадийная `Automation`)* | `boards.board.view` | `acc`, `cmp`, `dept`, `prj`, `pipe`, `own` | `L` | `plan:base` (`no`) | Просмотр досок Канбан/Скрам и колонок |
| | | `boards.board.manage` | `acc`, `cmp`, `dept`, `prj`, `pipe` | `E` | `plan:base` (`no`) | Настройка колонок, стадий, WIP-лимитов и обязательных полей стадий |
| | | `boards.card.move` | `cmp`, `dept`, `prj`, `pipe`, `res`, `own` | `S` | `plan:base` (`no`) | Перемещение карточек и пересчёт `LexoRank Base-62` |
| | | `boards.automation.view` | `acc`, `cmp`, `dept`, `prj`, `pipe` | `L` | `plan:base` (`no`) | Просмотр стадийных роботов и триггеров (`Automation`) |
| | | `boards.automation.manage` | `acc`, `cmp`, `dept`, `prj`, `pipe` | `E` | `plan:base` (`no`) | Создание/редактирование стадийных роботов (`causation_depth <= 8`) |
| 13 | `SmartProcesses` (`smart_process`) | `smart_process.definition.view` | `acc`, `cmp` | `L` | `plan:base` (`no`) | Чтение схем конструкторских смарт-процессов (`sp.<slug>`) |
| | | `smart_process.definition.manage` | `acc`, `cmp` | `C` | `plan:base` (`no`) | Создание/изменение типов, полей и leakproof-слотов смарт-процессов (`sp.entity.*`) |
| | | `smart_process.record.view` | `acc`, `cmp`, `dept`, `prj`, `pipe`, `res`, `own` | `L` | `plan:base` (`no`) | Просмотр записей смарт-процесса (`sp.record.view`) |
| | | `smart_process.record.create` | `cmp`, `dept`, `prj`, `pipe`, `own` | `S` | `plan:base` (`no`) | Создание записей смарт-процесса |
| | | `smart_process.record.update` | `cmp`, `dept`, `prj`, `pipe`, `res`, `own` | `S` | `plan:base` (`no`) | Редактирование записей и смена стадий смарт-процесса |
| | | `smart_process.record.delete` | `cmp`, `dept`, `prj`, `res` | `E` | `plan:base` (`no`) | Удаление записей смарт-процесса |
| | | `smart_process.record.export` | `acc`, `cmp`, `dept`, `prj` | `C` | `plan:base` (`no`) | Экспорт реестра смарт-процесса (4-й контур FLS) |
| 14 | `Workflows` (`workflows`) | `workflows.definition.view` | `acc`, `cmp` | `L` | `plan:base` (`no`) | Просмотр BPM/DAG-шаблонов согласований (`proc.definition.view`) |
| | | `workflows.definition.manage` | `acc`, `cmp` | `C` | `plan:base` (`no`) | Публикация и версионирование графов `DagEngine` (`proc.definition.manage`) |
| | | `workflows.instance.view` | `acc`, `cmp`, `dept`, `prj`, `res`, `own` | `L` | `plan:base` (`no`) | Просмотр экземпляров бизнес-процессов |
| | | `workflows.instance.start` | `cmp`, `dept`, `prj`, `res`, `own` | `S` | `plan:base` (`no`) | Запуск экземпляра процесса |
| | | `workflows.instance.signal` | `cmp`, `dept`, `prj`, `res`, `own` | `E` | `plan:base` (`no`) | Подача сигнала / утверждение или отклонение шага согласования |
| | | `workflows.instance.cancel` | `acc`, `cmp`, `dept`, `prj`, `own` | `E` | `plan:base` (`no`) | Принудительная отмена запущенного процесса |
| 15 | `VerticalHost` (`vertical_host`) | `vertical_host.app.view` | `acc`, `cmp` | `L` | `plan:base` (`no`) | Просмотр установленных приложений (`mod.installed_apps`) и их статусов |
| | | `vertical_host.app.install` | `acc` | `C` | `plan:base` (`no`) | Установка/сидирование Tier 1/2/3 приложений (0 runtime DDL) |
| | | `vertical_host.app.upgrade` | `acc` | `C` | `plan:base` (`no`) | Выполнение 3-way SHA-256 обновления сидов и манифеста |
| | | `vertical_host.app.offboard` | `acc` | `C` | `plan:base` (`no`) | Экспорт архива и перевод приложения в `archived_pending_purge` / `purged` |
| | | `vertical_host.placement.read` | `acc`, `cmp`, `own` | `L` | `plan:base` (`no`) | Резолюция видимых UI-слотов `AppPlacements` для текущего актора |

#### В. Клетка `apps/crm` — Domain Ring (5 модулей + резервный `Marketing`)

| # | Модуль (`<domain>`) | Ключ права (`<domain>.<resource>.<action>`) | Допустимые области назначения | Риск | Слот (`AppSeat`) | Назначение / N−1 алиас |
|---|---|---|---|---|---|---|
| 16 | `Sales` (`sales`) | `sales.lead.view` | `acc`, `cmp`, `dept`, `pipe`, `res`, `own` | `L` | `plan:base` (`no`) | Просмотр лидов и обращений (`crm.crm.lead.view`) |
| | | `sales.lead.create` | `cmp`, `dept`, `pipe`, `own` | `S` | `plan:base` (`no`) | Создание лида / обращения |
| | | `sales.lead.update` | `cmp`, `dept`, `pipe`, `res`, `own` | `S` | `plan:base` (`no`) | Редактирование, распределение и конвертация лида |
| | | `sales.lead.delete` | `acc`, `cmp`, `dept` | `E` | `plan:base` (`no`) | Удаление лида |
| | | `sales.contact.view` | `acc`, `cmp`, `dept`, `res`, `own` | `L` | `plan:base` (`no`) | Просмотр контактов (ПДн под FLS) |
| | | `sales.contact.create` | `cmp`, `dept`, `own` | `S` | `plan:base` (`no`) | Создание контакта |
| | | `sales.contact.update` | `cmp`, `dept`, `res`, `own` | `S` | `plan:base` (`no`) | Изменение контакта |
| | | `sales.contact.delete` | `acc`, `cmp`, `dept` | `E` | `plan:base` (`no`) | Удаление контакта |
| | | `sales.contact.merge` | `acc`, `cmp`, `dept` | `C` | `plan:base` (`no`) | Слияние дублей контактов (перевод чата в `read_only_merged`) |
| | | `sales.company.view` | `acc`, `cmp`, `dept`, `res`, `own` | `L` | `plan:base` (`no`) | Просмотр контрагентов-юрлиц |
| | | `sales.company.create` | `cmp`, `dept`, `own` | `S` | `plan:base` (`no`) | Создание контрагента |
| | | `sales.company.update` | `cmp`, `dept`, `res`, `own` | `S` | `plan:base` (`no`) | Редактирование и слияние контрагентов |
| | | `sales.company.delete` | `acc`, `cmp`, `dept` | `E` | `plan:base` (`no`) | Удаление контрагента |
| | | `sales.deal.view` | `acc`, `cmp`, `dept`, `pipe`, `res`, `own` | `L` | `plan:base` (`no`) | Просмотр сделок (`crm.crm.deal.view`) |
| | | `sales.deal.create` | `cmp`, `dept`, `pipe`, `own` | `S` | `plan:base` (`no`) | Создание сделки |
| | | `sales.deal.update` | `cmp`, `dept`, `pipe`, `res`, `own` | `S` | `plan:base` (`no`) | Редактирование полей, позиций и таймлайна сделки |
| | | `sales.deal.move_stage` | `cmp`, `dept`, `pipe`, `res`, `own` | `E` | `plan:base` (`no`) | Перевод сделки по стадиям (поддерживает `supportsStageScoping = true`) |
| | | `sales.deal.delete` | `acc`, `cmp`, `dept`, `pipe` | `C` | `plan:base` (`no`) | Удаление сделки |
| | | `sales.deal.export` | `acc`, `cmp`, `dept`, `pipe` | `C` | `plan:base` (`no`) | Экспорт базы сделок/контактов (4-й контур FLS + постраничный fence) |
| | | `sales.pipeline.manage` | `acc`, `cmp` | `E` | `plan:base` (`no`) | Настройка воронок, стадий, вероятностей и аналитики |
| 17 | `Tasks` (`tasks`) | `tasks.task.view` | `acc`, `cmp`, `dept`, `prj`, `pipe`, `res`, `own` | `L` | `plan:base` (`no`) | Просмотр задач (`tsk.task.view`) |
| | | `tasks.task.create` | `cmp`, `dept`, `prj`, `pipe`, `own` | `S` | `plan:base` (`no`) | Создание задачи / подзадачи (`tsk.task.create`) |
| | | `tasks.task.update` | `cmp`, `dept`, `prj`, `pipe`, `res`, `own` | `S` | `plan:base` (`no`) | Редактирование задачи, чек-листов, зависимостей и сроков |
| | | `tasks.task.assign` | `cmp`, `dept`, `prj`, `res`, `own` | `S` | `plan:base` (`no`) | Назначение исполнителя, соисполнителей и наблюдателей |
| | | `tasks.task.complete` | `cmp`, `dept`, `prj`, `res`, `own` | `S` | `plan:base` (`no`) | Завершение / приёмка / возврат в работу задачи |
| | | `tasks.task.delete` | `acc`, `cmp`, `dept`, `prj`, `own` | `E` | `plan:base` (`no`) | Удаление задачи |
| | | `tasks.template.manage` | `acc`, `cmp`, `dept`, `prj` | `E` | `plan:base` (`no`) | Управление шаблонами и регулярными правилами задач |
| | | `tasks.timelog.record` | `prj`, `res`, `own` | `S` | `plan:base` (`no`) | Списание трудозатрат по задаче |
| 18 | `Calendar` (`calendar`) | `calendar.event.view` | `acc`, `cmp`, `dept`, `prj`, `res`, `own` | `L` | `plan:base` (`no`) | Просмотр событий и занятости (`cal.event.view`) |
| | | `calendar.event.create` | `cmp`, `dept`, `prj`, `own` | `S` | `plan:base` (`no`) | Создание встреч и бронирование переговорных |
| | | `calendar.event.update` | `cmp`, `dept`, `prj`, `res`, `own` | `S` | `plan:base` (`no`) | Изменение и перенос событий |
| | | `calendar.event.delete` | `cmp`, `dept`, `prj`, `res`, `own` | `E` | `plan:base` (`no`) | Отмена/удаление событий |
| | | `calendar.work_calendar.view` | `acc`, `cmp` | `L` | `plan:base` (`no`) | Чтение производственного календаря РФ (`calendar.work_calendars`) |
| | | `calendar.work_calendar.manage` | `acc`, `cmp` | `E` | `plan:base` (`no`) | Редактирование праздников, переносов и региональных графиков |
| 19 | `Attendance` (`attendance`) | `attendance.shift.clock` | `own` | `S` | `plan:base` (`no`) | Начало/перерыв/завершение собственного рабочего дня (`att.shift.clock`) |
| | | `attendance.timesheet.view` | `acc`, `cmp`, `dept`, `own` | `L` | `plan:base` (`no`) | Просмотр табелей учёта рабочего времени (`att.timesheet.view`) |
| | | `attendance.timesheet.approve` | `acc`, `cmp`, `dept` | `E` | `plan:base` (`no`) | Утверждение и корректировка табелей (`att.timesheet.approve`) |
| | | `attendance.schedule.manage` | `acc`, `cmp`, `dept` | `E` | `plan:base` (`no`) | Настройка сменных графиков и правил опозданий |
| | | `attendance.absence.request` | `own` | `S` | `plan:base` (`no`) | Подача заявок на отпуск/больничный/отгул |
| | | `attendance.absence.approve` | `acc`, `cmp`, `dept` | `E` | `plan:base` (`no`) | Согласование отсутствий сотрудников |
| 20 | `Commerce` (`commerce`) | `commerce.catalog.view` | `acc`, `cmp` | `L` | `plan:base` (`no`) | Просмотр каталога товаров, SKU и прайс-листов |
| | | `commerce.catalog.manage` | `acc`, `cmp` | `E` | `plan:base` (`no`) | Управление товарами, ценами, налогами и остатками `Commerz` |
| | | `commerce.quote.view` | `acc`, `cmp`, `dept`, `res`, `own` | `L` | `plan:base` (`no`) | Просмотр КП и счетов клиентам |
| | | `commerce.quote.manage` | `cmp`, `dept`, `res`, `own` | `S` | `plan:base` (`no`) | Формирование КП, применение скидок в пределах лимита роли |
| | | `commerce.order.view` | `acc`, `cmp`, `dept`, `res`, `own` | `L` | `plan:base` (`no`) | Просмотр заказов клиентов |
| | | `commerce.order.create` | `cmp`, `dept`, `own` | `S` | `plan:base` (`no`) | Оформление заказа / счёта на оплату |
| | | `commerce.order.cancel` | `acc`, `cmp`, `dept`, `res` | `C` | `plan:base` (`no`) | Отмена заказа и возврат резерва остатков |
| *(рез.)* | `Marketing` (`marketing`) | `marketing.campaign.view` | `acc`, `cmp`, `dept` | `L` | `plan:base` (`no`) | Просмотр маркетинговых кампаний и сегментов (`mkg.campaign.view`) |
| | | `marketing.campaign.manage` | `acc`, `cmp`, `dept` | `E` | `plan:base` (`no`) | Создание/запуск кампаний и рассылок (`mkg.campaign.manage`) |

#### Г. Клетка `apps/files` — Документы, Диск, Таблицы и Шаблоны (4 модуля)

| # | Модуль (`<domain>`) | Ключ права (`<domain>.<resource>.<action>`) | Допустимые области назначения | Риск | Слот (`AppSeat`) | Назначение / N−1 алиас |
|---|---|---|---|---|---|---|
| 21 | `DocumentVault` (`files`) | `files.drive.view` | `acc`, `cmp`, `dept`, `prj`, `res`, `own` | `L` | `plan:base` (`no`) | Просмотр дисков, папок и метаданных (`office_files.company_drive.read`) |
| | | `files.node.upload` | `cmp`, `dept`, `prj`, `res`, `own` | `S` | `plan:base` (`no`) | Потоковая загрузка файлов (TUS 1.0 / S3) |
| | | `files.node.download` | `cmp`, `dept`, `prj`, `res`, `own` | `S` | `plan:base` (`no`) | Скачивание бинарных файлов (проверка ClamAV + `entity_acl_mirrors`) |
| | | `files.node.update` | `cmp`, `dept`, `prj`, `res`, `own` | `S` | `plan:base` (`no`) | Переименование, перемещение, загрузка новых версий |
| | | `files.node.delete` | `cmp`, `dept`, `prj`, `res`, `own` | `E` | `plan:base` (`no`) | Удаление в корзину (с проверкой `legal_hold`) |
| | | `files.node.purge` | `acc`, `cmp` | `C` | `plan:base` (`no`) | Безвозвратное уничтожение / крипто-шреддинг DEK (после PITR + 402-ФЗ) |
| | | `files.share.manage` | `cmp`, `dept`, `prj`, `res`, `own` | `E` | `plan:base` (`no`) | Внутренние и публичные ссылки-шары с паролем/TTL |
| | | `files.legal_hold.manage` | `acc`, `cmp` | `C` | `plan:base` (`no`) | Постановка/снятие `statutory_402fz` / судебного `legal_hold` |
| 22 | `Collab` (`collab`) | `collab.document.edit` | `cmp`, `dept`, `prj`, `res`, `own` | `S` | `addon:collab` (`no`) | Совместное редактирование в Hocuspocus v4 (4-векторный `pv` забор) |
| | | `collab.comment.manage` | `cmp`, `dept`, `prj`, `res`, `own` | `S` | `addon:collab` (`no`) | Якорные комментарии и треды рецензирования |
| | | `collab.suggestion.review` | `cmp`, `dept`, `prj`, `res` | `E` | `addon:collab` (`no`) | Принятие/отклонение правок и AI-предложений (`v_document_suggestions`) |
| | | `collab.revision.pin` | `cmp`, `dept`, `prj`, `res` | `E` | `addon:collab` (`no`) | Закрепление именованной ревизии и обмен DOCX |
| 23 | `Spreadsheets` (`sheets`) | `sheets.workbook.view` | `cmp`, `dept`, `prj`, `res`, `own` | `L` | `addon:sheets` (`no`) | Просмотр таблиц Univer и диапазонов ячеек |
| | | `sheets.workbook.edit` | `cmp`, `dept`, `prj`, `res`, `own` | `S` | `addon:sheets` (`no`) | Изменение ячеек, формул и листов книги |
| | | `sheets.workbook.export` | `cmp`, `dept`, `prj`, `res` | `E` | `addon:sheets` (`no`) | Экспорт XLSX / CSV (4-й контур FLS) |
| 24 | `DocumentTemplates` (`templates`) | `templates.template.view` | `acc`, `cmp`, `dept` | `L` | `plan:base` (`no`) | Просмотр шаблонов Typst / печатных форм |
| | | `templates.template.manage` | `acc`, `cmp` | `E` | `plan:base` (`no`) | Загрузка и версионирование `.typ` шаблонов |
| | | `templates.document.render` | `cmp`, `dept`, `prj`, `res`, `own` | `S` | `plan:base` (`no`) | Генерация PDF/DOCX по сущности (4-й контур FLS перед рендером!) |

#### Д. Клетка `apps/messenger` — Мессенджер и Уведомления (2 модуля)

| # | Модуль (`<domain>`) | Ключ права (`<domain>.<resource>.<action>`) | Допустимые области назначения | Риск | Слот (`AppSeat`) | Назначение / N−1 алиас |
|---|---|---|---|---|---|---|
| 25 | `Messenger` (`messenger`) | `messenger.channel.view` | `cmp`, `dept`, `prj`, `res`, `own` | `L` | `plan:base` (`no`) | Просмотр каналов, ДМ и дискуссий сущностей (`comms.channel.view`) |
| | | `messenger.channel.create` | `cmp`, `dept`, `prj`, `own` | `S` | `plan:base` (`no`) | Создание групповых чатов и форумов |
| | | `messenger.channel.manage` | `acc`, `cmp`, `dept`, `prj`, `res` | `E` | `plan:base` (`no`) | Управление составом, архивацией и политиками канала |
| | | `messenger.message.send` | `cmp`, `dept`, `prj`, `res`, `own` | `S` | `plan:base` (`no`) | Отправка сообщений, вложений, голосовых и опросов |
| | | `messenger.message.moderate` | `acc`, `cmp`, `dept`, `prj`, `res` | `E` | `plan:base` (`no`) | Удаление/закрепление чужих сообщений в модерируемых каналах |
| | | `messenger.whisper.send` | `cmp`, `dept`, `res`, `own` | `S` | `plan:base` (`no`) | Внутренние заметки `internal_whisper` (барьер перед `Proxyma`) |
| | | `messenger.omnichannel.reply` | `cmp`, `dept`, `pipe`, `res` | `E` | `plan:base` (`no`) | Ответ внешнему клиенту в омниканал через `Proxyma` |
| | | `messenger.omnichannel.manage` | `acc`, `cmp` | `C` | `plan:base` (`no`) | Подключение внешних мессенджеров/телефонии и очередей линий |
| 26 | `Notifications` (`notifications`) | `notifications.inbox.read` | `own` | `L` | `plan:base` (`no`) | Чтение собственных уведомлений (`ntf.inbox.read`) |
| | | `notifications.preferences.update` | `own` | `S` | `plan:base` (`no`) | Настройка каналов доставки, тихих часов и дайджестов |
| | | `notifications.policy.manage` | `acc`, `cmp` | `E` | `plan:base` (`no`) | Управление глобальными шаблонами уведомлений и SMTP/Push профилями |

#### Е. Клетка `apps/feed` — Корпоративная лента и WORM-аудит (2 модуля)

| # | Модуль (`<domain>`) | Ключ права (`<domain>.<resource>.<action>`) | Допустимые области назначения | Риск | Слот (`AppSeat`) | Назначение / N−1 алиас |
|---|---|---|---|---|---|---|
| 27 | `Feed` (`feed`) | `feed.post.view` | `acc`, `cmp`, `dept`, `prj`, `own` | `L` | `plan:base` (`no`) | Чтение ленты, постов и опросов (`soc.post.view`) |
| | | `feed.post.create` | `cmp`, `dept`, `prj`, `own` | `S` | `plan:base` (`no`) | Публикация постов, комментариев и реакций (`soc.post.create`) |
| | | `feed.post.moderate` | `acc`, `cmp`, `dept`, `prj` | `E` | `plan:base` (`no`) | Модерация, скрытие и редактирование чужих публикаций |
| | | `feed.announcement.publish` | `acc`, `cmp`, `dept` | `E` | `plan:base` (`no`) | Обязательные объявления с подтверждением ознакомления |
| | | `feed.group.manage` | `acc`, `cmp`, `dept`, `prj` | `E` | `plan:base` (`no`) | Управление тематическими группами `SocKit` |
| 28 | `Audit` (`audit`) | `audit.log.view` | `acc`, `cmp` | `E` | `plan:base` (`no`) | Чтение WORM-журнала безопасности и действий пользователей |
| | | `audit.log.export` | `acc`, `cmp` | `C` | `plan:base` (`no`) | Экспорт криптографически подписанного аудита (4-й контур FLS) |
| | | `audit.webhook.view` | `acc`, `cmp` | `L` | `plan:base` (`no`) | Просмотр исходящих вебхуков и журнала доставок |
| | | `audit.webhook.manage` | `acc`, `cmp` | `C` | `plan:base` (`no`) | Создание/ротация секретов исходящих вебхуков через `Proxyma` |

#### Ж. Клетка `apps/ai` — AI Gateway, `McpHub`, RAG и Egress (5 модулей)

> **Инвариант безопасности `NL-KEY-011`:** пользовательские роли **не содержат** грантов вида `ai.*`. Административные права настройки AI-модулей ниже имеют явный домен модуля (`agents`, `mcp`, `knowledge`, `office_ai`, `egress`) и `riskClass = Elevated | Critical`; прикладное использование AI-инструментов сотрудником требует **бизнес-права целевого модуля** + фичи `ai.mcp.enabled` (и `mcp.write.enabled` для записи).

| # | Модуль (`<domain>`) | Ключ права (`<domain>.<resource>.<action>`) | Допустимые области назначения | Риск | Слот (`AppSeat`) | Назначение (`grantableToCustomRoles`) |
|---|---|---|---|---|---|---|
| 29 | `McpHub` (`mcp`) | `mcp.session.connect` | `cmp`, `own` | `S` | `plan:base` (`no`) | Подключение внешнего/встроенного MCP-клиента (`true`, под `ai.mcp.enabled`) |
| | | `mcp.confirmation.approve` | `cmp`, `dept`, `prj`, `res`, `own` | `C` | `plan:base` (`no`) | Подтверждение 2-фазного HITL-билета `ConfirmationGate` (`at1:`, `true`) |
| | | `mcp.catalog.manage` | `acc` | `C` | `plan:base` (`no`) | Включение/пиннинг федеративных MCP-серверов (`schema_sha256`, `true`) |
| 30 | `AgentRuntime` (`agents`) | `agents.run.execute` | `cmp`, `dept`, `prj`, `own` | `S` | `plan:base` (`no`) | Запуск AI-агента от имени текущей активной роли (`true`, `Taint Lattice`) |
| | | `agents.profile.manage` | `acc`, `cmp` | `C` | `plan:base` (`no`) | Настройка системных промптов, профилей агентов и политик `AgenTools` (`true`) |
| | | `agents.pii_map.audit` | `acc` | `C` | `plan:base` (`no`) | Аудит событий токенизации ПДн 152-ФЗ (без доступа к raw plaintext, `false`) |
| 31 | `KnowledgeRag` (`knowledge`) | `knowledge.base.query` | `acc`, `cmp`, `dept`, `prj`, `own` | `L` | `plan:base` (`no`) | Семантический поиск `KnowKit` RAG (Zero-Lag Batch Wire ACL + FLS, `true`) |
| | | `knowledge.mount.manage` | `acc`, `cmp`, `dept`, `prj` | `E` | `plan:base` (`no`) | Монтирование источников знаний в `ai.ai_catalog_mounts` (`true`) |
| | | `knowledge.source.reindex` | `acc`, `cmp` | `E` | `plan:base` (`no`) | Принудительная переиндексация и очистка чанков (`true`) |
| 32 | `OfficeAiBridge` (`office_ai`) | `office_ai.suggestion.create` | `cmp`, `dept`, `prj`, `res`, `own` | `S` | `addon:collab` (`no`) | Генерация AI-правок в `v_document_suggestions` (`vaulter-ai`, `true`) |
| | | `office_ai.sheet.analyze` | `cmp`, `dept`, `prj`, `res`, `own` | `S` | `addon:sheets` (`no`) | AI-анализ и генерация формул в таблицах (`true`) |
| 33 | `ExternalEgress` (`egress`) | `egress.route.view` | `acc` | `L` | `plan:base` (`no`) | Просмотр маршрутов, квот и телеметрии `Proxyma` (`true`) |
| | | `egress.route.manage` | `acc` | `C` | `plan:base` (`no`) | Управление allowlist-маршрутами, mTLS и секретами `Proxyma` (`true`) |

#### З. Вертикали (`modules/verticals/*`) — подключаются плагинно через `PermissionCatalogContributor` (0 строк в ядре!)

| Вертикаль (`<domain>`) | Ключ права (`<domain>.<resource>.<action>`) | Допустимые области назначения | Риск | Слот (`AppSeat`) | Назначение / N−1 алиас |
|---|---|---|---|---|---|
| **Construction** (`construction`, `modules/verticals/Construction`) | `construction.site.view` | `acc`, `cmp`, `dept`, `prj`, `res`, `own` | `L` | `app:construction` **или** `app:construction_external` (`yes`) | Просмотр стройобъектов `ltree` (`cns.object.view`); для `external` строго `res` (`assigned_object`) |
| | `construction.site.manage` | `acc`, `cmp`, `dept`, `prj`, `res` | `E` | `app:construction` (`yes`) | Создание/изменение объектов, этапов и структуры СМР |
| | `construction.estimate.view` | `acc`, `cmp`, `dept`, `prj`, `res` | `L` | `app:construction` (`yes`) | Просмотр локальных смет (маржа/себестоимость под FLS) |
| | `construction.estimate.manage` | `cmp`, `dept`, `prj`, `res` | `E` | `app:construction` (`yes`) | Импорт/редактирование смет, валидация 421/пр (`AgentHub::SmetaValidator`) |
| | `construction.ks_act.view` | `acc`, `cmp`, `dept`, `prj`, `res` | `L` | `app:construction` **или** `app:construction_external` (`yes`) | Просмотр актов КС-2/КС-3 |
| | `construction.ks_act.manage` | `cmp`, `dept`, `prj`, `res` | `E` | `app:construction` (`yes`) | Формирование КС-2/КС-3, выгрузка ФНС 691@, публикация `core.finance.document_ready.v1` |
| | `construction.ks_act.sign_external` | `res` | `C` | `app:construction_external` (`yes`) | Согласование/замечания внешнего технадзора и субподрядчика по объекту |
| | `construction.journal.record` | `cmp`, `dept`, `prj`, `res`, `own` | `S` | `app:construction` **или** `app:construction_external` (`yes`) | Записи в ОЖР, фотофиксация, предписания |
| | `construction.subcontractor.assign` | `acc`, `cmp`, `prj`, `res` | `E` | `app:construction` (`yes`) | Привязка внешнего участника к конкретному `construction.site:<uuid>` |
| **Hospitality** (`hospitality`, `modules/verticals/Hospitality`) | `hospitality.property.view` | `acc`, `cmp`, `res` | `L` | `app:hospitality` (`yes`) | Просмотр номерного фонда, категорий и шахматки (`hotel.property.view`) |
| | `hospitality.property.manage` | `acc`, `cmp`, `res` | `E` | `app:hospitality` (`yes`) | Управление объектами размещения, номерами и статусами уборки |
| | `hospitality.rate_plan.manage` | `acc`, `cmp`, `res` | `E` | `app:hospitality` (`yes`) | Сезонные тарифы (`htl_seasonal_rates` `WITHOUT OVERLAPS`) и ограничения |
| | `hospitality.reservation.view` | `acc`, `cmp`, `res`, `own` | `L` | `app:hospitality` (`yes`) | Просмотр броней (паспортные ПДн гостя под FLS) |
| | `hospitality.reservation.manage` | `cmp`, `res` | `S` | `app:hospitality` (`yes`) | Создание, переселение, check-in и отмена бронирований |
| | `hospitality.folio.charge` | `cmp`, `res` | `E` | `app:hospitality` (`yes`) | Начисление услуг в фолио и check-out (`core.finance.document_ready.v1`) |
| | `hospitality.folio.refund` | `acc`, `cmp`, `res` | `C` | `app:hospitality` (`yes`) | Возврат и корректировка закрытого фолио |
| | `hospitality.housekeeping.update` | `cmp`, `res`, `own` | `S` | `app:hospitality` (`yes`) | Обновление статусов уборки и техобслуживания номеров |
| **Accounting** (`accounting`, `modules/verticals/Accounting`, слот `app:accounting`) | `accounting.document.view` | `acc`, `cmp`, `res` | `L` | `app:accounting` (`yes`) | Просмотр первичных документов, УПД 5.03, актов |
| | `accounting.document.issue` | `acc`, `cmp` | `E` | `app:accounting` (`yes`) | Выпуск и подписание УКЭП УПД 5.03 / УКД 5.02 (`statutory_402fz`) |
| | `accounting.closing.manage` | `acc`, `cmp` | `C` | `app:accounting` (`yes`) | Закрытие отчётных периодов и блокировка первички |

#### И. Федерация 1st-Party Sibling **`iFina` (`aifina.*`, слот `app:accounting`, `trust_tier = first_party_sibling`)**

> Подключается через `FederatedModule` + `AiFinaPermissionCatalogContributor` (0 строк в ядре `Access`). Разблокирована по `CF-22` строго при наличии активного слота `app:accounting` у аккаунта и верифицированного личного `AppSeat(app:accounting)` у актора.

| Федерация (`<domain>`) | Ключ права (`<domain>.<resource>.<action>`) | Допустимые области назначения | Риск | Слот (`AppSeat`) | Назначение |
|---|---|---|---|---|---|
| **`iFina`** (`aifina`) | `aifina.workspace.access` | `acc`, `cmp` | `S` | `app:accounting` (`yes`) | Доступ к UI-слотам `AppPlacements` (`navigation.sidebar.item`, `entity.card.tab/sidebar`) и SSO-делегации RFC 8707 |
| | `aifina.ledger.read` | `acc`, `cmp` | `L` | `app:accounting` (`yes`) | Чтение Главной книги, ОСВ, проводок и сальдо контрагентов (`aifina_get_counterparty_balance`, `aifina_list_ledger_entries`) |
| | `aifina.reconciliation.read` | `acc`, `cmp` | `L` | `app:accounting` (`yes`) | Просмотр сверок CRM ↔ `iFina` и расхождений (`aifina_reconcile_invoice_status`) |
| | `aifina.reconciliation.resolve` | `acc`, `cmp` | `E` | `app:accounting` (`yes`) | Ручное квитирование и разрешение расхождений `aifina.reconciliation.discrepancy.v1` |
| | `aifina.payments.draft` | `acc`, `cmp` | `C` | `app:accounting` (`yes`) | Создание **черновика** платёжного поручения (`aifina_create_payment_order_draft`, обязателен HITL `confirm_on_write`) |
| | `aifina.export.dispatch` | `acc`, `cmp` | `E` | `app:accounting` (`yes`) | Ручная повторная отправка/синхронизация документов по N−1 `AiFinaExportPort` / Outbox |
| | `aifina.settings.manage` | `acc` | `C` | `app:accounting` (`yes`) | Настройка маппинга счетов, организаций и ключей интеграции `iFina` |

#### К. Инфраструктурные Wire / Webhook права (`grantableToCustomRoles = false`, только `WireServicePrincipal`)

- `wire.central.entitlements_sync`, `wire.central.seats_allocate`, `wire.central.ai_metering`, `wire.central.identity_assert`
- `wire.crm.access_evaluate`, `wire.crm.entities_authority`, `wire.crm.sales_ingest`, `wire.crm.settings_snapshot`
- `wire.files.acl_sync`, `wire.files.render_snapshot`, `wire.files.collab_bump_pv`
- `wire.messenger.discussion_sync`, `wire.messenger.notify_dispatch`
- `wire.feed.audit_append`, `wire.feed.activity_publish`
- `wire.ai.mcp_dispatch`, `wire.ai.rag_retrieve`, `wire.ai.egress_proxy`
- `webhooks.messenger.inbound`, `webhooks.audit.outbound`, `webhooks.aifina.inbound`, `webhooks.aifina.outbound`, `webhooks.billing.inbound`

---

### 1.4. Системные пресеты ролей (децентрализованная сборка без хардкода вертикалей в ядре)

В ядре `Access` существуют **только 5 нейтральных архетипов (`SystemRoleArchetype`)**. Ядро **не знает** о `Construction`, `Hospitality`, `Accounting` или `iFina`. Каждый модуль и каждая вертикаль возвращают объекты `RolePresetContribution` из своего `PermissionCatalogContributor::rolePresets()`:
- либо **вклад в базовый архетип** (`targetArchetype !== null`, `tariffSlot = 'plan:base'`, `requiresAppSeat = false`) — дополняет 5 системных ролей горизонтальными правами своего модуля;
- либо **самостоятельный отраслевой пресет** (`targetArchetype === null`, `tariffSlot = 'app:<slug>'`, `requiresAppSeat = true`) — материализуется в тенанте (`access.acc_roles`) **только** при установке/активации соответствующего слота и автоматически привязывается к `required_app_slot = 'app:<slug>'`.

| Пресет / Архетип | Владелец (контрибьютор) | `required_app_slot` | Типовая область назначения | Состав прав и ключевые ограничения |
|---|---|---|---|---|
| **`system.account_owner`** (`SystemRoleArchetype::AccountOwner`) | Ядро `Access` + вклады `plan:base` модулей | `NULL` *(требует `plan:base`; для `app:*` нужен личный `AppSeat`!)* | `account` | Все 4 `SysCap` (`org.account.manage_ownership`, `org.seats.manage`, `entitlements.apps.manage`, `access.roles.manage`) + полный набор `plan:base` (`DataScope::HoldingAll`). **НЕ использует `#[SuperAdmin]`**. Субъект триггера Anti-Lockout (`>= 1` активный владелец). |
| **`system.company_admin`** (`SystemRoleArchetype::CompanyAdmin`) | Ядро `Access` + вклады `plan:base` модулей | `NULL` | `company` | Администратор конкретной компании холдинга: `org.department.manage`, `org.member.manage`, `access.roles.manage`, `access.assignments.manage`, `settings.value.update`, полные `DataScope::Company` права по модулям `plan:base`. Без `org.account.manage_ownership`, `entitlements.apps.manage`, `billing.payment_method.manage`. |
| **`system.department_head`** (`SystemRoleArchetype::DepartmentHead`) | Ядро `Access` + вклады `plan:base` модулей | `NULL` | `department_subtree` | Руководитель подразделения: `DataScope::DepartmentTree` на чтение/обновление/назначение в `Sales`, `Tasks`, `Calendar`, `Attendance` (`timesheet.approve`, `absence.approve`), `Projects`, `Boards`, `Files`, `Messenger`, `Feed`; `SavedViews` (`publish_shared` на свой отдел). |
| **`system.employee`** (`SystemRoleArchetype::StandardEmployee`) | Ядро `Access` + вклады `plan:base` модулей | `NULL` | `company` / `department_subtree` / `own` | Штатный сотрудник: `Sales` (`own`/`coassignee`), `Tasks` (`own`/`coassignee`/`project`), `Calendar` (`own`), `Attendance` (`shift.clock`, `absence.request`), `Files`/`Collab`/`Sheets` по ACL, `Messenger`/`Feed`, `KnowledgeRag` (`base.query`), `McpHub` (`session.connect`). Без `export` и без `Critical` мутаций. |
| **`system.external_collaborator`** (`SystemRoleArchetype::ExternalCollaborator`) | Ядро `Access` | `NULL` *(или standalone-слот приложения)* | `project` / `resource` | Минимальный гостевой доступ: `tasks.task.{view,update,complete}` (`assigned_object`), `files.drive.view` / `files.node.{upload,download}` (`assigned_object`), `messenger.channel.view` / `messenger.message.send` (`assigned_object`). Закрыты справочник `org.member.view`, `Sales`, `Audit`, `Billing`, глобальный поиск. |
| **`construction.project_manager`** *(вертикальный пресет)* | `modules/verticals/Construction` | `app:construction` | `company` / `project` / `resource` | Все `construction.*` права (`site`, `estimate`, `ks_act`, `journal`, `subcontractor.assign`) в `DataScope::Company` / `AssignedObject`. |
| **`construction.site_foreman`** *(вертикальный пресет)* | `modules/verticals/Construction` | `app:construction` | `resource` (`construction.site`) | `construction.site.view`, `construction.estimate.view` (FLS: `margin_minor = Hidden`, `cost_price_minor = Hidden`), `construction.ks_act.view`, `construction.journal.record`. |
| **`construction.subcontractor_viewer`** *(вертикальный пресет)* | `modules/verticals/Construction` | **`app:construction_external`** (`per_seat_standalone`) | `resource` (`construction.site:<uuid>`) | Заменяет удалённый захардкоженный `CnsSubcontractorViewer`: строго `DataScope::AssignedObject` на `construction.site.view`, `construction.ks_act.{view,sign_external}`, `construction.journal.record`; финансовые/сметные поля `Hidden`. |
| **`hospitality.front_desk`** *(вертикальный пресет)* | `modules/verticals/Hospitality` | `app:hospitality` | `resource` (`hospitality.property`) | `hospitality.property.view`, `hospitality.reservation.{view,manage}`, `hospitality.folio.charge`, `hospitality.housekeeping.update`. Паспорт гостя `Masked` в списках, `ReadWrite` в карточке check-in. |
| **`hospitality.revenue_manager`** *(вертикальный пресет)* | `modules/verticals/Hospitality` | `app:hospitality` | `company` / `resource` | Все `hospitality.*` включая `rate_plan.manage` и `folio.refund`. |
| **`accounting.chief_accountant`** *(вертикальный + `iFina` пресет)* | `modules/verticals/Accounting` + `AiFinaContributor` | **`app:accounting`** | `account` / `company` | Полные `accounting.*` + все `aifina.*` (`workspace.access`, `ledger.read`, `reconciliation.{read,resolve}`, `payments.draft`, `export.dispatch`, `settings.manage`) + `billing.invoices.read`. |

**Three-Way Diff при обновлении пресетов (`TenantPermissionCatalogSynchronizer`):**
- Таблица `access.acc_role_preset_lineage (account_id, role_id, preset_key, last_synced_hash, customized_keys jsonb)` фиксирует ключи, изменённые администратором тенанта.
- Обновление модуля применяет дельту **только** для ключей $k \notin \text{customized\_keys}$.
- Новое право с `RiskClass::Critical` **никогда** не добавляется автоматически в существующие роли при апгрейде (кроме `SystemRoleArchetype::AccountOwner`).

---
