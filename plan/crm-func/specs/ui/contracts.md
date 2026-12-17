# Проект общих Fx, темы и поведения

[Инвентаризация](inventory.md) отделяет существующий код от контракта ниже. Новые компоненты получают только данные и события: не читают бизнес-store, не делают запросы и не определяют полномочия. Авторизованные команды/поля и основания ошибок предоставляет владелец экрана.

## Четыре недостающие композиции F1.1

Предлагаемые Vue 3 публичные API; конкретные реализации и имена типов создаются в F1.1. `id` ниже — стабильный ключ, не индекс и не содержимое защищённого поля.

| Компонент / файл | Props, slots, события | Состояния, границы ответственности и проверка |
|---|---|---|
| `FxPageHeader.vue` | `title: string`, `description?: string`, `eyebrow?: string`; slots `leading`, `primary`, `actions`, `search`, `tabs`. Событий нет: переданные кнопки имеют собственные обработчики. | `h1` один на страницу; клавиатурный порядок heading → primary → actions → search → tabs. Длинный title переносится; при 390 вспомогательные действия переносятся или передаются в вызываемое меню с понятным именем. |
| `FxSurface.vue` | `state: 'pending'|'empty'|'error'|'ready'`, `label?: string`; slots `default`, `pending`, `empty`, `error`; `retry: []` только по действию пользователя. | Пока pending — доступное сообщение о загрузке; error не показывает устаревшие чувствительные данные; empty отличает пустой поиск от первого запуска через содержимое слота; ready показывает только default. `retry` не делает запрос сам. |
| `FxViewBar.vue` | `modelValue: string`, `options: readonly {id:string; label:string; icon?:string; disabled?:boolean}[]`, `label: string`; emit `update:modelValue(id:string)`. | Один вид выбран; `disabled` не выбирается. Для взаимоисключающих видов — именованная radiogroup с tab/стрелками и видимым фокусом; состояние фильтра и данных остаётся у вызывающего. Нет рендера запрещённых опций. |
| `FxSelectionBar.vue` | `count: number`, `label: string`, `actions: readonly {id:string; label:string; disabled?:boolean; reason?:string}[]`; emits `action(id:string)`, `clear: []`; slot `extra`. | При count=0 не подменяет маршрутную панель; при выборе объявляет число через polite live region, доступна отмена. Disabled-причина остаётся текстом; после удаления последней выбранной строки вызывающий возвращает фокус в список. |

Никакой новый общий компонент не заменяет `FxEmptyState`, `FxSheet` или нативный `FxDrawer` автоматически. Новые свойства и тесты совместимости фиксировать в карточке; переименование текущих Fx — отдельная миграция.

## Темы и токены: фактически / предлагается

Источник текущего значения — [theme.config.ts](../../../../frontend/theme/theme.config.ts), `useAppNaiveTheme` и [_tokens.scss](../../../../frontend/app/assets/styles/_tokens.scss). Ниже hex не является результатом проверки контраста; его измеряют на собранном интерфейсе, включая tenant override.

| Семантика | Светлая / тёмная сейчас | Правило использования |
|---|---|---|
| page | `#eef2f7` / `#0f172a` | фон страницы |
| subtle | `#f5f7fa` / `#162032` | вторичные поверхности |
| elevated | `#ffffff` / `#1b263b` | лист, модальное окно |
| text / muted | `#1e293b`, `#535c69` / `#f1f5f9`, `#94a3b8` | основной и вторичный текст; не кодировать смысл только цветом |
| border / strong | `#dfe5ec`, `#c6d0dc` / `#273549`, `#3b4d68` | границы, включая видимый фокус |
| primary / onPrimary | `#0070e0` / `#ffffff`; `#389bff` / `#08111f` | текст на действии, hover и pressed в файле темы |
| success / warning / error / info | `#149a3e / #c97a00 / #e53935 / #0284c7`; dark `#22c55e / #f59e0b / #f87171 / #38bdf8` | добавить текстовую подпись; фон и цвет текста проверить парой |
| focusRing | `#1b85f0` / `#58adff` | видимая рамка независимо от hover |
| размеры и интервалы | `space`: 4,8,12,16,24,32,48,64 px; `radius`: 6,10,14,999 px; текст base 14 px | существующие токены; локальные размеры интерфейса описываются ссылкой на них |
| шапка / sidebar / rail | 56 / 232 / 64 px; свёрнутый sidebar 64 px | текущие layout tokens, actual mobile drawer 268 px |
| высота Naive | small 28, medium 34, large 40 px | `useAppNaiveTheme` сегодня; целевой сенсорный hit area 44 px — требование к композиции, не текущее значение всех кнопок |
| брейкпоинты | тема 640/768/1024/1280; SCSS mobile 768, tablet 1024, wide 1440 | не считать два набора идентичными; тестировать переходы на границах |
| длительность | 140/220 мс; три тени и стандартная easing в теме | при `prefers-reduced-motion` свести необязательное движение к минимуму; не обещать существующий глобальный переключатель |

Тема выбирается Themeply (`data-theme`, ключ `flexcrm-theme`, FOUC защита в `nuxt.config.ts`), `useTheme()` различает системную предпочтительную и вычисленную. `app.vue` задаёт Naive theme и ru-RU локали, `useAppNaiveTheme` применяет tenant слой и Naive overrides. Проверять модальные и teleported элементы, изменение tenant vars и переключение темы без пересоздания сессии. Плотность интерфейса пока не имеет общего пользовательского контракта в текущем коде. **Решение F1.1:** внедрить `useDisplayDensity` и клиентское хранение v1 в области аккаунта, компании, пользователя и активной роли; до проверки контекста используется стандартная плотность. При смене контекста сбросить значение синхронно и читать новое только после подтверждения контекста. `comfortable` — строка 48–56 px, `compact` — 40–44 px; целевая сенсорная область ≥44 px. При отказе storage вернуть стандартную плотность и продолжить работу; межустройственную синхронизацию через сервер не включать в первую поставку. Проверить две темы, контексты А/Б и сбой storage в `displayDensity.spec.ts`; решение и область хранения — [DECISIONS](../DECISIONS.md).

## Навигация, настройки и доступность

- Текущий URL хранит query фильтров/страниц и стек до четырёх панелей task/project; при смене `contextEpoch` guards очищаются, текущие панели скрываются. `requestClose` меняет URL через replace, `open` — push. Восстановление документа, опорного элемента и фокуса — цель F1.2, не текущая гарантия.
- Поиск списка ограничен 200 символами; фильтр делает replace и сбрасывает page, переход страницы делает push. Не помещать в URL секреты и содержимое черновика.
- `useDraft` изолирует пользователя/аккаунт/компанию/роль/объект, sessionStorage по умолчанию и 24 часа; shared localStorage только после явного выбора. При конфликте предоставить обе версии; ошибка хранения не маскируется. Изменение tenant/роли закрывает область старого контекста и требует повторной серверной проверки.
- Текущие сочетания: Ctrl/Cmd+K открывает поиск по навигации (`ShellGlobalSearch`); Enter без модификаторов отправляет сообщение в `Conversation`; Ctrl+Enter отправляет комментарий; Ctrl+Alt+M заявлен для комментария документа. Фактическое предотвращение браузерных сочетаний, поведение на Mac и наличие конфликта проверить браузерным тестом; не добавлять глобальные перехваты в поле ввода. Escape у `FxSheet` закрывает, если не busy; вложенный стек и возврат фокуса требуют E2E.
- Приоритет проверки: видимый фокус, полная работа без мыши, подписи полей и иконок, объявление изменения статуса без избыточных live regions, фокус внутри модального окна и возвращение инициатору; цвет не единственный индикатор. Проверить 200% zoom, высокую контрастность, reduced motion и screen reader в типовых переходах. Цель контраста текста 4.5:1 и крупных элементов 3:1 подлежит измерению, а не утверждается по токенам.
- Ошибки, незавершённое действие и неизвестный серверный исход не следует выдавать за успех; повтор не создаёт дубликат. Права и скрытие полей проверяет сервер, UI показывает только разрешённую проекцию.

## Конкретные пути для карточек

F1.1: EDIT `frontend/app/components/ui/controls.ts`, `frontend/app/composables/useAppNaiveTheme.ts`, `frontend/app/assets/styles/_workspace.scss`; CREATE `frontend/app/components/ui/FxPageHeader.vue`, `FxSurface.vue`, `FxViewBar.vue`, `FxSelectionBar.vue`, `frontend/tests/crm-f1-1.e2e.mjs`. Также EDIT `frontend/theme/theme.config.ts`, `frontend/tests/unit/themeplyNaive.spec.ts`; CREATE `frontend/app/composables/useDisplayDensity.ts`, `frontend/tests/unit/displayDensity.spec.ts`. Владелец и область плотности закреплены в [DECISIONS](../DECISIONS.md). Для подключения composable и синхронного сброса требуется включить `frontend/app/components/layout/AppShell.vue` в write set F1.1; `app.vue` и `ShellUserMenu.vue` необходимы только если конкретная реализация меняет их.

F1.2: EDIT `frontend/app/components/layout/AppShell.vue`, `ShellHeader.vue`, `ShellSidebar.vue`, `WorkspacePanelHost.vue`, `frontend/app/core/contracts/panel.ts`, `extensions.ts`, `frontend/app/plugins/03.feature-registry.client.ts`, `frontend/app/composables/useDraft.ts`, `useListRoute.ts`, **`frontend/app/stores/panelStack.store.ts`**, `frontend/tests/unit/panelStack.spec.ts`; CREATE `frontend/tests/crm-f1-2.e2e.mjs`. Чтобы выполнить восстановление документа, до реализации включить в F1.2 конкретный feature entry и контракт разрешений документа; требуемые пути определяет владелец, если их ещё нет в write set. Текущий `frontend/tests/panels.e2e.mjs` полезен для регрессии.
