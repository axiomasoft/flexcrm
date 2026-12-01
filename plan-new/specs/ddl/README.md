# S03 (`specs/ddl/`). PostgreSQL 19 DDL, 33 роли и матрица 4-командного InitPlan RLS

> Маршрутный индекс: [`../S03-DATABASE-PG19-DDL-AND-RLS-MATRIX.md`](../S03-DATABASE-PG19-DDL-AND-RLS-MATRIX.md) · Общий индекс: [`../README.md`](../README.md)

Спецификация **S03** (`228 KB`) разбита на 8 модульных срезов (`11–43 KB`). Запрещено загружать все 8 файлов сразу — читайте только срез своей клетки/фазы и карточки `EX.Y`.

| Срез | Файл | Размер | Содержание | Карточки `EX.Y` |
|---|---|---:|---|---|
| **S03.1** | [`01-roles-verifier-gucs-and-meta-outbox.md`](./01-roles-verifier-gucs-and-meta-outbox.md) | ~43 KB | 33 роли PG 19, `CatalogVerifier` V1–V8, GUC `flexcrm.*`, `public.tenant_binding` (`incarnation`), `meta.schema_migrations` и `integration.*` | `E1.2`, `E1.4`, `E3.3`, `E4.1` |
| **S03.2** | [`02-control-plane-ddl.md`](./02-control-plane-ddl.md) | ~34 KB | Plane 1 `flexcrm_control`: `provisioning`, `identity`, `entitlements`, `billing`, `ai_metering`, `marketplace` | `E6.4`, `E6.5`, `E9.4` |
| **S03.3** | [`03-crm-org-and-access-ddl.md`](./03-crm-org-and-access-ddl.md) | ~19 KB | Plane 2 `org` и `access`: `AzGuard`, сессии ролей `(account_id, session_id)`, 9-арг. `verify_epoch_fence_v1`, anti-lockout, `acc_app_seat_assignments` | `E6.1..E6.4` |
| **S03.4** | [`04-crm-platform-and-workflows-ddl.md`](./04-crm-platform-and-workflows-ddl.md) | ~36 KB | Plane 2 платформенное кольцо CRM: `settings`, `entities`, `views`, `projects`, `boards`, `mod`, `smart_process`, `workflows` | `E5.1..E5.5`, `E7.3`, `E9.1` |
| **S03.5** | [`05-crm-domain-and-verticals-ddl.md`](./05-crm-domain-and-verticals-ddl.md) | ~19 KB | Plane 2 прикладные домены CRM (`sales`, `tasks`, `calendar`, `attendance`, `commerce`) и вертикали (`vert_construction`, `vert_hospitality`) | `E7.1..E7.5`, `E9.2`, `E9.3` |
| **S03.6** | [`06-files-messenger-and-feed-ddl.md`](./06-files-messenger-and-feed-ddl.md) | ~37 KB | Plane 2 клетки `files`, `messenger` (`notifications`) и `feed` (`audit` WORM + `SECURITY DEFINER`) | `E3.2`, `E3.4`, `E8.1..E8.4` |
| **S03.7** | [`07-ai-schemas-ddl.md`](./07-ai-schemas-ddl.md) | ~11 KB | Plane 2 клетка `apps/ai` (`ai`, `ai_agt`, `ai_knk` `halfvec`, `ai_pxm`) | `E4.2`, `E10.1..E10.4` |
| **S03.8** | [`08-initplan-rls-matrix-all-planes.md`](./08-initplan-rls-matrix-all-planes.md) | ~29 KB | Сводная матрица всех 4-командных `InitPlan` RLS-политик Plane 1 + Plane 2 | `E4.2`, `E6.6` |
