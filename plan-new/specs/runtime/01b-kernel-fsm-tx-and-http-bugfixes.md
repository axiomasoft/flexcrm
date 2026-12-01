# S06.1b — Пофайловый ремонт `packages/kernel` и `packages/runtime`: FSM SQL Guard, `TenantSqlTransaction` 1-RTT и HTTP Boundary

> **Модульный срез спецификации:** [`../S06-RUNTIME-CI-AST-COLLECTORS-AND-DOCKER.md`](../S06-RUNTIME-CI-AST-COLLECTORS-AND-DOCKER.md) · **Верховная конституция:** [`../../DECISIONS.md`](../../DECISIONS.md)
> *Файл выделен для точечного чтения агентом-исполнителем без загрузки монолитной спецификации.*

---

### §1.2. State machine, HTTP boundary и tenant transaction

**5 и 7. FSM.** Добавить в `StateMachineSqlGuard` константу `DEFAULT_PROTECTED_COLUMNS = ['*' => ['status', 'stage_id', 'state']]`. Отделить перечень защищённых колонок от разрешения конкретной сущности. Разрешения задаёт composition root как `array<class-string,array<string,list<string>>>` с ключами `schema.table`. На HEAD `fire()` передаёт `$entity::class`, поэтому сравнение этого значения с SQL-именем таблицы всегда ошибочно.

`StateMachineSqlGuard` и SQL hook должны использовать один объект реестра frame. Зарегистрировать его как singleton в процессе с очисткой на boundary. Убрать `static` с `WeakMap` и локального стека, внедрить один экземпляр в создателей `StateMachine` и `SqlGuardChain`. Для автономного `protectConnection()` использовать тот же экземпляр, на котором вызывается `runGuarded()`. В `leave()` до `array_pop()` проверять `gucName` верхнего frame и токен, переданный из `runGuarded()`. При ошибочном порядке отказать до изменения стека. При исключении сохранять исходную ошибку, помечать соединение poisoned, если восстановление GUC не удалось.

Замена раннего `return` на строках 172–174 и проверки внутри цикла:

```php
$stack = $db === null ? $this->localStack : ($this->connectionStacks[$db] ?? []);
$frame = $stack === [] ? null : $stack[array_key_last($stack)];

foreach (SqlMutationColumns::columns($sql) as ['table' => $table, 'columns' => $columns]) {
    $protected = $this->resolveProtectedColumns($table, $protectedTables);
    foreach ($columns as $column) {
        $column = strtolower($column);
        if (!in_array($column, $protected, true)) {
            continue;
        }
        $relation = $this->relations->qualifiedName($table, $db);
        $permitted = $frame !== null
            && ($db === null || $db->transactionLevel() > 0)
            && in_array($column, $this->permissions[$frame['entityType']][$relation] ?? [], true);
        if (!$permitted) {
            throw new DirectStateMutationException("Guard does not authorize {$relation}.{$column}.");
        }
    }
}
```

`qualifiedName()` использует проверенный `search_path` и каталог допустимых таблиц. При неоднозначности закрывает запись. Сравнение quoted identifiers сохраняет регистр. Реестр не выводит разрешение из суффикса имени класса. В `SqlGuardChain` объединить default и custom, включая случай пользовательского ключа `'*'`:

```php
$tables = $this->stateTables[$db->getName() ?? ''] ?? [];
$tables['*'] = array_values(array_unique(array_merge(
    StateMachineSqlGuard::DEFAULT_PROTECTED_COLUMNS['*'],
    $tables['*'] ?? [],
)));
$this->stateMachine->assertQueryAllowed($sql, $db, $tables);
```

Проверить действующие `INSERT ... ON CONFLICT DO UPDATE`, `UPDATE ... FROM`, `MERGE` и writable CTE в общем сканере. Неизвестная форма записи в зарегистрированную защищённую таблицу закрывается. У DB-trigger для каждой физической таблицы должен быть тот же контракт разрешения. Один общий непустой GUC для всех таблиц не подтверждает тип сущности.

**6. Eloquent.** Сохранить приоритет явно переданного `$stateReader`. В ветви автоматического чтения:

```php
foreach (['currentState', 'status', 'state', 'getStatus', 'getState'] as $name) {
    if (!method_exists($entity, $name)) {
        continue;
    }
    $method = new \ReflectionMethod($entity, $name);
    if (!$method->isPublic() || $method->isStatic() || $method->getNumberOfRequiredParameters() !== 0) {
        continue;
    }
    $value = $entity->{$name}();
    $value = $value instanceof \BackedEnum ? (string) $value->value : $value;
    if (is_string($value) && $value !== '') {
        return $value;
    }
}

$attributes = $entity instanceof \Illuminate\Database\Eloquent\Model
    ? $entity->getAttributes()
    : get_object_vars($entity);
foreach (['status', 'state'] as $name) {
    if (!array_key_exists($name, $attributes)) {
        continue;
    }
    $value = $entity instanceof \Illuminate\Database\Eloquent\Model
        ? $entity->getAttributeValue($name)
        : $attributes[$name];
    $value = $value instanceof \BackedEnum ? (string) $value->value : $value;
    if (is_string($value) && $value !== '') {
        return $value;
    }
}
```

Оставить существующее конечное `InvalidArgumentException`. Одной замены на `method_exists()` недостаточно: `get_object_vars($entity)` также не читает атрибуты модели.

**8. HTTP.** На HEAD приватный пакет уже предоставляет `ContextRequestBoundary::send(Request, Kernel): void` и `handle(Request, Kernel): Response`. Первый охватывает доставку и `terminate`, второй допускает материализованный ответ и отвергает отложенный stream/file. Это проверено в локальной версии зависимости. [Контракт границы](file:///home/vostrikov/projects/flexcrm/.private-vendor/tenant/packages/laravel/src/Http/ContextRequestBoundary.php#L34)

В `TenantRuntimeServiceProvider` удалить `prependMiddleware(ContextRequestBoundaryMiddleware::class)`. Удалить анонимные `Kernel` и `Response` на строках 62–103. В CRM front controller загрузить приложение и его providers до разрешения boundary. Для health-путей сохранить обычный маршрут. Для tenant-пути выполнить:

```php
$request = Request::capture();
if (in_array($request->getPathInfo(), ['/up', '/ready'], true)
    && in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
    $app->handleRequest($request);
    return;
}

$kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
$app->make(\FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware::class)
    ->send($request, $kernel);
```

Host, который выбирает tenant по запросу при boot, должен перед `bootstrap()` зарегистрировать фактический `request` в контейнере и очистить прежний resolved `request` у фасада, как это делает HTTP Kernel. В HTTP-тестах использовать тот же host entry point с `boundary->handle()` для материализованных ответов и `boundary->send()` с буфером для deferred. Отдельно проверить `/ready?x=1`, метод POST на health-путь и исключение после отправки заголовков.

`ContextDenied|ScopeRequired` → 403, `BindingMismatch|StaleIncarnation|StaleRoute|ContextUnavailable` → 503, `RecoveryGenerationFence` → 503 с действующим кодом `FENCED_RECOVERY_GENERATION`. Тело формирует host `ProblemProjector` из `DomainProblem`, MIME `application/problem+json`, `Cache-Control: no-store`; `status` тела равен HTTP status. В N−1-проекции сохранить потребляемый машинный код. После `headers_sent()` не отправлять второй документ. Poison направлять в механизм физического завершения child из §5, до общего `catch (Throwable)`.

**9. Poison, PID, один context RTT.**

- В `TenantSqlTransaction` добавить `private static ?WeakMap $poisoned = null;`. В начале `run()` проверять запись объекта `$db` до `beginTransaction()`. В каждой точке обнаружения потери транспорта, включая инициализацию до создания frame, делать `self::$poisoned ??= new WeakMap(); self::$poisoned[$db] = true;`. `finally` удаляет только `$frames[$db]`. Переиспользование допускается через новый объект `Connection` после purge. Переподключение старого объекта метку не сбрасывает.
- В frame хранить сам PDO и сравнивать `===` с raw write PDO. Проверять Laravel depth, `PDO::inTransaction()`, poison и идентичность PDO на входе и выходе вложенного savepoint и перед внешним commit. Если вложенная ошибка поймана вызывающим, внешний commit всё равно завершается ошибкой.
- Direct PG с `Pdo\Pgsql` может читать PID соединения через `getPid()` без дополнительного SQL. Для PgBouncer значение PID соединения клиента **не доказывает** PID физического PostgreSQL backend. В transaction pooling получить физический PID в существующем binding CTE. Внутри закреплённой транзакции использовать проверенное свойство transaction pooling, запрет reconnect/retry, тот же PDO и depth. Для адаптера без доказанного transport contract сохранить строгую SQL-пробу. Публичный `assertSameBackend()` и явный `$backendPidProbe` по-прежнему выполняют действительное сравнение. Не подставлять `$frame['backendPid']` как якобы новое наблюдение. Квалификация включает текущий `test_mid_transaction_pdo_reconnect_and_backend_pid_drift_fail_closed`. [Тест drift](file:///home/vostrikov/projects/flexcrm/packages/kernel/tests/Unit/TenantSqlTransactionTest.php#L245) · [PHP `getPid()`](https://www.php.net/manual/en/pdo-pgsql.getpid.php) · [Режимы PgBouncer](https://www.pgbouncer.org/config.html)
- Дополнить `TenantContextStatement::build(ScopeContext $ctx, ?int $timeoutMs = null)` и внутреннюю передачу параметра из `run/readOnly`. Перед строением CTE рассчитать положительный минимум host timeout и актуального `WireDeadlineBudget::statementTimeoutMs()`. Если host timeout отсутствует, использовать бюджет Wire. В строках 85–88 привязать вычисленное значение. Удалить `WireKernel::pinTimeout()` и оба вызова только после передачи бюджета в **обе** транзакции, включая `observeReplay()`. Пересчитывать после authorization и при повторе epoch-fence.
- Порядок на write PDO: `BEGIN`, при заданной изоляции первым оператором `SET TRANSACTION ...`, один CTE для binding, PID, `SET LOCAL` GUC и timeout, прикладная работа, проверка транспорта, `COMMIT`. «1 RTT» измерять для установки контекста. BEGIN, SQL приложения и COMMIT учитывать отдельно.
- Вынести проверку `PostgresIdentity` в единый verifier для `SqlGuardChain` и `SafeTenantRuntime`. На direct неизменяемом handle кешировать только успешный результат по `(PDO, database, login, restricted, generation)`. При смене роли, purge, reconnect или конфигурации инвалидировать. На pooled handle проверять `current_database()`, `session_user`, `current_user` и требуемые role flags в binding CTE каждой tenant-транзакции. Успешная проверка предыдущего backend недостаточна.
- `ConnectionHygiene::resetAll()`: для direct вне TX сохранить `DISCARD ALL`, удалить последующий `pg_advisory_unlock_all()`. Для transaction pooling исключить session-level `set_config(...,false)` и попытку сброса произвольного backend через следующий autocommit-запрос. Tenant GUC ставятся локально, клиент при poison закрывается.

**10. SQL и metadata.** Новый общий `packages/kernel/src/Database/PgTableReferenceScanner.php` определён в §3. Для `TenantSqlGuard` индексировать регистрации по `(имя соединения, schema, table, column)`. Переход от неуточнённого имени к relation выполняется по проверенному `SchemaSearchPath`. При отсутствии однозначного разрешения зарегистрированной таблицы выдавать диагностируемый отказ.

Вынести SELECT строк 95–105 в `warmMetadata(Connection $db): void` на проверенном write/read handle вне открытой транзакции. Ключ кеша включает поколение схемы и PDO. Перед запуском пользовательского кода должен существовать результат для каждой зарегистрированной таблицы. Внутри `assertAllowed()` применять только:

```php
if (!array_key_exists($key, $cached)) {
    throw new LogicException('Scoped SQL metadata was not admitted before transaction entry.');
}
if ($context->scopeDescriptor->columnName() !== $column
    || ($context->scopeId === null
        && ($cached[$key] || !$context->scopeDescriptor->allowsNullableScope()))) {
    throw new LogicException('Scope does not satisfy the registered relation.');
}
```

Проверка admission выполняется **до** прикладной TX, чтобы ветка cache miss не перекрывала исходный SQL exception. Набор метаданных недействителен после DDL, смены маршрута или generation. При переходе на новый backend сверять schema digest в binding CTE. Значения для scope predicates передавать bindings. Nullable scope в SQL сравнивать `IS NOT DISTINCT FROM CAST(? AS uuid)`.

**11. Множество scope.** На строке 123:

```php
$normalizedVisible = array_values(array_unique($normalizedVisible, SORT_STRING));
sort($normalizedVisible, SORT_STRING);
$this->visibleScopeIds = $normalizedVisible;
```

**12. OrgScopeFacility.** Совместимая реализация не требует менять существующие `instanceof OrgScopeFacility` в `FlexCrmTenantSqlTransaction`, `Access` и `OrgStructure`. В начале `prepare()` после сохранения `previous` положить `prepared => null`. После уже существующих проверок строки 89–91 заменить:

```php
$prepared = new self($this->app, $this->hygiene);
$prepared->isolation = $isolation;
$prepared->resource = $access;
$prepared->recoveryGeneration = $generation;
$state->put('prepared', $prepared);
```

Тело `activate()`:

```php
$this->app->forgetInstance(self::ACTIVE);
$prepared = $state->get('prepared');
if ($prepared instanceof self) {
    $this->app->instance(self::ACTIVE, $prepared);
}
```

Оставить восстановление и проверку по идентичности на строках 102–122. Свойства инициализируются ровно один раз в scope объявившего их класса. В неактивном frame отсутствует состояние предыдущего `prepare()`.

**13. Время, опции, подтверждение.**

| Место | Точная операция |
|---|---|
| `ProgressHeartbeat::mark/isFresh` | Для Linux production записывать атомарно через временный файл и `rename` пару `{boot_id, monotonic_ns}`. `boot_id` читать из `/proc/sys/kernel/random/boot_id`, время из `hrtime(true)`. Условие `sameBoot && $ageNs >= 0 && $ageNs <= $maxAgeSeconds * 1_000_000_000`. Некорректный JSON, отсутствие файла, отрицательный возраст или другой boot дают `false`. Процессы writer/probe должны иметь общий clock namespace и каталог heartbeat. |
| `TenantBindingAdapter::validatedAccess` | `expires_at` — подписанный Unix timestamp. Проверить тип до соединения. В `verifyMarker()` дополнить SELECT существующего маркера предикатом `AND (CAST(? AS bigint) IS NULL OR pg_catalog.clock_timestamp() < pg_catalog.to_timestamp(CAST(? AS double precision)))`, два binding одного `$expiry`. Для раннего отказа допустим внедрённый UTC clock. Сравнение Unix timestamp с `hrtime()` запрещено. |
| `TenantBindingAdapter.php:103–120` | Обязательны `Pgsql::ATTR_DISABLE_PREPARES => true`, `PDO::ATTR_PERSISTENT => false`, `PDO::ATTR_EMULATE_PREPARES => false`, строгое сравнение значения каждого. Разрешить дополнительно `PDO::ATTR_ERRMODE` только со значением `PDO::ERRMODE_EXCEPTION`, `PDO::ATTR_TIMEOUT` только положительное целое в заданном host-пределе. Неизвестный ключ отклонить. `Service::hardenPdoOptions()` и конфиги клеток должны передавать все три обязательных значения. |
| `IntentWorker.php:209` | Удалить сравнение двух `DateTimeImmutable` на воркере. Непосредственно перед отправкой pending-intent вызвать короткую definer-функцию admission с `(id, lease_token, fencing_token)` на write PDO. Под блокировкой строки при `lease_expires_at <= clock_timestamp()` вернуть `lost`; при `expires_at IS NOT NULL AND expires_at <= clock_timestamp()` атомарно перевести в `expired_stale`, очистить lease и вернуть `expired`; иначе вернуть `dispatch`. Закрыть TX до I/O. Для уже неопределённого исхода продолжать reconciliation по operation ID, даже если TTL первой отправки истёк. |
| `MigrationDownGuard.php:137` | `is_string($confirmation = $env($confirmVariable)) && hash_equals($database, $confirmation)`. Основная ветвь на строке 95 **уже** использует `hash_equals`. Сохранить физическую проверку host, имени и ownership comment. |
| `TestResourceGuard.php:38` | `if ($confirmation === null || !hash_equals($database, $confirmation)) { throw new UnsafeDatabaseTargetException('Confirm the exact database name before interactive teardown.'); }` |
