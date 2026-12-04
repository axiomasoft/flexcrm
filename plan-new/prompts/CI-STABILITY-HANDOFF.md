# Промпт для следующей сессии FlexCRM

Продолжи стабилизацию FlexCRM на ветке `improve/ci-stability`. Её база — `82819586085aea787c23b9f4cbf2b3fbb0f992e6`. Сверь изменения с фактическим результатом параллельной работы над `plan-new`, особенно с E11.4. Сохрани чужие коммиты и обоснуй каждое своё исправление в теле коммита. Обоснования и замеры предыдущей сессии доступны командой `git log --reverse --format='%h %s%n%b' 82819586..improve/ci-stability`. Для каждой правки используй `ctx locate`, `ctx slice` и §1–§2 её карточки.

## С чего продолжить

1. Проверь запуск AI с совместимой ревизией Proxyma. AgenTools `8c3126d9` и KnowKit `1029ac9a` уже закреплены. Composer 2.11.3 на PHP 8.6.0 принимает lock-файлы всех шести клеток. Чистая установка AI дала 120 пакетов, Messenger — 110. На закреплённой Proxyma `508ac574` загрузка AI останавливается на `proxyma.schema`, валидатор также отвергает настройки клиентских сертификатов. На ревизии `15538d97` тест запуска AI проходит 203 проверки с тем же конфигом. В этой ревизии отсутствует исправление `send_budget_unavailable` из `508ac574`. Для штатного запуска нужен опубликованный коммит Proxyma, который поддерживает клиентский mTLS и возвращает `ExecutionDeferred` с `DeferralReason::RateLimit` при занятом бюджете отправки. Проверь оба контракта у поставщика перед обновлением SHA, дерева и lock-файла AI.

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

## Финальная приёмка

GitHub Actions проверяет PR и изменения в `main` на PHP 8.6 и PostgreSQL 19. Полная приёмка запускается вручную из `main` после успешных быстрых проверок. Проверь регистрацию группы раннеров и окружения `flexcrm-acceptance`, доступ к доверенным зеркалам, PostgreSQL 19 с тестовыми ролями, Redis, PgBouncer и закреплённой версии Packman через `FLEXCRM_PACKMAN_BIN`. В `FLEXCRM_SUPERVISOR_STATE_DIR` нужны утверждённые `preflight-baseline.json` и `contracts-n1-baseline.tar`. Подготовь `FLEXCRM_RELEASE_EVIDENCE`, `FLEXCRM_ATTEST_ED25519_KEY_FILE` и, если переиспользуешь серию проверок, соответствующий кандидату `FLEXCRM_ACCEPTANCE_BATCH`.

На подготовленном раннере выполни полный gate для принятого коммита.

```sh
CANDIDATE_SHA=$(git rev-parse HEAD) FLEXCRM_PROFILE=m1-mvp tools/bin/gate --mode=full --receipt-out=/tmp/gate.json
```

Приложи квитанцию для этого SHA, результаты всех 12 шагов, сравнение контрактов с утверждённым N−1 и сверку полного набора файлов и идентификаторов тестов без пропусков и дублей. Между `47ff495a` и базой ветки в `apps`, `modules`, `packages` и `tools` число PHP-файлов выросло с 3008 до 4859, а `*Test.php` — с 354 до 540. Ожидаемый набор определи по Git для принимаемого SHA. Если шаг завершился ошибкой, сохрани код выхода, название шага и его квитанцию.
