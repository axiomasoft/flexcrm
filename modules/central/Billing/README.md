# Выгрузка учёта Billium в AiFina

AiFina читает факты, сверяет остаток и подтверждает курсор напрямую на подписанном API продавца в Rust Billium. FlexCRM передаёт в AiFina только самостоятельные документы CRM по `core.finance.document_ready.v1`. Курсор этих документов и курсор Billium независимы.

## Выставление и погашение счёта в Rust Billium

Для согласованного изменения тарифа оператор может выставить счёт и проверить поступивший платёж через [BilliumInvoiceWorkflow](src/Infrastructure/Vendors/Billium/BilliumInvoiceWorkflow.php). Поддержан один продавец, положительные строки с уже рассчитанным налогом и один полный платёж без возвратов и зачётов. Для пакета `pack:ai_credits_1m` выдача выполняется один раз в той же транзакции, что и погашение. Смешанные продавцы, неположительные строки и другие размеры пакетов требуют отдельного расчёта. Команды не вызывают платёжного провайдера.

1. Получите обе закреплённые версии командой `tools/bin/fetch-private --only=billium` и установите зависимости Central по Composer lock. Выполните штатную миграцию Central [bind_billium_invoice_settlement](../../../apps/central/database/migrations/2027_01_02_000001_bind_billium_invoice_settlement.php). Она добавляет поля подтверждения и уникальные индексы в таблицу счетов под действующими политиками RLS. Исторические записи не становятся подтверждёнными.
2. В однопродавцовом Rust Billium включите `host_operations.receivables` и назначьте внешний источник подтверждений. Задайте окружение `BILLIUM_ENVIRONMENT` (`test` или `live`) и параметры из [конфигурации](../../../apps/central/config/billium_ledger.php). Укажите HTTPS origin, tenant, installation, seller, идентификаторы ключей и публичный ключ сервера в hex. Монтируйте клиентский Ed25519 seed через `BILLIUM_LEDGER_CLIENT_SEED_FILE`. Путь к файлу должен быть абсолютным.
3. В `BILLIUM_LEDGER_ACCOUNTS_FILE` укажите абсолютный путь к локальному JSON-объекту. Ключ — UUID аккаунта FlexCRM. Значение содержит согласованные `billingAccountRef`, `customerRef` и `sourceAuthority` продавца. Файл принадлежит администратору установки. Запрос покупателя не может назначить эти значения.
4. Создайте и подтвердите черновик через `billing.amendment.create_draft`. Возьмите из ответа UUID существующего счёта и SHA-256 предложения без префикса. Уточните текущую ревизию назначения в приложении и согласуйте `intent` с исполнителем платежа. Оператор запускает команды из корня репозитория.

```sh
php apps/central/artisan billing:billium-invoice issue "$account" "$invoice" "$quoteHash" "$intent" --base-revision="$revision"
php apps/central/artisan billing:billium-invoice settle "$account" "$invoice" "$quoteHash" "$intent" --base-revision="$revision" --payment-operation="$operation"
```

Опустите `--base-revision`, когда у предложения нет базовой ревизии. Между командами исполнитель должен подтвердить поступление денег в Billium по тому же `intent`, а Billium должен распределить платёж на обязательства счёта. `operation` берётся из подтверждённой операции исполнителя.

- `issue` привязывает предложение, внешнего покупателя, источник и intent до первого HTTP-запроса. [SignedInvoiceLedger](src/Infrastructure/Vendors/Billium/SignedInvoiceLedger.php) вызывает `recordObligation` по строкам, `createInvoice`, `issueInvoice` и `declareSettlementIntent` с политикой `pro_rata_open/1`. Каждый повтор использует исходные ключи. Черновик хранится как `pending`, после подтверждения выпуска и intent — как `unpaid`.
- `settle` проверяет подписанный `readAllocationDistribution` по счёту, источнику и операции. Требуются полная сумма в нужной валюте, совпадение каждой строки и её основания, статус `paid`, отсутствие удержаний и расхождений. Только после этого расходуется предложение, ставится `settled` и сохраняется местное подтверждение [SubledgerJournalWriter](src/Infrastructure/Outbox/SubledgerJournalWriter.php). Повтор после успешного расчёта отклоняется. Уникальный индекс блокирует повторное использование операции, в том числе для другого счёта.
- При тайм-ауте выпуска повторите `issue` с неизменными параметрами для того же `pending` в пределах срока предложения. При отсутствии распределения повторите `settle` после сверки. Если 15 минут истекли либо возникает конфликт, сверьте квитанции и остаток в Billium вручную. Не выпускайте второй счёт и не начисляйте кредиты вручную. Для возвратов и отмен после выпуска нужна отдельная операция в Billium.

## Граница переноса

Страница заказа `CheckoutOrders` отдельно хранит ссылку для оплаты и операцию провайдера. Они сами по себе не подтверждают поступление, поэтому не запускают выдачу. Постоянное автоматическое подключение провайдера и обработчика наблюдений остаётся задачей интегратора.

**Продавец со смешанной записью пока не готов к полной выгрузке.** [SaasBillingServiceProvider](src/Infrastructure/SaasBillingServiceProvider.php) сохраняет активные зависимости от старой версии PHP Billium. [Манифест](../../../architecture/manifests/private-packages.json) закрепляет версии отдельно. Для вывода старого SDK нужны следующие переходы.

| Активная операция | Что требуется для переключения |
| --- | --- |
| [Цикл расписания](src/Infrastructure/Schedule/BilliumScheduleAdapter.php) | Выборка наступивших списаний с курсором, версия строки и защита от отмены при материализации. Для `ensureOccurrence` нужны явные ревизия, порядковый номер и сведения для расчёта. |
| [Потребление](src/Infrastructure/Usage/BilliumUsageFactV2Ingester.php) и [закрытие окна](src/Infrastructure/Usage/BillableFeedRelayAdapter.php) | Подтверждение `factDigest`, цепочка исправлений, подписанный манифест, поколение и контрольная позиция источника. Принятие одной строки не закрывает окно. |
| Исполнение платежа, реквизиты продавца, архив уведомлений и 54-ФЗ | Настройка реальных драйверов через host SPI, привязка маршрута, обработка наблюдений, повторов и неопределённых результатов. |
| Документы, налоговые снимки, исправления, взыскание и возвраты | Перенос хранения, фискальных подтверждений, проверок доступного остатка и заморозки прав. Переключать каждую операцию с одним владельцем записи. |

Локальные записи [PgInvoiceRepository](src/Infrastructure/Persistence/PgInvoiceRepository.php) и история PHP не переносятся в Rust командой `--backfill-accounting`. Согласуйте, кто передаёт деньги в учёт, до включения `accounting_observed_payments`. Факты в Rust записываются при обработке команд, когда для них включена выгрузка.

## Подключение продавца на Rust Billium

1. Остановите прежние обработчики выгрузки и подтверждений. Проверьте незавершённые доставки. В CRM старые задания журнала расчётов выводятся из отправки в `dead_letter`. Код `aifina.billing_export_uncertain` указывает на возможную отправку до переключения. Для него и для `aifina.billing_export_retired` требуется ручная сверка по идентификатору операции. Не отправляйте запись повторно и не переносите номер локального курсора в Billium.
2. Настройте `accounting_subscriber` и привяжите ключ AiFina к владельцу в `owner_keys`. У действующей подписки сохраните владельца, поколение и позицию. Для новой выполните `openClosed`, затем `assign` с `expectedGeneration` равным `"0"`. Передайте AiFina поколение из результата. При смене владельца используйте `freeze` и `assign` по [инструкции Billium](https://github.com/axiomasoft/billium/blob/main/docs/operations/server.md#ack-owner).
3. Используйте [контракт подписчика](https://github.com/axiomasoft/billium/blob/main/contracts/openapi/accounting-export.json) на `/billium/v1/sellers/{sellerRef}/accounting/`. Подписывайте точный путь и параметры, проверяйте подпись ответа и область продавца. Получайте страницы через `GET facts`. После фиксации непрерывного участка в AiFina вызывайте `POST cursors/ack` с `billium.accounting.ack.v2`, `ownerRef`, `generation`, уникальным `attemptRef` и `ackedCursorSeq`. Поколение и позицию передавайте десятичными строками. При потере ответа запросите `GET cursors/ack/outcome?attemptRef=…`.
4. До запуска проверьте на тестовом продавце оплату и возврат, повторное чтение без повторной проводки и совпадение остатка по валюте на одном курсоре через `GET reconciliation/subledger-balance`. Для ранее записанных в Rust операций применяйте [процедуру восстановления истории](https://github.com/axiomasoft/billium/blob/main/docs/operations/server.md#accounting-backfill).
