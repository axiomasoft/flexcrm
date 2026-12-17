# SocKit. Транзакции публикации Feed

[Аудит ревизий](AUDIT.md) · [Протокол публикации](../api/async.md#publication-feed) · [Аудитория](../api/async.md#feed-audience) · [Граница проекта](../EDGE.md#feed-fence)

Порядок поставки — F5.7 публикует PHP SPI SocKit, F5.8 квалифицирует и закрепляет выпуск в Feed, F5.1 подключает его к публикации. До квалификации путь делегированной публикации закрыт. Пакету остаются его запросы, квитанции, состояния поверхностей и границы атомарности. FlexCRM передаёт проверенный контекст и исполняет локальную транзакцию через собственный runtime.

## Почему требуется выпуск пакета

На pin `893e143b083d26498cf36f423b24bb46efcf0028` и опубликованной main `a9f34a19b1eea8747e8622d9655c47276e449c5b` `Envelope` требует нулевую глубину транзакции на входе. До записи он вызывает `SurfaceInstances::current()` и `ReceiptLedger::context()`. Обе функции выполняют SQL без открытой транзакции. При lookup тот же порядок повторяется, затем защищённый результат читается через `ReceiptLedger::result()` с блокировкой строки. `PostTarget` при повторе проверяет видимость ресурса, а `Posts::result()` после записи и повтора читает конкретную ревизию.

`ConnectionResolverInterface` и расширение подключения Laravel позволяют подставить другой `Illuminate\Database\Connection`. Это подтверждает проба Feed с административным подключением. Подмена позволяет обернуть eager SELECT, однако `OwnerConnection::transaction()` сам вызывает begin и commit, не передавая callback хосту. `ScopeFacility` восстанавливает проверенный `ActiveScopeFrame`. `SafeTenantRuntime::run()` открывает и закрывает лексический кадр `TenantSqlTransaction::run()`, проверяет LOGIN через `PostgresIdentity`, устанавливает `TenantSqlGuard::within()` и очищает подключение через `ConnectionHygiene`. Перехват begin или один SQL CTE после begin не создаёт этот кадр. Пробы, которые используют административную роль или вызывают SQL вручную с готовыми GUC, не проверяют пакетную траекторию. Для F5.7 выбрать совместимую ветку от указанного pin. Сверить DDL и действующие квитанции до публикации.

## F5.7. Контракт владельца SocKit

Добавить опциональный публичный SPI `SocKit\Operations\Contracts\OwnerTransactionRunner`. Пакет передаёт выбранное им подключение, текущий `OperationHandle`, namespace при его наличии и замыкание с локальным SQL. SPI поддерживает два вида вызовов.

| Метод | Обязанность |
|---|---|
| `read(Connection $connection, OperationHandle $handle, ?CommandNamespace $namespace, Closure $read): mixed` | Исполнить короткую выборку и полностью материализовать результат перед выходом. Запрос может брать требуемый политикой локальный NOWAIT lock. Результат не переносит блокировку в следующий вызов. |
| `transaction(Connection $connection, OperationHandle $handle, ?CommandNamespace $namespace, Closure $write): mixed` | Один корневой callback на том же подключении. Для write и заблокированной квитанции обязателен READ COMMITTED. Транзакция включает квитанцию, запись, ревизию и события, которые уже атомарны в пакете. При исключении выполняется rollback с исходным исключением. |

Пакет проверяет routing и текущий handle до входа в callback. Защита цели, свежая авторизация, вызовы провайдеров и повторная проверка после ожидания остаются в `Envelope` снаружи транзакций. Внутри owner callback пакетные `current()` и локальные выборки используют уже открытое подключение. Подключение другого owner, вложенный callback и чтение после закрытия callback отклоняются. Locking read квитанции остаётся в `transaction`. Без binding SPI штатное поведение пакета сохраняется. Никаких изменений DDL, форматов ключей, публичных фасадов и ранее записанных квитанций.

Точные точки выполнения на базе pin.

| Путь в репозитории SocKit | Изменение |
|---|---|
| `packages/core/src/Operations/Contracts/OwnerTransactionRunner.php` | Новый нейтральный SPI без зависимостей от FlexCRM, GUC и имён ролей. |
| `packages/core/src/Operations/Internal/Storage/OwnerStorage.php`, `packages/core/src/Operations/OperationHandles.php`, `packages/core/src/Operations/Internal/Envelope/WorkerRuntime.php` | Передать один и тот же необязательный runner при построении owner storage в обычном контейнере и в rehydrated worker. Сохранить выбор подключения из panel storage. |
| `packages/core/src/Operations/Internal/Storage/OwnerConnection.php` | Передать callback существующей owner-транзакции в runner. Ввести локальный вызов для полной выборки. Внутри текущего owner callback использовать то же подключение без нового BEGIN и повторного разрешения текущего актёра. |
| `packages/core/src/Operations/Internal/Storage/SurfaceInstances.php`, `packages/core/src/Operations/Internal/Receipts/ReceiptLedger.php` | Выполнить внешние `current()` и `context()` через короткую транзакцию. `result()`, прием команд, lifecycle create и запись outbox уже проходят owner callback. |
| `packages/posts/src/Internal/PostStore.php`, `packages/posts/src/Internal/PostTarget.php`, `packages/posts/src/Posts.php` | Провести SQL в `retained()` и `row()` для `PostTarget`, а также чтение конкретной ревизии в `Posts::result()` через тот же read runner. Передавать фактическое исполнение запроса в callback. Вызовы audience и host target выполнить снаружи. Ветвь `row(lock:true)` использует активную owner-транзакцию. |
| `packages/core/resources/contracts/php-api.json` | Зафиксировать новый SPI в публичном контракте владельца. |

Проверки у владельца — `tests/Integration/Runtime/EnvelopeAtomicityTest.php`, `tests/Integration/Runtime/ReceiptConflictRecoveryTest.php`, `tests/Integration/Runtime/ReplayAuthorizationTest.php`, `tests/Integration/Runtime/SurfaceLifecycleTest.php`, `tests/Integration/Social/PostMutationTest.php`, `tests/Integration/Social/PostTargetTest.php`. Включить контрольный runner, который подтверждает нулевую глубину до вызова, одну транзакцию и один PDO в callback, откат до возврата ошибки и отсутствие удалённых вызовов под lock. Переключить scope между двумя последовательными reads и между commit и повтором. Прогнать прежний сценарий без runner, `composer test` и `composer test:pg`. Проверить published SHA и Git tree по [порядку поставки](../ECOSYSTEM.md#поставка).

## F5.8 и F5.1. Подключение в FlexCRM

F5.8 в `modules/feed/Feed/src/Infrastructure/SocKit/FeedOwnerTransactionRunner.php` реализует оба callback через `SafeTenantRuntime::run()` на полученном `pgsql`. Зарегистрировать runner в `modules/feed/Feed/src/Infrastructure/SocKit/SocKitBindings.php`. Проверить, что `Envelope`, owner storage, Feed и локальный fence видят тот же объект подключения и PDO. Существующий `SqlGuardChain` применяется в полном объёме. Для чтения, подготовки поверхности, публикации и восстановления в обоих режимах scoped и holding_all отказать при отсутствии binding, несовпадении LOGIN, подмене role ID, аккаунта, активной компании или binding generation. Передать разрешённые GUC через `ScopeContext::extensionGucs` и стандартный `TenantSqlTransaction`. Предварительное чтение с `feed.active_publication_tx_v1()` использует обычный READ COMMITTED, поскольку SQL берёт `FOR NO KEY UPDATE NOWAIT`. После возврата или ошибки транзакция и все локальные значения закрыты. Жизненный цикл подписанного кадра охватывает несколько SQL callback. Сам runner не меняет этот кадр и не переподключает PDO.

F5.1 восстанавливает исходное намерение и проверенный `FeedAccess` средствами ранее подготовленного кадра F5.8. В текущем Feed `CellTenantRuntimeFactory` проверяет cell binding. В F5.8 для будущей делегированной публикации зарегистрировать product participant с `ScopeFacility` и смонтировать проверенный `ResourceDescriptor` из доверенного маршрута развёртывания как `tenant:database`. Сверить signed route, фактическое подключение, tenant binding и поколение до активации. Использовать `TenantRuntime::run()` на одно задание. Держать проверенный `ActiveScopeFrame` до возврата из фасада и host commit. При отсутствии доказанного маршрута публикация закрыта. Текущий `FeedWorkerScope::forCompany()` создаёт контекст фоновой доставки без пользователя и роли. Делегированная публикация восстанавливает оба идентификатора из заново проверенного полномочия.

Контекст публикации включает актуальную активную компанию, в том числе при holding. `SocKitActor` подтверждает `service:feed-publisher` с исходным `on_behalf_of`, а `SocKitAudience` использует роль этого пользователя и точную привязку поверхности. Текущие `SocKitResourceAuthority::resolve()` и `recheck()` закрыты. Рабочий путь должен разрешить только подтверждённую цель из `PostStore::host()`, закрепить поколение и выполнить в `recheck()` локальный SQL на том же подключении. При повторе пакет дополнительно проверяет доступность созданного post через `PostTarget`. Для уже совершённого package effect разрешить чтение этому worker в пределах точного intent, пока внешняя выдача и рассылка ждут host commit. Это право не распространяется на других пользователей, намерения и артефакты.

Перед первым publish должна существовать живая `SurfaceInstance` точного kind/host/incarnation. Проверить owner provisioning всех четырёх поверхностей. Если экземпляр ещё не создаётся существующим владельцем, использовать публичный `SurfaceInstances::create()` в отдельно авторизованной команде с собственным ключом и отдельной узкой политикой lifecycle. Обычный `posts.create` не создаёт instance, а SQL фикстура с готовой строкой не квалифицирует provisioning. Завершённую квитанцию разрешить читать с `FOR UPDATE` по исходному intent и запретить переписывать после settlement. Для department дать узкий SELECT `sck_post_revisions` по тому же допуску и post ID из подтверждённой квитанции. `Posts::result()` выполняет это чтение до возврата ID вызывающему, поэтому GUC host commit с ID ещё недоступен. Сверить SELECT, INSERT, UPDATE и row-lock под `feed_worker`, включая отказ чужой установки и неверного поколения.

Пакетный callback заканчивается раньше следующего сетевого вызова и host commit. Host commit отдельно проходит `FeedDatabase` и `SafeTenantRuntime`, сверяет lease, подтверждённую квитанцию, действующую роль и проекцию. `PgFeedPublication::enrollTargets()` выполняется внутри этого же host commit после `post_meta`; разрешены только аттестованные адресаты из `feed_announcement_audience_v1` и уникальная пара post/user. Сбой enrollment откатывает host projection и следующий повтор сверяет прежнюю квитанцию SocKit. Для holding enrollment закрыт. Проектный fence держится на подключении каждого соответствующего commit.

<a name="runner-profiles"></a>

### Кому принадлежат изменения

Полный набор файлов [F5.8](../../phases/phase-05-views/F5.8.md) совпадает с §2 карточки. Три проверки новой композиции дополняют интеграционный тест с реальным логином Feed.

| Действие | Файл F5.8 |
|---|---|
| EDIT | `architecture/manifests/private-packages.json` |
| EDIT | `apps/feed/composer.lock` |
| CREATE | `modules/feed/Feed/src/Infrastructure/SocKit/FeedOwnerTransactionRunner.php` |
| EDIT | `modules/feed/Feed/src/Infrastructure/SocKit/SocKitBindings.php` |
| EDIT | `modules/feed/Feed/tests/Integration/CompanyFeedSocKitPostgresTest.php` |
| CREATE | `apps/feed/tests/Feature/Feed/OwnerTransactionRunnerTest.php` |
| EDIT | `modules/feed/Feed/src/Infrastructure/SocKit/SocKitGate.php` |
| EDIT | `apps/feed/bootstrap/FeedTenantBoundaryServiceProvider.php` |
| CREATE | `apps/feed/bootstrap/FeedPublicationScopeFacility.php` |
| EDIT | `packages/runtime/src/Tenancy/CellTenantRuntimeFactory.php` |
| EDIT | `packages/runtime/tests/Unit/ScopeFacilityReentrancyTest.php` |
| CREATE | `packages/runtime/tests/Unit/CellTenantRuntimeFactoryTest.php` |
| EDIT | `modules/feed/Feed/src/Infrastructure/SocKit/SocKitActionAuthorizer.php` |
| EDIT | `modules/feed/Feed/src/Infrastructure/SocKit/SocKitActor.php` |
| EDIT | `modules/feed/Feed/src/Infrastructure/SocKit/TariffGatedActionAuthorizer.php` |

В F5.8 фабрика принимает дополнительную пару параметров с сохранением прежнего вызова. В [F5.1](../../phases/phase-05-views/F5.1.md) повторно открыть два места из F5.8. В `modules/feed/Feed/src/Infrastructure/SocKit/SocKitBindings.php` подключить профили подготовки и публикации. В `modules/feed/Feed/src/Infrastructure/SocKit/FeedOwnerTransactionRunner.php` проверять выбор локальных GUC по подписанному кадру каждого профиля. Подготовка поверхности ограничена нужным host и командой lifecycle. При публикации и восстановлении сверять исходный intent, компанию, actor и ключ. Профиль чтения F5.8 не получает права записи. Для каждого нового профиля проверить взаимные отказы, очистку контекста и сохранение действующего чтения.

Полный перечень файлов публикации задан в §2 [F5.1](../../phases/phase-05-views/F5.1.md). В `modules/feed/Feed/src/Infrastructure/Repositories/PgFeedEvents.php` передать обязательный nullable аргумент `$eventCompanyId` по [правилам адресации](#event-scope). Проверить совместимость `modules/feed/Feed/src/Application/Ports/FeedEvents.php` и сохранить публичную сигнатуру published. В F5.1 изменить `modules/feed/Feed/src/Infrastructure/SocKit/SocKitResourceAuthority.php`. Для недостающего owner provisioning создать `modules/feed/Feed/src/Infrastructure/SocKit/EnsureFeedSurface.php`. Роли, защита завершённой квитанции и department SELECT входят в миграцию F5.1. Использовать уже запланированные `SocKitActor.php`, `SocKitAudience.php`, `SocKitPostStore.php`, `SocKitPolicies.php`, `PgFeedPublication.php` и `PublicationRecoveryTest.php`.

Приёмка на PostgreSQL 19 с настоящим `feed_worker` и `feed_runtime`. Для company, holding, department и обычной группы пройти открытие живой поверхности, `Posts::create()`, потерю ответа между package и host commits, `Posts::lookup()`, один host commit и повтор. Для компании, группы и отдела проверить запись адресатов вместе с host post и откат обоих при сбое enrollment. Для холдинга подтвердить отсутствие целей. Для проекта повторить оба порядка fence. Фиксировать по каждому SQL-этапу роль, глубину транзакции и проверку привязки без вывода секретов. При подменённой компании или роли проверить отказ до выдачи ресурса, receipt или подтверждения отсутствия. Два задания подряд на одном процессе, исключение и обрыв соединения проверяют очистку scope и транзакций. SQL-пробы проверяют гранты и RLS. Запуск фасадов проверяет сквозной путь.

<a name="scope-frame"></a>

## Поставить проверенный контекст до проекта

[Задача пакета](../../phases/phase-05-views/F5.7.md) начинается после F0.2. [Адаптер F5.8](../../phases/phase-05-views/F5.8.md) поставляется после опубликованного SHA и F1.7. Он нужен для проверки границ при подготовке группы в [F2.2](../../phases/phase-02-collaboration/F2.2.md). Публикацию и выдачу адресатам включает только [F5.1](../../phases/phase-05-views/F5.1.md). Это устраняет зависимость ранней проверки группы от ещё не созданного API публикации. [Последовательность локальных и внешних вызовов](../../examples/packages/sockit-runner.json).

В [нейтральной фабрике](../../../../packages/runtime/src/Tenancy/CellTenantRuntimeFactory.php) расширить `buildRuntime(Closure $bindingResolver, ?Closure $databaseResolver = null, ?ParticipantDeclaration $databaseParticipant = null)`. Оба аргумента отсутствуют либо переданы вместе. Для текущих вызовов сборка идентична прежней. В дополнительном варианте сохранить исходную проверку account, incarnation, routeRevision и `CellTenantBindingFacet`. После неё получить через `$databaseResolver(Selection, Purpose, CellTenantBinding): ResourceDescriptor` дополнительный facet `tenant:database`. Проверить тип, запретить замену binding capability. Вызвать register до compile. Проверять обязательность facet через `PhaseContext::require` в [ScopeFacility](../../../../packages/runtime/src/Tenancy/ScopeFacility.php). В шасси нет идентификатора конкретной ячейки или политики компаний.

У [провайдера Feed](../../../../apps/feed/bootstrap/FeedTenantBoundaryServiceProvider.php) создать отдельный профиль обработки для операций SocKit с проверенным выбором database participant. Участник FeedPublicationScopeFacility аналогично [шаблону CRM](../../../../apps/crm/app/Tenancy/OrgScopeFacility.php) возвращает декларацию Product, делегирует prepare/activate/restore/verify штатной ScopeFacility под собственным ключом контейнера. Использовать привязку развёртывания Feed с проверенной подписью маршрута, текущим поколением восстановления и ожидаемым логином для назначения HTTP либо queue. Дескриптор не десериализовать из команды. Привязка на уровне аккаунта не заменяет проверку роли пользователя в компании. Отсутствие доверенной привязки закрывает вызов. Старый системный исполнитель не получает делегацию.

Процесс открывает один кадр Tenant на вызов операции и использует конкретную активную компанию автора. Пакет выполняет локальные участки в неперекрывающихся транзакциях. Реализация read и transaction передаёт полученное подключение и проверенный ScopeContext в [SQL runtime](../../../../packages/runtime/src/SafeTenantRuntime.php), сверяет глубину и идентичность подключения внутри callback. Если открытие кадра или выход с очисткой не удались, остановить обработку следующей команды в процессе. Выбрать другую организацию можно только после закрытия прежнего кадра.

При первом обращении к отделу пройти [отдельное создание поверхности](../../examples/db/feed-department-provisioning.sql) и [проверки границ](../../examples/db/verify-department-surface-provision.sql). [Публикация](../../examples/db/verify-standard-feed-worker.sql) использует другую команду и квитанцию. Восстановление требует чтения конкретной версии и квитанции с блокировкой, без права заменить её результат. При выдаче клиенту использовать авторизованную проекцию Feed. Успех SQL-примера не доказывает вызов фасада PHP.


<a name="post-result"></a>

## Переход от пакета к выдаче

На закреплённой ревизии у `packages/posts/src/Data/PostResult.php` есть `operation`, `publication` и `visibility`. Действующий [SocKitPostStore](../../../../modules/feed/Feed/src/Infrastructure/SocKit/SocKitPostStore.php) пытается получить `$result->resource`. Исправление в F5.1 требуется и для первого возврата, и для lookup.

| Полученный исход | Действие Feed |
|---|---|
| `isPublished()`, `operation->resource` указывает на post нужной панели, присутствует `operation->revision` | Проверить связь с прежним ключом и доступность именно этой ревизии, сохранить package ID из `operation->resource->id` и подтвердить проекцию |
| Подтверждена запись, но версия невидима или не опубликована | Не считать успешной публикацией, удержать от выдачи и рассылки, сверить состояние с владельцем. Не создавать другой post |
| Недоступная ревизия, ошибка чтения или обрыв после возможного commit | `uncertain`, действующий исполнитель проверяет исходный ключ и права. Терминальное отклонение подтверждать по сохранённой квитанции. Отсутствие результата после ошибки не доказывает отсутствие эффекта |
| `lookup` вернул null при успешном разрешении проверки отсутствия | При неизменных полномочиях допускается повтор с тем же namespace, actor, digest и K. При изменении области отказать до первого эффекта |


Проверка F5.8 ограничена `SurfaceInstances::get` на подготовленной фикстуре, операциями runner и контролем действующей авторизации. В SocKitGate сохранить проверку прежних методов, подтвердить разрешение нового SPI и используемую версию по согласованному manifest. При смене версии не оставлять жёсткое сравнение только с 0.1.0.0. На обоих путях runner до передачи управления work проверить `SHOW transaction_isolation` на том же write PDO. При значении, отличном от read committed, отменить транзакцию до предметного эффекта. Уровень задаётся настройкой подключения при развёртывании. Переключать его посреди транзакции после проверки binding нельзя.

Первичная квалификация F5.1 охватывает `SurfaceInstances::create`, `Posts::create`, `Posts::lookup` и используемые ими проверки версии. Для отдела передать `service:feed-surface-provisioner` и исходного пользователя, namespace `<account>/flexcrm.social/feed.surfaces/sockit.surfaces.create`, отдельный устойчивый K создания, `SurfaceInstances::digest(handle, 'create')`, expectedRevision=null и incarnation=1. Повторно проверить существующий экземпляр. Удалённый или архивированный экземпляр этой операцией не восстанавливать.

Поток и многозаписное чтение проходят через [PgFeedStream](../../../../modules/feed/Feed/src/Infrastructure/Repositories/PgFeedStream.php) и [PgFeedPublication::readMany](../../../../modules/feed/Feed/src/Infrastructure/Repositories/PgFeedPublication.php) в штатном кадре. `Posts::readMany` до построения handle самостоятельно ищет поверхности. Такой вызов в этот путь не включать. При появлении потребителя потребуется отдельный адаптер чтения до handle с подтверждёнными панелью и actor и проверка двух выборок `guardedViewMany`. Обычная квалификация по наличию метода этого не доказывает.


<a name="surface-admission"></a>

## Права на действия с поверхностью

У [SocKitActionAuthorizer](../../../../modules/feed/Feed/src/Infrastructure/SocKit/SocKitActionAuthorizer.php) сейчас отдельная ветка для доставки, далее разрешаются только posts.read и posts.create. [SocKitActor](../../../../modules/feed/Feed/src/Infrastructure/SocKit/SocKitActor.php) берёт FeedAccess из Request и в CLI умеет восстанавливать только comms-social. Эти факты ограничивают возможность проверить runner существующей командой.

| Работа | Конкретное изменение и тест |
|---|---|
| F5.8 | В SocKitActor для current/access/reResolve передавать активный FeedAccess из проверенной делегации, с provenance Worker и проверкой on_behalf_of исходного пользователя. Авторизовать `sockit.surfaces.get` только для существующей поверхности активной компании при доступе к точной панели, установке, host и членстве, действующем назначении и `soc.feed.enabled`. Под feed_runtime использовать исходного пользователя. Под feed_worker отдельное доверенное задание с делегацией чтения. Уровень транзакции на входе 0. Не выдавать разрешения публикации этим контекстом. Проверить чужой host, подложный request, истёкший контекст и comms-social. Передавать роль дальше через действующий TariffGatedActionAuthorizer без привилегированного исключения |
| F5.1 | Для `sockit.surfaces.create` подтвердить отдельный профиль подготовки и право на инициализацию именно выбранного типа и host. Восстановить principal подготовки и пользователя. Проверить отказ в публикации этим профилем, отказ профилю публикации в lifecycle и перекрёстный отказ между отделами. Для posts.create отдельный principal публикации, а для чтения результата проверка точного намерения. Оба профиля сохраняют тарифную проверку. При утрате кадра не возвращать comms-social как запасного субъекта |


<a name="event-scope"></a>

## Активная компания и адресат события

Для чтения, подготовки поверхности, создания поста и восстановления квитанции проверять binding, режим, actor, роль и **непустую активную компанию**. При делегировании сверять её с проверенным исходным полномочием, при наличии намерения также с `origin_company_id`. Включая `holding_all`, независимо от имени профиля. При несовпадении запрещены чтение, вызов work, повтор и завершение. [Пример контекста](../../examples/db/verify-standard-feed-context.sql) и [отказы](../../examples/db/verify-holding-feed-scope.sql).

| Значение | Компания, группа, отдел | Холдинг |
|---|---|---|
| Выбор в Tenant | Аккаунт A | Аккаунт A |
| `ScopeContext::scopeId`, `flexcrm.company_id` и `origin_company_id` публикации | Активная компания B | Та же B в видимых компаниях |
| `flexcrm.company_mode` | `scoped` | `holding_all` при действующем полномочии |
| `feed.publication_target_id` при обработке | B, подтверждённая группа или отдел компании B | A |
| `company_id` у цели и `scopeId` конверта outbox | B | NULL |
| `origin_scope_type` и `origin_scope_id` события | `company`, B | `account`, A |
| Подтверждение ознакомления | По правилам поверхности | Недопустимо, число целей 0 |

Сегодня [PgFeedEvents::publish](../../../../modules/feed/Feed/src/Infrastructure/Repositories/PgFeedEvents.php) строит конверт из активного scope. В F5.1 оставить сигнатуру `published(FeedAccess $access, FeedPost $post)`. После проверки принадлежности и target взять адресат через [FeedPost::company](../../../../modules/feed/Feed/src/Contracts/FeedPost.php). В приватный publish сразу после ScopeContext передавать обязательный `?string $eventCompanyId`. Сформировать аргумент `scopeId` из него, а стандартный тип и ID источника события выбрать по сопоставлению выше. Для остальных вызовов передать прежний `$scope->scopeId`, сохранить явный источник entity для голоса. Поля активной роли и автора публикации оставить из проверенного контекста. Не создавать другой ScopeContext ради маршрутизации. Отдельно сверить подписчиков и повтор с тем же post ID. [Сравнение в PHP](../../examples/scope/feed-event.php) проверяет построение конверта, [SQL-пример](../../examples/db/verify-standard-feed-worker.sql) записывает событие под реальным логином. Оба испытания требуют последующей проверки через изменённый PgFeedEvents.

