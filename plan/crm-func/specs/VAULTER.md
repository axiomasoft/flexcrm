# Vaulter для диска и всех файлов

[Доработка пакета](../phases/phase-01-foundation/F1.6.md) · [Интеграция диска](../phases/phase-03-office/F3.1.md) · [Пример вызова](../examples/packages/VaulterSelection.vue) · [Холсты и Collaboration](packages/COLLABORATION.md)

В FlexCRM закреплён Vaulter `c8984a1b8613462f7e4774f3f6330c894096f25b`. Ветка проекта `feat/drive-browse-comment-tenancy` опубликована на `9faf9893f6ae0fb136077cdae0ad45caf47c8df7`, а `main` на `cab9863a02b4f8b1ea80287fb214e3b92511d332`. Сверены публичный `packages/vue/src/index.ts`, экспорты `packages/vue/package.json` и компоненты. База F1.6 — `9faf9893f6ae0fb136077cdae0ad45caf47c8df7` на `feat/drive-browse-comment-tenancy`. Проверка `git merge-base --is-ancestor` подтверждает, что эта ветка включает и pin, и текущую main. Переносить выпуск на другую ветку можно после проверки свойств совместимости листинга, контекста комментариев и tenant-aware запросов к диску. На ветке проекта NodeList по-прежнему принимает один `selectedId`, Drive не пробрасывает слоты списка, `theme.css` отсутствует в exports. Сверка слоёв находится в [матрице пакетов](packages/AUDIT.md).

## Имеющиеся компоненты

- `VaulterDrive` принимает `driveId`, `initialParentId`, `viewMode`, `actions`, `confirm`. Ведёт собственные поиск, пагинацию, навигацию и одиночный выбор. Слоты `toolbar({ newFolder, canCreate, view, setView, searchTerm })`, `empty`, `error({ error, message })`. События `open-node(node)`, `node-selected(node)`, `share-node(node)`, `navigate(parentId)`. Их использовать в самостоятельном диске.
- `VaulterNodeList` принимает `nodes: Node[]`, `viewMode`, `selectedId`, `actions`, `loading`, `label`. События `select(node)`, `open(node)`, `action(action, node)`. Слоты `icon({ node, kind })`, `name({ node })`, `actions({ node, actions, run })`, `empty`, `loading`. `NodeId` — `string`, `NodeAction` — `rename | move | copy | trash | restore | purge | download | share`. Список предлагает действия через `node.abilities`, уже поддерживает roving tabindex, Enter, Space, F2, Delete.
- `VaulterBreadcrumb`, `VaulterFolderPicker`, `VaulterUploader`, `VaulterViewer`, `VaulterGrantsPanel`, `VaulterSharePanel` и `VaulterCommentsPanel` покрывают навигацию, загрузку, миниатюры, выдачу доступа и комментарии. FolderPicker предназначен для папок. Выбор файлов использует NodeList с фильтром и ограничением выборки.
- `createVaulterClient`, `VaulterPlugin`, `provideVaulterClient`, `createViewerRegistry`, `useNodes`, `useUpload`, `useGrants`, `useShares`, `useRevisions` и `useDocument` уже публичные. В [CompanyDrive](../../../frontend/app/features/drive/CompanyDrive.vue) оставить управляемые URL, scope, серверный поиск, пагинацию и действия, а видимые строки и выбор передать NodeList. `VaulterDrive` и локальный поиск одной папки одновременно не включать.
- В [DocumentWorkspace](../../../frontend/app/features/drive/DocumentWorkspace.vue) оставить текущий [DriveDocument](../../../frontend/app/features/drive/DriveDocument.vue), Editor Pro и Collaboration. `VaulterDocumentNode` поддерживает `readonly`, `collaboration`, `supportedSchemaVersion`, встроенное открытие и слоты ошибок, пригоден для облегчённого просмотра. Активная сессия документа существует в одном месте на экран.

## F3.2. Ссылка на существующий узел

На pin, ветке проекта и main присутствуют `NodeKind::Shortcut`, поле `shortcut_target_id` в схеме и `ShortcutPurgeLifecycle`. В этих ревизиях публичные OpenAPI, маршруты Drive и Vue-клиент не дают операций создания и разрешения такого узла. Для F3.2 использовать внутренний URL существующего node ID с обычной серверной проверкой доступа. Для личного быстрого доступа доступны `nodes.star(nodeId)`, `nodes.unstar(nodeId)` и `nodes.starred(driveId, query)`. Эти операции не копируют содержимое и не создают новую выдачу прав. Для явной публикации действует отдельная команда `shares.create(nodeId, input)` со сроком и отзывом. Копирование `nodes.copy(nodeId, destinationId, options)` создаёт другой узел. Параллельная таблица ярлыков для плана не требуется.

## F1.6. Управляемый выбор

Предлагаемые публичные типы из `@vaulter/vue` и параметры, общие для NodeList и Drive. Обработка целевого элемента, якоря и курсорных страниц общая. Composable остаётся внутренним компонентным кодом, потребитель управляет выбором через `v-model:selected-ids`.

```ts
import type { Node, NodeIconKind, NodeId } from '@vaulter/vue'

export type VaulterSelectionMode = 'single' | 'multiple'
export type VaulterSelectionReason = 'pointer' | 'keyboard' | 'navigation' | 'unavailable'

export interface VaulterSelectionProps {
  selectionMode?: VaulterSelectionMode
  selectedIds?: readonly NodeId[]
  isSelectable?: (node: Node) => boolean
}

export interface VaulterSelectionChange {
  readonly ids: readonly NodeId[]
  readonly visibleNodes: readonly Node[]
  readonly reason: VaulterSelectionReason
}

export interface VaulterPreviewSlot {
  node: Node
  kind: NodeIconKind
  selected: boolean
}
```

- Значение по умолчанию `single`. При отсутствии `selectedIds` сохраняются прежний одиночный выбор и контролируемый `selectedId` NodeList. При переданном массиве источник состояния — родитель, в single допускается максимум один ID. В multiple без массива набор ведёт компонент. `isSelectable` по умолчанию пропускает строки с `abilities.view`. Callback лишь сужает набор. Действия над строкой дополнительно ограничены `node.abilities`. Типы `NodeId`, массив входных `nodes`, события и их подписи сохраняются.
- `update:selectedIds(ids)` и `selection-change({ ids, visibleNodes, reason })` отправляются один раз для каждого отличающегося результата взаимодействия или сброса. Массив содержит уникальные ID. `visibleNodes` — только выбранные узлы из текущей выдачи. Параметр из родителя меняет отрисовку, его применение не отправляет обратное событие. `select(node)` и `node-selected(node)` в single сохраняют прежние точки вызова.
- В multiple обычный клик выбирает элемент. Cmd/Ctrl-клик и Space переключают его. Shift-клик и Shift+Space выбирают доступный диапазон от якоря в текущем порядке. Cmd/Ctrl+A добавляет доступные строки загруженной выдачи. Enter и двойной клик открывают узел. Поля и кнопки внутри строки сохраняют свои клавиши. Список объявляет `aria-multiselectable` и состояние каждой строки. После удаления сфокусированной строки фокус передаётся соседу.
- Переход list/grid, добавление страницы и фоновый ответ не сбрасывают ID. После смены папки/поиска Drive просит сброс с причиной `navigation`, а хост NodeList сбрасывает модель при смене собственного контекста. По явному отзыву или после подтверждённого удаления Drive и хост исключают ID с причиной `unavailable`. Отсутствие на одной странице не считается отзывом. Известную видимую строку с исчезнувшим `abilities.view` или изменившимся `isSelectable` список исключает из выбора сразу. Каждая серверная операция повторно проверяет право, версию и операцию.
- Новый слот `preview({ node, kind, selected })` в NodeList и Drive. Он доступен для узла с правом просмотра. Без слота показывается прежняя разметка, без дополнительного запроса. Для миниатюры хост получает разрешённый Vaulter preview после проверки состояния файла. Drive прокидывает `preview`, `icon`, `name`, `actions` и `loading` в NodeList, сохраняя `toolbar`, `empty` и `error` и Vue-fallback каждого слота.

## F1.6. Публичный CSS

Добавить публичный экспорт `"./theme.css": { "types": "./dist/theme.css.d.ts", "default": "./dist/theme.css" }` в `package.json`. Vite копирует `src/theme.css` и `src/theme.css.d.ts` в корень `dist/`. Декларация содержит `export {}` для импорта с побочным эффектом. Проверить оба файла в `npm pack --dry-run` и в потребителе с `noUncheckedSideEffectImports: true`, который импортирует `@vaulter/vue/theme.css` без глобального `declare module '*.css'`. Оставить существующий ESM и CJS entry и side effects для CSS. Файл применяет правила только внутри `[data-vaulter-theme]`, который ставит потребитель. Отдельные существующие стили компонентов читают токены через `var()` со своими прежними запасными значениями, чтобы импорты без темы сохраняли вид. Компоненты не записывают токены на `:root`. Для двух соседних экземпляров токены унаследованы из собственного контейнера. Если приложение переносит панель в portal, целевой контейнер получает те же значения.

| CSS variables в явной теме | Базовое значение | Применение |
|---|---|---|
| `--vaulter-surface`, `--vaulter-text`, `--vaulter-muted`, `--vaulter-border` | `#fff`, `#1f2937`, `#64748b`, `#e2e8f0` | Поверхность, текст, метаданные и границы диска, picker, диалога, загрузки, панелей доступа/комментариев и просмотра |
| `--vaulter-accent`, `--vaulter-selected`, `--vaulter-danger` | `#2563eb`, `#eff6ff`, `#b91c1c` | Контур фокуса, отметка выбранного, ошибки формы. Состояние выбора дополнительно передаётся через `aria-selected` |
| `--vaulter-radius`, `--vaulter-row-height`, `--vaulter-tile-min` | `8px`, `44px`, `180px` | Радиус панели, минимальная высота строки, минимальная ширина плитки. Прежняя сетка без темы использует имеющийся запасной минимум `8rem` |

Файлы владельца `vaulter`:

- Выбор и слоты — `packages/vue/src/components/VaulterDrive.vue`, `packages/vue/src/components/VaulterNodeList.vue`, новый `packages/vue/src/components/drive/selection.ts`, `packages/vue/src/index.ts`.
- CSS — новые `packages/vue/src/theme.css` и `packages/vue/src/theme.css.d.ts`, `packages/vue/vite.config.ts`, `packages/vue/package.json`. Изменения затрагивают следующие компоненты в `packages/vue/src/components/` `VaulterBreadcrumb.vue`, `VaulterUploader.vue`, `VaulterFolderPicker.vue`, `VaulterNameDialog.vue`, `VaulterDocumentNode.vue`, `VaulterSharePanel.vue`, `VaulterGrantsPanel.vue`, `VaulterCommentsPanel.vue`. Общий компонент просмотра находится в `packages/vue/src/viewers/VaulterViewer.vue`.
- Приёмка — `packages/vue/tests/drive-components.test.ts`, `packages/vue/tests/components.test.ts`, `packages/vue/tests/panels.test.ts`, `packages/vue/tests/browser/feedback.mjs`, `packages/vue/tests/api-surface/consumer/public.ts`, `packages/vue/etc/components.surface.txt`, `packages/vue/etc/index.api.md`, `.changeset/vue-drive-theme-selection.md`.

## Сервер, совместимость и выпуск

У F1.6 нет новых PHP-операций и таблиц. Пакет сохраняет существующие ACL/RLS разрезы, операции по одному узлу и достоверный `etag`. В FlexCRM методы Vaulter для выборок, загрузки, прав, ссылок, комментариев и версий вызываются через DocumentVault. Разрешение проекта и компании происходит до курсорного запроса. При массовой операции список действий — пересечение разрешений, отказавшие узлы остаются выбранными с причиной. Для связей из CRM, чата, ленты, сайта, каталога и шаблона хранить ссылку на нужную ревизию, при выдаче перепроверять доступ и срок удержания. Для загрузок, карантина, разрыва сети использовать состояния жизненного цикла Vaulter.

Из владельческого checkout выполнить `npm ci --ignore-scripts` по его lockfile, затем `npm --workspace @vaulter/vue run typecheck`, `npm --workspace @vaulter/vue test`, `npm --workspace @vaulter/vue run build`, `npm --workspace @vaulter/vue run budget:check`, `npm --workspace @vaulter/vue run api:surface:check`. Сверить указания по запуску браузерной фикстуры в исходниках владельца. Проверить старый импорт без CSS subpath, обе темы одновременно через вычисленные цвета/размеры, выбор при добавлении страницы, пограничный Shift и Cmd/Ctrl+A, внешний сброс, отзыв, перемещение и исключение закрытого preview. Воспроизвести на чистой установке из опубликованного SHA. [Порядок поставки](ECOSYSTEM.md#поставка)
