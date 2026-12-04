# Промпт для следующей сессии FlexCRM

Продолжи стабилизацию FlexCRM на ветке `improve/ci-stability`. Её база — `82819586085aea787c23b9f4cbf2b3fbb0f992e6`. Сверь изменения с фактическим результатом параллельной работы над `plan-new`, особенно с E11.4. Сохрани чужие коммиты и обоснуй каждое своё исправление в теле коммита. Обоснования и замеры предыдущей сессии доступны командой `git log --reverse --format='%h %s%n%b' 82819586..improve/ci-stability`. Для каждой правки используй `ctx locate`, `ctx slice` и §1–§2 её карточки.

## С чего продолжить

1. Согласуй публикацию ветки Proxyma `fix/mtls-schema-compatibility`. Коммит `163e6d84421370192457751f5c826af6a1de7546` построен поверх `508ac574`, принимает схему и клиентские сертификаты AI и сохраняет отсрочку с `DeferralReason::RateLimit` при занятом бюджете отправки. На PHP 8.6 и PostgreSQL 19 прошли 28 тестов пакета с 178 проверками, в том числе проверка взаимной аутентификации с ротацией ключа до отправки. Ветка FlexCRM `candidate/proxyma-mtls` закрепляет коммит и дерево Proxyma в `architecture/manifests/private-packages.json`. Когда коммит станет доступен из свежего клона поставщика, включи это изменение в `improve/ci-stability`. Если при публикации изменится SHA, сверь опубликованное дерево, обнови манифест и повтори установку и тест.

   AgenTools `8c3126d9` и KnowKit `1029ac9a` уже закреплены. Для Proxyma в lock-файле AI используется Composer `reference=config`. У кандидата расчёт по `packages/core/composer.json` и параметрам пути даёт то же значение `f95f18839f9cfc5b5357cc5b23480c2faeb966f4`. На PostgreSQL 19 подключение `tenant_ai_pxm` выбрало `ai_pxm` как текущую схему. После загрузки AI список дополнительных путей миграций был пуст.

   За время проверки `main` FlexCRM перешёл на `3a88c9d2`. В нём `apps/ai/config/proxyma.php` потерял `schema`, `proxy_client_certs` и `origin_client_certs`. Конфигурация проходит валидатор опубликованной Proxyma `508ac574` с нулём настроенных клиентских сертификатов, а `GostMtlsTransportConfig::prepare()` требует отпечатки сертификата и ключа. При объединении с этим `main` перенеси закрепление зависимости из коммита FlexCRM `5dde77a9` и восстанови настройки из `candidate/proxyma-mtls`. Их точный diff показывает `git diff 3a88c9d2 5dde77a9 -- apps/ai/config/proxyma.php`. Проверь конфигурацию GOST и загрузку AI. На локальном кандидате штатный `fetch-private --check` подтвердил 18 репозиториев, Composer установил 120 пакетов из lock, а BootTest AI прошёл 203 проверки. [Подготовка маршрута](../../modules/ai/ExternalEgress/src/Infrastructure/Proxyma/GostMtlsTransportConfig.php) · [Тест настроек GOST](../../modules/ai/ExternalEgress/tests/Security/ProxymaSsrfIpPinningAndGostMtlsTest.php)

   ```sh
   ai_cache=$(mktemp -d)
   APP_PACKAGES_CACHE="$ai_cache/packages.php" APP_SERVICES_CACHE="$ai_cache/services.php" \
     TEST_SERVICE_PATH=apps/ai tools/vendor/bin/phpunit --no-configuration \
     --bootstrap packages/testing/tests/unit-bootstrap.php --do-not-cache-result apps/ai/tests/Boot/BootTest.php
   ```
2. Проверь строгий тест RRULE с установленными зависимостями CRM. Он проходит все 10 утверждений для `Asia/Vladivostok`, затем PHPUnit возвращает `1` из-за `is_integer()` в `rlanvin/php-rrule` v3.0.0, `src/RRule.php:261`. Проверь доступность исправления у поставщика. Сохрани строгий режим PHPUnit.

   ```sh
   tools/vendor/bin/phpunit --fail-on-deprecation --display-deprecations --filter test_rrule_with_creator_timezone modules/crm/Tasks/tests/Unit/TaskRruleAndDurationSecondsTest.php
   ```

3. Сверь доказательства Phase 00 с реестром. Для Central и Files закреплены совместимые кандидаты Tariffler `6cedbc6c` и Vaulter `0b065ea0`. Для приёмки нужны подписанная квитанция, доверенный открытый ключ и подтверждение, что тег Tariffler `v0.1.0` указывает на закреплённый коммит. Их проверяет `tools/bin/verify-phase00-release-receipt`.
4. Проверь доставку блоков AI в Messenger по E10.2. AI использует `knowkit/chatom` для истории и ответов. Типизированные узлы `agentools/chatom` собирает Messenger. Отправитель передаёт `run_id`, `thread_id`, `message_id` и `blocks`, получатель ожидает `channelId`, `clientMessageId` и `blocksJson`. `thread_id` может равняться ID запуска. Пространство `default` из обработчика также отвергает привязанный `PgMemberlessChat`. Найди подтверждённую привязку к каналу и пространству Messenger, проверь права на канал и сохранение структурированного документа через реальный обработчик. Нынешний тест AI подменяет получателя функцией. [Отправитель](../../modules/ai/AgentRuntime/src/Infrastructure/ChatomWireBridgeAdapter.php) · [Обработчик Messenger](../../modules/messenger/Messenger/src/Application/Actions/AppendStructuredBlocksAction.php)
5. Закрой требования E11.4. `tools/bin/sync-cells --check --require-ast-facts` на этой базе сообщает об отсутствующих выгрузках Messenger и Feed. Проверь свежесть и девять коллекторов для всех шести клеток. Корневой `phpunit.xml` принудительно включает `CHASSIS_UNIT_TEST=1`. Проверь, что интеграционные запуски ParaTest из `tools/bin/gate` используют интеграционный bootstrap и настоящую PostgreSQL 19. Рабочий пример есть в [CI workflow](../../.github/workflows/ci.yml). Критерии приёмки перечислены в [карточке E11.4](../phases/phase-11-prod-runtime-and-release-gate/E11.4-full-12step-acceptance-gate-354tests-oci-slsa-and-double-review.md).

6. Проверь обе внутренние интеграции с Proxyma на штатных настройках Wire.

   - В строительной вертикали вызов `AiGatewayProxymaClient::verify()` с действительным контекстом CRM завершается до сети с `Undefined property: WireContext::$companyId`. Клиент и обработчик AI читают `companyId/companyMode`. В объекте `WireContext` этим полям соответствуют `scopeId/scopeMode`. Сохрани проверку компании при переходе на действующие поля и проверь отправку и сверку статуса через публичный клиент. [Клиент CRM](../../modules/verticals/Construction/src/Infrastructure/Egress/AiGatewayProxymaClient.php) · [Обработчик AI](../../modules/ai/ExternalEgress/src/Presentation/Wire/ProxymaWireController.php)
   - Feed подписывает запрос к `ai.proxyma.deliver_webhook` от имени `feed` с заголовком `FlexCrm-Context-Sig` и полями `company_id/company_mode`. На штатном маршруте AI этот запрос вернул HTTP 401 `invalid_signature`. Запрос от `feed`, подписанный с ожидаемыми AI заголовком `FlexCrm-Signature` и полями `scope_id/scope_mode`, вернул HTTP 403 `forbidden_issuer`. Обработчик и контракт вебхука разрешают отправителя `comms`. Сверь формат с утверждённым контрактом N−1 и проверь доставку подписанным запросом из Feed с сохранением ограничений на компанию и аккаунт. [Конфигурация Feed](../../apps/feed/bootstrap/FeedFeaturesServiceProvider.php) · [Обработчик вебхука](../../modules/ai/ExternalEgress/src/Infrastructure/Proxyma/WebhookProxymaWireEndpoint.php) · [Контракт](../../contracts/ai/wire-proxyma-webhook.json)

## Финальная приёмка

GitHub Actions проверяет PR и изменения в `main` на PHP 8.6 и PostgreSQL 19. Полная приёмка запускается вручную из `main` после успешных быстрых проверок. Проверь регистрацию группы раннеров и окружения `flexcrm-acceptance`, доступ к доверенным зеркалам, PostgreSQL 19 с тестовыми ролями, Redis, PgBouncer и закреплённой версии Packman через `FLEXCRM_PACKMAN_BIN`. В `FLEXCRM_SUPERVISOR_STATE_DIR` нужны утверждённые `preflight-baseline.json` и `contracts-n1-baseline.tar`. Подготовь `FLEXCRM_RELEASE_EVIDENCE`, `FLEXCRM_ATTEST_ED25519_KEY_FILE` и, если переиспользуешь серию проверок, соответствующий кандидату `FLEXCRM_ACCEPTANCE_BATCH`.

На подготовленном раннере выполни полный gate для принятого коммита.

```sh
CANDIDATE_SHA=$(git rev-parse HEAD) FLEXCRM_PROFILE=m1-mvp tools/bin/gate --mode=full --receipt-out=/tmp/gate.json
```

Приложи квитанцию для этого SHA, результаты всех 12 шагов, сравнение контрактов с утверждённым N−1 и сверку полного набора файлов и идентификаторов тестов без пропусков и дублей. Между `47ff495a` и базой ветки в `apps`, `modules`, `packages` и `tools` число PHP-файлов выросло с 3008 до 4859, а `*Test.php` — с 354 до 540. Ожидаемый набор определи по Git для принимаемого SHA. Если шаг завершился ошибкой, сохрани код выхода, название шага и его квитанцию.
