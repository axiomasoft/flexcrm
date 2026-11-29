# Архитектурно-инженерный аудит Wave 1.5: Calendar и Attendance (схема office_ops, Phase 09)

Схема office_ops внутри apps/crm-core (Plane 2, выделенная БД аккаунта acc\_\<hex\> на PostgreSQL 19.0<sup>1</sup>, PHP 8.6<sup>3</sup>, Laravel 13.44+<sup>4</sup>) финализирована в объёме **32 таблиц**: 19 базовых и 13 вспомогательных (16 таблиц Calendar и 16 таблиц Attendance). Все временные, долевые и расчётные величины выражены строго целыми типами (integer минуты/секунды, smallint базисные пункты fte_bps 1..10000, integer микроградусы координат, bigint minor units) с полным исключением float.

По состоянию нормативной и технологической базы на ноябрь 2026 года аудит устраняет четыре критических блокера, отсутствующих в типовых реализациях. Во-первых, в PostgreSQL 19 темпоральный ключ WITHOUT OVERLAPS не поддерживает частичный предикат WHERE<sup>5</sup>, а синтаксис UPDATE/DELETE ... FOR PORTION OF был исключён из финального релиза 19.0<sup>1</sup>, поэтому анти-овербукинг \#9 и анти-пересечение отсутствий \#47 реализуются строго через partial EXCLUDE USING gist с защитой от пустых и бесконечных интервалов (NOT isempty, NOT lower_inf, NOT upper_inf). Во-вторых, библиотека rlanvin/php-rrule подвержена дефекту PHP 8.1+ timelib на осеннем переходе DST (#120)<sup>6</sup>, не поддерживает плавающий DTSTART (#75)<sup>7</sup> и не ограничивает RRULE DoS<sup>8</sup>, поэтому экспансия выносится в двухфазный RecurrenceEngine (UTC-генерация + явный резолвер DateTimeZone::getTransitions()). В-третьих, Федеральный закон от 25.05.2026 № 144-ФЗ (вступил в силу 01.09.2026) изменил ст. 99, 125, 152 и 185.1 ТК РФ: годовой предел сверхурочных увеличен до 240 ч при наличии коллективного договора или отраслевого соглашения, суточный лимит установлен как 4 ч в день, а начиная со **121-го часа в календарном году (\>7200 мин)** каждый час переработки оплачивается строго в двойном размере без градации «первые 2 часа ×1.5»<sup>9</sup>. В-четвёртых, Федеральный закон от 24.06.2025 № 156-ФЗ (с 01.09.2025) запретил объединять согласие на обработку ПДн с офертой или общим чекбоксом<sup>14</sup>, что требует выделенной таблицы доказательного аудита согласий cal_booking_consents со сроком хранения 3 года<sup>16</sup>.

Все 12 release-blocker инвариантов (#9–#13, \#44–#50), L2 RLS под непривилегированной ролью crm_core_runtime (NOBYPASSRLS, ENABLE + FORCE ROW LEVEL SECURITY, InitPlan-функции = ANY(uuid\[\])<sup>18</sup>), запрет сетевого/файлового I/O внутри DB::transaction(), единый планировщик WakeupDriver (tasks.sys_wakeups, 0 per-module cron) и запрет сессионных pg_advisory_lock под PgBouncer transaction pooling<sup>20</sup> заложены непосредственно в DDL, FSM и сервисные контракты.

## 1. Конкурентный и SOTA-бенчмарк

| **Критерий** | **Google Calendar / MS Graph** | **Cal.com / Cronofy** | **Bitrix24** | **1С:ЗУП 3.1 (эталон ТК РФ)** | **Odoo 19–20 / Clockify / Tempo** | **Решение FlexCRM (Wave 1.5)** |
|----|----|----|----|----|----|----|
| Повторения (RRULE) и DST | Google хранит master + originalStartTime; по данным практиков, split создаёт \_R sub-series с запретом PUT и осиротением будущих исключений<sup>22</sup>. MS Graph calendarView ограничен окном 1825 дней<sup>24</sup>. | Делегируют хранение повторений провайдеру; расхождения таймзон сдвигают доступные слоты. | По документации, внешний CalDAV работает только в одну сторону (pull)<sup>25</sup>; интеграторы фиксируют рассинхрон и сбои повторений<sup>26</sup>. | Нет iCalendar RRULE; циклические сменные графики с датой отсчёта. | Базовые повторения без полного RFC 5545. | RFC 5545 master + cal_event_overrides + материализованный горизонт 12 мес. (cal_event_instances) через WakeupDriver; явный DST gap/fold resolver и аудит tzdata_version (#11). |
| Анти-овербукинг ресурсов | Exchange Room Mailbox AutoAccept (AllowConflicts=False) — асинхронный почтовый цикл, подверженный сбоям авто-отклонения при изменении состава участников<sup>27</sup>. | В трекере Cal.com зафиксированы check-then-act гонка бронирования (#30374)<sup>29</sup> и блокировка всех RR-хостов одной резервацией (#24519)<sup>30</sup>. | Проверка занятости на прикладном уровне; конфликты переговорных при параллельном бронировании<sup>26</sup>. | Не применимо. | Нет DB-level исключения пересечений. | Строгий PG 19 partial EXCLUDE USING gist (resource_id WITH =, slot WITH &&) WHERE (status IN ('held','confirmed')) на \[) tstzrange (#9); held_until sweep через WakeupDriver + self-healing. |
| Движок ссылок бронирования | Базовые Appointment Schedules / MS Bookings без весового round-robin. | Cal.com реализует стэкируемые буферы, min notice, daily cap, RR-веса<sup>31</sup>; известные баги: \#29532 (утечка afterEventBuffer за границу запроса)<sup>33</sup>, \#29797 (игнорирование занятого fixed host)<sup>34</sup>. | Базовые слоты без весового RR и 2-фазного hold. | Не применимо. | Нет встроенного booking engine. | cal_booking_types с O((N+M) log(N+M)) sweep-line, расширенной предвыборкой под макс. буферы, строгим Fixed ∩ RR_union, 2-фазным held → confirmed, 256-бит opaque token и таблицей согласий 156-ФЗ cal_booking_consents. |
| Двусторонняя синхронизация и echo-loop | Google syncToken (410 GONE на сброс)<sup>35</sup>; в MS Graph calendarView/delta пользователи фиксируют зацикливание nextLink<sup>36</sup> и webhook-штормы (5–6 вызовов на правку)<sup>37</sup>. | Cronofy подавляет self-origin webhooks<sup>38</sup>, применяет HMAC-SHA256, бакетизацию штормов и периодический full-reconcile<sup>37</sup>. | Односторонний внешний CalDAV<sup>25</sup>; пользователи и партнёры фиксируют дубликаты и приостановку sync с Google<sup>40</sup>. | Не применимо. | Односторонние или ручные коннекторы. | 3-фазный Zero-I/O-in-TX конвейер (Pull → PG UPSERT → Outbound Intent Push); sabre/dav 4.7+ (RFC 4791/6578 + fallback ctag/ETag<sup>42</sup>); JCS-хеш last_synced_hash + sync_origin; XChaCha20-Poly1305 (#10, \#12). |
| Связка встреч с CRM | Через внешние коннекторы (Power Automate / Salesloft) с риском циклов и сброса непереданных полей при Update<sup>43</sup>. | Внешние webhooks без транзакционной атомарности. | Сильная связка встреч со сделками<sup>44</sup>, но отсутствие единой блокировки ведёт к рассинхрону с внешними календарями. | Нет CRM. | Слабая связность без единой транзакции. | MeetingPairService в одной PG-транзакции с pg_try_advisory_xact_lock и фиксированным порядком cal_events → crm_activities + синхронный TimelineWriter + проверка L2 RLS. |
| Учёт времени по ТК РФ и форма Т-13 | Отсутствует. | Отсутствует. | Start/pause/stop и базовые графики<sup>45</sup>, без нативного Т-13, СУРВ и норм ст. 95/96/104/124/152. | Полный эталон: Т-13 (ОКУД 0301008), раздельный учёт Я/Н и РВ/Н (с 3.1.36.41)<sup>47</sup>, ст. 124 (исправление отпуска)<sup>49</sup>, 144-ФЗ (120/240 ч)<sup>12</sup>, Приказ 588н<sup>50</sup>. | Odoo Attendances (EU CJEU комплаенс), без ТК РФ, ПП РФ о переносах и формы Т-13<sup>51</sup>. | Полный комплаенс ТК РФ (144-ФЗ 120/240 ч, ПП РФ № 1466 и № 1187, региональные праздники, переходящие смены, ст. 124/120 atomic split, Т-13 в Vaulter под Legal Hold 5/50 лет) + экспорт в AiFina и 1С:ЗУП. |
| Разделение HR-табеля и проектного трекинга | Не применимо. | Не применимо. | Смешивает рабочий день и задачи в общих сценариях учёта<sup>52</sup>, создавая риск двойного счёта. | Только HR/табель. | Odoo строго разделяет Attendances («когда») и Timesheets («над чем»)<sup>51</sup>; Clockify/Tempo создают двойное хранилище поверх Jira<sup>55</sup>. | Жёсткая изоляция: att_day_sessions (confirmed only, \#49) → att_timesheet_daily; tsk.timelog.added проецируется строго read-only в att_task_timelog_summaries, 0 влияния на Т-13. |
| Anti-Surveillance и 152-ФЗ | Не применимо. | ISO 27001/SOC 2, GDPR<sup>56</sup>. | Скриншоты и трекинг активности через маркетплейс-приложения. | Сертификация ФСТЭК для ПДн<sup>47</sup>, без трекинга экранов. | Clockify (платные тарифы) и плагины Odoo предлагают скриншоты, idle-трекинг, GPS<sup>57</sup>. | Архитектурный запрет surveillance (#46); opt-in гео/IP выключен по умолчанию, защищён CHECK на ЛНА/РКН (#45), автоудаление сырых координат WakeupDriver. |

Разбор отказов конкурентов формирует три обязательных инженерных требования для Phase 09. Во-первых, для v1.1 адаптеров Google/MS Graph закрепляются защитные правила: Google-адаптер обязан отправлять строго PATCH (никогда PUT) с полным массивом recurrence на \_R подсерии<sup>23</sup>, а MS Graph-адаптер обязан выставлять заголовок Prefer: IdType="ImmutableId"<sup>59</sup> и включать circuit-breaker на повтор множества ID между страницами nextLink<sup>36</sup>. Во-вторых, движок cal_booking_types обязан расширять окно предвыборки на максимальную величину буферов (±120 мин) для закрытия дефекта Cal.com \#29532<sup>33</sup>, проверять пустоту пересечения fixed_hosts до объединения RR-пула (закрытие \#29797)<sup>34</sup> и резервировать слот на конкретного assigned_host_user_id (закрытие \#24519)<sup>30</sup>. В-третьих, дедупликация внешней синхронизации никогда не опирается на один iCalUID для экземпляров серии (все вхождения серии разделяют единый UID по RFC 5545<sup>60</sup>): уникальность гарантируется парой (connection_id, external_uid) в связке с JCS-хешем содержимого<sup>61</sup>.

## 2. Часть A: Enterprise Calendar и Resource Booking на PostgreSQL 19

### 2.1 RFC 5545 RRULE Master + Overrides + DST Wall-Clock Preservation

#### Модель серии и детерминированные мутации (this_only \| this_and_following \| all)

Повторяющаяся серия моделируется четырьмя согласованными сущностями: логическим корнем series_root_id (UUID первого master-события), master-записью в cal_events (ical_uid, rrule, timezone, настенное время dtstart_local timestamp without time zone, длительность duration_seconds int, sequence int), точечными модификациями/отменами в cal_event_overrides (уникальный ключ (event_id, recurrence_id_utc)) и 12-месячным индексом чтения cal_event_instances.

**Мутация this_only (целевой экземпляр с оригинальным слотом R_utc / R_local):** транзакция блокирует master-строку cal_events FOR UPDATE и выполняет UPSERT в cal_event_overrides по (event_id, recurrence_id_utc) с override_kind = 'modified' или 'cancelled'. Сохраняются оригинальные cal_events.ical_uid и RECURRENCE-ID = R_utc; инкрементируется исключительно cal_event_overrides.sequence (master sequence остаётся прежним в соответствии с RFC 5546 §4.4.2 и поведением CalDAV-клиентов<sup>63</sup>). При переносе времени или смене места для участников этого экземпляра сбрасывается partstat = 'needs_action' (RFC 5546 §2.1.4<sup>64</sup>). В cal_event_instances точечно обновляется (или удаляется при 'cancelled') ровно одна строка, а для cal_reminders пересчитывается next_fire_at в WakeupDriver.

**Мутация this_and_following (точка разрыва S_utc / S_local):** если S_utc совпадает с первым вхождением серии M1, операция принудительно сводится к all — это предотвращает схлопывание старого мастера в ноль экземпляров (аномалия Google API<sup>22</sup>). В общем случае внутри одной транзакции выполняются следующие шаги:

1.  Блокируется M1 в cal_events FOR UPDATE, затем RecurrenceEngine вычисляет prev_occurrence_utc — последний валидный экземпляр M1 строго до S_utc (без предположений о длине суток для корректности на DST-границах).

2.  Из M1.rrule удаляется COUNT (если присутствовал) и добавляется UNTIL строго в UTC в формате YYYYMMDDTHHMMSSZ (требование RFC 5545 §3.3.10 для zoned DTSTART<sup>66</sup>), равный prev_occurrence_utc; M1.sequence увеличивается на 1.

3.  Создаётся новый master M2 в cal_events с series_root_id = M1.series_root_id, split_from_event_id = M1.id, новым \`ical_uid = uuidv7() \|

\| '@flexcrm.local'(обязательно для RFC 4791, где один ресурс CalDAV хранит одинUID\[cite: 22, 67\]),dtstart_local = new_start_local, timezone = new_tz, duration_seconds = new_duration_seconds. 4. Пересчитывается ограничение M2.rrule: если исходный M1имелCOUNT=N, подсчитывается точное число экземпляров K, сгенерированных M1строго доS_utc(включая отменённыеcancelledoverrides, но исключая пропуски весеннего DST gap по RFC 5545 §3.3.10 \[cite: 66, 68\]), и вM2записываетсяCOUNT = max(1, N - K). Если M1имелUNTIL=U, значение UNTILпереносится вM2. 5. Обрабатываются существующие будущие строки cal_event_overridesсevent_id = M1.id AND recurrence_id_utc \>= S_utc. Если патч this_and_followingменяет только метаданные (название, описание, локацию, участников) без изменения расписания, будущие overrides перепривязываются кM2 (UPDATE cal_event_overrides SET event_id = M2.id), сохраняя точечные пользовательские правки за счёт массива overridden_fields text\[\] (исключает потерю исключений, характерную для Google Calendar API<sup>23</sup>). Если меняется само расписание (rrule, время дня или таймзона), отменённые overrides сопоставляются по локальной дате, а модифицированные переносы отвязываются в самостоятельные одиночные события (rrule = NULL, split_from_event_id = M1.id) с возвратом detached_override_idsв ответе API. 6. Точечно пересобирается материализованный диапазон: дляM1удаляются строкиcal_event_instancesсrecurrence_id_utc \>= S_utc, для M2материализуется 12-месячный горизонт\[S_utc, S_utc + 366d)\`.

**Мутация all:** блокируется cal_events FOR UPDATE, обновляются поля master с сохранением ical_uid и инкрементом sequence. При изменении метаданных существующие cal_event_overrides сохраняют переопределённые в overridden_fields атрибуты; при изменении сетки повторения применяется правило отвязки из шага 5. Затем полностью пересобирается 12-месячное окно в cal_event_instances и перепланируются напоминания в WakeupDriver.

#### Детерминированные правила DST-экспансии (#11) и tzdata-рематериализация

В rlanvin/php-rrule документально зафиксирован дефект \#120 на PHP 8.1+ (связанный с timelib): при итерации через осенний переход DST (fall-back fold, например America/Chicago 2022-11-06 01:00) библиотека возвращает второй, более поздний на 1 час момент (CST -06:00) вместо первого (CDT -05:00)<sup>6</sup>. Кроме того, пропуск несуществующих локальных времён по RFC 5545 §3.3.10 часто нарушается в сторонних движках (например, дефект rrule-temporal \#141<sup>68</sup>). Для безусловного соблюдения \#11 прямой вызов rlanvin/php-rrule с zoned DateTime запрещён; вместо него используется двухфазный RecurrenceEngine.

В **Фазе 1 (UTC-нейтральная календарная генерация)** локальное настенное время dtstart_local передаётся в rlanvin/php-rrule в фиктивной зоне UTC, где DST-переходы отсутствуют и баг timelib невозможен. Если rrule содержит UNTIL в UTC, граница итерации расширяется на +26 часов в локальной сетке, а точная отсечка выполняется по финальному UTC-инстанту после Фазы 2.

В **Фазе 2 (явный резолвинг настенного времени в IANA timezone)** для каждого номинального локального значения L = (Y, M, D, h, m, s) в зоне Z движок читает переходы через DateTimeZone::getTransitions(\$approxTs - 86400, \$approxTs + 86400) и выполняет round-trip проверку local → UTC → local. Поведение на обоих типах переходов (актуально для филиалов Europe/Berlin и America/New_York рядом с Europe/Moscow, где DST отсутствует):

- **Весенний разрыв (Spring-Forward GAP, например America/New_York 2026-03-08 02:30 или Europe/Berlin 2026-03-29 02:30):** для генерируемых повторений RRULE по умолчанию (dst_gap_policy = 'rfc5545_omit') экземпляр строго **пропускается и не расходует COUNT** (RFC 5545 §3.3.10<sup>66</sup>). Для явно введённого пользователем одиночного события или явного DTSTART, попавшего в разрыв, применяется RFC 5545 §3.3.5: вычисление с до-переходным смещением (сдвиг вперёд на величину разрыва, напр. 02:30 EST → 03:30 EDT, 02:30 CET → 03:30 CEST) с установкой флага dst_adjusted = true<sup>70</sup>.

- **Осеннее повторение (Fall-Back FOLD, например America/New_York 2026-11-01 01:30 наступает дважды в EDT -04:00 и EST -05:00, а Europe/Berlin 2026-10-25 02:30 — в CEST +02:00 и CET +01:00):** строго по RFC 5545 §3.3.5 выбирается **первое вхождение** (fold = 0, смещение до перехода: 01:30-04:00 = 05:30Z для Нью-Йорка, 02:30+02:00 = 00:30Z = 03:30 Europe/Moscow для Берлина)<sup>69</sup>. Резолвер явно вычисляет обоих UTC-кандидатов по таблице переходов и берёт min(utc_pre, utc_post), гарантируя независимость от поведения timelib.

- **Вычисление конца интервала:** для обычных событий ends_at = starts_at + duration_seconds (инвариантность физической длительности встречи); для all_day = true границы рассчитываются как локальные полуночи \[D 00:00, D+N 00:00) в timezone (сутки весеннего перехода = 23 ч, осеннего = 25 ч).

**Стратегия обновления tzdata:** контейнеры PHP 8.6 и PostgreSQL 19 должны работать на единой системной базе tzdata (timezone_version_get() === '0.system' и сборка PG --with-system-tzdata, либо синхронный деплой образа)<sup>72</sup>. Каждая строка cal_events фиксирует tzdata_version. При старте новой версии образа maintenance-задача WakeupDriver сравнивает контрольные суммы будущих переходов по pg_timezone_names / DateTimeZone<sup>75</sup> и ставит батчи перематериализации исключительно для будущих экземпляров (materialized_until \> now()) событий из затронутых зон; прошедшие экземпляры не изменяются.

#### Защита от RRULE DoS и 12-месячный горизонт cal_event_instances

Для нейтрализации DoS-векторов (например, FREQ=SECONDLY;UNTIL=99991231T235959Z = 2,5×10¹¹ вхождений или невыполнимых правил вроде FREQ=MONTHLY;BYMONTH=2;BYMONTHDAY=31<sup>8</sup>) RRuleFirewallValidator применяет жёсткие лимиты до записи и до запуска генератора: разрешены только FREQ IN ('DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY') (SECONDLY/MINUTELY/HOURLY отклоняются с 422), INTERVAL в диапазоне 1..1000, COUNT \<= 10000, длина любого списка BYxxx \<= 64, запрет одновременных COUNT и UNTIL (RFC 5545 §3.3.10<sup>76</sup>), запрет BYSETPOS без другого BYxxx<sup>66</sup> и запрет BYHOUR/BYMINUTE/BYSECOND при all_day = true<sup>66</sup>. Генератор RecurrenceEngine ограничен потолком MAX_CANDIDATE_STEPS = 5000 итераций и MAX_INSTANCES_PER_EVENT_WINDOW = 1000 за вызов.

Материализация cal_event_instances охватывает скользящий 12-месячный горизонт (\[max(dtstart_utc, now() - 30d), now() + 366d\]), сохраняя верхнюю границу в cal_events.materialized_until. Проактивное расширение выполняет WakeupDriver: при записи recurring-события регистрируется пробуждение cal.horizon.extend на materialized_until - 30 days, которое достраивает следующие +365 дней пачками по 100 событий (0 per-module cron). Если клиент запрашивает чтение календаря за пределами materialized_until (ширина окна чтения ограничена 93 днями), применяется ленивая read-only проекция в памяти с наложением cal_event_overrides без записи в БД.

| **Решение** | **Почему** | **Отклонённая альтернатива** | **Failure Mode** |
|----|----|----|----|
| Двухфазный RecurrenceEngine (UTC-генерация + DateTimeZone::getTransitions()) поверх rlanvin/php-rrule | Закрывает дефект PHP 8.1+ timelib fold \#120<sup>6</sup> и гарантирует RFC 5545 §3.3.10 omit на gap (#11)<sup>66</sup>. | Прямая передача zoned DateTime в php-rrule | Сдвиг повторений на +1 ч на осеннем DST и некорректный расход COUNT на весеннем разрыве. |
| Разрыв this_and_following через UNTIL (UTC) + новый master M2 с новым ical_uid и общим series_root_id | Совместимость с RFC 4791 (1 ресурс = 1 UID), Google Calendar API и Exchange<sup>22</sup>; перенос будущих overrides. | Использование RECURRENCE-ID;RANGE=THISANDFUTURE в одном VEVENT | Не поддерживается Google Calendar v3 и MS Graph; клиенты CalDAV ломают каскадные THISANDFUTURE. |
| Запрет SECONDLY/MINUTELY/HOURLY + MAX_CANDIDATE_STEPS=5000 + скользящий горизонт 12 мес. в WakeupDriver | Блокирует CPU/RAM DoS и раздувание cal_event_instances; 0 per-module cron. | Материализация до 2099 г. или on-the-fly экспансия для каждого FreeBusy | OOM/timeout на FreeBusy по 20 участникам или деградация GiST-индексов. |

### 2.2 FreeBusy Sweep-Line и Booking Links (cal_booking_types)

#### Алгоритм Sweep-Line за O((N + M) log(N + M))

Входные ограничения: до K \<= 20 участников (Tariffler лимит calendar.max_freebusy_participants = 20), диапазон \[query_start_utc, query_end_utc) шириной не более 62 дней (сопоставимо с лимитом MS Graph getSchedule<sup>78</sup>), опции respect_work_schedules, respect_absences.

Вычисление выполняется в четыре последовательных этапа:

1.  **Вычисление ACL (view_busy \< view \< edit):** для каждого участника u и календаря c рассчитывается эффективный доступ актора effective_acl = MAX(owner → edit, cal_calendar_shares.access_level, company_default_acl, sck_group_membership_acl) с учётом текущей active_role_id. Если уровень ниже view_busy, участник помечается в ответе как permission_denied без раскрытия факта наличия событий. На уровне view_busy SQL-проекция извлекает строго (starts_at, ends_at, buffered_slot, transparency, status) — приватные поля (title, description, location, attendees) не считываются из БД. События со статусом 'cancelled', transparency = 'transparent' (внимание: NULL трактуется как 'opaque' = занят<sup>79</sup>) или partstat = 'declined' у участника u исключаются.

2.  Расширенная предвыборка под буферы (закрытие Cal.com \#29532<sup>33</sup>): при расчёте слотов для cal_booking_types запрос к GiST-индексу cal_event_instances.buffered_slot и активным cal_booking_holds расширяется на \[query_start_utc - 7200s, query_end_utc + 7200s\] (максимальный буфер = 120 мин<sup>80</sup>). Тем самым существующее событие, завершившееся до начала окна запроса, но чей buffer_after_minutes заходит в окно, гарантированно блокирует пересекающиеся слоты. При стэкинге буферов (буфер существующего события + буфер нового типа бронирования<sup>32</sup>) свободный интервал \[fs, fe) сужается до валидных точек старта \[fs + new_before, fe - duration - new_after\]<sup>81</sup>.

3.  **Read-only наложение Attendance:** при respect_work_schedules = true через Attendance\Contracts\AvailabilityReadPort (соблюдение 0-baseline Deptrac) читаются att_schedule_assignments, att_work_schedules и att_production_calendar_days, дающие массив рабочих окон W_u в UTC с учётом локальной таймзоны графика. При respect_absences = true вызов crm-core.attendance.check_user_absence добавляет утверждённые (status = 'approved') отсутствия в Busy_u.

4.  **Sweep-Line агрегация (O((N + M) log(N + M))):** для каждого участника Busy_u объединяется за O(M_u log M_u) и вычитается из W_u за O(N_u + M_u), давая отсортированный список Free_u. Для обязательных хостов (collective или fixed_host_user_ids в количестве K_fixed) формируются события (t_sec, +1) и (t_sec, -1) с сортировкой по (t_sec ASC, delta ASC) — закрытие -1 идёт строго раньше открытия +1, чтобы смежные полуоткрытые \[a, b) и \[b, c) не порождали ложного пересечения; интервал включается в Fixed_intersection, пока active == K_fixed<sup>81</sup>. Если хотя бы один обязательный хост полностью занят, Fixed_intersection = ∅ (закрывает баг Cal.com \#29797<sup>34</sup>). Для пула round_robin строится объединение RR_union = ⋃ Free_r, затем пересечение Available = Fixed_intersection ∩ RR_union<sup>81</sup>. В каждом доступном слоте сохраняется множество свободных RR-хостов; при выборе конкретного хоста применяется детерминированное ранжирование по приоритету, весам (weight_bps, с целочисленной компенсацией для нового участника weight_adj = floor(sum_existing_bookings \* new_weight_bps / sum_existing_weights_bps)<sup>31</sup>) и last_booked_at (Least Recently Booked). Наконец, отсекаются слоты с slot_start \< now() + min_notice_minutes \* 60 и дни, достигшие daily_cap по сумме confirmed и активных held броней данного booking_type.

#### Публичные и внутренние ссылки бронирования, безопасность и 2-фазный Hold

Публичные ссылки (is_public = true) адресуются по 256-битному CSPRNG public_token (base64url(random_bytes(32))), но не по uuidv7() (который раскрывает время создания и интенсивность генерации<sup>82</sup>). Поскольку неаутентифицированный гость на /api/v1/public/booking/{token}/\* знает L1-аккаунт (из поддомена/хоста), но не знает L2 company_id, резолвинг токена выполняется через узкую SECURITY DEFINER-функцию office_ops.resolve_public_booking_token(p_token), возвращающую (booking_type_id, company_id) только при совпадении account_id и is_public = true AND is_active = true; далее весь запрос исполняется внутри стандартной TenantSqlTransaction (company_mode = 'single') под ролью crm_core_runtime. Любой невалидный или отключённый токен возвращает единый 404 Not Found (анти-enumeration). Ответ /slots отдаёт исключительно массив доступных меток начала — без занятых интервалов, имён хостов (hide_host_before_confirm = true) и причин недоступности.

По требованиям OWASP API4<sup>83</sup> в Redis 7 применяются многоуровневые лимиты: для GET .../slots — 60 req/min на (IP, token) и 300 req/min на token; для POST .../hold — не более 5 активных hold на (IP, token) и 10 req/10min на (IP, guest_email_hash); превышение возвращает RFC 9457 429 Too Many Requests с заголовком Retry-After<sup>86</sup>.

Для внешних гостей (is_external_guest = true) по требованиям 152-ФЗ и 156-ФЗ (вступил в силу 01.09.2025<sup>14</sup>) форма бронирования обязана содержать отдельный, пустой по умолчанию чекбокс согласия на обработку минимального состава ПДн (ФИО, email, телефон) со ссылкой на полный текст согласия и Политику ПДн (рекламные согласия никогда не объединяются с бронированием<sup>87</sup>). Подтверждение брони атомарно создаёт неизменяемую запись в cal_booking_consents (pdn_consent_version, pdn_consent_text_sha256, given_at, guest_ip_masked, user_agent, retain_until = given_at + 3 years по Приказу Росархива № 236<sup>16</sup>). Для внутренних ссылок бронирования (is_public = false, аутентифицированный сотрудник компании) is_external_guest = false, и дополнительное согласие гостя не требуется.

Двухфазное бронирование held → confirmed полностью устраняет check-then-act гонки<sup>29</sup>. На фазе hold (TTL по умолчанию 600 с) транзакция захватывает pg_try_advisory_xact_lock по сортированным ключам хостов, проверяет daily_cap, вставляет строку cal_booking_holds с привязкой к конкретному assigned_host_user_id (защищено GIST excl_cal_booking_host_hold_no_overlap и оставляет слот открытым для остальных хостов RR-пула, закрывая Cal.com \#24519<sup>30</sup>), при наличии default_resource_id вставляет held в cal_resource_bookings и планирует cal.booking_hold.expire в WakeupDriver. На фазе confirm в одной транзакции проверяется status = 'held' AND held_until \> now(), создаются cal_booking_consents (для внешнего гостя), cal_events, cal_event_instances, cal_attendees, переводится cal_booking_holds и cal_resource_bookings в 'confirmed', отменяется wakeup истечения и публикуется cal.event.created.

| **Решение** | **Почему** | **Отклонённая альтернатива** | **Failure Mode** |
|----|----|----|----|
| Расширение предвыборки на ±120 мин + единый сервис расчёта слотов и валидации | Устраняет рассинхрон между отображёнными слотами и отказом при подтверждении (Cal.com \#29532<sup>33</sup>). | Узкая выборка на чтении и широкая на confirm | Гость выбирает видимый слот и получает ошибку на отправке формы. |
| Выделенная таблица cal_booking_consents + флаг is_external_guest на cal_booking_holds | Соответствует 156-ФЗ (с 01.09.2025)<sup>14</sup> и сроку хранения согласий 3 года<sup>16</sup> без блокировки внутренних ссылок. | Булевый флаг согласия внутри эфемерного hold или cal_events | Утрата доказательной базы при очистке hold / удалении события; штрафы ч. 2 ст. 13.11 КоАП (300–700 тыс. руб., повторно до 1,5 млн)<sup>14</sup>. |
| SECURITY DEFINER функция resolve_public_booking_token + TenantSqlTransaction | Позволяет обслуживать публичные ссылки без отключения FORCE RLS и без утечки company_id в URL. | Снятие RLS с cal_booking_types или включение company_id в публичный URL | Утечка структуры холдинга или межкомпанейский доступ через баг в ORM-запросе. |

### 2.3 PG 19 EXCLUDE USING gist для ресурсов (cal_resource_bookings)

В PostgreSQL 19 темпоральный ключ UNIQUE (resource_id, slot WITHOUT OVERLAPS) синтаксически не поддерживает частичный предикат WHERE<sup>5</sup>, а отменённые (cancelled), просроченные (expired) и освобождённые (released) брони должны сохраняться в таблице для аудита без блокировки слота. Поэтому инвариант \#9 закрепляется через partial EXCLUDE USING gist с расширением btree_gist (которое поддерживает uuid через gist_uuid_ops<sup>88</sup>; ограничения pg_upgrade PG 19 для btree_gist затрагивают только inet/cidr<sup>90</sup>). Полуоткрытый tstzrange \[) допускает смежные брони \[10:00, 11:00) и \[11:00, 12:00)<sup>92</sup>, а CHECK (NOT isempty(slot) AND NOT lower_inf(slot) AND NOT upper_inf(slot)) закрывает лазейки с пустыми и бесконечными диапазонами<sup>5</sup>. Ведущей колонкой GiST ставится более селективный скаляр resource_id<sup>93</sup>.

При параллельной гонке PostgreSQL атомарно прерывает вторую транзакцию ошибкой SQLSTATE 23P01 (exclusion_violation) на ограничении excl_cal_resource_bookings_no_overlap<sup>92</sup>. Поскольку сырое сообщение PostgreSQL содержит DETAIL: Key (resource_id, slot)=... conflicts with existing key ...<sup>95</sup>, оно никогда не передаётся клиенту. ResourceBookingConflictMapper транслирует 23P01 в RFC 9457 409 Conflict (Content-Type: application/problem+json) без раскрытия ID, названия или организатора чужой встречи<sup>86</sup>:

> JSON
>
> {\
> "type": "https://flexcrm.local/problems/calendar/resource-slot-conflict",\
> "title": "Resource time slot is already booked",\
> "status": 409,\
> "detail": "The requested resource is unavailable for the specified time interval.",\
> "instance": "/api/v1/calendar/bookings",\
> "code": "cal.resource.slot_conflict",\
> "resource_id": "019a0b1c-7e42-7100-9c2a-112233445566",\
> "requested_slot": {\
> "starts_at": "2026-12-03T10:00:00Z",\
> "ends_at": "2026-12-03T11:00:00Z"\
> }\
> }

Освобождение просроченных held-броней обслуживается двухуровневым механизмом. На плановом пути при вставке held в tasks.sys_wakeups регистрируется задача cal.resource_booking.expire_hold на held_until (StateMachine::fire(held → expired) + cal.resource.booking_released). На горячем пути при коллизии INSERT сервис сначала проверяет наличие просроченных held в пересекающемся слоте (status = 'held' AND held_until \<= now() AND slot && \$slot), переводит их в expired внутри транзакции через StateMachine::fire и повторяет вставку — это даёт sub-second self-healing независимо от задержки воркера WakeupDriver.

Эволюционный путь от v1 к v2 (#13) заложен без миграций схемы: в v1 валидатор BookResourceCommandValidator отклоняет привязку ресурса к событию с rrule IS NOT NULL (422 cal.resource.recurring_not_supported_v1), тогда как DDL cal_resource_bookings уже содержит поля event_instance_id и booking_group_id. В v2 бронирование переговорной на повторяющуюся серию создаст по одной строке cal_resource_bookings на каждый материализованный экземпляр в пределах cal_resources.booking_window_days (по умолчанию 180 дней, аналогично Exchange<sup>28</sup>), объединяя их через booking_group_id. Тем самым декларативный GiST сохранит полную силу на каждом слоте серии, в отличие от агрегатных строк с rrule, которые не индексируются оператором &&.

| **Решение** | **Почему** | **Отклонённая альтернатива** | **Failure Mode** |
|----|----|----|----|
| Partial EXCLUDE USING gist + CHECK (NOT isempty AND NOT \*\_inf) | Единственный декларативный DB-механизм PG 19, совместимый с хранением отменённых строк и нулевыми гонками (#9)<sup>5</sup>. | WITHOUT OVERLAPS или SERIALIZABLE SSI без GIST | WITHOUT OVERLAPS не поддерживает WHERE<sup>5</sup>; SSI даёт ложные 40001 аборты на непересекающихся бронях одной комнаты<sup>94</sup>. |
| WakeupDriver + self-healing очистка held_until \<= now() в критической секции | Мгновенное освобождение истёкшего слота без per-module cron. | Только периодический cron-sweep | Ложный 409 на визуально свободный слот при лаге воркера. |
| Валидаторный запрет \#13 в v1 + столбцы event_instance_id и booking_group_id в DDL | Переход к v2 поэкземплярным броням без DDL-миграций и с полной GIST-гарантией. | DDL-запрет или хранение rrule в одной агрегатной строке брони | Агрегатная строка не проверяется EXCLUDE USING gist, разрушая \#9. |

### 2.4 MeetingPairService (атомарная пара cal_event ↔ crm_activity + TimelineWriter)

MeetingPairService (Calendar\Application) вызывает Crm исключительно через Crm\Contracts\MeetingActivitySyncPort и Crm\Contracts\TimelineWriterPort (соблюдение 0-baseline Deptrac) и поддерживает строгий инвариант 1:1 между office_ops.cal_events.paired_crm_activity_id и crm.crm_activities.paired_cal_event_id (type = 'meeting').

Для исключения дедлоков 40P01 при одновременном редактировании встречи из карточки сделки (Crm → Calendar) и из календарной сетки (Calendar → Crm) введён единый протокол блокировок для всех точек входа:

1.  В начале DB::transaction() (после TenantSqlTransaction SET LOCAL) вычисляется детерминированный ключ на базе SHA-256 (pair_key_int4 = unpack('N', substr(hash('sha256', 'office_ops:meeting_pair:' . \$accountId . ':' . \$calEventId, true), 0, 4))\[1\] со знаковым приведением в int4; недокументированный hashtext() запрещён из-за нестабильности между версиями PG<sup>20</sup>) и выполняется SELECT pg_try_advisory_xact_lock(9010, \$pair_key_int4).

2.  При возврате false транзакция немедленно откатывается с RFC 9457 409 command_in_progress. Сессионные pg_advisory_lock не используются (совместимость с PgBouncer transaction pooling<sup>20</sup>).

3.  После захвата транзакционного advisory lock строки всегда блокируются в одном глобальном порядке: **сначала office_ops.cal_events FOR UPDATE, затем crm.crm_activities FOR UPDATE**, независимо от стороны инициатора.

4.  Обе мутации, синхронная запись в crm_timeline / crm_timeline_targets (TimelineWriter), пересборка cal_event_instances и постановка исходящего синхро-интента в cal_sync_outbound_intents коммитятся атомарно без какого-либо сетевого I/O (WireClient::refuseInsideTransaction()).

| **Сценарий** | **Действие в Calendar (office_ops)** | **Действие в Crm (crm) и TimelineWriter** | **L2 RLS и инварианты** |
|----|----|----|----|
| Создание клиентской встречи (REST или Wire create_crm_meeting_pair) | Создаются cal_events (с paired_crm_activity_id), cal_event_instances, cal_attendees (контакты сделки), cal_reminders. | Создаётся crm_activities (type='meeting', paired_cal_event_id) + запись meeting.scheduled в таймлайн. | Проверка cal_calendars.company_id === crm_entity.company_id; при расхождении — 422 cross_company_pairing_forbidden. |
| Перенос / отмена 1 экземпляра recurring-встречи (this_only) | Создаётся/обновляется cal_event_overrides (modified или cancelled). | При переносе/завершении конкретного экземпляра с фиксацией CRM-итога создаётся дочерняя crm_activities (parent_activity_id, привязка к (event_id, recurrence_id_utc)) + событие meeting.occurrence_rescheduled/cancelled. | Прошлые завершённые экземпляры серии не перезаписываются<sup>97</sup>. |
| Разрыв серии this_and_following | Обрезается M1, создаётся M2 с общим series_root_id. | Для открытой сделки M2 получает парную crm_activities; активность M1 сохраняет исторический след прошедших встреч. | Целостность истории CRM-воронки. |
| Удаление / архивация сделки | Событие календаря и бронь переговорной **сохраняются** (во избежание фантомных отмен клиентам); paired_crm_entity\_\* помечается отвязанным. | crm_activities отменяется только при явном флаге cancel_linked_meetings = true; иначе пишется событие отвязки в таймлайн. | Исключает каскадное уничтожение живых встреч. |
| Смена ответственного в сделке / активности | Новый ответственный добавляется в cal_attendees (role='required'); при явном флаге transfer_calendar_ownership событие переносится в календарь нового владельца (той же company_id) с сохранением ical_uid. | Обновляется crm_activities.assignee_id + запись в crm_timeline. | Не ломает видимость, если новый менеджер не имеет ACL на личный календарь прежнего. |

| **Решение** | **Почему** | **Отклонённая альтернатива** | **Failure Mode** |
|----|----|----|----|
| pg_try_advisory_xact_lock (SHA-256 ключ) + канонический порядок cal_events → crm_activities | Исключает 40P01 deadlock и даёт предсказуемый 409 command_in_progress под PgBouncer<sup>20</sup>. | Eventual consistency через очередь событий | Рассинхрон времени встречи между календарём и сделкой (типовой отказ Bitrix24), потеря таймлайна. |
| Запрет кросс-компанейского спаривания (cal.company_id === crm.company_id) | Исключает невидимость половины пары под L2 RLS (company_mode='single'). | Спаривание личного календаря компании A со сделкой компании B | Ошибка обновления/отмены парной записи при переключении контекста компании. |

### 2.5 Двусторонняя внешняя синхронизация (sabre/dav CalDAV v1 + Google/MS Graph v1.1)

Для безусловного выполнения запрета сетевого I/O внутри DB::transaction() (WireClient::refuseInsideTransaction()) двусторонний обмен разбит на три изолированные стадии под управлением WakeupDriver.

#### Стадия 1: Pull (строго вне PG TX)

Воркер коротким чтением извлекает метаданные cal_sync_connections, расшифровывает учётные данные в памяти (ext-sodium) и опрашивает внешний сервер. Для **CalDAV v1 (RFC 4791/6578)** выполняется REPORT DAV:sync-collection с сохранённым sync_cursor (sync-token), а затем CALDAV:calendar-multiget по изменившимся URL<sup>99</sup>. Если внешний сервер вернул 403/410 (забытый sync-token<sup>100</sup>), запускается автоматический fallback на полный PROPFIND + diff по ETag; если при инициализации подключения сервер не поддерживает RFC 6578 (например, Zimbra 10<sup>42</sup>), фиксируется capabilities_jsonb.rfc6578 = false и используется fallback через getctag + calendar-query.

Для **v1.1 адаптеров** закладывается чистый контракт ExternalCalendarSyncAdapter: Google Calendar API v3 использует events.list(syncToken=..., singleEvents=false) с обработкой 410 GONE<sup>35</sup>, а Microsoft Graph — GET /calendarView/delta с заголовками Prefer: IdType="ImmutableId"<sup>59</sup> и Prefer: odata.maxpagesize=100<sup>36</sup>, а также встроенным circuit-breaker против бесконечной пагинации nextLink (остановка и понижение maxpagesize до 25 при совпадении набора ID между страницами<sup>36</sup>). Входящие вебхуки Google/MS Graph не запускают sync напрямую — они агрегируются в 10-секундном Redis debounce-бакете (подавление webhook-штормов по 5–6 событий на правку<sup>37</sup>), после чего WakeupDriver выполняет единичный Pull; продление webhook-каналов (TTL ≤ 7 дней<sup>37</sup>) планируется за 24 ч до истечения.

#### Стадия 2: Local Reconcile (внутри PG TX, 0 сетевого I/O)

Транзакция захватывает pg_try_advisory_xact_lock(9020, conn_key_int4). Для каждого полученного объекта вычисляется канонический семантический хеш \`incoming_hash = 'jcs-sha256-v1:' \|

\| sha256(JCS(normalized_dto))по RFC 8785 (сортировка ключей по UTF-16 code units, метки времени строго в целых миллисекундах Unix, детерминированная сортировка массива участников поemail_normalized\`<sup>103</sup>).

Подавление echo-loop срабатывает до любой записи в cal_events: если в cal_sync_event_map уже есть строка (connection_id, external_uid) и incoming_hash === map.last_synced_hash либо external_etag === map.last_pushed_etag, изменение классифицируется как отражение собственной отправки — обновляются только external_etag и last_synced_at, а cal_sync_outbound_intents не создаётся<sup>37</sup>. При реальном внешнем изменении выполняется идемпотентный UPSERT по UNIQUE (connection_id, external_uid) (#10; с использованием PG 19 ON CONFLICT DO SELECT FOR UPDATE для проверки текущей связки без лишнего WAL<sup>1</sup>). Если локальная запись также менялась после last_synced_at, выполняется field-level 3-way merge относительно last_synced_snapshot_jsonb (непересекающиеся поля — например, локальная CRM-привязка и внешний перенос времени — объединяются без потерь), а конфликт одного поля решается по conflict_policy (remote_wins_with_audit по умолчанию с записью в sys_audit_log, либо local_wins с постановкой нового Push). Исходный .ics сохраняется дословно в cal_sync_event_map.raw_ical для lossless round-trip незнакомых X-\* свойств (рекомендация sabre/dav<sup>100</sup>).

#### Стадия 3: Outbound Push (вне PG TX → короткая commit-TX)

Локальные мутации (sync_origin = 'local') в своей транзакции выполняют UPSERT в cal_sync_outbound_intents (status = 'pending') и планируют немедленный wakeup. Воркер забирает батч (FOR UPDATE SKIP LOCKED), переводит его в 'in_flight' и **коммитит TX**, после чего вне транзакции патчит сохранённый raw_ical (сериализуя master и все cal_event_overrides одного UID в единый .ics ресурс по RFC 4791 §4.1<sup>67</sup>) и выполняет HTTP PUT с If-Match: "\<external_etag\>" (или If-None-Match: \* при создании; для Google \_R sub-series строго PATCH с полным recurrence<sup>23</sup>). При 200/201/204 без заголовка ETag (допустимо, когда CalDAV-сервер нормализовал объект<sup>100</sup>) выполняется немедленный GET для фиксации канонического ETag, после чего короткой TX обновляются last_pushed_etag, last_synced_hash и status = 'completed'. Ответ 412 Precondition Failed переводит intent в 'conflict_retry' и запускает Стадию 1 (Pull + 3-way merge); 401/403 переводит подключение в 'auth_required' с уведомлением владельца.

#### Встроенный CalDAV-сервер /caldav/\* и криптография секретов (#12)

Встроенный сервер /caldav/\* и редирект /.well-known/caldav (RFC 6764<sup>107</sup>) строятся на sabre/dav 4.7.1+ (текущая поддерживаемая ветка 4.x с активными PR совместимости PHP 8.6 \#1665 — обязателен CI-прогон под PHP 8.6 с проверкой депрекаций<sup>108</sup>). Мост CaldavBridgeController (Laravel / Symfony HttpFoundation ↔ Sabre\HTTP) сохраняет завершающий / в URI<sup>111</sup>, пробрасывает точные коды 401 (WWW-Authenticate), 207 Multi-Status и 412<sup>112</sup> и подключает FlexCrmCaldavBackend extends AbstractBackend implements SyncSupport<sup>113</sup> поверх таблиц office_ops.cal\_\* и монотонного журнала cal_calendar_changes (\`sync_token = 'https://flexcrm.local/sync/' \|

\| sync_token_seq). Авторизация внешних CalDAV-клиентов (Apple Calendar, Thunderbird, DAVx5) выполняется через Argon2id app-passwords, жёстко привязанные к (account_id, company_id, user_id, active_role_id)\`.

Секреты cal_sync_connections шифруются at rest через sodium_crypto_aead_xchacha20poly1305_ietf_encrypt<sup>115</sup> с 256-битным ключом (#\[\SensitiveParameter\]), уникальным 24-байтным CSPRNG secret_nonce на запись и \`AAD = account_id \|

\| '\|' \| \| connection_id \| \| '\|' \| \| secret_key_version(предотвращает перенос шифротекста между строками и аккаунтами). Ежесуточная задачаWakeupDriver (cal.sync.secret_rotation_audit) контролирует возраст secret_rotated_at: при \>= 180 днейвыставляетrotation_status = 'soft_due'и уведомляет владельца (поддерживается zero-downtime перешифровка KEK при ротацииsecret_key_version), а при \> 365 днейпереводит статус в'overdue_alert'сCRITICALсобытием вsys_audit_log (#12\`).

| **Решение** | **Почему** | **Отклонённая альтернатива** | **Failure Mode** |
|----|----|----|----|
| 3-фазный конвейер (Pull → PG TX → Outbound Intent Push) | Гарантирует 0 сетевого I/O в PG TX и стабильность пула PgBouncer при таймаутах внешних CalDAV-серверов. | Синхронный PUT внутри транзакции сохранения события | Исчерпание соединений БД; рассинхрон при откате TX после успешного PUT. |
| JCS SHA-256 (jcs-sha256-v1:) по нормализованному DTO + sync_origin | Подавляет echo-loop даже при переформатировании .ics и смене ETag удалённым сервером<sup>118</sup>. | Сравнение только ETag или LAST-MODIFIED | Бесконечное размножение дублей и писем-приглашений (типовой сбой Bitrix24/Zoho)<sup>61</sup>. |
| XChaCha20-Poly1305 с per-row 24B nonce и AAD | Безопасная случайная генерация 192-битных nonce и криптографическая привязка к (account_id, connection_id)<sup>117</sup>. | AES-CBC без MAC или шифрование без AAD | Подмена/перенос шифротекста между подключениями. |

## 3. Часть B: Учёт рабочего времени и отсутствий по ТК РФ (Attendance / форма Т-13)

### 3.1 Графики (fixed \| shift \| summed \| part_time) и производственный календарь РФ

Производственный календарь РФ версионируется по Постановлениям Правительства РФ в связке таблиц att_production_calendar_years (заголовок: год, region_code 'RU-FED' или субъект РФ, workweek_days 5 \| 6, decree_ref, version_no) и att_production_calendar_days (исключения: federal_holiday, regional_holiday, transferred_weekend, transferred_workday, pre_holiday). Обязательные seed-наборы на 2026–2027 гг.:

- **2026 год (ПП РФ от 24.09.2025 № 1466):** переносы 03.01→09.01 и 04.01→31.12; 247 рабочих дней, 118 выходных/праздников, 4 предпраздничных дня (30.04, 08.05, 11.06, 03.11); 30.12.2026 — полный рабочий день (т. к. 31.12 является перенесённым выходным, а не праздником); норма при 40-час неделе — 118 320 мин (1972 ч)<sup>121</sup>.

- **2027 год (ПП РФ от 17.09.2026 № 1187):** переносы 02.01→05.11, 03.01→31.12, 20.02→22.02; 4 предпраздничных дня (20.02, 30.04, 11.06, 03.11); для 6-дневной недели переносы с субботы (02.01 и 20.02) **не применяются**, а суббота накануне выходного ограничена 300 мин (ч. 3 ст. 95 ТК РФ)<sup>124</sup>.

- **Региональные праздники (ст. 6 ТК РФ):** применяются по region_code рабочего места (напр., Ураза-байрам / Курбан-байрам в Татарстане, Радоница в Краснодарском крае<sup>127</sup>), сокращают предшествующий рабочий день на 60 мин и уменьшают индивидуальную норму<sup>128</sup>. Разделение federal_holiday \| regional_holiday и transferred_weekend критично для ст. 120 ТК РФ (праздники не входят в число дней отпуска, перенесённые выходные — входят<sup>131</sup>).

По Приказу Минздравсоцразвития РФ от 13.08.2009 № 588н норма рабочего времени исчисляется по расчётной 5-дневной рабочей неделе формулой daily_norm_min = weekly_norm_minutes / 5<sup>50</sup>. Для всех установленных ТК РФ недельных норм (40, 39, 36, 35, 33, 30, 24, 20, 18 ч) число weekly_norm_minutes делится на 5 нацело, что гарантирует расчёт строго в целых минутах без float<sup>81</sup>:

| **Недельная норма (ч)** | **weekly_norm_minutes** | **daily_norm_min** | **Норма 2026 г. (247 раб. дн., 4 предпр.), мин** | **Часы:минуты (дес. ч)** |
|----|----|----|----|----|
| 40 (ст. 91) | 2400 | 480 | 118 320 | 1972:00 (1972,0 ч) |
| 39 (медработники) | 2340 | 468 | 115 356 | 1922:36 (1922,6 ч) |
| 36 (вредники / Север) | 2160 | 432 | 106 464 | 1774:24 (1774,4 ч) |
| 35 (инвалиды I–II гр.) | 2100 | 420 | 103 500 | 1725:00 (1725,0 ч) |
| 24 (до 16 лет) | 1440 | 288 | 70 896 | 1181:36 (1181,6 ч) |

Логика 4 типов графиков в att_work_schedules и иерархия назначений att_schedule_assignments (ltree):

| **Тип графика** | **Правила расчёта дневной/периодной нормы (строго int мин)** | **Особенности ТК РФ** |
|----|----|----|
| fixed | daily_norm_min (или маска дней недели в rules_jsonb с суммой \<= weekly_norm_minutes); в pre_holiday уменьшается на 60 мин. | Подённый учёт 5/2 или 6/1 (ч. 3 ст. 95 для 6-дневки — не более 300 мин накануне выходного<sup>126</sup>). |
| part_time | Доля ставки fte_bps (1..9999, 5000 = 0.50); дневная норма = floor(base_daily_min \* fte_bps / 10000). | По ч. 1 ст. 95 ТК РФ предпраздничный день сокращается на **полные 60 мин** с отсечкой снизу: max(0, pt_daily_min - 60) (на 0,1 ставки 48 мин → 0 мин, остаток не переносится<sup>81</sup>). |
| shift | Цикл cycle_length_days от cycle_anchor_date; rules_jsonb хранит смены (day_offset, start_min_of_day, duration_min, unpaid_break_min, paid_break_min). | Ночная смена сокращается на 60 мин без отработки, если не включён флаг equalize_night_shift (ст. 96 ч. 3–4<sup>136</sup>). |
| summed | Учётный период month \| quarter \| half_year \| year (ст. 104); для приёма/увольнения период пересекается с активными att_schedule_assignments \[E_start, E_end). Из базовой нормы 588н вычитаются часы утверждённых отсутствий с сохранением места работы (vacation, additional_vacation, sick_leave, business_trip, unpaid_leave, study_leave, donor_day), но **не** простой<sup>138</sup>. | Из-за двух позиций Минтруда/Роструда поддерживается явный флаг norm_reduction_policy: by_5day_calendar_588n (по умолчанию<sup>138</sup>) или by_employee_schedule (по сменному графику<sup>140</sup>). Плановый график не должен заранее содержать переработки<sup>12</sup>. |

Разрешение графика на дату D в att_schedule_assignments идёт по строгому приоритету: (1) прямое назначение на target_kind = 'user', (2) ближайшее по глубине (nlevel(path) DESC) назначение на предка подразделения в org.org_departments (ltree, при N:M членстве — is_primary = true), (3) дефолтный график компании is_company_default = true. Пересечение периодов двух назначений на один объект запрещено DB-ограничением excl_att_assign_no_overlap.

### 3.2 FSM рабочего дня (att_day_sessions), смены через полночь и блокировка табеля

Единственный мутатор att_day_sessions.status — StateMachine::fire (#44). Канонические 5 статусов (open \| auto_closed \| pending_confirmation \| confirmed \| rejected) дополняются ортогональным флагом is_paused и выделенной таблицей att_day_pauses с частичным уникальным индексом UNIQUE (session_id) WHERE (ended_at IS NULL), что структурно исключает параллельные незакрытые паузы и точно разделяет неоплачиваемые перерывы для отдыха и питания (unpaid_meal_108, ст. 108 ТК РФ, 30–120 мин<sup>141</sup>) и включаемые в рабочее время спецперерывы (paid_special_109, ст. 109 ТК РФ<sup>141</sup>).

Поведение control_mode: в режиме both_marks сотрудник обязан зафиксировать и начало (start), и завершение (stop) дня; при отсутствии stop через 16 часов (att.auto_close_threshold_hours = 16) WakeupDriver переводит сессию в auto_closed. В режиме start_only сотрудник нажимает только start (и при необходимости pause/resume), а WakeupDriver по расписанию смены (не позднее start + 16h) выполняет wakeup_start_only_stop, переводя сессию в pending_confirmation с расчётной длительностью; если сотрудник завершил смену вручную раньше, запланированный wakeup отменяется. В обоих режимах сессия попадает в att_timesheet_daily и Т-13 **исключительно после явного перехода в confirmed** (#49).

| **Переход / Команда** | **Из (is_paused)** | **В (is_paused)** | **Guard-условия и транзакционные эффекты** | **Domain Event** |
|----|----|----|----|----|
| start | *(нет)* | open (false) | Нет другой open сессии (uq_att_sessions_one_open_per_user); месяц не заблокирован; нет approved full_day отсутствия на work_date. Ставит auto_close_at = started_at + 16h и регистрирует wakeup att.day.auto_close (и att.day.planned_stop для start_only). | att.day.started |
| pause | open (false) | open (true) | Вставляет att_day_pauses (ended_at = NULL, pause_kind). | att.day.paused |
| resume | open (true) | open (false) | Закрывает активную строку att_day_pauses, вычисляет duration_minutes. | att.day.resumed |
| stop | open (any) | pending_confirmation (false) | Автозакрывает активную паузу на now(), отменяет att.day.auto_close, считает worked_minutes_total, ставит grace_deadline_at = stopped_at + 72h. | att.day.stopped |
| wakeup_auto_close | open (any) | auto_closed (false) | Строго из WakeupDriver при now() \>= auto_close_at. Закрывает открытую паузу на auto_close_at, ставит grace_deadline_at = auto_close_at + 72h. В Т-13 **не попадает** (#49). | att.day.auto_closed |
| wakeup_start_only_stop | open (any) | pending_confirmation (false) | Только при control_mode = 'start_only' по плановому концу смены; ставит grace_deadline_at = stopped_at + 72h. | att.day.stopped |
| confirm | pending_confirmation \| auto_closed \| rejected | confirmed (false) | Требует att.day_session.confirm в active_role_id; месяц открыт в att_timesheet_locks. Для auto_closed требует подтверждённого stopped_at. Ставит инкрементальный пересчёт att_timesheet_daily для D (и D+1 при переходе через полночь). | att.day.confirmed |
| reject | pending_confirmation \| auto_closed \| confirmed | rejected (false) | Требует att.day_session.confirm и rejection_reason; месяц открыт. Если был confirmed, немедленно пересчитывает att_timesheet_daily (минуты удаляются → НН). | att.day.rejected |
| apply_approved_correction | pending_confirmation \| auto_closed \| rejected \| confirmed | confirmed (false) | Атомарно при approve заявки att_correction_requests (att.correction.approve) в открытом месяце; обновляет интервалы, паузы и пересчитывает Т-13. | att.correction.approved, att.day.confirmed |

#### Переходящая ночная смена через полночь (напр., 20:00–08:00)

Запись att_day_sessions.work_date привязывается к локальной календарной дате **начала смены** в work_timezone, что однозначно связывает сессию с графиком сменности. При генерации табеля att_timesheet_daily по требованиям ч. 4 ст. 91 и ст. 96 ТК РФ и практике 1С:ЗУП 3.1.36+<sup>48</sup> сессия расщепляется по границам локальных суток (00:00) и ночного интервала (22:00–06:00) после вычитания исключительно неоплачиваемых перерывов (unpaid_meal_108).

Для верификационного примера — смена 22.02.2026 20:00 → 23.02.2026 08:00 (Europe/Moscow, 23.02 — федеральный праздник), оплачиваемый спецперерыв ст. 109 23:30–23:45 и неоплачиваемый обед ст. 108 01:00–02:00 — интервальный сплиттер в целых минутах выдаёт строго взаимоисключающие значения (суммарно 660 мин = 11 ч, ровно 12 ч смены − 1 ч обеда, 0 двойного счёта)<sup>81</sup>:

| **Календарная дата** | **Статус дня** | **Дневные (Я / РВ), мин** | **Ночные (Н), мин** | **Итого worked_minutes** | **Код Т-13** |
|----|----|----|----|----|----|
| 2026-02-22 | Обычный рабочий | 120 (20:00–22:00) | 120 (22:00–24:00, вкл. опл. ст. 109) | 240 (4 ч) | Я/Н |
| 2026-02-23 | Федеральный праздник | 120 (06:00–08:00) | 300 (00:00–01:00 + 02:00–06:00) | 420 (7 ч) | РВ/Н |

#### 72-часовое grace-окно и блокировка закрытого месяца (att_timesheet_locks)

Self-service подача att_correction_requests доступна сотруднику в течение 72 часов (att.correction_grace_hours = 72) от stopped_at или auto_close_at; позже возвращается 422 att.correction.grace_expired (правка допустима только по инициативе роли с att.correction.approve, пока месяц открыт). После закрытия месяца (att_timesheet_locks.status = 'locked') прямые мутации сессий, пауз, заявок и отсутствий, затрагивающих закрытый период, отклоняются с 423 Locked. Любая ретро-правка (например, запоздалый больничный) оформляется исключительно через новую корректирующую ревизию в att_timesheet_locks (revision_no + 1, is_correcting = true) с новой серией строк att_timesheet_daily, оставляя первичный табель в Vaulter неприкосновенным по ст. 9 и 29 402-ФЗ.

| **Решение** | **Почему** | **Отклонённая альтернатива** | **Failure Mode** |
|----|----|----|----|
| Выделенная таблица att_day_pauses с pause_kind и partial UNIQUE | Точная дифференциация ст. 108/109 ТК РФ, интервальное вычитание на границах 22:00/00:00/06:00, запрет 2 открытых пауз в БД. | JSONB-массив пауз внутри att_day_sessions | Гонка двух pause-кликов создаёт две незакрытые паузы; усложнён аудит ст. 108. |
| Иммутабельность закрытого месяца + корректирующие ревизии revision_no + 1 | Комплаенс 402-ФЗ и детерминированная репликация дельт в AiFina / 1С:ЗУП. | Разблокировка и перезапись att_timesheet_daily in-place | Тихое расхождение между архивом в Vaulter и начисленной зарплатой. |

### 3.3 Отсутствия (att_absences) и PG EXCLUDE USING gist (#47, \#50)

Анти-пересечение согласованных отсутствий закрепляется на уровне PostgreSQL 19 через EXCLUDE USING gist (user_id WITH =, period WITH &&) WHERE (status = 'approved') поверх полуоткрытого конечного daterange (\[start, end_excl), CHECK (NOT isempty(period) AND lower_inc(period) AND NOT upper_inc(period) AND NOT lower_inf(period) AND NOT upper_inf(period))). Такой подход исключает необходимость в DEFERRABLE GiST<sup>144</sup>: при любой законной трансформации исходное отсутствие переводится в status = 'superseded' (выходя из partial GiST-индекса), и в той же транзакции вставляются новые строго непересекающиеся approved сегменты с обратной ссылкой parent_absence_id.

#### Разрешение 4 правовых коллизий ТК РФ

**Коллизия (a) — Больничный поверх утверждённого отпуска (ст. 124 + ст. 120 ТК РФ):** по ч. 1 ст. 124 ТК РФ продление или перенос отпуска применяется **только для ежегодного оплачиваемого отпуска** (vacation, additional_vacation) и **только при временной нетрудоспособности самого работника** (sick_leave_reason = 'own_illness'); больничный по уходу за ребёнком ('child_care') отпуск не продлевает и не переносит<sup>145</sup>. Для own_illness сервис SickLeaveOverVacationService в одной транзакции:

1.  Захватывает pg_try_advisory_xact_lock(9030, user_key_int4).

2.  Вычисляет пересечение ov = vac.period \* sick.period и подсчитывает restore_days — число дней внутри ov, **не являющихся** официальными праздниками federal_holiday \| regional_holiday (ст. 120 ТК РФ: праздники изначально не включались в отпуск и не продлевают его, тогда как transferred_weekend включаются<sup>131</sup>).

3.  Переводит исходный отпуск в status = 'superseded' (superseded_reason = 'art124_sick_leave').

4.  Вставляет до трёх непересекающихся approved сегментов (parent_absence_id = vac.id): префикс \[lower(vac), lower(ov)) (если не пуст), больничный \[lower(sick), upper(sick)) и, при выборе resolution = 'extend', продлённый хвост \[upper(sick), tail_end_excl) с orig_suffix_vac_days + restore_days непраздничных дней (при resolution = 'transfer' сохраняется только исходный хвост и кредит restored_days_credit = restore_days).

Верифицированный пример<sup>81</sup>: отпуск \[2026-06-08, 2026-06-23) (14 дней отпуска, 12 июня — федеральный праздник), собственный больничный \[2026-06-11, 2026-06-16) (5 кал. дн.). restore_days = 4 (11, 13, 14, 15 июня без 12.06). Результат — три смежных, попарно непересекающихся \[) сегмента: vacation_part1 \[2026-06-08, 2026-06-11), sick_leave \[2026-06-11, 2026-06-16), vacation_extended \[2026-06-16, 2026-06-27) (11 кал. дн.).

**Коллизия (b) — Отзыв из отпуска (ст. 125 ТК РФ в ред. 144-ФЗ от 25.05.2026):** допускается строго при наличии письменного согласия (document_ref IS NOT NULL), соблюдении правила неделимой 14-дневной части<sup>146</sup> и проверке запрещённых категорий (абсолютный запрет для несовершеннолетних и беременных; для вредных условий с 01.09.2026 — только чрезвычайные основания с двойной оплатой<sup>146</sup>). Исходный отпуск переводится в superseded, вставляется обрезанный сегмент \[lower(vac), recall_date) и кредит restored_days_credit; начиная с recall_date сотрудник открывает обычную att_day_sessions.

**Коллизия (c) — Почасовые отгулы / неполный день (ДО, НВ на часть дня):** att_absences поддерживает granularity = 'partial_day' с partial_minutes (один календарный день). GIST по-прежнему запрещает два пересекающихся утверждённых отсутствия в одну дату, но допускает att_day_sessions в дату partial_day отсутствия — табель выводит составной код Я/ДО или Я/НВ, при этом отсутствие никогда не создаёт сессию (#50).

**Коллизия (d) — Конфликт с открытой или подтверждённой att_day_sessions (#50):** при утверждении full_day отсутствия сервис проверяет пересечение с att_day_sessions. При наличии open/pending_confirmation/auto_closed сессии approval отклоняется с 409 att.absence.conflicts_with_session, пока руководитель не подтвердит флаг reject_conflicting_sessions = true (атомарный StateMachine::fire → rejected). При наличии confirmed сессии (например, работник отработал день D и вечером открыл больничный) кадровик выбирает перенос начала пособия на D+1 либо перевод сессии D в rejected с пересчётом табеля. Создание att_day_sessions из att_absences физически отсутствует в коде (#50).

| **Решение** | **Почему** | **Отклонённая альтернатива** | **Failure Mode** |
|----|----|----|----|
| Не-DEFERRABLE partial GIST + перевод старого отпуска в superseded внутри TX | Максимальная скорость GiST<sup>144</sup>, полная трассировка parent_absence_id без DELETE. | DEFERRABLE INITIALLY DEFERRED или UPDATE period in-place | Пенальти производительности GiST, несовместимость с ON CONFLICT<sup>144</sup>, потеря истории исходного приказа. |
| Исключение federal/regional_holiday (но не transferred_weekend) при расчёте ст. 124 | Точное исполнение ст. 120 ТК РФ<sup>131</sup>. | Единая трактовка всех нерабочих дней | Ошибка даты окончания отпуска и переплата/недоплата отпускных. |

### 3.4 Ночной расчёт att_timesheet_daily, экспорт Т-13 и швы к Tasks / Vaulter / AiFina / 1С:ЗУП

Ночной пересчёт выполняется самоперепланируемой задачей WakeupDriver (att.timesheet.nightly_recalc, 02:00 локали компании, 0 per-module cron) и инкрементально триггерится при каждом confirm/reject сессии или изменении att_absences. В выборку попадают **строго att_day_sessions WHERE status = 'confirmed'** (#49); любые неподтверждённые статусы (open, auto_closed, pending_confirmation, rejected) игнорируются, давая код НН (30) с worked_minutes = 0.

В таблице att_timesheet_daily соблюдается жёсткий инвариант отсутствия двойного счёта: worked_minutes = day_minutes + night_minutes + holiday_day_minutes + holiday_night_minutes, причём сверхурочные являются непересекающимся с РВ подмножеством отработанных минут по графику (overtime_150_minutes + overtime_200_minutes \<= day_minutes + night_minutes, ч. 3 ст. 152 ТК РФ<sup>13</sup>). В ячейках формы Т-13 (att_timesheet_daily_codes) дневные часы Я выводятся за вычетом сверхурочных С (составной код Я/С), а ночные Н — раздельно от дневных (Я/Н, РВ/Н), как в 1С:ЗУП 3.1.36+<sup>48</sup>.

| **Приоритет** | **Буквенный код** | **Цифровой код** | **Событие (Постановление Госкомстата № 1)** | **Отражение минут** | **Правило исключения двойного счёта** |
|----|----|----|----|----|----|
| 1 | Б | 19 | Временная нетрудоспособность (sick_leave) | 0 (в днях) | Перекрывает ОТ/В при full_day. |
| 2 | ОТ / ОД | 09 / 10 | Ежегодный основной / доп. отпуск | 0 (в днях) | Официальные праздники ст. 112 внутри периода выводятся как В (26) (ст. 120). |
| 3 | К | 06 | Командировка (business_trip) | 0 (или К/РВ при работе/дороге в выходной<sup>153</sup>) | Работа в выходной в командировке тарифицируется по ст. 153<sup>153</sup>. |
| 4 | ДО / ОВ / НВ | 16 / 27 / 28 | Отпуск без з/п / доп. опл. выходной / отгул за работу в выходной<sup>154</sup> | 0 (при partial_day → Я/ДО или Я/НВ) | Для НВ (ст. 153) фиксируется 12-месячный срок использования comp_dayoff_expires_at (действует с 01.03.2025<sup>155</sup>). |
| 5 | РВ + Н (РВ/Н) | 03 / 02 | Работа в выходной или праздник (confirmed) | holiday_day_minutes + holiday_night_minutes | Исключается из расчёта С и годового лимита 120/240 ч (ч. 3 ст. 152<sup>13</sup>). |
| 6 | Я + Н + С | 01 / 02 / 04 | Подтверждённая работа по графику, ночные (22:00–06:00), сверхурочные | Взаимоисключающие ведра минут | Я + Н + С (без перекрытий) = day_minutes + night_minutes. |
| 7 | В | 26 | Выходной или праздник без явки | 0 | — |
| 8 | ПР | 24 | Прогул (только по документу att_absences.document_ref) | 0 | Автоматически не выставляется. |
| 9 | НН | 30 | Неявка по невыясненным причинам | 0 | Обязательный fallback для неподтверждённых дней (#49). |

#### Расчёт сверхурочных по 144-ФЗ (вступил в силу 01.09.2026)

Накопительный календарно-годовой учёт ведётся в att_overtime_ytd_ledger<sup>12</sup>. Базовый лимит составляет 7200 мин (120 ч/год), расширенный лимит до 14400 мин (240 ч/год) разрешается только при collective_agreement_240h_enabled = true на компании (коллективный договор или отраслевое соглашение<sup>11</sup>) и при классе СОУТ не выше 3.2 (подклассы 3.3 и 3.4 жёстко ограничены 120 ч<sup>12</sup>). При превышении 7200 мин автоматически выставляется medical_exam_day_entitled = true (1 оплачиваемый день для диспансеризации по ч. 2 ст. 185.1 ТК РФ<sup>12</sup>).

Для подённого учёта (fixed \| shift \| part_time) сверхурочные фиксируются только при наличии распоряжения (overtime_authorized = true; инициативная задержка работника не образует сверхурочных<sup>149</sup>): daily_ot = max(0, confirmed_non_rv_min - planned_day_norm_min) с контролем суточного порога 240 мин (4 ч/день<sup>10</sup>). Разбиение на коэффициенты ×1.5 и ×2.0 через 120-часовой порог (7200 мин, верифицировано<sup>81</sup>):

> PHP
>
> \$remainingUnder120 = max(0, 7200 - \$ytdOvertimeBeforeMinutes);\
> \$under120Chunk = min(\$dailyOvertimeMinutes, \$remainingUnder120);\
> \$over120Chunk = \$dailyOvertimeMinutes - \$under120Chunk;\
> \$overtime150Min = min(120, \$under120Chunk);\
> \$overtime200Min = (\$under120Chunk - \$overtime150Min) + \$over120Chunk;

При ytd_before = 7140 мин (119 ч) и переработке 180 мин (3 ч) 60 мин идут в overtime_150_minutes, а 120 мин (121–122-й часы) — строго в overtime_200_minutes; начиная с ytd_before \>= 7200 мин, overtime_150_minutes = 0<sup>9</sup>. При суммированном учёте (summed, ст. 104) сверхурочные вычисляются **по закрытию учётного периода** (period_ot = max(0, sum(confirmed_non_rv_min) - individual_period_norm_min)<sup>12</sup>) и распределяются в соответствии с summed_ot_method: per_shift_144fz (выявление смен переработки в конце периода с выделением первых 120 мин/смену по ×1.5 в пределах remainingUnder120<sup>12</sup>) либо period_total_legacy (первые 120 мин за период ×1.5<sup>159</sup>).

#### Швы к Tasks, Vaulter и AiFina / 1С:ЗУП

Подписчик Attendance\Infrastructure принимает события tsk.timelog.added (updated/deleted) и обновляет денормализованную таблицу att_task_timelog_summaries. Она доступна исключительно для отображения справки «над чем работал сегодня» рядом с подтверждением смены и архитектурно изолирована от att_day_sessions и att_timesheet_daily (паттерн Odoo Attendances vs Timesheets<sup>51</sup>).

Экспорт формы **Т-13** (ОКУД 0301008, графы 1–13, две половины месяца 1–15 и 16–31 с 4 строками на сотрудника<sup>161</sup>) замораживает JSON-снапшот, вычисляет \`snapshot_hash = 'jcs-sha256-v1:' \|

\| sha256(JCS(snapshot)), фиксирует запись в att_timesheet_locksи \*\*вне PG TX\*\* вызывает Wire RPCoffice-files.templates.render_from_snapshot. Vaulterсохраняет XLSX и PDF/A и возвращаетvaulter:{nodeId}:{revisionId}:{blobRef}под Legal Hold:standard_5y(5 лет с 1 января следующего года по ст. 29 402-ФЗ и ст. 402 Перечня Росархива № 236 \[cite: 164, 165, 166\]) либоhazardous_50y(50 лет, если у любого сотрудника в табеле класс СОУТ3.1, 3.2, 3.3, 3.4или4\`<sup>164</sup>).

Для будущей бухгалтерии **AiFina** и **1С:ЗУП 3.1** таблица att_payroll_export_batches фиксирует иммутабельные батчи выгрузки с контрактом flexcrm.payroll.timesheet.v1 (прямой JSON для AiFina и XSLT/табличный генератор в EnterpriseData XML / XLSX для 1С:ЗУП<sup>168</sup>). Каждый батч привязан к lock_id и передаёт org_inn, org_kpp, org_okpo, period_ym, revision_no, is_correcting, snapshot_hash и массив строк по сотрудникам (user_id, personnel_number, hr_profile_ref без дублирования сырого СНИЛС в office_ops, schedule_type, fte_bps, sout_hazard_class, norm_minutes, worked_day_minutes, worked_night_minutes, holiday_day_minutes, holiday_night_minutes, overtime_150_minutes, overtime_200_minutes, overtime_ytd_minutes, days\[\]).

### 3.5 Правовые границы ТК РФ / 152-ФЗ (#45, \#46) и Active Role Switching (#48)

В таблице att_tenant_compliance_settings параметр geo_ip_control_enabled имеет DEFAULT false и защищён DB-ограничением chk_att_compliance_lna_required: включение невозможно без заполнения lna_policy_version, lna_document_ref (vaulter:... — утверждённый ЛНА по ст. 88 и 312.3 ТК РФ<sup>171</sup>), lna_disclaimer_accepted_by/at и rkn_notification_confirmed_at (уведомление РКН по ст. 22 152-ФЗ подаётся не позднее 15-го числа следующего месяца<sup>173</sup>). Перед фиксацией гео/IP для конкретного работника проверяется его отдельное ознакомление в att_employee_lna_acks (employee_ack_at, соответствие 156-ФЗ<sup>15</sup>); при отсутствии ознакомления отметка рабочего дня не блокируется, но гео/IP не собираются (geo_zone_verdict = 'skipped_no_ack'). По рекомендациям Роскомнадзора<sup>173</sup> в att_day_sessions хранятся только агрегированный вердикт geo_zone_verdict и маскированный IP (/24 IPv4, /48 IPv6); сырые координаты (только для выездных категорий на корпоративных устройствах) шифруются ext-sodium и автоматически зануляются задачей WakeupDriver (att.compliance.purge_raw_geo) по истечении geo_retention_hours (по умолчанию 24 ч).

Абсолютный запрет surveillance (#46) гарантирован структурно: в схеме office_ops, доменных контрактах, событиях и MCP отсутствуют любые таблицы, поля и фиче-флаги для скриншотов, кейлоггинга, веб-камеры, трекинга курсора и заголовков окон; CI-тест ArchitectureForbiddenTermsTest блокирует сборку при появлении этих терминов в apps/crm-core и миграциях.

Переключение активной роли (active_role_id) через ActiveRoleGrantCondition немедленно сужает или расширяет права одного и того же пользователя, не затрагивая L2 RLS границу компании:

| **Активная роль (active_role_id)** | **Календарь (Calendar)** | **Посещаемость и табель (Attendance)** | **Доступные MCP-инструменты** |
|----|----|----|----|
| **Сотрудник (Employee)** | Свои (edit), групповые (sck_groups), компанейские (company_default_acl) и явно расшаренные в cal_calendar_shares. | Только self-service (target.user_id === actor_id): старт/пауза/стоп, коррекции ≤72 ч, свои отсутствия, свой табель. Чтение чужого табеля → 403. | cal.get_free_busy, cal.list_events, cal.list_resources, cal.create_event, cal.update_event, cal.book_resource, cal.respond_rsvp, att.get_my_timesheet, att.request_absence, att.request_correction. |
| **Руководитель отдела (DeptManager)** | То же + управление бронированиями в рамках ACL календарей. | В поддереве своих отделов (org_departments ltree): att.day_session.confirm, att.correction.approve, att.absence.approve, att.timesheet.view_others. | \+ att.get_team_availability, att.confirm_day_session, att.approve_absence. |
| **Кадровик / Бухгалтер (HR / Accountant)** | Только свои/шаренные календари (не получает автоматического edit на личные календари сотрудников). | att.schedule.manage, att.timesheet.view_others, att.timesheet.export в границах L2 RLS (company_id / subtree). | \+ att.get_team_availability, att.export_t13. |
| **Смена роли DeptManager → Employee** | Теряет cal.resource.manage (если было на роли руководителя); персональные cal_calendar_shares сохраняются. | Мгновенно теряет права согласования и просмотра чужих табелей; отложенный AgenTools ConfirmationGate перепроверяет AzGuard с текущей active_role_id и возвращает 403. | tools/list динамически скрывает менеджерские инструменты; прямой вызов → 403. |

## 4. Полный production-ready PostgreSQL 19 DDL схемы office_ops

Скрипт развёртывает все **32 таблицы** (19 базовых + 13 вспомогательных; 16 Calendar + 16 Attendance), InitPlan-функции, SECURITY DEFINER-резолвер публичного токена бронирования, EXCLUDE USING gist, CHECK, композитные индексы с ведущей company_id и ENABLE + FORCE ROW LEVEL SECURITY (30 строго company-scoped таблиц + 2 гибридные таблицы производственного календаря) под ролью crm_core_runtime (NOBYPASSRLS)<sup>18</sup>.

> SQL
>
> -- ============================================================================\
> -- FlexCRM Wave 1.5 / Phase 09 — Schema: office_ops (PostgreSQL 19.0+)\
> -- Total tables: 32 (19 base + 13 auxiliary: 16 Calendar + 16 Attendance)\
> -- RLS: 30 strict company-scoped + 2 hybrid federal/override = 32 ENABLE+FORCE\
> -- Invariants enforced at DB layer: \#9, \#10, \#45, \#47, \#48 (+ structural \#46)\
> -- Zero float columns anywhere in schema.\
> -- ============================================================================\
> \
> CREATE EXTENSION IF NOT EXISTS btree_gist;\
> CREATE EXTENSION IF NOT EXISTS ltree;\
> CREATE EXTENSION IF NOT EXISTS pg_trgm;\
> \
> CREATE SCHEMA IF NOT EXISTS office_ops;\
> \
> DO \$\$\
> BEGIN\
> IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'crm_core_runtime') THEN\
> CREATE ROLE crm_core_runtime NOLOGIN NOBYPASSRLS NOSUPERUSER NOCREATEDB NOCREATEROLE;\
> END IF;\
> END\
> \$\$;\
> \
> REVOKE ALL ON SCHEMA office_ops FROM PUBLIC;\
> GRANT USAGE ON SCHEMA office_ops TO crm_core_runtime;\
> \
> -- ============================================================================\
> -- RLS InitPlan Helper Functions (evaluated ONCE per statement via scalar SELECT)\
> -- ============================================================================\
> \
> CREATE OR REPLACE FUNCTION office_ops.rls_account_id()\
> RETURNS uuid\
> LANGUAGE sql\
> STABLE\
> PARALLEL SAFE\
> AS \$\$\
> SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid;\
> \$\$;\
> \
> CREATE OR REPLACE FUNCTION office_ops.rls_actor_id()\
> RETURNS uuid\
> LANGUAGE sql\
> STABLE\
> PARALLEL SAFE\
> AS \$\$\
> SELECT NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid;\
> \$\$;\
> \
> -- Resolves single company or ltree holding subtree into uuid\[\] ONCE per query\
> CREATE OR REPLACE FUNCTION office_ops.rls_allowed_company_ids()\
> RETURNS uuid\[\]\
> LANGUAGE sql\
> STABLE\
> PARALLEL SAFE\
> SECURITY DEFINER\
> SET search_path = pg_catalog, org, office_ops\
> AS \$\$\
> SELECT CASE\
> WHEN NULLIF(current_setting('flexcrm.account_id', true), '') IS NULL\
> OR NULLIF(current_setting('flexcrm.company_id', true), '') IS NULL THEN ARRAY\[\]::uuid\[\]\
> WHEN COALESCE(NULLIF(current_setting('flexcrm.company_mode', true), ''), 'single') = 'subtree' THEN\
> COALESCE(\
> ARRAY(\
> SELECT c.id\
> FROM org.org_companies c\
> JOIN org.org_companies root\
> ON root.id = current_setting('flexcrm.company_id', true)::uuid\
> AND root.account_id = current_setting('flexcrm.account_id', true)::uuid\
> WHERE c.account_id = root.account_id\
> AND c.path \<@ root.path\
> ),\
> ARRAY\[\]::uuid\[\]\
> )\
> ELSE ARRAY\[current_setting('flexcrm.company_id', true)::uuid\]\
> END;\
> \$\$;\
> \
> REVOKE ALL ON FUNCTION office_ops.rls_account_id() FROM PUBLIC;\
> REVOKE ALL ON FUNCTION office_ops.rls_actor_id() FROM PUBLIC;\
> REVOKE ALL ON FUNCTION office_ops.rls_allowed_company_ids() FROM PUBLIC;\
> GRANT EXECUTE ON FUNCTION office_ops.rls_account_id() TO crm_core_runtime;\
> GRANT EXECUTE ON FUNCTION office_ops.rls_actor_id() TO crm_core_runtime;\
> GRANT EXECUTE ON FUNCTION office_ops.rls_allowed_company_ids() TO crm_core_runtime;\
> \
> -- ============================================================================\
> -- PART A: CALENDAR & RESOURCE BOOKING (16 tables: 12 base + 4 aux)\
> -- ============================================================================\
> \
> -- 1. \[BASE\] cal_calendars\
> CREATE TABLE office_ops.cal_calendars (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> kind text NOT NULL CHECK (kind IN ('personal', 'group', 'company', 'resource')),\
> owner_user_id uuid NULL, -- logical ref org.org_users.id (when kind='personal')\
> group_id uuid NULL, -- logical ref social.sck_groups.id (when kind='group')\
> name varchar(160) NOT NULL,\
> description text NULL,\
> color_hex char(7) NOT NULL DEFAULT '#1A73E8' CHECK (color_hex ~ '^#\[0-9A-Fa-f\]{6}\$'),\
> default_timezone varchar(64) NOT NULL DEFAULT 'Europe/Moscow',\
> company_default_acl text NOT NULL DEFAULT 'none' CHECK (company_default_acl IN ('none', 'view_busy', 'view', 'edit')),\
> caldav_uri varchar(128) NOT NULL,\
> sync_token_seq bigint NOT NULL DEFAULT 1 CHECK (sync_token_seq \>= 1),\
> ctag varchar(64) NOT NULL DEFAULT '1',\
> is_default boolean NOT NULL DEFAULT false,\
> is_archived boolean NOT NULL DEFAULT false,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT uq_cal_calendars_uri UNIQUE (company_id, caldav_uri),\
> CONSTRAINT chk_cal_calendars_owner CHECK (\
> (kind = 'personal' AND owner_user_id IS NOT NULL AND group_id IS NULL) OR\
> (kind = 'group' AND group_id IS NOT NULL) OR\
> (kind IN ('company', 'resource') AND group_id IS NULL)\
> )\
> );\
> \
> CREATE INDEX idx_cal_calendars_company_owner ON office_ops.cal_calendars (company_id, owner_user_id) WHERE NOT is_archived;\
> CREATE INDEX idx_cal_calendars_company_group ON office_ops.cal_calendars (company_id, group_id) WHERE group_id IS NOT NULL;\
> CREATE UNIQUE INDEX uq_cal_calendars_default_personal\
> ON office_ops.cal_calendars (company_id, owner_user_id)\
> WHERE (kind = 'personal' AND is_default = true AND NOT is_archived);\
> \
> -- 2. \[BASE\] cal_calendar_shares\
> CREATE TABLE office_ops.cal_calendar_shares (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> calendar_id uuid NOT NULL REFERENCES office_ops.cal_calendars(id) ON DELETE CASCADE,\
> grantee_type text NOT NULL CHECK (grantee_type IN ('user', 'department', 'group')),\
> grantee_id uuid NOT NULL,\
> access_level text NOT NULL CHECK (access_level IN ('view_busy', 'view', 'edit')),\
> access_rank smallint GENERATED ALWAYS AS (\
> CASE access_level WHEN 'view_busy' THEN 10 WHEN 'view' THEN 20 WHEN 'edit' THEN 30 END\
> ) STORED,\
> granted_by_user_id uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT uq_cal_calendar_shares_target UNIQUE (calendar_id, grantee_type, grantee_id)\
> );\
> \
> CREATE INDEX idx_cal_shares_company_grantee ON office_ops.cal_calendar_shares (company_id, grantee_type, grantee_id, access_rank DESC);\
> \
> -- 3. \[BASE\] cal_events (Master events)\
> CREATE TABLE office_ops.cal_events (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> calendar_id uuid NOT NULL REFERENCES office_ops.cal_calendars(id) ON DELETE CASCADE,\
> ical_uid varchar(255) NOT NULL,\
> series_root_id uuid NULL REFERENCES office_ops.cal_events(id) ON DELETE SET NULL,\
> split_from_event_id uuid NULL REFERENCES office_ops.cal_events(id) ON DELETE SET NULL,\
> organizer_user_id uuid NOT NULL,\
> title varchar(255) NOT NULL,\
> description text NULL,\
> location varchar(500) NULL,\
> meeting_url varchar(1000) NULL,\
> status text NOT NULL DEFAULT 'confirmed' CHECK (status IN ('confirmed', 'tentative', 'cancelled')),\
> visibility text NOT NULL DEFAULT 'default' CHECK (visibility IN ('default', 'public', 'private', 'confidential')),\
> transparency text NOT NULL DEFAULT 'opaque' CHECK (transparency IN ('opaque', 'transparent')),\
> all_day boolean NOT NULL DEFAULT false,\
> timezone varchar(64) NOT NULL, -- IANA TZID only\
> dtstart_local timestamp without time zone NOT NULL,\
> dtstart_utc timestamptz NOT NULL,\
> duration_seconds integer NOT NULL CHECK (duration_seconds \> 0 AND duration_seconds \<= 31622400),\
> rrule text NULL, -- RFC 5545 RECUR (DAILY\|WEEKLY\|MONTHLY\|YEARLY)\
> dst_gap_policy text NOT NULL DEFAULT 'rfc5545_omit' CHECK (dst_gap_policy IN ('rfc5545_omit', 'shift_forward')),\
> dst_adjusted boolean NOT NULL DEFAULT false,\
> tzdata_version varchar(24) NOT NULL DEFAULT 'system',\
> materialized_until timestamptz NULL,\
> sequence integer NOT NULL DEFAULT 0 CHECK (sequence \>= 0),\
> etag varchar(96) NOT NULL,\
> sync_origin text NOT NULL DEFAULT 'local' CHECK (sync_origin IN ('local', 'inbound_caldav', 'inbound_google', 'inbound_msgraph')),\
> paired_crm_activity_id uuid NULL, -- logical 1:1 link crm.crm_activities.id\
> paired_crm_entity_type varchar(48) NULL,\
> paired_crm_entity_id uuid NULL,\
> buffer_before_minutes smallint NOT NULL DEFAULT 0 CHECK (buffer_before_minutes BETWEEN 0 AND 120),\
> buffer_after_minutes smallint NOT NULL DEFAULT 0 CHECK (buffer_after_minutes BETWEEN 0 AND 120),\
> booking_type_id uuid NULL, -- FK added after cal_booking_types creation\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> deleted_at timestamptz NULL,\
> CONSTRAINT uq_cal_events_cal_uid UNIQUE (calendar_id, ical_uid)\
> );\
> \
> CREATE INDEX idx_cal_events_company_cal ON office_ops.cal_events (company_id, calendar_id) WHERE deleted_at IS NULL;\
> CREATE INDEX idx_cal_events_horizon ON office_ops.cal_events (company_id, materialized_until)\
> WHERE (rrule IS NOT NULL AND status \<\> 'cancelled' AND deleted_at IS NULL);\
> CREATE INDEX idx_cal_events_tz_future ON office_ops.cal_events (company_id, timezone, tzdata_version)\
> WHERE (deleted_at IS NULL AND status \<\> 'cancelled');\
> CREATE UNIQUE INDEX uq_cal_events_paired_crm\
> ON office_ops.cal_events (company_id, paired_crm_activity_id)\
> WHERE (paired_crm_activity_id IS NOT NULL AND deleted_at IS NULL);\
> \
> -- 4. \[BASE\] cal_event_overrides (RFC 5545 RECURRENCE-ID exceptions)\
> CREATE TABLE office_ops.cal_event_overrides (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> event_id uuid NOT NULL REFERENCES office_ops.cal_events(id) ON DELETE CASCADE,\
> recurrence_id_utc timestamptz NOT NULL,\
> recurrence_id_local timestamp without time zone NOT NULL,\
> override_kind text NOT NULL CHECK (override_kind IN ('modified', 'cancelled')),\
> overridden_fields text\[\] NOT NULL DEFAULT ARRAY\[\]::text\[\],\
> title varchar(255) NULL,\
> description text NULL,\
> location varchar(500) NULL,\
> meeting_url varchar(1000) NULL,\
> status text NULL CHECK (status IS NULL OR status IN ('confirmed', 'tentative', 'cancelled')),\
> visibility text NULL CHECK (visibility IS NULL OR visibility IN ('default', 'public', 'private', 'confidential')),\
> transparency text NULL CHECK (transparency IS NULL OR transparency IN ('opaque', 'transparent')),\
> new_starts_at_local timestamp without time zone NULL,\
> new_starts_at_utc timestamptz NULL,\
> new_duration_seconds integer NULL CHECK (new_duration_seconds IS NULL OR (new_duration_seconds \> 0 AND new_duration_seconds \<= 31622400)),\
> paired_crm_activity_id uuid NULL,\
> sequence integer NOT NULL DEFAULT 1 CHECK (sequence \>= 0),\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT uq_cal_event_overrides_slot UNIQUE (event_id, recurrence_id_utc)\
> );\
> \
> CREATE INDEX idx_cal_overrides_company_event ON office_ops.cal_event_overrides (company_id, event_id, recurrence_id_utc);\
> \
> -- 5. \[BASE\] cal_event_instances (12-month materialized horizon)\
> CREATE TABLE office_ops.cal_event_instances (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> calendar_id uuid NOT NULL REFERENCES office_ops.cal_calendars(id) ON DELETE CASCADE,\
> event_id uuid NOT NULL REFERENCES office_ops.cal_events(id) ON DELETE CASCADE,\
> override_id uuid NULL REFERENCES office_ops.cal_event_overrides(id) ON DELETE SET NULL,\
> recurrence_id_utc timestamptz NULL, -- NULL for single non-recurring events\
> starts_at timestamptz NOT NULL,\
> ends_at timestamptz NOT NULL,\
> slot tstzrange GENERATED ALWAYS AS (tstzrange(starts_at, ends_at, '\[)')) STORED,\
> buffered_slot tstzrange NOT NULL, -- \[starts_at - buf_before, ends_at + buf_after)\
> status text NOT NULL CHECK (status IN ('confirmed', 'tentative', 'cancelled')),\
> transparency text NOT NULL CHECK (transparency IN ('opaque', 'transparent')),\
> visibility text NOT NULL CHECK (visibility IN ('default', 'public', 'private', 'confidential')),\
> is_override boolean NOT NULL DEFAULT false,\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT chk_cal_instances_bounds CHECK (\
> starts_at \< ends_at\
> AND NOT isempty(buffered_slot)\
> AND lower_inc(buffered_slot)\
> AND NOT upper_inc(buffered_slot)\
> AND NOT lower_inf(buffered_slot)\
> AND NOT upper_inf(buffered_slot)\
> )\
> );\
> \
> CREATE UNIQUE INDEX uq_cal_instances_event_rec\
> ON office_ops.cal_event_instances (event_id, COALESCE(recurrence_id_utc, '1970-01-01 00:00:00+00'::timestamptz));\
> CREATE INDEX idx_cal_instances_company_cal_slot\
> ON office_ops.cal_event_instances USING gist (company_id, calendar_id, buffered_slot)\
> WHERE (status \<\> 'cancelled' AND transparency = 'opaque');\
> CREATE INDEX idx_cal_instances_company_range\
> ON office_ops.cal_event_instances (company_id, calendar_id, starts_at, ends_at)\
> WHERE (status \<\> 'cancelled');\
> \
> -- 6. \[BASE\] cal_attendees\
> CREATE TABLE office_ops.cal_attendees (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> event_id uuid NOT NULL REFERENCES office_ops.cal_events(id) ON DELETE CASCADE,\
> override_id uuid NULL REFERENCES office_ops.cal_event_overrides(id) ON DELETE CASCADE,\
> attendee_type text NOT NULL CHECK (attendee_type IN ('user', 'contact', 'email')),\
> user_id uuid NULL,\
> crm_contact_id uuid NULL,\
> email_normalized varchar(320) NOT NULL, -- stored lowercase (avoids non-LEAKPROOF lower() under RLS)\
> display_name varchar(200) NULL,\
> role text NOT NULL DEFAULT 'required' CHECK (role IN ('organizer', 'required', 'optional', 'non_participant')),\
> partstat text NOT NULL DEFAULT 'needs_action' CHECK (partstat IN ('needs_action', 'accepted', 'declined', 'tentative')),\
> rsvp_requested boolean NOT NULL DEFAULT true,\
> responded_at timestamptz NULL,\
> response_comment varchar(500) NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT chk_cal_attendee_identity CHECK (\
> (attendee_type = 'user' AND user_id IS NOT NULL) OR\
> (attendee_type = 'contact' AND crm_contact_id IS NOT NULL) OR\
> (attendee_type = 'email' AND user_id IS NULL AND crm_contact_id IS NULL)\
> )\
> );\
> \
> CREATE UNIQUE INDEX uq_cal_attendees_scope_email\
> ON office_ops.cal_attendees (event_id, COALESCE(override_id, '00000000-0000-0000-0000-000000000000'::uuid), email_normalized);\
> CREATE INDEX idx_cal_attendees_company_user ON office_ops.cal_attendees (company_id, user_id, partstat) WHERE user_id IS NOT NULL;\
> \
> -- 7. \[BASE\] cal_reminders (driven strictly by WakeupDriver)\
> CREATE TABLE office_ops.cal_reminders (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> event_id uuid NOT NULL REFERENCES office_ops.cal_events(id) ON DELETE CASCADE,\
> user_id uuid NOT NULL,\
> trigger_kind text NOT NULL CHECK (trigger_kind IN ('relative_before', 'absolute')),\
> offset_minutes integer NULL CHECK (offset_minutes IS NULL OR offset_minutes BETWEEN 0 AND 43200),\
> absolute_fire_at timestamptz NULL,\
> channel text NOT NULL DEFAULT 'in_app' CHECK (channel IN ('in_app', 'email', 'push')),\
> next_fire_at timestamptz NULL,\
> last_fired_instance_at timestamptz NULL,\
> wakeup_id uuid NULL, -- logical ref tasks.sys_wakeups.id\
> is_enabled boolean NOT NULL DEFAULT true,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT chk_cal_reminder_trigger CHECK (\
> (trigger_kind = 'relative_before' AND offset_minutes IS NOT NULL AND absolute_fire_at IS NULL) OR\
> (trigger_kind = 'absolute' AND absolute_fire_at IS NOT NULL AND offset_minutes IS NULL)\
> )\
> );\
> \
> CREATE INDEX idx_cal_reminders_company_next ON office_ops.cal_reminders (company_id, next_fire_at)\
> WHERE (is_enabled = true AND next_fire_at IS NOT NULL);\
> \
> -- 8. \[BASE\] cal_resources\
> CREATE TABLE office_ops.cal_resources (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> calendar_id uuid NOT NULL REFERENCES office_ops.cal_calendars(id) ON DELETE RESTRICT,\
> kind text NOT NULL CHECK (kind IN ('meeting_room', 'equipment', 'vehicle')),\
> name varchar(160) NOT NULL,\
> code varchar(48) NULL,\
> location_text varchar(255) NULL,\
> capacity smallint NULL CHECK (capacity IS NULL OR capacity \> 0),\
> timezone varchar(64) NOT NULL DEFAULT 'Europe/Moscow',\
> min_booking_minutes smallint NOT NULL DEFAULT 15 CHECK (min_booking_minutes \>= 5),\
> max_booking_minutes smallint NOT NULL DEFAULT 480 CHECK (max_booking_minutes \>= min_booking_minutes AND max_booking_minutes \<= 1440),\
> booking_window_days smallint NOT NULL DEFAULT 180 CHECK (booking_window_days BETWEEN 1 AND 365),\
> working_hours_jsonb jsonb NULL, -- \[{dow:1..7, start_min:540, end_min:1080}\]\
> metadata_jsonb jsonb NOT NULL DEFAULT '{}'::jsonb,\
> is_active boolean NOT NULL DEFAULT true,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT uq_cal_resources_calendar UNIQUE (calendar_id)\
> );\
> \
> CREATE INDEX idx_cal_resources_company_kind ON office_ops.cal_resources (company_id, kind) WHERE is_active;\
> \
> -- 9. \[BASE\] cal_resource_bookings (Safety Invariant \#9 + v2 evolution columns for \#13)\
> CREATE TABLE office_ops.cal_resource_bookings (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> resource_id uuid NOT NULL REFERENCES office_ops.cal_resources(id) ON DELETE RESTRICT,\
> event_id uuid NULL REFERENCES office_ops.cal_events(id) ON DELETE SET NULL,\
> event_instance_id uuid NULL REFERENCES office_ops.cal_event_instances(id) ON DELETE SET NULL,\
> booking_group_id uuid NULL, -- reserved for v2 per-instance recurring groups (#13)\
> booked_by_user_id uuid NULL,\
> slot tstzrange NOT NULL,\
> status text NOT NULL CHECK (status IN ('held', 'confirmed', 'cancelled', 'expired', 'released')),\
> held_until timestamptz NULL,\
> hold_token_hash char(64) NULL,\
> idempotency_key varchar(96) NULL, -- jcs-sha256-v1:...\
> cancel_reason varchar(255) NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT chk_cal_res_booking_slot_half_open CHECK (\
> NOT isempty(slot)\
> AND lower_inc(slot)\
> AND NOT upper_inc(slot)\
> AND NOT lower_inf(slot)\
> AND NOT upper_inf(slot)\
> AND lower(slot) \< upper(slot)\
> ),\
> CONSTRAINT chk_cal_res_booking_hold_ttl\
> CHECK ((status = 'held' AND held_until IS NOT NULL) OR (status \<\> 'held')),\
> CONSTRAINT excl_cal_resource_bookings_no_overlap\
> EXCLUDE USING gist (resource_id WITH =, slot WITH &&)\
> WHERE (status IN ('held', 'confirmed'))\
> );\
> \
> CREATE INDEX idx_cal_res_bookings_company_res ON office_ops.cal_resource_bookings (company_id, resource_id, status);\
> CREATE INDEX idx_cal_res_bookings_held_sweep ON office_ops.cal_resource_bookings (held_until) WHERE (status = 'held');\
> CREATE UNIQUE INDEX uq_cal_res_bookings_idem ON office_ops.cal_resource_bookings (company_id, idempotency_key)\
> WHERE idempotency_key IS NOT NULL;\
> \
> -- 10. \[BASE\] cal_sync_connections (Safety Invariant \#12: ext-sodium AEAD + 180d/365d rotation)\
> CREATE TABLE office_ops.cal_sync_connections (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> calendar_id uuid NOT NULL REFERENCES office_ops.cal_calendars(id) ON DELETE CASCADE,\
> owner_user_id uuid NOT NULL,\
> provider text NOT NULL CHECK (provider IN ('caldav', 'google', 'msgraph')),\
> direction text NOT NULL DEFAULT 'two_way' CHECK (direction IN ('pull_only', 'push_only', 'two_way')),\
> remote_endpoint_url varchar(1024) NOT NULL,\
> remote_calendar_id varchar(255) NOT NULL,\
> capabilities_jsonb jsonb NOT NULL DEFAULT '{"rfc6578":true}'::jsonb,\
> secret_key_version smallint NOT NULL CHECK (secret_key_version \>= 1),\
> secret_nonce bytea NOT NULL CHECK (octet_length(secret_nonce) = 24), -- XChaCha20-Poly1305 192-bit nonce\
> secret_ciphertext bytea NOT NULL,\
> secret_rotated_at timestamptz NOT NULL DEFAULT now(),\
> rotation_status text NOT NULL DEFAULT 'ok' CHECK (rotation_status IN ('ok', 'soft_due', 'overdue_alert')),\
> rotation_warned_at timestamptz NULL,\
> sync_cursor text NULL, -- RFC 6578 sync-token / Google syncToken / Graph deltaLink\
> remote_ctag varchar(255) NULL,\
> webhook_channel_id varchar(255) NULL,\
> webhook_expires_at timestamptz NULL,\
> status text NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'paused', 'auth_required', 'error', 'disconnected')),\
> conflict_policy text NOT NULL DEFAULT 'remote_wins_with_audit' CHECK (conflict_policy IN ('remote_wins_with_audit', 'local_wins')),\
> consecutive_failures smallint NOT NULL DEFAULT 0 CHECK (consecutive_failures \>= 0),\
> last_synced_at timestamptz NULL,\
> last_error_code varchar(64) NULL,\
> last_error_at timestamptz NULL,\
> next_sync_at timestamptz NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT uq_cal_sync_conn_remote UNIQUE (company_id, owner_user_id, provider, remote_calendar_id)\
> );\
> \
> CREATE INDEX idx_cal_sync_conn_company_owner ON office_ops.cal_sync_connections (company_id, owner_user_id, status);\
> CREATE INDEX idx_cal_sync_conn_rotation ON office_ops.cal_sync_connections (secret_rotated_at) WHERE (status \<\> 'disconnected');\
> \
> -- 11. \[BASE\] cal_sync_event_map (Safety Invariant \#10: idempotent UPSERT + echo-loop JCS hash)\
> CREATE TABLE office_ops.cal_sync_event_map (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> connection_id uuid NOT NULL REFERENCES office_ops.cal_sync_connections(id) ON DELETE CASCADE,\
> cal_event_id uuid NULL REFERENCES office_ops.cal_events(id) ON DELETE SET NULL,\
> external_uid varchar(512) NOT NULL, -- CalDAV UID / Google event.id / Graph ImmutableId\
> external_href varchar(1024) NULL,\
> external_etag varchar(255) NULL,\
> last_pushed_etag varchar(255) NULL,\
> last_synced_hash varchar(96) NOT NULL, -- jcs-sha256-v1:...\
> last_synced_snapshot_jsonb jsonb NOT NULL DEFAULT '{}'::jsonb,\
> raw_ical text NULL, -- verbatim RFC 5545 payload for lossless round-trip\
> is_tombstone boolean NOT NULL DEFAULT false,\
> last_synced_at timestamptz NOT NULL DEFAULT now(),\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT uq_cal_sync_map_conn_uid UNIQUE (connection_id, external_uid)\
> );\
> \
> CREATE INDEX idx_cal_sync_map_company_event ON office_ops.cal_sync_event_map (company_id, cal_event_id) WHERE cal_event_id IS NOT NULL;\
> \
> -- 12. \[BASE\] cal_booking_types (Public & internal booking links engine)\
> CREATE TABLE office_ops.cal_booking_types (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> owner_user_id uuid NOT NULL,\
> slug varchar(96) NOT NULL,\
> public_token varchar(64) NOT NULL, -- 256-bit CSPRNG base64url (never uuidv7)\
> is_public boolean NOT NULL DEFAULT false,\
> title varchar(160) NOT NULL,\
> description text NULL,\
> assignment_mode text NOT NULL DEFAULT 'single' CHECK (assignment_mode IN ('single', 'collective', 'round_robin')),\
> duration_minutes smallint NOT NULL CHECK (duration_minutes BETWEEN 5 AND 480),\
> slot_interval_minutes smallint NOT NULL DEFAULT 15 CHECK (slot_interval_minutes BETWEEN 5 AND 120),\
> buffer_before_minutes smallint NOT NULL DEFAULT 0 CHECK (buffer_before_minutes BETWEEN 0 AND 120),\
> buffer_after_minutes smallint NOT NULL DEFAULT 0 CHECK (buffer_after_minutes BETWEEN 0 AND 120),\
> min_notice_minutes integer NOT NULL DEFAULT 60 CHECK (min_notice_minutes BETWEEN 0 AND 43200),\
> max_advance_days smallint NOT NULL DEFAULT 60 CHECK (max_advance_days BETWEEN 1 AND 365),\
> daily_cap smallint NULL CHECK (daily_cap IS NULL OR daily_cap \> 0),\
> hold_ttl_seconds smallint NOT NULL DEFAULT 600 CHECK (hold_ttl_seconds BETWEEN 120 AND 1800),\
> respect_work_schedules boolean NOT NULL DEFAULT true,\
> respect_absences boolean NOT NULL DEFAULT true,\
> hide_host_before_confirm boolean NOT NULL DEFAULT false,\
> fixed_host_user_ids uuid\[\] NOT NULL DEFAULT ARRAY\[\]::uuid\[\],\
> rr_hosts_jsonb jsonb NOT NULL DEFAULT '\[\]'::jsonb, -- \[{user_id, weight_bps:int, priority:int, last_booked_at, confirmed_count:int}\]\
> default_resource_id uuid NULL REFERENCES office_ops.cal_resources(id) ON DELETE SET NULL,\
> pdn_consent_version varchar(32) NOT NULL DEFAULT 'v1',\
> pdn_policy_url varchar(512) NULL,\
> is_active boolean NOT NULL DEFAULT true,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT uq_cal_booking_types_token UNIQUE (public_token),\
> CONSTRAINT uq_cal_booking_types_slug UNIQUE (company_id, slug)\
> );\
> \
> CREATE INDEX idx_cal_booking_types_company_owner ON office_ops.cal_booking_types (company_id, owner_user_id) WHERE is_active;\
> \
> ALTER TABLE office_ops.cal_events\
> ADD CONSTRAINT fk_cal_events_booking_type\
> FOREIGN KEY (booking_type_id) REFERENCES office_ops.cal_booking_types(id) ON DELETE SET NULL;\
> \
> -- Narrow SECURITY DEFINER resolver for public booking URLs before company_id is known\
> CREATE OR REPLACE FUNCTION office_ops.resolve_public_booking_token(p_token text)\
> RETURNS TABLE (booking_type_id uuid, company_id uuid)\
> LANGUAGE sql\
> STABLE\
> SECURITY DEFINER\
> SET search_path = pg_catalog, office_ops\
> AS \$\$\
> SELECT bt.id, bt.company_id\
> FROM office_ops.cal_booking_types bt\
> WHERE bt.account_id = office_ops.rls_account_id()\
> AND bt.public_token = p_token\
> AND bt.is_public = true\
> AND bt.is_active = true\
> LIMIT 1;\
> \$\$;\
> \
> REVOKE ALL ON FUNCTION office_ops.resolve_public_booking_token(text) FROM PUBLIC;\
> GRANT EXECUTE ON FUNCTION office_ops.resolve_public_booking_token(text) TO crm_core_runtime;\
> \
> -- 13. \[AUX\] cal_calendar_changes (RFC 6578 DAV:sync-collection monotonic change log)\
> CREATE TABLE office_ops.cal_calendar_changes (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> calendar_id uuid NOT NULL REFERENCES office_ops.cal_calendars(id) ON DELETE CASCADE,\
> sync_token_seq bigint NOT NULL,\
> object_uri varchar(255) NOT NULL,\
> ical_uid varchar(255) NOT NULL,\
> operation smallint NOT NULL CHECK (operation IN (1, 2, 3)), -- 1=add, 2=modify, 3=delete (sabre/dav SyncSupport)\
> created_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT uq_cal_changes_cal_seq UNIQUE (calendar_id, sync_token_seq)\
> );\
> \
> CREATE INDEX idx_cal_changes_company_cal ON office_ops.cal_calendar_changes (company_id, calendar_id, sync_token_seq DESC);\
> \
> -- 14. \[AUX\] cal_sync_outbound_intents (Zero-I/O-in-TX push queue)\
> CREATE TABLE office_ops.cal_sync_outbound_intents (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> connection_id uuid NOT NULL REFERENCES office_ops.cal_sync_connections(id) ON DELETE CASCADE,\
> cal_event_id uuid NOT NULL REFERENCES office_ops.cal_events(id) ON DELETE CASCADE,\
> action text NOT NULL CHECK (action IN ('upsert', 'delete')),\
> payload_hash varchar(96) NOT NULL, -- jcs-sha256-v1:...\
> status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'in_flight', 'conflict_retry', 'completed', 'dead_letter')),\
> attempts smallint NOT NULL DEFAULT 0 CHECK (attempts \>= 0),\
> next_attempt_at timestamptz NOT NULL DEFAULT now(),\
> last_error varchar(255) NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT uq_cal_sync_intent_conn_event UNIQUE (connection_id, cal_event_id)\
> );\
> \
> CREATE INDEX idx_cal_sync_intents_pending ON office_ops.cal_sync_outbound_intents (company_id, next_attempt_at)\
> WHERE (status IN ('pending', 'conflict_retry'));\
> \
> -- 15. \[AUX\] cal_booking_consents (152-FZ / 156-FZ immutable external guest consent audit, 3y retention)\
> CREATE TABLE office_ops.cal_booking_consents (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> booking_type_id uuid NOT NULL REFERENCES office_ops.cal_booking_types(id) ON DELETE RESTRICT,\
> cal_event_id uuid NULL REFERENCES office_ops.cal_events(id) ON DELETE SET NULL,\
> guest_email_normalized varchar(320) NOT NULL,\
> guest_name varchar(200) NOT NULL,\
> pdn_consent_version varchar(32) NOT NULL,\
> pdn_consent_text_sha256 char(64) NOT NULL,\
> given_at timestamptz NOT NULL DEFAULT now(),\
> guest_ip_masked inet NOT NULL,\
> user_agent varchar(512) NULL,\
> retain_until date NOT NULL, -- given_at + 3 years (Rosarkhiv \#236)\
> revoked_at timestamptz NULL\
> );\
> \
> CREATE INDEX idx_cal_consents_company_email ON office_ops.cal_booking_consents (company_id, guest_email_normalized, given_at DESC);\
> \
> -- 16. \[AUX\] cal_booking_holds (2-phase RR host hold; supports both public & internal links)\
> CREATE TABLE office_ops.cal_booking_holds (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> booking_type_id uuid NOT NULL REFERENCES office_ops.cal_booking_types(id) ON DELETE CASCADE,\
> assigned_host_user_id uuid NOT NULL,\
> resource_booking_id uuid NULL REFERENCES office_ops.cal_resource_bookings(id) ON DELETE SET NULL,\
> cal_event_id uuid NULL REFERENCES office_ops.cal_events(id) ON DELETE SET NULL,\
> is_external_guest boolean NOT NULL DEFAULT true,\
> consent_id uuid NULL REFERENCES office_ops.cal_booking_consents(id) ON DELETE RESTRICT,\
> slot tstzrange NOT NULL,\
> status text NOT NULL CHECK (status IN ('held', 'confirmed', 'expired', 'cancelled')),\
> held_until timestamptz NOT NULL,\
> guest_email_normalized varchar(320) NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT chk_cal_booking_hold_slot CHECK (\
> NOT isempty(slot)\
> AND lower_inc(slot)\
> AND NOT upper_inc(slot)\
> AND NOT lower_inf(slot)\
> AND NOT upper_inf(slot)\
> ),\
> CONSTRAINT chk_cal_booking_confirmed_consent CHECK (\
> NOT (status = 'confirmed' AND is_external_guest) OR consent_id IS NOT NULL\
> ),\
> CONSTRAINT excl_cal_booking_host_hold_no_overlap\
> EXCLUDE USING gist (assigned_host_user_id WITH =, slot WITH &&)\
> WHERE (status = 'held')\
> );\
> \
> CREATE INDEX idx_cal_booking_holds_company_type ON office_ops.cal_booking_holds (company_id, booking_type_id, status);\
> CREATE INDEX idx_cal_booking_holds_expiry ON office_ops.cal_booking_holds (held_until) WHERE (status = 'held');\
> \
> -- ============================================================================\
> -- PART B: RU TIME & ATTENDANCE COMPLIANCE — TK RF / FORM T-13 (16 tables: 7 base + 9 aux)\
> -- ============================================================================\
> \
> -- 17. \[BASE\] att_production_calendar_years (Federal & regional versions by RF Govt Decree)\
> CREATE TABLE office_ops.att_production_calendar_years (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NULL, -- NULL = account-wide federal/regional baseline; UUID = company override\
> calendar_year smallint NOT NULL CHECK (calendar_year BETWEEN 2020 AND 2100),\
> region_code varchar(16) NOT NULL DEFAULT 'RU-FED',\
> workweek_days smallint NOT NULL DEFAULT 5 CHECK (workweek_days IN (5, 6)),\
> decree_ref varchar(160) NOT NULL, -- e.g. 'ПП РФ от 17.09.2026 № 1187'\
> version_no smallint NOT NULL DEFAULT 1 CHECK (version_no \>= 1),\
> is_active boolean NOT NULL DEFAULT true,\
> working_days_count smallint NOT NULL CHECK (working_days_count BETWEEN 200 AND 320),\
> pre_holiday_count smallint NOT NULL CHECK (pre_holiday_count BETWEEN 0 AND 20),\
> norm_40h_minutes integer NOT NULL CHECK (norm_40h_minutes \> 0), -- 2026: 118320\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now()\
> );\
> \
> CREATE UNIQUE INDEX uq_att_prod_cal_active\
> ON office_ops.att_production_calendar_years (\
> account_id,\
> COALESCE(company_id, '00000000-0000-0000-0000-000000000000'::uuid),\
> calendar_year,\
> region_code,\
> workweek_days\
> ) WHERE is_active;\
> \
> -- 18. \[AUX\] att_production_calendar_days (Holidays, transfers & Art. 95 pre-holidays)\
> CREATE TABLE office_ops.att_production_calendar_days (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NULL,\
> calendar_year_id uuid NOT NULL REFERENCES office_ops.att_production_calendar_years(id) ON DELETE CASCADE,\
> day_date date NOT NULL,\
> day_kind text NOT NULL CHECK (day_kind IN (\
> 'federal_holiday', -- Art. 112 TK RF (excluded from vacation days by Art. 120)\
> 'regional_holiday', -- Art. 6 TK RF (excluded from vacation days in subject RF)\
> 'transferred_weekend', -- Transferred weekend (INCLUDED in vacation days)\
> 'transferred_workday', -- Working Saturday etc.\
> 'pre_holiday' -- Art. 95 (-60 min)\
> )),\
> reduction_minutes smallint NOT NULL DEFAULT 0 CHECK (reduction_minutes IN (0, 60)),\
> source_date date NULL,\
> holiday_name varchar(160) NULL,\
> CONSTRAINT uq_att_prod_cal_day UNIQUE (calendar_year_id, day_date)\
> );\
> \
> CREATE INDEX idx_att_prod_cal_days_date ON office_ops.att_production_calendar_days (calendar_year_id, day_date, day_kind);\
> \
> -- 19. \[BASE\] att_work_schedules (fixed \| shift \| summed \| part_time)\
> CREATE TABLE office_ops.att_work_schedules (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> name varchar(160) NOT NULL,\
> schedule_type text NOT NULL CHECK (schedule_type IN ('fixed', 'shift', 'summed', 'part_time')),\
> control_mode text NOT NULL DEFAULT 'both_marks' CHECK (control_mode IN ('both_marks', 'start_only')),\
> workweek_days smallint NOT NULL DEFAULT 5 CHECK (workweek_days IN (5, 6)),\
> weekly_norm_minutes smallint NOT NULL DEFAULT 2400 CHECK (weekly_norm_minutes BETWEEN 60 AND 2400 AND weekly_norm_minutes % 5 = 0),\
> fte_bps smallint NOT NULL DEFAULT 10000 CHECK (fte_bps BETWEEN 1 AND 10000),\
> accounting_period text NULL CHECK (accounting_period IS NULL OR accounting_period IN ('month', 'quarter', 'half_year', 'year')),\
> norm_reduction_policy text NOT NULL DEFAULT 'by_5day_calendar_588n' CHECK (norm_reduction_policy IN ('by_5day_calendar_588n', 'by_employee_schedule')),\
> summed_ot_method text NOT NULL DEFAULT 'per_shift_144fz' CHECK (summed_ot_method IN ('per_shift_144fz', 'period_total_legacy')),\
> region_code varchar(16) NOT NULL DEFAULT 'RU-FED',\
> timezone varchar(64) NOT NULL DEFAULT 'Europe/Moscow',\
> equalize_night_shift boolean NOT NULL DEFAULT false,\
> cycle_anchor_date date NULL,\
> cycle_length_days smallint NULL CHECK (cycle_length_days IS NULL OR cycle_length_days BETWEEN 1 AND 60),\
> rules_jsonb jsonb NOT NULL, -- all time offsets strictly integer minutes\
> is_company_default boolean NOT NULL DEFAULT false,\
> is_archived boolean NOT NULL DEFAULT false,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT chk_att_sched_summed_period CHECK (\
> (schedule_type = 'summed' AND accounting_period IS NOT NULL) OR\
> (schedule_type \<\> 'summed' AND accounting_period IS NULL)\
> ),\
> CONSTRAINT chk_att_sched_part_time CHECK (\
> (schedule_type = 'part_time' AND fte_bps \< 10000) OR\
> (schedule_type \<\> 'part_time')\
> )\
> );\
> \
> CREATE INDEX idx_att_schedules_company ON office_ops.att_work_schedules (company_id, schedule_type) WHERE NOT is_archived;\
> CREATE UNIQUE INDEX uq_att_schedules_company_default\
> ON office_ops.att_work_schedules (company_id) WHERE (is_company_default = true AND NOT is_archived);\
> \
> -- 20. \[BASE\] att_schedule_assignments (User or org_departments ltree)\
> CREATE TABLE office_ops.att_schedule_assignments (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> schedule_id uuid NOT NULL REFERENCES office_ops.att_work_schedules(id) ON DELETE RESTRICT,\
> target_kind text NOT NULL CHECK (target_kind IN ('user', 'department')),\
> target_id uuid NOT NULL,\
> effective_period daterange NOT NULL, -- \[start, end) or \[start, infinity)\
> sout_hazard_class varchar(8) NOT NULL DEFAULT '2' CHECK (sout_hazard_class IN ('1', '2', '3.1', '3.2', '3.3', '3.4', '4')),\
> assigned_by_user_id uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT chk_att_assign_period CHECK (NOT isempty(effective_period) AND lower_inc(effective_period) AND NOT lower_inf(effective_period)),\
> CONSTRAINT excl_att_assign_no_overlap\
> EXCLUDE USING gist (company_id WITH =, target_kind WITH =, target_id WITH =, effective_period WITH &&)\
> );\
> \
> CREATE INDEX idx_att_assign_company_target ON office_ops.att_schedule_assignments (company_id, target_kind, target_id);\
> \
> -- 21. \[BASE\] att_day_sessions (FSM mutated strictly by StateMachine::fire — \#44, \#49, \#50)\
> CREATE TABLE office_ops.att_day_sessions (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> user_id uuid NOT NULL,\
> schedule_id uuid NOT NULL REFERENCES office_ops.att_work_schedules(id) ON DELETE RESTRICT,\
> work_date date NOT NULL, -- local start date of shift in work_timezone\
> work_timezone varchar(64) NOT NULL DEFAULT 'Europe/Moscow',\
> status text NOT NULL DEFAULT 'open' CHECK (status IN (\
> 'open', 'auto_closed', 'pending_confirmation', 'confirmed', 'rejected'\
> )),\
> is_paused boolean NOT NULL DEFAULT false,\
> started_at timestamptz NOT NULL,\
> stopped_at timestamptz NULL,\
> auto_close_at timestamptz NOT NULL, -- started_at + INTERVAL '16 hours'\
> grace_deadline_at timestamptz NULL, -- stopped_at + INTERVAL '72 hours'\
> worked_minutes_total integer NOT NULL DEFAULT 0 CHECK (worked_minutes_total \>= 0 AND worked_minutes_total \<= 1440),\
> unpaid_pause_minutes integer NOT NULL DEFAULT 0 CHECK (unpaid_pause_minutes \>= 0),\
> paid_pause_minutes integer NOT NULL DEFAULT 0 CHECK (paid_pause_minutes \>= 0),\
> overtime_authorized boolean NOT NULL DEFAULT false,\
> overtime_order_ref varchar(128) NULL,\
> -- Opt-in Geo/IP compliance metadata (#45) — NULL/not_collected by default; ZERO surveillance fields (#46)\
> geo_zone_verdict text NOT NULL DEFAULT 'not_collected' CHECK (geo_zone_verdict IN (\
> 'not_collected', 'skipped_no_ack', 'inside_office_zone', 'outside_zone'\
> )),\
> checkin_ip_masked inet NULL, -- masked /24 or /48\
> raw_geo_nonce bytea NULL CHECK (raw_geo_nonce IS NULL OR octet_length(raw_geo_nonce) = 24),\
> raw_geo_ciphertext bytea NULL, -- purged by WakeupDriver after geo_retention_hours\
> raw_geo_purge_at timestamptz NULL,\
> confirmed_by_user_id uuid NULL,\
> confirmed_at timestamptz NULL,\
> rejection_reason varchar(500) NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT chk_att_session_stop_order CHECK (stopped_at IS NULL OR stopped_at \>= started_at),\
> CONSTRAINT chk_att_session_paused_open CHECK (NOT is_paused OR status = 'open'),\
> CONSTRAINT chk_att_session_confirm_meta CHECK (\
> status \<\> 'confirmed' OR (confirmed_by_user_id IS NOT NULL AND confirmed_at IS NOT NULL AND stopped_at IS NOT NULL)\
> )\
> );\
> \
> CREATE UNIQUE INDEX uq_att_sessions_one_open_per_user\
> ON office_ops.att_day_sessions (company_id, user_id) WHERE (status = 'open');\
> CREATE INDEX idx_att_sessions_company_user_date ON office_ops.att_day_sessions (company_id, user_id, work_date DESC);\
> CREATE INDEX idx_att_sessions_auto_close ON office_ops.att_day_sessions (auto_close_at) WHERE (status = 'open');\
> CREATE INDEX idx_att_sessions_geo_purge ON office_ops.att_day_sessions (raw_geo_purge_at) WHERE (raw_geo_ciphertext IS NOT NULL);\
> \
> -- 22. \[AUX\] att_day_pauses (Art. 108 unpaid meal vs Art. 109 paid special breaks)\
> CREATE TABLE office_ops.att_day_pauses (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> session_id uuid NOT NULL REFERENCES office_ops.att_day_sessions(id) ON DELETE CASCADE,\
> pause_kind text NOT NULL DEFAULT 'unpaid_meal_108' CHECK (pause_kind IN ('unpaid_meal_108', 'paid_special_109')),\
> started_at timestamptz NOT NULL,\
> ended_at timestamptz NULL,\
> duration_minutes integer NULL CHECK (duration_minutes IS NULL OR duration_minutes \>= 0),\
> created_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT chk_att_pause_bounds CHECK (ended_at IS NULL OR ended_at \>= started_at)\
> );\
> \
> CREATE UNIQUE INDEX uq_att_pauses_one_open_per_session\
> ON office_ops.att_day_pauses (session_id) WHERE (ended_at IS NULL);\
> CREATE INDEX idx_att_pauses_company_session ON office_ops.att_day_pauses (company_id, session_id);\
> \
> -- 23. \[BASE\] att_correction_requests (72-hour grace window corrections)\
> CREATE TABLE office_ops.att_correction_requests (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> session_id uuid NOT NULL REFERENCES office_ops.att_day_sessions(id) ON DELETE CASCADE,\
> user_id uuid NOT NULL,\
> status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'approved', 'rejected', 'cancelled')),\
> requested_started_at timestamptz NOT NULL,\
> requested_stopped_at timestamptz NOT NULL,\
> requested_pauses_jsonb jsonb NOT NULL DEFAULT '\[\]'::jsonb,\
> reason text NOT NULL,\
> within_grace_window boolean NOT NULL DEFAULT true,\
> reviewed_by_user_id uuid NULL,\
> reviewed_at timestamptz NULL,\
> review_comment varchar(500) NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT chk_att_corr_bounds CHECK (requested_stopped_at \> requested_started_at)\
> );\
> \
> CREATE INDEX idx_att_corr_company_status ON office_ops.att_correction_requests (company_id, status, created_at DESC);\
> CREATE INDEX idx_att_corr_company_user ON office_ops.att_correction_requests (company_id, user_id, session_id);\
> \
> -- 24. \[BASE\] att_absences (Safety Invariant \#47 PG EXCLUDE USING gist + Art. 124/125 lineage)\
> CREATE TABLE office_ops.att_absences (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> user_id uuid NOT NULL,\
> kind text NOT NULL CHECK (kind IN (\
> 'vacation', -- ОТ (09)\
> 'additional_vacation', -- ОД (10)\
> 'sick_leave', -- Б (19)\
> 'day_off', -- НВ (28) / ОВ (27)\
> 'unpaid_leave', -- ДО (16)\
> 'business_trip', -- К (06)\
> 'truancy' -- ПР (24) — requires formal document_ref\
> )),\
> t13_code_override varchar(4) NULL,\
> granularity text NOT NULL DEFAULT 'full_day' CHECK (granularity IN ('full_day', 'partial_day')),\
> period daterange NOT NULL, -- finite half-open \[start, end_excl)\
> partial_minutes smallint NULL CHECK (partial_minutes IS NULL OR partial_minutes BETWEEN 15 AND 720),\
> status text NOT NULL DEFAULT 'requested' CHECK (status IN (\
> 'requested', 'approved', 'rejected', 'cancelled', 'superseded'\
> )),\
> sick_leave_reason text NULL CHECK (sick_leave_reason IS NULL OR sick_leave_reason IN ('own_illness', 'child_care', 'maternity', 'other')),\
> parent_absence_id uuid NULL REFERENCES office_ops.att_absences(id) ON DELETE SET NULL,\
> restored_days_credit smallint NOT NULL DEFAULT 0 CHECK (restored_days_credit \>= 0),\
> comp_dayoff_expires_at date NULL, -- Art. 153 TK RF (12 months since 01.03.2025)\
> document_ref varchar(255) NULL,\
> reason text NULL,\
> approved_by_user_id uuid NULL,\
> approved_at timestamptz NULL,\
> superseded_reason varchar(64) NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT chk_att_absences_period_valid CHECK (\
> NOT isempty(period)\
> AND lower_inc(period)\
> AND NOT upper_inc(period)\
> AND NOT lower_inf(period)\
> AND NOT upper_inf(period)\
> ),\
> CONSTRAINT chk_att_absences_partial CHECK (\
> (granularity = 'full_day' AND partial_minutes IS NULL) OR\
> (granularity = 'partial_day' AND partial_minutes IS NOT NULL AND (upper(period) - lower(period) = 1))\
> ),\
> CONSTRAINT chk_att_absences_truancy_doc\
> CHECK (kind \<\> 'truancy' OR document_ref IS NOT NULL),\
> CONSTRAINT excl_att_absences_no_overlap\
> EXCLUDE USING gist (user_id WITH =, period WITH &&)\
> WHERE (status = 'approved')\
> );\
> \
> CREATE INDEX idx_att_absences_company_user ON office_ops.att_absences (company_id, user_id, status);\
> CREATE INDEX idx_att_absences_company_period ON office_ops.att_absences USING gist (company_id, period)\
> WHERE (status = 'approved');\
> \
> -- 25. \[BASE\] att_timesheet_daily (Strictly derived from confirmed sessions & approved absences — \#49)\
> CREATE TABLE office_ops.att_timesheet_daily (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> user_id uuid NOT NULL,\
> work_date date NOT NULL,\
> revision_no smallint NOT NULL DEFAULT 1 CHECK (revision_no \>= 1),\
> primary_t13_code varchar(12) NOT NULL,\
> planned_norm_minutes smallint NOT NULL DEFAULT 0 CHECK (planned_norm_minutes \>= 0),\
> worked_minutes integer NOT NULL DEFAULT 0 CHECK (worked_minutes \>= 0 AND worked_minutes \<= 1440),\
> day_minutes integer NOT NULL DEFAULT 0 CHECK (day_minutes \>= 0),\
> night_minutes integer NOT NULL DEFAULT 0 CHECK (night_minutes \>= 0),\
> holiday_day_minutes integer NOT NULL DEFAULT 0 CHECK (holiday_day_minutes \>= 0),\
> holiday_night_minutes integer NOT NULL DEFAULT 0 CHECK (holiday_night_minutes \>= 0),\
> overtime_150_minutes integer NOT NULL DEFAULT 0 CHECK (overtime_150_minutes \>= 0),\
> overtime_200_minutes integer NOT NULL DEFAULT 0 CHECK (overtime_200_minutes \>= 0),\
> source_session_ids uuid\[\] NOT NULL DEFAULT ARRAY\[\]::uuid\[\],\
> source_absence_id uuid NULL REFERENCES office_ops.att_absences(id) ON DELETE SET NULL,\
> calculated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT uq_att_timesheet_daily_rev UNIQUE (company_id, user_id, work_date, revision_no),\
> CONSTRAINT chk_att_ts_no_double_count CHECK (\
> worked_minutes = day_minutes + night_minutes + holiday_day_minutes + holiday_night_minutes\
> AND (overtime_150_minutes + overtime_200_minutes) \<= (day_minutes + night_minutes)\
> )\
> );\
> \
> CREATE INDEX idx_att_ts_daily_company_month ON office_ops.att_timesheet_daily (company_id, work_date, revision_no);\
> \
> -- 26. \[AUX\] att_timesheet_daily_codes (Granular T-13 code cells)\
> CREATE TABLE office_ops.att_timesheet_daily_codes (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> timesheet_daily_id uuid NOT NULL REFERENCES office_ops.att_timesheet_daily(id) ON DELETE CASCADE,\
> letter_code varchar(6) NOT NULL,\
> numeric_code char(2) NOT NULL,\
> minutes integer NOT NULL DEFAULT 0 CHECK (minutes \>= 0 AND minutes \<= 1440),\
> display_order smallint NOT NULL DEFAULT 1,\
> CONSTRAINT uq_att_ts_daily_code UNIQUE (timesheet_daily_id, letter_code)\
> );\
> \
> CREATE INDEX idx_att_ts_codes_company_parent ON office_ops.att_timesheet_daily_codes (company_id, timesheet_daily_id);\
> \
> -- 27. \[AUX\] att_timesheet_locks (Monthly freeze, correcting revisions & Vaulter Legal Hold)\
> CREATE TABLE office_ops.att_timesheet_locks (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> department_id uuid NULL, -- NULL = whole company\
> period_ym char(7) NOT NULL CHECK (period_ym ~ '^\[0-9\]{4}-(0\[1-9\]\|1\[0-2\])\$'),\
> revision_no smallint NOT NULL DEFAULT 1 CHECK (revision_no \>= 1),\
> is_correcting boolean NOT NULL DEFAULT false,\
> status text NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'locked', 'superseded')),\
> retention_policy text NOT NULL DEFAULT 'standard_5y' CHECK (retention_policy IN ('standard_5y', 'hazardous_50y')),\
> retention_until date NULL, -- Jan 1 of next year + 5y or + 50y (Rosarkhiv \#236)\
> snapshot_hash varchar(96) NULL, -- jcs-sha256-v1:...\
> vaulter_ref varchar(255) NULL, -- vaulter:{nodeId}:{revisionId}:{blobRef}\
> locked_by_user_id uuid NULL,\
> locked_at timestamptz NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT chk_att_ts_lock_meta CHECK (\
> status \<\> 'locked' OR (locked_by_user_id IS NOT NULL AND locked_at IS NOT NULL AND snapshot_hash IS NOT NULL)\
> )\
> );\
> \
> CREATE UNIQUE INDEX uq_att_ts_locks_scope_rev\
> ON office_ops.att_timesheet_locks (\
> company_id,\
> COALESCE(department_id, '00000000-0000-0000-0000-000000000000'::uuid),\
> period_ym,\
> revision_no\
> );\
> \
> -- 28. \[AUX\] att_payroll_export_batches (Immutable export boundary to AiFina & 1C:ZUP 3.1)\
> CREATE TABLE office_ops.att_payroll_export_batches (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> timesheet_lock_id uuid NOT NULL REFERENCES office_ops.att_timesheet_locks(id) ON DELETE RESTRICT,\
> target_system text NOT NULL CHECK (target_system IN ('aifina', '1c_zup_enterprisedata', '1c_zup_xlsx')),\
> schema_version varchar(48) NOT NULL DEFAULT 'flexcrm.payroll.timesheet.v1',\
> payload_hash varchar(96) NOT NULL, -- jcs-sha256-v1:...\
> employees_count integer NOT NULL CHECK (employees_count \>= 0),\
> vaulter_artifact_ref varchar(255) NULL,\
> status text NOT NULL DEFAULT 'ready' CHECK (status IN ('ready', 'dispatched', 'acknowledged', 'failed')),\
> exported_by_user_id uuid NOT NULL,\
> exported_at timestamptz NOT NULL DEFAULT now(),\
> acknowledged_at timestamptz NULL\
> );\
> \
> CREATE INDEX idx_att_payroll_batches_company_lock ON office_ops.att_payroll_export_batches (company_id, timesheet_lock_id, exported_at DESC);\
> \
> -- 29. \[AUX\] att_overtime_ytd_ledger (144-FZ 120h / up to 240h calendar-year cumulative tracker)\
> CREATE TABLE office_ops.att_overtime_ytd_ledger (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> user_id uuid NOT NULL,\
> calendar_year smallint NOT NULL CHECK (calendar_year BETWEEN 2020 AND 2100),\
> annual_cap_minutes integer NOT NULL DEFAULT 7200 CHECK (annual_cap_minutes BETWEEN 7200 AND 14400),\
> ytd_overtime_150_minutes integer NOT NULL DEFAULT 0 CHECK (ytd_overtime_150_minutes \>= 0),\
> ytd_overtime_200_minutes integer NOT NULL DEFAULT 0 CHECK (ytd_overtime_200_minutes \>= 0),\
> ytd_overtime_total_minutes integer GENERATED ALWAYS AS (ytd_overtime_150_minutes + ytd_overtime_200_minutes) STORED,\
> medical_exam_day_entitled boolean GENERATED ALWAYS AS ((ytd_overtime_150_minutes + ytd_overtime_200_minutes) \> 7200) STORED,\
> consent_over_120h_ref varchar(255) NULL,\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT uq_att_ot_ytd_user_year UNIQUE (company_id, user_id, calendar_year)\
> );\
> \
> -- 30. \[AUX\] att_task_timelog_summaries (Read-only projection from tsk.timelog.added; ZERO effect on T-13)\
> CREATE TABLE office_ops.att_task_timelog_summaries (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> user_id uuid NOT NULL,\
> log_date date NOT NULL,\
> total_task_minutes integer NOT NULL DEFAULT 0 CHECK (total_task_minutes \>= 0),\
> entries_count integer NOT NULL DEFAULT 0 CHECK (entries_count \>= 0),\
> breakdown_jsonb jsonb NOT NULL DEFAULT '\[\]'::jsonb,\
> last_event_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT uq_att_task_summary_user_date UNIQUE (company_id, user_id, log_date)\
> );\
> \
> -- 31. \[AUX\] att_tenant_compliance_settings (Safety Invariants \#45, \#46, 152-FZ, 144-FZ)\
> CREATE TABLE office_ops.att_tenant_compliance_settings (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> geo_ip_control_enabled boolean NOT NULL DEFAULT false,\
> collective_agreement_240h_enabled boolean NOT NULL DEFAULT false,\
> lna_policy_version varchar(48) NULL,\
> lna_document_ref varchar(255) NULL, -- vaulter:...\
> lna_disclaimer_accepted_by uuid NULL,\
> lna_disclaimer_accepted_at timestamptz NULL,\
> rkn_notification_confirmed_at timestamptz NULL,\
> geo_retention_hours smallint NOT NULL DEFAULT 24 CHECK (geo_retention_hours BETWEEN 1 AND 72),\
> office_geofences_jsonb jsonb NOT NULL DEFAULT '\[\]'::jsonb, -- \[{name, lat_microdeg:int, lon_microdeg:int, radius_m:int}\]\
> allowed_ip_cidrs cidr\[\] NOT NULL DEFAULT ARRAY\[\]::cidr\[\],\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT uq_att_compliance_company UNIQUE (company_id),\
> CONSTRAINT chk_att_compliance_lna_required CHECK (\
> geo_ip_control_enabled = false OR (\
> lna_policy_version IS NOT NULL AND\
> lna_document_ref IS NOT NULL AND\
> lna_disclaimer_accepted_by IS NOT NULL AND\
> lna_disclaimer_accepted_at IS NOT NULL AND\
> rkn_notification_confirmed_at IS NOT NULL\
> )\
> )\
> );\
> \
> -- 32. \[AUX\] att_employee_lna_acks (156-FZ separate employee acknowledgement)\
> CREATE TABLE office_ops.att_employee_lna_acks (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL,\
> company_id uuid NOT NULL,\
> user_id uuid NOT NULL,\
> lna_policy_version varchar(48) NOT NULL,\
> lna_document_sha256 char(64) NOT NULL,\
> employee_ack_at timestamptz NOT NULL DEFAULT now(),\
> ack_ip_masked inet NULL,\
> revoked_at timestamptz NULL,\
> CONSTRAINT uq_att_lna_ack_user_ver UNIQUE (company_id, user_id, lna_policy_version)\
> );\
> \
> -- ============================================================================\
> -- GRANTS & ENABLE + FORCE ROW LEVEL SECURITY (InitPlan policies on ALL 32 tables)\
> -- ============================================================================\
> \
> GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA office_ops TO crm_core_runtime;\
> \
> -- Strict company-scoped tables: 30 tables (16 Calendar + 14 Attendance)\
> DO \$\$\
> DECLARE\
> tbl text;\
> strict_tables text\[\] := ARRAY\[\
> 'cal_calendars',\
> 'cal_calendar_shares',\
> 'cal_events',\
> 'cal_event_overrides',\
> 'cal_event_instances',\
> 'cal_attendees',\
> 'cal_reminders',\
> 'cal_resources',\
> 'cal_resource_bookings',\
> 'cal_sync_connections',\
> 'cal_sync_event_map',\
> 'cal_booking_types',\
> 'cal_calendar_changes',\
> 'cal_sync_outbound_intents',\
> 'cal_booking_consents',\
> 'cal_booking_holds',\
> 'att_work_schedules',\
> 'att_schedule_assignments',\
> 'att_day_sessions',\
> 'att_day_pauses',\
> 'att_correction_requests',\
> 'att_absences',\
> 'att_timesheet_daily',\
> 'att_timesheet_daily_codes',\
> 'att_timesheet_locks',\
> 'att_payroll_export_batches',\
> 'att_overtime_ytd_ledger',\
> 'att_task_timelog_summaries',\
> 'att_tenant_compliance_settings',\
> 'att_employee_lna_acks'\
> \];\
> BEGIN\
> FOREACH tbl IN ARRAY strict_tables LOOP\
> EXECUTE format('ALTER TABLE office_ops.%I ENABLE ROW LEVEL SECURITY;', tbl);\
> EXECUTE format('ALTER TABLE office_ops.%I FORCE ROW LEVEL SECURITY;', tbl);\
> EXECUTE format($`p`$\
> CREATE POLICY p_tenant_company_isolation ON office_ops.%I\
> AS PERMISSIVE FOR ALL TO crm_core_runtime\
> USING (\
> account_id = (SELECT office_ops.rls_account_id())\
> AND company_id = ANY((SELECT office_ops.rls_allowed_company_ids()))\
> )\
> WITH CHECK (\
> account_id = (SELECT office_ops.rls_account_id())\
> AND company_id = ANY((SELECT office_ops.rls_allowed_company_ids()))\
> );\
> $`p`$, tbl);\
> END LOOP;\
> END\
> \$\$;\
> \
> -- Hybrid baseline + company-override calendar tables: 2 tables\
> DO \$\$\
> DECLARE\
> tbl text;\
> hybrid_tables text\[\] := ARRAY\[\
> 'att_production_calendar_years',\
> 'att_production_calendar_days'\
> \];\
> BEGIN\
> FOREACH tbl IN ARRAY hybrid_tables LOOP\
> EXECUTE format('ALTER TABLE office_ops.%I ENABLE ROW LEVEL SECURITY;', tbl);\
> EXECUTE format('ALTER TABLE office_ops.%I FORCE ROW LEVEL SECURITY;', tbl);\
> EXECUTE format($`p`$\
> CREATE POLICY p_prod_cal_select ON office_ops.%I\
> AS PERMISSIVE FOR SELECT TO crm_core_runtime\
> USING (\
> account_id = (SELECT office_ops.rls_account_id())\
> AND (company_id IS NULL OR company_id = ANY((SELECT office_ops.rls_allowed_company_ids())))\
> );\
> $`p`$, tbl);\
> EXECUTE format($`p`$\
> CREATE POLICY p_prod_cal_modify ON office_ops.%I\
> AS PERMISSIVE FOR ALL TO crm_core_runtime\
> USING (\
> account_id = (SELECT office_ops.rls_account_id())\
> AND company_id = ANY((SELECT office_ops.rls_allowed_company_ids()))\
> )\
> WITH CHECK (\
> account_id = (SELECT office_ops.rls_account_id())\
> AND company_id = ANY((SELECT office_ops.rls_allowed_company_ids()))\
> );\
> $`p`$, tbl);\
> END LOOP;\
> END\
> \$\$;

## 5. Архитектурные диаграммы (Mermaid)

### 5.1 ER-диаграмма схемы office_ops и смежных доменов

> Фрагмент кода
>
> erDiagram\
> org_companies \|\|--o{ cal_calendars : "L2 RLS scope"\
> org_companies \|\|--o{ att_work_schedules : "L2 RLS scope"\
> org_users \|\|--o{ cal_calendars : "owns personal"\
> sck_groups \|\|--o\| cal_calendars : "group calendar"\
> \
> cal_calendars \|\|--o{ cal_calendar_shares : "ACL grants"\
> cal_calendars \|\|--o{ cal_events : "contains masters"\
> cal_calendars \|\|--o{ cal_event_instances : "materialized 12m"\
> cal_calendars \|\|--o{ cal_calendar_changes : "RFC 6578 log"\
> cal_calendars \|\|--o\| cal_resources : "resource calendar"\
> cal_calendars \|\|--o{ cal_sync_connections : "external sync"\
> \
> cal_events \|\|--o{ cal_event_overrides : "RECURRENCE-ID"\
> cal_events \|\|--o{ cal_event_instances : "expands into"\
> cal_events \|\|--o{ cal_attendees : "invites"\
> cal_events \|\|--o{ cal_reminders : "schedules"\
> cal_events \|\|--o\| crm_activities : "MeetingPairService 1 to 1"\
> cal_events \|\|--o{ cal_resource_bookings : "reserves"\
> \
> cal_resources \|\|--o{ cal_resource_bookings : "GIST no-overlap"\
> cal_booking_types \|\|--o{ cal_booking_holds : "2-phase RR hold"\
> cal_booking_types \|\|--o{ cal_booking_consents : "156-FZ guest consent"\
> cal_booking_holds \|o--o\| cal_booking_consents : "references consent"\
> cal_booking_holds \|o--o\| cal_resource_bookings : "holds room"\
> \
> cal_sync_connections \|\|--o{ cal_sync_event_map : "idempotent UID map"\
> cal_sync_connections \|\|--o{ cal_sync_outbound_intents : "Zero-IO-TX push"\
> \
> cal_reminders }o--\|\| tasks_sys_wakeups : "WakeupDriver"\
> cal_resource_bookings }o--o\| tasks_sys_wakeups : "held_until sweep"\
> \
> att_production_calendar_years \|\|--o{ att_production_calendar_days : "holidays and transfers"\
> att_work_schedules \|\|--o{ att_schedule_assignments : "assigned to user or dept"\
> org_departments \|\|--o{ att_schedule_assignments : "ltree inheritance"\
> att_work_schedules \|\|--o{ att_day_sessions : "governs shift"\
> \
> org_users \|\|--o{ att_day_sessions : "FSM work day"\
> att_day_sessions \|\|--o{ att_day_pauses : "Art 108 and 109 breaks"\
> att_day_sessions \|\|--o{ att_correction_requests : "72h grace"\
> att_day_sessions }o--\|\| tasks_sys_wakeups : "16h auto_close"\
> \
> org_users \|\|--o{ att_absences : "GIST no-overlap"\
> org_users \|\|--o{ att_timesheet_daily : "confirmed only"\
> att_timesheet_daily \|\|--o{ att_timesheet_daily_codes : "T-13 cells"\
> att_timesheet_locks }o--\|\| files_vaulter_nodes : "T-13 Legal Hold 5y or 50y"\
> att_timesheet_locks \|\|--o{ att_payroll_export_batches : "AiFina and 1C export"\
> org_users \|\|--o{ att_overtime_ytd_ledger : "144-FZ 120h to 240h"\
> org_users \|\|--o{ att_task_timelog_summaries : "RO tsk timelog added"\
> tsk_time_logs \|\|--o{ att_task_timelog_summaries : "event projection only"\
> org_companies \|\|--o\| att_tenant_compliance_settings : "opt-in LNA"\
> org_users \|\|--o{ att_employee_lna_acks : "156-FZ ack"\
> \
> cal_events {\
> uuid id PK\
> uuid company_id\
> varchar ical_uid\
> text rrule\
> varchar timezone\
> uuid paired_crm_activity_id FK\
> }\
> cal_resource_bookings {\
> uuid id PK\
> uuid resource_id FK\
> tstzrange slot\
> text status\
> timestamptz held_until\
> }\
> att_day_sessions {\
> uuid id PK\
> uuid user_id\
> date work_date\
> text status\
> boolean is_paused\
> timestamptz auto_close_at\
> }\
> att_absences {\
> uuid id PK\
> uuid user_id\
> text kind\
> daterange period\
> text status\
> }\
> att_timesheet_daily {\
> uuid id PK\
> uuid user_id\
> date work_date\
> varchar primary_t13_code\
> int worked_minutes\
> }

### 5.2 FSM-диаграммы (att_day_sessions и cal_resource_bookings)

#### Конечный автомат рабочего дня (att_day_sessions, мутация строго через StateMachine::fire)

> Фрагмент кода
>
> stateDiagram-v2\
> \[\*\] --\> open : "start (schedule 16h WakeupDriver)"\
> \
> state open {\
> \[\*\] --\> working\
> working --\> paused : "pause (insert att_day_pauses)"\
> paused --\> working : "resume (close att_day_pauses)"\
> }\
> \
> open --\> pending_confirmation : "stop OR start_only planned_stop (grace +72h)"\
> open --\> auto_closed : "WakeupDriver at start + 16h (excluded from T-13)"\
> \
> auto_closed --\> confirmed : "confirm OR approved correction (att.day_session.confirm)"\
> auto_closed --\> rejected : "reject (att.day_session.confirm)"\
> \
> pending_confirmation --\> confirmed : "confirm (att.day_session.confirm, recalc T-13)"\
> pending_confirmation --\> rejected : "reject (att.day_session.confirm)"\
> \
> confirmed --\> rejected : "reject OR retro absence override (open month only)"\
> rejected --\> confirmed : "approved correction (open month only)"\
> confirmed --\> confirmed : "approved correction (open month only, recalc T-13)"\
> \
> confirmed --\> \[\*\] : "att_timesheet_locks locked (immutable, revisions only)"

#### Конечный автомат бронирования ресурса (cal_resource_bookings)

> Фрагмент кода
>
> stateDiagram-v2\
> \[\*\] --\> held : "hold slot (GIST guard, held_until = now + TTL)"\
> \[\*\] --\> confirmed : "direct book (GIST guard, 0 overlap)"\
> \
> held --\> confirmed : "confirm before held_until (cancel expiry wakeup)"\
> held --\> expired : "WakeupDriver at held_until OR self-heal on conflict"\
> held --\> cancelled : "client abort hold"\
> \
> confirmed --\> cancelled : "cancel event or release room (cal.resource.booking_released)"\
> confirmed --\> released : "event shortened, moved, or completed early"\
> \
> expired --\> \[\*\]\
> cancelled --\> \[\*\]\
> released --\> \[\*\]

### 5.3 Sequence-диаграммы (MeetingPairService и двусторонний CalDAV sync без I/O в TX)

#### Атомарная синхронизация пары cal_event ↔ crm_activity (MeetingPairService)

> Фрагмент кода
>
> sequenceDiagram\
> autonumber\
> participant Caller as "Calendar UI / CRM Deal UI"\
> participant Guard as "AzGuard + Tariffler"\
> participant Pair as "MeetingPairService"\
> participant PG as "PostgreSQL 19 (office_ops + crm)"\
> participant Outbox as "Outbox + WakeupDriver"\
> \
> Caller-\>\>Guard: "UpdateMeetingCommand (active_role_id, Idempotency-Key)"\
> Guard--\>\>Pair: "Authorized (company_id matched)"\
> \
> Pair-\>\>PG: "BEGIN; SET LOCAL flexcrm.\* (TenantSqlTransaction)"\
> Pair-\>\>PG: "SELECT pg_try_advisory_xact_lock(9010, sha256_pair_key)"\
> alt "Lock busy (parallel edit from Deal and Calendar)"\
> PG--\>\>Pair: "false"\
> Pair-\>\>PG: "ROLLBACK"\
> Pair--\>\>Caller: "409 Conflict (command_in_progress, RFC 9457)"\
> else "Lock acquired"\
> PG--\>\>Pair: "true"\
> Note over Pair,PG: "Strict global lock order: cal_events BEFORE crm_activities"\
> Pair-\>\>PG: "SELECT ... FROM office_ops.cal_events FOR UPDATE"\
> Pair-\>\>PG: "SELECT ... FROM crm.crm_activities FOR UPDATE"\
> Pair-\>\>PG: "UPDATE cal_events + rebuild cal_event_instances"\
> Pair-\>\>PG: "UPDATE crm_activities (type='meeting', dates, attendees)"\
> Pair-\>\>PG: "INSERT crm_timeline + crm_timeline_targets (TimelineWriter sync)"\
> Pair-\>\>PG: "UPSERT cal_sync_outbound_intents (status='pending') + Outbox event"\
> Pair-\>\>PG: "COMMIT (0 network/file I/O inside TX)"\
> PG--\>\>Outbox: "Dispatch cal.event.updated + Wakeup Push"\
> Pair--\>\>Caller: "200 OK (updated pair + new etag)"\
> end

#### Двусторонняя синхронизация CalDAV (RFC 6578) с нулевым I/O в транзакции

> Фрагмент кода
>
> sequenceDiagram\
> autonumber\
> participant Wk as "WakeupDriver Worker"\
> participant PG as "PostgreSQL 19 (office_ops)"\
> participant Sec as "Sodium AEAD Vault"\
> participant DAV as "External CalDAV Server"\
> \
> Note over Wk,DAV: "STAGE 1: PULL (Outside PG TX)"\
> Wk-\>\>PG: "Short READ cal_sync_connections (cursor, encrypted creds)"\
> Wk-\>\>Sec: "Decrypt XChaCha20-Poly1305 (AAD = account\|conn\|key_ver)"\
> Wk-\>\>DAV: "REPORT DAV:sync-collection (sync-token)"\
> alt "403 or 410 sync-token expired"\
> Wk-\>\>DAV: "PROPFIND + calendar-multiget full ETag scan"\
> else "207 Multi-Status delta URLs + new sync-token"\
> Wk-\>\>DAV: "REPORT CALDAV:calendar-multiget (changed hrefs)"\
> end\
> DAV--\>\>Wk: "VEVENT raw_ical + external_etag"\
> \
> Note over Wk,PG: "STAGE 2: LOCAL RECONCILE (Inside PG TX, 0 network I/O)"\
> Wk-\>\>PG: "BEGIN; SET LOCAL flexcrm.\*; pg_try_advisory_xact_lock(9020, conn_key)"\
> Wk-\>\>PG: "Compute JCS hash (jcs-sha256-v1:) for each item"\
> alt "incoming_hash == map.last_synced_hash OR etag == last_pushed_etag"\
> Note over Wk,PG: "ECHO SUPPRESSED: skip cal_events write and outbound intent"\
> Wk-\>\>PG: "UPDATE cal_sync_event_map SET external_etag, last_synced_at"\
> else "Real external change"\
> Wk-\>\>PG: "UPSERT cal_sync_event_map ON CONFLICT (connection_id, external_uid)"\
> Wk-\>\>PG: "3-way field merge + UPDATE cal_events (sync_origin='inbound_caldav')"\
> Wk-\>\>PG: "Rebuild cal_event_instances + save raw_ical + new sync_cursor"\
> end\
> Wk-\>\>PG: "COMMIT (emit cal.sync.completed)"\
> \
> Note over Wk,DAV: "STAGE 3: OUTBOUND PUSH (Outside PG TX)"\
> Wk-\>\>PG: "Short TX: claim cal_sync_outbound_intents FOR UPDATE SKIP LOCKED -\> in_flight"\
> Wk-\>\>DAV: "PUT /{uid}.ics (If-Match: external_etag, patched verbatim VObject)"\
> alt "200 / 201 / 204 OK"\
> opt "No ETag header in 204"\
> Wk-\>\>DAV: "GET /{uid}.ics to fetch canonical ETag + raw_ical"\
> end\
> Wk-\>\>PG: "Short TX: save last_pushed_etag + last_synced_hash + status='completed'"\
> else "412 Precondition Failed"\
> Wk-\>\>PG: "Short TX: status='conflict_retry' + enqueue immediate Stage 1 Pull"\
> end

## 6. Матрица граничных случаев (24 кейса)

| **ID** | **Подсистема** | **Сценарий** | **Ожидаемое поведение** | **Защитный механизм (SQL / FSM / Wakeup / ACL)** |
|----|----|----|----|----|
| EC-01 | Calendar | **DST Spring-Forward GAP:** ежедневная серия 02:30 America/New_York проходит 08.03.2026 (02:00→03:00) с COUNT=3. | Экземпляр 08.03 пропускается и не расходует COUNT (генерация: 07.03, 09.03, 10.03 в 02:30 по стене); если DTSTART сам задан на 02:30 08.03 — сдвиг на 03:30 EDT с dst_adjusted=true<sup>66</sup>. | Двухфазный RecurrenceEngine (UTC-генерация + DateTimeZone::getTransitions() round-trip), \#11. |
| EC-02 | Calendar | **DST Fall-Back FOLD:** еженедельная серия 01:30 America/New_York (01.11.2026) или 02:30 Europe/Berlin (25.10.2026) попадает на повторяющийся час. | Выбирается первое вхождение (fold=0, до-переходное смещение: 01:30-04:00 EDT / 02:30+02:00 CEST)<sup>69</sup>; дефект PHP 8.1+ timelib \#120 исключён<sup>6</sup>. | Явное вычисление min(utc_pre, utc_post) через getTransitions(), \#11. |
| EC-03 | Calendar | **Обновление системной tzdata:** правительство отменяет/переносит DST за 2 месяца до перехода. | Прошлые cal_event_instances неизменны; для будущих событий изменённой зоны WakeupDriver пересчитывает dtstart_utc/ends_at из dtstart_local и обновляет tzdata_version<sup>75</sup>. | cal_events.tzdata_version + индекс idx_cal_events_tz_future + батч WakeupDriver. |
| EC-04 | Calendar | **RRULE Split this_and_following:** у серии COUNT=10 есть точечный перенос 8-го слота; пользователь меняет название с 5-го слота. | M1 обрезается UNTIL=\<4-й слот UTC\>; создаётся M2 с COUNT=6, новым ical_uid, общим series_root_id; 8-й override перепривязывается к M2.id с сохранением своего времени<sup>23</sup>. | Единая PG TX, FOR UPDATE на M1, overridden_fields merge. |
| EC-05 | Calendar | **RRULE DoS:** внешний клиент передаёт FREQ=SECONDLY;UNTIL=99991231T235959Z или невыполнимое BYMONTH=2;BYMONTHDAY=31. | Мгновенный отказ 422 до записи (допустимы только DAILY..YEARLY) или остановка по MAX_CANDIDATE_STEPS=5000<sup>8</sup>. | RRuleFirewallValidator + лимит шагов генератора. |
| EC-06 | Calendar | **Гонка бронирования переговорной (23P01):** два пользователя одновременно бронируют комнату R1 на \[10:00, 11:00). | Первая TX коммитится; вторая ловит SQLSTATE 23P01 и получает RFC 9457 409 (cal.resource.slot_conflict) без названия чужой встречи и без сырого DETAIL PG<sup>92</sup>. | excl_cal_resource_bookings_no_overlap (EXCLUDE USING gist), ResourceBookingConflictMapper, \#9. |
| EC-07 | Calendar | **Истёкший held при лаге WakeupDriver:** held_until истёк 5 с назад, воркер ещё не отработал; новый пользователь бронирует слот. | При коллизии с просроченным held транзакция переводит его held → expired через StateMachine::fire и успешно вставляет новую бронь. | Self-healing sweep в TX + WakeupDriver fallback. |
| EC-08 | Calendar | **Бронирование ресурса на recurring-серию в v1:** попытка привязать переговорную к еженедельной встрече. | Отказ 422 cal.resource.recurring_not_supported_v1; DDL сохраняет event_instance_id и booking_group_id для v2. | BookResourceCommandValidator, \#13. |
| EC-09 | Calendar | **Буфер afterEventBuffer за границей окна (Cal.com \#29532):** встреча 08:30–09:15 с буфером 30 мин; запрос слотов с 09:20. | Предвыборка \[09:20 - 120м, end + 120м\] находит 08:30–09:15, блокирует время до 09:45, слот 09:30 не предлагается<sup>33</sup>. | GiST по buffered_slot + единый сервис расчёта слотов и валидации. |
| EC-10 | Calendar | **Round-Robin + занятый Fixed Host (Cal.com \#29797):** RR-хосты свободны, обязательный fixed host занят весь день. | Возвращается \[\] (без ложных слотов)<sup>34</sup>. | Sweep-line пересечение Fixed_intersection ∩ RR_union. |
| EC-11 | Calendar | **Параллельная правка встречи из CRM-сделки и из Календаря (MeetingPairService):** два запроса одновременно обновляют пару. | Первый берёт pg_try_advisory_xact_lock(9010, pair_key) и лочит cal_events → crm_activities; второй немедленно получает 409 command_in_progress, 0 дедлоков 40P01. | pg_try_advisory_xact_lock (SHA-256) + фиксированный порядок FOR UPDATE. |
| EC-12 | Calendar | **CalDAV Echo-Loop:** FlexCRM пушит событие на внешний CalDAV, сервер переформатирует .ics и меняет ETag, Pull приносит объект обратно. | incoming_hash === map.last_synced_hash; запись в cal_events и повторный Push подавляются, дубли не создаются<sup>37</sup>. | cal_sync_event_map.last_synced_hash (jcs-sha256-v1:) + sync_origin. |
| EC-13 | Calendar | **Google \_R sub-series / MS Graph nextLink loop (v1.1):** обновление обрезанной подсерии Google или зацикленная пагинация Graph delta. | Google-адаптер шлёт строго PATCH с полным recurrence (никогда PUT)<sup>23</sup>; Graph-адаптер прерывает повтор ID между страницами и снижает maxpagesize<sup>36</sup>. | Provider-specific safeguards в Calendar\Infrastructure\Sync. |
| EC-14 | Calendar | **Возраст секрета cal_sync_connections \> 365 дней:** внешний пароль/токен не обновлялся год. | На 180-й день — rotation_status='soft_due' + уведомление; на 366-й день — 'overdue_alert' + CRITICAL запись в sys_audit_log. | Ежесуточная задача WakeupDriver (cal.sync.secret_rotation_audit), \#12. |
| EC-15 | Calendar / Attendance | **Переключение active_role_id (DeptManager → Employee):** открыта HITL-карточка att.approve_absence, пользователь меняет роль на «Сотрудник» и подтверждает. | ConfirmationGate повторно проверяет AzGuard с текущей active_role_id, ActiveRoleGrantCondition подавляет права неактивной роли → отказ 403. | ActiveRoleGrantCondition в REST и фазе 2 ConfirmationGate. |
| EC-16 | Attendance | **Ночная смена через полночь на границе праздника:** смена 22.02.2026 20:00 → 23.02.2026 08:00, обед ст. 108 01:00–02:00, спецперерыв ст. 109 23:30–23:45. | work_date = 2026-02-22; в att_timesheet_daily: 22.02 → Я/Н (120м + 120м = 240м), 23.02 → РВ/Н (120м + 300м = 420м), 0 двойного счёта<sup>81</sup>. | Интервальный сплиттер в целых минутах + chk_att_ts_no_double_count. |
| EC-17 | Attendance | **16-часовое автозакрытие и попадание в Т-13:** сотрудник не нажал «Стоп», WakeupDriver перевёл день в auto_closed. | Сессия остаётся auto_closed (grace +72 ч); ночной расчёт и Т-13 игнорируют её и ставят НН (30) до коррекции и confirm. | WakeupDriver (auto_close_at) + фильтр WHERE status = 'confirmed', \#44, \#49. |
| EC-18 | Attendance | **Больничный поверх утверждённого отпуска (ст. 124 + ст. 120 ТК РФ):** отпуск 08.06–22.06.2026 (включает 12.06), собственный больничный 11.06–15.06.2026. | Исходный отпуск → superseded; в одной TX вставляются \[08.06,11.06), \[11.06,16.06), \[16.06,27.06) (продление на 4 дня без 12.06)<sup>81</sup>. | SickLeaveOverVacationService + partial excl_att_absences_no_overlap, \#47, \#50. |
| EC-19 | Attendance | **Больничный по уходу за ребёнком во время отпуска:** sick_leave_reason = 'child_care' пересекается с vacation. | Отпуск **не** продлевается и **не** переносится (ч. 1 ст. 124 ТК РФ действует только при болезни самого работника<sup>145</sup>); дробление не выполняется. | Фильтр sick_leave_reason === 'own_illness' в SickLeaveOverVacationService. |
| EC-20 | Attendance | **Переход сверхурочных через 120-й час в году (144-ФЗ с 01.09.2026):** накоплено 7140 мин (119 ч), за смену ещё 180 мин (3 ч) авторизованной переработки. | 60 мин → overtime_150_minutes (×1.5), 120 мин (121–122-й ч) → overtime_200_minutes (×2.0), medical_exam_day_entitled = true<sup>12</sup>. | att_overtime_ytd_ledger + целочисленный аллокатор 144-ФЗ. |
| EC-21 | Attendance | **Предпраздничный день при part_time 0.1 ставки (ст. 95 ТК РФ):** дневная норма 48 мин в предпраздничный день 30.04.2026. | Сокращение на полные 60 мин с отсечкой снизу: planned_norm_minutes = max(0, 48 - 60) = 0; остаток 12 мин не переносится<sup>81</sup>. | max(0, pt_daily_min - 60) в NormCalculator. |
| EC-22 | Attendance | **Ретро-правка после закрытия месяца и экспорта Т-13:** запоздалый больничный за уже закрытый и сохранённый в Vaulter месяц. | Прямая мутация att_day_sessions / att_absences / att_timesheet_daily(rev=1) отклоняется 423 Locked; создаётся корректирующая ревизия revision_no = 2 (is_correcting = true), старый Т-13 в Vaulter неизменен под Legal Hold 5/50 лет. | att_timesheet_locks + иммутабельный Vaulter Legal Hold (402-ФЗ, Росархив № 236). |
| EC-23 | Attendance | **Попытка включить гео/IP без ЛНА или добавить surveillance:** админ шлёт geo_ip_control_enabled = true без lna_document_ref. | БД отклоняет UPDATE по chk_att_compliance_lna_required (23514 → 422); любые surveillance-механики отсутствуют в коде и блокируются CI-тестом. | CHECK в att_tenant_compliance_settings (#45) + CI-линтер (#46). |
| EC-24 | Calendar / Attendance | **Кросс-компанейская атака / тест L2 RLS:** запрос к office_ops.att_timesheet_daily компании B из транзакции с flexcrm.company_id = A (company_mode = 'single') под ролью crm_core_runtime. | SELECT возвращает 0 строк; INSERT/UPDATE с company_id = B падает с SQLSTATE 42501<sup>176</sup>. | ENABLE + FORCE ROW LEVEL SECURITY + NOBYPASSRLS на crm_core_runtime, \#48. |

## 7. Каталог boundary-free MCP-инструментов (MCP 2026-03-26, knowkit/mcp-bridge)

Все 14 инструментов соответствуют JSON Schema 2020-12 и инварианту **boundary-free**: поля tenantId, accountId, companyId, actorId и activeRoleId запрещены в inputSchema и инжектируются шлюзом apps/ai-gateway исключительно из верифицированного токена (схема прямо совместима как с целевым протоколом knowkit/mcp-bridge 2026-03-26, так и со stateless-расширениями спецификации MCP 2026-07-28<sup>178</sup>). Мутирующие инструменты исполняются через 2-фазный AgenTools ConfirmationGate (TTL 5 мин, JCS-дедупликация at1: 24 ч, повторная проверка целевого доменного права с актуальной active_role_id, 0 супер-прав ai.\*).

| **Инструмент (name)** | **Тип / Режим** | **Обязательные AzGuard permissions (active role)** | **Tariffler ключи** | **inputSchema (boundary-free параметры, 0 float)** | **Побочные эффекты и гарантии** |
|----|----|----|----|----|----|
| cal.get_free_busy | Read / Direct | Self-service (ACL \>= view_busy на каждый календарь) | calendar.max_freebusy_participants (\<=20) | { "participant_user_ids": \["uuid"\] (1..20), "starts_at": "iso8601-tz", "ends_at": "iso8601-tz" (\<=62d), "respect_work_schedules": bool, "respect_absences": bool } | Никогда не раскрывает названия/детали при view_busy; недоступные участники помечаются permission_denied. |
| cal.list_events | Read / Direct | Self-service (ACL \>= view_busy; детали только при \>= view) | — | { "calendar_ids": \["uuid"\]?, "starts_at": "iso8601-tz", "ends_at": "iso8601-tz" (\<=93d), "include_cancelled": bool?, "limit": int (1..200)? } | Читает cal_event_instances + ленивую проекцию \>12 мес.; для private событий скрывает детали даже при view. |
| cal.list_resources | Read / Direct | Self-service (в границах L2 RLS company_id) | calendar.resource_booking = true | { "kind": "meeting_room\|equipment\|vehicle"?, "available_from": "iso8601-tz"?, "available_to": "iso8601-tz"?, "min_capacity": int? } | Фильтрует доступные переговорные/активы без раскрытия чужих встреч. |
| cal.create_event | Mutate / HITL ConfirmationGate | edit на целевом calendar_id (+ crm.activity.create если задан crm_entity) | calendar.max_attendees_per_event (\<=50) | { "calendar_id": "uuid", "title": str(1..255), "starts_at_local": "YYYY-MM-DDTHH:MM:SS", "timezone": "IANA", "duration_minutes": int(5..1440), "rrule": str?, "attendees": \[{ "type": "user\|contact\|email", "id": "uuid"?, "email": str? }\]?, "location": str?, "crm_entity": { "type": str, "id": "uuid" }? } | При crm_entity идёт через MeetingPairService; RRuleFirewallValidator блокирует SECONDLY..HOURLY. |
| cal.update_event | Mutate / HITL ConfirmationGate | edit на calendar_id | calendar.max_attendees_per_event | { "event_id": "uuid", "scope": "this_only\|this_and_following\|all", "recurrence_id_utc": "iso8601-z"?, "patch": { "title"?: str, "starts_at_local"?: str, "duration_minutes"?: int, "location"?: str } } | Атомарный split/override; при парной CRM-встрече синхронизирует crm_activities + TimelineWriter. |
| cal.book_resource | Mutate / HITL ConfirmationGate | Self-service (или cal.resource.manage для чужого события) | calendar.resource_booking = true | { "resource_id": "uuid", "starts_at": "iso8601-tz", "ends_at": "iso8601-tz", "event_id": "uuid"?, "mode": "hold\|confirm" } | Защита PG GIST \#9; валидатор отклоняет recurring event_id (#13); 23P01 → RFC 9457 409 без утечек. |
| cal.respond_rsvp | Mutate / Direct (только собственный RSVP) | Self-service (actor в cal_attendees) | — | { "event_id": "uuid", "override_id": "uuid"?, "partstat": "accepted\|declined\|tentative", "comment": str(0..500)? } | Обновляет строго собственный partstat, не мутирует master-событие. |
| att.get_my_timesheet | Read / Direct | Self-service (principal.userId == target) | slot='app:attendance', att.timesheet_history_months | { "period_ym": "YYYY-MM", "include_task_summary": bool? } | Читает att_timesheet_daily + опционально read-only att_task_timelog_summaries; ограничивает глубину тарифом. |
| att.get_team_availability | Read / Direct | att.timesheet.view_others ИЛИ руководитель отдела (org_departments ltree) | slot='app:attendance' | { "department_id": "uuid"?, "user_ids": \["uuid"\] (1..50)?, "date_from": "YYYY-MM-DD", "date_to": "YYYY-MM-DD" (\<=31d) } | Возвращает агрегированные статусы (working \| on_leave \| sick \| business_trip \| off_schedule) без диагнозов и приватных комментариев. |
| att.request_absence | Mutate / HITL ConfirmationGate | Self-service (user_id = actor) | slot='app:attendance' | { "kind": "vacation\|additional_vacation\|sick_leave\|day_off\|unpaid_leave\|business_trip", "granularity": "full_day\|partial_day", "start_date": "YYYY-MM-DD", "end_date_inclusive": "YYYY-MM-DD", "partial_minutes": int(15..720)?, "sick_leave_reason": "own_illness\|child_care\|other"?, "reason": str(0..500)? } | Создаёт att_absences (status='requested'); преобразует end_date_inclusive в \[start, end+1d); 0 записей в att_day_sessions (#50). |
| att.request_correction | Mutate / HITL ConfirmationGate | Self-service (session.user_id == actor, в пределах 72 ч grace) | slot='app:attendance' | { "session_id": "uuid", "requested_started_at": "iso8601-tz", "requested_stopped_at": "iso8601-tz", "requested_pauses": \[{ "pause_kind": "unpaid_meal_108\|paid_special_109", "started_at": "iso8601-tz", "ended_at": "iso8601-tz" }\]?, "reason": str(5..500) } | Проверяет now() \<= grace_deadline_at и незаблокированность месяца (att_timesheet_locks). |
| att.confirm_day_session | Mutate / HITL ConfirmationGate | att.day_session.confirm (active role) | slot='app:attendance' | { "session_id": "uuid", "decision": "confirm\|reject", "rejection_reason": str(5..500)? } | Единственный мутатор — StateMachine::fire (#44); скрывается при переключении роли на Employee. |
| att.approve_absence | Mutate / HITL ConfirmationGate | att.absence.approve (active role) | slot='app:attendance' | { "absence_id": "uuid", "decision": "approve\|reject", "art124_resolution": "extend\|transfer"?, "comment": str(0..500)? } | Вызывает SickLeaveOverVacationService при ст. 124; защищён GIST \#47. |
| att.export_t13 | Mutate / HITL ConfirmationGate | att.timesheet.export (active role) | slot='app:attendance' | { "period_ym": "YYYY-MM", "department_id": "uuid"?, "lock_period": bool, "format": "xlsx\|pdf\|both" } | Замораживает снапшот, вне TX вызывает office-files.templates.render_from_snapshot, возвращает vaulter:... с Legal Hold 5/50 лет. |

## 8. Контракты REST v1, Wire RPC, WakeupDriver и Механические карточки Phase 09

### 8.1 Реестр кодов ошибок RFC 9457 (application/problem+json)

| **HTTP** | **type URI (https://flexcrm.local/problems/...)** | **code** | **Триггер и поведение клиента** |
|----|----|----|----|
| 409 | /calendar/resource-slot-conflict | cal.resource.slot_conflict | PG 23P01 на excl_cal_resource_bookings_no_overlap; 0 утечки чужой встречи. |
| 409 | /core/command-in-progress | command_in_progress | pg_try_advisory_xact_lock вернул false (гонка пары / sync / hold); повтор с backoff. |
| 409 | /attendance/absence-overlap | att.absence.overlap | PG 23P01 на excl_att_absences_no_overlap (#47); для ст. 124 UI предлагает art124_resolution. |
| 409 | /attendance/absence-session-conflict | att.absence.conflicts_with_session | Утверждение full_day отсутствия поверх open/confirmed смены без явного флага разрешения. |
| 422 | /calendar/recurring-resource-unsupported | cal.resource.recurring_not_supported_v1 | Бронирование ресурса на recurring-серию в v1 (#13). |
| 422 | /calendar/rrule-rejected | cal.rrule.dos_or_invalid | FREQ=SECONDLY/MINUTELY/HOURLY, COUNT+UNTIL, превышение шагов или невалидный IANA TZID. |
| 422 | /attendance/lna-required | att.compliance.lna_required | Включение гео/IP без ЛНА и подтверждения уведомления РКН (#45). |
| 422 | /attendance/grace-window-expired | att.correction.grace_expired | Self-service заявка на правку подана спустя \>72 ч (att.correction_grace_hours). |
| 423 | /attendance/timesheet-period-locked | att.timesheet.period_locked | Мутация дня/отсутствия в закрытом месяце att_timesheet_locks; требуется revision_no + 1. |
| 429 | /calendar/booking-rate-limited | cal.booking.rate_limited | Превышение лимитов публичного booking link; заголовок Retry-After<sup>83</sup>. |

### 8.2 Внутренние Wire RPC контракты (Zero-I/O-in-TX)

| **Wire RPC метод** | **Направление и TX-режим** | **Контракт запроса (Request)** | **Контракт ответа (Response)** |
|----|----|----|----|
| crm-core.calendar.create_crm_meeting_pair | Внутриклеточный (Crm ↔ Calendar), единая PG TX | { idempotency_key: "jcs-sha256-v1:...", calendar_id, organizer_user_id, crm_entity_type, crm_entity_id, title, dtstart_local, timezone, duration_seconds, rrule?, attendees\[\], resource_id? } | { cal_event_id, crm_activity_id, timeline_entry_id, resource_booking_id? } |
| crm-core.attendance.check_user_absence | Внутриклеточный read-only (Calendar/Tasks/Crm → Attendance) | { user_ids: uuid\[\], date_from: "YYYY-MM-DD", date_to: "YYYY-MM-DD" } | { absences: \[{ user_id, period_start, period_end_excl, kind, granularity, partial_minutes }\] } (только status='approved') |
| office-files.templates.render_from_snapshot | Межклеточный (crm-core → office-files), строго **вне** PG TX | { template_code: "ru_t13_okud_0301008_v1", output_formats: \["xlsx","pdf"\], idempotency_key: snapshot_hash, legal_hold: { enabled: true, policy: "standard_5y"\|"hazardous_50y", retention_until: "YYYY-MM-DD", basis: "402-FZ Art.29 / Rosarkhiv \#236 Art.402" }, snapshot: { org, period_ym, revision_no, is_correcting, rows: \[...\] } } | { vaulter_ref: "vaulter:{nodeId}:{revisionId}:{blobRef}", sha256, bytes_size } |

### 8.3 Реестр задач WakeupDriver (tasks.sys_wakeups, 0 per-module cron)

| **wakeup_kind** | **Расписание / триггер** | **dedupe_key шаблон** | **Действие воркера** |
|----|----|----|----|
| cal.reminder.fire | cal_reminders.next_fire_at | cal_rem:{reminder_id}:{instance_utc} | Эмитит cal.reminder.fired (Outbox → Reverb WS/email), вычисляет следующее вхождение серии и перепланирует wakeup. |
| cal.horizon.extend | materialized_until - 30 days | cal_hor:{event_id}:{target_ym} | Достраивает cal_event_instances на +365 дней батчем, обновляет materialized_until. |
| cal.resource_booking.expire_hold | cal_resource_bookings.held_until | cal_rhold:{booking_id} | StateMachine::fire(held → expired) + cal.resource.booking_released. |
| cal.booking_hold.expire | cal_booking_holds.held_until | cal_bhold:{hold_id} | Освобождает хост-слот RR и связанную бронь в cal_resource_bookings. |
| cal.sync.pull | Интервал коннектора / debounce бакет | cal_pull:{connection_id}:{bucket} | Стадия 1 (Pull) → Стадия 2 (PG TX diff/UPSERT) → перепланирование. |
| cal.sync.push | При вставке intent / backoff | cal_push:{connection_id} | Стадия 3 (Push If-Match) вне TX; при 412 ставит cal.sync.pull. |
| cal.sync.secret_rotation_audit | Ежесуточно (самоперепланируемый) | cal_sec_rot:{account_id}:{YYYY-MM-DD} | Контроль 180д soft / 365д hard alert (#12). |
| att.day.auto_close | started_at + INTERVAL '16 hours' | att_ac:{session_id} | StateMachine::fire(open → auto_closed) + att.day.auto_closed (#44, \#49). |
| att.day.planned_stop | Конец смены при control_mode='start_only' | att_ps:{session_id} | StateMachine::fire(open → pending_confirmation) + att.day.stopped. |
| att.timesheet.nightly_recalc | Ежесуточно 02:00 локали компании | att_ts:{company_id}:{YYYY-MM-DD} | Пересчёт att_timesheet_daily, att_timesheet_daily_codes и att_overtime_ytd_ledger (строго status='confirmed', \#49). |
| att.compliance.purge_raw_geo | att_day_sessions.raw_geo_purge_at | att_geo_purge:{session_id} | Зануляет raw_geo_ciphertext и raw_geo_nonce по TTL минимизации ПДн<sup>173</sup>. |

### 8.4 Механические карточки задач реализации Phase 09

| **Карточка** | **Слой Clean Architecture** | **Артефакты и приёмочные тесты (DoD)** | **Покрываемые инварианты** |
|----|----|----|----|
| **P09-01** | Infrastructure/Database | Миграции 32 таблиц office_ops, btree_gist, InitPlan RLS-функции, resolve_public_booking_token, ENABLE + FORCE RLS + интеграционные тесты под crm_core_runtime (EXPLAIN (ANALYZE, BUFFERS) подтверждает InitPlan + Index Scan и 42501 на кросс-компанейскую запись). | \#9, \#10, \#45, \#47, \#48 |
| **P09-02** | Calendar/Domain | RecurrenceEngine (обёртка rlanvin/php-rrule v3 + UTC-генерация + DateTimeZone::getTransitions() gap/fold resolver + RRuleFirewallValidator + this_only/this_and_following/all). Property-based тесты на DST переходах Europe/Berlin, America/New_York, Europe/Moscow 2026–2027. | \#11 |
| **P09-03** | Calendar/Application | FreeBusySweepLineService (\<=20, ACL view_busy \< view \< edit, расширение окна буферов ±120м, Fixed ∩ RR_union, read-only Attendance overlay) + BookingLinkService (256-бит token, Redis rate-limit, 2-фазный hold, cal_booking_consents 156-ФЗ). | \#9, \#13, Tariffler |
| **P09-04** | Calendar/Application | ResourceBookingService (GIST 23P01 → RFC 9457 409 без утечек, self-healing hold sweep, валидатор \#13, WakeupDriver) + MeetingPairService (pg_try_advisory_xact_lock SHA-256, порядок cal_events → crm_activities, синхронный TimelineWriter). | \#9, \#13, Zero-IO-TX |
| **P09-05** | Calendar/Infrastructure | sabre/dav 4.7+ Laravel bridge (/caldav/\*, /.well-known/caldav, FlexCrmCaldavBackend + SyncSupport RFC 6578 + CI под PHP 8.6) + 3-фазный CalDAV клиент (echo-loop JCS hash, 412 retry, XChaCha20-Poly1305 AEAD, 180/365д аудит) + интерфейс адаптера Google/MS Graph v1.1. | \#10, \#12, Zero-IO-TX |
| **P09-06** | Attendance/Domain | ProductionCalendarRepository (seed ПП РФ № 1466 за 2026 и № 1187 за 2027, 5/6-дневка, региональные праздники) + NormCalculator (Приказ 588н, fte_bps, ст. 95 -60м clamp, ст. 104 СУРВ). | 0 float |
| **P09-07** | Attendance/Application | DaySessionStateMachine (StateMachine::fire, att_day_pauses ст. 108/109, both_marks/start_only, 16 ч WakeupDriver auto-close, 72 ч grace att_correction_requests, opt-in geo/IP ЛНА \#45 + purge_raw_geo) + CI-тест \#46. | \#44, \#45, \#46, \#49 |
| **P09-08** | Attendance/Application | AbsenceService + SickLeaveOverVacationService (ст. 124+120 atomic split, ст. 125 отзыв, partial_day отгулы, коллизии с att_day_sessions без генерации сессий). | \#47, \#50 |
| **P09-09** | Attendance/Application | TimesheetCalculator (ночной сплит через полночь Я/Н, РВ/Н, 144-ФЗ 120ч/240ч cliff, строго confirmed), read-only подписчик tsk.timelog.added, ExportT13Service (Wire RPC → Vaulter Legal Hold 5/50 лет, att_timesheet_locks, att_payroll_export_batches для AiFina/1С:ЗУП). | \#49, 402-ФЗ |
| **P09-10** | Presentation/MCP | REST v1 контроллеры, регистрация 14 boundary-free MCP-инструментов (knowkit/mcp-bridge 2026-03-26, AgenTools ConfirmationGate), тесты ActiveRoleGrantCondition и 0-baseline Deptrac. | \#48, AzGuard, Tariffler |

#### Источники

1.  PostgreSQL 19: What's New, What Breaks and When to Upgrade, [<u>https://getvoroa.com/blog/postgresql-19-whats-new/</u>](https://getvoroa.com/blog/postgresql-19-whats-new/)

2.  Postgres Release Notes - All Versions - Bucardo, [<u>https://bucardo.org/postgres_all_versions.html</u>](https://bucardo.org/postgres_all_versions.html)

3.  PHP 8.6 Release Announcement, [<u>https://www.php.net/releases/8.6/en.php</u>](https://www.php.net/releases/8.6/en.php)

4.  PHP 8.6 Is Here: Six Features You Will Actually Use in Laravel, [<u>https://www.ignathedev.com/en/blog/php-8-6-new-features-laravel</u>](https://www.ignathedev.com/en/blog/php-8-6-new-features-laravel)

5.  Prevent Overlapping Date Ranges in PostgreSQL - Schemity, [<u>https://schemity.com/blog/postgres-prevent-overlapping-date-ranges-exclude-vs-without-overlaps/</u>](https://schemity.com/blog/postgres-prevent-overlapping-date-ranges-exclude-vs-without-overlaps/)

6.  Daylight Savings Time issue with PHP 8.1 \#120 - GitHub, [<u>https://github.com/rlanvin/php-rrule/issues/120</u>](https://github.com/rlanvin/php-rrule/issues/120)

7.  Support for floating/local time · Issue \#75 · rlanvin/php-rrule - GitHub, [<u>https://github.com/rlanvin/php-rrule/issues/75</u>](https://github.com/rlanvin/php-rrule/issues/75)

8.  RRule · rlanvin/php-rrule Wiki - GitHub, [<u>https://github.com/rlanvin/php-rrule/wiki/RRule</u>](https://github.com/rlanvin/php-rrule/wiki/RRule)

9.  Изменение годового лимита и правил оплаты сверхурочной, [<u>https://www.vedomosti.ru/press_releases/2026/09/21/izmenenie-godovogo-limita-i-pravil-oplati-sverhurochnoi-raboti</u>](https://www.vedomosti.ru/press_releases/2026/09/21/izmenenie-godovogo-limita-i-pravil-oplati-sverhurochnoi-raboti)

10. Оплата сверхурочной работы по новым правилам - Такском, [<u>https://taxcom.ru/baza-znaniy/otchetnost/stati/oplata-sverkhurochnykh-po-novym-pravilam/</u>](https://taxcom.ru/baza-znaniy/otchetnost/stati/oplata-sverkhurochnykh-po-novym-pravilam/)

11. ТК РФ Статья 99. Сверхурочная работа \\ КонсультантПлюс, [<u>https://www.consultant.ru/document/cons_doc_LAW_34683/ff4c79fea2e01934abc407be13af36cc7a15054c/</u>](https://www.consultant.ru/document/cons_doc_LAW_34683/ff4c79fea2e01934abc407be13af36cc7a15054c/)

12. Максимальная продолжительность сверхурочной работы в год, [<u>https://its.1c.ru/db/content/newscomm/src/498857.htm</u>](https://its.1c.ru/db/content/newscomm/src/498857.htm)

13. Статья 152 ТК РФ: сверхурочная работа и её оплата, [<u>https://www.kdelo.ru/art/385359-kommentariy-k-state-152-18-m10</u>](https://www.kdelo.ru/art/385359-kommentariy-k-state-152-18-m10)

14. Согласие на обработку персональных данных - гарант.ру, [<u>https://www.garant.ru/roskom/soglasie-na-obrabotku-personalnyh-dannyh/</u>](https://www.garant.ru/roskom/soglasie-na-obrabotku-personalnyh-dannyh/)

15. Как работать с персональными данными сотрудников в 2026 году, [<u>https://empldocs.ru/obrabotka-personalnyh-dannyh-sotrudnikov</u>](https://empldocs.ru/obrabotka-personalnyh-dannyh-sotrudnikov)

16. Сколько нужно хранить бухгалтерскую и кадровую, [<u>https://www.1cbit.ru/blog/skolko-nuzhno-khranit-bukhgalterskuyu-i-kadrovuyu-dokumentatsiyu/</u>](https://www.1cbit.ru/blog/skolko-nuzhno-khranit-bukhgalterskuyu-i-kadrovuyu-dokumentatsiyu/)

17. Согласие на обработку персданных: образцы в 2026 году, [<u>https://www.26-2.ru/art/356930-soglasie-obrabotku-persdannyh-obraztsy-v-2024</u>](https://www.26-2.ru/art/356930-soglasie-obrabotku-persdannyh-obraztsy-v-2024)

18. PostgreSQL RLS vs Schema-per-Tenant Benchmarks 2026, [<u>https://epsoldev.com/blogs/postgresql-rls-vs-schema-per-tenant-benchmarks-2026</u>](https://epsoldev.com/blogs/postgresql-rls-vs-schema-per-tenant-benchmarks-2026)

19. Postgres RLS Performance: What Makes a Policy Slow - Keplaris, [<u>https://keplaris.com/blogs/postgres-rls-performance</u>](https://keplaris.com/blogs/postgres-rls-performance)

20. PostgreSQL Advisory Locks: Patterns, Pitfalls \| JusDB Blog, [<u>https://www.jusdb.com/blog/postgresql-advisory-locks-patterns-pitfalls</u>](https://www.jusdb.com/blog/postgresql-advisory-locks-patterns-pitfalls)

21. phoenix/internal_docs/vignettes/postgresql/advisory-lock-analysis, [<u>https://github.com/Arize-ai/phoenix/blob/main/internal_docs/vignettes/postgresql/advisory-lock-analysis.md</u>](https://github.com/Arize-ai/phoenix/blob/main/internal_docs/vignettes/postgresql/advisory-lock-analysis.md)

22. What determines if a "This and following events" split produces an id, [<u>https://support.google.com/calendar/thread/429662216/what-determines-if-a-this-and-following-events-split-produces-an-id-linked-to-its-parent?hl=en</u>](https://support.google.com/calendar/thread/429662216/what-determines-if-a-this-and-following-events-split-produces-an-id-linked-to-its-parent?hl=en)

23. Google Calendar API: Recurring Event Updates - Brandon Wie, [<u>https://brandonwie.dev/posts/google-calendar-recurring-events</u>](https://brandonwie.dev/posts/google-calendar-recurring-events)

24. /events should return ALL exceptions to recurring events (instead, [<u>https://techcommunity.microsoft.com/idea/microsoft365developerplatform/events-should-return-all-exceptions-to-recurring-events-instead-calendarview/3601013</u>](https://techcommunity.microsoft.com/idea/microsoft365developerplatform/events-should-return-all-exceptions-to-recurring-events-instead-calendarview/3601013)

25. Synchronize Bitrix24 with external calendar via CalDAV protocol, [<u>https://helpdesk.bitrix24.com/open/25163280/</u>](https://helpdesk.bitrix24.com/open/25163280/)

26. Настройка календарей Битрикс24: синхронизация и, [<u>https://truetech.by/websites-bitrix-bitrix24/services/portal/nastrojka-kalendarej-bitriks24.html</u>](https://truetech.by/websites-bitrix-bitrix24/services/portal/nastrojka-kalendarej-bitriks24.html)

27. Exchange Online Workspace declines after host/attendee update, [<u>https://learn.microsoft.com/en-us/answers/questions/6046460/exchange-online-workspace-declines-after-host-atte</u>](https://learn.microsoft.com/en-us/answers/questions/6046460/exchange-online-workspace-declines-after-host-atte)

28. Room Mailbox Looks Free but Declines Bookings - M365.FM, [<u>https://www.m365.fm/community/u/mirko-p/blog/room-mailbox-shows-free-but-declines-bookings/</u>](https://www.m365.fm/community/u/mirko-p/blog/room-mailbox-shows-free-but-declines-bookings/)

29. Concurrent bookings of overlapping slots for the same host are both, [<u>https://github.com/calcom/cal.diy/issues/30374</u>](https://github.com/calcom/cal.diy/issues/30374)

30. Round-Robin Reservation Locks Slot for All Hosts \#24519 - GitHub, [<u>https://github.com/calcom/cal.com/issues/24519</u>](https://github.com/calcom/cal.com/issues/24519)

31. Round Robin Scheduling - Cal.com Help, [<u>https://cal.com/help/event-types/round-robin</u>](https://cal.com/help/event-types/round-robin)

32. Event buffers - Cal.com Help, [<u>https://cal.com/help/event-types/event-buffer</u>](https://cal.com/help/event-types/event-buffer)

33. slot list offers times inside another booking's after-event buffer · Issue, [<u>https://github.com/calcom/cal.diy/issues/29532</u>](https://github.com/calcom/cal.diy/issues/29532)

34. round-robin events offer bookable slots when a mandatory fixed host, [<u>https://github.com/calcom/cal.diy/issues/29797/linked_closing_reference?reference_location=REPO_ISSUES_INDEX</u>](https://github.com/calcom/cal.diy/issues/29797/linked_closing_reference?reference_location=REPO_ISSUES_INDEX)

35. Events: list \| Google Calendar, [<u>https://developers.google.com/workspace/calendar/api/v3/reference/events/list</u>](https://developers.google.com/workspace/calendar/api/v3/reference/events/list)

36. Graph API Calendar Events delta query infinite loop - Microsoft Q&A, [<u>https://learn.microsoft.com/en-us/answers/questions/5790953/graph-api-calendar-events-delta-query-infinite-loo</u>](https://learn.microsoft.com/en-us/answers/questions/5790953/graph-api-calendar-events-delta-query-infinite-loo)

37. Microsoft Graph sync: loops, duplicates, storms \| COXSWAIN, [<u>https://coxswain.ro/projects/microsoft-365-calendar-sync/</u>](https://coxswain.ro/projects/microsoft-365-calendar-sync/)

38. Calendar Webhooks \| Modular calendar control - Cronofy Docs, [<u>https://docs.cronofy.com/api-reference/calendar-control/push-notifications/</u>](https://docs.cronofy.com/api-reference/calendar-control/push-notifications/)

39. What would be the recommended way to sync all events inside an, [<u>https://docs.cronofy.com/developers/faqs/event-management/recommended-sync/</u>](https://docs.cronofy.com/developers/faqs/event-management/recommended-sync/)

40. Что делать, если синхронизация календаря Битрикс24, [<u>https://agencymaks.ru/instrukczii-dlya-bitriks24/tpost/7r6moxmbz1-chto-delat-esli-sinhronizatsiya-kalendar</u>](https://agencymaks.ru/instrukczii-dlya-bitriks24/tpost/7r6moxmbz1-chto-delat-esli-sinhronizatsiya-kalendar)

41. Задваиваются события в календаре Google на Android, [<u>https://forum.ixbt.com/topic.cgi?id=24:47989</u>](https://forum.ixbt.com/topic.cgi?id=24:47989)

42. CalDAV connection fails when server does not support RFC 6578, [<u>https://github.com/twentyhq/core-team-issues/issues/2351</u>](https://github.com/twentyhq/core-team-issues/issues/2351)

43. Calendar Sync with Power Automate: Guide - NordFlux, [<u>https://nordflux.de/en/guides/calendar-sync-with-power-automate-synchronizing-appointments-between-systems-without-duplicates-and-infinite-loops</u>](https://nordflux.de/en/guides/calendar-sync-with-power-automate-synchronizing-appointments-between-systems-without-duplicates-and-infinite-loops)

44. Календарь в Битрикс24: встречи, синхронизация и, [<u>https://systemcrm.ru/blog/kalendar-i-bronirovanie-v-bitriks24/</u>](https://systemcrm.ru/blog/kalendar-i-bronirovanie-v-bitriks24/)

45. Как вести учет рабочего времени в Битрикс24, [<u>https://helpdesk.bitrix24.ru/open/21604602/</u>](https://helpdesk.bitrix24.ru/open/21604602/)

46. Учет рабочего времени в Битрикс24 в 2026: инструкция по, [<u>https://b24.org.ru/uchet-rabochego-vremeni-v-bitriks24-v-2025/</u>](https://b24.org.ru/uchet-rabochego-vremeni-v-bitriks24-v-2025/)

47. [<u>https://v8.1c.ru/metod/article/gid-po-1s-podrobnyy-uchet-raboty-sotrudnikov-nochyu-v-vykhodnye-i-prazdniki.htm</u>](https://v8.1c.ru/metod/article/gid-po-1s-podrobnyy-uchet-raboty-sotrudnikov-nochyu-v-vykhodnye-i-prazdniki.htm)

48. Работа в выходные ночью в ЗУП 3.1 - Бухэксперт, [<u>https://buhexpert8.ru/1s-zup/rabota-sverh-normy/rabota-v-vyhodnye-i-prazdnichnye-dni/rabota-v-vyhodnye-nochyu.html</u>](https://buhexpert8.ru/1s-zup/rabota-sverh-normy/rabota-v-vyhodnye-i-prazdnichnye-dni/rabota-v-vyhodnye-nochyu.html)

49. Больничный во время отпуска в 1С:ЗУП - продление или перенос, [<u>https://xn--1--rlchba2deh.xn--p1ai/%D1%81%D1%82%D0%B0%D1%82%D1%8C%D0%B8/%D0%BF%D1%80%D0%BE%D0%B4%D0%BB%D0%B5%D0%BD%D0%B8%D0%B5\_%D0%BF%D0%B5%D1%80%D0%B5%D0%BD%D0%BE%D1%81\_%D0%BE%D1%82%D0%BF%D1%83%D1%81%D0%BA%D0%B0_1%D1%81\_%D0%B7%D1%83%D0%BF</u>](https://xn--1--rlchba2deh.xn--p1ai/%D1%81%D1%82%D0%B0%D1%82%D1%8C%D0%B8/%D0%BF%D1%80%D0%BE%D0%B4%D0%BB%D0%B5%D0%BD%D0%B8%D0%B5_%D0%BF%D0%B5%D1%80%D0%B5%D0%BD%D0%BE%D1%81_%D0%BE%D1%82%D0%BF%D1%83%D1%81%D0%BA%D0%B0_1%D1%81_%D0%B7%D1%83%D0%BF)

50. Приказ Министерства здравоохранения и социального развития, [<u>https://base.garant.ru/12169888/</u>](https://base.garant.ru/12169888/)

51. Odoo Attendance vs Timesheet: Which Do You Need? - Eezee-it, [<u>https://eezee-it.com/blog/eezee-it-latest-news-1/odoo-attendance-vs-odoo-timesheet-whats-the-difference-and-which-one-do-you-need-to-stay-compliant-in-2027-61</u>](https://eezee-it.com/blog/eezee-it-latest-news-1/odoo-attendance-vs-odoo-timesheet-whats-the-difference-and-which-one-do-you-need-to-stay-compliant-in-2027-61)

52. Табель учета рабочего времени в Битрикс24, [<u>https://i-pusk.ru/blog/bitrix24/uchet-rabochego-vremeni-v-bitriks24/</u>](https://i-pusk.ru/blog/bitrix24/uchet-rabochego-vremeni-v-bitriks24/)

53. Учет и контроль времени в задачах Битрикс24, [<u>https://b24.infoservice.ru/blog/kto-skolko-vremeni-tratit-na-zadachi-v-bitriks24</u>](https://b24.infoservice.ru/blog/kto-skolko-vremeni-tratit-na-zadachi-v-bitriks24)

54. Odoo Attendance vs Timesheet: Which Fits Compliance?, [<u>https://iventureteam.com/blog/odoo-attendance-vs-timesheet-which-to-use-for-working-time-compliance/</u>](https://iventureteam.com/blog/odoo-attendance-vs-timesheet-which-to-use-for-working-time-compliance/)

55. Clockify vs Tempo for Jira: two-way sync vs finance depth, [<u>https://time.planim.app/blog/clockify-vs-tempo-jira</u>](https://time.planim.app/blog/clockify-vs-tempo-jira)

56. Cronofy Calendar Integration - Useberry, [<u>https://useberry.zendesk.com/hc/en-us/articles/36531629409565-Cronofy-Calendar-Integration</u>](https://useberry.zendesk.com/hc/en-us/articles/36531629409565-Cronofy-Calendar-Integration)

57. How to Track Employee Time in Odoo Automatically - Monitor360, [<u>https://monitor360.io/blog/employee-time-tracking-23/how-to-track-employee-time-in-odoo-automatically-15001</u>](https://monitor360.io/blog/employee-time-tracking-23/how-to-track-employee-time-in-odoo-automatically-15001)

58. Tempo vs Clockify: Time tracking for Jira teams, [<u>https://www.tempo.io/comparison/clockify-vs-tempo</u>](https://www.tempo.io/comparison/clockify-vs-tempo)

59. event resource type - Microsoft Graph v1.0, [<u>https://learn.microsoft.com/en-us/graph/api/resources/event?view=graph-rest-1.0</u>](https://learn.microsoft.com/en-us/graph/api/resources/event?view=graph-rest-1.0)

60. Synchronizing Recurring Outlook Meetings with EspoCRM, [<u>https://dev.to/yhzhu/synchronizing-recurring-outlook-meetings-with-espocrm-a-production-grade-solution-1e5d</u>](https://dev.to/yhzhu/synchronizing-recurring-outlook-meetings-with-espocrm-a-production-grade-solution-1e5d)

61. CRM Calendar Sync to Google suddenly causing duplicate entries, [<u>https://help.zoho.com/portal/de/community/topic/crm-calendar-sync-to-google-suddenly-causing-duplicate-entries-in-google</u>](https://help.zoho.com/portal/de/community/topic/crm-calendar-sync-to-google-suddenly-causing-duplicate-entries-in-google)

62. What Happens to Your Events When Calendar Sync Breaks?, [<u>https://syncdate.app/blog/what-happens-when-sync-breaks</u>](https://syncdate.app/blog/what-happens-when-sync-breaks)

63. Calendar Object Resources (Todo, Event, Journal, FreeBusy), [<u>https://caldav.readthedocs.io/stable/caldav/calendarobjectresource.html</u>](https://caldav.readthedocs.io/stable/caldav/calendarobjectresource.html)

64. RFC 5546: iCalendar Transport-Independent Interoperability, [<u>https://www.rfc-editor.org/info/rfc5546/</u>](https://www.rfc-editor.org/info/rfc5546/)

65. CalDAV scheduling: inbound iTIP UPDATE (higher SEQUENCE) is, [<u>https://support.stalw.art/t/caldav-scheduling-inbound-itip-update-higher-sequence-is-dropped-event-not-rescheduled-and-attendee-partstat-not-reset/1192</u>](https://support.stalw.art/t/caldav-scheduling-inbound-itip-update-higher-sequence-is-dropped-event-not-rescheduled-and-attendee-partstat-not-reset/1192)

66. RFC 5545 - Internet Calendaring and Scheduling Core Object, [<u>https://datatracker.ietf.org/doc/html/rfc5545</u>](https://datatracker.ietf.org/doc/html/rfc5545)

67. RFC 4791: Calendaring Extensions to WebDAV (CalDAV), [<u>https://www.rfc-editor.org/info/rfc4791/</u>](https://www.rfc-editor.org/info/rfc4791/)

68. Generated recurrence starts in DST gaps are shifted and counted, [<u>https://github.com/ggaabe/rrule-temporal/issues/141</u>](https://github.com/ggaabe/rrule-temporal/issues/141)

69. Malcolmston/rrule: RFC 5545 recurrence rules and iCalendar for Go, [<u>https://github.com/Malcolmston/rrule</u>](https://github.com/Malcolmston/rrule)

70. Delays that survive deploys: wait-until, time zones and DST, [<u>https://triggerfold.com/blog/durable-delays-time-zones</u>](https://triggerfold.com/blog/durable-delays-time-zones)

71. rrule package - github.com/malcolmston/rrule - Go Packages, [<u>https://pkg.go.dev/github.com/malcolmston/rrule</u>](https://pkg.go.dev/github.com/malcolmston/rrule)

72. PHP date and timezone configuration: getting time right in production, [<u>https://stackharbor.com/en/knowledge-base/php-date-timezone-configuration/</u>](https://stackharbor.com/en/knowledge-base/php-date-timezone-configuration/)

73. timezone_version_get - Manual - PHP, [<u>https://www.php.net/manual/en/function.timezone-version-get.php</u>](https://www.php.net/manual/en/function.timezone-version-get.php)

74. PostgreSQL won't take new timezone, [<u>https://dba.stackexchange.com/questions/137235/postgresql-wont-take-new-timezone</u>](https://dba.stackexchange.com/questions/137235/postgresql-wont-take-new-timezone)

75. timestamptz and tzdata: Avoid Shifted PostgreSQL Timestamps, [<u>https://www.postgresscripts.com/post/timestamptz-and-tzdata-updates-avoiding-shifted-postgresql-timestamps/</u>](https://www.postgresscripts.com/post/timestamptz-and-tzdata-updates-avoiding-shifted-postgresql-timestamps/)

76. 3.3.10. Recurrence Rule - iCalendar.org, [<u>https://icalendar.org/iCalendar-RFC-5545/3-3-10-recurrence-rule.html</u>](https://icalendar.org/iCalendar-RFC-5545/3-3-10-recurrence-rule.html)

77. Recurrence rules - Meziantou.Framework, [<u>https://framework.meziantou.net/scheduling/recurrence-rules.html</u>](https://framework.meziantou.net/scheduling/recurrence-rules.html)

78. getSchedule returns ErrorInternalServerError for specific mailbox, [<u>https://learn.microsoft.com/en-us/answers/questions/5829941/getschedule-returns-errorinternalservererror-for-s</u>](https://learn.microsoft.com/en-us/answers/questions/5829941/getschedule-returns-errorinternalservererror-for-s)

79. Implementing calendar synchronization with Google Calendar API, [<u>https://www.ensolvers.com/post/implementing-calendar-synchronization-with-google-calendar-api</u>](https://www.ensolvers.com/post/implementing-calendar-synchronization-with-google-calendar-api)

80. Buffers and booking limits \| Cal.com, [<u>https://cal.com/features/buffers-and-limits</u>](https://cal.com/features/buffers-and-limits)

81. [<u>unknown_url</u>](http://docs.google.com/unknown_url)

82. UUIDv7 in PostgreSQL 18: Time-Ordered Primary Keys Without the, [<u>https://www.deledev.com/blog/uuidv7-in-postgresql-18-time-ordered-primary-keys</u>](https://www.deledev.com/blog/uuidv7-in-postgresql-18-time-ordered-primary-keys)

83. Rate Limiting Vulnerability: The OWASP API Risk - Safeguard.sh, [<u>https://safeguard.sh/resources/blog/rate-limiting-vulnerability</u>](https://safeguard.sh/resources/blog/rate-limiting-vulnerability)

84. Rate Limiting in API \| How It Works & Why It Matters - Levo.ai, [<u>https://www.levo.ai/resources/blogs/api-rate-limiting-guide-2026</u>](https://www.levo.ai/resources/blogs/api-rate-limiting-guide-2026)

85. API Security: Best Practices and OWASP Top 10 - Browserless, [<u>https://www.browserless.io/blog/api-security</u>](https://www.browserless.io/blog/api-security)

86. RFC 9457: A Better Error Response Format for HTTP APIs, [<u>https://levelup.gitconnected.com/rfc-9457-a-better-error-response-format-for-http-apis-9dba71fc3b71</u>](https://levelup.gitconnected.com/rfc-9457-a-better-error-response-format-for-http-apis-9dba71fc3b71)

87. Требования Роскомнадзора к сайтам в 2026 году: полный чек, [<u>https://www.sostav.ru/blogs/288674/98517</u>](https://www.sostav.ru/blogs/288674/98517)

88. How to use uuid with postgresql gist in EXCLUDE constraint, [<u>https://stackoverflow.com/questions/50256819/how-to-use-uuid-with-postgresql-gist-in-exclude-constraint</u>](https://stackoverflow.com/questions/50256819/how-to-use-uuid-with-postgresql-gist-in-exclude-constraint)

89. How to use uuid with postgresql gist index type? - Stack Overflow, [<u>https://stackoverflow.com/questions/22720130/how-to-use-uuid-with-postgresql-gist-index-type</u>](https://stackoverflow.com/questions/22720130/how-to-use-uuid-with-postgresql-gist-index-type)

90. PostgreSQL 19: Security Changes and Preparing with Atlas, [<u>https://atlasgo.io/blog/2026/11/12/postgres-19</u>](https://atlasgo.io/blog/2026/11/12/postgres-19)

91. Documentation: 19: E.1. Release 19 - PostgreSQL, [<u>https://www.postgresql.org/docs/current/release-19.html</u>](https://www.postgresql.org/docs/current/release-19.html)

92. PostgreSQL EXCLUDE Constraints: Overlapping Range Prevention, [<u>https://www.sqlfmt.app/blog/postgresql-exclude-constraints</u>](https://www.sqlfmt.app/blog/postgresql-exclude-constraints)

93. PostgreSQL Range Types and Exclusion Constraints - JusDB, [<u>https://www.jusdb.com/blog/postgresql-range-types-exclusion-constraints</u>](https://www.jusdb.com/blog/postgresql-range-types-exclusion-constraints)

94. Avoiding range overlaps in PostgreSQL with EXCLUDE constraint, [<u>https://dev.to/franckpachot/postgresql-exclude-constraints-for-better-concurrency-than-serializable-pob</u>](https://dev.to/franckpachot/postgresql-exclude-constraints-for-better-concurrency-than-serializable-pob)

95. PostgreSQL EXCLUDE constraint - GitHub Gist, [<u>https://gist.github.com/fphilipe/0a2a3d50a9f3834683bf</u>](https://gist.github.com/fphilipe/0a2a3d50a9f3834683bf)

96. Consistent Error Handling with RFC 9457 Problem Details, [<u>https://routebase.dev/blog/consistent-error-handling-rfc-9457/</u>](https://routebase.dev/blog/consistent-error-handling-rfc-9457/)

97. Synchronization logic for appointments, contacts, and tasks, [<u>https://learn.microsoft.com/en-us/power-platform/admin/sync-logic</u>](https://learn.microsoft.com/en-us/power-platform/admin/sync-logic)

98. Demystifying Recurring Appointment update recurrence logic, [<u>https://community.dynamics.com/blogs/post/?postid=78d37bcb-910a-4b87-8061-4a2798a4c872</u>](https://community.dynamics.com/blogs/post/?postid=78d37bcb-910a-4b87-8061-4a2798a4c872)

99. RFC 6578: Collection Synchronization for Web Distributed Authoring, [<u>https://www.rfc-editor.org/info/rfc6578/</u>](https://www.rfc-editor.org/info/rfc6578/)

100. Building a CalDAV client - sabre/dav, [<u>https://sabre.io/dav/building-a-caldav-client/</u>](https://sabre.io/dav/building-a-caldav-client/)

101. How the Google Calendar API handles recurring events \| Docs, [<u>https://developer.nylas.com/docs/cookbook/calendar/google-calendar-recurring-events/</u>](https://developer.nylas.com/docs/cookbook/calendar/google-calendar-recurring-events/)

102. Unified API for Google Calendar, Outlook, and Apple - Truto, [<u>https://truto.one/blog/unified-api-for-google-calendar-outlook-and-apple-2026-architecture-guide/</u>](https://truto.one/blog/unified-api-for-google-calendar-outlook-and-apple-2026-architecture-guide/)

103. RFC 8785: JSON Canonicalization Scheme (JCS) - hjp, [<u>https://www.hjp.at/doc/rfc/rfc8785.pdf</u>](https://www.hjp.at/doc/rfc/rfc8785.pdf)

104. JCS Canonicalisation Discipline for Agentic-Payment Receipts - IETF, [<u>https://www.ietf.org/archive/id/draft-hopley-x402-canonicalisation-jcs-v1-02.html</u>](https://www.ietf.org/archive/id/draft-hopley-x402-canonicalisation-jcs-v1-02.html)

105. I built a CalDAV/CardDAV server package for Laravel (sabre/dav, [<u>https://www.reddit.com/r/PHP/comments/1tx0ys3/i_built_a_caldavcarddav_server_package_for/</u>](https://www.reddit.com/r/PHP/comments/1tx0ys3/i_built_a_caldavcarddav_server_package_for/)

106. 4.1. Calendar Object Resources - iCalendar.org, [<u>https://icalendar.org/CalDAV-Access-RFC-4791/4-1-calendar-object-resources.html</u>](https://icalendar.org/CalDAV-Access-RFC-4791/4-1-calendar-object-resources.html)

107. GitHub - bambamboole/laravel-dav: CalDAV and CardDAV server, [<u>https://github.com/bambamboole/laravel-dav</u>](https://github.com/bambamboole/laravel-dav)

108. sabre/dav is a CalDAV, CardDAV and WebDAV framework for PHP, [<u>https://github.com/sabre-io/dav</u>](https://github.com/sabre-io/dav)

109. Pull requests · sabre-io/dav - GitHub, [<u>https://github.com/sabre-io/dav/pulls</u>](https://github.com/sabre-io/dav/pulls)

110. What's New in PHP 8.6 - Laravel News, [<u>https://laravel-news.com/php-8-6</u>](https://laravel-news.com/php-8-6)

111. Install sabredav caldav server on laravel, [<u>https://laravel.io/forum/05-14-2016-install-sabredav-caldav-server-on-laravel</u>](https://laravel.io/forum/05-14-2016-install-sabredav-caldav-server-on-laravel)

112. how to integrate sabredav in laravel controller? - Stack Overflow, [<u>https://stackoverflow.com/questions/26216478/how-to-integrate-sabredav-in-laravel-controller</u>](https://stackoverflow.com/questions/26216478/how-to-integrate-sabredav-in-laravel-controller)

113. CalDAV and CardDAV integration guide - sabre/dav, [<u>https://sabre.io/dav/caldav-carddav-integration-guide/</u>](https://sabre.io/dav/caldav-carddav-integration-guide/)

114. dav/lib/CalDAV/Backend/SyncSupport.php at master - GitHub, [<u>https://github.com/sabre-io/dav/blob/master/lib/CalDAV/Backend/SyncSupport.php</u>](https://github.com/sabre-io/dav/blob/master/lib/CalDAV/Backend/SyncSupport.php)

115. sodium_crypto_aead_xchacha2, [<u>https://www.php.net/manual/en/function.sodium-crypto-aead-xchacha20poly1305-ietf-encrypt.php</u>](https://www.php.net/manual/en/function.sodium-crypto-aead-xchacha20poly1305-ietf-encrypt.php)

116. Modern PHP data Encryption/Decryption with Sodium extension, [<u>https://php.watch/articles/modern-php-encryption-decryption-sodium</u>](https://php.watch/articles/modern-php-encryption-decryption-sodium)

117. XChaCha20-Poly1305 construction \| The Sodium crypto library, [<u>https://libsodium.gitbook.io/doc/secret-key_cryptography/aead/chacha20-poly1305/xchacha20-poly1305_construction</u>](https://libsodium.gitbook.io/doc/secret-key_cryptography/aead/chacha20-poly1305/xchacha20-poly1305_construction)

118. json-canon: A Strict RFC 8785 Implementation in Go for, [<u>https://dev.to/lenny321/json-canon-a-strict-rfc-8785-implementation-in-go-for-deterministic-json-3mfg</u>](https://dev.to/lenny321/json-canon-a-strict-rfc-8785-implementation-in-go-for-deterministic-json-3mfg)

119. What Is JCS (JSON Canonicalization Scheme)? Definition, [<u>https://nhimg.org/glossary/jcs-json-canonicalization-scheme/</u>](https://nhimg.org/glossary/jcs-json-canonicalization-scheme/)

120. Google Calendar Sync duplicate events - Super User, [<u>https://superuser.com/questions/1150673/google-calendar-sync-duplicate-events</u>](https://superuser.com/questions/1150673/google-calendar-sync-duplicate-events)

121. Производственный календарь на 2026 год - Государственная Дума, [<u>http://duma.gov.ru/news/62123/</u>](http://duma.gov.ru/news/62123/)

122. Производственный календарь 2026: рабочие дни и нормы часов, [<u>https://yudaevschool.ru/blog/proizvodstvennyy-kalendar-2026/</u>](https://yudaevschool.ru/blog/proizvodstvennyy-kalendar-2026/)

123. ПРОИЗВОДСТВЕННЫЙ КАЛЕНДАРЬ НА 2026 ГОД для, [<u>https://www.consultant.ru/document/cons_doc_LAW_508943/attach_LAW_508943_2/</u>](https://www.consultant.ru/document/cons_doc_LAW_508943/attach_LAW_508943_2/)

124. Постановление Правительства РФ от 17.09.2026 N 1187 "О, [<u>https://www.consultant.ru/document/cons_doc_LAW_544706/</u>](https://www.consultant.ru/document/cons_doc_LAW_544706/)

125. Перенос выходных дней - КонсультантПлюс, [<u>https://www.consultant.ru/document/cons_doc_LAW_533407/8482f400cefcccc796927e9d8d72f679e8803386/</u>](https://www.consultant.ru/document/cons_doc_LAW_533407/8482f400cefcccc796927e9d8d72f679e8803386/)

126. Производственный календарь на 2027 год с выходными и, [<u>https://www.v2b.ru/articles/proizvodstvennyy-kalendar-2026/</u>](https://www.v2b.ru/articles/proizvodstvennyy-kalendar-2026/)

127. Производственный календарь на 2026 год - EasyDocs, [<u>https://easydocs.ru/journal/blog/ze4pe6ymc1-proizvodstvennii-kalendar-na-2026-god</u>](https://easydocs.ru/journal/blog/ze4pe6ymc1-proizvodstvennii-kalendar-na-2026-god)

128. Сокращается ли рабочий день перед региональным, [<u>https://www.buhgalteria.ru/news/sokrashchaetsya-li-rabochiy-den-pered-regionalnym-prazdnichnym-dnem.html</u>](https://www.buhgalteria.ru/news/sokrashchaetsya-li-rabochiy-den-pered-regionalnym-prazdnichnym-dnem.html)

129. Предпраздничный день на час короче: закон - GlavKniga.ru, [<u>https://glavkniga.ru/situations/k502858</u>](https://glavkniga.ru/situations/k502858)

130. Как учитывать неявки работников в месяц с региональными, [<u>https://www.glavbukh.ru/hl/160521-qqqm5y16-norma-rabochego-vremeni</u>](https://www.glavbukh.ru/hl/160521-qqqm5y16-norma-rabochego-vremeni)

131. Продление отпуска в связи с больничным (праздничный день), [<u>https://xn--80akibcicpdbetz7e2g.xn--p1ai/questions/view/171412</u>](https://xn--80akibcicpdbetz7e2g.xn--p1ai/questions/view/171412)

132. Нужно ли продлевать отпуск, если больничный пришелся на, [<u>https://rarus.ru/publications/20200626-otvety-lk-1c-rarus-nuzhno-li-prodlevat-otpusk-esli-bolnichnyy-prishelsya-na-prazdnichnye-dni-662768/</u>](https://rarus.ru/publications/20200626-otvety-lk-1c-rarus-nuzhno-li-prodlevat-otpusk-esli-bolnichnyy-prishelsya-na-prazdnichnye-dni-662768/)

133. Сокращение рабочего времени накануне праздничного дня при, [<u>https://xn--80akibcicpdbetz7e2g.xn--p1ai/situations/show/52</u>](https://xn--80akibcicpdbetz7e2g.xn--p1ai/situations/show/52)

134. Рабочий день перед праздником сокращается даже при, [<u>https://www.garant.ru/news/1844514/</u>](https://www.garant.ru/news/1844514/)

135. Если работник работает меньше часа в день, как быть в, [<u>https://www.profiz.ru/stup/blog/post_13797/</u>](https://www.profiz.ru/stup/blog/post_13797/)

136. Ночные смены: оформление и оплата - Контур.Экстерн, [<u>https://www.kontur-extern.ru/info/54660-nochnye_smeny_oformlenie_i_oplata</u>](https://www.kontur-extern.ru/info/54660-nochnye_smeny_oformlenie_i_oplata)

137. Ликбез о рабочем времени и выходных днях - Аюдар Инфо, [<u>https://www.audar-info.ru/material/catalogArticle/view/type_id/1/cat_id/20/id/73444/print/Y/</u>](https://www.audar-info.ru/material/catalogArticle/view/type_id/1/cat_id/20/id/73444/print/Y/)

138. [<u>https://www.klerk.ru/buh/news/700630/</u>](https://www.klerk.ru/buh/news/700630/)

139. Суммарный учет рабочего времени - примеры расчета, [<u>https://nalog-nalog.ru/rabochee_vremya_i_rezhim_truda/summarnyj_uchet_rabochego_vremeni_primery_rascheta/</u>](https://nalog-nalog.ru/rabochee_vremya_i_rezhim_truda/summarnyj_uchet_rabochego_vremeni_primery_rascheta/)

140. Как правильно уменьшать норму рабочего времени при, [<u>https://www.buhgalteria.ru/news/kak-pravilno-umenshat-normu-rabochego-vremeni-pri-summirovannom-uchete.html</u>](https://www.buhgalteria.ru/news/kak-pravilno-umenshat-normu-rabochego-vremeni-pri-summirovannom-uchete.html)

141. от перерывов в работе до дополнительных выходных дней - Dis.ru, [<u>https://dis.ru/library/643/38096/</u>](https://dis.ru/library/643/38096/)

142. Как правильно распределить ночные часы в табеле учета, [<u>https://pro1c.kz/hotline/ministerstvo-zdravookhraneniya-i-sotsialnogo-razvitiya/kak-pravilno-raspredelit-nochnye-chasy-v-tabele-ucheta-rabochego-vremeni/</u>](https://pro1c.kz/hotline/ministerstvo-zdravookhraneniya-i-sotsialnogo-razvitiya/kak-pravilno-raspredelit-nochnye-chasy-v-tabele-ucheta-rabochego-vremeni/)

143. Правильно ли при заполнении табеля время отработанное в, [<u>https://www.kdelo.ru/qa/214551-pravilno-li-pri-zapolnenii-tabelya-vremya-otrabotannoe-v-nochnuyu-smenu-s-20-00-do-08-00</u>](https://www.kdelo.ru/qa/214551-pravilno-li-pri-zapolnenii-tabelya-vremya-otrabotannoe-v-nochnuyu-smenu-s-20-00-do-08-00)

144. PostgreSQL specific database constraints - Django documentation, [<u>https://docs.djangoproject.com/en/6.1/ref/contrib/postgres/constraints/</u>](https://docs.djangoproject.com/en/6.1/ref/contrib/postgres/constraints/)

145. Продление отпуска в 1С:ЗУП при болезни: пошаговая инструкция, [<u>https://www.glavbukh.ru/art/393176-prodlenie-otpuska-v-1szup-pri-bolezni-poshagovaya-instruktsiya</u>](https://www.glavbukh.ru/art/393176-prodlenie-otpuska-v-1szup-pri-bolezni-poshagovaya-instruktsiya)

146. Отзыв из отпуска в 2026 году: оформление и закон - Контур, [<u>https://kontur.ru/articles/1970</u>](https://kontur.ru/articles/1970)

147. ТК РФ Статья 125. Разделение ежегодного оплачиваемого, [<u>https://www.consultant.ru/document/cons_doc_LAW_34683/befc35b415ff7b334824418693252b451205ffc0/</u>](https://www.consultant.ru/document/cons_doc_LAW_34683/befc35b415ff7b334824418693252b451205ffc0/)

148. Struggling with EXCLUDE USING gist - PostgreSQL, [<u>https://www.postgresql.org/message-id/M6lJSlEwKoymv5VnRk4t2ENAnQAabdAWwbpzRIrw5mGEyel4Asda9xXTjYtZWFOuVYM6GFwGfYErqhYmpc9skrTA3FqZBCd\_-LF2tw3yKiU%3D%40protonmail.ch</u>](https://www.postgresql.org/message-id/M6lJSlEwKoymv5VnRk4t2ENAnQAabdAWwbpzRIrw5mGEyel4Asda9xXTjYtZWFOuVYM6GFwGfYErqhYmpc9skrTA3FqZBCd_-LF2tw3yKiU%3D%40protonmail.ch)

149. Оплата сверхурочной работы с 1 сентября 2026 года - Клерк.ру, [<u>https://www.klerk.ru/blogs/taxcom/705901/</u>](https://www.klerk.ru/blogs/taxcom/705901/)

150. ЗУП 3.0 Как отразить в графике работы ночные часы? - Е-Офис 24, [<u>https://e-office24.ru/support/forum-1c/12/645-zup-3.0-kak-otrazit-v-grafike-raboty-nochnye-chasy\_/</u>](https://e-office24.ru/support/forum-1c/12/645-zup-3.0-kak-otrazit-v-grafike-raboty-nochnye-chasy_/)

151. Табель учета рабочего времени в 2026–2027 годах - Business.ru, [<u>https://www.business.ru/article/4761-tabel-rabochego-vremeni-obrazets</u>](https://www.business.ru/article/4761-tabel-rabochego-vremeni-obrazets)

152. Инструкция: как вести табель учета рабочего времени - PPT.ru, [<u>https://ppt.ru/art/kadri/tabel-ucheta-rabochego-vremeni-na-2017-god-i-obrazets-zapolneniya</u>](https://ppt.ru/art/kadri/tabel-ucheta-rabochego-vremeni-na-2017-god-i-obrazets-zapolneniya)

153. Командировка в выходной день: как оплачивается работа и, [<u>https://kurs.alfabank.ru/articles/komandirovka-v-prazdnichnyj-den-kak-oplachivaetsya-rabota-i-vremya-v-puti/</u>](https://kurs.alfabank.ru/articles/komandirovka-v-prazdnichnyj-den-kak-oplachivaetsya-rabota-i-vremya-v-puti/)

154. Как в табеле отразить день отдыха за работу в выходной, [<u>https://buh.ru/news/kak-v-tabele-otrazit-den-otdykha-za-rabotu-v-vykhodnoy.html</u>](https://buh.ru/news/kak-v-tabele-otrazit-den-otdykha-za-rabotu-v-vykhodnoy.html)

155. Новые правила использования отгулов в 2026 году - EasyDocs, [<u>https://easydocs.ru/journal/blog/a0ygzdbzm1-novie-pravila-ispolzovaniya-otgulov-v-20</u>](https://easydocs.ru/journal/blog/a0ygzdbzm1-novie-pravila-ispolzovaniya-otgulov-v-20)

156. Федеральный закон от 25 мая 2026 г. № 144-ФЗ “О внесении, [<u>https://www.garant.ru/products/ipo/prime/doc/414178334/</u>](https://www.garant.ru/products/ipo/prime/doc/414178334/)

157. Как ограничиваются сверхурочные работы в течение года, [<u>https://www.hr-director.ru/article/67510-kak-ogranichivayutsya-sverhurochnye-raboty-19-m11</u>](https://www.hr-director.ru/article/67510-kak-ogranichivayutsya-sverhurochnye-raboty-19-m11)

158. С 1 сентября увеличивают норму сверхурочной работы, [<u>https://www.consultant.ru/document/cons_doc_LAW_517274/60140c172ca38cb2977943b33e6bbb0b4b55aefc/</u>](https://www.consultant.ru/document/cons_doc_LAW_517274/60140c172ca38cb2977943b33e6bbb0b4b55aefc/)

159. Сверхурочная работа при суммированном учете рабочего, [<u>https://www.tspor.ru/article/1635-sverhurochnaya-rabota-pri-summirovannom-uchete-rabochego-vremeni</u>](https://www.tspor.ru/article/1635-sverhurochnaya-rabota-pri-summirovannom-uchete-rabochego-vremeni)

160. Оплата сверхурочной работы после 01.09.2026 \| Трудовое право, [<u>https://www.garant.ru/consult/work_law/2272807/</u>](https://www.garant.ru/consult/work_law/2272807/)

161. Обозначение предпраздничного дня в табеле, [<u>https://xn--80akibcicpdbetz7e2g.xn--p1ai/questions/view/176277</u>](https://xn--80akibcicpdbetz7e2g.xn--p1ai/questions/view/176277)

162. Положение о табельном учете рабочего времени, [<u>http://www.tfrosnou.ru/files/rosobrnadzor/common/docs/2018/5-polozheniye_o_tabelnom_uchete_rabochego_vremeni.pdf</u>](http://www.tfrosnou.ru/files/rosobrnadzor/common/docs/2018/5-polozheniye_o_tabelnom_uchete_rabochego_vremeni.pdf)

163. ТАБЕЛЬ учета рабочего времени 31.07.2017 7, [<u>https://glavkniga.ru/forms/konsultation/tabel_T_13.pdf</u>](https://glavkniga.ru/forms/konsultation/tabel_T_13.pdf)

164. Каков срок хранения табеля учета рабочего времени?, [<u>https://nalog-nalog.ru/kadrovye_dokumenty_i_obrazcy/kakov_srok_hraneniya_tabelya_ucheta_rabochego_vremeni-nn/</u>](https://nalog-nalog.ru/kadrovye_dokumenty_i_obrazcy/kakov_srok_hraneniya_tabelya_ucheta_rabochego_vremeni-nn/)

165. Сроки хранения документов (таблица): правила и исключения, [<u>https://glavkniga.ru/situations/k502360</u>](https://glavkniga.ru/situations/k502360)

166. В соответствии со статьей 402 Перечня типовых управленческих, [<u>https://base.garant.ru/483505460/</u>](https://base.garant.ru/483505460/)

167. Автоматизация загрузки табеля в 1С:ЗУП, [<u>https://br1c.ru/projects/avtomatizatsiya/avtomatizatsiya-zagruzki-tabelya-v-1s-zup/</u>](https://br1c.ru/projects/avtomatizatsiya/avtomatizatsiya-zagruzki-tabelya-v-1s-zup/)

168. Внешняя обработка для загрузки табеля из Excel в 1С ЗУП, [<u>https://buhexpert8.ru/voprosy/voprosy-1s-zup/vneshnyaya-obrabotka-po-zagruzke-tabelej.html</u>](https://buhexpert8.ru/voprosy/voprosy-1s-zup/vneshnyaya-obrabotka-po-zagruzke-tabelej.html)

169. Формат EnterpriseData \| Стандарты и форматы, Обмен данными, [<u>https://v8.1c.ru/tekhnologii/obmen-dannymi-i-integratsiya/standarty-i-formaty/format-enterprisedata/</u>](https://v8.1c.ru/tekhnologii/obmen-dannymi-i-integratsiya/standarty-i-formaty/format-enterprisedata/)

170. Положение о работе с персональными данными: образец, [<u>https://www.sekretariat.ru/article/211417-polojenie-o-rabote-s-persdannymi-20-m4</u>](https://www.sekretariat.ru/article/211417-polojenie-o-rabote-s-persdannymi-20-m4)

171. Статья 312.3 ТК РФ. Особенности порядка взаимодействия, [<u>https://assistentus.ru/tk-rf/statya-312-3/</u>](https://assistentus.ru/tk-rf/statya-312-3/)

172. Мониторинг действий сотрудников: что можно по закону в 2026, [<u>https://kontur.ru/aegis/blog/84053-monitoring_deystviy_sotrudnikov</u>](https://kontur.ru/aegis/blog/84053-monitoring_deystviy_sotrudnikov)

173. С 1 сентября ужесточены требования к оформлению согласия, [<u>https://www.1cbit.ru/blog/s-1-sentyabrya-uzhestocheny-trebovaniya-k-oformleniyu-soglasiya-na-obrabotku-personalnykh-dannykh/</u>](https://www.1cbit.ru/blog/s-1-sentyabrya-uzhestocheny-trebovaniya-k-oformleniyu-soglasiya-na-obrabotku-personalnykh-dannykh/)

174. Documentation: 19: 9.15. UUID Functions - PostgreSQL, [<u>https://www.postgresql.org/docs/current/functions-uuid.html</u>](https://www.postgresql.org/docs/current/functions-uuid.html)

175. Postgres row-level security - PermDock, [<u>https://www.permdock.com/docs/standards/postgres-rls</u>](https://www.permdock.com/docs/standards/postgres-rls)

176. PostgreSQL Row-Level Security Guide: Policies and Bypass, [<u>https://nhimg.org/postgresql-row-level-security-guide</u>](https://nhimg.org/postgresql-row-level-security-guide)

177. Overview - Model Context Protocol, [<u>https://modelcontextprotocol.io/specification/draft/basic</u>](https://modelcontextprotocol.io/specification/draft/basic)

178. MCP in 2026: What We Hoped vs. What Happened \| Pento AI, [<u>https://www.pento.ai/blog/mcp-in-2026-what-changed</u>](https://www.pento.ai/blog/mcp-in-2026-what-changed)

179. Stateless MCP Is Here: What the 2026-07-28 Spec Changes and, [<u>https://www.developersdigest.tech/blog/stateless-mcp-2026-spec-bun-fleet</u>](https://www.developersdigest.tech/blog/stateless-mcp-2026-spec-bun-fleet)
