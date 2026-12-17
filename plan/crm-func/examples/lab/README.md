# Стенд интерфейса и минимальные эксперименты

[Сравнение и решение](../../specs/PLUGINS.md) · [Протокол приёмки](../../specs/S06-acceptance.md) · [Сырые результаты](report.json) · [Версии, даты публикации, типы и peer](versions.json)

## Что запущено 17.12.2026

Временный Nuxt 4.7.1, Vue 3.6.0-rc.19, TypeScript 5.9.3, Naive UI 2.45.3. Node 26.13.1, Playwright 1.65.2, Chromium 159.0.8154.6, Linux x86_64. Установлены только в отдельное дерево. [Конфигурация](nuxt.config.ts) повторяет клиентский режим, compatibility v5 и разрешение Vapor из [проекта](../../../../frontend/nuxt.config.ts). Проверялась обычная SFC. Для повтора скопировать лабораторию вне checkout. Нужен свободный 49197 на loopback.

```bash
work=$(mktemp -d)
cp -R plan/crm-func/examples/lab/. "$work/"
cd "$work"
npm ci --legacy-peer-deps --ignore-scripts --no-audit --no-fund
./node_modules/.bin/playwright install chromium
bash run.sh
python3 meta.py
```

Первая установка использовала `npm install --save-exact --ignore-scripts --legacy-peer-deps --no-audit --no-fund` с версиями [package.json](package.json). Входы v6 вида `@fullcalendar/daygrid@7.2.0` дали ETARGET. На v7 нужны subpaths [вот этого SFC](app/app.vue), отдельные стили и temporal-polyfill. [Сценарий](run.sh) собирает статический клиент, выполняет vue-tsc с skipLibCheck и запускает [браузерные проверки](probe.mjs). [Метаданные](meta.py) читают установленный manifest и npm time, требуют сеть. Версия RC может не удовлетворить диапазону stable peer. Успех этого опыта не гарантирует установку со строгими peer в продукте.

| Проба | Наблюдение | Что обязательно повторить в карточке |
|---|---|---|
| nuxt generate и vue-tsc | Клиент 906,18 kB, gzip 288,16 kB. Предупреждение Vite о чанке >500 kB. Проверка типов приложения прошла | Разнести движки по ленивым маршрутам, строгий pnpm lock, проверить существующие плагины и бюджеты по разности сборок |
| 390 и 1440 × 900 | Кнопка Naive меняет состояние, видны дерево и canvas Vue Konva. FullCalendar получает 1 000 записей, видны 84 подписи при лимите 3. Ширина документа совпала с окном | Тема, экранный диктор, касание, DST, перенос с серверным отказом |
| TanStack Virtual | Из 10 000 строк при прокрутке до 9999 в DOM осталось 11 на обеих ширинах | Переменные высоты, позднее изображение, возврат к фокусу, prepend при открытом меню |
| Pragmatic DnD | Playwright перетащил элемент мышью. Один drop, вызваны оба disposer | Несколько колонок, позиция с фильтром, WIP, мобильное меню |
| Frappe Gantt | 300 полос, 3 473 узла, 42,7 мс одного создания DOM. В предварительном прогоне 74,3 мс | Отдельно измерить paint со стилями, серверные связи, окна 50 и 100 строк. Этот замер не p95 |
| Tiptap и Yjs | Вставка символа дала «БА». Два Y.Doc после обмена и дубликата содержали оба ключа | Проверять реальный Hub, соединение двух вкладок, доступ и повтор checkpoint отдельно |
| GrapesJS | Одна страница прошла getProjectData → JSON → loadProjectData с восстановлением строки | Это не тест безопасного опубликованного HTML. Отложить свободный экспорт |
| Сборки ESM | esbuild 0.28.2, browser ES2022, minify, Vue внешний, gzip level 9. У Automerge нет загрузчика wasm в этом стенде | Размер отдельного JS-входа не включает CSS и пересечения чанков. В таблице нет вымышленных результатов для неподключённых движков |

## Контрольная сборка FlexCRM

Отдельная копия файлов на `4694c889`. В первой копии отсутствовал vitest.config.ts, тестовый импорт не разрешился. После восстановления штатной конфигурации прошли 18 файлов, 42 теста, архитектура, типы, generate, проверка 21 чанка входа и браузерные login, panels, lists-drafts. Сеть и авторизация заменены официальной фикстурой [staticSpa](../../../../frontend/tests/staticSpa.mjs) и [workspaceFixture](../../../../frontend/tests/workspaceFixture.mjs).

```bash
work=$(mktemp -d)
cp -a frontend/{app,theme,tests,scripts,local-packages,public,package.json,pnpm-lock.yaml,nuxt.config.ts,tsconfig.json,vitest.config.ts} "$work/"
cp plan/crm-func/examples/lab/baseline.mjs "$work/"
cd "$work"
export NUXT_TELEMETRY_DISABLED=1
pnpm install --prefer-offline --frozen-lockfile --ignore-scripts
pnpm check:architecture && pnpm typecheck && pnpm test
pnpm generate && pnpm check:bundle && pnpm test:browser
node baseline.mjs
```

[Сборщик](baseline.mjs) открывает каждый раз новый контекст, один фильтр, одну задачу и панель дважды. Intel i7-14700K без эмуляции медленного CPU и RTT. [40 проб по ширинам](baseline.json), время в мс по порядковой статистике ⌈n·q⌉. Начало готовности по кликабельной строке, открытие по роли log внутри dialog. Снимки содержат синтетические данные.

| Экран | Готовность p50 / p95 | Первое открытие | Повтор | Узлы / JS / API за сценарий |
|---|---|---|---|---|
| [390 × 900](task-390.png) | 177 / 299 | 109 / 114 | 31 / 44 | 372 / 49 / 8 |
| [1440 × 900](task-1440.png) | 182 / 305 | 104 / 117 | 32 / 46 | 372 / 49 / 8 |

Одиночная задача измеряет текущую оболочку. Переносить эти цифры на реальный Chatom, сеть, большие выдачи или разные роли нельзя. Нагрузочный допуск остаётся в F0.3 и F10.2.
