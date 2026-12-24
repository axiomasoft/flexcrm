# Волна 0 · Основа интерфейса

[Общий план](README.md) · [Найти по адресу](routes.md)

## UI-01

### Карта входов и снимки до изменений

P0 · Основа · Аудит · На проверке

**Результат**  Аудит выполнен (`ui-01-answer.md`): 25 маршрутов, 15 серверных / 32 тестовых заглушки `[...section]`, риски `flex 21` (Feed `sessionStorage`, прямые fetch в Personnel/Vault/Inventory, `boards.vue`), незарегистрированная панель `deal`, битая ссылка `/files/signing/safe`.

**Входы**  `/` · `/[...section]`

**После**  Можно начать сразу

Собрать путь от первого входа до каждой страницы для сотрудника, руководителя и администратора. Отметить расхождения меню и файловых маршрутов.

- **Большой экран.** В таблице переходов указать адрес, вкладку, компанию, права, источник данных и путь назад. Снять одинаковые данные в текущей CRM и отметить, какие элементы референса ускоряют действие.
- **Телефон.** На 390 проверить прямой вход по ссылке и возврат системной кнопкой после авторизации.
- **Проверка.** На каждый адрес из реестра есть результат открытия, снимок или причина блокировки. Переход между двумя компаниями не оставляет заголовки и счётчики предыдущей.

**Код**  [SectionScreen](../frontend/app/features/workspace/SectionScreen.vue) · [SectionOverviewView](../frontend/app/features/workspace/SectionOverviewView.vue)

**Связанные работы**  [F0.1](../plan/crm-func/phases/phase-00-baseline/F0.1.md) · [F0.3](../plan/crm-func/phases/phase-00-baseline/F0.3.md)

**Кадры**  [projects-home](../Bitrix24/screens/projects-home.webp) · [drive-home](../Bitrix24/screens/drive-home.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [flex 21](../plan/crm-func/specs/coverage/actions-flex.md#L21) | План | Проверить переключение компании и область данных во всех проекциях |

## UI-02

### Themeply и Naive UI во всех четырёх сочетаниях

P0 · Основа · Доработка · Принято

**Результат**  Принято после **C01** и повторного **R01** (`r01b-answer.md`): все контрастные пары ≥ 4,5:1, `FxNamePopover` и `FxSelect` сохраняют состояние при переключении темы/палитры, `themeplyNaive.spec.ts` 17/17, `appearancePopover.spec.ts` 3/3, полный frontend unit 121/121, `git diff --check` exit 0. Оставшийся орг. долг G01: 24 браузерных снимка.

**Входы**  Все страницы

**После**  [UI-01](wave-0.md#ui-01)

Проверить [правила выбора компонентов](../frontend/docs/WORKSPACE.md#как-выбирать-компоненты-и-способ-редактирования). Для каждого самописного поля, меню или селекта зафиксировать, какой примитив Naive UI подходит и чем его настроить через Fx и Themeply. Сравнить в том числе портальные слои на фоне шапки и рабочего листа.

Закрепить уже начатые синюю и зелёную палитры как эталон для всех экранов. Найти локальные цвета, собственные селекты и расхождения с Naive UI.

- **Большой экран.** Свести фон, поверхность, границу, текст, фокус, выделение, статусы, размеры и тени в семантические переменные. В меню пользователя разделить палитру и светлый/тёмный режим. Проверить NSelect, NDatePicker, NDropdown, NDataTable и порталы через общий провайдер и Fx.
- **Телефон.** На узкой ширине показывать название и отметку выбранной темы рядом с образцом. Не закрывать форму при смене темы.
- **Проверка.** Переключить палитру внутри открытого списка и диалога, перезагрузить страницу. Выбор сохраняется, первый кадр и выпадающий слой согласованы. Третья тестовая палитра подключается без правки страниц.

**Код**  [FxThemeSwitch](../frontend/app/components/layout/FxThemeSwitch.vue) · [ShellUserMenu](../frontend/app/components/layout/ShellUserMenu.vue) · [FxButton](../frontend/app/components/ui/FxButton.vue) · [FxInput](../frontend/app/components/ui/FxInput.vue)

**Связанные работы**  [F1.1](../plan/crm-func/phases/phase-01-foundation/F1.1.md)

**Кадры**  [drive-home](../Bitrix24/screens/drive-home.webp) · [projects-home](../Bitrix24/screens/projects-home.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [flex 32](../plan/crm-func/specs/coverage/actions-flex.md#L32) | План | Светлая/тёмная тема, плотность и типографика |

## UI-03

### Каркас, шапка и два уровня навигации

P0 · Основа · Доработка · Принято

**Результат**  Принято после **C02** и повторного **R02** (`r02b-answer.md`): C02-02 и C02-03 закрыты, 175/175 unit tests passed, `git diff --check` exit 0.

**Входы**  Все страницы

**После**  [UI-02](wave-0.md#ui-02)

Освободить вертикальное место для работы. Развести глобальную навигацию, раздел и команды текущего списка.

- **Большой экран.** Слева закрепляемое меню с иконками и счётчиками, сверху поиск и профиль, ниже одна строка вкладок раздела. Заголовок и основное действие выровнять с началом единой рабочей поверхности. Редкие вкладки перенести в «Ещё».
- **Телефон.** Свернуть меню в выезжающую панель. Активная вкладка остаётся видимой. Возврат закрывает текущий слой и возвращает фокус.
- **Проверка.** На 1280 и 1024 все пункты доступны с клавиатуры. При прямом открытии вложенной страницы выделены родитель и вкладка. Не появляется второй скролл страницы.

**Код**  [AppShell](../frontend/app/components/layout/AppShell.vue) · [ShellHeader](../frontend/app/components/layout/ShellHeader.vue) · [ShellSectionRail](../frontend/app/components/layout/ShellSectionRail.vue) · [ShellSidebar](../frontend/app/components/layout/ShellSidebar.vue) · [NavTree](../frontend/app/components/navigation/NavTree.vue) · [NavGroup](../frontend/app/components/navigation/NavGroup.vue) · [NavHorizontalBar](../frontend/app/components/navigation/NavHorizontalBar.vue) · [NavItem](../frontend/app/components/navigation/NavItem.vue) · [FxPageHeader](../frontend/app/components/ui/FxPageHeader.vue)

**Связанные работы**  [F1.1](../plan/crm-func/phases/phase-01-foundation/F1.1.md) · [F1.2](../plan/crm-func/phases/phase-01-foundation/F1.2.md)

**Кадры**  [messenger-home](../Bitrix24/screens/messenger-home.webp) · [feed-home](../Bitrix24/screens/feed-home.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [flex 12](../plan/crm-func/specs/coverage/actions-flex.md#L12) | План | Оболочка и доступный контекст |
| [flex 30](../plan/crm-func/specs/coverage/actions-flex.md#L30) | План | Постоянная навигация, заголовок, локальные действия, листы |

## UI-04

### Единые списки, выбор и состояния

P0 · Основа · Доработка · Принято

**Результат**  Принято (компонентный слой `FxSelectionBar` / `FxSurface` / `FxViewBar` / `FxSearchInput` / `FxPager` / `FxEmptyState` / `FxAlert`). Интеграция `FxSelectionBar` на реальном списке Диска (C02-04) перенесена в **G03 / UI-07**.

**Входы**  Все страницы

**После**  [UI-02](wave-0.md#ui-02)

Унифицировать поиск, фильтры, таблицу, плитку и массовые действия на примерах Диска и Проектов.

- **Большой экран.** Один ряд поиска и фильтров с видимым сбросом и отдельным переключателем вида. Панель выделения замещает команды списка без сдвига строк. Для пустого раздела предложить первое действие, для пустого поиска показать сброс. Ошибку повторять локально.
- **Телефон.** Оставить поиск и кнопку фильтров с числом условий. В карточке строки сохранить заголовок, статус и одно важное поле, действия собрать в меню.
- **Проверка.** Проверить 0, 1 и 100 записей, следующую страницу, длинное имя, медленный ответ и повтор. После изменения фильтра нет скрытого выделения. Запоздалый ответ не заменяет свежие данные.

**Код**  [FxViewBar](../frontend/app/components/ui/FxViewBar.vue) · [FxSelectionBar](../frontend/app/components/ui/FxSelectionBar.vue) · [FxSurface](../frontend/app/components/ui/FxSurface.vue) · [FxSearchInput](../frontend/app/components/ui/FxSearchInput.vue) · [FxPager](../frontend/app/components/ui/FxPager.vue) · [FxEmptyState](../frontend/app/components/ui/FxEmptyState.vue) · [FxAlert](../frontend/app/components/ui/FxAlert.vue)

**Связанные работы**  [F1.1](../plan/crm-func/phases/phase-01-foundation/F1.1.md)

**Кадры**  [drive-actions](../Bitrix24/screens/drive-actions.webp) · [crm-list](../Bitrix24/screens/crm-list.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [flex 33](../plan/crm-func/specs/coverage/actions-flex.md#L33) | План | Пусто, ошибка, загрузка, нет доступа и недоступное действие |

## UI-05

### Карточки поверх списка и черновики

P0 · Основа · Доработка · Принято

**Результат**  Принято после **C02** (`seedPanelHistory()` закрывает слои по одному, 175/175 passed). Открытые краевые случаи C02-05 (синхронизация истории с нормализацией query на `/sales` и 403-отказом дочерней панели) зафиксированы для доработки в **G03 / G17**.

**Входы**  Все страницы

**После**  [UI-03](wave-0.md#ui-03)

Проверить уровень взаимодействия. Короткие формы остаются рядом с кнопкой в [FxNamePopover](../frontend/app/components/ui/FxNamePopover.vue) или редактируются на месте. Для полноценной карточки выбрать боковую панель. Проверить ввод с клавиатуры, смену объекта, ошибку без потери текста и отсутствие затемнения у быстрых действий.

Сохранить контекст при последовательности проект → задача → документ и при входе по прямой ссылке.

- **Большой экран.** Заголовок объекта и закрытие закрепить сверху, команды формы снизу. Разделить просмотр, редактирование и несохранённые данные. Сверить регистрацию типов панелей, включая открытие сделки. Отдельно описать выход при утрате доступа.
- **Телефон.** Разворачивать верхний слой на весь экран. При клавиатуре поле, сообщение об ошибке и сохранение доступны без прокрутки фона.
- **Проверка.** Esc и «Назад» закрывают по одному слою. После отмены закрытия текст остаётся. После возврата совпадают строка, фильтр, прокрутка и фокус. Недоступный объект не открывает пустую панель.

**Код**  [WorkspacePanelHost](../frontend/app/components/layout/WorkspacePanelHost.vue) · [FxSheet](../frontend/app/components/ui/FxSheet.vue) · [FxDraftOptions](../frontend/app/components/ui/FxDraftOptions.vue)

**Связанные работы**  [F1.2](../plan/crm-func/phases/phase-01-foundation/F1.2.md)

**Кадры**  [tasks-full](../Bitrix24/screens/tasks-full.webp) · [crm-card](../Bitrix24/screens/crm-card.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [flex 31](../plan/crm-func/specs/coverage/actions-flex.md#L31) | План | Панели чата, задачи, сделки, календаря и документа |

## UI-06

### Адреса меню и незавершённые разделы

P0 · Основа · Сборка · Принято

**Результат**  Принято после **C02** и повторного **R02** (`C02-02`, `C02-06` закрыты; `SalesScreen.syncQuery` сохраняет все query-параметры и hash). Реализация отдельных представлений `view=pipeline/list` на `/sales` (C02-01) относится к **G17 / UI-44**.

**Входы**  `/[...section]` · `/feed/all` · `/sales/deals` · `/sales/deals/list`

**После**  [UI-03](wave-0.md#ui-03) · [UI-04](wave-0.md#ui-04)

Устранить расхождение между адресами оболочки и предметными страницами. Заменить технический вывод данных в универсальном разделе.

- **Большой экран.** Сопоставить /feed/all с /work/feed, /sales/deals и /sales/deals/list с представлениями /sales. Сохранять допустимые параметры. Для неподключённого раздела дать название, пояснение и полезный выход. Различать отсутствие прав, неизвестный путь и макет.
- **Телефон.** Меню закрывается при переходе. Не добавлять промежуточную запись истории при нормализации пути.
- **Проверка.** Для каждого пункта серверного и тестового меню проверить клик, обновление и возврат. Нет JSON, фиктивного успешного создания, циклов переадресации и потери выбранного объекта.

**Код**  [SectionScreen](../frontend/app/features/workspace/SectionScreen.vue) · [SectionOverviewView](../frontend/app/features/workspace/SectionOverviewView.vue)

**Связанные работы**  [F0.1](../plan/crm-func/phases/phase-00-baseline/F0.1.md) · [F1.2](../plan/crm-func/phases/phase-01-foundation/F1.2.md) · [F1.11](../plan/crm-func/phases/phase-01-foundation/F1.11.md)

**Кадры**  [crm-home](../Bitrix24/screens/crm-home.webp) · [feed-home](../Bitrix24/screens/feed-home.webp)
