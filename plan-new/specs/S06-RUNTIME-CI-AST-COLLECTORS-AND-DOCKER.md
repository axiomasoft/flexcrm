# S06. Закалка Шасси, 9 AST-Коллекторов, 100% CI Gate и Production Runtime — Маршрутный индекс

> **Для экономии контекста агентов-исполнителей спецификация S06 (`137 KB`) разбита на 6 целевых срезов (`17–30 KB`) в [`specs/runtime/`](./runtime/README.md).**

| Срез | Файл | Размер | Когда читать |
|---|---|---:|---|
| **S06.1a** | [`runtime/01a-wire-and-jcs-bugfixes.md`](./runtime/01a-wire-and-jcs-bugfixes.md) | ~22 KB | Пофайловый ремонт `packages/wire`: подпись `request_rejection` 4xx, Nonce Replay, JCS, `FlexCrm-*` (`E1.3`) |
| **S06.1b** | [`runtime/01b-kernel-fsm-tx-and-http-bugfixes.md`](./runtime/01b-kernel-fsm-tx-and-http-bugfixes.md) | ~26 KB | Ремонт `packages/kernel` и `packages/runtime`: FSM SQL Guard, `TenantSqlTransaction` 1-RTT, HTTP Boundary (`E1.1`, `E1.2`, `E1.5`) |
| **S06.1c** | [`runtime/01c-outbox-redis-and-s17-cleanup.md`](./runtime/01c-outbox-redis-and-s17-cleanup.md) | ~23 KB | Ремонт `packages/outbox` (DLQ `published_at`, лизы, Lua cursor) и ликвидация всех 7 утечек `S17` (`E1.4`, `E1.5`) |
| **S06.2** | [`runtime/02-phpstan-9-ast-collectors-and-deptrac.md`](./runtime/02-phpstan-9-ast-collectors-and-deptrac.md) | ~30 KB | PHPStan L8/L9, ремонт 9 AST-коллекторов (`S14`) и 3-уровневый Deptrac 3.0 (`E2.5`) |
| **S06.3** | [`runtime/03-ci-gate-100pct-tests-and-pg-clones.md`](./runtime/03-ci-gate-100pct-tests-and-pg-clones.md) | ~17 KB | 12-шаговый `tools/bin/gate`, 100% исполнение `354+` `*Test.php` и клоны PG 19 Golden Template (`E0.4`, `E2.5`, `E4.1`, `E11.4`) |
| **S06.4** | [`runtime/04-prod-fpm-schedulers-docker-pgbouncer-reverb.md`](./runtime/04-prod-fpm-schedulers-docker-pgbouncer-reverb.md) | ~22 KB | `FpmPoisonReplacementTest` (`1 -> 950..1050`), 6 `<cell>-scheduler`, Docker `slim`/`heavy`, PgBouncer 1.26.1, Reverb (`E11.1..E11.3`) |
