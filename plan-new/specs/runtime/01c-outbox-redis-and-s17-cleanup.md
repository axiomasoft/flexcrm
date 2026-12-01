# S06.1c — Пофайловый ремонт `packages/outbox` (DLQ `published_at`, лизы, Lua cursor) и ликвидация всех 7 утечек `S17`

> **Модульный срез спецификации:** [`../S06-RUNTIME-CI-AST-COLLECTORS-AND-DOCKER.md`](../S06-RUNTIME-CI-AST-COLLECTORS-AND-DOCKER.md) · **Верховная конституция:** [`../../DECISIONS.md`](../../DECISIONS.md)
> *Файл выделен для точечного чтения агентом-исполнителем без загрузки монолитной спецификации.*

---

### §1.3. Outbox, fencing, Redis

**14. DLQ и конкурентные последние доставки.** В `releasedelivery()` добавить в `DECLARE` `v_event_id uuid` и `v_event_created_at timestamptz(6)`. Заменить строки 1307–1308:

```sql
RETURNING d.state, d.out_of_order_deferrals, d.attempts, d.event_id, d.event_created_at
     INTO v_new_state, v_deferrals, v_attempts, v_event_id, v_event_created_at;
```

После существующего `IF NOT FOUND` и до `RETURN QUERY SELECT true`:

```sql
IF v_new_state = 'dead_letter' THEN
    PERFORM 1
      FROM {$qSchema}.events e
     WHERE e.created_at = v_event_created_at AND e.event_id = v_event_id
       FOR UPDATE;

    UPDATE {$qSchema}.events e
       SET published_at = COALESCE(e.published_at, pg_catalog.clock_timestamp())
     WHERE e.created_at = v_event_created_at AND e.event_id = v_event_id
       AND e.published_at IS NULL
       AND NOT EXISTS (
           SELECT 1 FROM {$qSchema}.deliveries d
            WHERE d.event_created_at = e.created_at AND d.event_id = e.event_id
              AND d.state IN ('pending', 'leased')
       );
END IF;
```

Тот же последовательный `lock event → новый statement проверки остатка` применить к ack и терминальному fail. При `READ COMMITTED` отдельный statement после ожидания получает свежий snapshot. Один `UPDATE ... WHERE NOT EXISTS` в двух параллельных транзакциях может пропустить последнее завершение. Для более строгой изоляции обработать serialization failure повтором **локального settlement**. Добавление доставок должно синхронизироваться по той же строке события и соблюдать единый порядок блокировок. Данные HEAD исправить небольшими повторяемыми батчами под этим же lock, только для неопубликованных событий с существующими доставками, все из которых терминальны; отдельно сохранить исходную семантику событий без доставок.

**15. Readiness.** Добавить `array $readinessRoles = []` последним аргументом `install()`, `installSql()` и `buildOwnershipAndGrantsSql()`. Валидировать идентификаторы и передавать фактические runtime-роли из манифеста. Добавить группу `[$readinessRoles, ['consumer_diagnostics_v1()']]` в выдачу прав, включить эти роли в предварительный `REVOKE` и выдать `USAGE` схемы. Существующие worker/operator группы сохраняют права. На HTTP-роль не распространять весь `$workerRoutines`. SQL должен быть идемпотентным на уже установленной схеме. Публичная readiness может проецировать только `ready`; при сохранении текущего HTTP ABI диагностические счётчики доступны по внутреннему маршруту с прежней схемой ответа.

**16. Истечение аренды intent.** В definer после проверки допустимости перехода и до `UPDATE`:

```sql
PERFORM 1 FROM {$qSchema}.carrier_intents ci
 WHERE ci.id = p_id
 FOR UPDATE;
IF NOT FOUND THEN
    RETURN false;
END IF;
```

В `WHERE` действующего `UPDATE`:

```sql
AND ci.state = p_expected_state
AND ci.lease_token = p_lease_token
AND ci.fencing_token = p_fencing_token
AND ci.lease_expires_at > pg_catalog.clock_timestamp()
```

Сохранить `RETURN FOUND`, pinned `search_path`, `REVOKE PUBLIC`, owner и узкий EXECUTE. Не сравнивать с `v_now`, вычисленным до ожидания блокировки. `expire_submitting_intents_v1()` переводит брошенный `submitting` в `uncertain`. Потерявший fence воркер не исправляет запись без токена.

**17. Владелец worker lease.** В `consumeBatch()` четыре вызова получают `$lease`. На строках 133–139 и 185 использовать соответственно `TransactionState::isOpen($db)` и `!TransactionState::isOpen($db)`. Признак владения — `$workerLease === null` на входе. Внешнюю lease освобождает только вызвавший. На HEAD settlement подставляет поля самой доставки при `null`, поэтому утверждение «любой такой ack выполняется без fence» неверно. Изменение делает источник полномочия явным.

Для самостоятельного API заменить хвост `claimBatch()` с `int $limit = 50, ?WorkerLease $workerLease = null, int $leaseTtlSeconds = ...` на `int $limit, WorkerLease $workerLease, int $leaseTtlSeconds = self::DEFAULT_LEASE_TTL_SECONDS`. Удалить строки 250–256. Текущие вызовы из `claimsUntilDeadline()` уже передают lease. Публичный потребитель, которому нужен автоматический lifecycle, использует `consumeBatch()` либо новый `withClaimedBatch(..., Closure $settle)` с освобождением в `finally` **после** settlement. Выполнив release непосредственно перед возвратом массива deliveries, вызывающий потерял бы возможность их подтвердить. Смену публичной сигнатуры провести через версионированный API, если пакет имеет независимых N−1-потребителей.

**18. Выходы worker loop и detach.**

- Обернуть `claimAcrossShards()` и Redis settlement в отдельную границу отказа инфраструктуры. Исключение при `processAccount` или обнаруженная открытая TX сохраняют действующую ветвь tenant quarantine и `EX_TEMPFAIL`. Исключение Redis на claim/requeue/complete завершает текущий проход с `EX_TEMPFAIL`, без наложения tenant quarantine. Для тестового `exitHandler`, который возвращается, добавить `WorkerStepResult::infrastructureFailure(?string $accountId,int $exitCode)` и остановку в `runSlices()`. Никогда не возвращать `processed` после ошибки Redis.
- `complete() === false` и `requeueTail() === null` означают потерянный claim. Не учитывать их как успешное подтверждение. Inflight восстанавливается по TTL, потерянный hint — существующим sweeper. Повторный запуск не должен повторять подтверждённый внешний эффект.
- В `detachPartitionConcurrently()` использовать выделенный direct maintenance connection в autocommit, на котором весь вызов использует один PDO. До первого `SET` прочитать `current_setting('lock_timeout'), current_setting('statement_timeout')`. В `try` установить `2s/60s`, провести действующие проверки S09/S12 и detach. В `finally` восстановить **исходные** значения подготовленным `SELECT set_config('lock_timeout', ?, false), set_config('statement_timeout', ?, false)`. При неудачном восстановлении удалить соединение из pool и завершить операцию ошибкой с сохранением первичного исключения. После прерванного `CONCURRENTLY` обработать `pg_inherits.inhdetachpending` через `FINALIZE` до следующей попытки. Удаление detached partition по-прежнему требует custody/PITR admission.

**19. Детали ошибок и справедливость.** В `DeliverySettlement` сохранять разрешённый код, например `consumer_handler_failed`, и постоянную деталь `Consumer handler failed.`. Строковый `Throwable::getCode()` также не принимать без списка разрешённых кодов. В `IntentWorker` использовать `transport_exception` и `Remote transport failed before a verified receipt was available.`. Для удалённых `problem.error_code` использовать каталог или нейтральный fallback. Корреляция по operation/delivery ID. Обрезание до 512 символов не является редактурой.

В `PhpRedisDirtySetClient::evalLua()` после формирования `$allArgs`:

```php
$sha = sha1($script);
for ($attempt = 0; $attempt < 2; ++$attempt) {
    $client->clearLastError();
    try {
        $result = $client->evalSha($sha, $allArgs, count($keys));
        $error = $client->getLastError();
    } catch (\RedisException $failure) {
        $error = $failure->getMessage();
        if (!str_starts_with($error, 'NOSCRIPT ')) {
            throw $failure;
        }
        $result = false;
    }
    if ($error === null || $error === '') {
        return $result;
    }
    if ($attempt !== 0 || !str_starts_with($error, 'NOSCRIPT ')) {
        throw new RuntimeException('Redis script execution failed.');
    }
    if ($client->script('load', $script) !== $sha) {
        throw new RuntimeException('Redis script load failed.');
    }
}
throw new RuntimeException('Redis script unavailable.');
```

Повтор допустим после `NOSCRIPT`: сервер подтвердил, что скрипт не исполнился. Таймаут после отправки не повторять вслепую. Учитывать законный Lua `false` при пустой выборке. SHA-1 здесь — идентификатор скрипта в протоколе Redis.

В `CLAIM_LUA_SCRIPT` заменить проход `offset=0 .. 511` ограниченной обработкой due-members. Хранить score готовности отдельно от порядка, если действующий `tail` используется как последовательный ранг. Для реализации с ZSET времени готовности:

```lua
local candidates = redis.call('ZRANGEBYSCORE', KEYS[1], '-inf', nowMs,
                              'WITHSCORES', 'LIMIT', 0, 64)
for i = 1, #candidates, 2 do
    local member = candidates[i]
    local lease = tonumber(redis.call('ZSCORE', KEYS[2], member) or '0')
    local quarantine = tonumber(redis.call('ZSCORE', KEYS[3], member) or '0')
    local blockedUntil = math.max(lease, quarantine)
    if blockedUntil > nowMs then
        redis.call('ZADD', KEYS[1], blockedUntil, member)
    else
        local expiresAt = nowMs + inflightTtlMs
        redis.call('ZREM', KEYS[1], member)
        redis.call('ZREM', KEYS[3], member)
        redis.call('ZADD', KEYS[2], expiresAt, member)
        redis.call('HSET', KEYS[4], member, ARGV[4])
        return {member, candidates[i + 1], tostring(expiresAt)}
    end
end
return false
```

В той же версии скриптов `requeueTail` ставит due-time `nowMs + tailDelayMs`, без переноса ready tenant за максимальный срок чужого карантина. Для строгого FIFO при одинаковой миллисекунде хранить монотонный ранг в отдельной ready-очереди. `complete` проверяет прежний claim token; сигнал, пришедший во время lease, сохраняется. При заполненной странице из 64 заблокированных кандидатов повторно планировать просмотр shard без длительной idle-паузы. Приёмка измеряет верхнюю границу числа проходов и CPU Lua, включая случай, когда все кандидаты заблокированы.

## §2. Семь утечек нейтральности S17

| № | Файл и строки HEAD | Обязательная замена |
|---|---|---|
| S17.1 | `packages/wire/src/Signing/WireContext.php:17–18,49–66,88–89`, `packages/wire/src/Signing/WireContextHeader.php:14–42`, `packages/wire/src/Server/WireKernel.php:198–209`, `packages/wire/src/WireProtocol.php:64–68,332–343` | PHP-поля `?string $companyId, ScopeMode $companyMode` → `?string $scopeId, ScopeMode $scopeMode`; внутренние ключи `scope_id`, `scope_mode`. В kernel сопоставлять `$scope->scopeId !== $claim->scopeId` и `$scope->scopeMode !== $claim->scopeMode`. Product mapping вынести в host-кодек. |
| S17.2 | `packages/wire/src/Signing/WireHeaderConfig.php:12–34,51–68` | Конструктор → `__construct(string $prefix, string $localCell, array $cells, string $controlPlaneCell, string $signatureSuffix = 'Signature')`. Все клеточные значения обязательны, уникальны и валидны. Host загружает шесть ID, локальный ID и `central`. CF-10 требует целевые `FlexCrm-*` без встроенного `X-`; legacy именами управляет профиль peer. |
| S17.3 | `packages/outbox/src/Consumer/FencedConsumer.php:307–317`, `I:179–180,293–294,640,681,687,722,761,767,805,811,1028,1137` | В нейтральном результате claim читать `$data['scope_id']`. Event/carrier storage и параметры новых routines используют `scope_id`/`p_scope_id`. Перечень `origin_scope_type` предоставляет host. Удалить все перечисления `company/department/vertical` из нейтрального DDL. |
| S17.4 | `I:35–46,58–85,108–146,598–608,1928–2015` | Удалить `DEFAULT_ROLE_TO_CELL_MAP`. `install` и `installSql` требуют проверенный непустой `array $roleToCellMap` без fallback. Передать аргумент до optional-параметров либо через обязательный `IntegrationSchemaConfig`. Тем же объектом передать readiness/publisher/worker/operator grants и перечень origin types. Обновить все установщики и fixtures. |
| S17.5 | `packages/runtime/src/Tenancy/TenantRefBridge.php:11–18,32–35`, `apps/crm/tests/Feature/Tenancy/SafeTenantRuntimeL1L2Test.php:391–392` | `$vaulterHostUuid` → `$hostUuid`; `toVaulterHostUuid(): string` → `toHostUuid(): string { return $this->hostUuid; }`. Сохранить проверку UUIDv7 и исходного domain ref. Если нужен прежний публичный метод, его предоставляет адаптер клетки Files. |
| S17.6 | `packages/outbox/src/Intent/RemoteCustodyEffectStore.php:58–65,179–190,209–213,232–259`, `packages/outbox/src/Intent/CustodyEffectRepository.php:193–219`, `I:380,1780–1793,1881–1900` | Определить lifecycle эффекта у host. Для нейтральной операции использовать `pending_local, submitting, uncertain, completed, failed`. Через один policy передавать разрешённые состояния, начальное, успешные терминальные, неуспешные терминальные. Применить его в PHP CAS, definer CAS и CHECK. |
| S17.7 | `packages/runtime/src/RuntimeServiceProvider.php:19–25`, `packages/wire/src/Server/EpochFenceReaderInterface.php:10–21` | Перенести `packman.schema.auto_load_migrations=false` в самую раннюю конфигурацию каждого host и проверить после boot/cache. Нейтральный провайдер сохраняет `cache.serializable_classes=false`. Из интерфейса убрать имя `access.verify_epoch_fence_v1` и таблицы. Сигнатура `assertCurrent(ConnectionInterface $transaction, WireCall $call, AuthzSnapshot $snapshot): void` сохраняется. Конкретная PG-функция и восемь аргументов принадлежат адаптеру владельца `access`. |

### §2.1. Совместимость при раскатке

1. **Wire claims.** Внутри пакета `WireContext::claims()` всегда возвращает 16 канонических полей. Ввести `WireClaimsCodec::encode(array $canonical): array` и `decode(array $external): array`. N−1-кодек у host отображает пару `company_id/company_mode` взаимно однозначно. Проверку JCS и HMAC выполнять над **исходными внешними байтами**, переводить имена только для интерпретации. Отвергать смешанные имена, двойные значения и неизвестные поля. Подключить кодек и к `verifyResponseContext()`. Проверить подписи старый → новый и новый → старый. Также перенести все места создания `new WireHeaderConfig(...)`, включая текущие `comms` в модулях. Не выдавать один ключ подписи двум новым клеткам.
2. **SQL ABI.** PG не разрешает через `CREATE OR REPLACE FUNCTION` менять имя существующего входного параметра или структуру `RETURNS TABLE`. Для `publish_event`, `enqueue_outbox`, `claim_deliveries` выпустить v2 с нейтральными именами. N−1 wrappers держать в host migration. Раскатка `expand → backfill → verify → switch → contract`: добавить nullable `scope_id`, синхронизировать записи предыдущей версии, заполнить старые строки, проверить `scope_id IS NOT DISTINCT FROM legacy_column`, переключить readers/writers, только затем удалить legacy. Провести обновление на реальной копии N−1 с партициями, prepared statements, grants и существующими leases.
3. **Роли.** Канон содержит 33 фиксированные роли. Для шести клеток использовать префиксы `cp`, `crm_core`, `office_files`, `messenger`, `feed`, `ai_gateway`. Общие `comms_social_runtime/worker`, присутствующие на HEAD, не могут однозначно определить автора события. Сначала создать раздельные login/grants, обновить секреты и `apps/*/service.json`, затем переключить producer. Валидатор отклоняет одну роль, назначенную нескольким клеткам. Для каждого целевого каталога выдавать только требуемое подмножество прав. [Канон ролей](file:///home/vostrikov/projects/flexcrm/plan-new/DECISIONS.md#L22)
4. **Lifecycle effects.** На HEAD в `executeThreePhase()` буквально заданы только `mark_recorded` и `archive_failed`. `archive_pending/archive_completed` встречаются в DDL и SQL определения `completed_at`. Нельзя исправить только значения по умолчанию. Для действующих строк host хранит mapping по `effect_kind`, включая успешные `mark_recorded/archive_completed`. `completed_at` ставится только при переходе в успешное терминальное состояние. `uncertain` сохраняет operation ID, digest и возможность reconciliation. Никакого глобального SQL-переименования `archive_pending → completed`.
5. **SQL scope.** Идентификатор колонки, список origin types и GUC поступают из проверенного descriptor/config. Идентификатор допускается после `\A[a-z_][a-z0-9_]{0,62}\z` и quote identifier; значения передаются bindings. Для DDL список кодов получает отдельную строгую валидацию и SQL-quoting. Для nullable scope сравнение строго по `IS NOT DISTINCT FROM`. Продуктовый host устанавливает канонические `flexcrm.*`. Проверить одинаковые имена таблиц в разных схемах и строку с `NULL`.
6. **Проверка S17.** Сканировать пять `src/`, нейтральные migration installers, SQL-шаблоны, PHPDoc и SQL в heredoc. Собрать запретные FQCN, private-package names, роли, ID клеток и доменные токены из host manifest. Проверять границы токенов, например `deal` не должен совпасть со словом `ideal`. Добавить отдельную регрессию на каждую из семи строк таблицы. Для S21 проверить реальный список migration paths после boot всех шести клеток с обычной и закешированной конфигурацией.
