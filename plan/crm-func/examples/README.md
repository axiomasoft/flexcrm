# Примеры и повторение проверок

## Открыть в браузере

- В [Диске](ui/index.html#drive) переключите сетку и список, найдите файл, откройте доступ и версии. В [сквозном показе](ui/index.html#flow) пройдите восемь шагов от сообщения до подтверждения результата.
- В [интерактивной студии](ui/studio.html#task) проверьте смену роли, повторную сдачу задачи, работу с карточкой сделки, календарём, чатом, лентой и доской. Для [сохранённых размеров](ui/observed.html) использованы схемы без содержимого рабочей сессии.
- Сверьте [снимки Bitrix24](../specs/coverage/frames.md), [размеры](../../../Bitrix24/flex/LAYOUT.md), [карты экранов](../specs/ui/screens.md), [пример темизации](ui/office.css) и собственную оболочку на [390](lab/task-390.png) и [1440](lab/task-1440.png) пикселях.

Макеты автономны и используют вымышленные значения. Экран чата показывает компоновку и точки подключения Chatom. Реальное приложение использует компоненты владельцев. [Публичные интерфейсы пакетов](packages/README.md) включают будущие расширения, которые появятся только после отдельных поставок.

## Сверить изменения

- [Миграции по карточкам](records/migrations.md) · [PostgreSQL 19 и квитанция](db/README.md) · [Этапы выкладки](../specs/data/rollout.md).
- [Регистрация](contracts/route-list.json) · [OpenAPI](contracts/openapi-route-drift.json) · [Сопоставление edge](contracts/edge-drift.json) · [Примеры Wire](contracts/interapp.json) · [Повторы и контроль](contracts/operations.json).
- Входы и результаты отдельных шагов по фазам [01](records/F01.md) · [02](records/F02.md) · [03](records/F03.md) · [04](records/F04.md) · [05](records/F05.md) · [06](records/F06.md) · [07](records/F07.md) · [08](records/F08.md) · [09](records/F09.md).
- [Среда Nuxt и замеры](lab/README.md) · [Лабораторный отчёт](lab/report.json) · [Исходная сборка](lab/baseline.json).

## Перепроверить рабочее пространство

[Интерактивная модель прав](scope/workspace.html#project-doc) использует 48 примеров. После изменения JSON повторить build.py для автономной версии. [Контрольные случаи](scope/cases.json) и [их модель](scope/check.py) описывают ожидаемые решения. Прикладные пробы [Tenant и AzGuard](../specs/packages/AZGUARD.md) и [Vaulter](../specs/packages/VAULTER-SCOPE.md) загружают классы с проверенных ревизий. Сопоставьте их с [испытанием SQL](../specs/data/scope.md) и [матрицей по продуктовым модулям](../specs/SCOPE.md#matrix).

Проверить [исходный resolver](scope/vaulter-boundary.php) и [кандидат обновления](scope/packman-boundary.php) на двух компаниях. До подключения SPI выполнить из корня следующие команды.

```bash
php8.5 plan/crm-func/examples/scope/vaulter-boundary.php
php8.5 plan/crm-func/examples/scope/packman-boundary.php "$HOME/projects/packages"
plan/crm-func/examples/scope/php86.sh plan/crm-func/examples/scope/vaulter-boundary.php
plan/crm-func/examples/scope/php86.sh plan/crm-func/examples/scope/packman-boundary.php "$HOME/projects/packages"
```

[Результаты до внедрения](scope/packman-proof.json) и [проверка владельца](scope/vaulter-proof.json) фиксируют предел текущего адаптера. После изменения хоста в F1.12 применять `--require-owner-spi` для первой программы, после F1.7 также `--require-host-resolver` для второй. В этих режимах обе программы сегодня завершаются отказом. Пошаговая [инструкция по pin и кандидатам](../specs/packages/AZGUARD.md) содержит отдельный эксперимент для обоих наборов SHA.

Для ленты сверить сохранённый [результат четырёх вариантов](scope/feed-event-proof.json) с повторным запуском [примера](scope/feed-event.php). Нужен собранный Composer autoload в `tools/vendor` на PHP 8.6. Эта проверка использует реальные классы Feed и построитель конвертов без подключения к БД. [Отдельный прогон PostgreSQL](review/pg19.json) проверяет исполнение SQL на той же модели адресации. Действующий PgFeedEvents требует правки из [F5.1](../phases/phase-05-views/F5.1.md).

```bash
plan/crm-func/examples/scope/php86.sh plan/crm-func/examples/scope/feed-event.php
```

## Пересобрать книгу

В корне репозитория использовать Python 3 с markdown-it-py, PHP, Git и установленный Playwright проекта с Chromium. Для проверки внешних write sets нужны checkout пакетов согласно [реестру](../specs/packages/AUDIT.md). Реестр [tasks.json](../phases/tasks.json) и §0–§6 каждой карточки изменяются согласованно. При изменении API обновить также соответствующие строки и JSON из [каталога](../specs/api/README.md). Параметр `stepOperations` задаёт список идентификаторов на каждый шаг. У шага без HTTP он пуст.

```bash
python3 plan/crm-func/examples/edge.py
python3 plan/crm-func/examples/indexes.py
python3 plan/crm-func/examples/contracts/check.py
python3 plan/crm-func/examples/scope/check.py
python3 plan/crm-func/examples/check.py
python3 plan/crm-func/examples/review/check.py
python3 plan/crm-func/examples/build.py
node plan/crm-func/examples/check.mjs
node plan/crm-func/examples/studio-check.mjs
php tools/bin/docs-check
```

[indexes.py](indexes.py) строит граф, сводки, READINESS и trace, затем [records.py](records.py) собирает блоки DDL и примеры по операциям. [build.py](build.py) проверяет относительные пути и внутренние якоря. Схемы Mermaid хранятся как SVG по хешу текста. При добавлении или замене схемы подготовить во временном каталоге `npm install --ignore-scripts --no-audit --no-fund mermaid@11.17.2` и передать путь к `node_modules/mermaid/dist/mermaid.min.js` в переменной `MERMAID_JS`. [Рендерер](diagrams.mjs) использует локальный Chromium. Готовую [книгу](../index.html) можно открыть через file://. Для ссылок на исследования и исходники сохранить структуру репозитория.
