# S06.4 — Production Runtime: `FpmPoisonReplacementTest`, 6 `<cell>-scheduler`, Docker `slim`/`heavy`, PgBouncer 1.26.1 и Reverb

> **Модульный срез спецификации:** [`../S06-RUNTIME-CI-AST-COLLECTORS-AND-DOCKER.md`](../S06-RUNTIME-CI-AST-COLLECTORS-AND-DOCKER.md) · **Верховная конституция:** [`../../DECISIONS.md`](../../DECISIONS.md)
> *Файл выделен для точечного чтения агентом-исполнителем без загрузки монолитной спецификации.*

---

## §5. Production Runtime

### §5.1. FPM под `axiomasoft/tenant`: два этапа допуска

На HEAD `docker/app.Dockerfile:129` ставит `pm.max_requests = 1`, `tools/bin/prod-doctor:73` ищет этот текст. В локальном vendor-контракте прямо указано: обычный `exit` из PHP-запроса не доказывает смерть FPM child. Более того, установленный `ProcessBoundary::stop()` уже пытается физически завершить **собственный** PID под `fpm-fcgi`, при недоступности primitive выполняет `exit(70)`. Следовательно, тест обязан наблюдать master и ОС-процесс. Замена этой проверки ожиданием HTTP 503 или `exit(75)` дала бы ложный допуск. [Контракт tenant](file:///home/vostrikov/projects/flexcrm/.private-vendor/tenant/docs/architecture/contracts.md#L96) · [ProcessBoundary.php](file:///home/vostrikov/projects/flexcrm/.private-vendor/tenant/packages/laravel/src/Internal/Boundary/ProcessBoundary.php) · [Существующий FPM probe](file:///home/vostrikov/projects/flexcrm/.private-vendor/tenant/tests/laravel/Support/FpmProbe.php#L15)

| Этап | Стенд | Условие успеха |
|---|---|---|
| A. Первый production-профиль | Настоящий образ PHP 8.6, настоящий FPM master, один child, `pm.max_requests=1`, locked `axiomasoft/tenant`, боевой entry point. Два tenant с различными marker, session и объектами. | Последовательность `A → B`: разные child identity, один master, верная БД/роль/аккаунт и отсутствие данных A в B. Проверить нормальную выдачу, ошибку выбора tenant, stream и download. |
| B. Кандидат на reuse | Изолированный пул, тот же digest, `pm.max_children=1`, лимит существенно выше количества запросов, в целевом диапазоне `950..1050`. Первые запросы A/B должны попасть в одного здорового child. Потом контролируемый poison через тестовый host participant/ошибку restore и следующий запрос B. | До poison зафиксирован один и тот же child. После poison он действительно исчез, master жив, появился другой child, ответил на B, данные A недоступны, запрещённый эффект после poison отсутствует. Замена master, обычная ротация по лимиту или балансировка между двумя детьми делают эксперимент недействительным. |

Создать `tools/tests/Qualification/FpmPoisonReplacementTest.php`. Собирать `master_pid`, `child_pid`, `/proc/<pid>/stat` start time либо pidfd, request sequence, `pm.max_requests` из эффективного pool config, version/source ref private tenant, image digest, причину замены и bounded timeout. Маршрут, который индуцирует ошибку, существует только в квалификационном образе/overlay. Проверить poison до заголовков и в момент очистки после stream. Для аварии в момент отправки соединение может оборваться; успех определяется изоляцией и физической заменой. Зафиксировать, какой статус фактически получает клиент.

**Допуск deployment.** Значение по умолчанию `1`. Профиль reuse получает один jitter на старте контейнера, например `php -r 'echo random_int(950,1050);'`, и записывает effective pool config до старта master. `prod-doctor` проверяет реально загруженное значение через `php-fpm -tt` и live master. Разрешены ровно `1` либо `950..1050` при действующей квитанции этапа B для той же платформы, образа, версии tenant, pool template и host primitive. Изменение одного из них требует переквалификации. При откате запускается новый пул с `1`. Сохранить `STOPSIGNAL SIGQUIT`, drain `/ready`, `process_control_timeout=25s`, `request_terminate_timeout=30s`.

**Гигиена reused child.** `PDO::ATTR_PERSISTENT=false`, Redis persistent=false, очистка auth/session/scoped instances, отсутствие Laravel и raw PDO TX на выходе, возврат cwd/umask, удаление только созданного данным запросом temp directory, отсутствие tenant state в APCu/static/shared caches без tenant/generation key. В immutable FPM ini зафиксировать `serialize_precision=-1`, `session.upload_progress.enabled=0`, `zend.exception_ignore_args=On`. CLI heavy должен сохранять необходимые subprocess/pcntl-возможности. Утечка TX либо ошибка cleanup — poison. Записать p95/p99, RPS, RSS и число замен в A/B на одном workload; цифры производительности из синтеза остаются гипотезой до измерения.

### §5.2. Шесть `<cell>-scheduler`

В `compose.prod.yaml` создать ровно `central-scheduler`, `crm-scheduler`, `files-scheduler`, `messenger-scheduler`, `feed-scheduler`, `ai-scheduler`. Каждый запускает один foreground-процесс `php artisan schedule:work` из своей клетки, свой образ, свой manifest, свои secrets и свою worker DB role. Никакого общего `comms` login для feed и messenger.

Для каждой записи явно задать `user: "10001:10001"`, `read_only: true`, `cap_drop: [ALL]`, `security_opt: [no-new-privileges:true]`, `pids_limit`, лимиты RAM/CPU, bounded writable tmpfs, `init: true`, restart policy, healthcheck и stop grace period. Пример тела сервиса после разрешения имён и digest:

```yaml
crm-scheduler:
  image: ${CRM_SLIM_IMAGE:?required}
  command: ["php", "artisan", "schedule:work"]
  user: "10001:10001"
  init: true
  read_only: true
  cap_drop: [ALL]
  security_opt: ["no-new-privileges:true"]
  pids_limit: 256
  tmpfs:
    - /tmp:rw,nosuid,nodev,size=64m
  networks: [net-mesh, net-data]
  restart: unless-stopped
  stop_grace_period: 75s
  healthcheck:
    test: ["CMD", "php", "artisan", "runtime:progress-check", "scheduler", "--max-age=75"]
    interval: 15s
    timeout: 5s
    retries: 3
```

Digest, secrets, resources, app working directory и запись heartbeat задаются общей моделью сервиса и проверяются в нормализованном Compose. На HEAD `ProgressHeartbeat` использует `storagePath('runtime-progress')`; согласовать путь writer/probe с writable mount.

Проверять `artisan schedule:list` в каждой клетке и сверять с нормализованным manifest команд. Инвентаризировать outbox reconciliation, partitions/Merkle, files GC, notifications, intent reconciliation, webhooks, erasure и social consumers. Старые `comms:*`/`social:*` привязать к реальному владельцу. Не регистрировать задачу с несуществующей командой. Для распределённых задач нужны уникальные имена, общий cache store блокировок для реплик клетки, `onOneServer`, `withoutOverlapping` с обоснованным TTL. Использовать глобальный `alwaysOnOneServer()` при наличии метода в закреплённой версии. Проверять **effective schedule**, включая closures. Для долгих непрерывных consumers — отдельный worker либо bounded pass с корректным fence. `schedule:interrupt` и работающий scheduler должны видеть один cache namespace. Приёмка запускает две реплики и доказывает один эффект.

### §5.3. Образы и SHA-256

На HEAD `docker/app.Dockerfile` содержит стадии `php-base`, `cell-builder`, `php-fpm-base`, `cell-http`, `cell-worker`, `renderer-sandbox`, `files-worker`, `reverb`, `clamav`. Загрузки LibreOffice, Node и Typst на строках 301, 310, 315 требуют проверки **до распаковки**. Сохранить существующие ограничения renderer sandbox, macro security и nonroot. [Dockerfile](file:///home/vostrikov/projects/flexcrm/docker/app.Dockerfile#L278)

| Стадия | Содержимое и приёмка |
|---|---|
| `base-php` | PHP 8.6 FPM по OCI digest, только runtime libraries. Сборку extensions отделить от финальных build dependencies. |
| `artifact-fetcher` | Проверенный `docker/artifacts.lock` по `(name,version,os,arch)`. Для каждого внешнего архива фиксировать точный URL, SHA-256, источник upstream checksum/signature. Для OCI — index digest и разрешённый platform manifest digest. |
| `frontend-builder` | Node и frontend toolchain только на сборке. В финальный образ переходят скомпилированные assets. |
| `composer-prod` | `composer install --no-dev --classmap-authoritative` по lock клетки. Private credentials передавать как BuildKit secrets. Собрать положительный список корневых `modules/` по owner/manifest, учитывать вертикали CRM. |
| `cell-slim` | HTTP, обычные workers, schedulers. Только код клетки, её модули, необходимые chassis/SDK, `vendor` без dev, assets и runtime config. Без Node, Composer, PHPUnit, PHPStan, LibreOffice, Typst и credentials. От него произвести HTTP/CLI target с правильным stop signal. |
| `cell-files-heavy` | Только `files-worker-heavy`. Одна проверенная поставка LibreOffice и одна Typst на целевую архитектуру. Исключить параллельную apt-копию LO. Профиль LO индивидуален для job в `/tmp`, ограничены ресурсы и время subprocess. |
| `dev-tools` | PHPUnit, PHPStan, Deptrac, тестовые probes. Не разрешать ссылки на эту стадию в production compose. |

Проверка архива в fetcher должна завершаться ошибкой до первого `tar`, `dpkg`, `chmod +x` или запуска бинаря:

```bash
test "${#expected_sha256}" -eq 64
case "$expected_sha256" in *[!0-9a-f]*) exit 1 ;; esac
curl --fail --show-error --silent --location \
  --proto '=https' --proto-redir '=https' --tlsv1.3 \
  --output "$archive" "$locked_url"
printf '%s  %s\n' "$expected_sha256" "$archive" | sha256sum --strict --check -
```

`expected_sha256` и URL читать из проверенного **репозиторного lock**, без подмены произвольным build arg. Для платформы без проверенной поставки сборка завершается ошибкой. Пустые `LO_SHA256/TYPST_SHA256/COMPOSER_SHA256` из синтеза не являются lock-записями. Получить реальные значения для фактически выбранных артефактов и платформ. Для PgBouncer опубликован отдельный checksum на release tarball. [Официальные загрузки PgBouncer](https://www.pgbouncer.org/downloads/)

`tools/bin/verify-oci-attestations.sh` проверяет ссылку на digest, platform, доверенного signer, provenance, SBOM, отсутствие dev packages и принадлежность source SHA. `tools/bin/image`, `compose-prod`, `release-admit` должны учитывать heavy target, schedulers и Reverb в реальном deployment inventory. Шесть cell receipts сами по себе не доказывают происхождение каждого дополнительного образа. Размеры ~515 МБ и ~1,31 ГБ — ориентиры синтеза; сохранять измеренный compressed/uncompressed размер с указанием платформы.

### §5.4. Сеть, PgBouncer и Laravel Reverb

На HEAD `compose.prod.yaml:599` уже содержит Reverb, а `:720–722` определяет `flexcrm-internal` с `internal: false`. Целевая модель:

```yaml
networks:
  net-edge:
    internal: false
  net-mesh:
    internal: true
  net-data:
    internal: true
  net-egress:
    internal: false
```

| Сервис | Подключение | Проверка |
|---|---|---|
| `edge-proxy` | `net-edge`, `net-mesh` | Единственная публичная точка входа. TLS, forwarding по allowlist, WebSocket upgrade, запрет внешнего `/internal`, `/metrics` и FPM status. Публичные порты только здесь. |
| `<cell>-http`, Reverb, collab и внутренние API | `net-mesh`; `net-data` только тем, кому нужен PG/Redis | FPM FastCGI не публикуется на хост. Для Wire между клетками нужен реальный внутренний HTTP listener/proxy; cURL не умеет обращаться к FastCGI `:9000` как к HTTP. |
| PostgreSQL, PgBouncer, Redis, storage/scan services | `net-data` | PG прямой доступ только provision/migration/maintenance. Runtime подключается к PgBouncer. Отрицательный тест прямого доступа runtime обязателен. |
| Workers и schedulers | `net-data`, при необходимости внутреннего RPC ещё `net-mesh` | Проверять матрицу разрешённых направлений по роли и назначению процесса. |
| `proxyma`, `clamav-freshclam` | `net-egress` и только требуемая внутренняя сеть | Прикладной egress через allowlisted proxy. Обновление сигнатур ClamAV — отдельным процессом. |

Четыре Docker bridge сами по себе не задают по-портовые ACL между двумя участниками `net-data`. Для запрета direct PG и lateral connections применить `pg_hba.conf`, раздельные credentials/mTLS и сетевые ACL окружения. В live-проверке подтвердить положительные и отрицательные направления из настоящих контейнеров. Общий внешний DNS или публикация `5432/6379/9000/8081` на все интерфейсы проваливают production admission.

**PgBouncer 1.26.1.** Добавить сервис на `6432`, закреплённый по digest, конфигурацию и secrets с SCRAM и TLS. Базовые параметры:

```ini
[databases]
* = host=postgres port=5432

[pgbouncer]
listen_addr = 0.0.0.0
listen_port = 6432
pool_mode = transaction
auth_type = scram-sha-256
auth_file = /run/secrets/pgbouncer/users.txt
client_tls_sslmode = require
client_tls_protocols = tlsv1.3
client_tls_cert_file = /run/secrets/pgbouncer/server.crt
client_tls_key_file = /run/secrets/pgbouncer/server.key
server_tls_sslmode = verify-full
server_tls_protocols = tlsv1.3
server_tls_ca_file = /run/secrets/pgbouncer/pg-ca.crt
max_prepared_statements = 200
server_reset_query =
server_idle_timeout = 45
autodb_idle_timeout = 600
idle_transaction_timeout = 15
query_wait_timeout = 15
```

Клиенты проверяют PgBouncer с `sslmode=verify-full` и доверенным CA. Если используется `auth_query`, дать отдельному `auth_user` только исполнение проверенной lookup-функции с фиксированным `search_path`, учитывать истечение паролей и отсутствие login у роли. Wildcard не должен подменять backend user общей привилегированной ролью. Проверить `SHOW VERSION`, `SHOW CONFIG`, `SHOW POOLS`, SCRAM, TLS, отказ неизвестной БД/роли, exhaustion и восстановление. Дополнительные параметры из синтеза, включая pool/transaction timeout, принимать только после загрузки и проверки именно бинарём 1.26.1. Сумму caps всех экземпляров ограничить бюджетом PG, оставив reserve maintenance. [Релиз 1.26.1](https://www.pgbouncer.org/changelog.html) · [Конфигурация PgBouncer](https://www.pgbouncer.org/config.html)

Host DB factory разделяет control, tenant pooled и direct maintenance. HTTP/scheduler не получают пароль migrator. В PHP задать `ATTR_PERSISTENT=false`, `ATTR_EMULATE_PREPARES=false`, `Pdo\Pgsql::ATTR_DISABLE_PREPARES=true`. Для tenant-контекста использовать `SET LOCAL`, pinned `search_path`, schema-qualified SQL и binding по §1.2. Отсутствие произвольного custom GUC не доказывает direct-соединение. Direct admission использует выделенный DSN, TLS identity, роль, имя БД и marker. Приёмка чередует A/B через один pool и сверяет данные, роль и GUC.

**Laravel Reverb.** Сохранить единственный production WebSocket broker Reverb на внутреннем `:8081`, внешний WSS через edge. `apps/messenger/config/reverb.php` и production secrets различают адрес прослушивания, адрес публикации приложения и публичный endpoint. Настроить разрешённые origins, приватные tenant-scoped channels, авторизацию подписки, Redis scaling при нескольких репликах, health и graceful `reverb:restart`. При разрыве клиент восстанавливает события по `ProjectOfficeStream` cursor; outbox/intent обеспечивает долговечную публикацию, Redis Streams служат wakeup для частых AI-кадров. Исключить зависимость от PG `LISTEN/NOTIFY` в transaction pooling. Проверки: подписка A не получает B, отзыв прав прекращает выдачу, потерянный wakeup восстанавливается по курсору, повтор не дублирует событие, рестарт одной реплики сохраняет возможность догнать поток. [Решение CF-13](file:///home/vostrikov/projects/flexcrm/plan-new/DECISIONS.md#L112) · [Laravel Reverb](https://laravel.com/framework/docs/13.x/reverb)

## §6. Приёмка спецификации

| Артефакт полного прогона | Условие допуска |
|---|---|
| `gate.json` | Совпадают candidate SHA, профиль и run. Ровно 12 шагов в нормативном порядке, каждый `passed`. |
| `test-inventory.json`, child receipts, JUnit, event logs | Полное равенство файлов и test IDs по §4.1. Ноль skipped/incomplete/risky, пустых suites, необъяснённых удалений и дублей. |
| Шесть `ast-facts/<cell>.json` | Совпали ожидаемые и просмотренные пути, девять фактических collector groups, новые manifests инвалидируют cache, результаты двух генераций совпадают. |
| PHPStan/Deptrac | L8/L9 без baseline, отрицательные fixtures ловят назначенные нарушения, ноль violations/uncovered, проверены исходящие зависимости Apps, Packages и Verticals. |
| SQL и outbox | Чистая установка и N−1 upgrade; SQL-функции, PHP direct и definer пути согласованы. Есть evidence конкурентного последнего settlement, истёкшей lease, идемпотентной reconciliation и сохранения `uncertain`. |
| Production inventory | Шесть scheduler, изолированные секреты/роли, проверенные slim/heavy platform digests, четыре сети, живые PgBouncer и Reverb, положительные и отрицательные пробы. |
| `fpm-qualification.json` | Master/child identity, наблюдение смерти poisoned PID, отсутствие эффекта после poison и утечки A/B. При отсутствии доказательства единственный допустимый production-профиль — `pm.max_requests=1`. |
| Release evidence | Подписанная привязка перечисленных артефактов к тем же исходникам, baseline и образам. Метрики локального цикла и production benchmarks содержат измеренные значения и описание стенда. |
