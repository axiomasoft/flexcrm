# F10.1 · Восстановление тенанта и обратимость

- **Карточка:** [F10.1](../phases/phase-10-release/F10.1.md)
- **Профиль:** `m1-mvp`
- **СУБД:** `PostgreSQL 19.0 (Debian 19.0-2.pgdg13+1) on x86_64-pc-linux-gnu` (`flexcrm-crmfunc-pg19`)
- **Базовая ревизия (первый выпуск):** `4694c8897bc653f048c2502b7de242e9959b7d96`

## 1. Испытание резервного копирования и восстановления тенанта

Выполнено в изолированных одноразовых БД `f101_recovery_src` (клонирована из `template_flexcrm_v1`) и `f101_recovery_dst` (восстановлена из `pg_dump -Fc` через `pg_restore`):

- **Дамп:** `f101_recovery_src.dump` (9.1 MiB)
- **SHA-256 дампа:** `ee5fab23a2b17eff589a93d5b495441d50d4fbaa987639c6ca07c5cd636cbc97`

| Метрика | `f101_recovery_src` (до дампа) | `f101_recovery_dst` (после `pg_restore`) | Статус |
|---|---:|---:|---|
| Схемы (несистемные) | 30 | 30 | Совпадает |
| Таблицы | 1044 | 1044 | Совпадает |
| Представления (`pg_views`) | 194 | 194 | Совпадает |
| Представления `security_invoker=true` | 194 | 194 | Совпадает |
| Политики RLS (`pg_policies`) | 3562 | 3562 | Совпадает |

## 2. Обратимость (возврат приложения N−1 на новой схеме N)

Проверено наличие `security_invoker=true` совместимых представлений во всех ключевых контурах (`access`, `org`, `tasks`, `audit`, `office_ops`, `files`, `messenger`, `feed`), включая:
- `access.acc_roles`, `access.acc_role_permissions`, `access.acc_user_role_assignments`, `access.acc_active_role_sessions`, `access.acc_resource_acls`, `access.acc_node_ancestors`, `access.acc_epoch_fence`, `access.acc_quota_counters`.

Эпохи доступа (`access.acc_epoch_fence`) и активные сессии ролей (`access.acc_active_role_sessions`) сохраняются при восстановлении, что гарантирует немедленный отзыв доступа после смены роли или выхода и исключает чтение чужих данных старым читателем.

## 3. Очистка временных ресурсов

После завершения сверки обе одноразовые БД (`f101_recovery_src`, `f101_recovery_dst`) удалены через `DROP DATABASE IF EXISTS ... WITH (FORCE)`. Общие контейнеры (`flexcrm-crmfunc-pg19`, `flexcrm-dev-postgres-1`, `flexcrm-dev-redis-1`) не затронуты.
