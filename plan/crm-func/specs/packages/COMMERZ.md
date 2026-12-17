# Commerz. Склад, заказы и строгий пересчёт

[Операции F7](../api/F07.md) · [Магазин и возврат F8](../api/F08.md) · [Фиксация версий](AUDIT.md#проверенные-git-ревизии)

На pin `ac7044d4cdcc866d4e66193e8e21aa86983a30df` и main `8496d124f3e31c0c8c063cb5296a76b090432ef3` количества типизированы целыми. FlexCRM передаёт `Quantity` строкой, переводит её в целые складские единицы только по точному коэффициенту каталога и отдаёт 422, если преобразование требует округления или переполнит диапазон. Прямые дробные количества по этому профилю недоступны. `StockLevelView` выдаёт `onHand`, `reserved`, `safetyStock` и `version`. Последняя хранится у Commerz и меняется вместе с уровнем.

- `StockLevels::count(CountStock $command)` сверяет `expectedOnHand` с количеством в уже заблокированном `LevelRow`. Новый результат возвращается через `StockLevelView`, повтор по тому же `IdempotencyKey` — через квитанцию. Это сравнение защищает от перезаписи изменившегося количества, но промежуточный приход и расход могут восстановить исходное количество при другой версии.
- `Checkout::place(PlaceOrder $command)` принимает `CartId` и стабильный ключ. При создании заказа его `OrderPlacement` резервирует складские позиции по `order:{id}` внутри записи заказа. FlexCRM сверяет существующий резерв и опасные исходы с Commerz. Ключевой `Fulfillments::create(CreateFulfillment $command)` расходует относящуюся к отгруженным позициям часть резерва. После него `ship` работает с тем же `FulfillmentId`. Возврат товара проверяет `Returns::receive`, возврат средств — `Refunds::issue/recordEvent/reconcile`.
- `QuoteSnapshotStore` при переходе конверсии фиксирует исторический снимок принятого предложения в `sales.quote_snapshots`: на стороне совместимости запись идёт в `crm.crm_quote_snapshots`. `sales.deal_quote_snapshots` — текущая проекция сделки через `SyncDealQuoteSnapshotAction` из `commerce.quote.synced.v1`. При сверке конверсии запрашивается исходный quote ID/API и соответствующий исторический снимок. Текущая проекция может уже показывать другую ревизию.

## Условная доработка для строгой проверки версии F7.6

Для обязательного `expectedVersion` при проведении пересчёта пакет должен сравнивать версию и `expectedOnHand` в одном locked state. До квалификации этого выпуска строгая операция проводится только в режиме предпросмотра, а доступные на текущем контракте операции работают в его целочисленной ветке. Для этой доработки отдельное UI или изменение схемы не требуется.

Предлагаемое обратно совместимое API — необязательный последний параметр `CountStock::__construct(..., ?int $expectedVersion = null)`. Версия равна `StockLevelView::version` из перепроверенного снимка. Параметр допускает 0. Существующий DDL `2026_10_10_100002_create_commerz_stock_level_tables.php` задаёт начальную версию 0. При `null` прежняя подпись, идемпотентный fingerprint, результат и ошибки сохраняются. При наличии версии включить её в fingerprint. В существующей locked closure сверить on-hand и версию перед изменением количества и перед записью результата no-op. При расхождении версии вернуть типизированное `inventory.stale_stock_version` (409), оставив существующий `inventory.stale_stock_count` для расхождения количества. Адаптер отображает разрешённый повторный предпросмотр. ID и значения других складов в ответ не включаются.

```php
$levels->count(new CountStock(
    item: $item,
    location: $location,
    counted: $observedUnits,
    expectedOnHand: $preview->onHand,
    idempotencyKey: $lineKey,
    expectedVersion: $preview->version,
));
```

Пути относительно `~/projects/packages/commerz`. Изменить `packages/inventory/src/Stock/Data/CountStock.php`, `packages/inventory/src/Stock/Internal/DatabaseStockLevels.php`, `packages/inventory/src/Errors/Enums/InventoryErrorCode.php`, `packages/inventory/src/Errors/InventoryProblemDefinitions.php`, `packages/inventory/resources/contracts/php-api.json`, `packages/inventory/resources/contracts/error-codes.json`, `packages/inventory/CHANGELOG.md`. Создать `packages/inventory/src/Stock/Exceptions/StaleStockVersion.php`. Добавить проверки в `packages/inventory/tests/Feature/Stock/StockLevelsTest.php` и `packages/inventory/tests/Feature/Stock/LedgerConcurrencyTest.php`. `StockLevels` и `StockLevelView` сохраняют подписи. PHP-only расширение, Vue, TS и CSS остаются у адаптера.

Запустить `composer test` и `composer test:pg` у владельца. Проверить на PostgreSQL конфликт после движения A→B→A, версию no-op, два конкурирующих пересчёта, повтор одного ключа и отказ для того же ключа с другой версией. Отдельно воспроизвести квитанцию команды, сделанной старой версией пакета, без расширенного параметра. После публикации проверить полный commit/tree, синхронизировать checkout и квалифицировать обновление манифеста и lock-файлов потребителя по [порядку поставки](../ECOSYSTEM.md#поставка). Строгую ветку F7.6 открыть только после проверки опубликованного SHA. Другие операции Commerz в этом плане используют существующий контракт.

## Обязательный контроль состава цены перед заказом

[F7.8 · пакет](../../phases/phase-07-commerce/F7.8.md) · [F7.9 · потребители](../../phases/phase-07-commerce/F7.9.md) · [F8.3 · оформление](../../phases/phase-08-sites/F8.3.md) · [пример двух котировок](../../examples/packages/checkout.json)

База выпуска для F7.9 — совместимая ветка от закреплённого `ac7044d4cdcc866d4e66193e8e21aa86983a30df`. На этой ревизии публичный `Checkout` содержит только `place`. Путь записи — `OrderPlacement::place` → `prepare` → `transact` → `write`. Удалённая `main` `8496d124f3e31c0c8c063cb5296a76b090432ef3` включает `placeGroup` и новый `OrderPlacement::checkout`. Она также включает `2026_12_02_000001_create_commerz_order_groups.php`. В main даже обычный `place` через `MultiOrderPlacementCoordinator::claim` требует `cmz_cart_placements`. Каталог tenant этого отношения не содержит. Поэтому выпуск с неизменным DDL должен происходить от совместимой ветки. Порт digest в main для обеих её ветвей может пройти отдельную приёмку владельца, после которой Commerz main потребует самостоятельной квалификации хостовой схемы.

`Carts::quote(CartId): QuoteResult` возвращает `fingerprint` входа и списка стадий. Он не фиксирует результат расчёта. На базовом pin `packages/sales/src/Checkout/Internal/OrderPlacement.php` в prepare получает актуальную котировку до транзакции и сравнивает `expectedTotal`. Внутри once блокируется корзина, проверяется версия, затем используется подготовленный Placement. Первая цена 9 000 и доставка 1 000 могут превратиться в 8 500 и 1 500. Сумма остаётся 10 000. Согласие на первую разбивку не подтверждает вторую.

Проект публичного добавления в `Commerz\Sales\Checkout\Data`, PHP only. Новые TS props, слоты, CSS и миграции пакета не требуются. Создать неизменяемый тип `AcceptedQuoteDigest` с `fromQuote(QuoteResult $quote): self`, `fromString(string $wire): self` и `value(): string`. Формат `v1:` и 64 строчных hex. Добавить в конец конструктора `PlaceOrder` необязательный `?AcceptedQuoteDigest $expectedQuoteDigest = null`. Для `Checkout::place` обновить throws и сохранить прежние вызовы без поля.

```php
$quote = $carts->quote($cartId);
$digest = AcceptedQuoteDigest::fromQuote($quote);
// Восстановить согласованный серверный снимок по quoteRef до вызова worker.
$order = $checkout->place(new PlaceOrder(
    cart: $cartId,
    expectedTotal: $quote->total,
    idempotencyKey: $key,
    actor: $actor,
    expectedQuoteDigest: $digest,
));
```

Сравниваемые значения получать из защищённого серверного снимка показа. В обработчике подтверждения или в worker запрещено заменять их новым расчётом. Нормализовать через существующий `Commerz\Operations\Fingerprint::of` на явно собранной v1-проекции, с фиксированным порядком полей. Строки сортировать по стабильному lineId, повторы отклонять. Для каждой включать sellable ref, quantity, unitPrice и pricePerUnit при измеримом товаре, subtotal, taxIncluded, список скидок и налогов с источником, ставкой и суммой, total, признак подарка, promotion ID и selling plan. На уровне заказа включить methodCode, carrier, цену доставки и taxIncluded, deliveryAdjustments, orderAdjustments, taxLines, применённые коды, currency, total, dueNowAmount и remainingBalanceAmount. Суммы задавать парой minor и ISO, коллекции с неопределённым порядком сортировать по полному набору нормализованных значений. Отсутствие доставки кодировать явным null. Не включать время расчёта, имя, адрес человека или срок жизни токена. Cart ID, store, channel, плательщика, вариант получения и tenant отдельно проверяет host при восстановлении quoteRef.

1. До открытия транзакции вычислить digest именно подготовленного `Placement->quote`. В receipt fingerprint добавлять `expected_quote_digest` только при переданном значении. При null сохранять старые сериализованные данные ключа без нового поля. Не использовать вычисленный новый digest как часть ключа повтора.
2. В `OrderPlacement::write` после блокировки и сверки версии, до первой записи заказа, сравнить digest команды и подготовленной котировки. При наличии K этот путь проходит внутри callback `receipts->once`. Без K исполняется тот же guard. При отличии бросить новый `QuoteCompositionChanged` без закрытых полей. CRM отображает 409 с требованием пересмотра, без конвертации, заказа и резерва. При 202 до выполнения worker отразить конфликт в статусе, показать новый расчёт и потребовать новый K. Сетевых обращений под lock нет. На базовом pin guard вызывается из `write` после блокировки и проверки версии корзины, в том числе при вызове без ключа. Для отдельного порта в main guard применяется внутри общего `checkout` перед ветвлением single/group.
3. Старый успешный K и то же подтверждение возвращают прежний результат. Тот же K с заменённым digest вызывает конфликт fingerprint. Проверить конкуренцию с изменением позиции, смену налога при том же итоге, товары разных валют, отсутствующую доставку и перестановку строк. При несовпадении CartVersion сохранить штатный CartChanged. Провести регрессию старого B2B клиента и отказ чтения заказа чужой компании.
4. Выпуск проходит [общий порядок](../ECOSYSTEM.md#поставка) отдельно от F1.7. Для хоста F7.9 обновляет Commerz только после подтверждения полного SHA, Git tree и чистой установки Central и CRM. Кандидат обязан сохранять прежнюю обязательную схему, включая путь обычного `Checkout::place` в обоих контурах. До переключения обоих потребителей и worker новый checkout закрыт. При откате прекратить приём, сверить уже записанные намерения на новой версии и оставить совместимое чтение.

### Поставка для Central и CRM

F7.8 отдаёт один commit на ветке совместимости. Новая ошибка `sales.quote_composition_changed` регистрируется как 409 через `QuoteCompositionChanged`, `SalesErrorCode`, `SalesProblemDefinitions` и сгенерированный `packages/sales/resources/contracts/error-codes.json`, вместе с `php-api.json`. У ошибки нет чувствительных полей. Пакетные пути реализации приведены в F7.8. Поставка включает существующие пакеты всех потребителей из того же commit. Central и CRM используют общие `core`, `catalog`, `pricing`, `promotions`, `sales`, `stored-value` и тестовый `testkit`. CRM дополнительно закрепляет `b2b`, `inventory`, `shipping` и `subscriptions`. В обоих приложениях Composer использует path-репозитории, материализованные по одному SHA из манифеста. Изменения lock ограничены согласованными ссылками пакетов и необходимыми параметрами разрешения, проверка идёт из чистого клона.

F7.9 после F7.8 и F1.7 квалифицирует совместимость обеих ячеек и только затем является входным условием F8.3. Проверить старый PHP вызов без digest в Central и CRM, прежнюю квитанцию после обновления, no vendor migrations, прежний каталог и конкурентный отказ одинаковой суммы с другой разбивкой. Для строк с новым digest квитанция при повторе проверяется на совместимой версии worker. Условное расширение `CountStock` для строгой ветви F7.6 отслеживается отдельно. Если тот же выпуск содержит и его, обе возможности проходят независимые проверки. Один лишь digest выпуска F7.8 строгий пересчёт не включает.
