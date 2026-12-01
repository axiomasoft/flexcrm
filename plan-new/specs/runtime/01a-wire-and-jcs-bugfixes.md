# S06.1a — Пофайловый ремонт `packages/wire`: подпись `request_rejection` 4xx, Nonce Replay, JCS и `FlexCrm-*`

> **Модульный срез спецификации:** [`../S06-RUNTIME-CI-AST-COLLECTORS-AND-DOCKER.md`](../S06-RUNTIME-CI-AST-COLLECTORS-AND-DOCKER.md) · **Верховная конституция:** [`../../DECISIONS.md`](../../DECISIONS.md)
> *Файл выделен для точечного чтения агентом-исполнителем без загрузки монолитной спецификации.*

---

## §0. База, границы и критерий завершения

Спецификация привязана к `47ff495ae1c5824052853809c060877bce775c79`. Номера строк ниже относятся к этому коммиту. Аудит составлялся для `276c957`. При расхождении исходное поведение определяет код `47ff495`, целевое поведение — `ADR-N04`, `ADR-N34`–`ADR-N37`, `CF-07`, `CF-08`, `CF-10`, `CF-13`, `CF-14`, `CF-20`. [DECISIONS.md](file:///home/vostrikov/projects/flexcrm/plan-new/DECISIONS.md) · `Аудит надёжности` · `Аудит архитектуры, §4` · [Синтез CI и runtime](file:///home/vostrikov/projects/flexcrm/plan-new/artifacts/09-synthesis-migrations-ci-prod-runtime.md)

| Проверенная величина | Значение на `47ff495` |
|---|---:|
| Отслеживаемые файлы `*Test.php` | **354** |
| `apps/` | 77 |
| `modules/`, включая вертикали | 220 |
| `packages/` | 50 |
| `tools/` | 7 |
| Уникальные файлы, выбранные PHPUnit-путями шагов 1, 8 и 11 в режиме `full` | **54** |
| Выборы файлов с повторами по этим путям | 135 |
| Из них файлов, выбираемых шесть раз | 15 |
| Из них Boot-файлов, выбираемых дважды | 6 |
| Клеточные файлы AST-фактов на диске | 4 из 6, отсутствуют `messenger.json`, `feed.json` |
| Зарегистрированные классы коллекторов | 9 |
| Настроенный уровень PHPStan | 5 |

Число 54 получено раскрытием директорий из `workspace::bootCheck()`, `workspace::unitChecks()`, шести `phpunit-unit.xml` и `suite::suiteChild()`. Это статически определённый выбор файлов. Успешное исполнение этих файлов имеющимися квитанциями не установлено. Числа `52/300` из синтеза к этому коммиту неприменимы. [gate](file:///home/vostrikov/projects/flexcrm/tools/bin/gate#L107) · [workspace](file:///home/vostrikov/projects/flexcrm/tools/bin/workspace#L398) · [suite](file:///home/vostrikov/projects/flexcrm/tools/bin/suite#L41)

**Критерий выпуска:** двенадцать успешных шагов `full`, полное совпадение обнаруженных и исполненных тестов, шесть полных наборов AST-фактов, ноль ошибок PHPStan и Deptrac, проверенные N−1-контракты, live-квитанция для конкретных SHA исходников и digest образов. Допуск переиспользования FPM child имеет дополнительное условие в §5.

Файловая система сессии доступна только для чтения. Поэтому спецификация приведена здесь. Файл [S06-RUNTIME-CI-AST-COLLECTORS-AND-DOCKER.md](file:///home/vostrikov/projects/flexcrm/plan-new/specs/S06-RUNTIME-CI-AST-COLLECTORS-AND-DOCKER.md) на момент проверки пуст. Локальный `php` — 8.3.37. Приведённые замены являются проектом реализации для PHP 8.6 / PG 19. Полный гейт, сборка образов и FPM-квалификация в этой сессии не выполнялись.

## §1. Пофайловая карта 19 исправлений

В столбце «Замена» сохранение имени метода означает сохранение его публичной сигнатуры, кроме явно указанных изменений. `I` в таблицах и SQL-фрагментах обозначает **один конкретный файл** `packages/outbox/database/migrations/integration_schema_installer.php`. `{$qSchema}` в SQL означает существующий результат `IntegrationSchemaInstaller::quoteIdent()`. [Установщик схемы](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php)

| № | Файл и строки HEAD | Замена | Обязательная проверка |
|---|---|---|---|
| 1 | `packages/wire/src/Server/WireKernel.php:56–80`, `packages/wire/src/WireProtocol.php:99–145,148–235,247–273,319–357`, `packages/outbox/src/Intent/IntentWorker.php:244–270`, `packages/outbox/src/Intent/RemoteCustodyEffectStore.php:232–259` | `badRequest(WireError)` → ответ об отказе, криптографически связанный с конкретной попыткой. Передача до создания `WireCall` описана в §1.1. | Подлинный постоянный отказ завершается без повторной отправки. Подменённый ответ, повреждение в пути, отсутствие подписи или ответ на другую попытку дают `Unknown`. |
| 2 | `packages/wire/src/WireProtocol.php:64–68,123–145`, `packages/wire/src/Signing/WireSignatureVerifier.php:11–37`, `packages/wire/src/Server/WireKernel.php:65–68,83–95` | После проверки подписи, audience, времени и тела один раз погасить nonce немутирующего вызова до авторизации и вызова обработчика. Мутации продолжают использовать PG command store. | Два одновременных чтения с одним подписанным nonce допускают ровно один handler. Повтор мутации с тем же idempotency key возвращает сохранённый результат. |
| 3 | `packages/wire/src/Client/CurlWireTransport.php:30–41,54–79`, `packages/wire/src/WireProtocol.php:73–96,129–132`, `packages/wire/src/WireOperation.php:11–25` | `send()` собирает опции по HTTP-методу, устанавливает `CURLOPT_NOSIGNAL`. Нормализацию пустого GET согласовать на отправителе и получателе. | Проверить реальные байты GET и POST, digest, метод, deadline `< 1000 ms` и отсутствие преобразования GET в POST. |
| 4 | `packages/wire/src/Jcs/JcsCanonicalizer.php:42–83`, `docker/php/runtime.ini`, `docker/app.Dockerfile:101–156` | Удалить обе записи `ini_set`. Установить `serialize_precision=-1` в конфигурации CLI/FPM и проверять настройку при форматировании binary64. | Векторы RFC 8785, `-0`, границы `1e-6`, `1e21`, Unicode, дубликаты ключей. Настройка процесса до и после исключения одинакова. |
| 5 | `packages/kernel/src/Database/StateMachineSqlGuard.php:20–24,32–49,80–145,167–215`, `packages/kernel/src/StateMachine/StateMachine.php:69–75`, `packages/runtime/src/RuntimeServiceProvider.php:27–30` | Удалить безусловный возврат при любом активном токене. Разрешение вычислять для каждой пары «физическая таблица, колонка» по верхнему frame и типу сущности. Проверять порядок выхода. | Переход A разрешает запись A. Запись защищённого состояния B, в том числе во втором операторе одного SQL, отклоняется. Вложенный B временно закрывает право A. |
| 6 | `packages/kernel/src/StateMachine/StateMachine.php:78–119` | `extractState(object): string` проверяет объявленные публичные методы без обязательных параметров. Для Eloquent читает загруженные атрибуты `status/state` через модель. | `Model::__call` не вызывается при поиске несуществующего геттера. Проверить backed enum, строку, скрытый метод, пустое значение и кастомный `stateReader`. |
| 7 | `packages/runtime/src/SqlGuardChain.php:32–36,46–59`, `packages/kernel/src/Database/StateMachineSqlGuard.php:167–171,199–215` | Сохранить wildcard по умолчанию, дополнить его явно зарегистрированными колонками. Передавать в разбор исходный SQL. | На новом соединении запрещено прямое изменение `status`, `stage_id`, `state`. После регистрации отдельной таблицы эта проверка продолжает работать для остальных. |
| 8 | `packages/runtime/src/Http/ContextRequestBoundaryMiddleware.php:25–103`, `packages/runtime/src/Tenancy/RecoveryGenerationFence.php:34–39`, `apps/crm/app/Tenancy/TenantRuntimeServiceProvider.php:82`, `apps/crm/public/index.php:14–15` | Переместить tenant boundary во front controller. `Kernel::handle` вызывается один раз. Настоящий `Response` проходит через Laravel pipeline. `send`, streaming и `terminate` выполняются внутри tenant frame. Проецировать ошибки через RFC 9457. | Внешнее middleware видит реальный 403/201 и заголовки. Поток и download читают данные своего tenant. Терминация ровно один раз, включая исключение при отправке. |
| 9 | `packages/kernel/src/Database/TenantSqlTransaction.php:42–53,60–64,84–106,114–168,195–253`, `packages/kernel/src/Database/TenantContextStatement.php:17,85–88`, `packages/wire/src/Server/WireKernel.php:89–95,103–112,141–143,184–189`, `packages/runtime/src/SafeTenantRuntime.php:29–37`, `packages/runtime/src/SqlGuardChain.php:63–82`, `packages/runtime/src/ConnectionHygiene.php:49–69` | Разделить активный frame и poison соединения. Устранить отдельные RTT для идентичности, timeout и лишнего unlock. Сохранить проверку смены PDO и backend, включая пойманную вложенную ошибку. | Считать SQL round-trip по трассе direct и pooled. После drift внешний `commit` и повторное использование заражённого объекта запрещены. |
| 10 | `packages/runtime/src/TenantSqlGuard.php:30–54,80–116`, `packages/runtime/src/SqlGuardChain.php:46–59`, `packages/runtime/src/SqlTokens.php`, `packages/kernel/src/Database/SqlMutationColumns.php:11–83` | `targets(Connection,array $tokens)` → `targets(Connection,string $sql)`. Разрешать имена физических отношений с учётом схемы. Метаданные RLS проверять до прикладной транзакции. | Алиас и имя колонки не считаются таблицей. Одноимённые таблицы разных схем различаются. После ошибки SQL первичный `SQLSTATE` сохраняется. |
| 11 | `packages/kernel/src/Scope/ScopeContext.php:115–123,181–202` | Канонизировать `visibleScopeIds` после проверки значений, до единственного присваивания readonly-свойству. | `['b','a','a']` и `['a','b']` дают одинаковую identity и PG array. Различающиеся множества отклоняются. |
| 12 | `apps/crm/app/Tenancy/OrgScopeFacility.php:40–48,73–121` | `prepare()` записывает подготовленный **объект frame** в `FrameState`, `activate()` публикует объект текущего frame, `restore()` возвращает предыдущий. Реализация ниже сохраняет текущий тип `OrgScopeFacility::ACTIVE`. | Повторное использование одного экземпляра facility, A → B → restore A, active → inactive, исключение в prepare. Совпадает идентичность предыдущего объекта. |
| 13 | `packages/runtime/src/ProgressHeartbeat.php:14–32`, `packages/runtime/src/Tenancy/TenantBindingAdapter.php:62–89,100–122,152–176`, `packages/outbox/src/Intent/IntentWorker.php:199–220`, `packages/kernel/src/Database/MigrationDownGuard.php:94–95,130–143`, `packages/testing/src/TestResourceGuard.php:36–40` | Разделить монотонный elapsed time и абсолютное время документа/БД. Разрешить только явно проверенные дополнительные PDO options. В двух оставшихся проверках подтверждения использовать `hash_equals`. | Сдвиг часов PHP, heartbeat после reboot, TTL в очереди перед отправкой, несовместимый PDO option, `null` и почти совпадающее подтверждение имени БД. |
| 14 | `I:1251–1316,1376–1388`, также завершение ack `I:1232–1245` | В `releasedelivery()` вернуть ключ события из `UPDATE ... RETURNING`, закрыть событие после последней терминальной доставки. Для конкурентных settlement сериализовать финальное решение на строке события. | Один out-of-order DLQ, соседняя pending-доставка, две одновременные последние доставки, уже закрытое событие и старые незакрытые строки. |
| 15 | `packages/runtime/src/Service.php:44–53`, `packages/outbox/src/Consumer/ConsumerDiagnosticsReader.php:25–53`, `I:1394–1430,1943–1975,1985–2015` | Сохранить контракт `/ready` и текущие поля диагностики. Выдать HTTP-ролям только `USAGE` схемы и `EXECUTE` агрегирующей `consumer_diagnostics_v1()`, если они входят в явный список readiness. | Под каждым из шести реальных runtime login `/ready` возвращает 200 на исправной инфраструктуре. Отказ БД даёт 503. Backlog не переводит сервис в 503. Worker API остаётся закрытым. |
| 16 | `I:1730–1772`, `packages/outbox/src/Intent/IntentRepository.php:50–108` | `transition_intent_v1` сохраняет входной ABI. После захвата строки проверить `lease_expires_at > clock_timestamp()` непосредственно при обновлении. | Истёкшая, пустая или заменённая lease возвращает `false`, в PHP возникает `CustodyCasConflictException`. Проверить истечение во время ожидания row lock. |
| 17 | `packages/outbox/src/Consumer/FencedConsumer.php:84–89,113,122–160,184–193,242–256,358–374`, `packages/outbox/src/Consumer/DeliverySettlement.php:175–181` | Использовать `$lease` во всех settlement, проверить `TransactionState::isOpen()` после handler и перед release. Отдельный `claimBatch` требует принадлежащую вызывающему lease. | Внешняя lease остаётся у владельца. Автозахваченная освобождается один раз. При сырой PDO-транзакции запрещены settlement и release на этом handle. |
| 18 | `packages/outbox/src/DirtySet/FaultIsolatedWorkerLoop.php:55–93`, `packages/outbox/src/DirtySet/WorkerStepResult.php`, `I:435–475,483–493` | Разделить отказ tenant и отказ Redis при claim/settle. В detach сохранять и восстанавливать оба session timeout на выделенном direct-соединении. | Redis недоступен до claim, во время complete и во время requeue. При ошибке `SET`, `ALTER` или последующей проверки настройки восстановлены либо соединение уничтожено. |
| 19 | `packages/outbox/src/Consumer/DeliverySettlement.php:157–159,175–181`, `packages/outbox/src/Intent/IntentWorker.php:271–277`, `packages/outbox/src/DirtySet/PhpRedisDirtySetClient.php:130–143`, `packages/outbox/src/DirtySet/RedisDirtySetCoordinator.php:26–80,160–186` | Хранить детерминированные коды и безопасные детали. Перейти на `EVALSHA` с однократной загрузкой после `NOSCRIPT`. Устранить повторный просмотр одних и тех же 512 записей. | PII отсутствует в БД и логах, тёплый cache использует `EVALSHA`, `SCRIPT FLUSH` восстанавливается, доступный tenant после 513 и 4096 занятых обслуживается. |

### §1.1. Wire, подписи и каноникализация

**1. Отказ до создания `WireCall`.** На HEAD `verifyRequest()` проверяет маршрут до HMAC, декодирует контекст и deadline до проверки подписи, а тело проверяет после неё. Поэтому механическая замена `badRequest($e)` на `response($call, ...)` некорректна: в этой ветке `$call` ещё не существует. Статус 400 от прокси также не доказывает исход мутации.

Ввести отдельный формат `envelope_kind=request_rejection` для отказа **до исполнения handler**. Поля `request_hash`, `problem`, `outcome`, `signature_hmac_sha256`. Для действующего протокола обычных ответов оставить `responseSigningString()` и обязательные `operation_id/input_hash/traceparent`. Для отказа подписывать точные полученные байты значимых полей, включая сырое тело. Это позволяет отличить отказ отправленному запросу от отказа запросу, изменённому в пути.

```php
private function rejectionRequestHash(WireRequest $r): string
{
    $parts = [$r->method, $r->path, $r->body];
    foreach ([
        $this->headers->context(),
        $this->headers->signature(),
        $this->headers->operationId(),
        $this->headers->deadline(),
        $this->headers->digest(),
        'Idempotency-Key',
        'Traceparent',
    ] as $name) {
        $value = $r->header($name);
        $parts[] = $value === null ? "\x00" : "\x01".$value;
    }

    $hash = hash_init('sha256');
    hash_update($hash, "wire-rejection-request/v1\0");
    foreach ($parts as $part) {
        hash_update($hash, pack('N', strlen($part)));
        hash_update($hash, $part);
    }
    return hash_final($hash);
}

public function rejectedRequest(WireRequest $request, WireError $error): WireResponse
{
    $result = $this->failure($error, $request->header('Traceparent'));
    $fields = [
        'envelope_kind' => 'request_rejection',
        'request_hash' => $this->rejectionRequestHash($request),
        'outcome' => WireOutcome::NotApplied->value,
        'problem' => $result->problem,
    ];
    $json = $this->jcs->canonicalize(json_encode($fields, JSON_THROW_ON_ERROR), true);
    $message = "wire-rejection/v1\n".$result->status."\n".hash('sha256', $json);
    $signature = $this->signer->sign($this->headers->localCell, $message);
    return new WireResponse($result->status, [
        'Content-Type' => 'application/json',
        'Cache-Control' => 'no-store',
        $this->headers->signature() => $signature,
    ], json_encode($fields + ['signature_hmac_sha256' => $signature], JSON_THROW_ON_ERROR));
}
```

В `WireKernel` в первом `catch (WireError $error)` вызвать `rejectedRequest($request, $error)`. В `verifyResponse()` после JCS-разбора и до обычной ветви `response` для `request_rejection` выполнить все проверки:

1. Допустимы ровно пять перечисленных полей. Отклонить повторяющиеся значимые HTTP-заголовки до сведения их к одному значению. Задать предел размера запроса до вычисления хеша.
2. Пересчитать подпись над четырьмя полями без подписи и фактическим HTTP status. Проверить ключ именно ожидаемой `remoteCell`.
3. Проверить `hash_equals($this->rejectionRequestHash($request), $envelope->request_hash)`, точный `NotApplied`, объект `problem`, его `status === $response->status`, типы `error_code`, `retryable`. Вернуть `new WireReceipt($operationId, $hash, new WireResult($response->status, WireOutcome::NotApplied, problem: $problem))`. Любая ошибка проверки проходит через существующий `unknown()`.
4. `NotApplied` относится к этой попытке. Если по тому же operation ID уже был неопределённый исход, окончательный статус брать из reconciliation удалённой стороны. Последующий отказ при admission сам по себе не аннулирует более ранний commit. В частности, обработку `IntentState::Uncertain` отделить от первой отправки, сохранить operation ID и idempotency key. Не считать `Unknown`, 408, конфликт in-progress, 429 и 5xx терминальным отказом.
5. Ввести поддержку чтения нового формата до включения его отправки по манифесту peer. У старого клиента незнакомая форма даёт безопасный `Unknown`. Включить обе версии в сравнение N−1. `invalid_json` и дубли ключей нормальный клиент обычно обнаруживает ещё в `request()`; серверную ветку тестировать отдельно.

**2. Read nonce.** Добавить `packages/wire/src/Server/ReadNonceStore.php` с методом `consume(string $issuer, string $audience, string $nonce, int $ttlMs): bool`. Redis-адаптер размещать в runtime/host. Одна атомарная команда `SET key 1 NX PX ttl`, без пары `EXISTS/SET`. Ключ — namespace протокола и SHA-256 от `issuer`, `audience`, `nonce`, соединённых `"\0"`. Вызов в `WireKernel` после `verifyRequest()` и до `scope()/authorize()`:

```php
if (!$call->operation->mutation) {
    $fresh = $this->readNonces->consume(
        $call->context->issuerCell,
        $call->context->audienceCell,
        $call->context->nonce,
        2 * WireSignatureVerifier::MAX_SKEW_MS + 1,
    );
    if (!$fresh) {
        throw new WireError('nonce_replayed', 409, 'Read request already admitted.');
    }
}
```

`MAX_SKEW_MS=30_000` допускает timestamp в будущем. TTL только 30 секунд оставляет открытый интервал. Ошибка хранилища даёт подписанный retryable 503 до handler. Redis работает с `noeviction`; после потери подтверждённых ключей при failover закрыть read-admission на оставшееся окно либо использовать надёжное общее хранилище с уникальным ключом. Новый сетевой вызов получает новый nonce. Внутренний повтор epoch-fence внутри одного `handle()` второй раз nonce не потребляет.

**3. cURL.** В `CurlWireTransport::send()` заменить создание массива непосредственно в `curl_setopt_array` на `$options = [...]`, убрать из него `CURLOPT_POSTFIELDS`, добавить следующее до вызова:

```php
if ($timeoutMs <= 0) {
    throw WireTransportException::timeout();
}
$options[CURLOPT_NOSIGNAL] = true;
if (!in_array($request->method, ['GET', 'HEAD'], true)) {
    $options[CURLOPT_POSTFIELDS] = $request->body;
} elseif ($request->body !== '') {
    throw new LogicException('A bodyless Wire method requires an empty transport body.');
}
$configured = curl_setopt_array($curl, $options);
```

Для GET/HEAD с пустым прикладным входом `WireProtocol::request()` подписывает каноническое `{}` и передаёт в `WireRequest` пустую строку тела. При приёме пустой транспортный ввод этих методов преобразуется в `{}` **только для вычисления входного JCS**. Отказаться от непустого ввода до отправки. Чтение с параметрами публиковать как канонический `POST /internal/v1/...` по CF-10. Проверить DNS backend финального образа для субсекундного deadline: `NOSIGNAL` сам по себе не ограничивает время синхронного DNS.

**4. JCS.** В `number()` заменить строки 49–59 следующим блоком, сохранив преобразование показателя степени и специальную ветвь `-0`:

```php
if (ini_get('serialize_precision') !== '-1') {
    throw new JsonException('JCS requires serialize_precision=-1.');
}
$shortest = json_encode($value, self::JSON_FLAGS);
```

В `runtime.ini` задать `serialize_precision=-1`, в FPM — `php_admin_value[serialize_precision] = -1`. CLI для тестов и экспорта фактов получает то же значение. Для wire-профиля с запретом float сохранить `StreamingJsonLexer::scan(..., true)`.
