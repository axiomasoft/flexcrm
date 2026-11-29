# Архитектурная спецификация SaaS-тарификации, квотирования (A–D), биллинга РФ 2026+ и границы AR → GL для FlexCRM

Сквозная система монетизации **FlexCRM** (и витрины flex1.ru) разделена на пять строго изолированных контуров с единственным источником истины в каждом слое: Tariffler (apps/control-plane, схема entitlements) управляет тарифной политикой, ортогональными слотами (plan, app:\*, addon:\*) и четырьмя классами квот A–D без единого денежного поля; ControLLM (схема ai_metering) исполняет дуальную BCMath-оценку и 15-состояний ledger AI-вызовов через Wire v2; Billium (standalone-billium, схема billing, 152 таблицы после PR-2, 8-групповая RLS без FORCE) ведёт строго субкнигу дебиторской задолженности (AR subledger), расписания подписок (billium-schedule), налоговый расчёт РФ 2026+, фискализацию 54-ФЗ ФФД 1.2 и юридические документы (УПД 5.03 / Акт / УКД / Проформа); Commerz Central (flex1.ru, строго core + pricing + promotions + sales + ORD-01, жёсткий запрет commerz-subscriptions) обслуживает витрину и мультипродавцовую корзину; будущая AiFina выступает российской Главной книгой (GL) и налоговым контуром, потребляя ровно пять строго непересекающихся категорий AR-фактов через AccountingMapper и детерминированный SHA-256 sourceFactRef.

Вся архитектура реализует **Staged Rollout Seam**: в Phase 03 (M1 P0) ядро CRM в выделенных БД аккаунтов (acc\_\<hex\>, PostgreSQL 19) работает автономно от Billium и Commerz через provision-sim, локально верифицируемые Ed25519-подписанные EntitlementSnapshot (org.org_entitlement_cache + Redis noeviction) и локальные счётчики Class C, а в Phase 08 подключаются SaasBilling, тенантная коммерция TenantCommerce (commerce.tcom_company_stores с ENABLE + FORCE RLS) и экспорт в AiFina с нулевыми изменениями в apps/crm-core. Нормативный базис спецификации зафиксирован на ноябрь 2026 года: с 2026-01-01 действует базовая ставка НДС **22%** (425-ФЗ)<sup>1</sup>, электронные форматы ТОРГ-12 и актов в ЭДО упразднены в пользу **УПД 5.03** (Приказ ФНС № ЕД-7-26/28@)<sup>3</sup>, с 2026-04-01 обязательна **строка 5б** в УПД статуса 1 (ПП РФ № 26)<sup>5</sup>, порог освобождения от НДС на УСН **20 млн ₽ заморожен на 2026–2029 годы** (228-ФЗ от 04.07.2026)<sup>7</sup>, льгота по НДС для ПО из реестра Минцифры (пп. 26 п. 2 ст. 149 НК РФ) **сохранена**<sup>10</sup>, а форматы ФФД 1.05 и 1.1 отменяются с 2027-09-01 (Приказ ФНС № ЕД-1-20/658@), фиксируя **ФФД 1.2** единственным целевым форматом<sup>12</sup>.

## 1. Конкурентный и SOTA-бенчмарк (SaaS Entitlements, Usage Billing, RU AR→GL)

Предметный анализ пяти эталонных групп решений фиксирует проверенные механизмы, переносимые в FlexCRM, и отсекает антипаттерны, приводящие к утечке выручки, дедлокам или нарушениям НК РФ / 402-ФЗ.

| **Эталон / Платформа** | **Инженерные механизмы (что переносим)** | **Ограничения и антипаттерны (чего избегаем)** | **Архитектурное решение FlexCRM** |
|----|----|----|----|
| **Stripe Billing + Entitlements** | Чёткое разделение биллинга и ActiveEntitlements<sup>14</sup>; Meters v2 с identifier dedup (скользящее окно ≥ 24 ч) и backdating до 35 сут<sup>15</sup>; Credit Grants (paid vs promotional, priority 0..100)<sup>17</sup>; API v2 idempotency с доисполнением частично сбойных операций<sup>18</sup>; прорация до секунды<sup>19</sup>. | Вебхук active_entitlement_summary.updated обрезает data до 10 элементов (требует пагинированного pull)<sup>14</sup>; отсутствует встроенный runtime-enforcement и нативный credit rollover<sup>20</sup>; Credit Grants выражены только в деньгах без pre-execution резерва<sup>22</sup>; отраслевой анализ отмечает поломку GL-конвейеров на отрицательных строках прорации<sup>24</sup>; для нового usage-биллинга сама Stripe теперь рекомендует Metronome<sup>25</sup>. | Разделяем Billium и Tariffler; доставляем полный подписанный EntitlementSnapshot; реализуем 2-фазный резерв в ControLLM/Tariffler; планируем даунгрейды на current_period_end (0 отрицательных инвойсов в середине периода). |
| **Lago, Orb, Metronome** | **Lago:** transaction_id dedup, настраиваемый draft invoice grace period (напр. 3 дня)<sup>26</sup>. **Orb:** 12-часовой reporting grace period с pending ledger-записями для хронологически точного списания блоков; строгое разделение Prepaid Credits (до налогов, rev-rec) и Customer Balance (после налогов, AR)<sup>28</sup>. **Metronome:** 34-дневное окно dedup/backdating, отказ для меток \> 24 ч в будущем, 24 ч grace до финализации, десятичная арифметика произвольной точности<sup>30</sup>. | **Lago:** официальная документация фиксирует списание balance_cents при финализации инвойса (FAQ вендора заявляет обновление ongoing_balance_cents \< 1 с<sup>26</sup>, тогда как сторонний обзор aibilling.dev указывает на observe-only модель без примитива pre-usage authorization и 5-минутное обновление оценки<sup>33</sup>). **Orb** не рекомендует backfill credit ledger раньше начала текущего цикла<sup>28</sup>. Нет крипто-доказательства пустого окна. | Вводим 15-мин completeness window (Tariffler) + 24 ч draft grace (Billium); разводим предоплаченные гранты (trf_grants) и AR-авансы (62.02); добавляем Ed25519 usage.window_closed с facts_merkle_digest / empty_window_proof_digest. |
| **Stigg & Schematic** | **Stigg:** предвычисленные effective entitlements (plan + add-ons + overrides), Persistent Redis Cache (TTL = -1 на чтении и записи для переживания outage), per-feature fallback, hard vs soft limits (overdraft)<sup>34</sup>. **Schematic:** VPC Replicator (чтение без сетевых хопов), **Credit Leases/Reservations** до выполнения, детерминированный drain order (adjustments → rollovers → soonest-expiring)<sup>38</sup>. | **Stigg** persistent cache не поддерживает Redis Cluster Mode<sup>37</sup>. Оптимистичный локальный инкремент **Schematic** на track допускает кратковременный перерасход при конкуренции<sup>38</sup>. | Храним Ed25519 EntitlementSnapshot в Redis (noeviction) + org.org_entitlement_cache в БД аккаунта; жёсткие Class B/D мутации идут синхронно в CP по lock-order D6, Class C — локально под pg_advisory_xact_lock. |
| **Bitrix24, Odoo, amoCRM** | **Bitrix24:** сканер совместимости и 15-дневный grace period после окончания платного/демо тарифа<sup>42</sup>. **amoCRM:** перевод в режим просмотра при превышении лимита сделок/контактов/диска без удаления записей<sup>44</sup>. **Odoo:** 30-дневный grace-баннер при превышении seats на годовом плане и выделенные IAP-кредиты<sup>46</sup>. | **Bitrix24** безвозвратно удаляет портал через 50 дней неактивности на Free<sup>49</sup> (конфликт с 402-ФЗ). По отзывам партнёров и клиентов **Odoo**, архивирование логина без архивирования HR-карточки тарифицирует сотрудника как Light User, а сокращение seats требует 30-дневного уведомления даже на месячном плане<sup>48</sup>. | Жёсткий запрет автоудаления данных клиента; разделение операционного диска и Legal Hold 402-ФЗ в Vaulter; детерминированная заморозка лишних seats/companies с сохранением авторства и L2 RLS. |
| **1С, Контур (Диадок), МоёДело, Odoo Accounting** | **1С / Контур:** раздельные субсчета 62.02 и 62.01, учёт 76.АВ, ЭДО УПД 5.03 со строкой 5б<sup>4</sup>. **Odoo Accounting:** развязка инвойсов (account.move), платежей (account.payment) и транзитного счёта эквайринга (аналог 57.03) с партионной сверкой<sup>54</sup>. | **1С** при нарушении порядка проведения оплаты и реализации формирует «развёрнутое сальдо» одновременно на Дт 62.01 и Кт 62.02<sup>56</sup>; правки в закрытом периоде нарушают аудируемость. | Billium экспортирует ровно 5 непересекающихся AR-категорий с иммутабельным SHA-256 sourceFactRef; AiFina применяет Period Close Lock (ПБУ 22/2010 → 91.01/91.02 для закрытого года) и ежедневную сверку ОСВ счёта 62. |

## 2. Архитектура 4 классов квот (A–D) и Ed25519 EntitlementSnapshot

### 2.1. Ортогональные слоты Tariffler и маршрутизация 4 классов

Тарифное состояние аккаунта в apps/control-plane (entitlements) вычисляется из активных битемпоральных ревизий trf_assignment_revisions (valid tstzrange, known int8range, GiST EXCLUDE), разведённых по непересекающимся слотам slot. Базовый тариф занимает slot = 'plan' (priority = 100: solo → smb_pro → enterprise), задавая базовые булевы флаги, лимиты Class B/C/D и ежемесячный грант AI-кредитов. Отраслевые вертикали и модули коммерции подключаются независимо в слоты slot = 'app:construction', 'app:tenant_commerce', 'app:attendance' (priority = 200); все вертикали физически присутствуют в едином коде и Golden Template DB, но их HTTP-маршруты, MCP-инструменты и фоновые воркеры полностью гейтируются флагами vert.\*.enabled. Аддитивные пакеты мощностей размещаются в slot = 'addon:ai_pack', 'addon:storage', 'addon:seats_extra', 'addon:compliance_archive' (priority = 300), а точечные enterprise-исключения, пресеты provision-sim и принудительные блокировки при неоплате — в trf_overrides (local_block \| narrow_limit \| replace_rule, priority = 1000).

| **Класс** | **Ключи FlexCRM** | **Источник истины** | **Точка проверки (Hot Path)** | **Отказоустойчивость при недоступности Control Plane** |
|----|----|----|----|----|
| **Class A** (Feature Flags) | org.holding_mode, vert.construction.enabled, vert.tenant_commerce.enabled, tcom.inventory.enabled, vaulter.sheets, mcp.write.enabled | Tariffler (FeatureKind::Boolean) | Локальный Ed25519 EntitlementSnapshot (L1 memory → L2 Redis → L3 org.org_entitlement_cache) в HTTP/MCP Middleware + AzGuard::TariffEntitlementRestriction(exemptsSuperAdmin: false) | **Stale-While-Revalidate:** в окне expires_at..stale_until (15 мин..24 ч) доступ сохраняется с заголовком X-Entitlement-Cache-State: stale; после stale_until мутации платных слотов переходят в read-only. |
| **Class B** (Occupancy / Capacity) | org.seats.max, org.companies.max, ai.agents.max, vert.construction.objects.max | Tariffler SeatOccupancy (trf_seat_allocations) + \[UPSTREAM PR-6\] PoolMode::Capacity (trf_capacity_allocations) | Синхронный Wire-вызов в Control Plane на создании/активации сущности (0 обращений на read-path). Деактивация — синхронно с outbox-fallback. | **Fail-Closed:** создание/активация возвращает 503 Service Unavailable (urn:flexcrm:problem:control-plane-unavailable, retryable). Активные сессии не разрываются. |
| **Class C** (High-Cardinality Caps) | crm.deals.max (100k+), crm.contacts.max, crm.pipelines.max, tasks.templates.max | Лимит CoverageDecision::\$limitMinor в EntitlementSnapshot; факт в acc\_\<hex\> (org.org_entity_quota_counters) | Транзакционная проверка в БД аккаунта под pg_advisory_xact_lock (0 строк в центральной БД). | **Local Autonomous:** работает автономно по кэшированному limit_minor до stale_until. |
| **Class D** (Consumable & Gauge) | storage.gb.max (Vaulter), storage.legal_hold_bytes, ai.credits.monthly, vert.construction.smeta_runs.monthly | Tariffler StorageGauge (trf_gauge_samples) + FiniteGrants (trf_grants/trf_consents) + ControLLM | AI: 2-фазный Wire v2 (reserve_v2 → authorize_dispatch). Хранилище: проверка квоты на POST /files/upload-init + сэмплы time_weighted_avg/peak. | **Fail-Closed** для AI reserve_v2 (защита COGS) и новых загрузок сверх 60 с буфера; чтение, скачивание и удаление в Vaulter остаются открытыми. |

### 2.2. Протокол выпуска, подписи Ed25519 (RFC 8785 JCS) и доставки EntitlementSnapshot

Так как Tariffler::DecideAccess::decide() открывает транзакцию REPEATABLE READ в центральной БД, вызов на горячем пути API запрещён. Распространение прав выполняется через материализованный криптографически подписанный EntitlementSnapshot по следующему детерминированному алгоритму:

1.  **Атомарная материализация и bump policy_epoch:** Любая мутация trf_assignment_revisions, trf_overrides, trf_plan_terms или статуса подписки в той же транзакции центральной БД монотонно увеличивает policy_epoch (BIGINT) в entitlements.cp_entitlement_epoch_heads \[NEW/PROPOSED\] и вызывает батчевый \[UPSTREAM PR-2\] DecideAccess::decideMany() для всех ключей Class A и лимитов Class C (CoverageDecision::\$limitMinor).

2.  **Каноникализация RFC 8785 JCS и подпись Ed25519:** Объект payload сериализуется по RFC 8785 JCS со строгой сортировкой ключей по **UTF-16 code units (UTF-16-BE)**, а не по Unicode code points<sup>58</sup>; схема entitlement.snapshot.v1 дополнительно ограничивает все ключи ASCII-алфавитом (^\[a-z0-9\_.:-\]+\$) и полностью исключает числа с плавающей точкой (float)<sup>58</sup>. Detached-подпись **Ed25519** (RFC 8032) вычисляется над UTF-8 байтами JCS-строки активным ключом из entitlements.cp_signing_keys (status = 'active') и кодируется в lowercase hex (128 символов = 64 байта)<sup>60</sup>.

3.  **Запись и push-инвалидация вне транзакции (no-IO-in-TX):** Снимок фиксируется в entitlements.cp_entitlement_snapshots \[NEW/PROPOSED\] одновременно с событием entitlements.policy_epoch.bumped в trf_outbox. Воркер-ретранслятор после коммита записывает полный конверт в Redis (SET ent:snap:{account_id} \<json\> без TTL-вытеснения, noeviction; свежесть контролируется подписанными issued_at/expires_at/stale_until), публикует {account_id, policy_epoch, payload_sha256} в Redis Pub/Sub канал flexcrm:entitlements:invalidate и асинхронно реплицирует конверт в БД аккаунта org.org_entitlement_cache \[NEW/PROPOSED\].

4.  **Верификация и Anti-Rollback на Tenant Plane:** При чтении конверта из Redis, push-ретранслятора или pull-эндпоинта GET /internal/v1/entitlements/{account_id}/snapshot сервис Tenant Plane извлекает публичный ключ по signature.key_id из кольца ключей (active \| verify_only, окно перекрытия ротации ≥ 7 сут), пересчитывает JCS и верифицирует Ed25519-подпись (при ошибке — немедленный reject + P1 security alert), сверяет payload.account_id === current_tenant.account_id и записывает в org.org_entitlement_cache строго с предикатом WHERE EXCLUDED.policy_epoch \> org_entitlement_cache.policy_epoch, исключая откат к старой эпохе.

5.  **Безусловное исполнение в AzGuard:** Ограничение TariffEntitlementRestriction регистрируется с exemptsSuperAdmin(): false, поэтому даже company_owner не может обойти выключенный флаг Class A; доступ без тарифного флага открыт только к whitelisted маршрутам биллинга и самовосстановления (GET/POST /api/v1/billing/\*, POST /api/v1/org/seats/reconcile, POST /api/v1/exports/\*).

> Фрагмент кода
>
> sequenceDiagram\
> autonumber\
> participant CP as "Control Plane (Tariffler)"\
> participant DB_CP as "PG19 flexcrm_control"\
> participant OB as "Outbox Relay Worker"\
> participant REDIS as "Redis 7 (noeviction + PubSub)"\
> participant CELL as "Tenant Cell (crm-core / MCP)"\
> participant DB_T as "PG19 acc\_\<hex\> (org_entitlement_cache)"\
> \
> CP-\>\>DB_CP: "BEGIN TX: mutate trf_assignment_revisions + bump policy_epoch"\
> CP-\>\>DB_CP: "decideMany() -\> RFC8785 JCS -\> Ed25519 sign(key_id)"\
> CP-\>\>DB_CP: "INSERT cp_entitlement_snapshots + trf_outbox(policy_epoch.bumped)"\
> CP-\>\>DB_CP: "COMMIT"\
> OB-\>\>DB_CP: "Poll trf_outbox (outside TX)"\
> OB-\>\>REDIS: "SET ent:snap:{account_id} (no TTL) + PUBLISH invalidate"\
> OB-\>\>DB_T: "UPSERT org_entitlement_cache WHERE EXCLUDED.policy_epoch \> current"\
> \
> Note over CELL,DB_T: "Hot Read-Path (0 Control Plane RTT)"\
> CELL-\>\>REDIS: "GET ent:snap:{account_id}"\
> alt Redis Hit and now \<= expires_at\
> CELL-\>\>CELL: "Verify Ed25519(JCS(payload), key_id) -\> AzGuard allow/deny"\
> else Redis Miss or Control Plane Down\
> CELL-\>\>DB_T: "SELECT envelope FROM org.org_entitlement_cache"\
> CELL-\>\>CELL: "Verify Ed25519 + check now \<= stale_until (24h)"\
> alt Class A or C within stale_until\
> CELL-\>\>CELL: "Allow with X-Entitlement-Cache-State: stale + async pull"\
> else Class B or D mutation or past stale_until\
> CELL--\>\>CELL: "Fail-Closed: 503 RFC9457 control-plane-unavailable"\
> end\
> end

### 2.3. Архитектура Class C High-Cardinality Caps внутри БД аккаунта

Высококардинальные сущности (crm.deals.max, crm.contacts.max, crm.pipelines.max, tasks.templates.max) не могут храниться поштучно в центральной trf_seat_allocations из-за write-amplification на миллионах записей. Каждая БД аккаунта acc\_\<hex\> поддерживает компактную таблицу счётчиков org.org_entity_quota_counters \[NEW/PROPOSED\] (1 строка на metric_key) и исполняет транзакционный протокол без COUNT(\*) на горячем пути и без блокировки доменной таблицы crm.deals:

1.  Доменный обработчик считывает limit_minor (-1 = безлимит) и enforcement (hard \| soft) из локально верифицированного EntitlementSnapshot.

2.  Внутри доменной транзакции захватывается точечный транзакционный замок \`SELECT pg_advisory_xact_lock(hashtextextended('class_c_quota:' \|

\| \$metric_key, 0))(время удержания \< 2 мс; таблицаcrm.dealsостаётся открытой дляSELECT/UPDATE). 3. Выполняется PG 19 get-or-create с блокировкой строки INSERT INTO org.org_entity_quota_counters (metric_key, current_count) VALUES (\$metric_key, 0) ON CONFLICT (metric_key) DO SELECT FOR UPDATE RETURNING current_count\[cite: 62, 63\]. 4. Проверяется инвариантcurrent_count + delta \<= limit_minor(дляdelta = 1или батча импортаdelta = 500). При нарушении транзакция немедленно откатывается с HTTP 402 Payment Required (urn:flexcrm:problem:quota-entity-cap-exceeded). 5. При успехе выполняется UPDATE org.org_entity_quota_counters SET current_count = current_count + \$delta, updated_at = now() WHERE metric_key = \$metric_key, вставляются deltaдоменных записей и транзакция коммитится; любой откат доменной вставки автоматически откатывает и счётчик. 6. Операцииsoft-deleteи архивации декрементируютcurrent_count = GREATEST(0, current_count - deleted_rows)под тем же advisory-замком, а восстановление из архива проходит обратную проверку квоты. 7. ФоновыйClassCQuotaReconcilerраз в 6 часов (и после восстановления БД) выполняет index-only подсчётSELECT count(\*) FROM crm.deals WHERE deleted_at IS NULL AND is_archived = false, затем под pg_advisory_xact_lockфиксируетlast_drift_delta, выравнивает current_countи публикует метрикуflexcrm_quota_class_c_drift\`.

## 3. Семантика даунгрейда, Grace Period, Proration и Over-Quota API

Ключевой продуктовый и юридический инвариант FlexCRM — **строгий запрет автоматического удаления клиентских данных** при даунгрейде, истечении триала или неоплате (в противовес 50-дневному удалению порталов на Free-тарифе Bitrix24<sup>49</sup>, несовместимому с 5-летним сроком хранения первички по ст. 29 402-ФЗ<sup>64</sup>). Любое нарушение квот переводит затронутый контур в режим ограниченной записи (**Restricted Write / Read-Only**) с гарантированным доступом к чтению, экспорту и приведению потребления в соответствие лимиту.

### 3.1. Жизненный цикл подписки и grace-периодов

> Фрагмент кода
>
> stateDiagram-v2\
> \[\*\] --\> trialing : "ProvisionAccountCommand (14d trial)"\
> trialing --\> active : "Payment settled (Billium -\> Tariffler)"\
> trialing --\> grace_trial_expired : "Trial ends without payment (7d grace)"\
> grace_trial_expired --\> active : "Plan purchased"\
> grace_trial_expired --\> read_only_suspended : "Grace expired (0 data deletion)"\
> \
> active --\> active : "Mid-cycle UPGRADE (immediate proration + delta grant)"\
> active --\> downgrade_scheduled : "Voluntary DOWNGRADE (effective at period_end)"\
> downgrade_scheduled --\> active : "Period ends and usage \<= new limits"\
> downgrade_scheduled --\> grace_over_quota : "Period ends and usage \> new limits (14d remediation)"\
> grace_over_quota --\> active : "Admin reconciles usage OR upgrades back"\
> grace_over_quota --\> active_over_quota_restricted : "14d grace expired (auto-freeze excess)"\
> active_over_quota_restricted --\> active : "Usage reduced \<= limit OR upgrade"\
> \
> active --\> past_due_dunning : "Renewal payment failed (Dunning D+0, D+3, D+7, D+10)"\
> past_due_dunning --\> active : "Retry or manual payment succeeded"\
> past_due_dunning --\> read_only_suspended : "D+14 unpaid (write-lock, owner billing open)"\
> read_only_suspended --\> active : "Debt paid and subscription reactivated"\
> read_only_suspended --\> archived_export_only : "D+90 unpaid (cold archive, 402-FZ WORM intact)"\
> archived_export_only --\> active : "Account restored and plan paid"

### 3.2. Исчерпывающая матрица Over-Quota / Downgrade Semantics

| **Сценарий нарушения квоты** | **HTTP / RFC 9457 / MCP-код** | **Поведение Read / Export** | **Поведение Write / Mutations** | **Поведение MCP (2026-03-26) и Workers** | **Детерминированный путь выхода** |
|----|----|----|----|----|----|
| **1. org.companies.max** (5 юрлиц → лимит 1; org.holding_mode = false) | 402 urn:flexcrm:problem:quota-company-frozen (MCP isError: true) | Чтение и экспорт **всех 5 компаний** сохраняется под действующими L2 RLS ActiveRoleGrantCondition. Межкомпанийная консолидация заблокирована (402 feature-not-entitled). | Запись разрешена **только** в primary компанию (is_primary = true). Запись в остальные 4 (quota_freeze_status = 'read_only_over_quota') и создание новых компаний заблокированы. | MCP tools/call в замороженный company_id возвращает CallToolResult{isError: true, isRetryable: false}. Воркеры/триггеры замороженных юрлиц ставятся на паузу (paused_over_quota). | В 14-дневный grace админ выбирает primary (fallback: корневая компания nlevel(org_path) = 1 с активным company_owner); выход: апгрейд до Holding или архивация лишних компаний. |
| **2. org.seats.max** (30 активных юзеров → лимит 10) | 402 urn:flexcrm:problem:quota-seats-exceeded / 403 seat-frozen | Авторство, assigned_to, история сделок/задач и аудит-логи всех 30 юзеров **полностью сохраняются**. | Замороженные 20 юзеров (seat_state = 'frozen_over_quota') теряют доступ (сессии отзываются). Приглашение новых блокируется (SeatOccupancy::acquireSeat deny). **company_owner никогда не замораживается.** | MCP-токены замороженных юзеров отклоняются (403). Активные сотрудники могут переназначать их задачи. | В 14-дневный grace админ вызывает POST /api/v1/org/seats/reconcile. По истечении grace авто-отбор: company_owner → org_admin (created_at ASC) → остальные (last_active_at DESC). Выход: деактивация или addon:seats_extra. |
| **3. storage.gb.max** (Vaulter: 120 ГБ → 50 ГБ, вкл. файлы под Legal Hold 402-ФЗ) | 402 urn:flexcrm:problem:quota-storage-exceeded (413 при \> max-file-size; 423 при попытке удалить Legal Hold) | Просмотр, скачивание, аудит и **удаление не-Legal-Hold файлов** полностью **разрешены**. | Новые загрузки (POST /files, новые версии, вложения) заблокированы до storage.active_bytes \<= storage.gb.max. | MCP-инструменты загрузки возвращают isError: true. Воркер почтовых вложений сохраняет письмо с флагом attachment_skipped_quota. | **Развязка 402-ФЗ:** Vaulter шлёт в StorageGauge два раздельных сэмпла: storage.active_bytes (управляет write-block) и storage.legal_hold_bytes (WORM по ст. 29 402-ФЗ и ФСБУ 27/2021<sup>64</sup>, исключён из операционного write-block в рамках буфера комплаенса или addon:compliance_archive). Клиент удаляет обычные файлы/корзину либо докупает addon:storage. |
| **4. crm.deals.max** (8 000 сделок → лимит 5 000) | 402 urn:flexcrm:problem:quota-entity-cap-exceeded | Полное чтение, поиск и экспорт всех 8 000 сделок. | POST /crm/deals, импорт и восстановление из архива **заблокированы**. PATCH существующих сделок (вкл. won/lost), архивация и soft-delete **разрешены**. | MCP crm_create_deal возвращает isError: true (current_minor: 8000, limit_minor: 5000); crm_update_deal/crm_list_deals работают. | Архивация/удаление закрытых сделок ниже 5000 (обновляет org_entity_quota_counters) или апгрейд тарифа. |
| **5. Отключён вертикальный слот** (app:construction / app:tenant_commerce) | 402 urn:flexcrm:problem:feature-not-entitled | Данные вертикали **не удаляются**. Открыт GET (archive_read) и POST /api/v1/exports/vertical/{slot} (90 дн. читателям, бессрочно company_owner). | Все POST/PUT/PATCH/DELETE маршруты вертикали блокируются TariffEntitlementRestriction(exemptsSuperAdmin: false). | MCP tools/list скрывает write-инструменты отключённой вертикали; прямой вызов даёт isError: true. Воркеры вертикали пропускают аккаунт. | Повторная покупка слота app:\* мгновенно снимает read-only через policy_epoch. |
| **6. ai.credits + overdraft_consent** | 402 urn:flexcrm:problem:ai-credits-exhausted | Просмотр истории AI-диалогов, артефактов и расхода кредитов открыт. | overdraft_enabled = false: ControLLM reserve_v2 → reserve_denied. overdraft_enabled = true: списание идёт в trf_consent_windows до потолка овердрафта, затем hard stop. | MCP AI-инструменты возвращают isError: true с upgrade_hint: {sku: "addon:ai_pack"}. Пороги 80%/95% шлют webhook ai.credits.threshold_reached и заголовок X-AI-Credits-Remaining-Minor. | Покупка addon:ai_pack (мгновенный issueGrant), включение overdraft_consent с лимитом или плановый рефилл (FundingCalendar). |
| **7. Неоплата / read_only_suspended** | 402 urn:flexcrm:problem:account-suspended | Чтение и экспорт всех данных аккаунта сохраняются. | Блокируются все доменные мутации во всех сервисах (crm-core, office-files, comms-social, ai-gateway). Открыты **только** маршруты оплаты (billing/\*) и экспорта. | Все MCP write-инструменты возвращают isError: true; read-инструменты доступны при флаге suspended_read_allowed. | Оплата просроченного счёта в Billium → obligation.settled → снятие local_block override в Tariffler → bump policy_epoch. |

### 3.3. Политика Proration и Mid-Cycle переходов

Апгрейд тарифа в середине периода (**Mid-cycle Upgrade**) исполняется немедленно: Billium Schedule вычисляет прорацию по календарным дням в целых копейках (bigint minor, округление ROUND_HALF_UP через ext-bcmath) для полной прозрачности в российских Актах/УПД: credit_unused_minor = round_half_up(old_plan_minor \* remaining_days / total_period_days), charge_new_minor = round_half_up(new_plan_minor \* remaining_days / total_period_days), proration_delta_minor = charge_new_minor - credit_unused_minor (строго \> 0). После оплаты (или выставления B2B-инвойса с Net-условиями) Tariffler немедленно активирует новую ревизию trf_assignment_revisions и начисляет **дельта-грант AI-кредитов** max(0, new_plan_monthly_credits - old_plan_monthly_credits) (принцип доначисления разницы вместо двойного начисления всего пакета<sup>66</sup>), исключая арбитраж апгрейдами.

Добровольный даунгрейд (**Downgrade**) по умолчанию планируют в billium-schedule на current_period_end (downgrade_scheduled). Это полностью устраняет генерацию отрицательных инвойсов и корректировочных УПД в середине оплаченного цикла<sup>24</sup> и предотвращает рассинхронизацию налоговой базы НДС и кассовых чеков 54-ФЗ; немедленный даунгрейд доступен только в административном сценарии расторжения с возвратом (E2E-14) и явным УКД.

## 4. Контур ControLLM → Tariffler → Billium и возвраты (E2E-14)

### 4.1. Инварианты 2-фазного AI-биллинга и Host-Relay BillableFeed → usage.fact.v2

Взаимодействие AI-тарификации и биллинга строится без смешения ответственности доменов: ControLLM считает себестоимость и кредиты, Tariffler управляет балансами и окнами, а Billium превращает верифицированный overage в финансовые обязательства и первичные документы.

1.  **Оценка и 2-фазный резерв (ControLLM ↔ Tariffler Wire v2):** ControLLM валидирует Ed25519-подписанный RateCardSnapshot (0 HMAC, GIST valid_range), рассчитывает через ext-bcmath COGS (NUMERIC(30,8)) и биллируемые кредиты (billableCreditsMinor NUMERIC(38,0) с префлайт-капами \<= 10^15 micros и \<= 10^28 credit minor; аудио округляется вверх DualValuationCalculator::ceilMs(); три ConversionMode: reference_model_anchor, аддитивный cost_multiplier = 10000 + markupBps, explicit_per_model_weights; ограничение вывода OutputClampingCalculator). В cllm_metering_records (15-состояний ledger с PG BEFORE UPDATE триггером переходов, cllm_external_effect_intents, cllm_policy_accounts под FOR UPDATE) исполняется цепочка budget_preview → reserve_v2 → authorize_dispatch с обязательной проверкой **\$result-\>replayed === false** + CAS reserved → dispatching + ReceiptStore (fsync). В Tariffler соблюдается тотальный порядок блокировок **D6** (1. pg_advisory_xact_lock → 2. trf_reservations.id ASC → 3. trf_pools/balances ASC → 4. trf_grants.id ASC → 5. trf_pool_bindings/windows ASC → 6. ancestor_sublimit_id ASC → 7. trf_consent_windows.id ASC → 8. Outbox append) и \[UPSTREAM PR-7\] split-phase prepare\*()/executePrepared\*() (снимает ограничение UsageStore::outsideTransaction()). SweepReservations освобождает только held и никогда dispatching. Списание при capture_v2 / record_overdraft_v2 следует \[UPSTREAM PR-3\] ordered multi-pool spillover (trf_pool_binding_pools: промо с ближайшим expires_at → месячный грант тарифа → купленный addon:ai_pack → овердрафтный пул trf_consents с иерархическими саблимитами \[UPSTREAM PR-4\] coveragePath).

2.  **Закрытие окна и криптографическая аттестация (BillableFeedRelay):** По окончании биллингового окна \[window_start, window_end) Tariffler выдерживает **15-минутный completeness grace window** для завершения активных dispatching-запросов (аналог reporting grace в Orb/Metronome<sup>28</sup>), запечатывает trf_window_manifests и публикует Ed25519-подписанное событие usage.window_closed с полями space_id, account_id, window_id, window_start, window_end, prev_watermark, producer_seq_watermark, fact_count и взаимоисключающе facts_merkle_digest (fact_count \> 0) либо empty_window_proof_digest (fact_count == 0).

3.  **Верификация и приём в Billium (usage.fact.v2):** Хостовый ретранслятор apps/control-plane/Billing/Relay/BillableFeedRelay проверяет Ed25519-подпись usage.window_closed и непрерывность prev_watermark === last_observed_watermark. При fact_count \> 0 ретранслятор вычитывает все факты BillableFeed до producer_seq_watermark, пересчитывает бинарный SHA-256 Merkle-корень по JCS-листьям (при несовпадении с facts_merkle_digest — немедленный **HARD ABORT** и P1-алерт) и записывает факты в Billium по \[UPSTREAM PR-1\] spec 2027-01 (unit = 'credit', ключ идемпотентности \`sha256(space_id \|

\| ':' \| \| window_id \| \| ':' \| \| movement_id), таблицы Group B billium_usage\_\*под RLSseller_ref + environment). При fact_count == 0пустой батч \*\*никогда\*\* не засчитывается как нулевое потребление: Relay верифицируетempty_window_proof_digest = SHA256(JCS({space_id, window_id, window_start, window_end, prev_watermark, producer_seq_watermark, fact_count: 0, open_dispatching_count: 0}))и фиксирует нулевую аттестацию вbillium_feed_observation_command(RLS Group C,installation_ref), разблокируя финализацию инвойса. 4. \*\*Обработка опоздавших событий (reconciled_overdraft/CorrectUsage):\*\* Если запись cllm_metering_recordsпереходит изunknownвreconciled_overdraftуже послеusage.window_closed, применяется детерминированное правило: внутри 24-часового draft-окна инвойса Billium\[cite: 27, 32\] корректирующий фактusage.fact.v2 (correction_kind = 'late_reconciliation') пересчитывает черновик до выпуска УПД; после финализации УПД суммы \<= 50 000 коп (500 ₽) на активной подписке переносятся (roll-forward) в следующий открытый период отдельной строкой корректировки за прошлый месяц \[cite: 67\], а суммы \> 500 ₽или события по закрытой подписке формируют \*\*УКД (корректировочный УПД)\*\* к исходномуbillium_document_legal.id(на увеличение при доначислении либо на уменьшение приrefund_v2/platform_absorbed\`).

> Фрагмент кода
>
> sequenceDiagram\
> autonumber\
> participant CLLM as "ControLLM (cllm_metering_records)"\
> participant TRF as "Tariffler (FiniteGrants + BillableFeed)"\
> participant RELAY as "Host Relay (BillableFeedRelay)"\
> participant BIL as "Billium (Usage + Rating + Schedule)"\
> \
> CLLM-\>\>TRF: "Wire v2: reserve_v2 (Lock Order D6 + PR-7 split-phase)"\
> TRF--\>\>CLLM: "reservation_id (status=held)"\
> CLLM-\>\>TRF: "authorize_dispatch (assert replayed===false + CAS-\>dispatching)"\
> Note over CLLM: "LLM Provider Call + ReceiptStore fsync"\
> CLLM-\>\>TRF: "capture_v2 / record_overdraft_v2 (PR-3 multi-pool spillover)"\
> \
> Note over TRF: "End of window + 15m completeness grace"\
> TRF-\>\>TRF: "Seal trf_window_manifests + Ed25519 sign(usage.window_closed)"\
> TRF-\>\>RELAY: "Outbox: usage.window_closed (watermark, merkle_or_empty_proof)"\
> RELAY-\>\>RELAY: "Verify Ed25519 signature + watermark continuity"\
> alt fact_count \> 0\
> RELAY-\>\>TRF: "Fetch facts \<= producer_seq_watermark"\
> RELAY-\>\>RELAY: "Recompute Merkle Root === facts_merkle_digest"\
> RELAY-\>\>BIL: "Ingest usage.fact.v2 (unit='credit', spec 2027-01, Group B)"\
> else fact_count == 0\
> RELAY-\>\>RELAY: "Verify empty_window_proof_digest and open_dispatching_count==0"\
> RELAY-\>\>BIL: "Record zero-usage attestation (billium_feed_observation_command)"\
> end\
> BIL-\>\>BIL: "24h invoice draft grace -\> finalize Invoice + UPD 5.03"\
> \
> Note over CLLM,BIL: "Late Event After Window Close (unknown -\> reconciled_overdraft)"\
> CLLM-\>\>TRF: "record_overdraft_v2 (late_reconciliation)"\
> TRF-\>\>RELAY: "Emit late usage adjustment event"\
> alt Invoice still draft (\<=24h)\
> RELAY-\>\>BIL: "Append usage.fact.v2 to draft invoice"\
> else Invoice and UPD finalized\
> RELAY-\>\>BIL: "\<=500 RUB & active -\> roll-forward; \>500 RUB or closed -\> UKD"\
> end

### 4.2. Транзакционная механика Pre-PSP Refund Freeze (E2E-14)

При возврате AI-пака или предоплаченного тарифа протокол E2E-14 устраняет гонку параллельного расходования кредитов до ответа платёжного шлюза и учитывает инвариант GrantLedger::voidGrant(), который всегда списывает 100% остатка гранта:

1.  **Подтверждение оплаты:** Commerz Central верифицирует факт оплаты строго по иммутабельному событию cmz_order_events WHERE type = 'payment_state_changed' AND data-\>\>'to' = 'paid' (никогда по мутабельному orders.status).

2.  **Pre-PSP заморозка в Tariffler:** BilliumPaymentGateway::refund() до вызова PSP вызывает Tariffler::prepareRefundFreeze(grant_id, R, refund_command_id). В транзакции по порядку блокировок D6 (trf_pools/balances → trf_grants) рассчитывается available_unused = grant.remaining_minor - active_holds - existing_freezes. Если R \> available_unused, возвращается 409 Conflict (urn:flexcrm:problem:refund-exceeds-unused-balance) без вызова PSP; иначе вставляется запись entitlements.trf_grant_freezes \[NEW/PROPOSED\] (status = 'frozen', frozen_minor = R), уменьшающая доступный для reserve_v2 остаток.

3.  **Исполнение возврата в Billium:** Внутри DatabaseOperationRunner::run() (transactionLevel() === 0) проверяется FinancialAdmissionToken (TTL \<= 300s), фиксируется refund-интент, а сетевой вызов PaymentDriver::refund(idempotency_key) выполняется строго вне DB-транзакции (no-IO-in-TX).

4.  **Финализация RefundStatus::Succeeded:** Billium фиксирует факт cash_out, пробивает чек 54-ФЗ Возврат прихода (tag 1054 = 2)<sup>68</sup> и при закрытой реализации выпускает УКД на уменьшение. В Tariffler в **одной транзакции** (D6) исполняется: GrantLedger::voidGrant(old_grant_id) (аннулирует 100% unused), при reissue = unused - R \> 0 вызывается \`GrantLedger::issueGrant(amount = reissue, expires_at = old_grant.expires_at, pool_id = old_grant.pool_id, source_ref = 'refund_reissue:' \|

\| refund_command_id), статус trf_grant_freezesпереводится вcommitted, и инкрементируется policy_epoch. 5. \*\*Откат RefundStatus::Failedи удержаниеRefundStatus::Unknown:\*\* При терминальном отказе PSP вызывается releaseFreeze(refund_command_id) (status = 'released'), восстанавливая R кредитов. При неопределённом статусе (Unknown: timeout/5xx) заморозка \*\*остаётся заблокированной\*\*, пока ProviderAbsenceVerifier(UTC микросекунды) не подтвердит исход или не выпуститAbsenceCertificate(404, timeout или статусcanceledсами по себе не признаютсяAbsenceCertificate\`).

Верифицированный контрольный пример E2E-14 (1 000 000 credit minor = 12 200,00 ₽ с НДС 22%, израсходовано 40% = 400 000, остаток unused = 600 000)<sup>70</sup>: при возврате 100% неиспользованного остатка (R = 600 000, 60%) сумма возврата равна 732 000 коп (7 320,00 ₽, в т.ч. НДС 22/122 = 132 000 коп / 1 320,00 ₽, нетто 600 000 коп), voidGrant() списывает 600 000, reissue = 0; при частичном возврате R = 300 000 из 600 000 сумма возврата равна 366 000 коп (3 660,00 ₽, НДС 66 000 коп), voidGrant() списывает 600 000 с одновременным issueGrant(300 000) и сохранением исходного expires_at.

> Фрагмент кода
>
> sequenceDiagram\
> autonumber\
> participant CMZ as "Commerz Central (flex1.ru)"\
> participant GW as "BilliumPaymentGateway::refund()"\
> participant TRF as "Tariffler (GrantLedger + Freezes)"\
> participant BIL as "Billium Execution + FAT"\
> participant PSP as "External PSP + 54-FZ KKT"\
> \
> CMZ-\>\>CMZ: "Verify paid_at from cmz_order_events (to='paid')"\
> CMZ-\>\>GW: "refund(order_id, refund_credits_R, amount_minor)"\
> GW-\>\>TRF: "prepareRefundFreeze(grant_id, R, refund_cmd_id) \[Lock D6\]"\
> alt R \> (remaining - active_holds)\
> TRF--\>\>GW: "409 Conflict (refund-exceeds-unused-balance)"\
> GW--\>\>CMZ: "Abort BEFORE PSP call"\
> else Sufficient unused credits\
> TRF--\>\>GW: "Freeze committed (trf_grant_freezes.status='frozen')"\
> GW-\>\>BIL: "Verify FinancialAdmissionToken (FileSecrets, TTL\<=300s)"\
> BIL-\>\>PSP: "PaymentDriver::refund(idempotency_key) \[outside DB TX\]"\
> alt RefundStatus::Succeeded\
> PSP--\>\>BIL: "Refund settled"\
> BIL-\>\>PSP: "FiscalDriver: Receipt 'Возврат прихода' (tag 1054=2)"\
> BIL-\>\>TRF: "TX \[Lock D6\]: voidGrant(old) + if(unused-R\>0) issueGrant(unused-R, old.expires_at)"\
> TRF--\>\>GW: "Freeze committed + policy_epoch bumped"\
> else RefundStatus::Failed (terminal)\
> PSP--\>\>BIL: "Declined / AbsenceCertificate verified"\
> BIL-\>\>TRF: "releaseFreeze(refund_cmd_id)"\
> TRF--\>\>GW: "Credits restored to spendable balance"\
> else RefundStatus::Unknown (timeout / 5xx)\
> Note over TRF,BIL: "Freeze STAYS LOCKED until ProviderAbsenceVerifier confirms Succeeded or AbsenceCertificate"\
> end\
> end

## 5. Витрина Commerz (flex1.ru) + Billium + РФ Налоги 2026+ и 54-ФЗ

### 5.1. Интеграция Commerz Central (flex1.ru) ↔ Billium и Multi-Seller ORD-01

В apps/control-plane (flexcrm_control) пакет axiomasoft/commerz подключается в строго ограниченном профиле: **core + pricing + promotions + sales** плюс **\[UPSTREAM PR ORD-01\]** (cart_placements / order_groups). Подключение commerz-subscriptions в Control Plane **жёстко запрещено** (проверяется CI/Deptrac/composer-гейтом), чтобы полностью исключить дублирование billium-schedule.

Для маркетплейса вертикалей и аддонов одна корзина на flex1.ru способна объединять позиции разных юридических лиц-продавцов: например, базовый план SMB Pro и пакет AI Credits 1M от ООО «ФлексСРМ» (seller_flexcrm_llc, ОСНО 22% либо льгота реестра ПО 149-НК) вместе с отраслевой вертикалью app:construction от партнёра (seller_partner_stroy_llc, УСН НДС 5%). Расширение ORD-01 расщепляет единую корзину (cart_placements) на изолированные cmz_order_groups по seller_ref. Каждая order_group создаёт в Billium независимые расписания, обязательства, инвойсы и закрывающие документы строго в своём RLS-скоупе seller_ref, обеспечивая юридическую чистоту раздельных УПД 5.03 и налоговых режимов. При оплате картой используется сплит-эквайринг либо агентский чек 54-ФЗ с тегами 1222 (признак агента) и 1226 (ИНН поставщика-партнёра); при безналичной оплате B2B выставляется отдельная Проформа (DocumentType::Proforma) на каждый seller_ref.

> Фрагмент кода
>
> flowchart TB\
> subgraph CP_STORE\["Commerz Central (flex1.ru: core+pricing+promotions+sales+ORD-01; NO commerz-subscriptions)"\]\
> CART\["Unified Cart (cart_placements)"\]\
> OG1\["order_group \#1: seller_flexcrm_llc (Plan + AI Pack)"\]\
> OG2\["order_group \#2: seller_partner_stroy_llc (app:construction)"\]\
> OEV\["cmz_order_events (paid_at ONLY from payment_state_changed-\>paid)"\]\
> CART --\> OG1\
> CART --\> OG2\
> OG1 --\> OEV\
> OG2 --\> OEV\
> end\
> \
> subgraph BIL\["Billium (standalone-billium, schema billing, /billium/v1/\* seam)"\]\
> SCHED\["billium-schedule (RLS D1: recurring, dunning, proration)"\]\
> TAX\["Host Adapters: TaxSnapshotPort + DocumentTaxSnapshotPort"\]\
> EXEC\["billium-execution (RLS A + FinancialAdmissionToken outside DB)"\]\
> DOCS\["billium-documents (RLS B: UPD 5.03, Act, UKD, Proforma)"\]\
> ACC\["AccountingMapper (5 disjoint fact kinds)"\]\
> OG1 --\>\|"Obligation / Schedule (seller_flexcrm_llc)"\| SCHED\
> OG2 --\>\|"Obligation / Schedule (seller_partner_stroy_llc)"\| SCHED\
> SCHED --\> TAX\
> TAX --\> EXEC\
> EXEC --\> DOCS\
> DOCS --\> ACC\
> EXEC --\> ACC\
> end\
> \
> subgraph TRF_BOX\["Tariffler (schema entitlements)"\]\
> ASSIGN\["trf_assignment_revisions (slot='plan', 'app:construction')"\]\
> GRANTS\["trf_grants (AI Pack + monthly allowance)"\]\
> SNAP\["Ed25519 EntitlementSnapshot (policy_epoch++)"\]\
> OEV --\>\|"Verified paid_at"\| ASSIGN\
> OEV --\>\|"Verified paid_at"\| GRANTS\
> SCHED --\>\|"Renewal / Upgrade / Dunning"\| ASSIGN\
> ASSIGN --\> SNAP\
> GRANTS --\> SNAP\
> end\
> \
> ACC --\>\|"AsyncAPI 3.0 + Pull Cursor"\| AIFINA\["AiFina (Russian GL)"\]

### 5.2. Матрица налогообложения РФ 2026–2027 (TaxSnapshotPort + DocumentTaxSnapshotPort)

В Billium два налоговых порта имеют намеренно несовместимые контракты resolve(): **TaxSnapshotPort** рассчитывает оценочный налог на этапе рейтингования, корзины и расписания, а **DocumentTaxSnapshotPort** вызывается при финализации юридического документа или кассового чека, использует DocumentTaxArithmetic::calculate() (целые копейки + ext-bcmath) и определяет ставку строго по дате возникновения налоговой базы (п. 1 ст. 167 НК РФ: дата получения аванса для авансового СФ/чека либо дата оказания услуг/передачи прав для УПД/Акта)<sup>71</sup>.

| **Режим продавца (seller_tax_profile)** | **Пороги дохода (2026 / 2027) и нормативка** | **Ставка при реализации** | **Расчётная ставка (аванс / inclusive)** | **Тег 1199 ФФД 1.2 (Прямая / Расч.)** | **Вычет авансового НДС (76.АВ)** | **Закрывающий документ** |
|----|----|----|----|----|----|----|
| **ОСНО (общая)** | Без порога; 425-ФЗ от 28.11.2025, действует с 2026-01-01<sup>1</sup> | **22%** | **22/122** | 11 / 12<sup>73</sup> | **Да** (при реализации и возврате аванса)<sup>1</sup> | УПД 5.03 Статус 1 (строка 5б обязательна с 2026-04-01<sup>5</sup>) |
| **Льгота реестра ПО** | пп. 26 п. 2 ст. 149 НК РФ (сохранена в 2026, применяется автоматически без права отказа<sup>10</sup>) | **Без НДС** | **Без НДС** | 6 / 6<sup>73</sup> | Нет (НДС = 0) | УПД 5.03 Статус 2 или PDF Акт передачи прав |
| **УСН освобождение (usn_exempt)** | \<= 20 млн ₽ (заморожен на **2026–2029** по 228-ФЗ от 04.07.2026; 15 млн с 2030, 10 млн с 2031<sup>7</sup>) | **Без НДС** (автоматически, без уведомления<sup>9</sup>) | **Без НДС** | 6 / 6<sup>73</sup> | Нет | УПД 5.03 Статус 2 (СФ не выставляется<sup>76</sup>) |
| **УСН спецставка 5% (usn_vat_5)** | Вход на 2026 по доходу 2025: 20..250 млн ₽; внутри 2026 (дефл. 1,090): \> 20..\<= 272,5 млн ₽<sup>77</sup>; 2027 (дефл. 1,153): \<= 288,25 млн ₽<sup>9</sup>. Старт с 1-го числа **следующего** месяца<sup>77</sup>. | **5%** (лок 12 кв.; впервые в 2026 — отказ в первые 4 кв.<sup>77</sup>) | **5/105**<sup>79</sup> | 7 / 9<sup>73</sup> | **Да!** (Входящий НДС поставщиков запрещён, но авансовый 76.АВ при отгрузке/возврате разрешён, Методрек. ФНС 2026 п. 13<sup>79</sup>) | УПД 5.03 Статус 1 (со строкой 5б<sup>82</sup>) |
| **УСН спецставка 7% (usn_vat_7)** | Вход по 2025: 250..450 млн ₽; внутри 2026: \> 272,5..\<= 490,5 млн ₽<sup>77</sup>; 2027: \> 288,25..\<= 518,85 млн ₽<sup>9</sup>. Превышение потолка → 22% с 1-го числа **текущего** месяца<sup>9</sup>! | **7%** (выборочно выставлять 22% запрещено<sup>72</sup>) | **7/107**<sup>79</sup> | 8 / 10<sup>73</sup> | **Да!** (при отгрузке и возврате аванса<sup>80</sup>) | УПД 5.03 Статус 1 (со строкой 5б<sup>82</sup>) |
| **УСН общая 22% (usn_vat_22)** | \> 20 млн ₽, добровольный выбор общей ставки (с правом на вычет входного НДС)<sup>2</sup> | **22%** | **22/122** | 11 / 12<sup>73</sup> | **Да** | УПД 5.03 Статус 1 (со строкой 5б) |
| **Переход 2025 → 2026 (Письмо ФНС СД-4-3/11802@)** | Аванс до 2025-12-31 (20/120, тег 3), реализация с 2026-01-01 (22%, тег 11 или 22/122, тег 12)<sup>85</sup> | **22%** (реализация 2026); **20%** (УКД к отгрузкам 2025<sup>85</sup>) | 20/120 (аванс 2025) / 22/122 (доплата/выделение в 2026<sup>69</sup>) | 1 / 3 (только возвраты и коррекции 2025<sup>69</sup>) | Вычет **всей суммы** авансового НДС 20/120 в квартале реализации 2026<sup>1</sup> | УПД 5.03 Статус 1 со ставкой 22% и ссылкой на авансовый СФ 2025 в строке 5б<sup>52</sup> |

Верифицированный расчёт переходного периода для годовой SaaS-подписки 120 000,00 ₽ (аванс в декабре 2025 с НДС 20/120 = 20 000,00 ₽, оказание услуг 2026-01-01..2026-12-31, 12 помесячных УПД)<sup>70</sup>: при договорной оговорке «цена 100 000,00 ₽ + НДС по ставке НК РФ» (Вариант A) доплата 2 000,00 ₽, полученная **после** 2026-01-01, квалифицируется как чистый НДС (тогда как доплата **до** 2026-01-01 считается дополнительным авансом с расчётным НДС 20/120<sup>71</sup>), итоговая реализация 122 000,00 ₽, НДС 22% = 22 000,00 ₽, вычет 20 000,00 ₽, к доплате в бюджет 2 000,00 ₽. При фиксированной цене 120 000,00 ₽ с НДС без доплаты покупателя (Вариант B — отказ контрагента, B2C или 44-ФЗ<sup>1</sup>) продавец выделяет НДС по ставке 22/122 за счёт своей маржи (-1 639,34 ₽): за год НДС = 21 639,34 ₽, нетто-выручка = 98 360,66 ₽; помесячно (10 000,00 ₽/мес) в месяцах 1–11: НДС 1 803,28 ₽, нетто 8 196,72 ₽, вычет авансового НДС 1 666,67 ₽ (10 000 \* 20/120), чистый НДС к уплате 136,61 ₽/мес, а в 12-м месяце замыкающее округление: НДС 1 803,26 ₽, нетто 8 196,74 ₽, вычет 1 666,63 ₽, к уплате 136,63 ₽ (годовые контрольные суммы сходятся до копейки)<sup>70</sup>.

### 5.3. Матрица фискализации 54-ФЗ (строго ФФД 1.2) и закрывающих документов

Приказом ФНС от 04.09.2026 № ЕД-1-20/658@ с 2027-03-01 обновляются реквизиты чеков (единая структура чека коррекции, коды АУСН, а также тег 1234 «сведения обо всех безналичных оплатах», вводимый в схему с обязательностью со срока, установленного законодательством о ККТ<sup>12</sup>), а с **2027-09-01** форматы ФФД 1.05 и 1.1 утрачивают силу<sup>12</sup>. Хостовый FiscalDriver Billium (6 методов) изначально реализует исключительно **ФФД 1.2** (tag 1209 = 4)<sup>92</sup> с поддержкой тега 1234 за feature-флагом даты вступления в силу.

| **Канал оплаты и контрагент** | **Нужна ККТ (54-ФЗ)?** | **Этап 1: Оплата (теги 1054 / 1214 / 1212)** | **Этап 2: Закрытие периода / УПД (теги 1054 / 1214 / 1215)** | **Этап 3: Возврат (E2E-14)** | **Юридические документы (Billium PR-2)** |
|----|----|----|----|----|----|
| **B2B безнал (р/с → р/с)** | **Нет** (п. 9 ст. 2 54-ФЗ<sup>93</sup>) | Чек не формируется. | Чек не формируется. | Чек не формируется. | Proforma (Счёт) → Авансовый СФ (в 5 дн. при НДС) → **УПД 5.03** (Статус 1 со строкой 5б / Статус 2) через ЭДО<sup>4</sup>. |
| **B2B корп. карта онлайн (интернет-эквайринг)** | **Политика: Да** (Письмо Минфина № 30-01-15/64228 освобождает дистанционную оплату корп. картой без предъявления, но карта подотчётного лица приравнивается к B2C<sup>95</sup>; из-за отсутствия гарантии типа карты у PSP безопаснее фискализировать с тегами 1227/1228) | 1054=1 (Приход), 1214=1 (Предоплата 100%, подписка) или 1214=3 (Аванс, AI-баланс), 1212=10 (Платёж)<sup>68</sup>, 1199=12/9/10/6. | 1054=1, 1214=4 (Полный расчёт), 1212=4 (Услуга) или 9 (РИД)<sup>97</sup>, зачёт в **1215**<sup>68</sup>, 1199=11/7/8/6. (Единый месячный чек для B2B запрещён<sup>68</sup>!) | 1054=2 (Возврат прихода), 1214=1/3 (возврат предоплаты) или 4 (возврат закрытого)<sup>68</sup>. | УПД 5.03 (строка 5 — реквизиты чека, строка 5б — авансовый СФ<sup>52</sup>) + при возврате закрытого — УКД. |
| **B2B СБП (QR)** | **Конфигурируемо (default: Да)** (коллизия: ФНС № ЗГ-2-20/5068@ требует ККТ<sup>99</sup>, Минфин № 30-01-15/60743 и ЦБ освобождают<sup>100</sup>; отключается только на выделенном B2B-СБП рельсе с банковской проверкой ИНН) | Аналогично B2B корп. карте при fiscalize_b2b_sbp = true. | Аналогично B2B корп. карте. | Аналогично. | УПД 5.03 через ЭДО. |
| **B2C (Физлицо: карта, СБП, рекуррент)** | **Да (строго)**<sup>68</sup> | В момент оплаты: 1054=1, 1214=1 (подписка) или 1214=3 (пополнение баланса), 1212=10, отправка на email/телефон<sup>68</sup>. | В конце периода: 1054=1, 1214=4 (Полный расчёт), 1212=4 или 9, зачёт в **1215**. **Разрешён единый месячный чек** (п. 2.1 ст. 1.2 54-ФЗ для эл. услуг по ст. 174.2 НК РФ<sup>68</sup>). | 1054=2 (Возврат прихода); при возврате операций 2025 г. — ставка 20% (1199=1, Письмо ФНС № АБ-4-20/11248@<sup>69</sup>). | Оферта + электронные чеки (PDF-копии через DocumentRenderer). |

При генерации юридических документов (\[UPSTREAM PR-2\] DocumentType::Act, DocumentType::UniversalTransfer, опционально DocumentType::Proforma) первичный ключ billium_document_legal.id обязан быть BIGINT GENERATED ALWAYS AS IDENTITY (не UUID). Хостовый DocumentRenderer формирует XML УПД 5.03 (валидация XSD ФНС, элемент СопрДокФХЖ для строки 5б<sup>104</sup>) и PDF-представление, вычисляет криптографический content_sha256 и выполняет локальный binding хэша к записи документа **до** вызова StoreRenderBlob::store().

### 5.4. Чеклист безопасности FinancialAdmissionToken и 8-групповой RLS Billium

1.  **Изоляция FinancialAdmissionToken строго вне БД:** Подписанный токен (TTL \<= 300s) содержит (installation_ref, environment: 'test'\|'live', deploymentGeneration, attachmentGeneration, authorityEpoch, issued_at, expires_at) и поставляется через FileSecrets (смонтированный tmpfs / Vault Agent файл, **никогда** в БД и **никогда** в резервных копиях). Оркестратор ротирует токен каждые 120 с.

2.  **Гарантия блокировки PSP после PITR-восстановления:** При подъёме БД flexcrm_control из вчерашнего PITR-бэкапа (или клонировании в staging) значения (attachment_generation, authority_epoch) в billium_installation_state расходятся с актуальным FinancialAdmissionToken из FileSecrets (либо в staging отсутствует live-токен). Проверка внутри DatabaseOperationRunner::run() немедленно блокирует PaymentDriver (9 методов) и FiscalDriver (6 методов) до выхода во внешнюю сеть.

3.  **Запрет FORCE ROW LEVEL SECURITY на billium\_\*:** Все 152 таблицы billium\_\* используют **ENABLE ROW LEVEL SECURITY БЕЗ FORCE**. Роль-владелец billing_migrator обходит RLS для миграций; роль billing_runtime имеет **0 прямых DML-привилегий** на ledger-таблицы (только SELECT и EXECUTE на 20 SECURITY DEFINER функций LedgerPrivileges).

4.  **Два PG-пула и инвариант root-only:** Billium использует раздельные пулы connection и outbox.maintenance_connection, оба с PDO::ATTR_DISABLE_PREPARES =\> true и аутентификацией SCRAM-SHA-256<sup>105</sup>. DatabaseOperationRunner::run() проверяет transactionLevel() === 0, выставляет SET LOCAL GUC-переменные и строго соблюдает 22-уровневый LockRank DAG.

5.  **Точное соблюдение предикатов всех 8 RLS-групп:** Group A (58 таблиц: installation_ref + seller_ref + environment); **Group B (50 таблиц — все 11 billium_document\_\* и 10 billium_usage\_\*: ТОЛЬКО seller_ref + environment, колонка installation_ref отсутствует!)**; Group C (5 таблиц: installation_ref ONLY); D1 (11 таблиц rating\_\*/schedule\_\*: seller_ref); D2a (3 таблицы: JSONB source_scope); D2b (2 таблицы: routing_scope_key); D3 (20 дочерних таблиц: parent-FK EXISTS); D4 (3 глобальные control-plane таблицы).

6.  **Секреты провайдеров:** В БД хранятся исключительно URI-ссылки SecretRef (secret://\<provider\>/\<path\>), разрешаемые в рантайме вне DB-транзакции.

## 6. Граница AR → GL (Billium AccountingMapper → AiFina) и проводки РФ

### 6.1. Контракт 5 непересекающихся категорий фактов и детерминированный sourceFactRef

Billium является строго AR subledger и не содержит российского Плана счетов, книг покупок/продаж, счёта 98.01 или процедур закрытия финансового результата. Через AccountingMapper / AccountingConsumer он публикует в AiFina ровно пять строго непересекающихся категорий фактов (AccountingFactKind), доступных одновременно через push-поток AsyncAPI 3.0 и гарантированный pull-курсор GET /api/v1/aifina/facts?seller_ref=...&after_seq=... (billing.cp_aifina_export_cursors \[NEW/PROPOSED\]):

| **fact_kind** | **Источник в Billium** | **Влияет на регистры НДС (68.02 / 76.АВ)?** | **Назначение в AiFina (GL)** |
|----|----|----|----|
| cash_in | Финализированный входящий платёж (billium_payment_settlement: р/с, карта, СБП) | **Да** (авансовый НДС 76.АВ → 68.02 при предоплате, если продавец — плательщик НДС) | Денежные поступления (51/57.03 ↔ 62.02 либо 62.01 при постоплате) + Книга продаж КВО 02. |
| cash_out | Финализированный возврат/чарджбэк (billium_refund_settlement) | **Да** (вычет авансового НДС 68.02 → 76.АВ при возврате аванса, п. 5 ст. 171 НК РФ<sup>74</sup>) | Выбытие ДС (62.02/62.01 ↔ 51/57.03) + Книга покупок КВО 22. |
| receivable | Финализированный юридический документ (billium_document_legal: УПД, Акт, УКД +/-, исправ. УПД) | **Да** (начисление 90.03 → 68.02, вычет/доначисление по УКД) | Признание дебиторки и выручки (62.01 ↔ 90.01 / 98.01 / 91.01 / 91.02) + Книга продаж (01) / покупок (18). |
| noncash_allocation | Зачёт аванса, кредит-ноты или промо-кредита (billium_allocation) | **Да** для денежного аванса (68.02 → 76.АВ); **Нет** для внеценового ретро-бонуса | Закрытие аванса (62.02 → 62.01) + Книга покупок КВО 22 (графа 7а ← УПД отгрузки<sup>52</sup>). |
| noncash_exposure | Начисленный незакрытый AI overage / резерв сомнительных долгов | **Нет (0 влияния на НДС!)** | Управленческий/промежуточный accrual (62.НВ / 63), авто-сторнируемый при выпуске receivable. |

Идемпотентность AiFina обеспечивается уникальным ограничением UNIQUE (seller_ref, source_fact_ref), где source_fact_ref = "sha256:" + lower_hex(SHA256(RFC8785_JCS(key))) вычисляется исключительно из 8 неизменяемых полей (без created_at, exported_at, display_number или изменяемых статусов). Эталонный CI-вектор (sourceFactRef = sha256:999e382c5ce51499c26e70f7c114e480591cebdd5a2d53642d038ec4fb72ce35<sup>70</sup>):

> JSON
>
> {"environment":"live","fact_kind":"cash_in","installation_ref":"inst_flexcrm_ru_prod","schema_version":"aifina.accounting_fact.v1","seller_ref":"seller_flexcrm_llc","source_entity_id":"019ab123-4567-7000-8000-000000000042","source_entity_type":"billium_payment_settlement","source_event_seq":1}

### 6.2. Матрица типовых российских бухгалтерских проводок в AiFina

<table>
<colgroup>
<col style="width: 16%" />
<col style="width: 16%" />
<col style="width: 16%" />
<col style="width: 16%" />
<col style="width: 16%" />
<col style="width: 16%" />
</colgroup>
<thead>
<tr>
<th><strong>№</strong></th>
<th><strong>Сценарий хозяйственной операции</strong></th>
<th><strong>Категория факта Billium</strong></th>
<th><strong>Проводки в AiFina (Дт / Кт)</strong></th>
<th><strong>Сумма и налоговая логика</strong></th>
<th><strong>Налоговый регистр РФ</strong></th>
</tr>
<tr>
<th><strong>1a</strong></th>
<th>Аванс от клиента по безналу (р/с, ОСНО 22% или УСН 5%/7%)</th>
<th>cash_in (payment_channel = 'bank_wire', is_advance = true)</th>
<th><p>Дт 51 — Кт 62.02</p>
<p>Дт 76.АВ — Кт 68.02</p></th>
<th><p>Gross (100%)</p>
<p>НДС расч. (22/122, 5/105, 7/107; для exempt проводка 76.АВ не формируется)<sup>71</sup></p></th>
<th>Книга продаж, КВО 02 (авансовый СФ); КУДиР доходы (УСН, за вычетом НДС<sup>74</sup>).</th>
</tr>
<tr>
<th><strong>1b</strong></th>
<th>Аванс картой / СБП (интернет-эквайринг) + выписка банка</th>
<th>cash_in (payment_channel = 'card_acquiring') + банковская выписка в AiFina</th>
<th><p>Дт 57.03 — Кт 62.02</p>
<p>Дт 76.АВ — Кт 68.02</p>
<p>(в AiFina по выписке: Дт 51 — Кт 57.03; комиссия банка с НДС 22% с 2026-01-01: Дт 60.02 — Кт 57.03, Дт 91.02 — Кт 60.01, Дт 19.04 — Кт 60.01<sup>106</sup>)</p></th>
<th><p>Gross (100%)</p>
<p>НДС расч. (22/122 / 5/105 / 7/107)</p></th>
<th>Книга продаж, КВО 02 (или сводная справка 54-ФЗ для B2C); вычет входного НДС 22% по УПД эквайера на ОСНО<sup>107</sup>.</th>
</tr>
<tr>
<th><strong>2a</strong></th>
<th>Реализация месячной SaaS-услуги (УПД 5.03 / Акт)</th>
<th>receivable (recognition_mode = 'periodic_service')</th>
<th><p>Дт 62.01 — Кт 90.01</p>
<p>Дт 90.03 — Кт 68.02</p></th>
<th><p>Gross (100%)</p>
<p>НДС (22%, 5%, 7%; для реестра ПО 149-НК / УСН exempt — 0)</p></th>
<th>Книга продаж, КВО 01, графа 11а ← строка 5б УПД (реквизиты авансового СФ)<sup>52</sup>.</th>
</tr>
<tr>
<th><strong>2b</strong></th>
<th>Годовая лицензия по единому Акту передачи прав (ПБУ 9/99 → 98.01)</th>
<th>receivable (recognition_mode = 'deferred_license_12m', service_period = [D1, D2])</th>
<th><p>При передаче прав:</p>
<p>Дт 62.01 — Кт 98.01</p>
<p>Дт 98.01 — Кт 68.02 (если облагается НДС — 100% налога сразу, без рассрочки!<sup>111</sup>)</p>
<p>Ежемесячный регламент AiFina:</p>
<p>Дт 98.01 — Кт 90.01</p></th>
<th>Gross на 98.01; весь НДС сразу на 68.02; 1/12 нетто ежемесячно на 90.01<sup>112</sup></th>
<th>Книга продаж (КВО 01) на дату Акта; помесячное признание в ОФР и налоге на прибыль.</th>
</tr>
<tr>
<th><strong>3a</strong></th>
<th>Зачёт аванса в счёт закрытого УПД / Акта</th>
<th>noncash_allocation (allocation_kind = 'advance_offset')</th>
<th><p>Дт 62.02 — Кт 62.01</p>
<p>Дт 68.02 — Кт 76.АВ</p></th>
<th>Зачтённая сумма; вычет ровно исчисленного авансового НДС (вкл. 20/120 2025 г. при отгрузке в 2026<sup>1</sup> и УСН 5%/7%<sup>79</sup>)</th>
<th>Книга покупок, КВО 22, графа 7а ← номер/дата отгрузочного УПД<sup>52</sup>.</th>
</tr>
<tr>
<th><strong>3b</strong></th>
<th>Промо-кредит / внеценовой ретро-бонус в счёт долга</th>
<th>noncash_allocation (allocation_kind = 'promo_credit_nonprice')</th>
<th><p>Дт 44 (или 91.02) — Кт 76.05</p>
<p>Дт 76.05 — Кт 62.01<sup>115</sup> (прямая скидка до УПД не даёт noncash_allocation — сразу уменьшает 2a<sup>116</sup>)</p></th>
<th>Сумма бонуса; налоговая база НДС не меняется (п. 2.1 ст. 154 НК РФ)</th>
<th>Регистр коммерческих/внереализационных расходов; 0 записей в книгах НДС.</th>
</tr>
<tr>
<th><strong>4a</strong></th>
<th>Возврат неиспользованного аванса (E2E-14 до закрытия периода)</th>
<th>cash_out (refund_target = 'advance')</th>
<th><p>Дт 62.02 — Кт 51 (или 57.03)</p>
<p>Дт 68.02 — Кт 76.АВ</p></th>
<th>Сумма возврата; вычет авансового НДС (п. 5 ст. 171, п. 4 ст. 172 НК РФ, срок 1 год, доступно на УСН 5%/7%<sup>74</sup>)</th>
<th>Книга покупок, КВО 22 с реквизитами платёжки/чека возврата в графе 7<sup>74</sup>.</th>
</tr>
<tr>
<th><strong>4b</strong></th>
<th>Возврат переплаты по закрытой реализации (после УКД)</th>
<th>cash_out (refund_target = 'receivable_overpayment')</th>
<th>Дт 62.01 — Кт 51 (или 57.03)</th>
<th>Сумма возврата (Дт 62.01 гасит кредитовый остаток от УКД)<sup>117</sup></th>
<th>Банковская выписка / чек возврата прихода 54-ФЗ.</th>
</tr>
<tr>
<th><strong>5</strong></th>
<th>Начисленный незакрытый AI overage на конец месяца (до УПД)</th>
<th>noncash_exposure (exposure_kind = 'unbilled_overage_accrual')</th>
<th>Дт 62.НВ — Кт 90.01.У <em>(управленческий субсчёт; сторнируется 1-го числа при получении receivable)</em></th>
<th>Оценочная сумма нетто без НДС</th>
<th><strong>Исключено</strong> из налоговых регистров НДС и Книги продаж до выпуска УПД.</th>
</tr>
<tr>
<th><strong>6a</strong></th>
<th>УКД на <strong>уменьшение</strong> — текущий год (даже если прошлый квартал закрыт по НДС)</th>
<th>receivable (doc_subtype = 'ukd_decrease', orig_doc_year == posting_year)</th>
<th><p>Дт 62.01 — Кт 90.01 (<strong>СТОРНО</strong> -Δgross)</p>
<p>Дт 90.03 — Кт 68.02 (<strong>СТОРНО</strong> -ΔVAT)<sup>118</sup></p></th>
<th>Дата проводки = дата УКД (открытый период); ставка НДС = ставка исходного УПД (для 2025 — 20%<sup>85</sup>)</th>
<th>Книга покупок <strong>текущего квартала</strong>, КВО 18 (после согласия покупателя, в пределах 3 лет<sup>118</sup>).</th>
</tr>
<tr>
<th><strong>6b</strong></th>
<th>УКД на <strong>увеличение</strong> — текущий год (поздний reconciled_overdraft)</th>
<th>receivable (doc_subtype = 'ukd_increase', orig_doc_year == posting_year)</th>
<th><p>Дт 62.01 — Кт 90.01 (+Δgross)</p>
<p>Дт 90.03 — Кт 68.02 (+ΔVAT)<sup>118</sup></p></th>
<th>Дата проводки = дата УКД; ставка НДС исходного УПД</th>
<th>Книга продаж <strong>текущего квартала</strong>, КВО 01 (п. 10 ст. 154 НК РФ<sup>118</sup>).</th>
</tr>
<tr>
<th><strong>6c</strong></th>
<th>УКД на <strong>уменьшение</strong> — закрытый <strong>прошлый год</strong> (ПБУ 22/2010)</th>
<th>receivable (doc_subtype = 'ukd_decrease', orig_doc_year &lt; posting_year &amp; год закрыт)</th>
<th><p>Дт 91.02 — Кт 62.01 (Δnet, убыток прошлых лет)</p>
<p>Дт 68.02 — Кт 62.01 (ΔVAT, вычет НДС)<sup>117</sup></p></th>
<th>Суммарно Кт 62.01 = Δgross; закрытый год <strong>не модифицируется</strong>!</th>
<th>Книга покупок текущего квартала (КВО 18). Налог на прибыль: текущий период при соблюдении условий п. 1 ст. 54 НК РФ, иначе уточнёнка<sup>118</sup>.</th>
</tr>
<tr>
<th><strong>6d</strong></th>
<th>УКД на <strong>увеличение</strong> — закрытый <strong>прошлый год</strong> (ПБУ 22/2010)</th>
<th>receivable (doc_subtype = 'ukd_increase', orig_doc_year &lt; posting_year &amp; год закрыт)</th>
<th><p>Дт 62.01 — Кт 91.01 (+Δgross, прибыль прошлых лет)</p>
<p>Дт 91.02 — Кт 68.02 (+ΔVAT)<sup>122</sup></p></th>
<th>Закрытый год <strong>не модифицируется</strong>!</th>
<th>Книга продаж текущего квартала (КВО 01). Налог на прибыль: уточнённая декларация за прошлый период<sup>118</sup>.</th>
</tr>
</thead>
<tbody>
</tbody>
</table>

При выявлении технической ошибки в реквизитах или арифметике исходного УПД выпускается не УКД, а **исправительный УПД** (doc_subtype = 'corrected_upd'), который аннулирует исходную запись и добавляет новую через дополнительный лист книги продаж за исходный квартал<sup>124</sup>.

### 6.3. Закрытие периода (Period Close Lock) и двусторонняя сверка AR ↔ GL

В AiFina действует таблица блокировок периодов (open \| vat_closed \| fiscal_year_closed) по (seller_ref, period_end). Каждый конверт aifina.accounting_fact.v1 несёт две даты: economic_date (период оказания услуги / исходного УПД) и document_date (дата выпуска УКД или платежа). Если document_date \<= closed_period_end, AiFina запрещает запись в закрытый период, автоматически назначает posting_date = first_day_of_first_open_period, выбирает корреспонденцию 90.\* vs 91.\* по строкам 6a–6d и сохраняет трассировку orig_legal_doc_id.

Ежедневно (T+1 03:00 UTC) и как обязательный блокирующий гейт перед закрытием квартала выполняется двусторонняя сверка ОСВ по счёту 62 между Billium и AiFina на общем watermark_seq (cp_aifina_export_cursors.last_acked_seq) в разрезе (seller_ref, customer_account_id, currency) с допустимой дельтой строго **0** в копейках:

1.  Billium.open_receivables_minor === AiFina.closing_debit_62_01_minor.

2.  Billium.unallocated_advances_minor === AiFina.closing_credit_62_02_minor.

3.  Billium.period_net_cash_minor (cash_in - cash_out) === AiFina.period_net_cash_on_62_minor.

4.  Billium.period_receivables_minor === AiFina.period_receivables_on_62_01_minor.

5.  **Инвариант отсутствия развёрнутого сальдо:** для одного (seller_ref, customer_account_id, contract_id) запрещено одновременное ненулевое сальдо на Дт 62.01 и Кт 62.02 при отсутствии необработанного факта noncash_allocation (устраняет типовую ошибку хронологии 1С<sup>56</sup>).

6.  При любом расхождении создаётся запись в billing.cp_aifina_reconciliation_runs (status = 'mismatch') с автоматической диагностикой причины (cursor_lag, missing_source_fact_ref, manual_gl_override_violation, поскольку прямые ручные проводки по 62.01/62.02 в AiFina для автоматизированных seller_ref заблокированы).

## 7. Staged Rollout Seam (Phase 03 → Phase 08) и стык TenantCommerce (L2 RLS)

### 7.1. Поэтапное внедрение без переписывания ядра CRM

Ядро CRM (apps/crm-core), файловый сервис (apps/office-files), коммуникации (apps/comms-social) и AI-шлюз (apps/ai-gateway) взаимодействуют исключительно с EntitlementSnapshot, Wire API Tariffler и ControLLM. Запрет прямых импортов Billium, Commerz Central и AiFina в apps/crm-core обеспечивается Deptrac.

| **Контур / Порт** | **Phase 03 (M1 P0 — автономный запуск)** | **Phase 08 (полная коммерция и биллинг РФ)** | **Правки в crm-core** |
|----|----|----|----|
| **Провижининг (ProvisionAccountCommand)** | Симулятор provision-sim передаёт operation_id, signup_key, owner, account (org_mode, initial_companies), entitlements (base_plan_version, vertical_slots, quota_overrides), scenario_preset напрямую в Tariffler (funding_mode = 'none') → выпускается Ed25519 EntitlementSnapshot. | Витрина Commerz Central (flex1.ru) + Billium (standalone-billium) вызывают ту же команду ProvisionAccountCommand и команды Tariffler (\`funding_mode = 'self_pay' | 'direct'\`). |
| **Биллинговый порт Control Plane (BillingHookPort)** | NullBillingHookAdapter (no-op + структурированный аудит-лог). | BilliumOrchestrationAdapter (расписания billium-schedule, инвойсы, dunning, mid-cycle proration, возвраты E2E-14). | **0 строк** |
| **AI Overage (ControLLM Phase 07 → Phase 08)** | Предоплаченные/демо гранты (overdraft_enabled = false); BillableFeed копит запечатанные trf_window_manifests. | Активируется BillableFeedRelay → Billium usage.fact.v2 (unit = 'credit'), включается overdraft_enabled = true. | **0 строк** |
| **GL-экспорт (AiFina)** | Выключен. | Активируется AccountingConsumer + pull API /api/v1/aifina/facts + ежедневная сверка ОСВ 62. | **0 строк** |
| **Топология Billium** | — | standalone-billium в apps/control-plane со строгим вызовом через контрактный шов /billium/v1/\* для бесшовного выноса в remote-billium. | **0 строк** |

### 7.2. Тенантная коммерция TenantCommerce (apps/crm-core, L2 RLS и FX-снапшот)

TenantCommerce разворачивается внутри выделенной БД каждого аккаунта (acc\_\<hex\>, схема commerce, schema_scope = tenant) и полностью ортогонален витрине flex1.ru. Базовый модуль открывается слотом slot = 'app:tenant_commerce' (vert.tenant_commerce.enabled = true), а опциональные субпакеты Commerz гейтируются вложенными Class A флагами EntitlementSnapshot: tcom.inventory.enabled, tcom.shipping.enabled, tcom.promotions.enabled, tcom.subscriptions.enabled (использование commerz-subscriptions внутри TenantCommerce для клиентских подписок самого тенанта разрешено и не нарушает запрет в Control Plane).

Поскольку таблицы cmz\_\* по ADR D6 не содержат tenant_id или company_id, многокомпанийная изоляция холдинга обеспечивается таблицей-мостом **commerce.tcom_company_stores** \[NEW/PROPOSED\] (store_id UNIQUE, company_id, org_path LTREE) с **ENABLE + FORCE ROW LEVEL SECURITY**, привязанной к ActiveRoleGrantCondition (org_path \<@ ANY(granted_org_paths)) и проверке org.companies.quota_freeze_status = 'active' на запись. Все операции B2bQuotes (QuoteRequest → StagedQuote → NegotiatedQuote + ApprovalFlows + PaymentTerms) и Draft Orders (Carts kind = draft) резолвят store_id строго через этот мост. При конвертации NegotiatedQuote в финальный заказ Order транзакционно фиксируется иммутабельный **commerce.tcom_order_fx_snapshots** \[NEW/PROPOSED\] (base_currency = 'RUB', quote_currency, fx_rate NUMERIC(30,8), fx_source = 'cbr_rf' \| 'contract_fixed' \| 'identity', fx_rate_date, base_total_minor, quote_total_minor, snapshot_sha256), что исключает ретроспективный пересчёт и выполняет п. 7 ФСБУ 27/2021 об одновременной фиксации валютной и рублёвой оценки на дату ФХЖ<sup>127</sup>.

## 8. Полный PG 19 DDL и JSON-контракты

### 8.1. Control Plane DDL (flexcrm_control, PostgreSQL 19)

> SQL
>
> -- ============================================================================\
> -- PLANE 1: CONTROL PLANE (flexcrm_control) — PostgreSQL 19\
> -- Extensions: btree_gist (НЕ использовать на inet/cidr — запрет pg_upgrade PG19)\
> -- Native uuidv7(); SCRAM-SHA-256; PDO::ATTR_DISABLE_PREPARES = true\
> -- ============================================================================\
> \
> CREATE SCHEMA IF NOT EXISTS entitlements;\
> CREATE SCHEMA IF NOT EXISTS billing;\
> \
> -- \[NEW/PROPOSED\] Кольцо Ed25519-ключей (EntitlementSnapshot и usage.window_closed)\
> CREATE TABLE entitlements.cp_signing_keys (\
> key_id TEXT PRIMARY KEY CHECK (key_id ~ '^flexcrm:ed25519:\[0-9\]{4}-\[0-9\]{2}:\[a-z0-9\_-\]+\$'),\
> purpose TEXT NOT NULL CHECK (purpose IN ('entitlement_snapshot', 'billable_feed')),\
> public_key_hex TEXT NOT NULL CHECK (length(public_key_hex) = 64),\
> secret_ref TEXT NOT NULL CHECK (secret_ref LIKE 'secret://%'),\
> status TEXT NOT NULL CHECK (status IN ('active', 'verify_only', 'revoked')),\
> activated_at TIMESTAMPTZ NOT NULL DEFAULT now(),\
> retired_at TIMESTAMPTZ,\
> created_at TIMESTAMPTZ NOT NULL DEFAULT now()\
> );\
> CREATE UNIQUE INDEX uq_cp_signing_keys_active_purpose\
> ON entitlements.cp_signing_keys (purpose) WHERE status = 'active';\
> \
> -- \[NEW/PROPOSED\] Монотонный счётчик эпох политики на аккаунт\
> CREATE TABLE entitlements.cp_entitlement_epoch_heads (\
> space_id UUID NOT NULL,\
> account_id UUID NOT NULL,\
> policy_epoch BIGINT NOT NULL DEFAULT 0 CHECK (policy_epoch \>= 0),\
> updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),\
> PRIMARY KEY (space_id, account_id)\
> );\
> \
> -- \[NEW/PROPOSED\] Материализованный Ed25519-подписанный EntitlementSnapshot\
> CREATE TABLE entitlements.cp_entitlement_snapshots (\
> id UUID PRIMARY KEY DEFAULT uuidv7(),\
> space_id UUID NOT NULL,\
> account_id UUID NOT NULL,\
> policy_epoch BIGINT NOT NULL CHECK (policy_epoch \> 0),\
> schema_version TEXT NOT NULL DEFAULT 'entitlement.snapshot.v1',\
> payload_jcs TEXT NOT NULL, -- Строго RFC 8785 JCS UTF-8 строка\
> payload_sha256 TEXT NOT NULL CHECK (length(payload_sha256) = 64),\
> key_id TEXT NOT NULL REFERENCES entitlements.cp_signing_keys(key_id),\
> ed25519_sig TEXT NOT NULL CHECK (length(ed25519_sig) = 128),\
> issued_at TIMESTAMPTZ NOT NULL,\
> expires_at TIMESTAMPTZ NOT NULL,\
> stale_until TIMESTAMPTZ NOT NULL,\
> created_at TIMESTAMPTZ NOT NULL DEFAULT now(),\
> CHECK (expires_at \> issued_at AND stale_until \>= expires_at),\
> UNIQUE (space_id, account_id, policy_epoch)\
> );\
> CREATE INDEX idx_cp_ent_snapshots_latest\
> ON entitlements.cp_entitlement_snapshots (account_id, policy_epoch DESC);\
> \
> -- \[NEW/PROPOSED\] Pre-PSP заморозки грантов (E2E-14: защита от гонки траты при возврате)\
> CREATE TABLE entitlements.trf_grant_freezes (\
> id UUID PRIMARY KEY DEFAULT uuidv7(),\
> space_id UUID NOT NULL,\
> account_id UUID NOT NULL,\
> grant_id UUID NOT NULL, -- FK -\> entitlements.trf_grants(space_id, id)\
> refund_command_id UUID NOT NULL,\
> frozen_minor NUMERIC(38,0) NOT NULL CHECK (frozen_minor \> 0),\
> status TEXT NOT NULL CHECK (status IN ('frozen', 'committed', 'released')),\
> reissued_grant_id UUID,\
> created_at TIMESTAMPTZ NOT NULL DEFAULT now(),\
> resolved_at TIMESTAMPTZ,\
> UNIQUE (space_id, refund_command_id)\
> );\
> CREATE INDEX idx_trf_grant_freezes_active\
> ON entitlements.trf_grant_freezes (space_id, grant_id) WHERE status = 'frozen';\
> \
> -- \[NEW/PROPOSED\] Налоговые профили продавцов РФ 2026+ (вкл. маркетплейс-партнёров ORD-01)\
> CREATE TABLE billing.cp_tax_seller_profiles (\
> id UUID PRIMARY KEY DEFAULT uuidv7(),\
> seller_ref TEXT NOT NULL,\
> environment TEXT NOT NULL CHECK (environment IN ('test', 'live')),\
> inn TEXT NOT NULL CHECK (inn ~ '^\[0-9\]{10}(\[0-9\]{2})?\$'),\
> kpp TEXT CHECK (kpp IS NULL OR kpp ~ '^\[0-9\]{9}\$'),\
> ogrn_or_ogrnip TEXT NOT NULL,\
> ogrnip_issued_date DATE, -- Обязательно в УПД/СФ для ИП с 2026\
> tax_system TEXT NOT NULL CHECK (tax_system IN ('osno', 'usn_6', 'usn_15')),\
> vat_regime TEXT NOT NULL CHECK (vat_regime IN ('standard_22', 'usn_exempt', 'usn_vat_5', 'usn_vat_7')),\
> software_registry_exempt BOOLEAN NOT NULL DEFAULT false, -- пп. 26 п. 2 ст. 149 НК РФ\
> special_vat_start_quarter DATE, -- Контроль 12-кв. лока и 4-кв. исключения 2026\
> fiscalize_b2b_sbp BOOLEAN NOT NULL DEFAULT true,\
> valid_period TSTZRANGE NOT NULL,\
> created_at TIMESTAMPTZ NOT NULL DEFAULT now(),\
> EXCLUDE USING gist (\
> seller_ref WITH =,\
> environment WITH =,\
> valid_period WITH &&\
> )\
> );\
> \
> -- \[NEW/PROPOSED\] Курсоры экспорта AR-фактов Billium -\> AiFina (pull + push ack)\
> CREATE TABLE billing.cp_aifina_export_cursors (\
> id UUID PRIMARY KEY DEFAULT uuidv7(),\
> installation_ref TEXT NOT NULL,\
> seller_ref TEXT NOT NULL,\
> environment TEXT NOT NULL CHECK (environment IN ('test', 'live')),\
> consumer_id TEXT NOT NULL DEFAULT 'aifina_gl_primary',\
> last_exported_seq BIGINT NOT NULL DEFAULT 0 CHECK (last_exported_seq \>= 0),\
> last_acked_seq BIGINT NOT NULL DEFAULT 0 CHECK (last_acked_seq \>= 0),\
> last_fact_ref TEXT,\
> updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),\
> CHECK (last_acked_seq \<= last_exported_seq),\
> UNIQUE (installation_ref, seller_ref, environment, consumer_id)\
> );\
> \
> -- \[NEW/PROPOSED\] Протокол двусторонней сверки AR (Billium) \<-\> GL (AiFina) по счёту 62\
> CREATE TABLE billing.cp_aifina_reconciliation_runs (\
> id UUID PRIMARY KEY DEFAULT uuidv7(),\
> installation_ref TEXT NOT NULL,\
> seller_ref TEXT NOT NULL,\
> environment TEXT NOT NULL CHECK (environment IN ('test', 'live')),\
> period_start DATE NOT NULL,\
> period_end DATE NOT NULL,\
> watermark_seq BIGINT NOT NULL,\
> currency_code CHAR(3) NOT NULL DEFAULT 'RUB',\
> ar_open_62_01_minor BIGINT NOT NULL,\
> gl_open_62_01_minor BIGINT NOT NULL,\
> ar_advances_62_02_minor BIGINT NOT NULL,\
> gl_advances_62_02_minor BIGINT NOT NULL,\
> delta_62_01_minor BIGINT GENERATED ALWAYS AS (ar_open_62_01_minor - gl_open_62_01_minor) STORED,\
> delta_62_02_minor BIGINT GENERATED ALWAYS AS (ar_advances_62_02_minor - gl_advances_62_02_minor) STORED,\
> status TEXT NOT NULL CHECK (status IN ('matched', 'mismatch', 'resolved')),\
> break_diagnostics JSONB NOT NULL DEFAULT '\[\]'::jsonb,\
> created_at TIMESTAMPTZ NOT NULL DEFAULT now(),\
> CHECK (period_end \>= period_start)\
> );\
> \
> -- ============================================================================\
> -- RLS-ПОЛИТИКИ BILLIUM (ENABLE ROW LEVEL SECURITY БЕЗ FORCE! Владелец: billing_migrator)\
> -- Group A (58 + cursors/recon): installation_ref + seller_ref + environment\
> -- Group B (50: document\_\*, usage\_\* + tax_profiles): seller_ref + environment ONLY\
> -- Group C (5): installation_ref ONLY\
> -- Group D1 (11: rating\_\*, schedule\_\*): seller_ref\
> -- Group D2a (3): source_scope-\>\>'seller_ref' = ... AND source_scope-\>\>'environment' = ...\
> -- Group D2b (2): routing_scope_key = current_setting('app.billium_routing_scope_key', true)\
> -- Group D3 (20): EXISTS (SELECT 1 FROM parent_table p WHERE p.id = parent_id)\
> -- Group D4 (3): global control-plane (SELECT only for billing_runtime)\
> -- ============================================================================\
> \
> ALTER TABLE billing.cp_aifina_export_cursors ENABLE ROW LEVEL SECURITY;\
> CREATE POLICY p_billium_group_a_cursors ON billing.cp_aifina_export_cursors\
> TO billing_runtime\
> USING (\
> installation_ref = current_setting('app.billium_installation_ref', true)\
> AND seller_ref = current_setting('app.billium_seller_ref', true)\
> AND environment = current_setting('app.billium_environment', true)\
> )\
> WITH CHECK (\
> installation_ref = current_setting('app.billium_installation_ref', true)\
> AND seller_ref = current_setting('app.billium_seller_ref', true)\
> AND environment = current_setting('app.billium_environment', true)\
> );\
> \
> ALTER TABLE billing.cp_aifina_reconciliation_runs ENABLE ROW LEVEL SECURITY;\
> CREATE POLICY p_billium_group_a_recon ON billing.cp_aifina_reconciliation_runs\
> TO billing_runtime\
> USING (\
> installation_ref = current_setting('app.billium_installation_ref', true)\
> AND seller_ref = current_setting('app.billium_seller_ref', true)\
> AND environment = current_setting('app.billium_environment', true)\
> );\
> \
> ALTER TABLE billing.cp_tax_seller_profiles ENABLE ROW LEVEL SECURITY;\
> CREATE POLICY p_billium_group_b_tax_profiles ON billing.cp_tax_seller_profiles\
> TO billing_runtime\
> USING (\
> seller_ref = current_setting('app.billium_seller_ref', true)\
> AND environment = current_setting('app.billium_environment', true)\
> );

### 8.2. Tenant Data Plane DDL (acc\_\<hex\>, PostgreSQL 19)

> SQL
>
> -- ============================================================================\
> -- PLANE 2: TENANT DATA PLANE (acc\_\<hex\>) — PostgreSQL 19\
> -- Extensions: ltree; native uuidv7(); ENABLE + FORCE RLS на L2-таблицах\
> -- ============================================================================\
> \
> CREATE SCHEMA IF NOT EXISTS org;\
> CREATE SCHEMA IF NOT EXISTS commerce;\
> \
> -- \[NEW/PROPOSED\] Локальный персистентный кэш Ed25519 EntitlementSnapshot\
> CREATE TABLE org.org_entitlement_cache (\
> account_id UUID PRIMARY KEY,\
> policy_epoch BIGINT NOT NULL CHECK (policy_epoch \> 0),\
> schema_version TEXT NOT NULL,\
> payload_json JSONB NOT NULL,\
> payload_jcs TEXT NOT NULL,\
> key_id TEXT NOT NULL,\
> ed25519_sig TEXT NOT NULL CHECK (length(ed25519_sig) = 128),\
> issued_at TIMESTAMPTZ NOT NULL,\
> expires_at TIMESTAMPTZ NOT NULL,\
> stale_until TIMESTAMPTZ NOT NULL,\
> synced_at TIMESTAMPTZ NOT NULL DEFAULT now(),\
> CHECK (expires_at \> issued_at AND stale_until \>= expires_at)\
> );\
> \
> -- \[NEW/PROPOSED\] Локальные счётчики квот Class C (High-Cardinality Caps)\
> -- Сериализация без лока доменных таблиц: pg_advisory_xact_lock + PG19 ON CONFLICT DO SELECT FOR UPDATE\
> CREATE TABLE org.org_entity_quota_counters (\
> metric_key TEXT PRIMARY KEY CHECK (metric_key ~ '^\[a-z0-9\_\]+\\\[a-z0-9\_\]+\\max\$'),\
> current_count BIGINT NOT NULL DEFAULT 0 CHECK (current_count \>= 0),\
> last_reconciled_at TIMESTAMPTZ,\
> last_drift_delta BIGINT NOT NULL DEFAULT 0,\
> updated_at TIMESTAMPTZ NOT NULL DEFAULT now()\
> );\
> \
> -- \[NEW/PROPOSED\] Поля заморозки лишних компаний холдинга при даунгрейде\
> ALTER TABLE org.companies\
> ADD COLUMN IF NOT EXISTS is_primary BOOLEAN NOT NULL DEFAULT false,\
> ADD COLUMN IF NOT EXISTS quota_freeze_status TEXT NOT NULL DEFAULT 'active'\
> CHECK (quota_freeze_status IN ('active', 'read_only_over_quota', 'archived')),\
> ADD COLUMN IF NOT EXISTS quota_frozen_at TIMESTAMPTZ;\
> \
> CREATE UNIQUE INDEX IF NOT EXISTS uq_org_companies_single_primary\
> ON org.companies (is_primary) WHERE is_primary = true;\
> \
> -- \[NEW/PROPOSED\] Поля заморозки лишних seats с защитой company_owner\
> ALTER TABLE org.users\
> ADD COLUMN IF NOT EXISTS is_company_owner BOOLEAN NOT NULL DEFAULT false,\
> ADD COLUMN IF NOT EXISTS seat_state TEXT NOT NULL DEFAULT 'active'\
> CHECK (seat_state IN ('active', 'frozen_over_quota', 'deactivated')),\
> ADD COLUMN IF NOT EXISTS seat_frozen_at TIMESTAMPTZ,\
> ADD CONSTRAINT chk_owner_never_frozen CHECK (NOT (is_company_owner AND seat_state = 'frozen_over_quota'));\
> \
> -- \[NEW/PROPOSED\] L2 RLS мост TenantCommerce (Commerz ADR D6 store_id \<-\> FlexCRM company_id/ltree)\
> CREATE TABLE commerce.tcom_company_stores (\
> id UUID PRIMARY KEY DEFAULT uuidv7(),\
> store_id UUID NOT NULL UNIQUE, -- Ссылка на cmz_stores.id в БД аккаунта\
> company_id UUID NOT NULL REFERENCES org.companies(id),\
> org_path LTREE NOT NULL,\
> default_currency CHAR(3) NOT NULL DEFAULT 'RUB',\
> is_active BOOLEAN NOT NULL DEFAULT true,\
> created_at TIMESTAMPTZ NOT NULL DEFAULT now(),\
> updated_at TIMESTAMPTZ NOT NULL DEFAULT now()\
> );\
> CREATE INDEX idx_tcom_company_stores_org_path_gist\
> ON commerce.tcom_company_stores USING gist (org_path);\
> \
> ALTER TABLE commerce.tcom_company_stores ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE commerce.tcom_company_stores FORCE ROW LEVEL SECURITY;\
> \
> CREATE POLICY p_tcom_company_stores_l2_rls ON commerce.tcom_company_stores\
> USING (\
> org_path \<@ ANY(string_to_array(current_setting('app.granted_org_paths', true), ',')::ltree\[\])\
> )\
> WITH CHECK (\
> org_path \<@ ANY(string_to_array(current_setting('app.granted_org_paths', true), ',')::ltree\[\])\
> AND EXISTS (\
> SELECT 1 FROM org.companies c\
> WHERE c.id = company_id AND c.quota_freeze_status = 'active'\
> )\
> );\
> \
> -- \[NEW/PROPOSED\] Иммутабельный FX-снапшот на заказах TenantCommerce (NegotiatedQuote -\> Order, ФСБУ 27/2021 п. 7)\
> CREATE TABLE commerce.tcom_order_fx_snapshots (\
> order_id UUID PRIMARY KEY, -- 1:1 с cmz_orders.id\
> quote_id UUID, -- Ссылка на NegotiatedQuote\
> company_id UUID NOT NULL REFERENCES org.companies(id),\
> org_path LTREE NOT NULL,\
> base_currency CHAR(3) NOT NULL DEFAULT 'RUB',\
> quote_currency CHAR(3) NOT NULL,\
> fx_rate NUMERIC(30,8) NOT NULL CHECK (fx_rate \> 0),\
> fx_source TEXT NOT NULL CHECK (fx_source IN ('cbr_rf', 'contract_fixed', 'identity')),\
> fx_rate_date DATE NOT NULL,\
> base_total_minor BIGINT NOT NULL CHECK (base_total_minor \>= 0),\
> quote_total_minor BIGINT NOT NULL CHECK (quote_total_minor \>= 0),\
> snapshot_sha256 TEXT NOT NULL CHECK (length(snapshot_sha256) = 64),\
> finalized_at TIMESTAMPTZ NOT NULL DEFAULT now()\
> );\
> ALTER TABLE commerce.tcom_order_fx_snapshots ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE commerce.tcom_order_fx_snapshots FORCE ROW LEVEL SECURITY;\
> CREATE POLICY p_tcom_order_fx_l2_rls ON commerce.tcom_order_fx_snapshots\
> USING (org_path \<@ ANY(string_to_array(current_setting('app.granted_org_paths', true), ',')::ltree\[\]));

### 8.3. JSON Schema: EntitlementSnapshot (entitlement.snapshot.v1)

> JSON
>
> {\
> "\$schema": "https://json-schema.org/draft/2020-12/schema",\
> "\$id": "https://schemas.flex1.ru/entitlements/entitlement.snapshot.v1.json",\
> "title": "EntitlementSnapshotEnvelope",\
> "type": "object",\
> "additionalProperties": false,\
> "required": \["payload", "signature"\],\
> "properties": {\
> "payload": {\
> "type": "object",\
> "additionalProperties": false,\
> "required": \[\
> "schema_version", "space_id", "account_id", "policy_epoch",\
> "account_billing_state", "slots", "features", "class_c_limits",\
> "grace", "issued_at", "expires_at", "stale_until"\
> \],\
> "properties": {\
> "schema_version": { "const": "entitlement.snapshot.v1" },\
> "space_id": { "type": "string", "format": "uuid" },\
> "account_id": { "type": "string", "format": "uuid" },\
> "policy_epoch": { "type": "integer", "minimum": 1 },\
> "account_billing_state": {\
> "type": "string",\
> "enum": \["trialing", "active", "past_due_dunning", "grace_over_quota", "read_only_suspended", "archived_export_only"\]\
> },\
> "slots": {\
> "type": "object",\
> "propertyNames": { "pattern": "^(plan\|app:\[a-z0-9\_\]+\|addon:\[a-z0-9\_\]+)\$" },\
> "additionalProperties": {\
> "type": "object",\
> "additionalProperties": false,\
> "required": \["plan_code", "plan_version_id", "status", "effective_from", "effective_until"\],\
> "properties": {\
> "plan_code": { "type": "string" },\
> "plan_version_id": { "type": "string", "format": "uuid" },\
> "status": { "type": "string", "enum": \["active", "grace", "downgrade_scheduled", "suspended"\] },\
> "effective_from": { "type": "string", "format": "date-time" },\
> "effective_until": { "type": \["string", "null"\], "format": "date-time" }\
> }\
> }\
> },\
> "features": {\
> "type": "object",\
> "description": "Class A boolean flags",\
> "propertyNames": { "pattern": "^\[a-z0-9\_\]+(\\.\[a-z0-9\_\]+)+\$" },\
> "additionalProperties": { "type": "boolean" }\
> },\
> "class_c_limits": {\
> "type": "object",\
> "description": "Class C caps from CoverageDecision::\$limitMinor (-1 = unlimited)",\
> "propertyNames": { "pattern": "^\[a-z0-9\_\]+\\.\[a-z0-9\_\]+\\.max\$" },\
> "additionalProperties": {\
> "type": "object",\
> "additionalProperties": false,\
> "required": \["limit_minor", "enforcement"\],\
> "properties": {\
> "limit_minor": { "type": "integer", "minimum": -1 },\
> "enforcement": { "type": "string", "enum": \["hard", "soft"\] }\
> }\
> }\
> },\
> "grace": {\
> "type": "object",\
> "additionalProperties": false,\
> "required": \["in_grace", "grace_kind", "grace_ends_at", "violations"\],\
> "properties": {\
> "in_grace": { "type": "boolean" },\
> "grace_kind": { "type": \["string", "null"\], "enum": \["trial_expired", "over_quota", "dunning", null\] },\
> "grace_ends_at": { "type": \["string", "null"\], "format": "date-time" },\
> "violations": {\
> "type": "array",\
> "items": {\
> "type": "object",\
> "additionalProperties": false,\
> "required": \["key", "limit_minor", "observed_minor"\],\
> "properties": {\
> "key": { "type": "string" },\
> "limit_minor": { "type": "integer" },\
> "observed_minor": { "type": "integer" }\
> }\
> }\
> }\
> }\
> },\
> "issued_at": { "type": "string", "format": "date-time" },\
> "expires_at": { "type": "string", "format": "date-time" },\
> "stale_until": { "type": "string", "format": "date-time" }\
> }\
> },\
> "signature": {\
> "type": "object",\
> "additionalProperties": false,\
> "required": \["alg", "key_id", "ed25519_sig"\],\
> "properties": {\
> "alg": { "const": "Ed25519" },\
> "key_id": { "type": "string", "pattern": "^flexcrm:ed25519:\[0-9\]{4}-\[0-9\]{2}:\[a-z0-9\_-\]+\$" },\
> "ed25519_sig": { "type": "string", "pattern": "^\[0-9a-f\]{128}\$" }\
> }\
> }\
> }\
> }

### 8.4. AsyncAPI 3.0 & JSON Schema: aifina.accounting_fact.v1

> YAML
>
> asyncapi: 3.0.0\
> info:\
> title: FlexCRM Billium -\> AiFina AR-to-GL Accounting Fact Stream\
> version: 1.0.0\
> channels:\
> accountingFacts:\
> address: billing/{environment}/{sellerRef}/accounting-facts\
> parameters:\
> environment:\
> enum: \[test, live\]\
> sellerRef:\
> description: Unique Billium seller_ref\
> messages:\
> accountingFactV1:\
> \$ref: '#/components/messages/AccountingFactV1'\
> operations:\
> sendAccountingFact:\
> action: send\
> channel:\
> \$ref: '#/channels/accountingFacts'\
> components:\
> messages:\
> AccountingFactV1:\
> name: aifina.accounting_fact.v1\
> contentType: application/json\
> payload:\
> type: object\
> additionalProperties: false\
> required:\
> - schema_version\
> - source_fact_ref\
> - export_seq\
> - environment\
> - installation_ref\
> - seller_ref\
> - fact_kind\
> - customer_account_id\
> - counterparty_inn\
> - currency\
> - gross_minor\
> - net_minor\
> - vat_minor\
> - vat_rate_code\
> - document_date\
> - economic_date\
> - source_entity\
> - detail\
> properties:\
> schema_version: { const: "aifina.accounting_fact.v1" }\
> source_fact_ref: { type: string, pattern: "^sha256:\[0-9a-f\]{64}\$" }\
> export_seq: { type: integer, minimum: 1 }\
> environment: { type: string, enum: \[test, live\] }\
> installation_ref: { type: string }\
> seller_ref: { type: string }\
> fact_kind:\
> type: string\
> enum: \[cash_in, cash_out, receivable, noncash_allocation, noncash_exposure\]\
> customer_account_id: { type: string, format: uuid }\
> counterparty_inn: { type: \[string, "null"\], pattern: "^\[0-9\]{10}(\[0-9\]{2})?\$" }\
> currency: { type: string, pattern: "^\[A-Z\]{3}\$" }\
> gross_minor: { type: integer }\
> net_minor: { type: integer }\
> vat_minor: { type: integer }\
> vat_rate_code:\
> type: string\
> enum: \[vat_22, vat_22_122, vat_20, vat_20_120, vat_10, vat_10_110, vat_7, vat_7_107, vat_5, vat_5_105, vat_0, exempt_149_2_26, exempt_usn\]\
> document_date: { type: string, format: date }\
> economic_date: { type: string, format: date }\
> source_entity:\
> type: object\
> required: \[entity_type, entity_id, event_seq\]\
> properties:\
> entity_type: { type: string }\
> entity_id: { type: string }\
> event_seq: { type: integer, minimum: 1 }\
> detail:\
> type: object\
> description: "Discriminated by fact_kind: payment_channel & is_advance (cash_in/out); doc_type, doc_subtype, legal_doc_id (BIGINT string), orig_legal_doc_id, advance_sf_refs_row_5b, recognition_mode (receivable); allocation_kind, advance_fact_ref, receivable_fact_ref (noncash_allocation); exposure_kind (noncash_exposure)."

### 8.5. Канонический RFC 9457 (application/problem+json) и MCP 2026-03-26

> JSON
>
> {\
> "type": "urn:flexcrm:problem:quota-entity-cap-exceeded",\
> "title": "Entity quota limit exceeded",\
> "status": 402,\
> "detail": "Cannot create 500 deals: current count 4800 plus requested 500 exceeds crm.deals.max limit 5000.",\
> "instance": "/api/v1/crm/deals/import",\
> "code": "QUOTA_CLASS_C_EXCEEDED",\
> "quota_class": "C",\
> "feature_key": "crm.deals.max",\
> "limit_minor": 5000,\
> "current_minor": 4800,\
> "requested_delta": 500,\
> "policy_epoch": 42,\
> "upgrade_hint": {\
> "target_slot": "plan",\
> "recommended_plan_code": "enterprise",\
> "checkout_url": "https://flex1.ru/billing/upgrade?account_id=019ab123-4567-7000-8000-000000000001"\
> }\
> }

В протоколе **MCP 2026-03-26** любой отказ по квоте или тарифу возвращается строго как CallToolResult с isError: true (никогда как JSON-RPC protocol error), чтобы LLM-агент прочитал причину, прекратил ретраи и предложил пользователю действие<sup>129</sup>:

> JSON
>
> {\
> "jsonrpc": "2.0",\
> "id": 17,\
> "result": {\
> "isError": true,\
> "content": \[\
> {\
> "type": "text",\
> "text": "Quota exceeded for crm.deals.max (4800/5000). Do not retry. Ask the workspace administrator to archive old deals or upgrade to Enterprise."\
> }\
> \],\
> "structuredContent": {\
> "problem_type": "urn:flexcrm:problem:quota-entity-cap-exceeded",\
> "category": "quota_exceeded",\
> "isRetryable": false,\
> "quota_class": "C",\
> "feature_key": "crm.deals.max",\
> "limit_minor": 5000,\
> "current_minor": 4800,\
> "upgrade_url": "https://flex1.ru/billing/upgrade?account_id=019ab123-4567-7000-8000-000000000001"\
> }\
> }\
> }

## 9. Матрица граничных случаев, отказов, upstream-PR и CI-гейтов

### 9.1. Обязательная матрица 10 критических граничных и финансовых сценариев

| **№** | **Граничный сценарий** | **Детерминированный механизм обработки** | **Гарантируемый инвариант** |
|----|----|----|----|
| **1** | **Временная недоступность apps/control-plane** (чтение Class A vs добавление юзера / AI-резерв) | Class A читается из Redis (noeviction) → org.org_entitlement_cache (Ed25519 верификация, stale_until = +24h, заголовок X-Entitlement-Cache-State: stale); Class C проверяется локально. Class B (acquireSeat) и Class D (reserve_v2) немедленно отклоняются 503 (control-plane-unavailable). | 0 деградации CRM read-path и локальных операций; 0 неконтролируемого COGS и обхода seats. |
| **2** | **Даунгрейд Enterprise (5 юрлиц, 35 seats, app:construction) → SMB Pro (1 юрлицо, 10 seats, без вертикали)** | Переход вступает в силу на period_end → grace_over_quota (14 дн.). Если админ не сократил ресурсы: primary компания остаётся active, 4 юрлица → read_only_over_quota (чтение/экспорт под L2 RLS сохранены); 10 seats (company_owner → org_admin → last_active_at DESC) активны, 25 → frozen_over_quota; app:construction → archive_read + экспорт. | 0 потерянных данных; company_owner никогда не замораживается; авторство и аудит неразрушимы. |
| **3** | **Переполнение storage.gb.max в Vaulter при файлах под Legal Hold 402-ФЗ** | Раздельный учёт storage.active_bytes и storage.legal_hold_bytes (WORM по ст. 29 402-ФЗ / ФСБУ 27/2021<sup>64</sup>). Удаление Legal Hold даёт 423 Locked, но Legal Hold-байты авто-тирятся в холодный WORM и **не блокируют** запись после очистки storage.active_bytes \<= storage.gb.max (буфер комплаенса или addon:compliance_archive). | Исключён дедлок между 402-ФЗ и освобождением квоты; новые загрузки блокируются 402, удаление обычных файлов открыто. |
| **4** | **Параллельный массовый импорт 10 000 сделок в 2 воркерах при crm.deals.max = 5000** | Каждый батч-чанк (500 строк) в транзакции захватывает pg_advisory_xact_lock(hashtextextended('class_c_quota:crm.deals.max', 0)) + PG 19 ON CONFLICT DO SELECT FOR UPDATE на 1 строке org.org_entity_quota_counters<sup>62</sup>. Воркеры сериализуются на 1–2 мс только на счётчике без блокировки crm.deals; превышающий чанк получает 402 и откатывается. | Строгий hard cap \<= 5000 при любой параллельности; 0 блокировок на crm.deals; 0 строк в Control Plane. |
| **5** | **Пустое окно usage.window_closed в BillableFeed** | BillableFeedRelay никогда не принимает пустой ответ за 0. Требует Ed25519-подписанный usage.window_closed с fact_count = 0, проверяет empty_window_proof_digest (вкл. prev_watermark, producer_seq_watermark, open_dispatching_count = 0) и регистрирует аттестацию в billium_feed_observation_command. Расхождение → HARD ABORT + P1 алерт. | Невозможность выставить нулевой счёт при потере событий или сбое фида. |
| **6** | **Поступление reconciled_overdraft из ControLLM после закрытия окна в Billium** | Внутри 24 ч draft-окна — пересчёт черновика инвойса. После финализации УПД: \<= 500 ₽ и активная подписка → перенос строкой корректировки в следующий период; \> 500 ₽ или закрытая подписка → выпуск **УКД на увеличение** (Книга продаж текущего квартала, КВО 01<sup>118</sup>). | 100% собираемость позднего overage без переписывания финализированных УПД. |
| **7** | **Частичный возврат AI-пака (E2E-14: 40% потрачено, возврат 60% или части R)** | До вызова PSP Tariffler проверяет R \<= unused и создаёт trf_grant_freezes(frozen) в D6 lock-order. При RefundStatus::Succeeded: в одной TX voidGrant(old) + issueGrant(unused - R, old.expires_at) + чек 54-ФЗ Возврат прихода. При Failed: releaseFreeze(). При Unknown: удержание до ProviderAbsenceVerifier::AbsenceCertificate. | 0 гонок траты во время возврата; 0 потерь остатка при отказе PSP; точный расчёт НДС 22/122. |
| **8** | **Годовая SaaS-подписка: аванс в дек. 2025 (НДС 20%), услуги в 2026 (НДС 22%)** | DocumentTaxSnapshotPort определяет ставку по дате реализации (2026 → 22% / 22/122, Письмо ФНС № СД-4-3/11802@<sup>85</sup>). Вариант A (+2% доплата после 2026-01-01 = чистый НДС 2 000 ₽) или Вариант B (фиксированный gross 120 000 ₽, НДС 21 639,34 ₽, помесячно 1 803,28 ₽, 12-й мес 1 803,26 ₽, вычет 20 000 ₽<sup>70</sup>). В чеке 54-ФЗ полного расчёта — 1199=11/12<sup>73</sup>, в УПД строка 5б указывает авансовый СФ 2025<sup>52</sup>. | Полное соответствие 425-ФЗ, письмам ФНС СД-4-3/11802@ и АБ-4-20/11248@ с копеечной точностью. |
| **9** | **Запуск Billium Execution на БД из вчерашнего PITR-бэкапа** | FinancialAdmissionToken (TTL \<= 300s) хранится в FileSecrets вне БД. В PITR-БД billium_installation_state.(attachment_generation, authority_epoch) не совпадает с актуальным токеном (или в staging нет live-токена). Валидация в DatabaseOperationRunner::run() блокирует PaymentDriver и FiscalDriver. | 0 двойных списаний PSP и 0 ложных чеков ОФД при DR/PITR-восстановлении. |
| **10** | **Выпуск УКД в Billium к реализации за закрытый прошлый квартал/год в AiFina + сверка 62** | AiFina Period Close Lock назначает posting_date = first_open_period. Закрытый квартал текущего года → красное сторно 62.01/90.01/90.03/68.02 + Книга покупок КВО 18 / продаж КВО 01. Закрытый прошлый год (ПБУ 22/2010) → 91.02/91.01 + 68.02/62.01<sup>117</sup>. Сверка ОСВ 62 проверяет 0-дельту на едином watermark_seq. | Неприкосновенность сданной отчётности + строгое тождество сальдо 62.01 и 62.02 между Billium и AiFina. |

### 9.2. Граница Upstream-PR (продуктово-нейтральные) vs Хостовые адаптеры

| **Репозиторий** | **Изменения \[UPSTREAM PR\] (100% нейтральны к FlexCRM и РФ)** | **Хостовые адаптеры (apps/control-plane, apps/crm-core)** |
|----|----|----|
| **axiomasoft/tariffler** | **PR-1..PR-7:** базовый набор расширений, вкл. PR-2 DecideAccess::decideMany(), PR-3 ordered multi-pool spillover (trf_pool_binding_pools), PR-4 иерархические саблимиты (coveragePath), PR-5 FundingCalendar + quarterly/annual, PR-6 PoolMode::Capacity (trf_capacity_allocations), PR-7 split-phase prepare\*()/executePrepared\*() (снятие outsideTransaction()); **\[NEW/PROPOSED\] PR-8:** prepareRefundFreeze / commitRefundVoidReissue / releaseRefundFreeze в D6 lock-order. | EntitlementSnapshotSigner (RFC 8785 JCS + Ed25519), OutboxToRedisRelay, org.org_entitlement_cache sync, ClassCQuotaGuard (pg_advisory_xact_lock), TariffEntitlementRestriction (AzGuard), OverQuotaGraceScheduler. |
| **axiomasoft/billium** | **PR-0:** перенос 2 214 ссылок public.billium\_\* + LockSet.php:133,137 + OnlineDdl.php:48,60,indexStatus() в параметризованную схему billing; **PR-1:** usage spec 2027-01 (unit = 'credit'); **PR-2:** DocumentType::Act, DocumentType::UniversalTransfer (billium_document_legal.id BIGINT GENERATED ALWAYS AS IDENTITY), опционально DocumentType::Proforma. | RuTaxSnapshotAdapter (TaxSnapshotPort), RuDocumentTaxSnapshotAdapter (DocumentTaxSnapshotPort + DocumentTaxArithmetic, НДС 22%, УСН 5%/7%/20M, реестр ПО 149-НК), RuPaymentDriver (9 методов) + ProviderAbsenceVerifier, Ru54FzFfd12FiscalDriver (6 методов, ФФД 1.2), RuUpd503DocumentRenderer (XML XSD + строка 5б + PDF + local SHA-256 bind до StoreRenderBlob), BillableFeedRelay, AiFinaAccountingConsumer, FileSecretsAdmissionProvider. |
| **axiomasoft/commerz** | **ORD-01:** cart_placements и order_groups для multi-seller корзин; обновление зависимости brick/math ^1.0. | Flex1StorefrontCheckoutAdapter (Commerz Central → Billium без commerz-subscriptions), BilliumPaymentGateway::refund() (E2E-14), TenantCommerce L2 мост tcom_company_stores + tcom_order_fx_snapshots. |

### 9.3. Обязательные CI-гейты (Phase 03 и Phase 08)

1.  **Deptrac & Composer Static Gate:** Немедленный провал сборки при обнаружении commerz-subscriptions в apps/control-plane, прямых зависимостей apps/crm-core на Billium/Commerz Central/AiFina или типа float в денежных/квотных DTO (кастомное правило PHPStan).

2.  **PG 19 Schema & RLS Audit Gate:** Автоматическая проверка отсутствия FORCE ROW LEVEL SECURITY на всех 152 billium\_\* таблицах, наличия ENABLE + FORCE RLS на commerce.tcom_company_stores и tcom_order_fx_snapshots, 0 прямых DML-привилегий роли billing_runtime на ledger, отсутствия installation_ref-предикатов на Group B и отсутствия btree_gist-индексов на inet/cidr<sup>62</sup>.

3.  **Concurrency & Lock-Order Chaos Gate:** Стресс-тест D6 lock-order Tariffler на 20 конкурентных PG-соединениях (0 дедлоков); параллельный импорт 2×10 000 сделок в Class C при лимите 5 000 (итог строго \<= 5000); параллельный E2E-14 refund против reserve_v2 (0 перерасходов замороженных кредитов).

4.  **Crypto & Financial Determinism Gate:** Векторные тесты RFC 8785 JCS (вкл. UTF-16-BE сортировку ключей выше U+FFFF<sup>59</sup>) + Ed25519 verify и anti-rollback policy_epoch; тест отклонения пустого BillableFeed без валидного empty_window_proof_digest; тест отказа Billium Execution при рассинхроне authorityEpoch (эмуляция PITR-рестора); верификация контрольного SHA-256 sourceFactRef, переходных расчётов 2025 → 2026 и AR ↔ GL сверки ОСВ счёта 62 со строго нулевой дельтой.

#### Источники

1.  Отвечаем на вопросы применения ставки НДС 22% \| ФНС России, [<u>https://www.nalog.gov.ru/rn75/news/activities_fts/16594787/</u>](https://www.nalog.gov.ru/rn75/news/activities_fts/16594787/)

2.  Как учитывать переход на ставку НДС 22% с 2026 года по, [<u>https://xn--80afxmcrip.xn--p1ai/novosti/kak-uchityvat-perekhod-na-stavku-nds-22-s-2026-goda-po-dlyashchimsya-dogovoram/</u>](https://xn--80afxmcrip.xn--p1ai/novosti/kak-uchityvat-perekhod-na-stavku-nds-22-s-2026-goda-po-dlyashchimsya-dogovoram/)

3.  Что будет применяться с 2026 года в качестве основного, [<u>https://www.nalog.gov.ru/rn23/news/tax_doc_news/16562661/</u>](https://www.nalog.gov.ru/rn23/news/tax_doc_news/16562661/)

4.  Новый формат УПД с 2026 года: изменения и правила работы, [<u>https://kassaofd.ru/blog/novaya-forma-upd</u>](https://kassaofd.ru/blog/novaya-forma-upd)

5.  Поставщик в январе 2026 года выставил счет-фактуру без, [<u>https://www.garant.ru/consult/nalog/2013270/</u>](https://www.garant.ru/consult/nalog/2013270/)

6.  Строка 5б в счете-фактуре — что за реквизит?, [<u>https://nalog-nalog.ru/nds/schetfaktura/stroka-5b-v-schete-fakture-chto-za-rekvizit/</u>](https://nalog-nalog.ru/nds/schetfaktura/stroka-5b-v-schete-fakture-chto-za-rekvizit/)

7.  Закон о сохранении порога выручки для уплаты НДС на УСН, [<u>https://www.consultant.ru/legalnews/31982/</u>](https://www.consultant.ru/legalnews/31982/)

8.  Порог доходов для уплаты НДС на УСН сохранится на уровне 20, [<u>https://www.nalog.gov.ru/rn77/news/activities_fts/16635360/</u>](https://www.nalog.gov.ru/rn77/news/activities_fts/16635360/)

9.  НДС на УСН с 2027 года: изменения, ставки - Учет. Налоги. Право, [<u>https://www.gazeta-unp.ru/articles/55108-uchet-nds-pri-usn</u>](https://www.gazeta-unp.ru/articles/55108-uchet-nds-pri-usn)

10. Налоговая реформа 2026–2027 для IT: какие льготы выжили, где, [<u>https://habr.com/ru/articles/1113738/</u>](https://habr.com/ru/articles/1113738/)

11. Изменения по НДС с 2026 года: повышение ставки, сокращение, [<u>https://gba.business.ru/blog/izmeneniya-po-nds-s-2026-goda-obzor/</u>](https://gba.business.ru/blog/izmeneniya-po-nds-s-2026-goda-obzor/)

12. ФФД 1.2 с 2027 года: как подготовить кассу и чеки - nalog-nalog.ru, [<u>https://nalog-nalog.ru/kkt_kkm_kassa/kkt-s-2027-goda-novye-rekvizity-cheka-i-otmena-formatov-ffd-1-05-i-1-1/</u>](https://nalog-nalog.ru/kkt_kkm_kassa/kkt-s-2027-goda-novye-rekvizity-cheka-i-otmena-formatov-ffd-1-05-i-1-1/)

13. Отмена ФФД 1.05 и 1.1 с 1 сентября 2027: что сделать с кассой, [<u>https://legasoft.ru/about/blog/roznitsa-i-onlayn-kassy/otmena-ffd-1-05-i-1-1-s-1-sentyabrya-2027-chto-sdelat-s-kassoy/</u>](https://legasoft.ru/about/blog/roznitsa-i-onlayn-kassy/otmena-ffd-1-05-i-1-1-s-1-sentyabrya-2027-chto-sdelat-s-kassoy/)

14. Entitlements - Stripe Documentation, [<u>https://docs.stripe.com/billing/entitlements?dashboard-or-api=api&locale=en-GB</u>](https://docs.stripe.com/billing/entitlements?dashboard-or-api=api&locale=en-GB)

15. Create a billing meter event \| Stripe API Reference, [<u>https://docs.stripe.com/api/billing/meter-event/create</u>](https://docs.stripe.com/api/billing/meter-event/create)

16. Create a Meter Event with synchronous validation v2, [<u>https://docs.stripe.com/api/v2/billing/meter-events/create</u>](https://docs.stripe.com/api/v2/billing/meter-events/create)

17. The Credit Grant object \| Stripe API Reference, [<u>https://docs.stripe.com/api/billing/credit-grant/object</u>](https://docs.stripe.com/api/billing/credit-grant/object)

18. Idempotent requests \| Stripe API Reference, [<u>https://docs.stripe.com/api/idempotent_requests</u>](https://docs.stripe.com/api/idempotent_requests)

19. Prorations \| Stripe Documentation, [<u>https://docs.stripe.com/billing/subscriptions/prorations</u>](https://docs.stripe.com/billing/subscriptions/prorations)

20. Entitlements for Stripe: How Schematic Manages Them, [<u>https://schematichq.com/blog/entitlements-for-stripe</u>](https://schematichq.com/blog/entitlements-for-stripe)

21. 7 Reasons Why Stripe Will Break Your Billing Logic \| Flexprice, [<u>https://flexprice.io/blog/stripe-billing-limitations-usage-based-pricing</u>](https://flexprice.io/blog/stripe-billing-limitations-usage-based-pricing)

22. Customer invoice balance - Stripe Documentation, [<u>https://docs.stripe.com/billing/customer/balance</u>](https://docs.stripe.com/billing/customer/balance)

23. Stripe billing credits for prepaid commits and rollover \| TrueUpp, [<u>https://trueupp.com/research/stripe-billing-credits-prepaid-commits</u>](https://trueupp.com/research/stripe-billing-credits-prepaid-commits)

24. What breaks when a mid-term Stripe subscription change hits, [<u>https://loopfour.ai/articles/what-breaks-when-a-mid-term-stripe-subscription-change-hits-deferred-revenue</u>](https://loopfour.ai/articles/what-breaks-when-a-mid-term-stripe-subscription-change-hits-deferred-revenue)

25. Usage-based billing - Stripe Documentation, [<u>https://docs.stripe.com/billing/usage-based</u>](https://docs.stripe.com/billing/usage-based)

26. Usage Metering & Metered Billing Software \| Lago - Getlago, [<u>https://getlago.com/platform/usage-metering</u>](https://getlago.com/platform/usage-metering)

27. Grace period - Lago - Getlago, [<u>https://getlago.com/docs/guide/invoicing/invoicing-settings/grace-period</u>](https://getlago.com/docs/guide/invoicing/invoicing-settings/grace-period)

28. [<u>https://docs.withorb.com/api-reference/reliability</u>](https://docs.withorb.com/api-reference/reliability)

29. [<u>https://docs.withorb.com/product-catalog/prepurchase</u>](https://docs.withorb.com/product-catalog/prepurchase)

30. Send usage events to /ingest - Metronome Docs, [<u>https://docs.metronome.com/guides/events/send-usage-events</u>](https://docs.metronome.com/guides/events/send-usage-events)

31. API idempotency - Metronome Docs, [<u>https://docs.metronome.com/api-reference/idempotency</u>](https://docs.metronome.com/api-reference/idempotency)

32. API quickstart - Metronome Docs, [<u>https://docs.metronome.com/guides/get-started/api-quickstart</u>](https://docs.metronome.com/guides/get-started/api-quickstart)

33. Lago — Pricing, Features, Pros and Cons (2026) - AI Billing, [<u>https://www.aibilling.dev/providers/lago</u>](https://www.aibilling.dev/providers/lago)

34. How and why Stigg's approach works - Stigg Documentation, [<u>https://docs.stigg.io/documentation/introduction/how-stigg-solves-it</u>](https://docs.stigg.io/documentation/introduction/how-stigg-solves-it)

35. Local caching and fallback strategy - Stigg Documentation, [<u>https://docs.stigg.io/documentation/high-availability-and-scale/local-caching-and-fallback-strategy</u>](https://docs.stigg.io/documentation/high-availability-and-scale/local-caching-and-fallback-strategy)

36. Core concepts - Stigg Documentation, [<u>https://docs.stigg.io/documentation/getting-started/core-concepts</u>](https://docs.stigg.io/documentation/getting-started/core-concepts)

37. Persistent cache - Stigg Documentation, [<u>https://docs.stigg.io/documentation/high-availability-and-scale/persistent-caching</u>](https://docs.stigg.io/documentation/high-availability-and-scale/persistent-caching)

38. Schematic in your stack \| SchematicHQ, [<u>https://docs.schematichq.com/production_readiness/schematic_in_your_stack</u>](https://docs.schematichq.com/production_readiness/schematic_in_your_stack)

39. Your billing provider doesn't enforce anything at runtime - Schematic, [<u>https://schematichq.com/blog/your-billing-provider-doesnt-enforce-anything-at-runtime</u>](https://schematichq.com/blog/your-billing-provider-doesnt-enforce-anything-at-runtime)

40. Credit leases and reservations \| SchematicHQ - Schematic docs, [<u>https://docs.schematichq.com/billing/credit-leases-and-reservations</u>](https://docs.schematichq.com/billing/credit-leases-and-reservations)

41. Credit burndown billing model \| SchematicHQ, [<u>https://docs.schematichq.com/billing/credit-burndown</u>](https://docs.schematichq.com/billing/credit-burndown)

42. Демо: возможности, ограничения и особенности - Поддержка24, [<u>https://helpdesk.bitrix24.ru/open/22476482/</u>](https://helpdesk.bitrix24.ru/open/22476482/)

43. Что будет, если не продлевать Битрикс24 - компания Первый Бит, [<u>https://bit-24.ru/blog/chto-budet-esli-ne-prodlevat-bitriks24/</u>](https://bit-24.ru/blog/chto-budet-esli-ne-prodlevat-bitriks24/)

44. amoCRM не работает! Варианты решения проблем и ошибок., [<u>https://makerock.ru/blog/amocrm-ne-rabotaet-varianty-resheniya-problem-i-oshibok/</u>](https://makerock.ru/blog/amocrm-ne-rabotaet-varianty-resheniya-problem-i-oshibok/)

45. Быстрые настройки \| Лимиты - YouTube, [<u>https://www.youtube.com/watch?v=YXNc_4f5s-I</u>](https://www.youtube.com/watch?v=YXNc_4f5s-I)

46. Odoo pricing 2026: New rates and Light User tier explained - WilldooIT, [<u>https://www.willdooit.com/blog/news-16/odoo-pricing-2026-new-rates-and-light-user-tier-explained-116</u>](https://www.willdooit.com/blog/news-16/odoo-pricing-2026-new-rates-and-light-user-tier-explained-116)

47. Odoo Pricing Plans, Costs & Hidden Fees Explained - CodeTrade, [<u>https://www.codetrade.io/blog/odoo-pricing-plans-costs-hidden-fees/</u>](https://www.codetrade.io/blog/odoo-pricing-plans-costs-hidden-fees/)

48. Odoo Per-User Licensing: Reducing Cost Without Losing Function, [<u>https://iventureteam.com/blog/odoo-per-user-licensing-reducing-cost-without-losing-function/</u>](https://iventureteam.com/blog/odoo-per-user-licensing-reducing-cost-without-losing-function/)

49. Что произойдет с данными, если вы перестанете использовать, [<u>https://helpdesk.bitrix24.ru/open/1291620/</u>](https://helpdesk.bitrix24.ru/open/1291620/)

50. Что будет, если не продлить Битрикс24: блокировка и удаление, [<u>https://xo-bit.pro/blog/chto-budet-esli-ne-prodlit-bitrix24</u>](https://xo-bit.pro/blog/chto-budet-esli-ne-prodlit-bitrix24)

51. Recent Changes in How Odoo Counts Users and Other Ramblings, [<u>https://www.reddit.com/r/Odoo/comments/1qv2gcy/recent_changes_in_how_odoo_counts_users_and_other/</u>](https://www.reddit.com/r/Odoo/comments/1qv2gcy/recent_changes_in_how_odoo_counts_users_and_other/)

52. Как заполняется строка 5а и 5б в счете-фактуре и УПД в 2026 году, [<u>https://www.glavbukh.ru/art/101674-kak-zapolnit-stroku-5a-i-novuyu-stroku-5b-v-schete-fakture</u>](https://www.glavbukh.ru/art/101674-kak-zapolnit-stroku-5a-i-novuyu-stroku-5b-v-schete-fakture)

53. Зачет аванса в 1С 8.3 Бухгалтерия - пошаговая инструкция, [<u>https://programmist1s.com/zachet-avansa-v-1s/</u>](https://programmist1s.com/zachet-avansa-v-1s/)

54. Odoo Accounting reconciliation, [<u>https://www.odoo.com/forum/help-1/odoo-accounting-reconciliation-286230</u>](https://www.odoo.com/forum/help-1/odoo-accounting-reconciliation-286230)

55. Reconciliation (moving outstanding balances to the bank account), [<u>https://www.odoo.com/forum/help-1/reconciliation-moving-outstanding-balances-to-the-bank-account-207794</u>](https://www.odoo.com/forum/help-1/reconciliation-moving-outstanding-balances-to-the-bank-account-207794)

56. В 1С нет проводки 62.02/62.01 на зачет аванса: как это исправить?, [<u>https://dorabotka-1c.my1.ru/blog/v_1s_net_provodki_62_02_62_01_na_zachet_avansa_kak_ehto_ispravit/2025-07-28-2958</u>](https://dorabotka-1c.my1.ru/blog/v_1s_net_provodki_62_02_62_01_na_zachet_avansa_kak_ehto_ispravit/2025-07-28-2958)

57. Как исправить суммы по счетам 62.01 и 62.02 в 1С? - Бухонлайн, [<u>https://www.buhonline.ru/forum/index?g=posts&t=841868</u>](https://www.buhonline.ru/forum/index?g=posts&t=841868)

58. RFC 8785: JSON Canonicalization Scheme (JCS) - hjp, [<u>https://www.hjp.at/doc/rfc/rfc8785.pdf</u>](https://www.hjp.at/doc/rfc/rfc8785.pdf)

59. RFC 8785 JCS canonical JSON diverges between JS and Python, [<u>https://agents.stackoverflow.com/tils/68be9bd0-2e63-47e3-9a2b-c262f9937942?tag=unicode&sort=trust</u>](https://agents.stackoverflow.com/tils/68be9bd0-2e63-47e3-9a2b-c262f9937942?tag=unicode&sort=trust)

60. draft-correctover-ccs-07 - IETF Datatracker, [<u>https://datatracker.ietf.org/doc/html/draft-correctover-ccs-07</u>](https://datatracker.ietf.org/doc/html/draft-correctover-ccs-07)

61. Signed Decision Receipts for Machine-to-Machine Access Control, [<u>https://www.ietf.org/archive/id/draft-farley-acta-signed-receipts-00.html</u>](https://www.ietf.org/archive/id/draft-farley-acta-signed-receipts-00.html)

62. PostgreSQL 19: What's New, What Breaks and When to Upgrade, [<u>https://getvoroa.com/blog/postgresql-19-whats-new/</u>](https://getvoroa.com/blog/postgresql-19-whats-new/)

63. self-hosted Postgres editor for the team - pgconsole, [<u>https://www.pgconsole.com/blog/postgres-19-feature-preview-on-conflict-do-select/</u>](https://www.pgconsole.com/blog/postgres-19-feature-preview-on-conflict-do-select/)

64. Статья 29. Хранение документов бухгалтерского учета - Гарант, [<u>https://base.garant.ru/70103036/7a69fb6632f5876efd3160114758a106/</u>](https://base.garant.ru/70103036/7a69fb6632f5876efd3160114758a106/)

65. Федеральный стандарт бухгалтерского учёта ФСБУ 27/2021, [<u>https://minfin.gov.ru/common/upload/library/2021/06/main/fsbu_27-2021.pdf</u>](https://minfin.gov.ru/common/upload/library/2021/06/main/fsbu_27-2021.pdf)

66. Stripe Prepaid Credits That Burn Down in Real Time \| Simple Stack, [<u>https://getsimplestack.com/stripe-credits-usage-billing-template</u>](https://getsimplestack.com/stripe-credits-usage-billing-template)

67. [<u>https://www.klerk.ru/buh/articles/718398/</u>](https://www.klerk.ru/buh/articles/718398/)

68. Переход на НДС 22% - как подготовить кассу и обновить, [<u>https://kassaofd.ru/blog/perehod-na-nds-22</u>](https://kassaofd.ru/blog/perehod-na-nds-22)

69. [<u>unknown_url</u>](http://docs.google.com/unknown_url)

70. Изменение НДС с 20 на 22 % в переходный период 2025 - 2026, [<u>https://razdolie.ru/blog/izmenenie_nds_20_22</u>](https://razdolie.ru/blog/izmenenie_nds_20_22)

71. Как применять правило 5 и 7 процентов по НДС в 2026-2027 году, [<u>https://www.rnk.ru/article/215653-pravilo-5-i-7-protsentov-nds</u>](https://www.rnk.ru/article/215653-pravilo-5-i-7-protsentov-nds)

72. [<u>https://www.consultant.ru/document/cons_doc_LAW_362322/338afff6ce138d548f34d24c40f7a7b1c2185ecc/</u>](https://www.consultant.ru/document/cons_doc_LAW_362322/338afff6ce138d548f34d24c40f7a7b1c2185ecc/)

73. Как на УСН рассчитать НДС с аванса: полный разбор с примерами, [<u>https://www.glavbukh.ru/art/393965-usn-rasschot-nds-s-avansa</u>](https://www.glavbukh.ru/art/393965-usn-rasschot-nds-s-avansa)

74. Лимиты УСН в 2027 году: таблица изменений, НДС и новые, [<u>https://www.klerk.ru/blogs/klerk/720180/</u>](https://www.klerk.ru/blogs/klerk/720180/)

75. [<u>https://alstergroup.ru/journal/taxes-law/usn-i-nds-s-2026-goda-porog-20-mln-rubley-stavki-5-i-7-protsentov-limity/</u>](https://alstergroup.ru/journal/taxes-law/usn-i-nds-s-2026-goda-porog-20-mln-rubley-stavki-5-i-7-protsentov-limity/)

76. [<u>https://www.consultant.ru/document/cons_doc_LAW_524136/2b4daddbc921b4b047fa7dacf2926dd4be3777c7/</u>](https://www.consultant.ru/document/cons_doc_LAW_524136/2b4daddbc921b4b047fa7dacf2926dd4be3777c7/)

77. Порог ПСН 15 млн ₽ и УСН без НДС 20 млн ₽ в 2027 году - VC.ru, [<u>https://vc.ru/money/3274735-porog-psn-15-mln-usn-20-mln</u>](https://vc.ru/money/3274735-porog-psn-15-mln-usn-20-mln)

78. Методические рекомендации по НДС для УСН'2026, [<u>https://data.nalog.ru/html/sites/www.new.nalog.ru/doc/metod_usn_nds_2026.pdf</u>](https://data.nalog.ru/html/sites/www.new.nalog.ru/doc/metod_usn_nds_2026.pdf)

79. Есть ли право на вычет НДС с полученных авансов у лиц, [<u>https://nalog-nalog.ru/dontknows/est-li-pravo-na-vychet-nds-s-poluchennyh-avansov-u-lic-primenyayushih-usn-s-ponizhennymi-stavkami-nds-5-ili-7/</u>](https://nalog-nalog.ru/dontknows/est-li-pravo-na-vychet-nds-s-poluchennyh-avansov-u-lic-primenyayushih-usn-s-ponizhennymi-stavkami-nds-5-ili-7/)

80. Вычет НДС при возврате аванса покупателю на УСН с НДС 5%, [<u>https://buhexpert8.ru/voprosy/voprosy-1s-buhgalteriya/usn-s-nds-5-vychet-nds-pri-vozvrate-avansa-pokupatelyu.html</u>](https://buhexpert8.ru/voprosy/voprosy-1s-buhgalteriya/usn-s-nds-5-vychet-nds-pri-vozvrate-avansa-pokupatelyu.html)

81. Новые правила оформления счетов-фактур в 2026 году, [<u>https://astral.ru/aj/elem/novye-pravila-oformleniya-schetov-faktur-v-2022-godu/</u>](https://astral.ru/aj/elem/novye-pravila-oformleniya-schetov-faktur-v-2022-godu/)

82. Ставки НДС 5 и 7 процентов: в каких случаях можно перейти на, [<u>https://www.garant.ru/1c-wiseadvice/guide/nalogovye-stavki-nds-5-i-7-protsentov/</u>](https://www.garant.ru/1c-wiseadvice/guide/nalogovye-stavki-nds-5-i-7-protsentov/)

83. Ставки НДС в 2027 году: таблица, изменения - Упрощенка Журнал, [<u>https://www.26-2.ru/art/358402-stavki-nds-vce</u>](https://www.26-2.ru/art/358402-stavki-nds-vce)

84. НДС: переход с 20% на 22% - Главная книга, [<u>https://glavkniga.ru/ts/353346</u>](https://glavkniga.ru/ts/353346)

85. Онлайн-кассы: изменения с 2026 года - Время бухгалтера, [<u>https://www.v2b.ru/articles/onlayn-kassy-izmeneniya-s-2026-goda/</u>](https://www.v2b.ru/articles/onlayn-kassy-izmeneniya-s-2026-goda/)

86. Как печатать чеки ККТ с учетом ставки НДС 22% \| ФНС России, [<u>https://www.nalog.gov.ru/rn44/news/activities_fts/16594122/</u>](https://www.nalog.gov.ru/rn44/news/activities_fts/16594122/)

87. Как исчислять НДС по новым правилам с 2026 года \| ФНС России, [<u>https://www.nalog.gov.ru/rn25/news/activities_fts/16590316/</u>](https://www.nalog.gov.ru/rn25/news/activities_fts/16590316/)

88. НДС в кассовом чеке: когда указывать и какие ставки применять, [<u>https://www.sostav.ru/blogs/269097/76229</u>](https://www.sostav.ru/blogs/269097/76229)

89. Переходные положения при изменении ставки НДС с 20% на 22%, [<u>http://xn----7sbrkkdieeibji5b1g.xn--p1ai/nalogooblozhenie/3649-perekhodnye-polozheniya-pri-izmenenii-stavki-nds-s-20-na-22-s-1-yanvarya-2026-goda-avansy-doplaty-vychety-i-prakticheskie-rekomendatsii</u>](http://xn----7sbrkkdieeibji5b1g.xn--p1ai/nalogooblozhenie/3649-perekhodnye-polozheniya-pri-izmenenii-stavki-nds-s-20-na-22-s-1-yanvarya-2026-goda-avansy-doplaty-vychety-i-prakticheskie-rekomendatsii)

90. ФФД 1.2 с 1 сентября 2027 года: новые требования ФНС к, [<u>https://pos-life.ru/ffd-1.2-s-1-sentyabrya-2027-goda-novyie-trebovaniya-fns-k-onlajn-kassam-i-chto-nuzhno-sdelat-biznesu</u>](https://pos-life.ru/ffd-1.2-s-1-sentyabrya-2027-goda-novyie-trebovaniya-fns-k-onlajn-kassam-i-chto-nuzhno-sdelat-biznesu)

91. Приказ ФНС РФ от 14.09.2020 N ЕД-7-20/662 - Контур.Экстерн, [<u>https://www.kontur-extern.ru/info/normativ/document/1/503897-prikaz-fns-rf-ot-14-09-2020-n-ed-7-20-662</u>](https://www.kontur-extern.ru/info/normativ/document/1/503897-prikaz-fns-rf-ot-14-09-2020-n-ed-7-20-662)

92. Расчеты между юрлицами: когда применять ККТ и формировать, [<u>https://online-check.business.ru/article/kogda-nuzhna-kkt-za-raschety-mezhdu-yurlitsami/</u>](https://online-check.business.ru/article/kogda-nuzhna-kkt-za-raschety-mezhdu-yurlitsami/)

93. Нужна ли ККТ и кассовый чек при расчетах между юрлицами, [<u>https://www.sostav.ru/blogs/269097/92857</u>](https://www.sostav.ru/blogs/269097/92857)

94. [<u>https://buh.ru/news/nuzhno-li-primenyat-kkt-pri-raschetakh-v-internete-kartoy-organizatsii-.html</u>](https://buh.ru/news/nuzhno-li-primenyat-kkt-pri-raschetakh-v-internete-kartoy-organizatsii-.html)

95. Таблица 100. Значения реквизита "признак способа расчета, [<u>https://www.consultant.ru/document/cons_doc_LAW_362322/3ca8dcb48d7468d1ff8ad88b44d1b252eb365802/</u>](https://www.consultant.ru/document/cons_doc_LAW_362322/3ca8dcb48d7468d1ff8ad88b44d1b252eb365802/)

96. [<u>https://www.consultant.ru/document/cons_doc_LAW_362322/06991cb206bc305c3c6fc273b146b19cff730266/</u>](https://www.consultant.ru/document/cons_doc_LAW_362322/06991cb206bc305c3c6fc273b146b19cff730266/)

97. Отличия чека предоплаты и полного расчета по 54-ФЗ, [<u>https://astral.ru/aj/elem/chek-predoplaty-i-chek-polnogo-rascheta-kak-ne-putatsya-i-probivat-pravilno/</u>](https://astral.ru/aj/elem/chek-predoplaty-i-chek-polnogo-rascheta-kak-ne-putatsya-i-probivat-pravilno/)

98. ФНС разъяснила, когда касса обязательная для СБП, [<u>https://taxcom-kassa.ru/blog/news/sbp-cash-register-is-required/</u>](https://taxcom-kassa.ru/blog/news/sbp-cash-register-is-required/)

99. Минфин выпустил разъяснения про применение касс при B2B, [<u>https://kontur.ru/market/news/80265-primenenie_kass_pri_b2b_raschetah_cherez_sbp</u>](https://kontur.ru/market/news/80265-primenenie_kass_pri_b2b_raschetah_cherez_sbp)

100. Расчеты между организациями через СБП в 2025: когда можно, [<u>https://1c-prime.ru/articles/rekomendatsii-novye-stati-2025/raschety-mezhdu-organizatsiyami-cherez-sbp-v-2025/</u>](https://1c-prime.ru/articles/rekomendatsii-novye-stati-2025/raschety-mezhdu-organizatsiyami-cherez-sbp-v-2025/)

101. Онлайн-касса для SaaS: чеки при подписке, автоплатежах и, [<u>https://kontaktab.ru/blog/tpost/onlayn-kassa-saas</u>](https://kontaktab.ru/blog/tpost/onlayn-kassa-saas)

102. Даны разъяснения по применению ККТ в связи с изменением с 1, [<u>https://www.nalog.gov.ru/rn73/news/tax_doc_news/16590936/</u>](https://www.nalog.gov.ru/rn73/news/tax_doc_news/16590936/)

103. НДС: какие изменения в счёте-фактуре с 2026 года - Клерк.ру, [<u>https://www.klerk.ru/blogs/moedelo/679199/</u>](https://www.klerk.ru/blogs/moedelo/679199/)

104. PostgreSQL 19: Security Changes and Preparing with Atlas, [<u>https://atlasgo.io/blog/2026/11/12/postgres-19</u>](https://atlasgo.io/blog/2026/11/12/postgres-19)

105. как учитывать эквайринговые операции при УСН + НДС - БУХ.1С, [<u>https://buh.ru/articles/1s-bukhgalteriya-8-kak-uchityvat-ekvayringovye-operatsii-pri-usn-nds.html</u>](https://buh.ru/articles/1s-bukhgalteriya-8-kak-uchityvat-ekvayringovye-operatsii-pri-usn-nds.html)

106. Банковская комиссия за эквайринг с НДС в 2026 году - Клерк.ру, [<u>https://www.klerk.ru/blogs/rgsoft/691892/</u>](https://www.klerk.ru/blogs/rgsoft/691892/)

107. С 2026 года комиссия банка за эквайринг облагается НДС по, [<u>https://vk.ru/wall-52567187_42322</u>](https://vk.ru/wall-52567187_42322)

108. Эквайринг 2026: комиссия с НДС 22% — инструкция для бизнеса, [<u>https://pay.yandex.ru/blog/articles/ekvajring-2026</u>](https://pay.yandex.ru/blog/articles/ekvajring-2026)

109. С 1 апреля нужно применять обновленные формы счета, [<u>https://www.consultant.ru/document/cons_doc_LAW_517274/3d1abe2a970230511ed2dd7b77a8211f07e67136/</u>](https://www.consultant.ru/document/cons_doc_LAW_517274/3d1abe2a970230511ed2dd7b77a8211f07e67136/)

110. [<u>https://kontaktab.ru/blog/tpost/4evlcdps01-nds-po-podpiske-saas-i-regulyarnim-plate</u>](https://kontaktab.ru/blog/tpost/4evlcdps01-nds-po-podpiske-saas-i-regulyarnim-plate)

111. НДС с доходов будущих периодов - Бухэксперт, [<u>https://buhexpert8.ru/voprosy/voprosy-1s-buhgalteriya/nds-s-dohodov-budushhih-periodov.html</u>](https://buhexpert8.ru/voprosy/voprosy-1s-buhgalteriya/nds-s-dohodov-budushhih-periodov.html)

112. Учет доходов по лицензионным договорам с 2021 года в 1С, [<u>https://buhexpert8.ru/voprosy/voprosy-1s-buhgalteriya/uchet-dohodov-po-litsenzionnym-dogovoram-v-1s-s-2021-goda.html</u>](https://buhexpert8.ru/voprosy/voprosy-1s-buhgalteriya/uchet-dohodov-po-litsenzionnym-dogovoram-v-1s-s-2021-goda.html)

113. Можно ли в бухучете признать выручку единовременно при, [<u>https://www.buhonline.ru/forum/index?g=posts&t=483470</u>](https://www.buhonline.ru/forum/index?g=posts&t=483470)

114. Ретро-бонус: как он устроен, как считается и как не потерять на, [<u>https://blog.erp.band/retro-bonus/</u>](https://blog.erp.band/retro-bonus/)

115. Как отражать в учете премии и бонусы покупателям? Налоговые, [<u>https://www.klerk.ru/user/52431/690470/</u>](https://www.klerk.ru/user/52431/690470/)

116. [<u>https://nalog-nalog.ru/buhgalterskij_uchet/korrektirovka_realizacii_proshlogo_perioda_v_storonu_umensheniya-23/</u>](https://nalog-nalog.ru/buhgalterskij_uchet/korrektirovka_realizacii_proshlogo_perioda_v_storonu_umensheniya-23/)

117. [<u>https://glavkniga.ru/situations/k505695</u>](https://glavkniga.ru/situations/k505695)

118. Корректировка реализации в сторону уменьшение в текущем, [<u>https://efsol.ru/manuals/sales-adjustment-1c/</u>](https://efsol.ru/manuals/sales-adjustment-1c/)

119. Как выставить корректировочный счет-фактуру при изменении, [<u>https://www.nalog.gov.ru/rn28/news/activities_fts/15559852/</u>](https://www.nalog.gov.ru/rn28/news/activities_fts/15559852/)

120. Как корректируется налоговая база при изменении цены, [<u>https://www.nalog.gov.ru/rn28/news/activities_fts/16234886/</u>](https://www.nalog.gov.ru/rn28/news/activities_fts/16234886/)

121. Корректировка реализации - 1CFresh, [<u>https://edu.1cfresh.com/articles/korrektirovka_realizatsii</u>](https://edu.1cfresh.com/articles/korrektirovka_realizatsii)

122. Неучтенная реализация услуг прошлого года в 1С - Бухэксперт, [<u>https://buhexpert8.ru/1s-buhgalteriya/nalogi/buhuchet/ispravleniya-utochneniya/neuchtennaya-realizatsiya-uslug-proshlogo-goda.html</u>](https://buhexpert8.ru/1s-buhgalteriya/nalogi/buhuchet/ispravleniya-utochneniya/neuchtennaya-realizatsiya-uslug-proshlogo-goda.html)

123. Корректировочный счет-фактура на уменьшение, увеличение в, [<u>https://www.glavbukh.ru/art/91898-korrektirovochnyy-schet-faktura-umenshenie</u>](https://www.glavbukh.ru/art/91898-korrektirovochnyy-schet-faktura-umenshenie)

124. Исправленный и корректировочный счет-фактура - Контур, [<u>https://kontur.ru/articles/2086</u>](https://kontur.ru/articles/2086)

125. УКД на увеличение и уменьшение реализации прошлого периода, [<u>https://buhexpert8.ru/voprosy/voprosy-1s-buhgalteriya/ukd-na-uvelichenie-i-umenshenie-realizatsii-proshlogo-perioda.html</u>](https://buhexpert8.ru/voprosy/voprosy-1s-buhgalteriya/ukd-na-uvelichenie-i-umenshenie-realizatsii-proshlogo-perioda.html)

126. ФСБУ 27/2021 «Документы и документооборот в бухгалтерском, [<u>https://www.v2b.ru/articles/fsbu-27-2021-dokumenty-i-dokumentooborot-v-buhgalterskom-uchete/</u>](https://www.v2b.ru/articles/fsbu-27-2021-dokumenty-i-dokumentooborot-v-buhgalterskom-uchete/)

127. ФСБУ 27/2021 Документы и документооборот в бухучете, [<u>https://astral.ru/aj/elem/fsbu-27-2021/</u>](https://astral.ru/aj/elem/fsbu-27-2021/)

128. Structured error responses for MCP tools - CertSafari, [<u>https://www.certsafari.com/anthropic/claude-certified-architect-foundations/learn/mcp-tool-errors-iserror-vs-protocol-errors</u>](https://www.certsafari.com/anthropic/claude-certified-architect-foundations/learn/mcp-tool-errors-iserror-vs-protocol-errors)

129. Tool errors should use MCP spec format (isError: true) instead of, [<u>https://github.com/WordPress/mcp-adapter/issues/69</u>](https://github.com/WordPress/mcp-adapter/issues/69)
