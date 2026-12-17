# Инвентаризация интерфейсного слоя

Срез исходников `frontend/app` на время проектирования; это наличие кода, не доказательство его готовности. API существующих компонентов — фактически объявленные props/events; API из [предложения](contracts.md) ещё не существует. Каталог проверен по файлам `components/ui`, `components/layout`, `components/navigation` и `composables`. Символы импортировать из публичной границы feature; повторно не оборачивать примитив без поведения FlexCRM.

## Существующие Fx-компоненты

| Компонент | Публичный контракт и реальное поведение |
|---|---|
| `FxAlert` | `type: info/success/warning/error`, `bordered=true`, default slot; error даёт `role=alert`, остальные `status`. |
| `FxAvatar` | `name='Пользователь'`, `src=null`, `size=32`, `round=true`; fallback инициалы, Naive Avatar. |
| `FxButton` | `type=default`, `size=medium`, `loading`, `disabled`, `text`, `block`, `quaternary`, `secondary`, `ghost`, `circle`; `attrType=button`, остальные булевы false; слоты NButton. |
| `FxCounterBadge` | `count=0`, `tone=primary`, `max=99`, `dot=false`; не виден при count≤0, переполнение `max+`, подпись числа непрочитанных. Vapor. |
| `FxDraftOptions` | `shared`, `conflict`, `failed`; события `toggle(enabled)`, `reconcile(useOther)`. Ошибка хранения и конфликт видимы отдельно. |
| `FxEmptyState` | `title`, `icon=folder`, `description=''`, slot `actions`; существующая пустая поверхность, не обработчик всех состояний загрузки. |
| `FxIcon` | `name=dot`, `size=18`, `strokeWidth=1.85`; реестр Lucide, декоративный `aria-hidden`. |
| `FxInput` | `v-model` строки, `type=text/password/textarea`, `placeholder`, `size`, `disabled`, `clearable`, `showPasswordOn`, `autocomplete`, `inputId`; слоты prefix/suffix. |
| `FxNameModal` | `show,title,label,placeholder,limit,busy,error?`; `close`, `submit(name)`, `afterLeave`. При непустом значении перед закрытием `window.confirm`; после анимации значение очищается. |
| `FxPager` | `v-model` страницы, `total?`, `size?`; кнопки назад/далее, сообщение о пустой странице, `aria-live`. |
| `FxSearchInput` | обязательный строковый `v-model`, `placeholder`, `label?`; очистка, максимум 200 символов. |
| `FxSheet` | `show,title,width=500,busy=false`, slots, `close`, `afterLeave`; это NModal preset card, не боковой drawer. Busy блокирует закрытие, контент становится inert при скрытии. |
| `FxStatusDot` | `status=online` (`online/busy/offline`), `label=''`; название доступно через aria-label. Vapor. |
| `FxThemeSwitch` | без props: `useTheme().toggle()`, доступное имя по текущей/системной теме; отдельный выбор system на кнопке не объявлен. |

Источник: [components/ui](../../../../frontend/app/components/ui). Указанные дефолты принадлежат конкретным обёрткам. NInput напрямую здесь и в некоторых feature — факт текущего кода, а не разрешение добавлять новые прямые импорты в feature.

## Явные алиасы Naive

[controls.ts](../../../../frontend/app/components/ui/controls.ts) экспортирует без изменения нативного API: `FxBadge`, `FxBreadcrumb`, `FxBreadcrumbItem`, `FxButtonGroup`, `FxCard`, `FxCheckbox`, `FxCollapseTransition`, `FxConfigProvider`, `FxDatePicker`, `FxDialogProvider`, `FxDivider`, `FxDrawer`, `FxDrawerContent`, `FxDropdown`, `FxEmpty`, `FxFlex`, `FxForm`, `FxFormItem`, `FxGi`, `FxGrid`, `FxIconBox`, `FxTextField`, `FxInputNumber`, `FxMessageProvider`, `FxModal`, `FxPopover`, `FxResult`, `FxSelect`, `FxSpin`, `FxSwitch`, `FxTab`, `FxTable`, `FxTabs`, `FxTag`, `FxText`, `FxTooltip`, `FxUpload`; также `dateRuRU`, `ruRU`, типы `DropdownOption`, `InputInst`, `UploadFileInfo`, `UploadInst` и `useMessage`. Сверять API с установленной Naive 2.45.3; `FxTextField` — не то же самое, что `FxInput`.

## Оболочка и навигация

| Файл / группа | Текущая ответственность |
|---|---|
| `layout/AppShell.vue` | 100dvh, desktop sidebar, левый мобильный FxDrawer 268 px, 14/8 px отступ рабочей области; отображение только при совпадении bootstrap и активного контекста; `WorkspacePanelHost`, глобальный поиск. |
| `ShellHeader`, `ShellSidebar`, `ShellSectionRail`, `ShellWorkspaceSwitcher`, `ShellUserMenu`, `ShellGlobalSearch` | Соответственно шапка, дерево, контекстные вкладки, переключение пространства, пользовательское меню и поиск по разрешённому дереву. |
| `NavTree`, `NavGroup`, `NavItem`, `NavHorizontalBar` | Отрисовка серверного дерева/группы/пункта/горизонтальной навигации. |
| `WorkspacePanelHost`, `core/contracts/panel.ts`, `stores/panelStack.store.ts` | До четырёх панелей `task/project` с ID, URL и проверкой закрытия; верхняя закрывается первой. `useSheetContent` удерживает содержимое до окончания анимации. Документ как тип панели пока отсутствует. |
| `core/contracts/extensions.ts`, `plugins/03.feature-registry.client.ts` | Инъекция `taskExtensions`, `panelViews`, `EmbeddedRail`, `Conversation`; асинхронная загрузка через публичные index feature. |

## Все общие composables

| API | Фактическое назначение |
|---|---|
| `useAppNaiveTheme(isDark, tenantVars)` | `naiveTheme`, `naiveOverrides`; Themeply `createSheetApplier`, обновление и dispose tenant CSS слоя. |
| `useDraft<T>(entity, schema, initial, empty)` | `value,shared,conflict,failed,toggle,reconcile,clear`; sessionStorage по умолчанию, opt-in localStorage, 24 часа, проверка владельца/contextEpoch и конфликт вкладок. |
| `useDriveLink()` | Возвращает функцию маршрута `/drive/files` с account/company и необязательными folder/document. Не проверяет права доступа. |
| `useListRoute()` | `field`, `page`, `search`, `q`; URL query, допустимые варианты, reset страницы при изменении фильтра, debounce поиска 250 мс, max 200, page через push. |
| `useSheetContent<T>(source)` | `content,visible,afterLeave`; удержание исходящего содержимого на время закрытия. |
| `useWorkspace(view)` и `localDate` | `state,scope,can,api,name,project,busy,error,run,refresh,notify`; запрос с Valibot, scope активного контекста и проверка устаревших мутаций, отмена чтений через signal. `localDate` форматирует ru-RU. |
| `provideWorkspaceChanges()` / `useWorkspaceChanges()` | Провайдер событий инвалидирования и inject с безопасным no-op без провайдера. |
| `useWorkspaceExtensions()` | Читает зарегистрированные расширения; без провайдера выбрасывает ошибку. |

## Feature-композиции, не общие Fx

`auth`: `AuthScreen`, `LoginForm`, `ForgotPasswordForm`, `TwoFactorForm`, `AccountSelector`, `RegistrationForm`, `useAuthFlow`; `drive`: `CompanyDrive`, `DriveAddMenu`, `DocumentWorkspace`, `DriveDocument`, `StandaloneDocument`, `DriveDocumentTitle`, `DocumentToolbar`, `AiPanel`, `CommentPanel`, `useDocumentAi`, `useDocumentComments`, `useDocumentSession`, `documentFiles`; `messenger`: `MessengerScreen`, `Conversation`; `organization`: `TeamAccess`; `projects`: `ProjectList`, `ProjectPanel`; `tasks`: `TaskBoard`, `TaskForm`, `TaskPanel`, `useTaskList`, `taskList`; `storefront`: `StorefrontScreen`; `workspace`: `SectionOverviewView`, `SectionScreen`. Виды этих файлов — компоненты или feature-логика, а не доступные автоматически общие Fx. Исходный перечень — [features](../../../../frontend/app/features).

## Пакеты: где заканчивается доказательство

Сопоставление публичных экспортов выполнено по закреплённому SHA через `git show`, не по HEAD локальных репозиториев: все шесть checkout Chatom/Vaulter на момент проверки отличаются от записанных SHA. [Реестр](../../../../architecture/manifests/private-packages.json) и [frontend/package.json](../../../../frontend/package.json) определяют закрепления. Themeply закреплён в `frontend/package.json` отдельно; frontend использует `@themeply/core`, `@themeply/naive`, `@themeply/vue`, `@themeply/nuxt`.

- Vaulter `c8984a1b`: публичны `VaulterDrive`, `VaulterNodeList`, `VaulterBreadcrumb`, `VaulterFolderPicker`, `VaulterGrantsPanel`, `VaulterSharePanel`, `VaulterUploader`, `VaulterViewer`, `useDrive`, `useNodes`, `useUpload`, `useGrants`, `useShares`, `useDocument`, `useRevisions`, `createVaulterClient`. На текущем frontend импортируется клиент, а не автоматически весь UI пакета.
- Vaulter Editor Pro `8af80fdd`: экспортирует `RangeAnchorHighlight`, `useRangeComments`, `useTrackedChanges`, `useRevisionCompare`, `VaulterRangeComments`, `VaulterTrackedChangesPanel`, `VaulterHistoryCompare`; текущий frontend использует отдельные экспорты для комментариев и DOCX. Наличие экспорта не означает подключённое отслеживание исправлений.
- Chatom `c44012ac`: Vue API включает `ChatProvider`, `ChannelList`, `ChannelView`, `MessageList`, `MessageItem`, `MessageInput`, composables каналов и сообщений, `ChatomThemeProvider`. Текущий `frontend/package.json` не содержит Chatom Vue, а `features/messenger/Conversation.vue` реализован локально. Подмена обозначена планом интеграции, а не существующей функцией. Для каждого props/slots/events перед внедрением читать исходник на закреплённом SHA и контракт адаптера, а не предполагать взаимозаменяемость.
- Документы, листы, холст, сообщения и подпись имеют разные владельцы и права; транспорт и локальный прототип не доказывают совместимость пакетов в боевой среде.

### Проверенные сигнатуры на закреплённых SHA и пробелы

| Пакетный элемент | Публичный контракт и следствие для плана |
|---|---|
| `VaulterNodeList` (`c8984a1b`) | Props `nodes: Node[]`, `viewMode?: 'list'|'grid'`, **`selectedId?: NodeId|null`** (одиночный выбор), `actions?: NodeAction[]`, `loading?: boolean`, `label?: string`; события `select(node)`, `open(node)`, `action(action,node)`. Имеет listbox, roving tabindex, стрелки, Enter, Space, F2, Delete и фильтрацию действий по `node.abilities`. Множественного `selectedIds`, диапазона Shift и Ctrl-выбора в публичном контракте нет: предложенная карта Диска требует пакетного изменения по правилам репозитория либо решения о сужении. Не выдавать его за встроенный API. |
| `VaulterBreadcrumb` (`c8984a1b`) | `path?: Array<{id:NodeId;name:string}>`, `rootLabel?: string`; `navigate(NodeId|null)`, slots `root` и `crumb`. Принимает уже разрешённую цепочку, не вычисляет права. |
| Chatom `MessageInput` (`c44012ac`) | `channelId: string`, `placeholder?: string`, `disableAttachments?: boolean`; события `typing`, `typing-stop`, `sent`; хранит собственный draft внутри компонента. Enter отправляет, Shift+Enter добавляет строку; вложения требуют зарегистрированного расширения. Внешнего `v-model` черновика в указанном контракте нет: сохранение и конфликты FlexCRM нужно согласовать на пакетной границе, а не утверждать готовой возможностью. |

Текущая карта многовыбора и устойчивых черновиков — целевые требования, зависимые от разрешения этих разрывов; они не предполагают копирования пакетов в репозиторий FlexCRM.
