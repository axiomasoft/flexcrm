# Архитектура фронтенда FlexCRM (Cloud Subdomains, Edge Proxy, Модули и FlexCSS)

## 1. Облачная и On-Prem топология: поддомены и API

При создании рабочего пространства FlexCRM в облаке оно получает собственный поддомен (`<tenant>.flex1.ru`) или привязанный домен из `provisioning.cp_domains`.

**Ключевой архитектурный выбор — Same-Origin Edge Routing (единый origin):**
Браузер открывает `https://<tenant>.flex1.ru`, откуда получает и статику фронтенда, и проксированный API бэкенда.

```
  Браузер (https://buro-sever.flex1.ru)
        │
        ▼  TLS 1.3 (единый origin — без CORS preflight, HttpOnly SameSite=Lax cookies)
┌──────────────────────────────────────────────────────────────────────┐
│  edge-proxy (Nginx, единственная точка входа :80/:443)               │
│  Передаёт Host, X-Forwarded-Host, X-Forwarded-Proto, X-Forwarded-For │
├──────────────────────────────┬───────────────────────────────────────┤
│  /sanctum/csrf-cookie        │                                       │
│  /api/v1/auth/* (кроме       │  ──► central-http:8080                │
│    switch-role)              │                                       │
│  /api/v1/identity/*          │                                       │
│  /api/v1/store, billing,     │                                       │
│  /api/v1/entitlements        │                                       │
├──────────────────────────────┼───────────────────────────────────────┤
│  /api/v1/auth/switch-role    │                                       │
│  /api/v1/access/*            │  ──► crm-http:8080 (tenant-scoped)    │
│  /api/v1/org/*               │                                       │
│  /api/v1/ui/* (bootstrap)    │                                       │
│  /api/v1/search, verticals   │                                       │
├──────────────────────────────┼───────────────────────────────────────┤
│  /api/v1/comms/*, discuss.*  │  ──► messenger-http:8080              │
│  /api/v1/notifications/*     │                                       │
│  /broadcasting/*             │                                       │
├──────────────────────────────┼───────────────────────────────────────┤
│  /app (WebSocket upgrade)    │  ──► reverb:8081                      │
├──────────────────────────────┼───────────────────────────────────────┤
│  /api/v1/files, drives, docs │  ──► files-http:8080                  │
│  /api/v1/feed, audit, groups │  ──► feed-http:8080                   │
│  /api/v1/ai, /mcp            │  ──► ai-http:8080                     │
├──────────────────────────────┼───────────────────────────────────────┤
│  / , /_nuxt/* ,              │  ──► frontend:8080 (статический SPA)  │
│  /runtime-config.json        │      (Cache-Control: immutable /      │
│                              │       no-store для index & config)    │
└──────────────────────────────┴───────────────────────────────────────┘
```

### Почему Same-Origin лучше отдельного `api.flex1.ru`:
1. **Нулевой CORS-оверхед:** Нет предварительных `OPTIONS` preflight-запросов перед каждым `POST/PATCH`.
2. **Безопасные куки Laravel Sanctum:** Сессионная кука `flexcrm_session` (`HttpOnly; Secure; SameSite=Lax`) и `XSRF-TOKEN` работают на каждом поддомене и на кастомных доменах клиентов без `SameSite=None` и проблем с Safari ITP.
3. **Неизменный Docker-образ:** Один контейнер `frontend` обслуживает любой поддомен; среда (`apiMode`, `baseDomain`, Reverb host) настраивается монтированием `/runtime-config.json`.
4. **Аутентификация на поддомене:**
   - Фронтенд извлекает подсказку поддомена из `window.location.hostname` (`resolveTenantSubdomain()`), но **никогда** не доверяет ему как доказательству доступа — окончательное разрешение арендатора и проверка прав всегда выполняются бэкендом по криптографически подтверждённой сессии/assertion (`S11`).
   - В dev-окружении `frontend/docker/nginx.edge-dev.conf` воспроизводит эту схему для доменов `*.flexcrm.localhost`.

---

## 2. Аудит пробелов в `compose.prod.yaml` (чек-лист для бэкенд-команды)

При анализе `compose.prod.yaml` и маршрутов ячеек выявлены конкретные расхождения в `edge-proxy`, которые необходимо исправить при подключении живого бэкенда (в рамках отдельной бэкенд-задачи, не затрагиваемой текущим фронтенд-PR):

1. **Потеря заголовка `Host`:** В `compose.prod.yaml` директива `proxy_set_header Host $host;` задана только для `location /app`, но отсутствует в `/api/v1/*` и `/`. Для распознавания поддоменов из `provisioning.cp_domains` нужно пробрасывать `Host`, `X-Forwarded-Host`, `X-Forwarded-Proto` и `X-Forwarded-For`.
2. **Непроксированные пути `central-http`:** `/sanctum/csrf-cookie`, `/api/v1/identity`, `/api/v1/aifina`, `/api/v1/entitlements` сейчас попадают в `location /` (`crm-http`) вместо `central-http`.
3. **Конфликт `POST /api/v1/auth/switch-role`:** Префикс `/api/v1/auth` целиком уходит на `central-http` (где `IdentityController::switchRole()` всегда возвращает `403 tenant_role_switch_required`), тогда как реальный переключатель ролей смонтирован в `apps/crm/routes/api_access.php`. В Nginx нужен точный маршрут `location = /api/v1/auth/switch-role { proxy_pass http://crm-http:8080; }` выше `location /api/v1/auth`.
4. **Недостающие префиксы ячеек:** `/api/v1/docs`, `/api/v1/sheets`, `/api/v1/templates`, `/api/v1/legal-holds`, `/api/v1/collab` → `files-http`; `/api/v1/discussions`, `/api/v1/realtime` → `messenger-http`; `/api/v1/groups`, `/api/v1/polls`, `/api/v1/erasure` → `feed-http`.
5. **Динамический маршрут `/api/v1/ui/bootstrap`:** При реализации на бэкенде (`crm-http`) префикс `/api/v1/ui` должен проксироваться в `crm-http`.

---

## 3. Структура папок фронтенда и направленность зависимостей

```
frontend/
├── theme/theme.config.ts           # Единый источник дизайн-токенов (Themeply)
├── local-packages/themeply/        # Упакованные tarballs @themeply/*
├── public/runtime-config.json      # Runtime-конфигурация (без пересборки)
├── docker/                         # Dockerfile, nginx.frontend.conf, nginx.edge-dev.conf
├── scripts/sync-themeply.sh        # Сборка tarballs из пакета Themeply
├── app/
│   ├── assets/styles/              # _tokens.scss, _mixins.scss, _motion.scss, main.scss
│   ├── core/                       # Платформенный слой (0 зависимостей от UI/features)
│   │   ├── config/                 # Runtime config & subdomain resolver
│   │   ├── contracts/              # Valibot-схемы и TS-типы DTO + Shell API
│   │   ├── api/                    # ApiTransport, httpClient (Sanctum/CSRF), mockTransport
│   │   ├── navigation/             # Чистые алгоритмы дерева меню, overflow, breadcrumbs
│   │   └── icons/                  # Реестр локальных SVG-иконок (lucide-vue-next)
│   ├── composables/                # Общая логика приложения, включая useAppNaiveTheme
│   ├── stores/                     # Pinia: session.store.ts, shell.store.ts
│   ├── components/
│   │   ├── ui/                     # Фасад Fx* над Naive UI + чистые Vapor-листья
│   │   ├── navigation/             # Data-driven NavTree, NavGroup, NavItem, NavHorizontalBar
│   │   └── layout/                 # AppShell, ShellHeader, ShellSidebar, ShellSectionRail, ShellUserMenu
│   ├── features/                   # Независимые бизнес-модули (не импортируют друг друга)
│   │   ├── auth/                   # Login, 2FA, ForgotPassword, AccountSelector
│   │   │   └── composables/        # useAuthFlow управляет шагами входа
│   │   └── workspace/              # EmbeddedRailWorkspace, SectionOverviewView
│   ├── layouts/                    # auth.vue, default.vue
│   ├── middleware/                 # auth.global.ts
│   ├── plugins/                    # 01.runtime-config.client.ts, 02.vue-query.ts
│   ├── pages/                      # index, login, messenger/[...slug], [...section]
│   ├── app.vue                     # NConfigProvider (ruRU + Themeply overrides)
│   └── error.vue
└── tests/                          # Vitest unit & component specs
```

**Правило направленности импортов:**
`core/` ← `stores/` ← `components/ui/` ← `components/{navigation,layout}/` ← `features/*/` ← `pages/`.
Бизнес-фичи (`features/auth`, `features/workspace`, будущий `features/messenger`) не импортируют файлы друг друга напрямую и не импортируют `naive-ui` в обход `components/ui/Fx*`.

**Где хранить composables**

- В `app/composables/` живёт логика уровня всего приложения, например применение темы в `app.vue`. Общие composables не зависят от `features/`.
- Логику одного модуля храним в его `composables/` и импортируем явно. Например, `pages/login.vue` использует `features/auth/composables/useAuthFlow.ts`. Не добавляем все модули в глобальное сканирование Nuxt.
- Если логика нужна только одному компоненту, её можно оставить в `<script setup>`. Подкаталоги создаём по мере появления файлов.

**Проверка прямых ссылок**

После сборки и запуска dev-стенда выполните `frontend/tests/spa-routes.sh` из корня проекта. Для другого адреса передайте его первым аргументом. Nginx должен отдавать HTML для `/login` и вложенных маршрутов без внешнего перенаправления, в том числе при несовпадении портов браузера и контейнера.

---

## 4. Методология вёрстки **FlexCSS** (Bitrix Air BEM-like + Scoped SCSS + `@layer`)

Вдохновлена системой классов Битрикс24 Air (`--air`, `--has-menu`, `menu-item-block`, `air-header__button`), адаптирована под изолированные SFC-компоненты Vue:

1. **Порядок CSS-каскада (`main.scss`):**
   `@themeply/css` слои → `@layer app.shell, app.components, app.overrides;`
2. **Именование классов внутри `<style scoped lang="scss">`:**
   - **Блок:** `.fx-<block>` (например, `.fx-sidebar`, `.fx-header`, `.fx-nav-item`, `.fx-subnav`, `.fx-rail`).
   - **Элемент:** `.fx-<block>__<element>` (`&__header`, `&__icon`, `&__label`, `&__counter`).
   - **Состояния и модификаторы — отдельные классы `.--<modifier>`:**
     ```scss
     .fx-nav-item {
       &__label { ... }
       &.--active { ... }
       &.--nested { ... }
       &.--collapsed { ... }
     }
     ```
     Такой синтаксис читается в DOM так же чисто, как в Битрикс24 (`class="fx-nav-item --active --nested"`), при этом `scoped` полностью исключает случайные коллизии между модулями.
3. **Запрет хардкода цветов и отступов:** В SCSS-стилях компонентов используются только CSS-переменные Themeply (`var(--color-*)`, `var(--space-*)`, `var(--radius-*)`, `var(--shadow-*)`) и миксины из `app/assets/styles/_mixins.scss` (которые подключаются автоматически через Vite `additionalData` и не генерируют дублирующийся CSS).
4. **Чистая граница Vapor Mode:** Компоненты с `<script setup vapor lang="ts">` (`FxCounterBadge.vue`, `FxStatusDot.vue`) не содержат Naive UI внутри себя, не вызывают `getCurrentInstance()` и откатываются снятием атрибута `vapor`.
