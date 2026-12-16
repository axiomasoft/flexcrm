# Контракт Backend ↔ Frontend API (Итерация 1)

## 1. Существующие контракты аутентификации и контекста

Фронтенд-клиент (`core/api/httpClient.ts`) интегрируется напрямую с маршрутами, уже реализованными в PHP-ячейках:

### 1.1. IdP (`apps/central/routes/auth.php`, `sanctum.php`)
- `GET /sanctum/csrf-cookie` → `204` (устанавливает `XSRF-TOKEN` и `flexcrm_session`).
- `POST /api/v1/auth/login` (`X-XSRF-TOKEN`)
  - Запрос: `{ email, password, device_name }`
  - Ответ: `{ two_factor: true }` **или** `{ identity_id, refresh_token, accounts: [{ account_id, slug, display_name, status, last_company_id }] }`
- `POST /api/v1/auth/two-factor-challenge`
  - Запрос: `{ code }` (6 цифр) **или** `{ recovery_code }` (32 символа)
  - Ответ: `{ identity_id, refresh_token, accounts }`
- `POST /api/v1/auth/forgot-password` → `{ email }` → `200 { status: "accepted" }`
- `POST /api/v1/auth/reset-password` → `{ email, token, password, password_confirmation }` → `200 { status: "password_reset" }`
- `POST /api/v1/auth/refresh` → `{ refresh_token }` → `200 { refresh_token, account_id?, expires_in, assertion? }`
- `POST /api/v1/auth/switch-account` (`Idempotency-Key`) → `{ account_id, company_id? }` → `200 { account_id, company_id, expires_in, assertion, replay_until }`
- `POST /api/v1/auth/logout` → `204`
- `POST /api/v1/auth/logout-all` → `{ include_tokens?: boolean }` → `204`

### 1.2. Tenant-контекст и доступ (`apps/crm/routes/api_org.php`, `api_access.php`)
- `GET /api/v1/auth/me` → профиль, `account_id`, `company_id`, `company_mode`, `active_role_id`, `session_epoch`, `locale`, `timezone`
- `GET /api/v1/auth/accounts` → список доступных рабочих пространств
- `POST /api/v1/auth/switch-role` (`Idempotency-Key`, `FlexCrm-Company-Id`, `FlexCrm-Active-Role`)
  - Запрос: `{ company_id, role_id }`
  - Ответ: `{ company_id, active_role_id, role_code, role_revision, session_epoch, company_mode, ui_capabilities_hash }`
- `GET /api/v1/access/effective-permissions` → `{ permissions, ui_capabilities_hash }`

**Обязательные заголовки:**
- `X-XSRF-TOKEN` (на мутирующих запросах)
- `Idempotency-Key` (UUIDv4, на `switch-account`, `switch-role`, `tokens`, мутациях)
- `FlexCrm-Company-Id` и `FlexCrm-Active-Role` (консистентность активного контекста; заголовки с префиксом `X-FlexCrm-*` запрещены правилом `NL-CF10-WIRE-HEADER`)
- Ошибки нормализуются по **RFC 9457** (`application/problem+json`: `type`, `title`, `status`, `error_code`, `detail`, `errors?`).

---

## 2. Контракт Shell & Navigation Bootstrap (`GET /api/v1/ui/bootstrap`)

> **Примечание о текущем состоянии бэкенда:** В `modules/crm/Access` уже реализован `ResolveUiPlacementsQuery` (`GET /api/v1/access/ui/placements`) и 9 слотов `PlacementSlot`, но операция ещё не смонтирована в `OperationServiceProvider`. Ниже описан целевой контракт «толстого бэкенда», который объединяет контекст сессии, права, дерево левого меню, контекстное верхнее горизонтальное меню, вкладки встроенных приложений (`workspace_rail`) и опциональный `theme_patch` арендатора. Пока бэкенд не смонтирует этот эндпоинт, его полностью эмулирует `mockTransport.ts` в режиме `apiMode: "mock"`.

### 2.1. Схема ответа `200 OK`

```json
{
  "schema_version": "ui-bootstrap/v1",
  "tenant": {
    "account_id": "01941234-aaaa-7000-8000-000000000001",
    "slug": "buro-sever",
    "display_name": "Бюро Север",
    "logo_text": "FlexCRM",
    "subdomain_host": "buro-sever.flex1.ru",
    "theme_patch": {
      "version": 1,
      "vars": {
        "--color-action-primary": "#0070e0"
      }
    }
  },
  "context": {
    "company_id": "01941234-bbbb-7000-8000-000000000010",
    "company_name": "ООО «Бюро Север»",
    "companies": [
      { "company_id": "01941234-bbbb-7000-8000-000000000010", "name": "ООО «Бюро Север»" }
    ],
    "active_role_id": "role_head",
    "active_role_name": "Руководитель отдела",
    "switchable_roles": [
      { "role_id": "role_head", "code": "department_head", "name": "Руководитель отдела" },
      { "role_id": "role_manager", "code": "manager", "name": "Менеджер" }
    ],
    "locale": "ru-RU",
    "timezone": "Europe/Moscow",
    "ui_capabilities_hash": "sha256:9f2c...",
    "role_epoch": 4
  },
  "navigation": {
    "default_route": "/messenger/chats",
    "sidebar": [
      {
        "id": "my-day",
        "type": "item",
        "section_group": "primary",
        "title": "Мой день",
        "icon": "calendar-check",
        "route": "/my-day/today",
        "badge_count": 0,
        "top_menu": [
          { "id": "today", "title": "Сегодня", "route": "/my-day/today", "priority": 100 },
          { "id": "inbox", "title": "Входящие", "route": "/my-day/inbox", "priority": 90, "badge_count": 3, "badge_tone": "alert" }
        ]
      },
      {
        "id": "teamwork",
        "type": "group",
        "section_group": "primary",
        "title": "Совместная работа",
        "icon": "layers",
        "default_expanded": true,
        "children": [
          {
            "id": "messenger",
            "type": "item",
            "title": "Мессенджер",
            "icon": "message-circle",
            "route": "/messenger/chats",
            "badge_count": 5,
            "badge_tone": "primary",
            "quick_create": { "title": "Новый чат", "action": "messenger.create_chat" },
            "top_menu": [
              { "id": "chats", "title": "Чаты", "route": "/messenger/chats", "priority": 100, "badge_count": 5, "badge_tone": "primary" },
              { "id": "channels", "title": "Каналы", "route": "/messenger/channels", "priority": 90 },
              { "id": "clients", "title": "Клиентские диалоги", "route": "/messenger/clients", "priority": 80, "badge_count": 2, "badge_tone": "alert" },
              { "id": "telephony", "title": "Телефония", "route": "/messenger/telephony", "priority": 70 },
              { "id": "settings", "title": "Настройки", "route": "/messenger/settings", "priority": 20 }
            ],
            "workspace_rail": {
              "mode": "embedded_vertical_tabs",
              "tabs": [
                { "id": "chats", "title": "Чаты", "icon": "message-circle", "route": "/messenger/chats", "badge_count": 5, "badge_tone": "primary" },
                { "id": "channels", "title": "Каналы", "icon": "radio", "route": "/messenger/channels" },
                { "id": "clients", "title": "Клиенты", "icon": "headset", "route": "/messenger/clients", "badge_count": 2, "badge_tone": "alert" },
                { "id": "copilot", "title": "Агент AI", "icon": "sparkles", "route": "/messenger/copilot" },
                { "id": "notifications", "title": "Уведомления", "icon": "bell", "route": "/messenger/notifications", "badge_count": 3, "badge_tone": "alert" },
                { "id": "calls", "title": "Звонки", "icon": "phone", "route": "/messenger/telephony" },
                { "id": "settings", "title": "Настройки", "icon": "settings", "route": "/messenger/settings", "position": "bottom" }
              ]
            }
          }
        ]
      }
    ]
  },
  "topbar_actions": {
    "global_search_enabled": true,
    "notifications_unread": 3
  }
}
```

### 2.2. Правила обработки на фронтенде (Thin Client)
1. **Сервер фильтрует права и тарифы:** Фронтенд рендерит ровно те `sidebar`-пункты, `top_menu`-вкладки и `workspace_rail.tabs`, которые вернул сервер. При переключении роли (`POST /api/v1/auth/switch-role`) или компании/пространства фронтенд сбрасывает кеш TanStack Query и заново запрашивает `GET /api/v1/ui/bootstrap`.
2. **Приоритеты верхнего горизонтального меню:** Элементы `top_menu` сортируются по убыванию `priority`. При сужении шапки элементы с меньшим приоритетом автоматически уходят в выпадающее меню `«Ещё»`, но активный элемент всегда остаётся видимым.
3. **Кастомизация темы арендатором:** `tenant.theme_patch` валидируется и применяется через `@themeply/core/tenant` (`applyTenantThemePatch`) и реактивно пересчитывает `GlobalThemeOverrides` Naive UI через `useNaiveTheme()`.
