# 05. Deep Research Report: Core CRM Domain

Архитектура модуля modules/crm-core/Crm (PG-схема crm в макро-клетке apps/crm-core) проектируется как строго типизированный OLTP-контур на стеке PHP 8.6, Laravel 13.8, PostgreSQL 19.0 (релиз GA от 19.11.2026<sup>1</sup>), Redis 7 и brick/money (brick/math ^1.0), изолированный физически на уровне выделенной БД аккаунта (L1) и логически через ENABLE + FORCE ROW LEVEL SECURITY с InitPlan-предикатами по company_id (L2)<sup>4</sup>. Предлагаемый дизайн закрывает системные дефекты рыночных CRM: первоклассная входная воронка crm_requests с режимом graceful_drain при переключении crm.lead_mode исключает принудительную авто-конверсию открытых лидов Bitrix24 и стирание истории «Неразобранного» amoCRM; гибридная модель РФ-реквизитов (crm_companies + crm_company_requisites + crm_company_bank_accounts) и нормализованный реестр crm_contact_channels без глобальных UNIQUE обеспечивают O(log N) омниканальный lookup при соблюдении инвариантов Н2 и Н3; однонаправленная синхронизация Commerz B2bQuotes → crm_deals (amount_mode = 'synced_quote') устраняет двунаправленные конфликты Salesforce при нуле кросс-схемных SQL FK; со-партиционированный по RANGE (occurred_at) таймлайн (crm_timeline + crm_timeline_targets) без DEFAULT-партиции обеспечивает безаварийный DETACH PARTITION CONCURRENTLY и целевой p95 \< 150 ms на 20M–200M строках<sup>6</sup>.

При переносе решений в спецификацию Сессии 2 строго разделяются существующие платформенные контракты (\[Existing SPI\]: TenantSqlTransaction, AzGuard, ActiveRoleGrantCondition, Visibility::visibleTo(), AccessPredicate, Tariffler/EntitlementSnapshot/CoverageDecision::\$limitMinor, WireClient, OutboxWriter, FencedConsumer, WakeupDriver/sys_wakeups, StateMachine::fire, MeetingPairService, Commerz/B2bQuotes/CustomerDirectory/SellableProvider, Vaulter, Chatom, StatelessMcpServer, CanonicalToolRegistry, AgenTools/ConfirmationGate) и проектируемые классы модуля modules/crm-core/Crm (\[New in Crm\]: StageTransitioner, TimelineWriter, RequestConversionService, LeadModeSwitchService, MoneyAllocator, Vat2026Calculator, DuplicateMatcher, EntityMergeService, RottenDealScheduler, BusinessCalendarService, ScopeCompiler, QuoteSyncPort). Ключевые внешние ориентиры по состоянию на ноябрь 2026 года: PostgreSQL 19.0 добавляет INSERT ... ON CONFLICT DO SELECT \[FOR UPDATE\] RETURNING, REPACK (CONCURRENTLY), pg_plan_advice/pg_stash_advice и параллельный autovacuum индексов (а по обзорам релиза также отключает jit по умолчанию)<sup>8</sup>; налоговая реформа РФ 2026 (425-ФЗ от 28.11.2025) повысила базовую ставку НДС до 22% (расчётная 22/122) при сохранении 10%, 0% и спецставок УСН 5%/7% с порогом освобождения 20 млн ₽<sup>12</sup>; Приказ Роскомнадзора № 140 и Постановление Правительства РФ № 1154 (действуют с 01.09.2025) закрепляют требования к обезличиванию и раздельному хранению обезличенного массива и таблицы соответствий<sup>15</sup>, что в FlexCRM обеспечивается локальной таблицей ai_pii_map в БД аккаунта отдельно от LLM-контекста.

Протокольная оговорка для apps/ai-gateway: в открытых ревизиях Model Context Protocol опубликованы версии 2024-11-05, 2025-03-26, 2025-06-18, 2025-11-25 и stateless-ревизия 2026-07-28, тогда как публичной спецификации с датой 2026-03-26 в официальных чейнджлогах MCP нет<sup>17</sup>. Внутренний профиль StatelessMcpServer (knowkit/mcp-bridge, 2026-03-26) проектируется как stateless HTTP-профиль с boundary-free JSON Schema, где аннотации (readOnlyHint, destructiveHint, idempotentHint, openWorldHint) используются только как подсказки хосту, а реальное принуждение прав и HITL выполняется на сервере через AzGuard и ConfirmationGate<sup>19</sup>, при полном запрете передачи секретов через form-mode elicitation<sup>20</sup>.

## 1. Конкурентный и SOTA-бенчмарк (8 эталонных CRM)

Сравнительный анализ восьми систем показывает, что деградация CRM на объёмах 50k–500k сделок определяется четырьмя структурными антипаттернами: неиндексируемыми EAV/UTS-таблицами пользовательских полей, синхронными каскадными обработчиками внутри пишущей транзакции, смешиванием сырого входящего потока с воронкой выручки и отсутствием однонаправленного владельца финансовых сумм между CRM и CPQ.

| **Система** | **Модель данных и ключевые паттерны** | **Узкие места и архитектурные ошибки** | **Что заимствовать в FlexCRM (modules/crm-core/Crm)** | **Что категорически не повторять** |
|----|----|----|----|----|
| **Bitrix24 CRM** | Два режима: Classic (Лиды → Сделки/Контакты/Компании) и Simple (входящие сразу в Сделки)<sup>22</sup>. Выделенные таблицы РФ-реквизитов b_crm_requisite, b_crm_requisite_address, b_crm_bank_detail<sup>24</sup>. Таймлайн разделён на b_crm_timeline, b_crm_timeline_bind (1:M привязки и rebind/transferOwnership) и b_crm_timeline_search<sup>28</sup>. Мультиполя в b_crm_field_multi<sup>30</sup>. | По разборам практиков внедрения (Habr/OTUS), на 50k+ сделок списки грузятся 8–15 с из-за отсутствия индексов на UF\_\* в b_uts_crm_deal (только PK VALUE_ID) и b_utm_crm_deal, N+1 (200–300 запросов на 50 сделок), дефолтного SELECT \*, генерации LIKE вместо = в D7 ORM, синхронных хендлеров OnAfterCrmDealUpdate и выгрузки всех b_user_field_enum (\>200–300 значений)<sup>31</sup>. Переключение Classic→Simple автоматически конвертирует все открытые лиды в сделки<sup>23</sup>. | Вынесение crm_company_requisites + crm_company_bank_accounts под РФ B2B и нерезидентов; схема crm_timeline + crm_timeline_targets (аналог b_crm_timeline_bind) с ребиндингом при конвертации; переключаемый режим лидов. | Принудительная массовая авто-конверсия открытых лидов при выключении lead_mode; EAV/UTS-таблицы с десятками неиндексированных UF\_\*; синхронный тяжёлый пересчёт в транзакции; SELECT \* в списочных API. |
| **amoCRM (Kommo)** | Входящая воронка «Неразобранное» (unsorted) с категориями sip \| mail \| chats \| forms и действиями accept, decline, link<sup>33</sup>. Нет отдельного лида; омниканальный таймлайн-чат встроен в сделку. | Операции accept и decline на уровне вебхуков выражаются как unsorted.delete, теряя самостоятельный жизненный цикл заявки<sup>36</sup>. Действие link ограничено только категорией chats<sup>35</sup>. По кейсам B2B-интеграторов, модель плохо масштабируется на холдинги, многоэтапные КП и сложные сделки с десятками участников<sup>37</sup>. | Первоклассная входная воронка crm_requests с явными действиями convert, link_to_existing, reject, spam; единый чат-ориентированный инбокс (crm_conversations). | Удаление записи входной заявки при принятии или отклонении; жёсткая связка 1:1 между клиентским чатом и сделкой; отсутствие холдинговой иерархии контрагентов и ролевых M2M-контактов. |
| **Pipedrive** | Activity-first пайплайн; детектор протухания на уровне стадии (is_deal_rot_enabled/rotten_flag, rotten_days, rotten_time)<sup>40</sup>; взвешенный прогноз (amount × probability)<sup>44</sup>; перенос сделок между воронками; обязательная фиксация lost_reason<sup>46</sup>. | По практическим обзорам CRM-автоматизации, календарные пороги без учёта выходных и ожидания согласований вызывают массовую «усталость от красных бейджей» (alert fatigue)<sup>47</sup>. По независимому разбору осеннего релиза 2026, новый lead rotting ограничен одним глобальным порогом на аккаунт и не был выведен в API записей лидов<sup>48</sup>. Слабый B2B CPQ/Commerce<sup>49</sup>. | Per-stage пороги rotten_after_business_hours; обязательный lost_reason_id при проигрыше; взвешенный прогноз и activity-hygiene метрики (next_activity_at). | Расчёт протухания в календарных днях без производственного календаря РФ и без паузы на согласования; единый глобальный порог протухания для всех источников. |
| **HubSpot CRM** | Типизированные двунаправленные M2M-ассоциации (Associations v4 API) с метками ролей (Primary, Decision Maker, Billing; до 50 меток на пару в Pro/Enterprise)<sup>50</sup>. Управляемый multi-entity roll-up активностей контакта в компанию и открытые сделки по типу активности<sup>53</sup>. Sync/rollup свойства<sup>54</sup>. | Метки ассоциаций не несут собственных атрибутов (должность, период работы) и по отзывам сообщества не могут быть сделаны обязательными<sup>51</sup>. Ассоциации требуют отдельного второго прохода API<sup>51</sup>. По обзору Metrica Software, rollup-свойства могут объявлять type: number, но возвращать строку с ; при множественном roll-up<sup>50</sup>. Parent–child компании — пассивный lookup без roll-up сделок и активностей<sup>56</sup>. | Типизированные M2M-связи (crm_contact_company, crm_deal_contacts) с is_primary, ролями и бизнес-атрибутами; управляемый опциональный timeline roll-up на чтении. | Ассоциации «только с меткой» без структурированных полей; неатомарное двухпроходное связывание при конвертации; слабо типизированные rollup-свойства. |
| **Salesforce Sales Cloud** | Атомарный Database.convertLead (Lead → Account + Contact + Opportunity + перенос активностей; обязателен user owner при конвертации из Queue)<sup>57</sup>. Матрица ForecastCategory (Pipeline \| Best Case \| Commit \| Omitted \| Closed)<sup>59</sup>. 1:N Quotes с единственной SyncedQuoteId<sup>60</sup>. Разделение MatchingRule и DuplicateRule<sup>63</sup>. | Смена стадии автоматически перезаписывает ручные правки Probability и ForecastCategory менеджера<sup>59</sup>. Жёсткая привязка одного Pricebook2 к сделке<sup>62</sup>. По практическим обзорам (SalesforceBen), Quote Sync конфликтует на кастомных полях, двунаправленной записи и триггерах<sup>65</sup>. При конвертации лида кастомные правила дублей не показываются на начальной загрузке, а API-запросы блокируются алертами<sup>63</sup>. | Атомарная конвертация; матрица forecast_category; 1:N КП с ровно 1 is_synced = true (primary_quote_id); разделение скоринга совпадений и политики действия (warn \| block \| allow). | Молчаливая перезапись ручных win_probability и forecast_category при смене стадии; двунаправленная синхронизация Quote ↔ Deal; жёсткая привязка одного прайс-листа к сделке. |
| **Twenty CRM** | PG-нативная схема: чистые объекты company, person, opportunity, task, noteTarget, timelineActivity, messageThread, message, messageChannel<sup>69</sup>. Runtime-метаданные (objectMetadata, fieldMetadata), динамически собирающие REST/GraphQL API<sup>69</sup>. | Изоляция schema-per-tenant (workspace\_{uuid})<sup>73</sup>: по отраслевым исследованиям (PlanetScale / AWS RDS / Citus, цитируемым в бенчмарках RLS 2026), на 1 000–10 000 схем распухают системные каталоги pg_class/pg_attribute<sup>5</sup>, а горячие апгрейды требуют WORKSPACE_SCHEMA_DDL_LOCKED<sup>73</sup>. Динамическая пересборка runtime-схемы и Datasource усложняет кэширование<sup>70</sup>, а ранний pg_graphql создавал два пути запросов<sup>74</sup>. | Чистое разделение crm_conversations (треды), crm_timeline (события) и crm_timeline_targets (привязки); API-first и AI-friendly нормализованная модель. | Динамический runtime-DDL на каждого тенанта и schema-per-tenant в общей БД (физическая БД на аккаунт из Golden Template в FlexCRM полностью снимает catalog bloat). |
| **EspoCRM** | Полиморфные связи (включая расширение Multiple Parent с метками ролей)<sup>75</sup>; строгое разделение ACL (AccessChecker, OwnershipChecker) и SQL-фильтров уровня выборки (AccessControlFilter в Select framework)<sup>76</sup>; конфигурируемый DuplicateWhereBuilder на create и update<sup>78</sup>. | По отчётам на официальном форуме EspoCRM, встроенный поиск дубликатов работает внутри прав видимости текущего пользователя: менеджер с own-доступом не видит чужой контакт и беспрепятственно создаёт дубль по тому же телефону<sup>80</sup>, а массовый CSV-импорт исторически пропускал проверку дублей<sup>82</sup>. | Разделение доменной авторизации (AzGuard в Tx0) и SQL-фильтрации (Visibility::visibleTo()); единый контур проверки дублей на create, update и import. | ACL-слепой поиск дубликатов (в FlexCRM DuplicateMatcher сканирует весь company_id, возвращая приватным совпадениям замаскированный индикатор без PII). |
| **Odoo CRM + Sales** | crm.lead совмещает Lead и Opportunity через колонку type (нулевое копирование при промоушене)<sup>83</sup>; sale.order (Quotation → Sales Order) ссылается на сделку через opportunity_id (1:N КП → 1 Заказ)<sup>85</sup>. | Смешивание сырых лидов и сделок в одной таблице crm.lead засоряет индексы и аналитику; в стандартном Odoo 19.0 отсутствуют нативные сущности холдинга контрагентов (только иерархические теги) и группировка КП<sup>86</sup>; прямые межмодульные ORM-записи и SQL FK (sale_crm ↔ sale.order) нарушают модульную изоляцию<sup>85</sup>. | Бесшовный коммерческий поток Deal → 1:N B2bQuotes (Commerz) → Order со списком версий КП внутри контекста сделки. | Слияние таблиц лидов и сделок в одну сущность; прямые кросс-схемные SQL FK и межмодульные ORM-мутации в обход Contracts/. |

## 2. Блок 1: Заявки (crm_requests), Лиды (crm.lead_mode) и атомарная конвертация

### 2.1 Доменная модель и жизненный цикл crm_requests

Сущность crm_requests является единой входной воронкой коммерческого спроса из любых каналов (web_form \| widget \| email \| messenger \| telephony \| api \| internal \| vertical_handoff \| manual), отделяя сырой неквалифицированный поток и SLA первичного ответа от воронки выручки (crm_deals) и транспортных тредов (crm_conversations). Модель агрегирует пять функциональных групп атрибутов.

Идентификация и маршрутизация задаются полями company_id, pipeline_id (entity_type = 'request'), stage_id, status (new \| triage \| qualified \| converted \| rejected \| spam), source_id, intake_channel, owner_id, owner_department_id и priority (low \| normal \| high \| urgent). Сырой контактный слепок до создания карточек контрагентов хранится в requester_name, requester_phone_raw, requester_phone_e164, requester_email_raw, requester_email_lower, requester_company_name, requester_inn, subject, description, utm_jsonb (source, medium, campaign, content, term, yclid/gclid) и идемпотентном ключе внешнего источника external_ref.

Связи и подсказки без нарушения Н2 включают conversation_id (ссылку на тред crm_conversations), dedupe_hints_jsonb (результат синхронного non-blocking скоринга DuplicateMatcher — вероятные company_id/contact_id строго без авто-привязки) и enrichment_payload (асинхронно подтянутые из DaData/ГАР реквизиты по ИНН, применяемые при конвертации по подтверждению оператора или политике). Контроль SLA фиксируется полями sla_first_response_due_at, first_responded_at и sla_breached_at: дедлайн рассчитывается \[New in Crm\] BusinessCalendarService по производственному календарю РФ и ставится в единый \[Existing SPI\] WakeupDriver (sys_wakeups, ключ crm:req_sla:\<request_id\>, 0 per-module cron — инвариант I-6). Первая исходящая активность, ответ в связанном crm_conversations или переход из new в triage записывает first_responded_at и отменяет wakeup. Исход фиксируется через reject_reason_id, converted_at, converted_by, converted_company_id, converted_contact_id, converted_lead_id и converted_deal_id.

Допустимые переходы статусов crm_requests исполняются исключительно через \[Existing SPI\] StateMachine::fire / \[New in Crm\] StageTransitioner (Safety \#2): new → triage \| qualified \| converted \| rejected \| spam; triage → qualified \| converted \| rejected \| spam; qualified → converted \| rejected \| triage; rejected → triage (явный reopen с reopen_reason и capability crm.request.edit). Состояния converted и spam терминальны (выход из spam возможен только админским действием unmark_spam → triage с отдельной capability crm.request.manage_spam).

### 2.2 Точная семантика переключения crm.lead_mode (false ↔ true)

Флаг crm.lead_mode хранится в crm.crm_settings на уровне company_id (значение по умолчанию false). Таблица crm.crm_leads **всегда присутствует в схеме БД**, что исключает runtime-DDL при переключении режима и сохраняет непрерывность когортной аналитики.

| **Аспект** | **crm.lead_mode = false (Default / Direct)** | **crm.lead_mode = true (Classic / B2B Qualification)** |
|----|----|----|
| Целевой поток конвертации | crm_requests → crm_deals + crm_companies? + crm_contacts? | crm_requests → crm_leads (default) ИЛИ → crm_deals (при capability crm.request.convert_direct для повторных B2B-заказов) → crm_leads → crm_deals |
| POST /api/v1/crm/leads | 409 Conflict (urn:flexcrm:problem:lead-mode-disabled) | 201 Created (в воронке entity_type IN ('lead','both')) |
| GET /api/v1/crm/leads | 200 OK (read-only архив + незакрытый хвост при graceful_drain, метафлаг mode_active: false) | 200 OK (полный CRUD и канбан) |
| Сквозная атрибуция (crm_deals) | source_request_id = req.id, source_lead_id = NULL | source_lead_id = lead.id, source_request_id = lead.source_request_id (транзитивный перенос) |

Протокол безопасного переключения на живых данных (\[New in Crm\] LeadModeSwitchService) полностью отказывается от деструктивной массовой авто-конверсии Bitrix24<sup>23</sup>. Вызов PUT /api/v1/crm/settings/lead-mode захватывает pg_try_advisory_xact_lock(crm.advisory_key('lead_mode_switch', company_id)) и исполняет одну из двух стратегий в зависимости от направления:

| **Направление и стратегия** | **Поведение в Tx1 и асинхронном хвосте** | **Сохранность истории и аналитики (crm_conversion_funnel_daily)** |
|----|----|----|
| true → false, drain_strategy = 'graceful_drain' (default) | Немедленно блокирует создание новых crm_leads (409 lead-mode-disabled), переключает дефолт ConvertRequest на crm_deals, но сохраняет штатный POST /leads/{id}/convert и junk для всех уже открытых crm_leads (status = 'open') до обнуления open_legacy_leads_count. | Сделки из доживших лидов попадают в срез flow_mode = 'via_lead', новые прямые сделки — в flow_mode = 'direct'; ни одна запись и связь не теряются. |
| true → false, drain_strategy = 'batch_convert_to_deals' | Требует обязательные target_pipeline_id, target_stage_id и create_company_policy, переводит настройку в lead_mode_transition_state = 'draining' и ставит в Outbox идемпотентный батч-джоп (по 50 открытых лидов через ConvertLead, пропуская junk). | Полная трассировка через crm_deals.source_lead_id и crm_stage_history, без таймаутов HTTP-транзакции. |
| false → true | В одной TenantSqlTransaction проверяет наличие активной воронки с entity_type IN ('lead','both') (при отсутствии создаёт базовую воронку «Квалификация лидов» со стадиями new, contacted, qualified, converted, junk). Открытые crm_requests и crm_deals не мутируются. | Последующая конвертация открытых заявок по умолчанию предлагает target = 'lead', сохраняя исходные даты создания и SLA. |

### 2.3 Разделение crm_requests и crm_conversations (модель 1:N)

crm_conversations моделирует **транспортно-коммуникационный тред** (сессию Telegram/WhatsApp/Email/Чата с привязкой к Chatom в apps/comms-social), а crm_requests — **коммерческую потребность**. Один долгоживущий клиентский диалог может порождать 0 заявок (консультация или переписка по уже открытой сделке), 1 заявку (первичный запрос) или N заявок (повторные заказы того же клиента в одном мессенджер-чате в разные месяцы). Сообщения не дублируются в crm_requests: контент живёт в Chatom и индексируется единой строкой crm_timeline (entry_type = 'conversation_message'), а поля crm_requests.conversation_id и crm_requests.conversation_anchor_timeline_id (+ запись crm_relations типа spawned_from_conversation) фиксируют точку ответвления заявки, позволяя привязать релевантные сообщения к карточке заявки через crm_timeline_targets без копирования тела переписки.

### 2.4 Атомарная транзакция конвертации (ConvertRequest / ConvertLead)

Алгоритм \[New in Crm\] RequestConversionService::convert() соблюдает ограничения AzGuard (authority_transaction), инвариант I-4 (0 сетевого/файлового I/O в DB::transaction()), I-6 (0 сессионных advisory locks) и Н2 (привязка к существующей компании/контакту строго по явно переданному UUID).

#### Фаза Tx0 (prepare(), строго до DB::transaction())

Выполняется полная авторизация через \[Existing SPI\] AzGuard с учётом ActiveRoleGrantCondition: проверяются crm.request.edit (или crm.lead.edit) на исходной записи через Visibility::visibleTo(), а также crm.deal.create (при create_deal = true), crm.company.create/view и crm.contact.create/view согласно выбранным действиям (create \| attach \| skip). Затем вычисляется детерминированный input_hash (varchar(96), префикс jcs-sha256:) по **RFC 8785 (JCS)**: ключи JSON-объектов сортируются по кодовым единицам UTF-16 (UTF-16BE byte order — обязательно для символов выше U+FFFF, где UTF-8 сортировка расходится со стандартом JCS), числа сериализуются по правилам ECMAScript Number::toString, а NaN, Infinity и lone surrogates немедленно отклоняются<sup>88</sup>. Далее из кэша \[Existing SPI\] EntitlementSnapshot (org.org_entitlement_cache) считываются локальные потолки Class C (crm.deals.max, crm.contacts.max через CoverageDecision::\$limitMinor), а через OrgStructure\Contracts разрешается owner_department_id целевого ответственного (аналогично правилу Salesforce для Queue<sup>57</sup>, если у заявки owner_id IS NULL, параметр target_owner_id в запросе конвертации обязателен).

#### Фаза Tx1 (TenantSqlTransaction, 0 сетевого/файлового I/O)

1.  Выставляются транзакционные контекстные переменные SET LOCAL flexcrm.account_id, flexcrm.company_id, flexcrm.company_mode, flexcrm.actor_id.

2.  Захватывается неблокирующий транзакционный лок: SELECT pg_try_advisory_xact_lock(crm.advisory_key('convert_request', \$requestId)). Функция crm.advisory_key() берёт 64-битный срез MD5 вместо недокументированного 32-битного hashtext() (который менял хеши между мажорными версиями PG и даёт вероятность коллизии 1.16e-04 при N = 1 000 одновременных локов против 2.71e-14 у 64-битного ключа<sup>92</sup>). При возврате false выполняется немедленный ROLLBACK и возврат HTTP 409 Conflict (application/problem+json, RFC 9457<sup>95</sup>, type: urn:flexcrm:problem:command-in-progress, retryable: true).

3.  Проверяется таблица crm_idempotency_keys по (company_id, command_scope, idempotency_key): совпадение input_hash возвращает сохранённый response_payload (200 OK replay), расхождение input_hash возвращает 409 Conflict (urn:flexcrm:problem:idempotency-mismatch).

4.  Блокируется исходная строка SELECT ... FROM crm.crm_requests WHERE id = \$1 FOR UPDATE. Если status = 'converted', возвращается 409 Conflict (urn:flexcrm:problem:already-converted с расширением converted_entities).

5.  При create_deal = true и ограниченном CoverageDecision::$`limitMinorвыполняетсяO(1)сериализацияClassCквотычерезPG19INSERTINTOcrm.crm_{q}uota_{c}ounters(company_{i}d,metric_{k}ey,active_{c}ount)VALUES(`$c, 'crm.deals.active', 0) ON CONFLICT (company_id, metric_key) DO SELECT FOR UPDATE RETURNING active_count (вызов в Laravel строго через DB::selectOne(..., useReadPdo: false), чтобы не уйти на read-реплику<sup>97</sup>). Превышение active_count + 1 \> limitMinor откатывает транзакцию с 403 Forbidden (urn:flexcrm:problem:entitlement-limit-exceeded); иначе выполняется UPDATE active_count = active_count + 1.

6.  Создаются или привязываются crm_companies (+ первичный crm_company_requisites при наличии ИНН/КПП) и crm_contacts (+ crm_contact_channels), после чего пара связывается в crm_contact_company через PG 19 INSERT ... ON CONFLICT (company_id, crm_contact_id, crm_company_id) WHERE archived_at IS NULL DO SELECT RETURNING id (один раунд-трип, нулевые холостые WAL-записи по сравнению с DO UPDATE<sup>97</sup>).

7.  Создаётся crm_deals (либо crm_leads) в начальной открытой стадии целевой воронки, вставляется первая запись crm_stage_history (transition_kind = 'initial'), связывается crm_deal_contacts (is_primary = true) и пишется ребро crm_relations (converted_from).

8.  Заявка переводится в status = 'converted' строго через StateMachine::fire (Safety \#2); SLA-таймер заявки отменяется в sys_wakeups.

9.  Через \[New in Crm\] TimelineWriter синхронно пишется запись события конвертации во все целевые карточки и копируются до 200 последних привязок crm_timeline_targets из заявки в сделку/контакт/компанию (при \>200 привязках хвост передаётся в асинхронный Outbox-джоп crm.timeline.backfill_targets).

10. Сохраняется запись crm_idempotency_keys, пишутся доменные события в \[Existing SPI\] OutboxWriter (crm.request.converted, crm.company.created, crm.contact.created, crm.deal.created, локальные команды переноса задач Tasks, создания папки Vaulter Drive profile='crm_entity' и линковки канала Chatom), выполняется COMMIT.

#### Фаза Tx2 (Асинхронные FencedConsumer обработчики)

После коммита независимые консьюмеры без блокировки OLTP-запроса привязывают задачи заявки в Tasks, шарят/переносят документы в Vaulter, линкуют контекстный чат msg_entity_channels в Chatom и ставят первый rotten-таймер сделки в WakeupDriver.

## 3. Блок 2: Сделки, Мультиворонки, Stage Gates и L2-холдинг

### 3.1 crm_pipelines и crm_stages: Account-Wide шаблоны и защита RLS

Воронки (crm_pipelines) поддерживают entity_type IN ('request', 'lead', 'deal', 'both') и два уровня владения: локальные воронки юрлица (company_id = \<uuid\>) и общие account-wide шаблоны (company_id IS NULL).

Объединение чтения и записи в одной RLS-политике FOR ALL USING (company_id IS NULL OR company_id = ...) создаёт критическую уязвимость<sup>99</sup>: любая дочерняя компания в режиме scoped сможет изменить или удалить общеаккаунтный шаблон. Поэтому на всех таблицах с nullable company_id (crm_pipelines, crm_stages, crm_sources, crm_lost_reasons, crm_work_calendars, crm_companies, crm_company_requisites, crm_company_bank_accounts) RLS-политики расщепляются: FOR SELECT допускает company_id IS NULL в любом режиме, тогда как FOR INSERT, FOR UPDATE и FOR DELETE в режиме scoped жёстко требуют company_id IS NOT NULL AND company_id = current_company_id (в USING и WITH CHECK). Мутация шаблонов company_id IS NULL возможна только в company_mode IN ('holding_all', 'system') после проверки crm.pipeline.manage в Tx0.

Для crm_stages требуется дополнительная защита от поведения PostgreSQL MATCH SIMPLE: денормализованная колонка crm_stages.company_id позволяет индексировать RLS без JOIN crm_pipelines, но составной FK (pipeline_id, company_id) REFERENCES crm_pipelines(id, company_id) по умолчанию пропускает проверку при company_id IS NULL. Это закрывается обычным FK pipeline_id REFERENCES crm_pipelines(id) в паре с BEFORE INSERT OR UPDATE триггером crm.trg_stages_match_pipeline_company(), проверяющим NEW.company_id IS NOT DISTINCT FROM parent.company_id.

### 3.2 Stage Gates и StageTransitioner (Safety \#2)

Любая смена stage_id, pipeline_id и status у crm_requests, crm_leads и crm_deals проходит строго через \[New in Crm\] StageTransitioner → \[Existing SPI\] StateMachine::fire (Safety \#2). Прямые UPDATE этих столбцов запрещены статическим и интеграционным тестом SingleWritePathTest. На каждой стадии в JSONB-колонке crm_stages.gate_config (валидируемой JSON Schema) задаются четыре типа гейтов.

| **Тип гейта** | **Фаза проверки** | **Механизм исполнения и контракты** | **Код ошибки RFC 9457 при отказе** |
|----|----|----|----|
| **1. Обязательные поля** (required_fields) | on_enter и on_exit | Проверка системных колонок (amount_minor \> 0, expected_close_date, crm_company_id, обязательный lost_reason_id при semantics = 'lost') и ключей в custom_fields (тип + непустое значение). | 422 urn:flexcrm:problem:stage-gate-missing-fields (missing_fields\[\]) |
| **2. Доменные предикаты** (predicates) | on_enter | Декларативные правила в Domain: require_primary_contact, require_items_or_synced_quote, require_approved_commerz_quote (проверка в Tx0 через TenantCommerce\Contracts), min_amount_minor, no_overdue_mandatory_tasks (Tx0 Tasks\Contracts). | 422 urn:flexcrm:problem:stage-gate-predicate-failed (failed_predicates\[\]) |
| **3. Гейт согласования (DynamicProcesses)** | on_enter (blocking) или after_enter (trigger) | **Blocking:** в Tx0 вызывается DynamicProcesses\Contracts для проверки завершённого инстанса (state = 'completed', outcome = 'approved'). Если согласования нет, переход отклоняется; при флаге auto_start_process: true на сделке фиксируется pending_gate_stage_id = \$targetStageId, а в Outbox пишется команда запуска процесса (по завершении proc.instance.completed воркер автоматически завершает переход). **After-enter:** Outbox crm.deal.stage_changed запускает процесс или инстанцирует задачи из tsk_templates. | 422 urn:flexcrm:problem:stage-gate-approval-required (process_key, process_instance_id?) |
| **4. Топология переходов** (transition_mode) | До on_exit | Режим на crm_pipelines: free (любая стадия), sequential_forward (вперёд только sort_order + 1, откат назад и в lost свободно), strict_graph (target_stage_id = ANY(current_stage.allowed_next_stage_ids)). | 422 urn:flexcrm:problem:stage-transition-forbidden |

### 3.3 Перенос между воронками, переоткрытие и неизменяемая crm_stage_history

Для устранения проблемы Salesforce (где смена стадии молча затирает ручные корректировки прогноза менеджера<sup>59</sup>) в crm_deals вводятся флаги probability_is_manual и forecast_is_manual. При переходе между открытыми стадиями (включая pipeline transfer) win_probability и forecast_category перезаписываются дефолтами новой стадии только если соответствующий флаг false (либо явно передан reset_manual_overrides = true). При переходе в терминальную стадию (won → 100 / closed_won, lost → 0 / omitted) терминальная семантика всегда имеет приоритет.

Перемещение между воронками (pipeline transfer, target_pipeline_id !== current.pipeline_id) разрешается только для status = 'open' и при совместимости company_id целевой воронки (та же компания либо account-wide шаблон company_id IS NULL). Проходят проверки on_exit старой стадии и on_enter новой, в crm_stage_history пишется transition_kind = 'pipeline_transfer' с from_pipeline_id/to_pipeline_id, а в sys_wakeups перепланируется rotten-таймер.

Переоткрытие закрытой сделки (won \| lost → open) требует capability crm.deal.reopen (при pipeline.allow_reopen = true) и обязательный reopen_reason. Если по выигранной сделке уже сформирован заказ Commerz (commerz_order_id IS NOT NULL), переоткрытие жёстко блокируется с 409 Conflict (urn:flexcrm:problem:deal-locked-by-order) для защиты иммутабельности финализированного документа и FX-снапшота (Safety \#41). При отсутствии заказа status возвращается в open, closed_at = NULL, fx_snapshot_locked = false, а в историю пишется transition_kind = 'reopen'.

Таблица crm_stage_history иммутабельна по историческим строкам и гарантирует наличие ровно одного открытого интервала на сделку частичным уникальным индексом UNIQUE (deal_id) WHERE exited_at IS NULL. В транзакции перехода берётся монотонный timestamp v_now = GREATEST(clock_timestamp(), prev.entered_at), закрывается предыдущий интервал (exited_at = v_now, dwell_time_seconds = FLOOR(EXTRACT(EPOCH FROM (v_now - entered_at)))::bigint, CHECK (dwell_time_seconds \>= 0)), и вставляется новая строка с visit_seq = COALESCE(MAX(visit_seq), 0) + 1 по (deal_id, to_stage_id) (корректно учитывая повторные возвраты в одну стадию). Для терминальных стадий is_terminal_entry = true исключает их из расчёта времени нахождения в открытых стадиях.

### 3.4 Кросс-субсидиарная работа с клиентом в L2-холдинге

Сделки (crm_deals) строго привязаны к одному продающему юрлицу (company_id), поскольку от него зависят прайс-лист, режим НДС, подписанты и Commerz Order. Сценарий, когда клиент покупает у Компании А и одновременно работает с Компанией Б, обслуживается без ослабления RLS двумя комплементарными механизмами: по умолчанию каждая дочерняя компания ведёт свою локальную карточку в crm_companies (неуникальный inn это разрешает), а сводная аналитика в holding_all объединяет их по holding_counterparty_key (напр., rf_inn:\<inn\>); дополнительно для стратегических клиентов холдинга администратор в holding_all может создать мастер-карточку (crm_companies.company_id IS NULL, is_holding_master = true, read-only в scoped режиме) и при включённой Enterprise-настройке crm.holding_sharing.enabled выдавать временный доступ read \| collaborate на конкретную сделку через таблицу crm_entity_shares (owner_company_id, shared_with_company_id, expires_at), проверяемую отдельным индексным предикатом без ослабления базового периметра.

## 4. Блок 3: Контрагенты (РФ-реквизиты), Контакты (M2M) и полиморфные связи

### 4.1 Гибридная модель РФ-реквизитов (crm_companies + crm_company_requisites + crm_company_bank_accounts)

Архитектурный выбор между плоской таблицей crm_companies, хранением реквизитов в JSONB и полностью вынесенной сущностью решается в пользу **гибридной модели**: ключевые поисковые поля (inn, kpp, ogrn, domain_root, primary_phone, primary_email) дублируются на crm_companies из первичного реквизита (is_primary = true), а полный набор юридических и банковских карточек хранится в нормализованных таблицах crm_company_requisites и crm_company_bank_accounts (заимствуя сильную сторону модели Bitrix24<sup>24</sup> без её EAV-деградации).

| **Критерий** | **Только поля на crm_companies** | **Только JSONB в crm_companies** | **Гибрид (crm_companies primary + crm_company_requisites + crm_company_bank_accounts)** |
|----|----|----|----|
| Филиалы с одним ИНН и разными КПП / несколько р/с | Невозможно без дублирования компании | Нет стабильного requisite_id / bank_account_id для КП | 1 компания → N реквизитов (КПП/ЭДО/подписанты) → M банковских счетов |
| Поиск по ИНН/КПП и списки на 2M записей | O(log N) B-tree | Медленные GIN / функциональные выражения | O(log N) B-tree прямо по crm_companies(company_id, inn, kpp) без JOIN |
| КП (Commerz) и печатные формы Vaulter | Правка карточки портит ссылки старых сделок | Ручное извлечение путей JSON | Сделка ссылается на конкретные requisite_id + bank_account_id (+ снапшот на финализированном КП) |
| Клиентский холдинг (Группа компаний клиента) | Отсутствует | Плоские ссылки без иерархии | parent_company_id + root_company_id + hierarchy_path ltree (GiST-индекс) на crm_companies |

Правила валидации реквизитов РФ выполняются в Domain-слое для пресетов rf_org и rf_ip (оставляя полную свободу для foreign и черновиков): inn (varchar(12), **явно без UNIQUE**) проверяется по контрольной цифре для 10-значных юрлиц (веса \[2, 4, 10, 3, 5, 9, 4, 6, 8\] mod 11 mod 10) и двум контрольным цифрам для 12-значных ИП/физлиц (веса \[7, 2, 4, 10, 3, 5, 9, 4, 6, 8\] и \[3, 7, 2, 4, 10, 3, 5, 9, 4, 6, 8\])<sup>94</sup>; kpp (varchar(9), nullable для ИП и нерезидентов, **без UNIQUE**) валидируется регулярным выражением ^\[0-9\]{4}\[0-9A-Z\]{2}\[0-9\]{3}\$, обязательно допуская заглавные латинские буквы A–Z в 5–6 разрядах согласно справочнику СППУНО ФНС РФ<sup>103</sup>; ogrn (varchar(15), **без UNIQUE**) проверяется по (first12 mod 11) mod 10 = d13 для ОГРН (13 цифр) и (first14 mod 13) mod 10 = d15 для ОГРНИП (15 цифр)<sup>94</sup>. Поля ЭДО хранят 3-символьный префикс оператора (2BM Диадок, 2BE СБИС/Saby, 2MH Точка) и edo_participant_id<sup>107</sup>; структурированные адреса (legal_address, actual_address, postal_address) несут fias_gar_guid uuid из DaData/ФИАС ГАР<sup>110</sup>, при полном запрете OpenStreetMap и любых ODbL-датасетов из-за требований Share-Alike на Derivative Database (Safety \#43)<sup>111</sup>.

### 4.2 Контакты M2M (crm_contact_company, crm_deal_contacts) и реестр каналов crm_contact_channels

M2M-таблица crm_contact_company хранит бизнес-атрибуты на ребре (role_label, position_title, department_name, is_primary, is_active, started_at, ended_at), преодолевая ограничение меток HubSpot (невозможность хранить атрибуты на ассоциации<sup>51</sup>). Частичный индекс UNIQUE (company_id, crm_contact_id) WHERE is_primary = true AND archived_at IS NULL гарантирует не более одной основной компании у контакта. Таблица crm_deal_contacts фиксирует закупочный комитет сделки (deal_role, influence_level 1..5, is_primary).

Для мультиканальных контактов (phones, emails, telegram, whatsapp, vk, max, website) вместо чистого JSONB выбирается нормализованная индексная таблица crm_contact_channels с покрывающим B-tree индексом (company_id, channel_type, normalized_value) INCLUDE (owner_type, owner_id, is_primary) WHERE archived_at IS NULL. На 2M контактов это даёт Index-Only Scan за \< 2 ms при входящем звонке или сообщении без heap recheck и GIN write-amplification. **Соблюдение инварианта Н3:** глобального UNIQUE по (channel_type, normalized_value) нет — общий телефон офиса может принадлежать нескольким контактам; уникальность накладывается только внутри *одной* карточки (company_id, owner_type, owner_id, channel_type, normalized_value) WHERE archived_at IS NULL. Поля crm_contacts.primary_phone и primary_email синхронизируются в транзакции записи канала для быстрого отображения списков без JOIN.

### 4.3 Безопасная очистка полиморфных связей crm_relations

Очистка crm_relations при архивации и удалении строится в три уровня: при soft-delete (архивации) сущности все инцидентные рёбра по (company_id, source_type, source_id) и (company_id, target_type, target_id) синхронно получают archived_at = now() в той же транзакции; при физическом удалении или уничтожении ПДн по 152-ФЗ событие crm.record.deleted через OutboxWriter запускает FencedConsumer, удаляющий строки из crm_relations, crm_activity_targets и crm_duplicate_candidates; еженедельный Integrity Sweep в WakeupDriver проверяет батчами по 1 000 строк отсутствие «сирот» среди локальных типов crm\_\* и сигнализирует в мониторинг при любом расхождении.

## 5. Блок 4: Позиции сделки (crm_deal_items) и интеграция с Commerz (B2bQuotes)

### 5.1 Три режима сумм и однонаправленный Commerz Quote Sync

Поле crm_deals.amount_mode задаёт единственный источник истины по деньгам сделки: 'manual' (ручная сумма, crm_deal_items пуст), 'items' (автономный расчёт из crm_deal_items через PUT /api/v1/crm/deals/{id}/items, полностью работоспособный на тарифах без слота app:tenant_commerce за счёт свободных позиций product_ref IS NULL, а при наличии Commerz — опционально подтягивающий товары через \[Existing SPI\] SellableProvider и логический product_ref = 'cmz:variant:\<uuid\>'), и 'synced_quote' (связка с Commerz B2bQuotes).

В режиме 'synced_quote' таблица crm_deal_quotes хранит 1:N версий КП (QuoteRequest → StagedQuote → NegotiatedQuote) по логическому commerz_quote_id (0 кросс-схемных SQL FK), но ровно одно КП может иметь is_synced = true (частичный UNIQUE (company_id, deal_id) WHERE is_synced = true + crm_deals.primary_quote_id). В отличие от двунаправленного Quote Sync в Salesforce, порождающего гонки и конфликты владения<sup>66</sup>, в FlexCRM действует **строго однонаправленный поток Commerz Quote → CRM Deal**: в режиме synced_quote прямое изменение позиций через PUT /api/v1/crm/deals/{id}/items отклоняется с 409 Conflict (urn:flexcrm:problem:deal-items-locked-by-synced-quote). При сохранении/пересмотре активного КП TenantCommerce (в той же клетке apps/crm-core и БД аккаунта acc\_\<hex\>) вызывает \[New in Crm\] Crm\Contracts\QuoteSyncPort::attachSyncedQuoteItems() (Deptrac 0 baseline), а для внешних/AI-вызовов используется Wire RPC crm-core.crm.attach_quote_items. В одной транзакции под SELECT ... FROM crm.crm_deals FOR UPDATE зеркалируются строки crm_deal_items (source = 'commerz_quote', quote_line_id) и пересчитываются итоги сделки. При явном unsync сделка переходит в режим items со снимком текущих позиций; при Commerz convertToOrder фиксируется crm_deals.commerz_order_id и блокируется FX-снапшот.

### 5.2 Математика денег (brick/money), НДС РФ 2026 и MoneyAllocator

По Safety \#39 и \#41 тип float полностью запрещён: суммы хранятся в bigint (минорные единицы), количества — в numeric(18, 4), процентные скидки — в базисных пунктах integer (0..10000), курсы валют — в numeric(18, 8). В PHP расчёты выполняются через Brick\Money\RationalMoney и Brick\Money\Money с явным DefaultContext (важный нюанс brick/money v0.13–0.15+: Money::allocate() выбрасывает исключение на AutoContext, а устаревший allocateWithRemainder() удалён; поддержка brick/math ^1.0 присутствует с v0.15.1<sup>113</sup>) и RoundingMode::HALF_UP<sup>114</sup>. CHECK-ограничения гарантируют строго один тип скидки (none \| percent \| fixed) на каждой строке и на документе.

Для распределения документной скидки D (doc_discount_minor) по строкам с весами w_1, ..., w_n (необходимо для корректного расчёта НДС при смешанных ставках в одном КП) \[New in Crm\] MoneyAllocator применяет метод наибольшего остатка Гамильтона (Money::allocate(\$weights, AllocationMode::FloorToLargestRemainder)<sup>113</sup>):

1.  Для каждой строки i с w_i \> 0 и суммой весов W = sum(w_i) вычисляются целочисленная доля q_i = floor(\|D\| \* w_i / W) и остаток r_i = (\|D\| \* w_i) mod W.

2.  Нераспределённый остаток L = \|D\| - sum(q_i) добавляется по +1 минорной единице строкам в детерминированном порядке сортировки (r_i DESC, w_i DESC, sort_order ASC).

3.  Верификация на тестовых векторах: скидка 1 000.00 ₽ (100 000 коп.) на 3 равные строки по 10 000.00 ₽ даёт \[33 334, 33 333, 33 333\] (сумма 100 000, 0 потерянных копеек); скидка 100.00 ₽ (10 000 коп.) на веса \[33 333, 33 333, 33 334\] даёт \[3 333, 3 333, 3 334\] (сумма 10 000)<sup>94</sup>.

\[New in Crm\] Vat2026Calculator реализует ставки НДС РФ 2026 (425-ФЗ, ст. 164 НК РФ) и построчное округление в рублях и копейках по Постановлению Правительства РФ № 1137 (в ред. от 23.01.2026)<sup>12</sup>:

| **Код (tax_rate_code)** | **Ставка** | **Расчётная ставка (included, п. 4 ст. 164 НК)** | **Применение в РФ 2026 (дефлятор 1.090)** | **Пример: 210.00 ₽ included (Net / VAT / Gross)** | **Пример: 210.00 ₽ excluded (Net / VAT / Gross)** |
|----|----|----|----|----|----|
| vat_22 | 22% | 22/122 (строго дробью) | ОСНО и УСН с правом вычета<sup>12</sup> | 172.13 / 37.87 / 210.00<sup>94</sup> | 210.00 / 46.20 / 256.20<sup>94</sup> |
| vat_10 | 10% | 10/110 | Льготные товары (п. 2 ст. 164 НК)<sup>117</sup> | 190.91 / 19.09 / 210.00<sup>94</sup> | 210.00 / 21.00 / 231.00<sup>94</sup> |
| vat_7 | 7% | 7/107 | УСН при доходе 272.5–490.5 млн ₽ (без вычета)<sup>14</sup> | 196.26 / 13.74 / 210.00<sup>13</sup> | 210.00 / 14.70 / 224.70<sup>94</sup> |
| vat_5 | 5% | 5/105 | УСН при доходе 20–272.5 млн ₽ (без вычета)<sup>14</sup> | 200.00 / 10.00 / 210.00<sup>13</sup> | 210.00 / 10.50 / 220.50<sup>94</sup> |
| vat_0 | 0% | 0 | Экспорт и операции по п. 1 ст. 164 НК<sup>24</sup> | 210.00 / 0.00 / 210.00<sup>94</sup> | 210.00 / 0.00 / 210.00<sup>94</sup> |
| no_vat | Без НДС | 0 | УСН ≤ 20 млн ₽, реестр ПО РФ, НПД, АУСН<sup>14</sup> | 210.00 / 0.00 / 210.00 | 210.00 / 0.00 / 210.00 |

Использование округлённого коэффициента 18.03% вместо точной дроби 22/122 недопустимо: на сумме 10 000 000.00 ₽ с включённым НДС 22% точный расчёт 10 000 000 × 22 / 122 даёт 1 803 278.69 ₽, а приближение 18.03% — 1 803 000.00 ₽ (расхождение 278.69 ₽, ведущее к отказу ФНС в вычете по Постановлению № 1137<sup>94</sup>). Вычисление ведётся через RationalMoney::ofMinor(\$grossMinor, $`currency) - > multipliedBy(`$r)-\>dividedBy(100 + \$r)-\>to(new DefaultContext(), RoundingMode::HALF_UP). Итоги документа равны сумме округлённых до копеек строк. Для мультивалютных сделок при deal.won, deal.lost или выпуске NegotiatedQuote устанавливается fx_snapshot_locked = true (Safety \#41), замораживая fx_rate и amount_base_minor.

## 6. Блок 5: Partition-Ready полиморфный Таймлайн (crm_timeline) и TimelineWriter

### 6.1 Выбор ключа партиционирования PG 19 (20M–200M+ строк)

Оценка двух вариантов декларативного партиционирования PostgreSQL 19 для crm_timeline и crm_timeline_targets опирается на опубликованные бенчмарки Postgres.ai и Fresha на PG 18 и официальную документацию PG 19.

| **Критерий** | **Вариант A: PARTITION BY RANGE (occurred_at) (помесячно, PK (id, occurred_at))** | **Вариант B: PARTITION BY RANGE (id) на uuidv7() (помесячные UUID-границы, PK (id))** |
|----|----|----|
| Point lookup WHERE id = \$1 при 100 партициях | По бенчмарку Postgres.ai на PG 18: 2 614 lookups/s (скан всех партиций без occurred_at)<sup>121</sup> | По бенчмарку Postgres.ai на PG 18: 41 136 lookups/s (pruning до 1 партиции; выражение uuid_extract_timestamp(id) даёт лишь 2 863 lookups/s и запрещает PK)<sup>121</sup> |
| Основной CRM-запрос (лента карточки ORDER BY occurred_at DESC LIMIT 50) | Идеальный partition pruning по времени; чтение 1–2 свежих партиций на p95 | При миграции исторических писем/заметок или ручном backdate occurred_at расходится с timestamp в uuidv7(), разрушая pruning по временным окнам<sup>51</sup> |
| FK из crm_timeline_targets и Partition-Wise Join | Со-партиционирование по RANGE (occurred_at) с FK (timeline_id, occurred_at) даёт partition-wise join | Требует дублирования границ timeline_id в crm_timeline_targets, теряя pruning по occurred_at |
| Архивация через DETACH PARTITION CONCURRENTLY | Поддерживается вне транзакционного блока **при строгом отсутствии DEFAULT-партиции** в порядке targets → timeline<sup>6</sup> | Те же ограничения PG 19 (запрет DEFAULT-партиции и транзакционного блока)<sup>6</sup> |

Выбирается **Вариант A — со-партиционирование crm_timeline и crm_timeline_targets по RANGE (occurred_at)** с серверной генерацией id uuid NOT NULL DEFAULT uuidv7(). По бенчмарку Fresha на PG 18 (5M вставок) серверный uuidv7() снижает FPI на 99.93%, WAL на 17% и размер индекса на 23%<sup>123</sup>. Критические ограничения uuidv7() из анализа Postgres.ai: идентификаторы генерируются **строго на сервере PG 19**, а не на PHP-нодах (разброс часов клиентов ±60 с снижает заполнение листьев индекса до 69%, 45% листьев вне порядка), и никогда не используются как секретные токены (62 случайных бита и раскрытие времени создания с точностью ~0.25 мкс)<sup>121</sup>.

**Операционная оговорка DETACH PARTITION CONCURRENTLY с FK:** в PostgreSQL при отцеплении партиции, на которую ссылается FK (crm_timeline_targets → crm_timeline), на ссылающуюся таблицу берётся SHARE-блокировка<sup>6</sup>, и DEFAULT-партиция категорически запрещена<sup>6</sup>. Поэтому WakeupDriver гарантированно создаёт пары партиций на 6 месяцев вперёд через crm.ensure_timeline_partition(), а архивация выполняется строго вне транзакционного блока с коротким lock_timeout в ночное окно: сначала DETACH PARTITION CONCURRENTLY на crm_timeline_targets_yYYYYmMM, затем на crm_timeline_yYYYYmMM (при обрыве завершается DETACH PARTITION ... FINALIZE<sup>6</sup>). Если аккаунту требуется абсолютно нулевая SHARE-блокировка при онлайн-архивации на 200M строках, допустима опция отказа от SQL FK на crm_timeline_targets с обеспечением ссылочной целостности через Single Write Path TimelineWriter.

### 6.2 Эффективное чтение таймлайна с HubSpot-style Roll-Up без OR/DISTINCT и без «коротких страниц»

Комбинируются write-time fan-out (для прямых участников активности при записи — 90% запросов выполняют один Index-Only Scan по crm_timeline_targets) и **Bounded Top-K LATERAL Merge** для опционального roll-up (?include_related=contacts,company). Чтобы фильтрация скрытых записей и прав активной роли не приводила к «коротким страницам» (меньше 50 строк после LIMIT 51), поля visibility_scope, author_id и is_hidden денормализуются в crm_timeline_targets (синхронизируются внутри TimelineWriter) и фильтруются прямо внутри LATERAL поверх частичного индекса WHERE is_hidden = false. В Tx0 резолвится до 25 видимых пользователю связанных сущностей (Visibility::visibleTo()), после чего выполняется один запрос:

> SQL
>
> WITH target_entities (entity_type, entity_id) AS (\
> VALUES ('deal'::text, \$1::uuid), ('company'::text, \$2::uuid), ('contact'::text, \$3::uuid)\
> ),\
> candidates AS (\
> SELECT t.timeline_id, t.occurred_at\
> FROM target_entities te\
> CROSS JOIN LATERAL (\
> SELECT tt.timeline_id, tt.occurred_at\
> FROM crm.crm_timeline_targets tt\
> WHERE tt.company_id = \$4\
> AND tt.entity_type = te.entity_type\
> AND tt.entity_id = te.entity_id\
> AND tt.is_hidden = false\
> AND (tt.visibility_scope = ANY(\$8::text\[\]) OR (tt.visibility_scope = 'private_author' AND tt.author_id = \$9))\
> AND tt.occurred_at \>= \$5 -- окно partition pruning (напр. -12 мес)\
> AND (tt.occurred_at, tt.timeline_id) \< (\$6::timestamptz, \$7::uuid)\
> ORDER BY tt.occurred_at DESC, tt.timeline_id DESC\
> LIMIT 51\
> ) t\
> ),\
> deduped AS (\
> SELECT DISTINCT ON (occurred_at, timeline_id) timeline_id, occurred_at\
> FROM candidates\
> ORDER BY occurred_at DESC, timeline_id DESC\
> LIMIT 51\
> )\
> SELECT tl.\*\
> FROM deduped d\
> JOIN crm.crm_timeline tl\
> ON tl.id = d.timeline_id AND tl.occurred_at = d.occurred_at\
> WHERE tl.company_id = \$4\
> ORDER BY tl.occurred_at DESC, tl.id DESC\
> LIMIT 51; -- 51-я строка определяет has_more для keyset-пагинации

### 6.3 TimelineWriter (Safety \#8), crm_activities (Q29) и Calendar (MeetingPairService)

\[New in Crm\] TimelineWriter является единственной точкой записи в crm_timeline и crm_timeline_targets (Safety \#8); SocKit и любые сторонние модули работают исключительно через Wire RPC crm-core.crm.append_timeline_entry или Outbox. Пользовательские и коммуникационные события (note, activity, conversation_message, conversion) пишутся по **Sync Path** внутри пишущей транзакции для мгновенного read-your-writes; системные события (stage_changed, field_updated, task_event, document_event, quote_event, process_event) пишутся по **Async Path** через OutboxWriter → TimelineProjectionConsumer. Идемпотентность гарантируется уникальным индексом (company_id, source_event_id, occurred_at) WHERE source_event_id IS NOT NULL (включение ключа партиционирования occurred_at обязательно для уникальных индексов партиционированных таблиц PG<sup>124</sup>; детерминированный occurred_at передаётся в конверте события) + PG 19 INSERT ... ON CONFLICT DO SELECT RETURNING id, occurred_at<sup>97</sup>.

Фильтрация по активной роли (active_role_id) выполняется без построчных вызовов AzGuard: в Tx0 ScopeCompiler преобразует capability активной роли в массив \$allowed_scopes (например, 'finance_restricted' включается только при crm.timeline.view_finance, а 'private_author' доступен лишь автору author_id = \$actorId). Редактирование (body, edited_at) допустимо только для entry_type = 'note' (is_editable = true); системные события иммутабельны; скрытие (hidden_at, hidden_by, hide_reason) синхронно выставляет is_hidden = true в crm_timeline_targets.

Таблица crm_activities (call \| email \| meeting, planned \| done \| canceled \| missed, in \| out) реализует закладку **Q29** частичным уникальным индексом UNIQUE (company_id, (email_meta -\>\> 'message_id')) WHERE activity_type = 'email' AND email_meta -\>\> 'message_id' IS NOT NULL AND archived_at IS NULL для идемпотентного импорта писем. Клиентские встречи (activity_type = 'meeting') создаются через \[Existing SPI\] MeetingPairService в одной TenantSqlTransaction (cal_events через Calendar\Contracts + crm_activities с логическим calendar_event_id без SQL FK + синхронный TimelineWriter).

## 7. Блок 6: Омниканальный инбокс (crm_conversations) и маршрутизация обращений

Таблица crm_conversations выступает лёгким state-конвертом маршрутизации входящих обращений (email \| chat \| messenger \| form \| call \| sms) без дублирования тела сообщений: сами сообщения хранятся в Chatom (apps/comms-social, логический chatom_channel_id в Space withoutMembers()) и индексируются в crm_timeline (entry_type = 'conversation_message'). Для каждого канала настраивается окно склейки reopen_window_hours (дефолты: 24 ч для chat/messenger, 168 ч для email по In-Reply-To/References, 0 ч для form/call). Входящее сообщение в closed диалог внутри окна переоткрывает тред (assigned при доступном прошлом операторе, иначе unassigned), **никогда не переоткрывая автоматически закрытую сделку (won/lost)**; сообщение за пределами окна открывает новую строку crm_conversations с parent_conversation_id = prev.id и thread_epoch = prev.thread_epoch + 1, запуская новый цикл SLA.

Автоматическое сопоставление при входящем обращении опирается на покрывающий индекс crm_contact_channels без нарушения Н2 и Н3: 0 совпадений дают match_confidence = 'none' (status = 'unassigned'); ровно 1 совпадение даёт match_confidence = 'exact' с привязкой contact_id и primary crm_company_id; ≥ 2 совпадений (легитимный общий номер офиса по Н3) дают match_confidence = 'fuzzy', contact_id = NULL, список кандидатов в match_candidates_jsonb и статус pending_review для ручного выбора оператора. Далее ConversationRouter выбирает оператора в строгом приоритете: (1) активный владелец последней обновлённой за 30 дней открытой сделки контакта (sticky owner, если не в отпуске/отсутствии по кэшу OrgStructure/Calendar); (2) активный owner_id контакта или компании; (3) оператор из queue_department_id в пределах лимита max_concurrent_assigned по политике round_robin (атомарный сдвиг crm_routing_cursors FOR UPDATE) или least_busy (минимальный COUNT(\*) открытых assigned диалогов).

Конкурентный захват из общей очереди защищён двумя паттернами: POST /api/v1/crm/conversations/claim-next выполняет SELECT id FROM crm.crm_conversations WHERE company_id = $`cANDstatus = 'unassigned'ANDqueue_{d}epartment_{i}d = ANY(`$depts) ORDER BY priority_rank DESC, sla_due_at ASC NULLS LAST, created_at ASC LIMIT 1 FOR UPDATE SKIP LOCKED<sup>126</sup> с немедленным UPDATE status = 'assigned', assigned_user_id = \$actor, version = version + 1 (нулевой lock-convoy и нулевые двойные назначения); прямое взятие POST /api/v1/crm/conversations/{id}/claim использует условный UPDATE ... WHERE id = \$id AND company_id = \$c AND status IN ('unassigned','pending_review') AND version = \$expected_version RETURNING \*, возвращая 409 Conflict (urn:flexcrm:problem:conversation-already-claimed) проигравшему оператору.

## 8. Блок 7: Дедупликация и Fuzzy Matching без нарушения Н2 и Н3

Движок \[New in Crm\] DuplicateMatcher соблюдает Н2 (никакого авто-слияния карточек и identity_id) и Н3 (отсутствие глобальных UNIQUE на телефоны и ИНН/КПП/ОГРН), реализуя двухэтапный Multi-Leg поиск<sup>128</sup> на PG 19 (Exact B-tree Leg → ограниченный Fuzzy pg_trgm GIN Leg).

### 8.1 Индексация PG 19, нормализация РФ и детерминированный скоринг

Для таблиц до 2M строк на аккаунт выбирается pg_trgm **GIN** (а не GiST, у которого даже при siglen=512 растёт число ложных срабатываний и размер под кэш на миллионных таблицах<sup>128</sup>). В бенчмарке Siren Chat на 3.3M строк добавление GIN замедляло чистый INSERT на ~87%, а стандартный gin_pending_list_limit (4 МБ) при fastupdate = on создаёт всплески задержки при сбросе<sup>128</sup>. Для сглаживания tail-latency индексы normalized_name и normalized_full_name создаются с WITH (fastupdate = on, gin_pending_list_limit = 512) (512 КБ<sup>133</sup>) в сочетании с параллельным autovacuum индексов PG 19 (autovacuum_parallel_workers = 2)<sup>11</sup>; составной btree_gin не используется, поскольку расширение btree_gin не входит в базовый список расширений стека (отмечено как опция для холдингов \>100 юрлиц). В транзакции поиска задаётся SET LOCAL pg_trgm.similarity_threshold = 0.45 (строже чрезмерно мягкого дефолта 0.3<sup>129</sup>).

NameNormalizer в Domain приводит строки к нижнему регистру, заменяет ё → е, удаляет пунктуацию и ОПФ-стоп-слова (ооо, ао, пао, зао, оао, ип, гк, тд, фгуп, муп, ано, общество с ограниченной ответственностью); при извлечении domain_root игнорируются публичные почтовые домены (gmail.com, yandex.ru, ya.ru, mail.ru, bk.ru, inbox.ru, list.ru, rambler.ru, icloud.com, outlook.com, hotmail.com).

| **Сущность** | **Сигнал совпадения (Leg)** | **Индекс PG 19** | **Вес (баллы)** | **Классификация (match_confidence)** |
|----|----|----|----|----|
| crm_companies | Точный inn + точный kpp | B-tree (company_id, inn, kpp) | 95 | ≥ 80: exact |
| crm_companies | Точный ogrn | B-tree (company_id, ogrn) | 95 | 60..79: high_fuzzy |
| crm_companies | Точный inn (разный kpp или NULL) | B-tree (company_id, inn) | 80 (branch_candidate) | 40..59: low_fuzzy |
| crm_companies | Точный корпоративный domain_root | B-tree (company_id, domain_root) | 75 | \< 40: none |
| crm_companies | similarity(normalized_name, q) ≥ 0.75 / 0.45–0.74 | GIN gin_trgm_ops (512 КБ) | 60..75 / 35..59 | Сумма ограничена 100 |
| crm_contacts | Точный phone_e164 в crm_contact_channels | B-tree (company_id, channel_type, normalized_value) | 85 | ≥ 80: exact |
| crm_contacts | Точный email_lower в crm_contact_channels | B-tree (company_id, channel_type, normalized_value) | 85 | 60..79: high_fuzzy |
| crm_contacts | Точный мессенджер (telegram/whatsapp) | B-tree (company_id, channel_type, normalized_value) | 80 | 40..59: low_fuzzy |
| crm_contacts | similarity(normalized_full_name, q) ≥ 0.70 + общая компания/домен | GIN gin_trgm_ops (512 КБ) | 75 (без общей компании при ≥ 0.80 → 50) | \< 40: none |

### 8.2 Устранение ACL-слепоты, duplicate_policy и ручная склейка (EntityMergeService)

Чтобы избежать проблемы EspoCRM (где ограниченный ACL-скоуп скрывает чужие контакты от дедупликации<sup>80</sup>), DuplicateMatcher выполняет поиск в границах текущего company_id (не нарушая L2 RLS), а затем разделяет найденные ID через Visibility::visibleTo(): для видимых кандидатов отдаются entity_id, display_name, owner_id, score и matched_signals\[\], а для невидимых — строго замаскированный маркер без утечки ПДн (visibility: 'restricted', score, matched_signals, owner_department_name, без entity_id, ФИО, телефона и email). Параметр duplicate_policy на POST /api/v1/crm/{companies,contacts,requests} поддерживает режимы warn (default: создаёт запись, возвращает meta.duplicate_warnings\[\] и ставит пары со скором ≥ 60 в crm_duplicate_candidates), block (отклоняет при скоре ≥ 80 с 409 Conflict urn:flexcrm:problem:duplicate-detected) и allow (принудительное создание с записью duplicate_override_by в аудит).

Транзакция ручного слияния (POST /api/v1/crm/{companies\|contacts}/merge, \[New in Crm\] EntityMergeService) проверяет в Tx0 права edit на survivor и delete (или .merge) на victim через AzGuard, а затем внутри TenantSqlTransaction выполняет пять шагов:

1.  Захватывает два pg_advisory_xact_lock и SELECT ... FOR UPDATE в строгом каноническом порядке LEAST(survivor_id, victim_id) → GREATEST(survivor_id, victim_id) (полная защита от deadlock<sup>134</sup>) и валидирует совпадение company_id и merged_into_id IS NULL.

2.  Сохраняет до любых изменений полные JSONB-снимки survivor_before_jsonb, victim_before_jsonb, field_resolution_jsonb и карту перепривязок в crm_merge_audit (аудит и основа для контролируемого unmerge).

3.  Перепривязывает зависимые записи с дедупликацией (ON CONFLICT DO NOTHING на crm_contact_company, crm_contact_channels, crm_deal_contacts; удаление петель source_id = target_id в crm_relations; перенос crm_company_requisites со сбросом is_primary = false у victim; перепривязка crm_deals, crm_requests, crm_leads, crm_conversations, crm_activity_targets, дочерних parent_company_id). При ≤ 2 000 строках crm_timeline_targets у victim ребиндинг выполняется синхронно, при \> 2 000 — асинхронно чанками по 1 000 через Outbox.

4.  Устанавливает мягкий редирект UPDATE ... SET merged_into_id = \$survivor_id, archived_at = now() WHERE id = \$victim_id (не удаляя строку физически, чтобы внешние API и вебхуки получали детерминированный merged_into_id).

5.  Пишет событие crm.{company\|contact}.merged в OutboxWriter для закрытия crm_duplicate_candidates (status = 'merged') и ребиндинга ссылок в Tasks, Vaulter, Chatom и Commerz (CustomerDirectory).

## 9. Блок 8: Прогнозирование, Rotten-Deal аналитика, Витрины и Account Health

### 9.1 Архитектура аналитических витрин (разгрузка OLTP)

| **Витрина** | **Режим обновления** | **Ключ агрегации и состав метрик** |
|----|----|----|
| crm_activity_rollups | Инкрементальный (FencedConsumer по crm.activity.\* и crm.timeline.\*, лаг 5–15 с) | (company_id, entity_type, entity_id): total_activities, open_activities, overdue_activities, last_activity_at, next_activity_at, last_inbound_at, last_outbound_at. |
| crm_owner_pipeline_daily | Инкрементальный + ночная сверка (WakeupDriver) | (company_id, metric_date, pipeline_id, stage_id, owner_id): число открытых/созданных/выигранных/проигранных сделок, суммы в base_currency, среднее время в стадии. |
| crm_deal_metrics_daily | Интервальный / ночной (WakeupDriver, каждые 30–60 мин по dirty company_id) | (company_id, metric_date, pipeline_id, source_id): cycle time, win rate, средний чек, выигранные и проигранные суммы. |
| crm_conversion_funnel_daily | Интервальный / ночной (WakeupDriver) | \`(company_id, metric_date, pipeline_id, flow_mode: 'direct' |
| crm_rotten_queue | Event-driven через WakeupDriver (sys_wakeups) | (company_id, deal_id): активная очередь протухших сделок с rotten_since, severity, reason_code, snoozed_until. |
| crm_forecast_rollup | Ежедневный иммутабельный EOD-снапшот (23:55 TZ компании) + live-срез за сегодня | (company_id, snapshot_date, period_type, period_start, pipeline_id, owner_id, forecast_category): взвешенный и невзвешенный прогноз в base_currency с историческим сравнением дат. |
| crm_account_health + crm_health_overrides | Ночной расчёт + event-driven пересчёт при эскалации (crm.account_health.enabled) | (company_id, crm_company_id): скоринг 0..100, 4 компонентных суб-скора, effective_band, активный оверрайд с expires_at. |

### 9.2 crm_rotten_queue: календарь РФ 2026 и обслуживание через WakeupDriver

\[New in Crm\] RottenDealScheduler вычисляет точный next_rotten_at при смене стадии, завершении/создании активности или снятии паузы и планирует ровно один таймер в \[Existing SPI\] WakeupDriver (sys_wakeups, ключ crm:rotten:\<deal_id\>, исключая per-module cron и полные сканы 500k сделок — инвариант I-6). Режим на crm_stages.rotten_mode поддерживает три формулы: stage_dwell (business_hours(stage_entered_at, now) \>= rotten_after_business_hours), no_activity (отсутствует непросроченная будущая активность next_activity_at И рабочие часы от GREATEST(stage_entered_at, last_activity_at) достигли порога) и combined (default: срабатывание no_activity ИЛИ достижение потолка max_stage_dwell_business_hours).

\[New in Crm\] BusinessCalendarService опирается на crm_work_calendars, предзаполненный производственным календарём РФ 2026 по Постановлению Правительства РФ от 24.09.2025 № 1466: 247 рабочих и 118 нерабочих дней (1 972 ч при 40-часовой неделе), переносы с 3 января на 9 января и с 4 января на 31 декабря, длинные выходные (1–11 янв, 21–23 фев, 7–9 мар, 1–3 и 9–11 мая, 12–14 июн, 4 нояб, 31 дек) и 4 сокращённых на 1 час предпраздничных дня (30 апреля, 8 мая, 11 июня, 3 ноября; 30 декабря — полный рабочий день, так как 31 декабря является перенесённым выходным, а не праздничным днём по ст. 112 ТК РФ)<sup>135</sup>. Проверенный граничный кейс: сделка входит в стадию 30.04.2026 в 16:30 (сокращённый день до 17:00) с порогом 9 рабочих часов (540 мин) → 30 минут 30 апреля, пропуск 1–3 мая, 8 ч 30 мин 4 мая → next_rotten_at = 2026-05-04 17:30:00<sup>94</sup>. При наличии блокирующего гейта согласования (pending_gate_stage_id IS NOT NULL), открытого Commerz ApprovalFlow или ручного rotten_snoozed_until \> now() таймер откладывается, а запись удаляется из crm_rotten_queue (rotten_paused_reason).

### 9.3 Прогнозирование (crm_forecast_rollup) и crm_account_health

Для каждого snapshot_date витрина crm_forecast_rollup агрегирует сделки по периоду expected_close_date (month / quarter) в разрезе пяти категорий: четырёх базовых (pipeline, best_case, commit, omitted) и выделенной категории closed_won (аналог Closed в Salesforce, исключающий двойной учёт закрытых сделок внутри commit). Для каждой ячейки фиксируются unweighted_base_minor и weighted_base_minor = SUM(ROUND_HALF_UP(amount_base_minor \* win_probability / 100)) (для omitted взвешенная сумма обнуляется; итоговый Best Case Total = Closed Won + Commit + Best Case<sup>139</sup>). Сравнение двух прошлых snapshot_date даёт точный водопад динамики прогноза за период.

Витрина crm_account_health (гейтится Enterprise-флагом crm.account_health.enabled) рассчитывает computed_score ∈ \[0..100\] как взвешенную сумму четырёх суб-скоров: engagement_score (0.30 — давность двустороннего контакта, встречи, просрочки в crm_conversations), pipeline_velocity_score (0.30 — доля протухших сделок, win rate за 180 дней, сдвиги expected_close_date), service_friction_score (0.20 — открытые эскалации и нарушения SLA заявок) и commercial_payment_score (0.20 — платёжные сигналы из Commerz; при отсутствии слота app:tenant_commerce первые три веса пропорционально перенормируются к 1.00). Границы статусов: healthy (≥ 75), watch (50..74), at_risk (\< 50). Ручные оверрайды в crm_health_overrides обязаны иметь reason и expires_at (максимум 90 дней) и автоматически снимаются через WakeupDriver по истечении срока.

## 10. Блок 9: Visibility::visibleTo(), PG 19 RLS и протокол верификации Phase 04

### 10.1 Компиляция AccessPredicate без LIKE/ltree/CTE и устранение ловушки OR в RLS

Поскольку \[Existing SPI\] AzGuard (AccessPredicate в Visibility::visibleTo()) не поддерживает LIKE, ltree, рекурсивные CTE и raw SQL, а вызов авторизации внутри открытой DB-транзакции падает с authority_transaction, вся компиляция скоупа выносится в Tx0 (\[New in Crm\] ScopeCompiler) поверх денормализованной колонки owner_department_id uuid на crm_companies, crm_contacts, crm_requests, crm_leads и crm_deals (обновляется синхронно при смене владельца и асинхронно по Outbox-событию org.member.department_changed, исключая кросс-схемные JOIN к org.org_department_members — гейт V3).

**Критическая оптимизация PG 19 RLS (OR vs Index Cond):** на таблицах схемы crm RLS-политика под ролью crm_core_runtime поддерживает режимы scoped \| holding_all \| system через (SELECT crm.rls_company_mode()) IN ('holding_all','system') OR company_id = (SELECT crm.rls_company_id()). Присутствие OR с вычисляемым в runtime InitPlan \$0 не позволяет планировщику PG протолкнуть company_id = \$1 из *одной только* RLS-политики в Index Cond (так как на этапе планирования неизвестно, не окажется ли \$0 = true для всех строк). Чтобы на 500 000 сделках гарантированно выполнялся Index Scan по ведущему столбцу company_id (с накладными расходами RLS 0.1–1.5 ms по опубликованным мульти-тенант бенчмаркам<sup>5</sup>), **ScopeCompiler в Tx0 ОБЯЗАТЕЛЬНО включает явный предикат по company_id в каждый AccessPredicate**, а RLS остаётся непреодолимым вторым рубежом изоляции (defense-in-depth):

| **data_scope** | **Резолюция в Tx0 (кэш Redis 60 с: crm:scope:{acc}:{comp}:{actor}:{active_role}:{org_epoch})** | **Скомпилированный AccessPredicate (всегда с ведущим company_id!)** | **План выполнения PG 19 на 500k сделках** |
|----|----|----|----|
| none | Немедленный отказ | AccessPredicate::denyAll() | Запрос к БД не выполняется (0 ms) |
| own | Прямой \$actorId | and(eq('company_id', \$cid), eq('owner_id', \$actorId)) | Index Scan по (company_id, pipeline_id, stage_id, owner_id, updated_at DESC) |
| department | OrgStructure\Contracts::getUserDepartmentIds(\$actorId, \$cid) | and(eq('company_id', \$cid), eq/in('owner_department_id', \$deptIds)) | Index Scan по (company_id, pipeline_id, stage_id, owner_department_id, updated_at DESC) |
| department_tree | OrgStructure\Contracts::getSubtreeDepartmentIds(\$actorId, \$cid) (ltree выполняется *внутри* OrgStructure) | and(eq('company_id', \$cid), in('owner_department_id', \$subtreeDeptIds)) | Index Scan / Bitmap Index Scan с owner_department_id = ANY(\$1::uuid\[\]) |
| company | Текущий company_id из контекста | AccessPredicate::eq('company_id', \$cid) | Index Scan по (company_id, pipeline_id, stage_id, updated_at DESC) |
| holding_tree | OrgStructure\Contracts::getSubtreeCompanyIds(\$actorId, \$activeRoleId) → company_mode = 'holding_all' | AccessPredicate::in('company_id', \$allowedCompanyIds) | Index Scan по company_id = ANY(\$1::uuid\[\]) |

**Защита от деградации generic plan на = ANY(\$1::uuid\[\]):** в PostgreSQL после 5 выполнений подготовленного запроса generic plan оценивает = ANY(\$1) жёсткой константой в 10 элементов, что искажает выбор индекса при 1 или 150 отделах<sup>140</sup>. В ScopeCompiler применяются три меры: (1) список из 1 элемента всегда компилируется в eq(), а не in(); (2) для канбан-запросов со скоупами department_tree / holding_tree выставляется SET LOCAL plan_cache_mode = force_custom_plan<sup>140</sup>; (3) при экстремальных перекосах распределения сделок в конкретном аккаунте план стабилизируется без изменения PHP-кода через встроенные расширения PG 19 pg_plan_advice / pg_stash_advice (SELECT pg_set_stashed_advice(...))<sup>8</sup>. Включение active_role_id в ключ кэша ScopeCompiler гарантирует мгновенное переключение скоупа при смене активной роли пользователя.

### 10.2 Матрица приёмочных тестов Phase 04 (Security / Concurrency / Financial / Negative)

| **ID теста** | **Категория** | **Сценарий и условия запуска** | **Критерий приёмки (Assertion)** |
|----|----|----|----|
| T-RLS-01 | RLS Isolation (crm_core_runtime) | Под non-superuser ролью crm_core_runtime (NOBYPASSRLS) создать сделки в Company A и B; выполнить SELECT/UPDATE/DELETE/INSERT с flexcrm.company_id = A (scoped). | Возвращаются строго строки A; UPDATE/DELETE по ID из B дают 0 строк; INSERT с company_id = B падает с 42501. |
| T-RLS-02 | Account-Wide Templates (company_id IS NULL) | В режиме scoped (Company A) прочитать и попытаться изменить/удалить шаблон crm_pipelines с company_id IS NULL и вставить стадию с несовпадающим company_id; повторить в holding_all. | SELECT в scoped возвращает шаблон; UPDATE/DELETE/INSERT(NULL) в scoped падают (0 строк / 42501); триггер trg_crm_stages_company_sync режет расхождение 23514; в holding_all с crm.pipeline.manage — 200 OK. |
| T-RLS-03 | Plan & p95 Benchmark (500k Deals) | 500 000 сделок (10 компаний); EXPLAIN (ANALYZE, BUFFERS) для канбана под crm_core_runtime с Visibility::visibleTo() (own, department_tree, company). | В плане есть InitPlan, Index Cond использует ведущий company_id, нет Seq Scan на crm_deals, p95 \< 150 ms. |
| T-SAFE-01 | SingleWritePathTest (Safety \#2 & \#8) | AST/Deptrac проверка + интеграционный negative-тест: мутации stage_id/status только через StageTransitioner/StateMachine::fire; записи в crm_timeline\* только через TimelineWriter (0 записей из SocKit). | 0 нарушений Deptrac (0 baseline); попытки прямого обхода падают на уровне архитектуры и DB grants. |
| T-CONC-01 | PCNTL: Двойная конвертация заявки | 2 параллельных процесса (pcntl_fork) вызывают POST /requests/{id}/convert (кейс А: разные ключи; кейс Б: один Idempotency-Key + один payload). | Кейс А: 1× 201, 1× 409 command-in-progress / already-converted, ровно 1 сделка. Кейс Б: 1× 201, 1× 200 replay (или 409 → retry 200), ровно 1 сделка. |
| T-CONC-02 | PCNTL: Гонка инбокса | 10 параллельных процессов вызывают claim-next на очереди из 5 unassigned диалогов; 2 процесса вызывают прямой claim/{id}. | 5 уникальных победителей, 5× 204, 0 пересечений; в прямом claim — 1× 200, 1× 409 conversation-already-claimed. |
| T-CONC-03 | PCNTL: Гонка квоты Class C (crm.deals.max) | Лимит 1 000, активно 998 сделок; 5 параллельных процессов вызывают POST /deals (плюс сценарий rollback на валидации). | Ровно 2× 201, 3× 403 entitlement-limit-exceeded; в БД ровно 1 000 сделок; при rollback счётчик crm_quota_counters откатывается автоматически. |
| T-FIN-01 | Финансы: 0 float, MoneyAllocator, НДС 2026 | Property-based тест (10 000 корзин) + матрица НДС 2026 (22%, 10%, 7%, 5%, 0%, no_vat, included/excluded) + вектор 10 000 000 ₽ (22/122)<sup>94</sup> + PHPStan запрет float. | SUM(allocated_discounts) === doc_discount_minor на 100% кейсов; 22/122 от 10M ₽ = 1 803 278.69 ₽; 0 float в денежных классах (Safety \#39). |
| T-FIN-02 | Иммутабельность FX-снапшота (Safety \#41) | Закрыть мультивалютную сделку (USD → RUB, курс 92.5000) в won, обновить курс до 98.0000, пересчитать витрины. | fx_snapshot_locked = true, amount_base_minor и закрытый прогноз в crm_forecast_rollup не меняются. |
| T-DEDUP-01 | Н2/Н3 и ACL-маскировка дублей | Создать 2 контакта с +79991234567 и 2 компании с ИНН 7707083893 (включая КПП с буквами 7707AZ001<sup>103</sup>). Проверить duplicate_policy=warn под own-менеджером B на телефоне менеджера A. | Обе записи создаются (201, нет UNIQUE ошибки — Н3); нет авто-слияния карточек/учёток (Н2); менеджер B получает visibility: 'restricted' без PII и без entity_id. |
| T-AUTH-01 | AzGuard authority_transaction & active_role_id | Хук детекции вызова AzGuard при DB::transactionLevel() \> 0 на всех мутациях; переключение active_role_id с company на own. | 0 вызовов AzGuard внутри DB-транзакций; смена active_role_id немедленно сужает выборку crm_deals и crm_timeline. |

## 11. Блок 10: Production-Ready Инженерные Артефакты

### 11.1 Полный SQL DDL схемы crm для PostgreSQL 19

DDL рассчитан на Golden Template DB аккаунта acc\_\<hex\>: 0 кросс-схемных SQL FK (гейт V3), нативный DEFAULT uuidv7(), ENABLE + FORCE ROW LEVEL SECURITY под crm_core_runtime (включая child-партиции таймлайна через фабрику crm.ensure_timeline_partition()), split RLS для account-wide шаблонов и 0 UNIQUE на inn, kpp, ogrn, phone.

> SQL
>
> -- ============================================================================\
> -- FlexCRM \| Module: modules/crm-core/Crm \| Schema: crm \| PostgreSQL 19.0+\
> -- Zero cross-schema SQL FKs (Gate V3). ENABLE + FORCE RLS on all tables.\
> -- ============================================================================\
> \
> CREATE SCHEMA IF NOT EXISTS crm;\
> \
> CREATE EXTENSION IF NOT EXISTS pg_trgm;\
> CREATE EXTENSION IF NOT EXISTS ltree;\
> CREATE EXTENSION IF NOT EXISTS btree_gist;\
> \
> -- ----------------------------------------------------------------------------\
> -- 0. Helper Functions (64-bit Advisory Lock Key & RLS Context Accessors)\
> -- ----------------------------------------------------------------------------\
> \
> CREATE OR REPLACE FUNCTION crm.advisory_key(p_ns text, p_key text)\
> RETURNS bigint\
> LANGUAGE sql\
> IMMUTABLE\
> STRICT\
> PARALLEL SAFE\
> AS \$\$\
> SELECT ('x' \|\| substr(md5(p_ns \|\| ':' \|\| p_key), 1, 16))::bit(64)::bigint;\
> \$\$;\
> \
> CREATE OR REPLACE FUNCTION crm.rls_company_id()\
> RETURNS uuid\
> LANGUAGE sql\
> STABLE\
> PARALLEL SAFE\
> AS \$\$\
> SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid;\
> \$\$;\
> \
> CREATE OR REPLACE FUNCTION crm.rls_company_mode()\
> RETURNS text\
> LANGUAGE sql\
> STABLE\
> PARALLEL SAFE\
> AS \$\$\
> SELECT COALESCE(NULLIF(current_setting('flexcrm.company_mode', true), ''), 'scoped');\
> \$\$;\
> \
> -- ----------------------------------------------------------------------------\
> -- 1. Settings, Work Calendar, Idempotency Ledger & Class C Quota Counters\
> -- ----------------------------------------------------------------------------\
> \
> CREATE TABLE crm.crm_settings (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> setting_key varchar(80) NOT NULL,\
> setting_value jsonb NOT NULL DEFAULT '{}'::jsonb,\
> updated_by uuid,\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT uq_crm_settings_company_key UNIQUE (company_id, setting_key)\
> );\
> \
> CREATE TABLE crm.crm_work_calendars (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid, -- NULL = account-wide RF calendar default\
> calendar_year smallint NOT NULL CHECK (calendar_year BETWEEN 2024 AND 2100),\
> timezone varchar(64) NOT NULL DEFAULT 'Europe/Moscow',\
> work_start_time time NOT NULL DEFAULT '09:00:00',\
> work_end_time time NOT NULL DEFAULT '18:00:00',\
> non_working_dates date\[\] NOT NULL DEFAULT '{}',\
> shortened_dates date\[\] NOT NULL DEFAULT '{}',\
> working_weekends date\[\] NOT NULL DEFAULT '{}',\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now()\
> );\
> CREATE UNIQUE INDEX uq_crm_work_calendars_scope_year\
> ON crm.crm_work_calendars (company_id, calendar_year) NULLS NOT DISTINCT;\
> \
> CREATE TABLE crm.crm_idempotency_keys (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> command_scope varchar(64) NOT NULL,\
> idempotency_key varchar(128) NOT NULL,\
> input_hash varchar(96) NOT NULL, -- RFC 8785 JCS SHA-256\
> http_status smallint NOT NULL,\
> response_payload jsonb NOT NULL,\
> expires_at timestamptz NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT uq_crm_idempotency UNIQUE (company_id, command_scope, idempotency_key)\
> );\
> CREATE INDEX idx_crm_idempotency_expires ON crm.crm_idempotency_keys (expires_at);\
> \
> -- O(1) Class C local quota counter (PG 19 ON CONFLICT DO SELECT FOR UPDATE)\
> CREATE TABLE crm.crm_quota_counters (\
> company_id uuid NOT NULL,\
> metric_key varchar(64) NOT NULL, -- 'crm.deals.active' \| 'crm.contacts.active' \| 'crm.pipelines.active'\
> active_count bigint NOT NULL DEFAULT 0 CHECK (active_count \>= 0),\
> reconciled_at timestamptz NOT NULL DEFAULT now(),\
> PRIMARY KEY (company_id, metric_key)\
> );\
> \
> -- ----------------------------------------------------------------------------\
> -- 2. Dictionaries, Pipelines & Stages (Account-Wide Templates: company_id NULL)\
> -- ----------------------------------------------------------------------------\
> \
> CREATE TABLE crm.crm_sources (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid, -- NULL = account-wide template\
> code varchar(64) NOT NULL,\
> name varchar(120) NOT NULL,\
> channel_category varchar(32) NOT NULL DEFAULT 'other'\
> CHECK (channel_category IN ('web_form','widget','email','messenger','telephony','api','internal','vertical','manual','other')),\
> is_active boolean NOT NULL DEFAULT true,\
> sort_order integer NOT NULL DEFAULT 0,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> archived_at timestamptz\
> );\
> CREATE UNIQUE INDEX uq_crm_sources_company_code\
> ON crm.crm_sources (company_id, code) NULLS NOT DISTINCT WHERE archived_at IS NULL;\
> \
> CREATE TABLE crm.crm_lost_reasons (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid, -- NULL = account-wide template\
> entity_scope varchar(16) NOT NULL DEFAULT 'all'\
> CHECK (entity_scope IN ('all','request','lead','deal')),\
> code varchar(64) NOT NULL,\
> name varchar(160) NOT NULL,\
> is_active boolean NOT NULL DEFAULT true,\
> sort_order integer NOT NULL DEFAULT 0,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> archived_at timestamptz\
> );\
> CREATE UNIQUE INDEX uq_crm_lost_reasons_company_code\
> ON crm.crm_lost_reasons (company_id, entity_scope, code) NULLS NOT DISTINCT WHERE archived_at IS NULL;\
> \
> CREATE TABLE crm.crm_pipelines (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid, -- NULL = account-wide shared template (read-only in scoped mode)\
> entity_type varchar(16) NOT NULL CHECK (entity_type IN ('request','lead','deal','both')),\
> code varchar(64) NOT NULL,\
> name varchar(160) NOT NULL,\
> is_default boolean NOT NULL DEFAULT false,\
> transition_mode varchar(24) NOT NULL DEFAULT 'free'\
> CHECK (transition_mode IN ('free','sequential_forward','strict_graph')),\
> allow_reopen boolean NOT NULL DEFAULT true,\
> default_currency char(3) NOT NULL DEFAULT 'RUB',\
> sort_order integer NOT NULL DEFAULT 0,\
> created_by uuid,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> archived_at timestamptz\
> );\
> CREATE UNIQUE INDEX uq_crm_pipelines_code\
> ON crm.crm_pipelines (company_id, entity_type, code) NULLS NOT DISTINCT WHERE archived_at IS NULL;\
> CREATE UNIQUE INDEX uq_crm_pipelines_default\
> ON crm.crm_pipelines (company_id, entity_type) NULLS NOT DISTINCT WHERE is_default = true AND archived_at IS NULL;\
> \
> CREATE TABLE crm.crm_stages (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid, -- Enforced to match crm_pipelines.company_id via trigger\
> pipeline_id uuid NOT NULL REFERENCES crm.crm_pipelines(id) ON DELETE RESTRICT,\
> code varchar(64) NOT NULL,\
> name varchar(120) NOT NULL,\
> semantics varchar(16) NOT NULL CHECK (semantics IN ('open','won','lost')),\
> win_probability smallint NOT NULL DEFAULT 0 CHECK (win_probability BETWEEN 0 AND 100),\
> default_forecast_category varchar(16) NOT NULL DEFAULT 'pipeline'\
> CHECK (default_forecast_category IN ('pipeline','best_case','commit','omitted','closed_won')),\
> rotten_enabled boolean NOT NULL DEFAULT false,\
> rotten_mode varchar(16) NOT NULL DEFAULT 'combined'\
> CHECK (rotten_mode IN ('stage_dwell','no_activity','combined')),\
> rotten_after_business_hours integer CHECK (rotten_after_business_hours IS NULL OR rotten_after_business_hours \> 0),\
> max_stage_dwell_business_hours integer CHECK (max_stage_dwell_business_hours IS NULL OR max_stage_dwell_business_hours \> 0),\
> allowed_next_stage_ids uuid\[\],\
> gate_config jsonb NOT NULL DEFAULT '{}'::jsonb,\
> sort_order integer NOT NULL DEFAULT 0,\
> color_hex char(7),\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> archived_at timestamptz,\
> CONSTRAINT chk_stage_semantics_prob CHECK (\
> (semantics = 'won' AND win_probability = 100 AND default_forecast_category = 'closed_won') OR\
> (semantics = 'lost' AND win_probability = 0 AND default_forecast_category = 'omitted') OR\
> (semantics = 'open' AND default_forecast_category IN ('pipeline','best_case','commit','omitted'))\
> )\
> );\
> CREATE UNIQUE INDEX uq_crm_stages_pipeline_code\
> ON crm.crm_stages (pipeline_id, code) WHERE archived_at IS NULL;\
> CREATE INDEX idx_crm_stages_company_pipeline_sort\
> ON crm.crm_stages (company_id, pipeline_id, sort_order) WHERE archived_at IS NULL;\
> \
> CREATE OR REPLACE FUNCTION crm.trg_stages_match_pipeline_company()\
> RETURNS trigger\
> LANGUAGE plpgsql\
> AS \$\$\
> DECLARE\
> v_pipe_company uuid;\
> BEGIN\
> SELECT company_id INTO v_pipe_company FROM crm.crm_pipelines WHERE id = NEW.pipeline_id;\
> IF v_pipe_company IS DISTINCT FROM NEW.company_id THEN\
> RAISE EXCEPTION 'crm_stages.company_id (%) must match crm_pipelines.company_id (%)',\
> NEW.company_id, v_pipe_company USING ERRCODE = '23514';\
> END IF;\
> RETURN NEW;\
> END;\
> \$\$;\
> \
> CREATE TRIGGER trg_crm_stages_company_sync\
> BEFORE INSERT OR UPDATE OF company_id, pipeline_id ON crm.crm_stages\
> FOR EACH ROW EXECUTE FUNCTION crm.trg_stages_match_pipeline_company();\
> \
> -- ----------------------------------------------------------------------------\
> -- 3. Counterparties (RF B2B without UNIQUE on INN/KPP/OGRN), Contacts M2M & Channels\
> -- ----------------------------------------------------------------------------\
> \
> CREATE TABLE crm.crm_companies (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid, -- NULL allowed ONLY for holding_master counterparties\
> is_holding_master boolean NOT NULL DEFAULT false,\
> parent_company_id uuid REFERENCES crm.crm_companies(id) ON DELETE SET NULL,\
> root_company_id uuid REFERENCES crm.crm_companies(id) ON DELETE SET NULL,\
> hierarchy_path ltree,\
> entity_kind varchar(16) NOT NULL DEFAULT 'rf_org'\
> CHECK (entity_kind IN ('rf_org','rf_ip','foreign','individual','other')),\
> name varchar(255) NOT NULL,\
> normalized_name varchar(255) NOT NULL,\
> -- Explicitly NO UNIQUE on inn/kpp/ogrn (RF B2B multi-branch / multi-subsidiary invariant)\
> inn varchar(12),\
> kpp varchar(9) CHECK (kpp IS NULL OR kpp ~ '^\[0-9\]{4}\[0-9A-Z\]{2}\[0-9\]{3}\$'),\
> ogrn varchar(15),\
> foreign_tax_id varchar(64),\
> country_iso2 char(2) NOT NULL DEFAULT 'RU',\
> domain_root varchar(253),\
> primary_phone varchar(32),\
> primary_email varchar(255),\
> industry_code varchar(64),\
> owner_id uuid,\
> owner_department_id uuid,\
> holding_counterparty_key varchar(64),\
> custom_fields jsonb NOT NULL DEFAULT '{}'::jsonb,\
> merged_into_id uuid REFERENCES crm.crm_companies(id) ON DELETE SET NULL,\
> version integer NOT NULL DEFAULT 1,\
> created_by uuid,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> archived_at timestamptz,\
> CONSTRAINT chk_company_holding_master CHECK (\
> (is_holding_master = true AND company_id IS NULL) OR\
> (is_holding_master = false AND company_id IS NOT NULL)\
> ),\
> CONSTRAINT chk_company_no_self_merge CHECK (merged_into_id IS NULL OR merged_into_id \<\> id),\
> CONSTRAINT chk_company_no_self_parent CHECK (parent_company_id IS NULL OR parent_company_id \<\> id)\
> );\
> CREATE INDEX idx_crm_companies_scope_owner ON crm.crm_companies (company_id, owner_id, updated_at DESC) WHERE archived_at IS NULL;\
> CREATE INDEX idx_crm_companies_scope_dept ON crm.crm_companies (company_id, owner_department_id, updated_at DESC) WHERE archived_at IS NULL;\
> CREATE INDEX idx_crm_companies_inn ON crm.crm_companies (company_id, inn) WHERE inn IS NOT NULL AND archived_at IS NULL;\
> CREATE INDEX idx_crm_companies_inn_kpp ON crm.crm_companies (company_id, inn, kpp) WHERE inn IS NOT NULL AND archived_at IS NULL;\
> CREATE INDEX idx_crm_companies_ogrn ON crm.crm_companies (company_id, ogrn) WHERE ogrn IS NOT NULL AND archived_at IS NULL;\
> CREATE INDEX idx_crm_companies_domain ON crm.crm_companies (company_id, domain_root) WHERE domain_root IS NOT NULL AND archived_at IS NULL;\
> CREATE INDEX idx_crm_companies_parent ON crm.crm_companies (company_id, parent_company_id) WHERE parent_company_id IS NOT NULL;\
> CREATE INDEX idx_crm_companies_hierarchy ON crm.crm_companies USING gist (hierarchy_path) WHERE hierarchy_path IS NOT NULL;\
> CREATE INDEX idx_crm_companies_name_trgm ON crm.crm_companies USING gin (normalized_name gin_trgm_ops)\
> WITH (fastupdate = on, gin_pending_list_limit = 512);\
> \
> CREATE TABLE crm.crm_company_requisites (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid, -- Matches parent crm_companies.company_id\
> crm_company_id uuid NOT NULL REFERENCES crm.crm_companies(id) ON DELETE CASCADE,\
> preset_type varchar(16) NOT NULL DEFAULT 'rf_org'\
> CHECK (preset_type IN ('rf_org','rf_ip','foreign')),\
> label varchar(120) NOT NULL DEFAULT 'Основной',\
> full_legal_name varchar(512) NOT NULL,\
> short_legal_name varchar(255),\
> inn varchar(12),\
> kpp varchar(9) CHECK (kpp IS NULL OR kpp ~ '^\[0-9\]{4}\[0-9A-Z\]{2}\[0-9\]{3}\$'),\
> ogrn varchar(15),\
> okpo varchar(14),\
> tax_regime varchar(24) NOT NULL DEFAULT 'osno'\
> CHECK (tax_regime IN ('osno','usn_22','usn_10','usn_7','usn_5','usn_exempt','npd','ausn','foreign')),\
> default_vat_rate_code varchar(16) NOT NULL DEFAULT 'vat_22'\
> CHECK (default_vat_rate_code IN ('vat_22','vat_10','vat_7','vat_5','vat_0','no_vat')),\
> edo_operator_code varchar(16), -- e.g. '2BM', '2BE', '2MH'\
> edo_participant_id varchar(128),\
> legal_address jsonb NOT NULL DEFAULT '{}'::jsonb, -- {full, postal_code, fias_gar_guid}\
> actual_address jsonb NOT NULL DEFAULT '{}'::jsonb,\
> postal_address jsonb NOT NULL DEFAULT '{}'::jsonb,\
> signer_full_name varchar(255),\
> signer_position varchar(160),\
> signer_basis varchar(255),\
> is_primary boolean NOT NULL DEFAULT false,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> archived_at timestamptz\
> );\
> CREATE UNIQUE INDEX uq_crm_company_req_primary\
> ON crm.crm_company_requisites (crm_company_id) WHERE is_primary = true AND archived_at IS NULL;\
> CREATE INDEX idx_crm_company_req_lookup\
> ON crm.crm_company_requisites (company_id, crm_company_id) WHERE archived_at IS NULL;\
> \
> CREATE TABLE crm.crm_company_bank_accounts (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid,\
> requisite_id uuid NOT NULL REFERENCES crm.crm_company_requisites(id) ON DELETE CASCADE,\
> bank_name varchar(255) NOT NULL,\
> bik varchar(9),\
> corr_account varchar(20),\
> settlement_account varchar(34),\
> iban varchar(34),\
> swift_bic varchar(11),\
> currency char(3) NOT NULL DEFAULT 'RUB',\
> is_primary boolean NOT NULL DEFAULT false,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> archived_at timestamptz\
> );\
> CREATE UNIQUE INDEX uq_crm_bank_acc_primary\
> ON crm.crm_company_bank_accounts (requisite_id, currency) WHERE is_primary = true AND archived_at IS NULL;\
> CREATE INDEX idx_crm_bank_acc_req ON crm.crm_company_bank_accounts (company_id, requisite_id) WHERE archived_at IS NULL;\
> \
> CREATE TABLE crm.crm_contacts (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> first_name varchar(120) NOT NULL,\
> last_name varchar(120),\
> middle_name varchar(120),\
> full_name varchar(380) NOT NULL,\
> normalized_full_name varchar(380) NOT NULL,\
> -- Cached display values synced from crm_contact_channels; NO UNIQUE (Invariant H3)\
> primary_phone varchar(32),\
> primary_email varchar(255),\
> source_id uuid REFERENCES crm.crm_sources(id) ON DELETE SET NULL,\
> owner_id uuid,\
> owner_department_id uuid,\
> custom_fields jsonb NOT NULL DEFAULT '{}'::jsonb,\
> merged_into_id uuid REFERENCES crm.crm_contacts(id) ON DELETE SET NULL,\
> version integer NOT NULL DEFAULT 1,\
> created_by uuid,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> archived_at timestamptz,\
> CONSTRAINT chk_contact_no_self_merge CHECK (merged_into_id IS NULL OR merged_into_id \<\> id)\
> );\
> CREATE INDEX idx_crm_contacts_scope_owner ON crm.crm_contacts (company_id, owner_id, updated_at DESC) WHERE archived_at IS NULL;\
> CREATE INDEX idx_crm_contacts_scope_dept ON crm.crm_contacts (company_id, owner_department_id, updated_at DESC) WHERE archived_at IS NULL;\
> CREATE INDEX idx_crm_contacts_name_trgm ON crm.crm_contacts USING gin (normalized_full_name gin_trgm_ops)\
> WITH (fastupdate = on, gin_pending_list_limit = 512);\
> \
> CREATE TABLE crm.crm_contact_company (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> crm_contact_id uuid NOT NULL REFERENCES crm.crm_contacts(id) ON DELETE CASCADE,\
> crm_company_id uuid NOT NULL REFERENCES crm.crm_companies(id) ON DELETE CASCADE,\
> role_label varchar(48) NOT NULL DEFAULT 'employee'\
> CHECK (role_label IN ('decision_maker','economic_buyer','technical','billing','lawyer','signer','employee','other')),\
> position_title varchar(160),\
> department_name varchar(160),\
> is_primary boolean NOT NULL DEFAULT false,\
> is_active boolean NOT NULL DEFAULT true,\
> started_at date,\
> ended_at date,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> archived_at timestamptz\
> );\
> CREATE UNIQUE INDEX uq_crm_contact_company_pair\
> ON crm.crm_contact_company (company_id, crm_contact_id, crm_company_id) WHERE archived_at IS NULL;\
> CREATE UNIQUE INDEX uq_crm_contact_primary_company\
> ON crm.crm_contact_company (company_id, crm_contact_id) WHERE is_primary = true AND archived_at IS NULL;\
> CREATE INDEX idx_crm_contact_company_by_comp\
> ON crm.crm_contact_company (company_id, crm_company_id) WHERE archived_at IS NULL;\
> \
> -- Omnichannel O(log N) lookup table without global UNIQUE on phone/email (Invariant H3)\
> CREATE TABLE crm.crm_contact_channels (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> owner_type varchar(16) NOT NULL CHECK (owner_type IN ('contact','company')),\
> owner_id uuid NOT NULL,\
> channel_type varchar(24) NOT NULL\
> CHECK (channel_type IN ('phone','email','telegram','whatsapp','vk','max','website','other')),\
> raw_value varchar(320) NOT NULL,\
> normalized_value varchar(320) NOT NULL,\
> domain_root varchar(253),\
> label varchar(32) NOT NULL DEFAULT 'work'\
> CHECK (label IN ('work','mobile','personal','billing','support','other')),\
> is_primary boolean NOT NULL DEFAULT false,\
> is_verified boolean NOT NULL DEFAULT false,\
> opt_out_at timestamptz,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> archived_at timestamptz\
> );\
> CREATE UNIQUE INDEX uq_crm_channels_same_owner\
> ON crm.crm_contact_channels (company_id, owner_type, owner_id, channel_type, normalized_value)\
> WHERE archived_at IS NULL;\
> CREATE INDEX idx_crm_channels_omnichannel_lookup\
> ON crm.crm_contact_channels (company_id, channel_type, normalized_value)\
> INCLUDE (owner_type, owner_id, is_primary)\
> WHERE archived_at IS NULL;\
> CREATE INDEX idx_crm_channels_domain\
> ON crm.crm_contact_channels (company_id, domain_root)\
> WHERE domain_root IS NOT NULL AND archived_at IS NULL;\
> \
> -- ----------------------------------------------------------------------------\
> -- 4. Omnichannel Conversations, Requests, Optional Leads & Deals\
> -- ----------------------------------------------------------------------------\
> \
> CREATE TABLE crm.crm_conversations (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> parent_conversation_id uuid REFERENCES crm.crm_conversations(id) ON DELETE SET NULL,\
> thread_epoch integer NOT NULL DEFAULT 1,\
> channel_type varchar(24) NOT NULL\
> CHECK (channel_type IN ('email','chat','messenger','form','call','sms')),\
> external_channel_id varchar(128),\
> external_thread_key varchar(255) NOT NULL,\
> chatom_channel_id uuid, -- Logical ref to apps/comms-social (0 cross-schema FK)\
> status varchar(24) NOT NULL DEFAULT 'unassigned'\
> CHECK (status IN ('unassigned','pending_review','assigned','linked','closed','spam')),\
> match_confidence varchar(16) NOT NULL DEFAULT 'none'\
> CHECK (match_confidence IN ('exact','fuzzy','none')),\
> match_candidates_jsonb jsonb NOT NULL DEFAULT '\[\]'::jsonb,\
> contact_id uuid REFERENCES crm.crm_contacts(id) ON DELETE SET NULL,\
> crm_company_id uuid REFERENCES crm.crm_companies(id) ON DELETE SET NULL,\
> assigned_user_id uuid,\
> queue_department_id uuid,\
> priority_rank smallint NOT NULL DEFAULT 0,\
> unread_count integer NOT NULL DEFAULT 0 CHECK (unread_count \>= 0),\
> last_message_preview varchar(200),\
> last_message_at timestamptz NOT NULL DEFAULT now(),\
> last_inbound_at timestamptz,\
> sla_due_at timestamptz,\
> closed_at timestamptz,\
> version integer NOT NULL DEFAULT 1,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now()\
> );\
> CREATE UNIQUE INDEX uq_crm_conversations_active_thread\
> ON crm.crm_conversations (company_id, channel_type, external_thread_key, thread_epoch);\
> CREATE INDEX idx_crm_conversations_queue_pull\
> ON crm.crm_conversations (company_id, queue_department_id, priority_rank DESC, sla_due_at ASC NULLS LAST, created_at ASC)\
> WHERE status = 'unassigned';\
> CREATE INDEX idx_crm_conversations_assignee\
> ON crm.crm_conversations (company_id, assigned_user_id, last_message_at DESC)\
> WHERE status IN ('assigned','linked','pending_review');\
> \
> CREATE TABLE crm.crm_routing_cursors (\
> company_id uuid NOT NULL,\
> queue_department_id uuid NOT NULL,\
> last_assigned_user_id uuid,\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> PRIMARY KEY (company_id, queue_department_id)\
> );\
> \
> CREATE TABLE crm.crm_requests (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> pipeline_id uuid NOT NULL REFERENCES crm.crm_pipelines(id) ON DELETE RESTRICT,\
> stage_id uuid NOT NULL REFERENCES crm.crm_stages(id) ON DELETE RESTRICT,\
> status varchar(16) NOT NULL DEFAULT 'new'\
> CHECK (status IN ('new','triage','qualified','converted','rejected','spam')),\
> priority varchar(16) NOT NULL DEFAULT 'normal'\
> CHECK (priority IN ('low','normal','high','urgent')),\
> source_id uuid REFERENCES crm.crm_sources(id) ON DELETE SET NULL,\
> intake_channel varchar(24) NOT NULL DEFAULT 'manual'\
> CHECK (intake_channel IN ('web_form','widget','email','messenger','telephony','api','internal','vertical_handoff','manual')),\
> conversation_id uuid REFERENCES crm.crm_conversations(id) ON DELETE SET NULL,\
> conversation_anchor_timeline_id uuid,\
> external_ref varchar(160),\
> subject varchar(255) NOT NULL,\
> description text,\
> requester_name varchar(255),\
> requester_phone_raw varchar(64),\
> requester_phone_e164 varchar(32),\
> requester_email_raw varchar(320),\
> requester_email_lower varchar(320),\
> requester_company_name varchar(255),\
> requester_inn varchar(12),\
> estimated_amount_minor bigint CHECK (estimated_amount_minor IS NULL OR estimated_amount_minor \>= 0),\
> currency char(3) NOT NULL DEFAULT 'RUB',\
> utm_jsonb jsonb NOT NULL DEFAULT '{}'::jsonb,\
> dedupe_hints_jsonb jsonb NOT NULL DEFAULT '{}'::jsonb,\
> enrichment_payload jsonb NOT NULL DEFAULT '{}'::jsonb,\
> custom_fields jsonb NOT NULL DEFAULT '{}'::jsonb,\
> owner_id uuid,\
> owner_department_id uuid,\
> sla_first_response_due_at timestamptz,\
> first_responded_at timestamptz,\
> sla_breached_at timestamptz,\
> reject_reason_id uuid REFERENCES crm.crm_lost_reasons(id) ON DELETE SET NULL,\
> converted_at timestamptz,\
> converted_by uuid,\
> converted_company_id uuid REFERENCES crm.crm_companies(id) ON DELETE SET NULL,\
> converted_contact_id uuid REFERENCES crm.crm_contacts(id) ON DELETE SET NULL,\
> converted_lead_id uuid,\
> converted_deal_id uuid,\
> version integer NOT NULL DEFAULT 1,\
> created_by uuid,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> archived_at timestamptz,\
> CONSTRAINT chk_request_converted_fields CHECK (\
> status \<\> 'converted' OR (converted_at IS NOT NULL AND (converted_lead_id IS NOT NULL OR converted_deal_id IS NOT NULL))\
> )\
> );\
> CREATE UNIQUE INDEX uq_crm_requests_external_ref\
> ON crm.crm_requests (company_id, intake_channel, external_ref)\
> WHERE external_ref IS NOT NULL AND archived_at IS NULL;\
> CREATE INDEX idx_crm_requests_kanban ON crm.crm_requests (company_id, pipeline_id, stage_id, updated_at DESC) WHERE archived_at IS NULL;\
> CREATE INDEX idx_crm_requests_owner_status ON crm.crm_requests (company_id, owner_id, status, sla_first_response_due_at) WHERE archived_at IS NULL;\
> CREATE INDEX idx_crm_requests_dept_status ON crm.crm_requests (company_id, owner_department_id, status) WHERE archived_at IS NULL;\
> CREATE INDEX idx_crm_requests_conversation ON crm.crm_requests (company_id, conversation_id) WHERE conversation_id IS NOT NULL;\
> \
> -- Always present in schema even when crm.lead_mode = false\
> CREATE TABLE crm.crm_leads (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> pipeline_id uuid NOT NULL REFERENCES crm.crm_pipelines(id) ON DELETE RESTRICT,\
> stage_id uuid NOT NULL REFERENCES crm.crm_stages(id) ON DELETE RESTRICT,\
> status varchar(16) NOT NULL DEFAULT 'open'\
> CHECK (status IN ('open','converted','junk')),\
> title varchar(255) NOT NULL,\
> source_id uuid REFERENCES crm.crm_sources(id) ON DELETE SET NULL,\
> source_request_id uuid REFERENCES crm.crm_requests(id) ON DELETE SET NULL,\
> contact_id uuid REFERENCES crm.crm_contacts(id) ON DELETE SET NULL,\
> crm_company_id uuid REFERENCES crm.crm_companies(id) ON DELETE SET NULL,\
> estimated_amount_minor bigint NOT NULL DEFAULT 0 CHECK (estimated_amount_minor \>= 0),\
> currency char(3) NOT NULL DEFAULT 'RUB',\
> owner_id uuid NOT NULL,\
> owner_department_id uuid,\
> junk_reason_id uuid REFERENCES crm.crm_lost_reasons(id) ON DELETE SET NULL,\
> converted_at timestamptz,\
> converted_by uuid,\
> converted_deal_id uuid,\
> custom_fields jsonb NOT NULL DEFAULT '{}'::jsonb,\
> version integer NOT NULL DEFAULT 1,\
> created_by uuid,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> archived_at timestamptz\
> );\
> CREATE INDEX idx_crm_leads_kanban ON crm.crm_leads (company_id, pipeline_id, stage_id, updated_at DESC) WHERE archived_at IS NULL;\
> CREATE INDEX idx_crm_leads_owner ON crm.crm_leads (company_id, owner_id, status) WHERE archived_at IS NULL;\
> CREATE INDEX idx_crm_leads_dept ON crm.crm_leads (company_id, owner_department_id, status) WHERE archived_at IS NULL;\
> \
> CREATE TABLE crm.crm_deals (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> pipeline_id uuid NOT NULL REFERENCES crm.crm_pipelines(id) ON DELETE RESTRICT,\
> stage_id uuid NOT NULL REFERENCES crm.crm_stages(id) ON DELETE RESTRICT,\
> pending_gate_stage_id uuid REFERENCES crm.crm_stages(id) ON DELETE SET NULL,\
> status varchar(16) NOT NULL DEFAULT 'open'\
> CHECK (status IN ('open','won','lost')),\
> title varchar(255) NOT NULL,\
> crm_company_id uuid REFERENCES crm.crm_companies(id) ON DELETE SET NULL,\
> requisite_id uuid REFERENCES crm.crm_company_requisites(id) ON DELETE SET NULL,\
> bank_account_id uuid REFERENCES crm.crm_company_bank_accounts(id) ON DELETE SET NULL,\
> source_id uuid REFERENCES crm.crm_sources(id) ON DELETE SET NULL,\
> source_request_id uuid REFERENCES crm.crm_requests(id) ON DELETE SET NULL,\
> source_lead_id uuid REFERENCES crm.crm_leads(id) ON DELETE SET NULL,\
> -- Money (0 float; Safety \#39, \#41)\
> amount_mode varchar(16) NOT NULL DEFAULT 'manual'\
> CHECK (amount_mode IN ('manual','items','synced_quote')),\
> currency char(3) NOT NULL DEFAULT 'RUB',\
> subtotal_minor bigint NOT NULL DEFAULT 0 CHECK (subtotal_minor \>= 0),\
> doc_discount_type varchar(16) NOT NULL DEFAULT 'none'\
> CHECK (doc_discount_type IN ('none','percent','fixed')),\
> doc_discount_bps integer NOT NULL DEFAULT 0 CHECK (doc_discount_bps BETWEEN 0 AND 10000),\
> doc_discount_minor bigint NOT NULL DEFAULT 0 CHECK (doc_discount_minor \>= 0),\
> discount_total_minor bigint NOT NULL DEFAULT 0 CHECK (discount_total_minor \>= 0),\
> tax_total_minor bigint NOT NULL DEFAULT 0 CHECK (tax_total_minor \>= 0),\
> amount_minor bigint NOT NULL DEFAULT 0 CHECK (amount_minor \>= 0),\
> -- Base-currency FX snapshot (Safety \#41)\
> base_currency char(3) NOT NULL DEFAULT 'RUB',\
> fx_rate numeric(18,8) NOT NULL DEFAULT 1.00000000 CHECK (fx_rate \> 0),\
> fx_rate_source varchar(32) NOT NULL DEFAULT 'identity',\
> fx_rate_as_of timestamptz NOT NULL DEFAULT now(),\
> amount_base_minor bigint NOT NULL DEFAULT 0 CHECK (amount_base_minor \>= 0),\
> fx_snapshot_locked boolean NOT NULL DEFAULT false,\
> -- Commerz logical links (0 cross-schema SQL FK)\
> primary_quote_id uuid,\
> commerz_order_id uuid,\
> -- Forecast & probability\
> win_probability smallint NOT NULL DEFAULT 0 CHECK (win_probability BETWEEN 0 AND 100),\
> probability_is_manual boolean NOT NULL DEFAULT false,\
> forecast_category varchar(16) NOT NULL DEFAULT 'pipeline'\
> CHECK (forecast_category IN ('pipeline','best_case','commit','omitted','closed_won')),\
> forecast_is_manual boolean NOT NULL DEFAULT false,\
> expected_close_date date,\
> closed_at timestamptz,\
> lost_reason_id uuid REFERENCES crm.crm_lost_reasons(id) ON DELETE SET NULL,\
> lost_comment text,\
> -- Ownership & rotten tracking\
> owner_id uuid NOT NULL,\
> owner_department_id uuid,\
> stage_entered_at timestamptz NOT NULL DEFAULT now(),\
> rotten_snoozed_until timestamptz,\
> rotten_paused_reason varchar(64),\
> custom_fields jsonb NOT NULL DEFAULT '{}'::jsonb,\
> version integer NOT NULL DEFAULT 1,\
> created_by uuid,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> archived_at timestamptz,\
> CONSTRAINT chk_deal_doc_discount CHECK (\
> (doc_discount_type = 'none' AND doc_discount_bps = 0 AND doc_discount_minor = 0) OR\
> (doc_discount_type = 'percent' AND doc_discount_bps BETWEEN 1 AND 10000 AND doc_discount_minor = 0) OR\
> (doc_discount_type = 'fixed' AND doc_discount_bps = 0 AND doc_discount_minor \>= 0)\
> ),\
> CONSTRAINT chk_deal_lost_reason CHECK (status \<\> 'lost' OR lost_reason_id IS NOT NULL),\
> CONSTRAINT chk_deal_synced_quote CHECK (amount_mode \<\> 'synced_quote' OR primary_quote_id IS NOT NULL),\
> CONSTRAINT chk_deal_closed_ts CHECK ((status = 'open' AND closed_at IS NULL) OR (status IN ('won','lost') AND closed_at IS NOT NULL))\
> );\
> CREATE INDEX idx_crm_deals_kanban_company ON crm.crm_deals (company_id, pipeline_id, stage_id, updated_at DESC) WHERE archived_at IS NULL;\
> CREATE INDEX idx_crm_deals_kanban_owner ON crm.crm_deals (company_id, pipeline_id, stage_id, owner_id, updated_at DESC) WHERE archived_at IS NULL;\
> CREATE INDEX idx_crm_deals_kanban_dept ON crm.crm_deals (company_id, pipeline_id, stage_id, owner_department_id, updated_at DESC) WHERE archived_at IS NULL;\
> CREATE INDEX idx_crm_deals_forecast ON crm.crm_deals (company_id, expected_close_date, forecast_category) WHERE archived_at IS NULL AND status IN ('open','won');\
> CREATE INDEX idx_crm_deals_crm_company ON crm.crm_deals (company_id, crm_company_id, status) WHERE crm_company_id IS NOT NULL AND archived_at IS NULL;\
> CREATE INDEX idx_crm_deals_primary_quote ON crm.crm_deals (company_id, primary_quote_id) WHERE primary_quote_id IS NOT NULL;\
> \
> ALTER TABLE crm.crm_requests\
> ADD CONSTRAINT fk_crm_requests_conv_lead FOREIGN KEY (converted_lead_id) REFERENCES crm.crm_leads(id) ON DELETE SET NULL,\
> ADD CONSTRAINT fk_crm_requests_conv_deal FOREIGN KEY (converted_deal_id) REFERENCES crm.crm_deals(id) ON DELETE SET NULL;\
> ALTER TABLE crm.crm_leads\
> ADD CONSTRAINT fk_crm_leads_conv_deal FOREIGN KEY (converted_deal_id) REFERENCES crm.crm_deals(id) ON DELETE SET NULL;\
> \
> CREATE TABLE crm.crm_deal_contacts (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> deal_id uuid NOT NULL REFERENCES crm.crm_deals(id) ON DELETE CASCADE,\
> crm_contact_id uuid NOT NULL REFERENCES crm.crm_contacts(id) ON DELETE CASCADE,\
> deal_role varchar(32) NOT NULL DEFAULT 'participant'\
> CHECK (deal_role IN ('decision_maker','economic_buyer','champion','technical_evaluator','blocker','billing','participant')),\
> influence_level smallint NOT NULL DEFAULT 3 CHECK (influence_level BETWEEN 1 AND 5),\
> is_primary boolean NOT NULL DEFAULT false,\
> created_at timestamptz NOT NULL DEFAULT now()\
> );\
> CREATE UNIQUE INDEX uq_crm_deal_contacts_pair ON crm.crm_deal_contacts (company_id, deal_id, crm_contact_id);\
> CREATE UNIQUE INDEX uq_crm_deal_contacts_primary ON crm.crm_deal_contacts (company_id, deal_id) WHERE is_primary = true;\
> CREATE INDEX idx_crm_deal_contacts_by_contact ON crm.crm_deal_contacts (company_id, crm_contact_id);\
> \
> -- ----------------------------------------------------------------------------\
> -- 5. Deal Items, Commerz Quote Links & Immutable Stage History\
> -- ----------------------------------------------------------------------------\
> \
> CREATE TABLE crm.crm_deal_quotes (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> deal_id uuid NOT NULL REFERENCES crm.crm_deals(id) ON DELETE CASCADE,\
> commerz_quote_id uuid NOT NULL, -- Logical ref to commerce.cmz\_\* (0 cross-schema FK)\
> quote_stage varchar(32) NOT NULL\
> CHECK (quote_stage IN ('quote_request','staged_quote','negotiated_quote','accepted','declined','expired','converted')),\
> quote_number varchar(64) NOT NULL,\
> quote_version integer NOT NULL DEFAULT 1,\
> currency char(3) NOT NULL DEFAULT 'RUB',\
> total_minor bigint NOT NULL DEFAULT 0 CHECK (total_minor \>= 0),\
> valid_until timestamptz,\
> is_synced boolean NOT NULL DEFAULT false,\
> last_synced_at timestamptz,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now()\
> );\
> CREATE UNIQUE INDEX uq_crm_deal_quotes_pair ON crm.crm_deal_quotes (company_id, deal_id, commerz_quote_id);\
> CREATE UNIQUE INDEX uq_crm_deal_quotes_synced ON crm.crm_deal_quotes (company_id, deal_id) WHERE is_synced = true;\
> \
> CREATE TABLE crm.crm_deal_items (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> deal_id uuid NOT NULL REFERENCES crm.crm_deals(id) ON DELETE CASCADE,\
> source varchar(16) NOT NULL DEFAULT 'manual'\
> CHECK (source IN ('manual','commerz_quote')),\
> product_ref varchar(128), -- Logical ref e.g. 'cmz:variant:\<uuid\>' or NULL\
> quote_line_id uuid,\
> sku varchar(64),\
> name varchar(255) NOT NULL,\
> unit_code varchar(16) NOT NULL DEFAULT 'pcs',\
> quantity numeric(18,4) NOT NULL CHECK (quantity \> 0),\
> unit_price_minor bigint NOT NULL CHECK (unit_price_minor \>= 0),\
> currency char(3) NOT NULL DEFAULT 'RUB',\
> discount_type varchar(16) NOT NULL DEFAULT 'none'\
> CHECK (discount_type IN ('none','percent','fixed')),\
> discount_bps integer NOT NULL DEFAULT 0 CHECK (discount_bps BETWEEN 0 AND 10000),\
> discount_minor bigint NOT NULL DEFAULT 0 CHECK (discount_minor \>= 0),\
> allocated_doc_disc_minor bigint NOT NULL DEFAULT 0 CHECK (allocated_doc_disc_minor \>= 0),\
> tax_mode varchar(16) NOT NULL DEFAULT 'included'\
> CHECK (tax_mode IN ('included','excluded','none')),\
> tax_rate_code varchar(16) NOT NULL DEFAULT 'vat_22'\
> CHECK (tax_rate_code IN ('vat_22','vat_10','vat_7','vat_5','vat_0','no_vat')),\
> line_net_minor bigint NOT NULL DEFAULT 0 CHECK (line_net_minor \>= 0),\
> line_tax_minor bigint NOT NULL DEFAULT 0 CHECK (line_tax_minor \>= 0),\
> line_total_minor bigint NOT NULL DEFAULT 0 CHECK (line_total_minor \>= 0),\
> sort_order integer NOT NULL DEFAULT 0,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT chk_deal_item_discount CHECK (\
> (discount_type = 'none' AND discount_bps = 0 AND discount_minor = 0) OR\
> (discount_type = 'percent' AND discount_bps BETWEEN 1 AND 10000 AND discount_minor = 0) OR\
> (discount_type = 'fixed' AND discount_bps = 0 AND discount_minor \>= 0)\
> ),\
> CONSTRAINT chk_deal_item_tax_sum CHECK (line_net_minor + line_tax_minor = line_total_minor)\
> );\
> CREATE INDEX idx_crm_deal_items_deal ON crm.crm_deal_items (company_id, deal_id, sort_order);\
> \
> CREATE TABLE crm.crm_stage_history (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> deal_id uuid NOT NULL REFERENCES crm.crm_deals(id) ON DELETE CASCADE,\
> from_pipeline_id uuid REFERENCES crm.crm_pipelines(id) ON DELETE RESTRICT,\
> to_pipeline_id uuid NOT NULL REFERENCES crm.crm_pipelines(id) ON DELETE RESTRICT,\
> from_stage_id uuid REFERENCES crm.crm_stages(id) ON DELETE RESTRICT,\
> to_stage_id uuid NOT NULL REFERENCES crm.crm_stages(id) ON DELETE RESTRICT,\
> transition_kind varchar(24) NOT NULL DEFAULT 'stage_move'\
> CHECK (transition_kind IN ('initial','stage_move','pipeline_transfer','close_won','close_lost','reopen')),\
> visit_seq integer NOT NULL DEFAULT 1 CHECK (visit_seq \>= 1),\
> is_terminal_entry boolean NOT NULL DEFAULT false,\
> entered_at timestamptz NOT NULL DEFAULT now(),\
> exited_at timestamptz,\
> dwell_time_seconds bigint CHECK (dwell_time_seconds IS NULL OR dwell_time_seconds \>= 0),\
> amount_minor_snap bigint NOT NULL DEFAULT 0,\
> currency_snap char(3) NOT NULL DEFAULT 'RUB',\
> win_prob_snap smallint NOT NULL DEFAULT 0,\
> changed_by uuid,\
> reason_text text,\
> CONSTRAINT chk_stage_hist_order CHECK (exited_at IS NULL OR exited_at \>= entered_at)\
> );\
> CREATE UNIQUE INDEX uq_crm_stage_history_open ON crm.crm_stage_history (deal_id) WHERE exited_at IS NULL;\
> CREATE INDEX idx_crm_stage_history_deal ON crm.crm_stage_history (company_id, deal_id, entered_at DESC);\
> CREATE INDEX idx_crm_stage_history_funnel ON crm.crm_stage_history (company_id, to_pipeline_id, to_stage_id, entered_at);\
> \
> -- ----------------------------------------------------------------------------\
> -- 6. Relations, Activities (Bookmark Q29), Duplicates, Merge Audit & Sharing\
> -- ----------------------------------------------------------------------------\
> \
> CREATE TABLE crm.crm_relations (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> source_type varchar(32) NOT NULL,\
> source_id uuid NOT NULL,\
> relation_type varchar(48) NOT NULL,\
> target_type varchar(32) NOT NULL,\
> target_id uuid NOT NULL,\
> metadata jsonb NOT NULL DEFAULT '{}'::jsonb,\
> created_by uuid,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> archived_at timestamptz,\
> CONSTRAINT chk_relations_no_self CHECK (NOT (source_type = target_type AND source_id = target_id))\
> );\
> CREATE UNIQUE INDEX uq_crm_relations_edge\
> ON crm.crm_relations (company_id, source_type, source_id, relation_type, target_type, target_id)\
> WHERE archived_at IS NULL;\
> CREATE INDEX idx_crm_relations_target ON crm.crm_relations (company_id, target_type, target_id) WHERE archived_at IS NULL;\
> \
> CREATE TABLE crm.crm_activities (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> activity_type varchar(16) NOT NULL CHECK (activity_type IN ('call','email','meeting')),\
> status varchar(16) NOT NULL DEFAULT 'planned'\
> CHECK (status IN ('planned','done','canceled','missed')),\
> direction varchar(8) NOT NULL DEFAULT 'out' CHECK (direction IN ('in','out')),\
> subject varchar(255) NOT NULL,\
> description text,\
> owner_id uuid NOT NULL,\
> owner_department_id uuid,\
> scheduled_at timestamptz,\
> due_at timestamptz,\
> completed_at timestamptz,\
> duration_sec integer CHECK (duration_sec IS NULL OR duration_sec \>= 0),\
> is_private boolean NOT NULL DEFAULT false,\
> calendar_event_id uuid, -- Logical ref to Calendar (MeetingPairService, 0 cross-schema FK)\
> email_meta jsonb NOT NULL DEFAULT '{}'::jsonb,\
> call_meta jsonb NOT NULL DEFAULT '{}'::jsonb,\
> created_by uuid,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> archived_at timestamptz\
> );\
> -- Bookmark Q29: Idempotent email ingestion per company\
> CREATE UNIQUE INDEX uq_crm_activities_email_message_id\
> ON crm.crm_activities (company_id, (email_meta -\>\> 'message_id'))\
> WHERE activity_type = 'email' AND email_meta -\>\> 'message_id' IS NOT NULL AND archived_at IS NULL;\
> CREATE INDEX idx_crm_activities_owner_sched\
> ON crm.crm_activities (company_id, owner_id, status, scheduled_at) WHERE archived_at IS NULL;\
> CREATE INDEX idx_crm_activities_calendar\
> ON crm.crm_activities (company_id, calendar_event_id) WHERE calendar_event_id IS NOT NULL;\
> \
> CREATE TABLE crm.crm_activity_targets (\
> company_id uuid NOT NULL,\
> activity_id uuid NOT NULL REFERENCES crm.crm_activities(id) ON DELETE CASCADE,\
> entity_type varchar(24) NOT NULL CHECK (entity_type IN ('company','contact','request','lead','deal')),\
> entity_id uuid NOT NULL,\
> is_primary boolean NOT NULL DEFAULT false,\
> PRIMARY KEY (activity_id, entity_type, entity_id)\
> );\
> CREATE INDEX idx_crm_activity_targets_entity ON crm.crm_activity_targets (company_id, entity_type, entity_id);\
> \
> CREATE TABLE crm.crm_duplicate_candidates (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> entity_type varchar(16) NOT NULL CHECK (entity_type IN ('company','contact')),\
> left_entity_id uuid NOT NULL,\
> right_entity_id uuid NOT NULL,\
> match_score smallint NOT NULL CHECK (match_score BETWEEN 0 AND 100),\
> match_band varchar(16) NOT NULL CHECK (match_band IN ('exact','high_fuzzy','low_fuzzy')),\
> matched_signals jsonb NOT NULL DEFAULT '\[\]'::jsonb,\
> status varchar(16) NOT NULL DEFAULT 'pending'\
> CHECK (status IN ('pending','dismissed','merged')),\
> resolved_by uuid,\
> resolved_at timestamptz,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT chk_dup_canonical_order CHECK (left_entity_id \< right_entity_id),\
> CONSTRAINT uq_dup_pair UNIQUE (company_id, entity_type, left_entity_id, right_entity_id)\
> );\
> CREATE INDEX idx_crm_dup_pending ON crm.crm_duplicate_candidates (company_id, entity_type, match_score DESC) WHERE status = 'pending';\
> \
> CREATE TABLE crm.crm_merge_audit (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> entity_type varchar(16) NOT NULL CHECK (entity_type IN ('company','contact')),\
> survivor_id uuid NOT NULL,\
> victim_id uuid NOT NULL,\
> field_resolution_jsonb jsonb NOT NULL DEFAULT '{}'::jsonb,\
> survivor_before_jsonb jsonb NOT NULL,\
> victim_before_jsonb jsonb NOT NULL,\
> reassigned_refs_jsonb jsonb NOT NULL DEFAULT '{}'::jsonb,\
> merged_by uuid NOT NULL,\
> merged_at timestamptz NOT NULL DEFAULT now()\
> );\
> CREATE INDEX idx_crm_merge_audit_survivor ON crm.crm_merge_audit (company_id, entity_type, survivor_id);\
> \
> CREATE TABLE crm.crm_entity_shares (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> owner_company_id uuid NOT NULL,\
> shared_with_company_id uuid NOT NULL,\
> entity_type varchar(24) NOT NULL CHECK (entity_type IN ('company','contact','deal')),\
> entity_id uuid NOT NULL,\
> access_level varchar(16) NOT NULL DEFAULT 'read' CHECK (access_level IN ('read','collaborate')),\
> granted_by uuid NOT NULL,\
> expires_at timestamptz,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT chk_share_diff_comp CHECK (owner_company_id \<\> shared_with_company_id),\
> CONSTRAINT uq_crm_entity_share UNIQUE (owner_company_id, shared_with_company_id, entity_type, entity_id)\
> );\
> \
> -- ----------------------------------------------------------------------------\
> -- 7. Partition-Ready Polymorphic Timeline (Co-partitioned RANGE occurred_at, NO DEFAULT)\
> -- Single Write Path: TimelineWriter (Safety \#8)\
> -- ----------------------------------------------------------------------------\
> \
> CREATE TABLE crm.crm_timeline (\
> id uuid NOT NULL DEFAULT uuidv7(),\
> occurred_at timestamptz NOT NULL,\
> company_id uuid NOT NULL,\
> entry_type varchar(32) NOT NULL\
> CHECK (entry_type IN (\
> 'note','activity','conversation_message','conversion',\
> 'stage_changed','field_updated','task_event',\
> 'document_event','quote_event','process_event','system'\
> )),\
> visibility_scope varchar(24) NOT NULL DEFAULT 'public_to_record'\
> CHECK (visibility_scope IN ('public_to_record','internal_team','finance_restricted','private_author')),\
> author_id uuid,\
> source_module varchar(32) NOT NULL DEFAULT 'crm',\
> source_event_id varchar(128),\
> source_ref_type varchar(32),\
> source_ref_id uuid,\
> title varchar(255),\
> body text,\
> payload jsonb NOT NULL DEFAULT '{}'::jsonb,\
> is_editable boolean NOT NULL DEFAULT false,\
> edited_at timestamptz,\
> hidden_at timestamptz,\
> hidden_by uuid,\
> hide_reason varchar(255),\
> created_at timestamptz NOT NULL DEFAULT now(),\
> PRIMARY KEY (id, occurred_at)\
> ) PARTITION BY RANGE (occurred_at);\
> \
> CREATE UNIQUE INDEX uq_crm_timeline_idempotency\
> ON crm.crm_timeline (company_id, source_event_id, occurred_at)\
> WHERE source_event_id IS NOT NULL;\
> \
> CREATE TABLE crm.crm_timeline_targets (\
> timeline_id uuid NOT NULL,\
> occurred_at timestamptz NOT NULL,\
> company_id uuid NOT NULL,\
> entity_type varchar(24) NOT NULL CHECK (entity_type IN ('company','contact','request','lead','deal','conversation')),\
> entity_id uuid NOT NULL,\
> visibility_scope varchar(24) NOT NULL DEFAULT 'public_to_record'\
> CHECK (visibility_scope IN ('public_to_record','internal_team','finance_restricted','private_author')),\
> author_id uuid,\
> is_hidden boolean NOT NULL DEFAULT false,\
> is_primary_target boolean NOT NULL DEFAULT false,\
> PRIMARY KEY (company_id, entity_type, entity_id, occurred_at, timeline_id),\
> CONSTRAINT fk_timeline_targets_entry\
> FOREIGN KEY (timeline_id, occurred_at)\
> REFERENCES crm.crm_timeline (id, occurred_at) ON DELETE CASCADE\
> ) PARTITION BY RANGE (occurred_at);\
> \
> -- Covering partial index for keyset pagination & LATERAL roll-up without short-page bugs\
> CREATE INDEX idx_crm_timeline_targets_feed\
> ON crm.crm_timeline_targets (company_id, entity_type, entity_id, occurred_at DESC, timeline_id DESC)\
> INCLUDE (visibility_scope, author_id)\
> WHERE is_hidden = false;\
> \
> -- Partition factory (NO DEFAULT partition -\> DETACH PARTITION CONCURRENTLY ready; enables RLS on child partitions too)\
> CREATE OR REPLACE FUNCTION crm.ensure_timeline_partition(p_month date)\
> RETURNS void\
> LANGUAGE plpgsql\
> AS \$\$\
> DECLARE\
> v_start timestamptz := date_trunc('month', p_month)::timestamptz;\
> v_end timestamptz := (date_trunc('month', p_month) + INTERVAL '1 month')::timestamptz;\
> v_suffix text := to_char(v_start, '"y"YYYY"m"MM');\
> v_tl text := 'crm_timeline\_' \|\| v_suffix;\
> v_tt text := 'crm_timeline_targets\_' \|\| v_suffix;\
> BEGIN\
> EXECUTE format(\
> 'CREATE TABLE IF NOT EXISTS crm.%I PARTITION OF crm.crm_timeline FOR VALUES FROM (%L) TO (%L)',\
> v_tl, v_start, v_end\
> );\
> EXECUTE format(\
> 'CREATE TABLE IF NOT EXISTS crm.%I PARTITION OF crm.crm_timeline_targets FOR VALUES FROM (%L) TO (%L)',\
> v_tt, v_start, v_end\
> );\
> -- Enforce RLS on child partitions directly as defense-in-depth\
> EXECUTE format('ALTER TABLE crm.%I ENABLE ROW LEVEL SECURITY', v_tl);\
> EXECUTE format('ALTER TABLE crm.%I FORCE ROW LEVEL SECURITY', v_tl);\
> EXECUTE format('ALTER TABLE crm.%I ENABLE ROW LEVEL SECURITY', v_tt);\
> EXECUTE format('ALTER TABLE crm.%I FORCE ROW LEVEL SECURITY', v_tt);\
> \
> IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE schemaname = 'crm' AND tablename = v_tl AND policyname = 'rls_strict_isolation') THEN\
> EXECUTE format(\
> 'CREATE POLICY rls_strict_isolation ON crm.%I FOR ALL TO crm_core_runtime ' \|\|\
> 'USING ((SELECT crm.rls_company_mode()) IN (''holding_all'',''system'') OR company_id = (SELECT crm.rls_company_id())) ' \|\|\
> 'WITH CHECK ((SELECT crm.rls_company_mode()) IN (''holding_all'',''system'') OR company_id = (SELECT crm.rls_company_id()))',\
> v_tl\
> );\
> END IF;\
> IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE schemaname = 'crm' AND tablename = v_tt AND policyname = 'rls_strict_isolation') THEN\
> EXECUTE format(\
> 'CREATE POLICY rls_strict_isolation ON crm.%I FOR ALL TO crm_core_runtime ' \|\|\
> 'USING ((SELECT crm.rls_company_mode()) IN (''holding_all'',''system'') OR company_id = (SELECT crm.rls_company_id())) ' \|\|\
> 'WITH CHECK ((SELECT crm.rls_company_mode()) IN (''holding_all'',''system'') OR company_id = (SELECT crm.rls_company_id()))',\
> v_tt\
> );\
> END IF;\
> END;\
> \$\$;\
> \
> SELECT crm.ensure_timeline_partition(DATE '2026-11-01');\
> SELECT crm.ensure_timeline_partition(DATE '2026-12-01');\
> SELECT crm.ensure_timeline_partition(DATE '2027-01-01');\
> \
> -- ----------------------------------------------------------------------------\
> -- 8. Analytics Marts, Rotten Queue, Forecast Snapshots & Account Health\
> -- ----------------------------------------------------------------------------\
> \
> CREATE TABLE crm.crm_activity_rollups (\
> company_id uuid NOT NULL,\
> entity_type varchar(24) NOT NULL CHECK (entity_type IN ('company','contact','request','lead','deal')),\
> entity_id uuid NOT NULL,\
> total_activities integer NOT NULL DEFAULT 0,\
> open_activities integer NOT NULL DEFAULT 0,\
> overdue_activities integer NOT NULL DEFAULT 0,\
> last_activity_at timestamptz,\
> next_activity_at timestamptz,\
> last_inbound_at timestamptz,\
> last_outbound_at timestamptz,\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> PRIMARY KEY (company_id, entity_type, entity_id)\
> );\
> \
> CREATE TABLE crm.crm_deal_metrics_daily (\
> company_id uuid NOT NULL,\
> metric_date date NOT NULL,\
> pipeline_id uuid NOT NULL,\
> source_id uuid NOT NULL DEFAULT '00000000-0000-0000-0000-000000000000',\
> base_currency char(3) NOT NULL DEFAULT 'RUB',\
> deals_created integer NOT NULL DEFAULT 0,\
> deals_won integer NOT NULL DEFAULT 0,\
> deals_lost integer NOT NULL DEFAULT 0,\
> won_amount_base_minor bigint NOT NULL DEFAULT 0,\
> lost_amount_base_minor bigint NOT NULL DEFAULT 0,\
> avg_cycle_seconds bigint NOT NULL DEFAULT 0,\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> PRIMARY KEY (company_id, metric_date, pipeline_id, source_id)\
> );\
> CREATE INDEX idx_crm_deal_metrics_brin ON crm.crm_deal_metrics_daily USING brin (metric_date);\
> \
> CREATE TABLE crm.crm_owner_pipeline_daily (\
> company_id uuid NOT NULL,\
> metric_date date NOT NULL,\
> pipeline_id uuid NOT NULL,\
> stage_id uuid NOT NULL,\
> owner_id uuid NOT NULL,\
> base_currency char(3) NOT NULL DEFAULT 'RUB',\
> open_count integer NOT NULL DEFAULT 0,\
> open_amount_base_minor bigint NOT NULL DEFAULT 0,\
> weighted_base_minor bigint NOT NULL DEFAULT 0,\
> avg_dwell_seconds bigint NOT NULL DEFAULT 0,\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> PRIMARY KEY (company_id, metric_date, pipeline_id, stage_id, owner_id)\
> );\
> \
> CREATE TABLE crm.crm_conversion_funnel_daily (\
> company_id uuid NOT NULL,\
> metric_date date NOT NULL,\
> pipeline_id uuid NOT NULL,\
> flow_mode varchar(16) NOT NULL CHECK (flow_mode IN ('direct','via_lead')),\
> stage_id uuid NOT NULL,\
> entered_count integer NOT NULL DEFAULT 0,\
> advanced_count integer NOT NULL DEFAULT 0,\
> dropped_count integer NOT NULL DEFAULT 0,\
> median_dwell_sec bigint NOT NULL DEFAULT 0,\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> PRIMARY KEY (company_id, metric_date, pipeline_id, flow_mode, stage_id)\
> );\
> \
> CREATE TABLE crm.crm_rotten_queue (\
> company_id uuid NOT NULL,\
> deal_id uuid NOT NULL REFERENCES crm.crm_deals(id) ON DELETE CASCADE,\
> pipeline_id uuid NOT NULL,\
> stage_id uuid NOT NULL,\
> owner_id uuid NOT NULL,\
> owner_department_id uuid,\
> rotten_since timestamptz NOT NULL,\
> severity varchar(16) NOT NULL DEFAULT 'warning' CHECK (severity IN ('warning','critical')),\
> reason_code varchar(32) NOT NULL CHECK (reason_code IN ('stage_dwell','no_activity','combined')),\
> overdue_hours integer NOT NULL DEFAULT 0 CHECK (overdue_hours \>= 0),\
> snoozed_until timestamptz,\
> detected_at timestamptz NOT NULL DEFAULT now(),\
> PRIMARY KEY (company_id, deal_id)\
> );\
> CREATE INDEX idx_crm_rotten_owner ON crm.crm_rotten_queue (company_id, owner_id, rotten_since ASC);\
> CREATE INDEX idx_crm_rotten_dept ON crm.crm_rotten_queue (company_id, owner_department_id, rotten_since ASC);\
> \
> CREATE TABLE crm.crm_forecast_rollup (\
> company_id uuid NOT NULL,\
> snapshot_date date NOT NULL,\
> period_type varchar(16) NOT NULL CHECK (period_type IN ('month','quarter')),\
> period_start date NOT NULL,\
> pipeline_id uuid NOT NULL,\
> owner_id uuid NOT NULL,\
> forecast_category varchar(16) NOT NULL\
> CHECK (forecast_category IN ('pipeline','best_case','commit','omitted','closed_won')),\
> base_currency char(3) NOT NULL DEFAULT 'RUB',\
> deal_count integer NOT NULL DEFAULT 0,\
> unweighted_base_minor bigint NOT NULL DEFAULT 0,\
> weighted_base_minor bigint NOT NULL DEFAULT 0,\
> is_final_eod boolean NOT NULL DEFAULT false,\
> computed_at timestamptz NOT NULL DEFAULT now(),\
> PRIMARY KEY (company_id, snapshot_date, period_type, period_start, pipeline_id, owner_id, forecast_category)\
> );\
> \
> CREATE TABLE crm.crm_health_overrides (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> crm_company_id uuid NOT NULL REFERENCES crm.crm_companies(id) ON DELETE CASCADE,\
> override_score smallint NOT NULL CHECK (override_score BETWEEN 0 AND 100),\
> override_band varchar(16) NOT NULL CHECK (override_band IN ('healthy','watch','at_risk')),\
> reason text NOT NULL,\
> author_id uuid NOT NULL,\
> expires_at timestamptz NOT NULL,\
> revoked_at timestamptz,\
> revoked_by uuid,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT chk_health_override_ttl CHECK (expires_at \> created_at AND expires_at \<= created_at + INTERVAL '90 days')\
> );\
> CREATE INDEX idx_crm_health_overrides_active\
> ON crm.crm_health_overrides (company_id, crm_company_id, expires_at DESC) WHERE revoked_at IS NULL;\
> \
> CREATE TABLE crm.crm_account_health (\
> company_id uuid NOT NULL,\
> crm_company_id uuid NOT NULL REFERENCES crm.crm_companies(id) ON DELETE CASCADE,\
> computed_score smallint NOT NULL CHECK (computed_score BETWEEN 0 AND 100),\
> engagement_score smallint NOT NULL CHECK (engagement_score BETWEEN 0 AND 100),\
> pipeline_velocity_score smallint NOT NULL CHECK (pipeline_velocity_score BETWEEN 0 AND 100),\
> service_friction_score smallint NOT NULL CHECK (service_friction_score BETWEEN 0 AND 100),\
> commercial_payment_score smallint CHECK (commercial_payment_score IS NULL OR commercial_payment_score BETWEEN 0 AND 100),\
> effective_score smallint NOT NULL CHECK (effective_score BETWEEN 0 AND 100),\
> effective_band varchar(16) NOT NULL CHECK (effective_band IN ('healthy','watch','at_risk')),\
> active_override_id uuid REFERENCES crm.crm_health_overrides(id) ON DELETE SET NULL,\
> factors_jsonb jsonb NOT NULL DEFAULT '{}'::jsonb,\
> computed_at timestamptz NOT NULL DEFAULT now(),\
> PRIMARY KEY (company_id, crm_company_id)\
> );\
> \
> -- ----------------------------------------------------------------------------\
> -- 9. PostgreSQL 19 ENABLE + FORCE ROW LEVEL SECURITY (InitPlan Optimized)\
> -- Split SELECT vs WRITE policies for shared account-wide template tables\
> -- ----------------------------------------------------------------------------\
> \
> -- A. Strict company-scoped tables (company_id NOT NULL)\
> DO \$\$\
> DECLARE\
> v_tbl text;\
> v_strict_tables text\[\] := ARRAY\[\
> 'crm_settings','crm_idempotency_keys','crm_quota_counters',\
> 'crm_contacts','crm_contact_company','crm_contact_channels',\
> 'crm_conversations','crm_routing_cursors','crm_requests','crm_leads',\
> 'crm_deals','crm_deal_contacts','crm_deal_quotes','crm_deal_items',\
> 'crm_stage_history','crm_relations','crm_activities','crm_activity_targets',\
> 'crm_duplicate_candidates','crm_merge_audit',\
> 'crm_timeline','crm_timeline_targets',\
> 'crm_activity_rollups','crm_deal_metrics_daily','crm_owner_pipeline_daily',\
> 'crm_conversion_funnel_daily','crm_rotten_queue','crm_forecast_rollup',\
> 'crm_account_health','crm_health_overrides'\
> \];\
> BEGIN\
> FOREACH v_tbl IN ARRAY v_strict_tables LOOP\
> EXECUTE format('ALTER TABLE crm.%I ENABLE ROW LEVEL SECURITY', v_tbl);\
> EXECUTE format('ALTER TABLE crm.%I FORCE ROW LEVEL SECURITY', v_tbl);\
> EXECUTE format(\
> 'CREATE POLICY rls_strict_isolation ON crm.%I FOR ALL TO crm_core_runtime ' \|\|\
> 'USING ((SELECT crm.rls_company_mode()) IN (''holding_all'',''system'') OR company_id = (SELECT crm.rls_company_id())) ' \|\|\
> 'WITH CHECK ((SELECT crm.rls_company_mode()) IN (''holding_all'',''system'') OR company_id = (SELECT crm.rls_company_id()))',\
> v_tbl\
> );\
> END LOOP;\
> END;\
> \$\$;\
> \
> -- B. Hybrid tables allowing account-wide shared rows (company_id IS NULL):\
> -- Scoped mode can SELECT company_id IS NULL, but CANNOT mutate company_id IS NULL\
> DO \$\$\
> DECLARE\
> v_tbl text;\
> v_template_tables text\[\] := ARRAY\[\
> 'crm_work_calendars','crm_sources','crm_lost_reasons',\
> 'crm_pipelines','crm_stages',\
> 'crm_companies','crm_company_requisites','crm_company_bank_accounts'\
> \];\
> BEGIN\
> FOREACH v_tbl IN ARRAY v_template_tables LOOP\
> EXECUTE format('ALTER TABLE crm.%I ENABLE ROW LEVEL SECURITY', v_tbl);\
> EXECUTE format('ALTER TABLE crm.%I FORCE ROW LEVEL SECURITY', v_tbl);\
> \
> EXECUTE format(\
> 'CREATE POLICY rls_template_select ON crm.%I FOR SELECT TO crm_core_runtime ' \|\|\
> 'USING ((SELECT crm.rls_company_mode()) IN (''holding_all'',''system'') OR company_id IS NULL OR company_id = (SELECT crm.rls_company_id()))',\
> v_tbl\
> );\
> EXECUTE format(\
> 'CREATE POLICY rls_template_insert ON crm.%I FOR INSERT TO crm_core_runtime ' \|\|\
> 'WITH CHECK ((SELECT crm.rls_company_mode()) IN (''holding_all'',''system'') OR (company_id IS NOT NULL AND company_id = (SELECT crm.rls_company_id())))',\
> v_tbl\
> );\
> EXECUTE format(\
> 'CREATE POLICY rls_template_update ON crm.%I FOR UPDATE TO crm_core_runtime ' \|\|\
> 'USING ((SELECT crm.rls_company_mode()) IN (''holding_all'',''system'') OR (company_id IS NOT NULL AND company_id = (SELECT crm.rls_company_id()))) ' \|\|\
> 'WITH CHECK ((SELECT crm.rls_company_mode()) IN (''holding_all'',''system'') OR (company_id IS NOT NULL AND company_id = (SELECT crm.rls_company_id())))',\
> v_tbl\
> );\
> EXECUTE format(\
> 'CREATE POLICY rls_template_delete ON crm.%I FOR DELETE TO crm_core_runtime ' \|\|\
> 'USING ((SELECT crm.rls_company_mode()) IN (''holding_all'',''system'') OR (company_id IS NOT NULL AND company_id = (SELECT crm.rls_company_id())))',\
> v_tbl\
> );\
> END LOOP;\
> END;\
> \$\$;\
> \
> -- C. Cross-company share registry RLS\
> ALTER TABLE crm.crm_entity_shares ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE crm.crm_entity_shares FORCE ROW LEVEL SECURITY;\
> CREATE POLICY rls_shares_select ON crm.crm_entity_shares FOR SELECT TO crm_core_runtime\
> USING ((SELECT crm.rls_company_mode()) IN ('holding_all','system')\
> OR owner_company_id = (SELECT crm.rls_company_id())\
> OR shared_with_company_id = (SELECT crm.rls_company_id()));\
> CREATE POLICY rls_shares_write ON crm.crm_entity_shares FOR ALL TO crm_core_runtime\
> USING ((SELECT crm.rls_company_mode()) IN ('holding_all','system')\
> OR owner_company_id = (SELECT crm.rls_company_id()))\
> WITH CHECK ((SELECT crm.rls_company_mode()) IN ('holding_all','system')\
> OR owner_company_id = (SELECT crm.rls_company_id()));\
> \
> -- Least-privilege runtime grants\
> GRANT USAGE ON SCHEMA crm TO crm_core_runtime;\
> GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA crm TO crm_core_runtime;\
> GRANT EXECUTE ON FUNCTION crm.advisory_key(text, text), crm.rls_company_id(), crm.rls_company_mode() TO crm_core_runtime;

### 11.2 Mermaid-диаграммы (ERD, FSM, Sequence)

#### A. Полная erDiagram схемы crm и логические мосты к соседним модулям

> Фрагмент кода
>
> erDiagram\
> crm_pipelines \|\|--o{ crm_stages : "contains"\
> crm_pipelines \|\|--o{ crm_requests : "routes"\
> crm_pipelines \|\|--o{ crm_leads : "routes"\
> crm_pipelines \|\|--o{ crm_deals : "routes"\
> crm_stages \|\|--o{ crm_stage_history : "recorded_in"\
> \
> crm_companies \|\|--o{ crm_companies : "parent_holding"\
> crm_companies \|\|--o{ crm_company_requisites : "has_requisites"\
> crm_company_requisites \|\|--o{ crm_company_bank_accounts : "has_banks"\
> crm_companies \|\|--o{ crm_contact_company : "m2m_contacts"\
> crm_contacts \|\|--o{ crm_contact_company : "m2m_companies"\
> crm_contacts \|\|--o{ crm_contact_channels : "omnichannel_keys"\
> crm_companies \|\|--o{ crm_contact_channels : "company_channels"\
> \
> crm_conversations \|\|--o{ crm_requests : "spawns_0_to_N"\
> crm_requests \|\|--o\| crm_leads : "converts_when_lead_mode"\
> crm_requests \|\|--o\| crm_deals : "converts_direct"\
> crm_leads \|\|--o\| crm_deals : "converts_to_deal"\
> \
> crm_companies \|\|--o{ crm_deals : "buyer_company"\
> crm_deals \|\|--o{ crm_deal_contacts : "buying_committee"\
> crm_contacts \|\|--o{ crm_deal_contacts : "participates"\
> crm_deals \|\|--o{ crm_deal_items : "line_items"\
> crm_deals \|\|--o{ crm_deal_quotes : "quote_versions_1_to_N"\
> crm_deals \|\|--o{ crm_stage_history : "dwell_audit"\
> crm_deals \|\|--o\| crm_rotten_queue : "rotten_alert"\
> \
> crm_activities \|\|--o{ crm_activity_targets : "targets"\
> crm_timeline \|\|--o{ crm_timeline_targets : "copartitioned_fanout"\
> crm_companies \|\|--o\| crm_account_health : "health_score"\
> crm_companies \|\|--o{ crm_health_overrides : "manual_overrides"\
> \
> crm_deal_quotes }o..\|\| EXT_COMMERZ_B2B_QUOTES : "logical_ref_0_FK"\
> crm_deal_items }o..o\| EXT_COMMERZ_CATALOG : "product_ref_0_FK"\
> crm_activities }o..o\| EXT_CALENDAR_EVENTS : "MeetingPairService_0_FK"\
> crm_conversations }o..o\| EXT_CHATOM_CHANNELS : "chatom_channel_id_0_FK"\
> crm_deals }o..o{ EXT_VAULTER_DRIVE : "profile_crm_entity_0_FK"\
> crm_deals }o..o{ EXT_TASKS_AND_PROCS : "Contracts_and_Outbox_0_FK"\
> \
> crm_pipelines {\
> uuid id PK\
> uuid company_id\
> varchar entity_type\
> varchar transition_mode\
> }\
> crm_stages {\
> uuid id PK\
> uuid company_id\
> uuid pipeline_id FK\
> varchar semantics\
> smallint win_probability\
> jsonb gate_config\
> }\
> crm_companies {\
> uuid id PK\
> uuid company_id\
> varchar inn\
> varchar kpp\
> varchar ogrn\
> uuid owner_department_id\
> }\
> crm_company_requisites {\
> uuid id PK\
> uuid crm_company_id FK\
> varchar tax_regime\
> varchar edo_participant_id\
> boolean is_primary\
> }\
> crm_contacts {\
> uuid id PK\
> uuid company_id\
> varchar full_name\
> uuid owner_department_id\
> uuid merged_into_id\
> }\
> crm_contact_channels {\
> uuid id PK\
> uuid company_id\
> varchar channel_type\
> varchar normalized_value\
> }\
> crm_conversations {\
> uuid id PK\
> uuid company_id\
> varchar status\
> varchar match_confidence\
> uuid chatom_channel_id\
> }\
> crm_requests {\
> uuid id PK\
> uuid company_id\
> varchar status\
> uuid conversation_id FK\
> timestamptz sla_first_response_due_at\
> }\
> crm_leads {\
> uuid id PK\
> uuid company_id\
> varchar status\
> uuid source_request_id FK\
> }\
> crm_deals {\
> uuid id PK\
> uuid company_id\
> varchar status\
> varchar amount_mode\
> bigint amount_minor\
> char currency\
> boolean fx_snapshot_locked\
> uuid primary_quote_id\
> }\
> crm_deal_items {\
> uuid id PK\
> uuid deal_id FK\
> varchar product_ref\
> varchar tax_rate_code\
> bigint line_total_minor\
> }\
> crm_timeline {\
> uuid id PK\
> timestamptz occurred_at PK\
> uuid company_id\
> varchar entry_type\
> varchar visibility_scope\
> }\
> crm_timeline_targets {\
> uuid company_id PK\
> varchar entity_type PK\
> uuid entity_id PK\
> timestamptz occurred_at PK\
> uuid timeline_id PK\
> }

#### B. Конечные автоматы (stateDiagram-v2: crm_requests, crm_leads, crm_deals, crm_conversations)

> Фрагмент кода
>
> stateDiagram-v2\
> state "crm_requests (Intake Funnel)" as REQ {\
> \[\*\] --\> req_new : "Ingest + Dedupe Hints + SLA Wakeup"\
> req_new --\> req_triage : "First reply / Take in work"\
> req_new --\> req_spam : "Mark spam"\
> req_new --\> req_rejected : "Reject (reason)"\
> req_triage --\> req_qualified : "Qualified"\
> req_triage --\> req_converted : "Fast Convert (lead_mode)"\
> req_triage --\> req_rejected : "Reject (reason)"\
> req_triage --\> req_spam : "Mark spam"\
> req_qualified --\> req_triage : "Return to triage"\
> req_qualified --\> req_converted : "ConvertRequest Tx1"\
> req_qualified --\> req_rejected : "Reject (reason)"\
> req_rejected --\> req_triage : "Reopen (reason)"\
> req_spam --\> req_triage : "Admin unmark_spam"\
> req_converted --\> \[\*\]\
> }\
> \
> state "crm_leads (crm.lead_mode = true)" as LEAD {\
> \[\*\] --\> lead_open : "From Request or Manual"\
> lead_open --\> lead_open : "Stage Move (StageTransitioner)"\
> lead_open --\> lead_converted : "ConvertLead Tx1 (Deal+Client)"\
> lead_open --\> lead_junk : "Mark Junk (reason)"\
> lead_junk --\> lead_open : "Reopen (if lead_mode=true)"\
> lead_converted --\> \[\*\]\
> }
>
> Фрагмент кода
>
> stateDiagram-v2\
> state "crm_deals (Stage Gates & Reopen)" as DEAL {\
> \[\*\] --\> deal_open : "Initial Open Stage + StageHistory"\
> deal_open --\> deal_pending_gate : "DynamicProcesses Blocking Gate"\
> deal_pending_gate --\> deal_open : "Approval Approved (Auto-Advance) or Rejected"\
> deal_open --\> deal_open : "Stage Move / Pipeline Transfer (Gates Pass)"\
> deal_open --\> deal_won : "Close Won (Gates Pass + Lock FX Snapshot)"\
> deal_open --\> deal_lost : "Close Lost (lost_reason_id + Lock FX)"\
> deal_won --\> deal_open : "Reopen (crm.deal.reopen & commerz_order_id IS NULL)"\
> deal_lost --\> deal_open : "Reopen (crm.deal.reopen & reopen_reason)"\
> }\
> \
> state "crm_conversations (Omnichannel Inbox)" as CONV {\
> \[\*\] --\> conv_unassigned : "Inbound (exact/none match)"\
> \[\*\] --\> conv_pending : "Inbound (fuzzy H3 collision)"\
> conv_pending --\> conv_assigned : "Operator Picks Contact"\
> conv_pending --\> conv_spam : "Spam"\
> conv_unassigned --\> conv_assigned : "Claim (SKIP LOCKED / Router)"\
> conv_unassigned --\> conv_closed : "Auto-close"\
> conv_unassigned --\> conv_spam : "Spam"\
> conv_assigned --\> conv_unassigned : "Return to Queue"\
> conv_assigned --\> conv_linked : "Convert / Link Request or Deal"\
> conv_assigned --\> conv_closed : "Resolve Thread"\
> conv_linked --\> conv_closed : "Resolve Thread"\
> conv_closed --\> conv_assigned : "Inbound within reopen_window (active owner)"\
> conv_closed --\> conv_unassigned : "Inbound within reopen_window (no owner)"\
> conv_closed --\> \[\*\] : "Inbound after reopen_window → New Thread Epoch"\
> }

#### C. sequenceDiagram: Атомарная конвертация Request → Deal + Client + TimelineWriter + Commerz Quote Sync

> Фрагмент кода
>
> sequenceDiagram\
> autonumber\
> actor Rep as "Sales Rep / MCP Agent"\
> participant API as "Crm Presentation (HTTP/Wire)"\
> participant Auth as "AzGuard + ScopeCompiler (Tx0)"\
> participant App as "RequestConversionService"\
> participant PG as "PostgreSQL 19 (Tenant DB: crm)"\
> participant TW as "TimelineWriter (Safety \#8)"\
> participant Out as "OutboxWriter (Same TX)"\
> participant Bus as "FencedConsumer Workers"\
> participant Cmz as "TenantCommerce (Commerz B2bQuotes)"\
> \
> Rep-\>\>API: "POST /api/v1/crm/requests/{id}/convert (Idempotency-Key)"\
> Note over API,Auth: "Tx0 prepare() — STRICTLY BEFORE DB::transaction()"\
> API-\>\>Auth: "Authorize(active_role_id, request.edit + deal.create + company/contact)"\
> Auth--\>\>API: "Granted + Visibility Predicate + EntitlementSnapshot(deals.max)"\
> API-\>\>App: "ConvertCommand(JCS input_hash, targetOwnerDeptId)"\
> \
> Note over App,Out: "Tx1 TenantSqlTransaction — ZERO Network/File I/O (I-4)"\
> App-\>\>PG: "SET LOCAL flexcrm.company_id / company_mode / actor_id"\
> App-\>\>PG: "SELECT pg_try_advisory_xact_lock(advisory_key('convert_request', reqId))"\
> alt Lock Held by Another Worker\
> PG--\>\>App: "false"\
> App--\>\>Rep: "409 Conflict (urn:flexcrm:problem:command-in-progress)"\
> else Lock Acquired\
> App-\>\>PG: "Check crm_idempotency_keys (replay or hash mismatch)"\
> App-\>\>PG: "SELECT \* FROM crm_requests WHERE id=\$id FOR UPDATE"\
> App-\>\>PG: "ON CONFLICT DO SELECT FOR UPDATE crm_quota_counters & Verify deals.max"\
> App-\>\>PG: "Create/Attach crm_companies + crm_contacts + ON CONFLICT DO SELECT crm_contact_company"\
> App-\>\>PG: "INSERT crm_deals + crm_stage_history + crm_deal_contacts"\
> App-\>\>PG: "StateMachine::fire(request → converted) \[Safety \#2\]"\
> App-\>\>TW: "appendConversionEntry() + fanOutTargets(\<=200)"\
> TW-\>\>PG: "INSERT crm_timeline + crm_timeline_targets"\
> App-\>\>Out: "Write Outbox: crm.request.converted, crm.deal.created, handoff jobs"\
> App-\>\>PG: "INSERT crm_idempotency_keys + COMMIT"\
> PG--\>\>App: "Committed"\
> App--\>\>Rep: "201 Created (deal, company, contact)"\
> end\
> \
> Note over Out,Cmz: "Tx2 Async Outbox Fan-Out & Unidirectional Commerz Quote Sync"\
> Out-\>\>Bus: "Deliver crm.request.converted / crm.deal.created"\
> Bus--\>\>Bus: "Tasks copy, Vaulter Drive crm_entity, Chatom channel link, WakeupDriver rotten timer"\
> Rep-\>\>Cmz: "Create/Negotiate B2bQuote & Set Primary Synced"\
> Cmz-\>\>API: "Crm QuoteSyncPort::attachSyncedQuoteItems() (via Contracts/)"\
> API-\>\>PG: "Lock crm_deals FOR UPDATE → Mirror crm_deal_items → Recalc VAT 2026 & FX"\
> PG--\>\>Cmz: "Synced (amount_mode='synced_quote', 0 cross-schema FK)"

### 11.3 Матрица конкурентности и граничных случаев

| **Сценарий конкурентности / Edge Case** | **Механизм сериализации в PG 19** | **Поведение при конфликте и код RFC 9457** | **Инвариант сохранности** |
|----|----|----|----|
| **1. Двойная конвертация одной заявки** (два менеджера или ретрай сети) | pg_try_advisory_xact_lock(crm.advisory_key('convert_request', req_id)) + crm_idempotency_keys (JCS input_hash) + SELECT ... FOR UPDATE на crm_requests. | Параллельный поток без лока: 409 urn:flexcrm:problem:command-in-progress (retryable: true). Повтор с тем же ключом + input_hash после коммита: 200 OK replay. Повтор с новым ключом после коммита: 409 urn:flexcrm:problem:already-converted. | Ровно 1 сделка/лид на заявку; 0 дублей контрагентов и таймлайна. |
| **2. Одновременная смена стадии и пересчёт crm_deal_items / Quote Sync** | **Единый корень блокировки:** любая мутация сделки (stage, items, quote_sync) первой захватывает SELECT ... FROM crm.crm_deals WHERE id = \$deal_id FOR UPDATE и сверяет version. | Расхождение If-Match / version: 412 / 409 urn:flexcrm:problem:stale-version. Попытка правки позиций после закрытия в won (fx_snapshot_locked=true): 409 urn:flexcrm:problem:deal-locked. | 0 deadlock; amount_minor строго согласован с crm_deal_items и гейтом перехода. |
| **3. Смена crm.lead_mode на живых данных (true ↔ false)** | pg_try_advisory_xact_lock(crm.advisory_key('lead_mode_switch', company_id)) + состояние lead_mode_transition_state в crm_settings. | Параллельный вызов: 409 urn:flexcrm:problem:lead-mode-transition-in-progress. При graceful_drain (true→false) новые лиды дают 409 lead-mode-disabled, но открытые лиды доживают до convert/junk. | 0 потерянных открытых лидов, 0 мусорных авто-сделок, непрерывность crm_conversion_funnel_daily. |
| **4. Одновременное взятие диалога crm_conversations двумя операторами** | Очередь (claim-next): SELECT ... FOR UPDATE SKIP LOCKED LIMIT 1<sup>126</sup>. Прямое взятие (claim/{id}): UPDATE ... WHERE status IN ('unassigned','pending_review') AND version = \$v RETURNING \*. | В claim-next второй оператор берёт следующий свободный диалог (или 204). В прямом claim проигравший получает 409 urn:flexcrm:problem:conversation-already-claimed. | 0 двойных назначений и 0 lock-convoy на очереди инбокса. |
| **5. Удаление/архивация crm_companies с активными сделками** | SELECT ... FROM crm.crm_companies WHERE id = \$id FOR UPDATE + EXISTS (SELECT 1 FROM crm.crm_deals WHERE company_id = \$c AND crm_company_id = \$id AND status = 'open' AND archived_at IS NULL). | При наличии открытых сделок: 409 urn:flexcrm:problem:company-has-active-deals (с open_deals_count). Архивация возможна после закрытия/перепривязки сделок либо с флагом detach_open_deals: true (crm.company.archive_with_deals). | Нулевые «осиротевшие» активные B2B-сделки без контрагента и реквизитов. |
| **6. Гонка, откат и ретрай квоты Class C (crm.deals.max)** | PG 19 INSERT INTO crm.crm_quota_counters ... ON CONFLICT DO SELECT FOR UPDATE (useReadPdo: false)<sup>97</sup> + проверка active_count + 1 \<= CoverageDecision::\$limitMinor → UPDATE active_count = active_count + 1 в той же ACID-транзакции. | Превышение: ROLLBACK и 403 urn:flexcrm:problem:entitlement-limit-exceeded. Откат транзакции на следующем шаге автоматически откатывает инкремент счётчика. Сверка WakeupDriver устраняет дрейф после архивации. | Строгий лимит под пиковой нагрузкой без утечек квоты и без COUNT(\*) на 500k строках. |

### 11.4 Каталог Boundary-Free MCP-инструментов (crm.\*)

Все инструменты регистрируются в \[Existing SPI\] CanonicalToolRegistry (knowkit/mcp-bridge, StatelessMcpServer) со строго **boundary-free** входными JSON Schema: поля tenantId, companyId, actorId, activeRoleId и grants отсутствуют в схеме и инжектируются сервером из аутентифицированного контекста. Супер-право ai.\* запрещено — каждый инструмент проверяет доменную capability в AzGuard (Tx0). Критические мутации защищены 2-фазным HITL \[Existing SPI\] ConfirmationGate (AgenTools, TTL 5 мин, at1: RFC 8785 JCS dedupe 24 ч). Для соблюдения 152-ФЗ (Приказ РКН № 140 / Постановление № 1154<sup>15</sup>) ПДн псевдонимизируются локальным PII Gateway с таблицей ai_pii_map в БД аккаунта отдельно от промптов LLM. Аннотации MCP (readOnlyHint, destructiveHint, idempotentHint, openWorldHint)<sup>19</sup> носят исключительно информационный характер для хоста.

| **MCP-инструмент** | **Wire RPC / Внутренний вызов** | **Read / Mutate + MCP Hints** | **HITL ConfirmationGate (TTL 5 мин)** | **Требуемая AzGuard capability** | **JCS-идемпотентность (at1:)** | **Поля, маскируемые 152-ФЗ PII Gateway (ai_pii_map)** |
|----|----|----|----|----|----|----|
| crm.search_entities | crm-core.crm.search_entities | Read (readOnlyHint: true, idempotentHint: true) | Нет | crm.{entity}.view | Не требуется | full_name, primary_phone, primary_email, signer_full_name (ФИО ИП) |
| crm.get_entity_summary | crm-core.crm.get_entity_summary | Read (readOnlyHint: true, idempotentHint: true) | Нет | crm.{entity}.view | Не требуется | full_name, channels\[\].raw_value, legal_address, signer_full_name, requester_phone/email |
| crm.get_timeline | crm-core.crm.get_timeline | Read (readOnlyHint: true, idempotentHint: true) | Нет | crm.{entity}.view (+ visibility_scope) | Не требуется | ПДн внутри body, email_meta.{from,to}, call_meta.phone_e164 |
| crm.check_duplicates | crm-core.crm.check_duplicates | Read (readOnlyHint: true, idempotentHint: true) | Нет | crm.{company\|contact}.view | Не требуется | Входные и возвращаемые full_name, phone, email; restricted кандидаты не раскрываются |
| crm.get_analytics | crm-core.crm.get_analytics | Read (readOnlyHint: true, idempotentHint: true) | Нет | crm.deal.view (+ entitlement для health) | Не требуется | owner_name (при политике маскировки ФИО сотрудников) |
| crm.create_request | crm-core.crm.create_request | Mutate (destructiveHint: false, idempotentHint: true) | Нет (создание черновика/триажа) | crm.request.create | Обязательно (at1: JCS 24ч) | requester_name, requester_phone_raw, requester_email_raw, description |
| crm.append_timeline_note | crm-core.crm.append_timeline_entry | Mutate (destructiveHint: false, idempotentHint: true) | Нет (добавление заметки) | crm.{entity}.edit | Обязательно (at1: + source_event_id) | ПДн внутри body заметки |
| crm.create_activity | crm-core.crm.create_activity | Mutate (destructiveHint: false, idempotentHint: true) | Да, если activity_type = 'meeting' с внешними участниками | crm.{entity}.edit (+ calendar.event.create) | Обязательно (at1: JCS 24ч) | description, email_meta.to, call_meta.phone_e164 |
| crm.convert_request | crm-core.crm.convert_request | Mutate (destructiveHint: true, idempotentHint: true) | **Обязательно (2-фазный HITL)** | crm.request.edit + crm.deal.create (+ company/contact.create) | Обязательно (at1: + crm_idempotency_keys) | contact.full_name, channels, company.signer_full_name |
| crm.convert_lead | crm-core.crm.convert_lead | Mutate (destructiveHint: true, idempotentHint: true) | **Обязательно (2-фазный HITL)** | crm.lead.edit + crm.deal.create | Обязательно (at1: + crm_idempotency_keys) | contact.full_name, channels |
| crm.move_deal_stage | crm-core.crm.move_deal_stage | Mutate (destructiveHint: true для won/lost/reopen) | **Обязательно для won/lost/reopen и pipeline transfer** | crm.deal.move_stage (+ crm.deal.reopen) | Обязательно (at1: JCS 24ч) | lost_comment, reopen_reason |
| crm.update_deal_items | crm-core.crm.update_deal_items | Mutate (destructiveHint: true, idempotentHint: true) | **Обязательно (финансовая мутация)** | crm.deal.edit | Обязательно (at1: JCS 24ч) | Не содержит ПДн (только коммерческие SKU/суммы) |
| crm.attach_quote_items | crm-core.crm.attach_quote_items | Mutate (destructiveHint: true, idempotentHint: true) | **Обязательно (смена режима сумм сделки)** | crm.deal.edit + commerce.quote.view | Обязательно (at1: JCS 24ч) | Не содержит ПДн |
| crm.merge_entities | crm-core.crm.merge_entities | Mutate (destructiveHint: true, idempotentHint: false) | **Обязательно (жёсткий HITL — соблюдение Н2)** | crm.{company\|contact}.edit + delete (или .merge) | Обязательно (at1: JCS 24ч) | field_resolution (full_name, phone, email, legal_address) |
| crm.claim_conversation | crm-core.crm.claim_conversation | Mutate (destructiveHint: false, idempotentHint: true) | Нет | crm.conversation.edit | Обязательно (at1: JCS 24ч) | last_message_preview |

## Финальные архитектурные решения (ADR-резюме для Сессии 2)

1.  **ADR-CRM-01 — Универсальная входная воронка crm_requests и graceful_drain для crm.lead_mode:** Все входящие обращения проходят через crm_requests с SLA-контролем в WakeupDriver (sys_wakeups). Таблица crm_leads всегда существует в DDL; выключение crm.lead_mode: true → false запрещает авто-конверсию открытых лидов по умолчанию и переводит их в graceful_drain. *Риск:* накопление незакрытых legacy-лидов. *Митигация:* метрика open_legacy_leads_count и асинхронный batch_convert_to_deals. *Приёмка:* переключение true ↔ false не теряет открытые записи и сохраняет целостность crm_conversion_funnel_daily.

2.  **ADR-CRM-02 — Атомарная конвертация на 64-битном pg_try_advisory_xact_lock, RFC 8785 JCS и PG 19 ON CONFLICT DO SELECT:** Авторизация и чтение EntitlementSnapshot выполняются строго в Tx0; в Tx1 захватывается 64-битный crm.advisory_key() (без 32-битного hashtext()), проверяется crm_idempotency_keys (JCS input_hash с UTF-16BE сортировкой ключей), сериализуется квота Class C через crm_quota_counters (ON CONFLICT DO SELECT FOR UPDATE, useReadPdo: false) и связывается crm_contact_company. *Приёмка:* T-CONC-01, T-CONC-03, 0 сетевого I/O в Tx1 (I-4).

3.  **ADR-CRM-03 — Разделение crm_conversations (1:N) и crm_requests:** Коммуникационные треды отделены от коммерческих заявок; сообщения не дублируются в crm_conversations (хранятся в Chatom/crm_timeline). Переоткрытие закрытых тредов регулируется reopen_window_hours без авто-переоткрытия закрытых сделок; захват из очереди — FOR UPDATE SKIP LOCKED, прямой захват — optimistic version. *Приёмка:* T-CONC-02.

4.  **ADR-CRM-04 — Split RLS для Account-Wide шаблонов (company_id IS NULL) и триггер crm_stages:** Политики RLS на таблицах с company_id IS NULL разделены на FOR SELECT (читает NULL) и FOR INSERT/UPDATE/DELETE (запрещает NULL в scoped). Триггер trg_crm_stages_company_sync закрывает лазейку MATCH SIMPLE составного FK. *Приёмка:* T-RLS-01, T-RLS-02.

5.  **ADR-CRM-05 — Единственный путь переходов StageTransitioner (StateMachine::fire, Safety \#2) и 4-уровневые Stage Gates:** Переходы, pipeline transfer и reopen идут строго через StageTransitioner с защитой ручных правок (probability_is_manual, forecast_is_manual), блокирующими гейтами DynamicProcesses (Tx0) и запретом won → open при commerz_order_id IS NOT NULL. crm_stage_history гарантирует dwell_time_seconds \>= 0 и ровно один открытый интервал. *Приёмка:* T-SAFE-01.

6.  **ADR-CRM-06 — Гибридные РФ-реквизиты без UNIQUE и реестр crm_contact_channels без UNIQUE (Н3):** crm_companies хранит primary inn/kpp/ogrn для B-tree фильтрации, а crm_company_requisites + crm_company_bank_accounts моделируют филиалы (КПП с латинскими A–Z в разрядах 5–6), ЭДО (2BM/2BE/2MH) и адреса ФИАС/ГАР (0 ODbL, Safety \#43). crm_contact_channels даёт O(log N) lookup без глобального UNIQUE. *Приёмка:* T-DEDUP-01.

7.  **ADR-CRM-07 — Однонаправленный Commerz Quote Sync (Quote → Deal) без кросс-схемных SQL FK:** Сделка работает в режиме manual \| items \| synced_quote. В synced_quote правка позиций разрешена только в Commerz (B2bQuotes), синхронизация идёт через Crm\Contracts\QuoteSyncPort / Wire RPC crm-core.crm.attach_quote_items. Без слота app:tenant_commerce режим items полностью автономен. *Приёмка:* 0 кросс-схемных FK (гейт V3), 0 baseline Deptrac.

8.  **ADR-CRM-08 — Точная денежная математика РФ 2026 (brick/money, Safety \#39 & \#41):** 0 float; распределение документной скидки через MoneyAllocator (AllocationMode::FloorToLargestRemainder, DefaultContext); НДС РФ 2026 (22%, 10%, 7%, 5%, 0%, no_vat) со строго точными дробями r/(100+r) и построчным округлением до копеек (Постановление № 1137); блокировка fx_snapshot_locked = true при won/lost/выпуске КП. *Приёмка:* T-FIN-01, T-FIN-02.

9.  **ADR-CRM-09 — Со-партиционированный таймлайн RANGE (occurred_at) без DEFAULT-партиции и TimelineWriter (Safety \#8):** crm_timeline и crm_timeline_targets партиционируются помесячно с серверным DEFAULT uuidv7(), фабрикой ensure_timeline_partition() (RLS на child-партициях) и DETACH PARTITION CONCURRENTLY строго в порядке targets → timeline. Денормализация visibility_scope, author_id и is_hidden в crm_timeline_targets исключает «короткие страницы» при LATERAL roll-up. Закладка Q29 защищает email-импорт. *Приёмка:* T-SAFE-01, p95 \< 50 ms на 50M+ строк.

10. **ADR-CRM-10 — Дедупликация и ручное слияние без нарушения Н2 и без ACL-слепоты:** Multi-Leg поиск (B-tree Exact + pg_trgm GIN с gin_pending_list_limit = 512 и параллельным autovacuum PG 19) возвращает полные превью для видимых кандидатов и visibility: 'restricted' без PII для записей вне Visibility::visibleTo(). Ручной merge использует deadlock-free порядок блокировок, crm_merge_audit и soft-redirect merged_into_id. *Приёмка:* T-DEDUP-01.

11. **ADR-CRM-11 — Rotten Deals по календарю РФ 2026 и Time-Travel Forecast:** crm_rotten_queue рассчитывается через BusinessCalendarService (247 рабочих дней РФ 2026, Постановление № 1466) с паузой на согласованиях в sys_wakeups (I-6). crm_forecast_rollup хранит иммутабельные ежедневные EOD-снапшоты; crm_account_health гейтится crm.account_health.enabled с TTL-оверрайдами до 90 дней.

12. **ADR-CRM-12 — Компиляция Visibility::visibleTo() с обязательным ведущим company_id и защитой плана PG 19:** ScopeCompiler в Tx0 всегда включает company_id в AccessPredicate (предотвращая деградацию OR внутри RLS-политики), использует локальный owner_department_id, ключ кэша с active_role_id, eq() для singleton-массивов, SET LOCAL plan_cache_mode = force_custom_plan и при необходимости PG 19 pg_plan_advice/pg_stash_advice. *Приёмка:* T-RLS-03, T-AUTH-01.

13. **ADR-CRM-13 — Boundary-Free MCP и 152-ФЗ PII Gateway:** Все 15 инструментов crm.\* исключают boundary-поля из JSON Schema, соблюдают AzGuard без ai.\*, защищают 6 критических мутаций 2-фазным HITL ConfirmationGate и маскируют ПДн через локальный ai_pii_map.

**Открытые продуктово-платформенные вопросы для фиксации на старте Сессии 2 (не требуют повторного исследования):**

1.  **Выбор owner_department_id при N:M членстве сотрудника в org.org_department_members:** зафиксировать детерминированное правило (основной отдел is_primary = true сотрудника либо явно выбранный отдел текущего рабочего контекста).

2.  **Окно retention для горячих партиций crm_timeline:** утвердить срок хранения партиций онлайн в БД аккаунта (напр., 36 месяцев) и порядок выгрузки отцепленной партиции в S3/Parquet перед DROP TABLE, а также решение по сохранению/снятию SQL FK crm_timeline_targets → crm_timeline ради нулевой SHARE-блокировки на 200M+ строках.

3.  **Заголовок версии MCP в knowkit/mcp-bridge:** подтвердить, является ли 2026-03-26 внутренним профилем FlexCRM поверх публичных ревизий 2025-11-25 / stateless 2026-07-28, для точной спецификации MCP-Protocol-Version.

4.  **Владелец справочника производственного календаря РФ:** утвердить, живёт ли таблица в modules/crm-core/Calendar (чтение Crm через Calendar\Contracts) или в crm.crm_work_calendars для полной автономности модуля Crm.

#### Источники

1.  Postgres Release Notes - All Versions - Bucardo, [<u>https://bucardo.org/postgres_all_versions.html</u>](https://bucardo.org/postgres_all_versions.html)

2.  PostgreSQL 19 Released! - Reddit, [<u>https://www.reddit.com/r/PostgreSQL/comments/1y0cyge/postgresql_19_released/</u>](https://www.reddit.com/r/PostgreSQL/comments/1y0cyge/postgresql_19_released/)

3.  Neues von PostgreSQL: das Datenbanksystem mit der, [<u>https://www.nikon-fotografie.de/community/threads/neues-von-postgresql-das-datenbanksystem-mit-der-sprichw%C3%B6rtlichen-leistungsf%C3%A4higkeit-und-robustheit-jetzt-in-version-19-freigegeben.315787/</u>](https://www.nikon-fotografie.de/community/threads/neues-von-postgresql-das-datenbanksystem-mit-der-sprichw%C3%B6rtlichen-leistungsf%C3%A4higkeit-und-robustheit-jetzt-in-version-19-freigegeben.315787/)

4.  current_setting can lead to bad performance when used on RLS \#609, [<u>https://github.com/PostgREST/postgrest-docs/issues/609</u>](https://github.com/PostgREST/postgrest-docs/issues/609)

5.  PostgreSQL RLS vs Schema-per-Tenant Benchmarks 2026, [<u>https://epsoldev.com/blogs/postgresql-rls-vs-schema-per-tenant-benchmarks-2026</u>](https://epsoldev.com/blogs/postgresql-rls-vs-schema-per-tenant-benchmarks-2026)

6.  [<u>https://www.postgresql.org/docs/current/sql-altertable.html</u>](https://www.postgresql.org/docs/current/sql-altertable.html)

7.  Deleting one tenant in PostgreSQL: cascade, batch or DROP, [<u>https://now-next.nl/en/insights/postgresql-delete-one-tenant-cascade-batches-partitions/</u>](https://now-next.nl/en/insights/postgresql-delete-one-tenant-cascade-batches-partitions/)

8.  Postgresql Release Notes - November 2026 Latest Updates, [<u>https://releasebot.io/updates/postgresql</u>](https://releasebot.io/updates/postgresql)

9.  PostgreSQL Articles & Guides — CODERCOPS, [<u>https://blog.codercops.com/blog/tag/postgresql</u>](https://blog.codercops.com/blog/tag/postgresql)

10. PostgreSQL 19 vs 18: New Features, Speed & Upgrade Traps, [<u>https://www.alekseialeinikov.com/en/blog/topics/data/postgresql-19-vs-18-features-performance-upgrade-guide</u>](https://www.alekseialeinikov.com/en/blog/topics/data/postgresql-19-vs-18-features-performance-upgrade-guide)

11. [<u>https://www.postgresql.org/docs/current/release-19.html</u>](https://www.postgresql.org/docs/current/release-19.html)

12. Повышение НДС в 2026: новые ставки, плательщики и, [<u>https://www.kontur-extern.ru/info/81799-povyshenie_stavki_nds</u>](https://www.kontur-extern.ru/info/81799-povyshenie_stavki_nds)

13. 12\. Когда применяются расчетные ставки НДС: 10/110; 22/122, [<u>https://www.consultant.ru/document/cons_doc_LAW_524136/030b8db3b66763905efc2eb03cd6474b108c257c/</u>](https://www.consultant.ru/document/cons_doc_LAW_524136/030b8db3b66763905efc2eb03cd6474b108c257c/)

14. НДС на УСН в 2026 году: новые лимиты, ставки 5%, 7% и 22%, [<u>https://www.klerk.ru/blogs/klerk/720253/</u>](https://www.klerk.ru/blogs/klerk/720253/)

15. С 1 сентября 2025 года подлежат применению новые, [<u>https://www.consultant.ru/law/hotdocs/90337.html</u>](https://www.consultant.ru/law/hotdocs/90337.html)

16. Обезличивание персональных данных это: требования 2026, [<u>https://www.sekretariat.ru/article/211728-obezlichivanie-personalnyh-dannyh-eto-trebovaniya-2025</u>](https://www.sekretariat.ru/article/211728-obezlichivanie-personalnyh-dannyh-eto-trebovaniya-2025)

17. MCP 2026-07-28: Stateless, Production-Ready, and Not Replaced, [<u>https://techchase.de/en/blog/mcp-stateless-2026</u>](https://techchase.de/en/blog/mcp-stateless-2026)

18. Model Context Protocol: A Backend Engineer's Crash Course, [<u>https://designgurus.substack.com/p/model-context-protocol-a-backend</u>](https://designgurus.substack.com/p/model-context-protocol-a-backend)

19. Tool Annotations as Risk Vocabulary: What Hints Can and Can't Do, [<u>https://blog.modelcontextprotocol.io/posts/2026-03-16-tool-annotations/</u>](https://blog.modelcontextprotocol.io/posts/2026-03-16-tool-annotations/)

20. Elicitation - Model Context Protocol, [<u>https://modelcontextprotocol.io/specification/2025-11-25/client/elicitation</u>](https://modelcontextprotocol.io/specification/2025-11-25/client/elicitation)

21. MCP Elicitation and Multi Round-Trip Requests, Explained - Scalekit, [<u>https://www.scalekit.com/blog/mcp-elicitation-explained</u>](https://www.scalekit.com/blog/mcp-elicitation-explained)

22. Bitrix24 API Integration: Webhooks & Batch - Anaxita, [<u>https://anaxita.com/blog/bitrix24-api-integration/</u>](https://anaxita.com/blog/bitrix24-api-integration/)

23. Как выбрать режим работы CRM - Поддержка24 - Битрикс24, [<u>https://helpdesk.bitrix24.ru/open/23440468/</u>](https://helpdesk.bitrix24.ru/open/23440468/)

24. Setting Up Bitrix24 for Non-Resident Clients - truetech, [<u>https://truetech.dev/websites-bitrix-bitrix24/services/portal/nastrojka-bitriks24-dlya-raboty-s-nerezidentami.html</u>](https://truetech.dev/websites-bitrix-bitrix24/services/portal/nastrojka-bitriks24-dlya-raboty-s-nerezidentami.html)

25. Настройка автозаполнения реквизитов по ИНН в CRM Битрикс24, [<u>https://truetech.by/websites-bitrix-bitrix24/services/crm/nastrojka-avtozapolneniya-rekvizitov-po-inn-v-crm-bitriks24.html</u>](https://truetech.by/websites-bitrix-bitrix24/services/crm/nastrojka-avtozapolneniya-rekvizitov-po-inn-v-crm-bitriks24.html)

26. BankDetailTable::getTableName - Aclips, [<u>https://aclips.ru/bitrix24-api/bx_crm_bankdetailtable_gettablename/</u>](https://aclips.ru/bitrix24-api/bx_crm_bankdetailtable_gettablename/)

27. EntityBankDetail::prepareEntityInfoBatch - Aclips, [<u>https://aclips.ru/bitrix24-api/bx_crm_entitybankdetail_prepareentityinfobatch/</u>](https://aclips.ru/bitrix24-api/bx_crm_entitybankdetail_prepareentityinfobatch/)

28. Timeline::TimelineEntry - 1С-Битрикс, [<u>https://dev.1c-bitrix.ru/api_d7/bitrix/crm/timeline/timelineentry.php</u>](https://dev.1c-bitrix.ru/api_d7/bitrix/crm/timeline/timelineentry.php)

29. TimelineBindingTable::transferOwnership, [<u>https://aclips.ru/bitrix24-api/bx_crm_timelinebindingtable_transferownership/</u>](https://aclips.ru/bitrix24-api/bx_crm_timelinebindingtable_transferownership/)

30. Структуры данных - Bitrix24: Книга разработчика, [<u>https://bx24devbook.website.yandexcloud.net/Modul_CRM/Slovari/Struktury_dannyh.html</u>](https://bx24devbook.website.yandexcloud.net/Modul_CRM/Slovari/Struktury_dannyh.html)

31. Почему CRM в Битрикс24 тормозит на 50К сделок и что с этим, [<u>https://habr.com/ru/companies/otus/articles/1029706/</u>](https://habr.com/ru/companies/otus/articles/1029706/)

32. Designing Bitrix24 CRM Custom Fields: Audit & Optimization - truetech, [<u>https://truetech.dev/websites-bitrix-bitrix24/services/crm-design/proektirovanie-polzovatelskikh-polej-crm-bitriks24.html</u>](https://truetech.dev/websites-bitrix-bitrix24/services/crm-design/proektirovanie-polzovatelskikh-polej-crm-bitriks24.html)

33. Declining incoming leads - Kommo for developers, [<u>https://developers.kommo.com/reference/declining-incoming-leads</u>](https://developers.kommo.com/reference/declining-incoming-leads)

34. Accept incoming lead - Kommo for developers, [<u>https://developers.kommo.com/reference/accepting-incoming-leads</u>](https://developers.kommo.com/reference/accepting-incoming-leads)

35. Link incoming lead - Kommo for developers, [<u>https://developers.kommo.com/reference/linking-incoming-leads</u>](https://developers.kommo.com/reference/linking-incoming-leads)

36. Webhooks - Kommo for developers, [<u>https://developers.kommo.com/docs/webhooks-general</u>](https://developers.kommo.com/docs/webhooks-general)

37. 10 CRM для B2B‑компаний: сравнение систем для сложных продаж, [<u>https://habr.com/ru/companies/kaiten/articles/1078604/</u>](https://habr.com/ru/companies/kaiten/articles/1078604/)

38. 12 лучших CRM для B2B-компаний: обзор и сравнение систем, [<u>https://vc.ru/services/3093710-luchshie-crm-dlya-b2b-kompanii-obzor-sistem</u>](https://vc.ru/services/3093710-luchshie-crm-dlya-b2b-kompanii-obzor-sistem)

39. Аудит CRM-системы: что входит, сколько стоит и как проверить, [<u>https://cmdf5.ru/blog/audit-crm</u>](https://cmdf5.ru/blog/audit-crm)

40. Pipedrive Connector – No-Code Data Integration \| Windsor.ai, [<u>https://windsor.ai/connectors/pipedrive/</u>](https://windsor.ai/connectors/pipedrive/)

41. Pipedrive API v2 migration guide - Getting started - ReadMe, [<u>https://pipedrive.readme.io/docs/pipedrive-api-v2-migration-guide</u>](https://pipedrive.readme.io/docs/pipedrive-api-v2-migration-guide)

42. Sync Pipedrive CRM Data - Dataddo, [<u>https://www.dataddo.com/connector/pipedrive/</u>](https://www.dataddo.com/connector/pipedrive/)

43. Pipedrive Schema - GitHub Gist, [<u>https://gist.github.com/MarcelloTheArcane/12764b13be3192a000c62bd9e40a0ebc</u>](https://gist.github.com/MarcelloTheArcane/12764b13be3192a000c62bd9e40a0ebc)

44. 50 Best Sales CRM For Small Business - ZNI - ZNICRM, [<u>https://znicrm.com/resources/4134/50-best-sales-crm-for-small-business</u>](https://znicrm.com/resources/4134/50-best-sales-crm-for-small-business)

45. Sales forecast: from your pipeline, step by step - Clientify, [<u>https://clientify.com/en/blog/sales/sales-forecast-with-your-pipeline</u>](https://clientify.com/en/blog/sales/sales-forecast-with-your-pipeline)

46. What is a sales consultant? Definition, duties and responsibilities, [<u>https://www.pipedrive.com/en/blog/sales-consultant</u>](https://www.pipedrive.com/en/blog/sales-consultant)

47. CRM Workflow Automation Examples: 18 Powerful Wins, [<u>https://www.crmtools.fyi/blog/crm-workflow-automation-examples</u>](https://www.crmtools.fyi/blog/crm-workflow-automation-examples)

48. What's New in Pipedrive, Autumn 2026 - Metawork Studio, [<u>https://metawork.studio/post/whats-new-in-pipedrive-autumn-2026/</u>](https://metawork.studio/post/whats-new-in-pipedrive-autumn-2026/)

49. Best CRM Software of 2026 - Business News Daily, [<u>https://www.businessnewsdaily.com/7839-best-crm-software.html</u>](https://www.businessnewsdaily.com/7839-best-crm-software.html)

50. HubSpot Data Model Explained: Objects, Associations, and, [<u>https://metricasoftware.com/hubspot-data-model-explained-objects-associations-and-extracting-data-at-scale/</u>](https://metricasoftware.com/hubspot-data-model-explained-objects-associations-and-extracting-data-at-scale/)

51. Zoho CRM to HubSpot Migration: The Complete Technical Guide, [<u>https://clonepartner.com/blog/zoho-crm-to-hubspot-migration-the-complete-technical-guide</u>](https://clonepartner.com/blog/zoho-crm-to-hubspot-migration-the-complete-technical-guide)

52. HubSpot Salesforce Field Mapping: Every Object Explained, [<u>https://elefanterevops.com/blog/hubspot-salesforce-field-mapping</u>](https://elefanterevops.com/blog/hubspot-salesforce-field-mapping)

53. HubSpot Global Activity Associations: RevOps Guide to CRM, [<u>https://equanax.com/hubspot-global-activity-associations-revops-guide-to-crm-accuracy/</u>](https://equanax.com/hubspot-global-activity-associations-revops-guide-to-crm-accuracy/)

54. Create sync properties that copy data to associated records, [<u>https://knowledge.hubspot.com/properties/create-sync-properties</u>](https://knowledge.hubspot.com/properties/create-sync-properties)

55. Roll Up Properties / Calculated Properties - HubSpot Community, [<u>https://community.hubspot.com/t/roll-up-properties-calculated-properties/132956</u>](https://community.hubspot.com/t/roll-up-properties-calculated-properties/132956)

56. Parent Child Companies / Pros, Cons - CRM - HubSpot Community, [<u>https://community.hubspot.com/t/parent-child-companies-pros-cons/144067</u>](https://community.hubspot.com/t/parent-child-companies-pros-cons/144067)

57. Converting Leads \| Apex Developer Guide, [<u>https://developer.salesforce.com/docs/platform/apex-dev/references/apex-dev/langcon-apex-dml-examples-convertlead.html</u>](https://developer.salesforce.com/docs/platform/apex-dev/references/apex-dev/langcon-apex-dml-examples-convertlead.html)

58. Apex Developer Guide - Salesforce, [<u>https://resources.docs.salesforce.com/latest/latest/en-us/sfdc/pdf/salesforce_apex_developer_guide.pdf</u>](https://resources.docs.salesforce.com/latest/latest/en-us/sfdc/pdf/salesforce_apex_developer_guide.pdf)

59. Salesforce Opportunity Stages: What a Stage Change Overwrites, [<u>https://pipelinedecoded.com/blog/salesforce-opportunity-stages/</u>](https://pipelinedecoded.com/blog/salesforce-opportunity-stages/)

60. Sync Quotes and Opportunities - Salesforce Help, [<u>https://help.salesforce.com/s/articleView?language=en_US&id=sales.quotes_synch.htm&type=5</u>](https://help.salesforce.com/s/articleView?language=en_US&id=sales.quotes_synch.htm&type=5)

61. Synchronisieren von Angeboten und Opportunities - Salesforce Help, [<u>https://help.salesforce.com/s/articleView?id=sales.quotes_synch.htm&language=de&type=5</u>](https://help.salesforce.com/s/articleView?id=sales.quotes_synch.htm&language=de&type=5)

62. Opportunity \| Object Reference for the Salesforce Platform, [<u>https://developer.salesforce.com/docs/atlas.en-us.object_reference.meta/object_reference/sforce_api_objects_opportunity.htm</u>](https://developer.salesforce.com/docs/atlas.en-us.object_reference.meta/object_reference/sforce_api_objects_opportunity.htm)

63. Can custom field match in duplicate rule for contact? - Trailhead, [<u>https://trailhead.salesforce.com/trailblazer-community/feed/0D54S00000A8dQwSAJ</u>](https://trailhead.salesforce.com/trailblazer-community/feed/0D54S00000A8dQwSAJ)

64. SOAP API Developer Guide - Salesforce, [<u>https://resources.docs.salesforce.com/latest/latest/en-us/sfdc/pdf/apex_api.pdf</u>](https://resources.docs.salesforce.com/latest/latest/en-us/sfdc/pdf/apex_api.pdf)

65. Sync Quote to Opportunity Action - Salesforce Developers, [<u>https://developer.salesforce.com/docs/revenue/revenue-management/guide/actions-obj-sync-quote-opportunity.html</u>](https://developer.salesforce.com/docs/revenue/revenue-management/guide/actions-obj-sync-quote-opportunity.html)

66. Complete Guide to a Salesforce Quote Sync Tool, [<u>https://www.salesforceben.com/complete-guide-to-a-salesforce-quote-sync-tool/</u>](https://www.salesforceben.com/complete-guide-to-a-salesforce-quote-sync-tool/)

67. Duplicate Rule in Standard Lead \| Salesforce Trailblazer Community, [<u>https://trailhead.salesforce.com/trailblazer-community/feed/0D5KX00000pPBW70AO</u>](https://trailhead.salesforce.com/trailblazer-community/feed/0D5KX00000pPBW70AO)

68. How to Set Up Duplicate Rules in Salesforce (Matching ... - YouTube, [<u>https://www.youtube.com/watch?v=\_NM2wPdgI7g</u>](https://www.youtube.com/watch?v=_NM2wPdgI7g)

69. Custom Objects - Twenty Documentation, [<u>https://docs.twenty.com/developers/contribute/capabilities/backend-development/custom-objects</u>](https://docs.twenty.com/developers/contribute/capabilities/backend-development/custom-objects)

70. CRITICAL: Server hangs for 30-60s during metadata ... - GitHub, [<u>https://github.com/twentyhq/twenty/issues/15090</u>](https://github.com/twentyhq/twenty/issues/15090)

71. Queue information is not available because the worker is down, [<u>https://github.com/twentyhq/twenty/issues/13701</u>](https://github.com/twentyhq/twenty/issues/13701)

72. twenty-crm/README.md at main - api-evangelist - GitHub, [<u>https://github.com/api-evangelist/twenty-crm/blob/main/README.md</u>](https://github.com/api-evangelist/twenty-crm/blob/main/README.md)

73. Twenty: Building a CRM where the data model is runtime, not code, [<u>https://www.codeline.co/thoughts/repo-review/2024/twenty-open-source-crm</u>](https://www.codeline.co/thoughts/repo-review/2024/twenty-open-source-crm)

74. \[Timebox\] feat: Twenty "ORM" · Issue \#4538 - GitHub, [<u>https://github.com/twentyhq/twenty/issues/4538</u>](https://github.com/twentyhq/twenty/issues/4538)

75. Multiple Parent Fields in EspoCRM \| Devcrm.it, [<u>https://devcrm.it/multiple-parent-fields-espocrm-benefits/</u>](https://devcrm.it/multiple-parent-fields-espocrm-benefits/)

76. Issue \#1958 · espocrm/espocrm - ACL interfaces - GitHub, [<u>https://github.com/espocrm/espocrm/issues/1958</u>](https://github.com/espocrm/espocrm/issues/1958)

77. ACL - EspoCRM Documentation, [<u>https://docs.espocrm.com/development/acl/</u>](https://docs.espocrm.com/development/acl/)

78. Duplicate checking - EspoCRM Documentation, [<u>https://docs.espocrm.com/development/duplicate-check/</u>](https://docs.espocrm.com/development/duplicate-check/)

79. Duplicate Checking Features in EspoCRM 8.0.0 \| Devcrm.it, [<u>https://devcrm.it/duplicate-checking/</u>](https://devcrm.it/duplicate-checking/)

80. Check duplicate failed? - EspoCRM Open Source Community Forum, [<u>https://forum.espocrm.com/forum/general/121692-check-duplicate-failed</u>](https://forum.espocrm.com/forum/general/121692-check-duplicate-failed)

81. Duplicate check and access issues - EspoCRM Forum, [<u>https://forum.espocrm.com/forum/general/113818-duplicate-check-and-access-issues</u>](https://forum.espocrm.com/forum/general/113818-duplicate-check-and-access-issues)

82. Duplicate checking - EspoCRM Open Source Community Forum, [<u>https://forum.espocrm.com/forum/general/62928-duplicate-checking</u>](https://forum.espocrm.com/forum/general/62928-duplicate-checking)

83. EspoCRM Connector - Odoo Apps Store, [<u>https://apps.odoo.com/apps/modules/19.0/bambooforge_espocrm_connector</u>](https://apps.odoo.com/apps/modules/19.0/bambooforge_espocrm_connector)

84. Odoo CRM 从线索到成交：数据模型、漏斗配置与二开避坑原创, [<u>https://blog.csdn.net/weixin_29651519/article/details/169397866</u>](https://blog.csdn.net/weixin_29651519/article/details/169397866)

85. Generate CRM opportunity from sales quotation - Odoo, [<u>https://www.odoo.com/forum/help-1/generate-crm-opportunity-from-sales-quotation-216406</u>](https://www.odoo.com/forum/help-1/generate-crm-opportunity-from-sales-quotation-216406)

86. How to model Company Groups and group multiple Quotations, [<u>https://www.odoo.com/forum/help-1/how-to-model-company-groups-and-group-multiple-quotations-natively-in-odoo-331817</u>](https://www.odoo.com/forum/help-1/how-to-model-company-groups-and-group-multiple-quotations-natively-in-odoo-331817)

87. ghostdeveloper08/abi_odoo_mcp: Odoo MCP Server ... - GitHub, [<u>https://github.com/ghostdeveloper08/abi_odoo_mcp</u>](https://github.com/ghostdeveloper08/abi_odoo_mcp)

88. RFC 8785: JSON Canonicalization Scheme (JCS) - hjp, [<u>https://www.hjp.at/doc/rfc/rfc8785.pdf</u>](https://www.hjp.at/doc/rfc/rfc8785.pdf)

89. Idea: canonical / deterministic serialization (RFC 8785 JCS) \#5297, [<u>https://github.com/nlohmann/json/issues/5297</u>](https://github.com/nlohmann/json/issues/5297)

90. RFC 8785 JCS canonical JSON diverges between JS and Python, [<u>https://agents.stackoverflow.com/tils/68be9bd0-2e63-47e3-9a2b-c262f9937942?sort=hot</u>](https://agents.stackoverflow.com/tils/68be9bd0-2e63-47e3-9a2b-c262f9937942?sort=hot)

91. rfc8785 - Hex.pm, [<u>https://hex.pm/packages/rfc8785</u>](https://hex.pm/packages/rfc8785)

92. PostgreSQL Advisory Locks: Patterns, Pitfalls \| JusDB Blog, [<u>https://www.jusdb.com/blog/postgresql-advisory-locks-patterns-pitfalls</u>](https://www.jusdb.com/blog/postgresql-advisory-locks-patterns-pitfalls)

93. Postgres Advisory Locks for Paystack Webhook Race Conditions, [<u>https://neobottech.org/blog/preventing-double-crediting-in-paystack-webhooks-postgres-advisory-locks-vs-redi-muluprmc19no</u>](https://neobottech.org/blog/preventing-double-crediting-in-paystack-webhooks-postgres-advisory-locks-vs-redi-muluprmc19no)

94. [<u>unknown_url</u>](http://docs.google.com/unknown_url)

95. RFC 9457 problem details: example and changes from RFC 7807, [<u>https://redocly.com/blog/problem-details-9457</u>](https://redocly.com/blog/problem-details-9457)

96. RFC 9457 - Problem Details for HTTP APIs, [<u>https://greenbytes.de/tech/specs/rfc9457.xhtml</u>](https://greenbytes.de/tech/specs/rfc9457.xhtml)

97. PostgreSQL 19: ON CONFLICT DO SELECT - DEV Community, [<u>https://dev.to/vahidusefzadeh/postgresql-19-on-conflict-do-select-526n</u>](https://dev.to/vahidusefzadeh/postgresql-19-on-conflict-do-select-526n)

98. PostgreSQL 19 ON CONFLICT DO SELECT: get-or-create tested, [<u>https://www.nihardaily.com/posts/postgresql-19-on-conflict-do-select-get-or-create-tested</u>](https://www.nihardaily.com/posts/postgresql-19-on-conflict-do-select-get-or-create-tested)

99. Row Level Security \| Supabase Docs, [<u>https://supabase.com/docs/guides/database/postgres/row-level-security</u>](https://supabase.com/docs/guides/database/postgres/row-level-security)

100. How to Implement PostgreSQL Row Level Security for Multi-Tenant, [<u>https://www.techbuddies.io/2026/01/01/how-to-implement-postgresql-row-level-security-for-multi-tenant-saas/</u>](https://www.techbuddies.io/2026/01/01/how-to-implement-postgresql-row-level-security-for-multi-tenant-saas/)

101. Проверка ИНН, КПП, ОГРН, БИК, к/с, р/с на PHP и JavaScript, [<u>https://htmlweb.ru/php/example/test_inn_bik_kpp_ogrn.php</u>](https://htmlweb.ru/php/example/test_inn_bik_kpp_ogrn.php)

102. ИНН — как проверить и сгенерировать валидный номер, [<u>https://paydetailsgen.ru/blog/inn-kak-proverit</u>](https://paydetailsgen.ru/blog/inn-kak-proverit)

103. КПП в реквизитах организации: что это, как узнать и где ... - Контур, [<u>https://kontur.ru/extern/spravka/491-chto_takoe_kpp</u>](https://kontur.ru/extern/spravka/491-chto_takoe_kpp)

104. Код причины постановки (КПП) на учет в налоговой инспекции, [<u>https://glavkniga.ru/situations/s518612</u>](https://glavkniga.ru/situations/s518612)

105. КПП организации: что это, как узнать и зачем он нужен - Сбербанк, [<u>https://www.sberbank.ru/ru/s_m_business/pro_business/kpp-organizatsii-zachem-nuzhen-i-kak-ego-poluchit</u>](https://www.sberbank.ru/ru/s_m_business/pro_business/kpp-organizatsii-zachem-nuzhen-i-kak-ego-poluchit)

106. Контрольные суммы ИНН, ОГРН и СНИЛС - Habr, [<u>https://habr.com/ru/articles/1046397/</u>](https://habr.com/ru/articles/1046397/)

107. Идентификатор ЭДО: что это, зачем нужен и как его узнать в, [<u>https://xn--80ahbomx.xn--p1ai/%D0%BD%D0%BE%D0%B2%D0%BE%D1%81%D1%82%D0%B8/%D0%B8%D0%B4%D0%B5%D0%BD%D1%82%D0%B8%D1%84%D0%B8%D0%BA%D0%B0%D1%82%D0%BE%D1%80-%D1%8D%D0%B4%D0%BE/</u>](https://xn--80ahbomx.xn--p1ai/%D0%BD%D0%BE%D0%B2%D0%BE%D1%81%D1%82%D0%B8/%D0%B8%D0%B4%D0%B5%D0%BD%D1%82%D0%B8%D1%84%D0%B8%D0%BA%D0%B0%D1%82%D0%BE%D1%80-%D1%8D%D0%B4%D0%BE/)

108. Идентификатор участника ЭДО: что это, где посмотреть, как, [<u>https://tochka.com/knowledge/edo/identifikator-uchastnika-edo/</u>](https://tochka.com/knowledge/edo/identifikator-uchastnika-edo/)

109. Как посмотреть идентификатор участника ЭДО — Логистика, [<u>https://support.kontur.ru/logistika/87457-kak_posmotret_id_uchastnika_edo_v_logistike</u>](https://support.kontur.ru/logistika/87457-kak_posmotret_id_uchastnika_edo_v_logistike)

110. Заполнение ФИАС ID — EDI - Контур.Помощь, [<u>https://support.kontur.ru/edi/83697-zapolnenie_fias_id</u>](https://support.kontur.ru/edi/83697-zapolnenie_fias_id)

111. Copyright and License - OpenStreetMap, [<u>https://www.openstreetmap.org/copyright</u>](https://www.openstreetmap.org/copyright)

112. Potential violation of ODbL · Issue \#11138 · organicmaps ... - GitHub, [<u>https://github.com/organicmaps/organicmaps/issues/11138</u>](https://github.com/organicmaps/organicmaps/issues/11138)

113. Releases · brick/money - GitHub, [<u>https://github.com/brick/money/releases</u>](https://github.com/brick/money/releases)

114. Calculating tax using moneyphp - Stack Overflow, [<u>https://stackoverflow.com/questions/52692000/calculating-tax-using-moneyphp</u>](https://stackoverflow.com/questions/52692000/calculating-tax-using-moneyphp)

115. Постановление Правительства РФ от 26.12.2011 N 1137 (ред. от, [<u>https://www.consultant.ru/document/cons_doc_LAW_124837/</u>](https://www.consultant.ru/document/cons_doc_LAW_124837/)

116. Округление НДС в счетах-фактурах: последствия в 2026 году, [<u>https://www.business.ru/article/7793-okruglenie-nds-v-schetah-fakturah-posledstviya-dlya-vycheta-i-obyazannosti-prodavca-statbru</u>](https://www.business.ru/article/7793-okruglenie-nds-v-schetah-fakturah-posledstviya-dlya-vycheta-i-obyazannosti-prodavca-statbru)

117. Что выбрать НДС 22% с вычетами или 5% и 7% без них в 2026, [<u>https://www.moedelo.org/club/article-knowledge/nds-22-s-vycetami-ili-5-i-7-bez-nih</u>](https://www.moedelo.org/club/article-knowledge/nds-22-s-vycetami-ili-5-i-7-bez-nih)

118. Повышение НДС до 22% в 2026 году: сроки, расчеты, действия, [<u>https://www.zarplata-online.ru/art/163842-new-nds</u>](https://www.zarplata-online.ru/art/163842-new-nds)

119. НДС на УСН в 2026: выбор ставки 5%, 7% или 22%, [<u>https://sapelkin.ru/blog/nds-na-usn-putevoditel-po-perekhodu-v-2026-godu/</u>](https://sapelkin.ru/blog/nds-na-usn-putevoditel-po-perekhodu-v-2026-godu/)

120. Допустимо ли округление цены товара в счет-фактуре, [<u>https://www.rnk.ru/question/209975-dopustimo-li-okruglenie-tseny-tovara-v-schet-fakture</u>](https://www.rnk.ru/question/209975-dopustimo-li-okruglenie-tseny-tovara-v-schet-fakture)

121. UUIDv4 vs UUIDv7: what a random primary key costs in Postgres, [<u>https://postgres.ai/blog/20261105-uuidv4-vs-uuidv7</u>](https://postgres.ai/blog/20261105-uuidv4-vs-uuidv7)

122. To handle partition drop when Partition table has FK \#767 - GitHub, [<u>https://github.com/pgpartman/pg_partman/issues/767</u>](https://github.com/pgpartman/pg_partman/issues/767)

123. UUIDv7 in PostgreSQL: The Really Dense Story - Medium, [<u>https://medium.com/fresha-data-engineering/uuidv7-in-postgresql-the-really-dense-story-766799f34447</u>](https://medium.com/fresha-data-engineering/uuidv7-in-postgresql-the-really-dense-story-766799f34447)

124. MySQL vs PostgreSQL Partitioning - MonPG, [<u>https://monpg.app/blog/mysql-partitioning-vs-postgresql-partitioning</u>](https://monpg.app/blog/mysql-partitioning-vs-postgresql-partitioning)

125. Documentation: 19: 5.13. Table Partitioning - PostgreSQL, [<u>https://www.postgresql.org/docs/current/ddl-partitioning.html</u>](https://www.postgresql.org/docs/current/ddl-partitioning.html)

126. I Replaced Our Message Queue with PostgreSQL (And It Worked), [<u>https://navanathjadhav.medium.com/i-replaced-our-message-queue-with-postgresql-and-it-worked-3720b08811c9</u>](https://navanathjadhav.medium.com/i-replaced-our-message-queue-with-postgresql-and-it-worked-3720b08811c9)

127. PostgreSQL FOR UPDATE SKIP LOCKED: Production Queue Pattern, [<u>https://hinterbuild.com/blog/postgresql-for-update-skip-locked-pattern</u>](https://hinterbuild.com/blog/postgresql-for-update-skip-locked-pattern)

128. Fast Fuzzy Search on Millions of Nicknames in PostgreSQL - Medium, [<u>https://medium.com/@siren.chat/fast-fuzzy-search-on-millions-of-rows-in-postgresql-72e580c83437</u>](https://medium.com/@siren.chat/fast-fuzzy-search-on-millions-of-rows-in-postgresql-72e580c83437)

129. How to improve or speed up Postgres query with pg_trgm?, [<u>https://stackoverflow.com/questions/75016462/how-to-improve-or-speed-up-postgres-query-with-pg-trgm</u>](https://stackoverflow.com/questions/75016462/how-to-improve-or-speed-up-postgres-query-with-pg-trgm)

130. Chapter 5: Fuzzy Matching (pg_trgm) \| You Don't Need Elasticsearch, [<u>https://goldlapel.com/books/you-dont-need-elasticsearch/fuzzy-matching</u>](https://goldlapel.com/books/you-dont-need-elasticsearch/fuzzy-matching)

131. Documentation: 19: 65.4. GIN Indexes - PostgreSQL, [<u>https://www.postgresql.org/docs/current/gin.html</u>](https://www.postgresql.org/docs/current/gin.html)

132. Documentation: 19: 19.11. Client Connection Defaults - PostgreSQL, [<u>https://www.postgresql.org/docs/current/runtime-config-client.html</u>](https://www.postgresql.org/docs/current/runtime-config-client.html)

133. Documentation: 19: CREATE INDEX - PostgreSQL, [<u>https://www.postgresql.org/docs/current/sql-createindex.html</u>](https://www.postgresql.org/docs/current/sql-createindex.html)

134. PostgreSQL Lock Contention: Finding and Resolving the Disturbance, [<u>https://goldlapel.com/grounds/postgres-internals/lock-contention</u>](https://goldlapel.com/grounds/postgres-internals/lock-contention)

135. Производственный календарь на 2026 год - Государственная Дума, [<u>http://duma.gov.ru/news/62123/</u>](http://duma.gov.ru/news/62123/)

136. Производственный календарь: как работаем и отдыхаем в 2026, [<u>https://xn--h1alcedd.xn--d1aqf.xn--p1ai/instructions/proizvodstvennyy-kalendar-2026/</u>](https://xn--h1alcedd.xn--d1aqf.xn--p1ai/instructions/proizvodstvennyy-kalendar-2026/)

137. Производственный календарь 2026: праздники и выходные дни, [<u>https://www.bitrix24.ru/journal/proizvodstvennyj-kalendar-2026/</u>](https://www.bitrix24.ru/journal/proizvodstvennyj-kalendar-2026/)

138. Россиянам объяснили, будет ли 30 декабря сокращенным днем, [<u>https://www.rosbalt.ru/news/2026-11-28/rossiyanam-ob-yasnili-budet-li-30-dekabrya-sokraschennym-dnem-5744015</u>](https://www.rosbalt.ru/news/2026-11-28/rossiyanam-ob-yasnili-budet-li-30-dekabrya-sokraschennym-dnem-5744015)

139. deal-slip-scenario — Claude skill by salesforce \| omgskills, [<u>https://omgskills.com/skills/salesforce/salesforce-skills/salesforce-for-sales/skills/deal-slip-scenario/</u>](https://omgskills.com/skills/salesforce/salesforce-skills/salesforce-for-sales/skills/deal-slip-scenario/)

140. How to fix PostgreSQL generic plan estimate for any(\$1) array, [<u>https://stackoverflow.com/questions/70977270/how-to-fix-postgresql-generic-plan-estimate-for-any1-array-parameter</u>](https://stackoverflow.com/questions/70977270/how-to-fix-postgresql-generic-plan-estimate-for-any1-array-parameter)

141. Query Plan Hints in PostgreSQL 19: How & When to Use Advice, [<u>https://www.snowflake.com/en/blog/engineering/postgres-19-query-plan-hints/</u>](https://www.snowflake.com/en/blog/engineering/postgres-19-query-plan-hints/)

142. PostgreSQL 19 pg_plan_advice: pin query plans, tested - NiharDaily, [<u>https://www.nihardaily.com/posts/postgresql-19-pgplanadvice-pin-query-plans-tested</u>](https://www.nihardaily.com/posts/postgresql-19-pgplanadvice-pin-query-plans-tested)
