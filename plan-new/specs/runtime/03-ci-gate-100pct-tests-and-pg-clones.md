# S06.3 — 12-шаговый `tools/bin/gate`, 100% исполнение `354+` `*Test.php` и клоны PG 19 Golden Template

> **Модульный срез спецификации:** [`../S06-RUNTIME-CI-AST-COLLECTORS-AND-DOCKER.md`](../S06-RUNTIME-CI-AST-COLLECTORS-AND-DOCKER.md) · **Верховная конституция:** [`../../DECISIONS.md`](../../DECISIONS.md)
> *Файл выделен для точечного чтения агентом-исполнителем без загрузки монолитной спецификации.*

---

## §4. CI, 100% тестов и клоны PG 19

### §4.1. Обнаружение и доказательство исполнения

Источник истины для чистого CI checkout:

```bash
git ls-tree -r -z --name-only "$CANDIDATE_SHA"
```

Разбирать NUL-разделители, выбирать все repo-relative пути с точным суффиксом `Test.php`. Локальный контур дополнительно учитывает новые неигнорируемые файлы из `git ls-files --others --exclude-standard -z`. В чистом checkout набор на диске обязан совпасть с деревом candidate. Не ограничивать discovery именами `Unit`, `Feature`, `Integration`: на HEAD есть `E2E`, `Security`, `Qualification`, `Concurrency`, `Docker`, тесты непосредственно в `tests/` и другие директории.

**Особый случай HEAD.** `tools/tests/static-arch/checks/ChassisProductLiteralTest.php` объявляет вспомогательный `violations(...)`, не наследует PHPUnit TestCase и не содержит test methods. Переименовать его в `ChassisProductLiteralCheck.php`, обновить `require` и все ссылки, добавить настоящий PHPUnit-тест исходной проверки с положительным и отрицательным входом. Сопоставить старый путь новому в diff inventory. Нельзя засчитать подключение PHP-файла как выполнение теста. [Исходный класс](file:///home/vostrikov/projects/flexcrm/tools/tests/static-arch/checks/ChassisProductLiteralTest.php#L7)

1. `tools/bin/suite --discover` строит сортированный manifest `path, blob_sha, owner, runtime, bootstrap, resources, shard`. У файла ровно один owner и один обязательный shard. Unknown и overlapping classification — ошибка. Контур по умолчанию при неизвестной стоимости — full. Категорию unit присваивать только после проверки запрета DB/net и корректного bootstrap.
2. Для каждого shard получить перечень test IDs средствами закреплённого PHPUnit с теми же bootstrap/config и data providers, что при исполнении. Каждый обнаруженный файл должен объявить хотя бы один runnable case. Набор ID учитывает data sets. Одноимённые `App\...` и локальные двойники разных клеток не загружать в один PHP-процесс.
3. Запускать под правильным autoload. `tools/` владеет бинарями runner, клетка владеет app dependencies. Из старых XML и локальных bootstrap перенести env, fixtures, extensions, custom suites и ограничения ресурсов до удаления дубликатов конфигураций. Базовый root config один; генерируемые shard configs создаются в fresh run dir.
4. На child обязательны `--fail-on-empty-test-suite --fail-on-skipped --fail-on-incomplete --fail-on-risky --fail-on-warning`, JUnit и структурированный поток событий версии PHPUnit. На уровне XML включить поддерживаемые locked-версией `failOnNotice`, `failOnDeprecation`, `failOnPhpunitDeprecation`. Отсутствующий бинарь, live resource, bootstrap, пустой JUnit или неизвестная опция завершают child ошибкой.
5. PHPUnit extension записывает `test ID, defining file, dataset, started, finished, outcome, risky, incomplete, skipped` и exit status. После завершения сравнить множества обнаруженных и завершённых ID и файлов. Для inherited test methods использовать конкретный исполняемый test class и его declaring file, сохранив также source method. Одно лишь `//testcase` не показывает все risky/incomplete события.
6. Каждая child receipt содержит `candidate_sha`, `profile`, `batch_id`, уникальный `run_id`, `shard`, хеш discovery, хеш списка ID, JUnit, event log, версии PHP/PHPUnit, идентификатор клона/ресурсов, число законченных cases и exit code. `suite --batch --verify` независимо повторяет discovery из Git, валидирует хеши артефактов и пути, множество shard и взаимно однозначное исполнение.
7. Терминальное условие:

```text
expected_files = executed_files
expected_case_ids = passed_case_ids
missing_files = unexpected_files = duplicate_file_assignments = 0
missing_cases = unexpected_cases = duplicate_case_executions = 0
skipped = incomplete = risky = errors = failures = 0
```

8. Перенести единственный на HEAD вызов `markTestSkipped()` в `packages/kernel/tests/Integration/TenantTxIsolationOrderLivePgTest.php` на обязательный fixture PG 19. Для десяти файлов с SQLite/`:memory:` проверить фактическое использование и заменить соответствующими PG fixtures, включая обработку типов, schema/role и транзакций. Отсутствие PG 19 даёт ошибку подготовки. Дополнительные fault/stress-прогоны могут повторять сценарий для квалификации; такие прогоны имеют отдельный purpose и не заполняют пропущенные обязательные cases.

### §4.2. Двенадцать шагов `tools/bin/gate`

Сохранить публичные номера и имена из `gate:44–47`. Предложенные в синтезе дополнительные операции становятся подшагами. Режим `pr-fast` и быстрый локальный цикл не выдают release receipt.

| № | Имя HEAD | Обязательная работа полного режима и evidence |
|---|---|---|
| 1 | `preflight` | Проверка чистого candidate, PHP `80600..80699`, PG major 19 на live-стенде, Composer platform reqs всех клеток, private locks, существующих 11/18 Packman checks в назначенном шаге, инструментария и S21. Boot-проверку проводить один раз: либо общим boot-probe без PHPUnit, либо передавать Boot receipt в общий inventory и исключать повтор. |
| 2 | `workspace` | Schema manifests, ownership DAG, packman gate, orphan-test discovery, проверка root/shard maps. Заменить единственный жёсткий предел provider 80 LOC в `workspace`, static-arch и manifest на согласованное правило: CC ≤3 на метод, ≤60 императивных инструкций, ≤160 LOC, отсутствие I/O/`env()` в `register`. При реальном превышении разделять provider. |
| 3 | `dependency-analysis` | ShipMonk 1.8.4, все шесть app, локальные packages/tool dependencies. Отчёты о missing/unused, tool versions и lock hashes. Использовать locked binaries; случайный системный fallback не допускается в release. |
| 4 | `deptrac` | Два анализа на клетку по §3.4, полное файловое покрытие, ноль violations, uncovered и baseline. Проверить equivalence committed/generated configs. |
| 5 | `phpstan` | L8/L9, тесты, десять правил, девять коллекторов, шесть полноценных артефактов. Из preflight перенести регенерацию `facts-check` сюда, после доступности tools и autoload. Нельзя «исправить» stale facts заменой одного хеша в старом JSON. |
| 6 | `contract-compat` | `extract-contracts-baseline`, сравнение с утверждённой N−1, `base_operations>0`, `compared_operations>0`, `base_events>0`, `compared_events>0`, breaking=0. Включить Wire headers/claims, signed rejection, SQL wrappers, MCP schemas, async и публичные package APIs. |
| 7 | `static-and-docs` | `static-arch`, `docs-check`, `prod-doctor --strict-compose`, статическая проверка Docker, сети, `S17`, миграций. `prod-doctor` ищет запрещённые production references в prod compose, Docker, конфигурации и release workflows. Его собственный словарь и `tools/bin/docs-check` не являются deployment inputs. Пустая выборка сканера — ошибка. |
| 8 | `unit` | Все discovery-shards с `resources=[]`. DB/Redis sinkhole, заблокированная внешняя сеть, отдельный cache Laravel. Общие chassis unit запускаются один раз. Сохранить receipt каждого shard. |
| 9 | `catalog` | Построить и запечатать template, получить каталоги `control/template/account`, `db verify` V1–V8 и `provision-sim`. Сверить marker и schema digest до клонирования. Исправить `tools/bin/db:62` для конституционного `account:<uuid>` синхронно с producer и verifier. |
| 10 | `grants-and-matrix` | Дважды применить grants, сравнить результаты, проверить позитивный и негативный role matrix на реальных login. Включить readiness, запрет runtime mutation через worker API, RLS, pinned definer path и разделение feed/messenger. |
| 11 | `acceptance` | Создать worker-клоны и выполнить все оставшиеся shards, включая integration, feature, security, E2E, Docker, qualification. Верифицировать объединение с шагом 8 и Boot evidence. Здесь же `FpmPoisonReplacementTest`, Redis, PgBouncer, Reverb и N−1 upgrade. При недоступности обязательного ресурса выводить failed. |
| 12 | `release` | `compose-prod --check`, live `prod-doctor`, квалификация образов, SBOM/provenance, OCI verification, `release-admit`. Связать batch, discovery, шесть AST digests, N−1 baseline, bench и FPM-profile receipt с одним SHA и platform digests. Только после проверки записать `passed=true`. |

`gate:52–59` должен сохранить отрицательную квитанцию и первичный exit code при сбое. Входной `FLEXCRM_ACCEPTANCE_BATCH` допустим только при совпадении полного набора привязок, включая candidate, profile, discovery и purpose. Указание существующего каталога другой сборки не даёт права на выпуск.

### §4.3. PostgreSQL templates и `TEST_TOKEN`

**Файлы:** `tools/bin/db`, `tools/bin/suite`, `packages/testing/src/{GuardedPostgresProvisioner,TestGuardConfig,TestResourceGuard,TestRunJournal,PostgresAdmin,PostgresCatalog}.php`, `tools/bin/test-reaper`. В `GuardedPostgresProvisioner` на HEAD DDL сериализован сессионным `pg_advisory_lock(hashtextextended(...,0))`. Транзакционная замена этого lock вокруг `CREATE DATABASE` также некорректна: операция PostgreSQL требует autocommit.

1. Supervisor создаёт уникальный `FLEXCRM_TEST_RUN_ID` из восьми hex-символов и закрытый run directory. В direct admin database резервирует уникальные имена через таблицу журнала с `UNIQUE(run_id,kind,token,slot)`, состояниями `reserved/creating/owned/dropping/dropped`, PID владельца, сроком и OID. Каждая смена состояния — короткий CAS. DDL выполняется отдельным autocommit после commit намерения. Для нескольких supervisor нужен общий журнал.
2. `db prepare-template` строит версию template из миграций, зафиксированных lock/manifest; выставляет роли, RLS и grants; выполняет каталог и schema digest; `VACUUM (FREEZE, ANALYZE)` вне TX. Закрывает свои подключения, убеждается в отсутствии чужих клиентов template и выставляет `IS_TEMPLATE true ALLOW_CONNECTIONS false`. Имя и ownership comment следуют `TestGuardConfig`. Для control и tenant с разными схемами — разные templates.
3. `TEST_TOKEN` выдаётся supervisor каждому процессу ParaTest. Проверять `\A[1-9][0-9]{0,5}\z`, slot — по закрытому перечислению. Имя должно содержать также run ID, например `flexcrm_test_<run>_w<token>_account`. Один `TEST_TOKEN=1` встречается в разных CI jobs. Изменить anchored `dbNamePatterns`, сохранив поддержку старых журналов при уборке. Максимальная длина имени — 63 байта.
4. Выполнить через direct admin connection:

```sql
CREATE DATABASE "<validated_clone>"
    WITH TEMPLATE "<validated_template>" STRATEGY WAL_LOG;
REVOKE ALL ON DATABASE "<validated_clone>" FROM PUBLIC;
GRANT CONNECT ON DATABASE "<validated_clone>" TO "<validated_runtime_role>";
```

Идентификаторы проходят проверку и quoting. Затем записать ownership comment, фактический OID в журнал, account marker/incarnation/recovery generation, применить требуемые DB-level CONNECT для остальных ролей данного shard, сверить каталог. Только после этого передать DSN child. Прикладной тест логинится как соответствующая runtime/worker роль. Привилегии provisioner не наследуются.

5. Перед следующим тестом изолировать изменяемое состояние: rollback для действительно односессионного теста, fresh clone/slot для commit, нескольких соединений, DDL, очереди или работы отдельного процесса. Redis prefix, приложения cache, storage, очереди и credentials также изолировать по run/token.
6. `finally`, SIGTERM и reaper работают по общему журналу. Перед DROP повторить проверки `APP_ENV`, host, имени, run, marker/comment, PID и OID. Активного владельца не удалять по одному возрасту. При сбое между CREATE и COMMENT объект остаётся `creating`; автоматическое удаление допускается только при независимом доказательстве владения. Иначе зафиксировать orphan для разбора. После `DROP DATABASE ... WITH (FORCE)` проверить исчезновение именно зафиксированного OID и завершить CAS. Template удаляет supervisor после всех clones.

**Быстрый локальный контур.** Добавить отдельный `tools/bin/gate --mode=local --files-from=<nul-list>`: `php -l` изменённых PHP, валидация изменённого JSON/YAML, проверка границ write set и небольшой заранее определённый pure-test для затронутого символа при наличии. Без Docker, Composer install, cold PHPStan, сборки template и полного обхода дерева. Измерять wall time `hrtime(true)` от старта до завершения процесса на оговорённой машине исполнителя, сохранить p50/p95 и input size; критерий p95 `<2 s` для обычной карточки. При большом наборе изменений вернуть точный список перенесённых в integration проверок. Эта квитанция имеет `purpose=local`, `release_eligible=false`. Полный контур запускается в изолированной инфраструктуре командой проекта:

```bash
FLEXCRM_PROFILE=m1-mvp tools/bin/gate --mode=full --receipt-out=/tmp/gate.json
```
