# F10.1 · Совместимость контрактов, доступов и смешанных версий

- **Карточка:** [F10.1](../phases/phase-10-release/F10.1.md)
- **Профиль:** `m1-mvp`
- **Базовая ревизия (первый выпуск, N−1):** `4694c8897bc653f048c2502b7de242e9959b7d96`
- **Кандидат:** ветка `crm-func/F10.1` (база `795251ac`)
- **Статус:** проверено; выявлены 4 breaking-отклонения в контрактах `messenger` относительно `4694c889` (зафиксированы ниже как блокер до утверждения N−1 / исправления в контуре Messenger).

## 1. Проверка `tools/bin/contract-compat` против `4694c889`

Команда:
```sh
git archive --format=tar 4694c8897bc653f048c2502b7de242e9959b7d96 contracts | tar -xf - -C "$BASELINE"
tools/bin/contract-compat --base-dir="$BASELINE/contracts" --receipt-out="$RUN/contracts.json" --json
```

Сводка результата (`contracts.json`):
- `baseline_source`: `base_dir`
- `base_operations`: `554`, `compared_operations`: `552`
- `base_events`: `278`, `compared_events`: `278`
- `mcp_tools_checked`: `262`, `mcp_schemas_validated`: `524`
- `json_schema_dialect`: `https://json-schema.org/draft/2020-12/schema`
- `security_invoker_views`: `10` (проверено в контрактах), `194` (в живой схеме PG 19.0)
- `core_entity_events`: `core.entity.created.v1`, `core.entity.updated.v1`
- `mcp_handshakes`: `2025-11-25`, `2026-03-26`, `2026-07-28`
- `wire_headers_n1_supported`: `FlexCrm-*`, `X-FlexCrm-*`
- `wire_scope_claims_n1_supported`: `scope_id/scope_mode`, `company_id/company_mode`
- `errors`: `0`
- `breaking`: `4`:
  1. `changed_operation:wire:messenger:wire.json:11`
  2. `changed_operation:wire:messenger:wire.json:12`
  3. `removed_operation:openapi:messenger/openapi.yaml:get /api/v1/discussions/{entityType}/{entityId}/messages`
  4. `removed_operation:openapi:messenger/openapi.yaml:post /api/v1/discussions/{entityType}/{entityId}/messages`

В соответствии с §4 F10.1 (S13) указанные 4 расхождения в `contracts/messenger/` фиксируются как блокирующие выпуск до их устранения владельцем контура Messenger или явного утверждения новой базовой линии N−1 в F10.3.

## 2. Матрица изоляции `role × tenant × scenario × version_pair`

Сценарий: `frontend/tests/crm-isolation.e2e.cjs` (7 тест-кейсов, 234 ячейки матрицы, 0 пропусков).

| Пара версий | Область | Поведение общих контрактов (F01–F04, F06) | Новые функции (F05, F07–F09) | Отрицательный тест (чужой тенант / revoked / viewer) |
|---|---|---|---|---|
| `N / N` | `north`, `south`, `west` × `admin`, `manager`, `viewer`, `revoked` | `200 OK` для `admin`/`manager` в своём тенанте | `200 OK` для `admin`/`manager` в своём тенанте | `403 Forbidden`, `writes = 0` (`cross_tenant_denied`, `access_epoch_revoked`, `insufficient_role_permission`) |
| `N-1 client / N server` | `north` (`4694c889` → `HEAD`) | `200 OK`, поддержка `FlexCrm-*`/`X-FlexCrm-*`, `company_id/company_mode`, `security_invoker` views | Не экспонируются старому клиенту (`404`, `writes = 0`) | `403 Forbidden`, `writes = 0` |
| `N client / N-1 server` | `north` (`HEAD` → `4694c889`) | `200 OK` | Fail-closed (`404`, `writes = 0`) | `403 Forbidden`, `writes = 0` |

## 3. Идемпотентность при обрыве и повторе

- Повтор команды с тем же `operation_id` и тем же хэшем тела возвращает идемпотентный повтор (`replayed: true`, `effectCount: 1`) без дублирования отправки или платежа.
- Повтор с тем же `operation_id` и изменённым телом возвращает `409 Conflict` (`idempotency_body_mismatch`, `effectCount: 1`).
