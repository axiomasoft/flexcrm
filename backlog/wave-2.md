# Волна 2 · Рабочее пространство и компания

[Общий план](README.md) · [Найти по адресу](routes.md)

## UI-17

### Сроки и канбан

P1 · Задачи · Сборка · В очереди

**Входы**  `/work/tasks` · `/work/boards`

**После**  [UI-14](wave-1.md#ui-14)

Развести группировку по датам и по стадиям. Уточнить назначение /work/boards относительно свободного холста.

- **Большой экран.** В колонках вывести количество, лимит при наличии и быстрое добавление. Дать перетаскивание и равноправную команду «Переместить». При смене срока предварительно показать новую дату.
- **Телефон.** Переключать колонку по заголовку или жестом. Меню карточки позволяет сменить стадию без точного перетаскивания.
- **Проверка.** Перенести между колонками, сменить вид на список и сверить срок и статус. При отказе вернуть порядок и фокус. Задачи без даты имеют свою группу.

**Код**  [TaskBoard](../frontend/app/features/tasks/TaskBoard.vue) · [BoardView](../frontend/app/features/boards/BoardView.vue)

**Связанные работы**  [F5.3](../plan/crm-func/phases/phase-05-views/F5.3.md)

**Кадры**  [tasks-deadlines](../Bitrix24/screens/tasks-deadlines.webp) · [tasks-kanban](../Bitrix24/screens/tasks-kanban.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [work 29](../plan/crm-func/specs/coverage/actions-work.md#L29) | План | «Сроки», личный план, проектный канбан и календарь |
| [flex 54](../plan/crm-func/specs/coverage/actions-flex.md#L54) | План | Универсальный канбан и связь с предметными стадиями |

## UI-18

### Гант и последствия переноса

P1 · Задачи · Доработка · В очереди

**Входы**  `/work/tasks`

**После**  [UI-14](wave-1.md#ui-14)

Сделать видимыми связь задачи со сроками соседних работ и цену переноса.

- **Большой экран.** Слева зафиксировать дерево и даты, справа синхронизировать шкалу, сегодняшний день и зависимости. Добавить масштаб и предварительный список затронутых задач перед применением.
- **Телефон.** Предложить хронологию с датами и связями. В полной диаграмме разрешить прокрутку только внутри шкалы.
- **Проверка.** Проверить длинный проект и две зависимые задачи. Отмена сохраняет даты. При цикле или запрете переноса указать конкретную связь и не показывать фиктивное сохранение.

**Код**  [TaskGantt](../frontend/app/features/tasks/TaskGantt.vue)

**Связанные работы**  [F5.4](../plan/crm-func/phases/phase-05-views/F5.4.md)

**Кадры**  [tasks-gantt](../Bitrix24/screens/tasks-gantt.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [work 30](../plan/crm-func/specs/coverage/actions-work.md#L30) | План | Гант: плановая полоса и виды зависимостей |

## UI-19

### Недавние документы

P1 · Документы · Доработка · В очереди

**Входы**  `/drive/documents`

**После**  [UI-07](wave-1.md#ui-07)

Дать быстро вернуться к работе и отличить документ от его папки.

- **Большой экран.** Наверху создать или загрузить, ниже недавние с превью, далее список с автором, датой и расположением. Синхронизировать сортировку сетки и списка. Переход в папку выделяет файл.
- **Телефон.** Одна компактная лента недавних и строки с типом документа. Длинное имя доступно целиком при открытии сведений.
- **Проверка.** Открыть файл из обоих видов, закрыть и восстановить сортировку. При удалённой ссылке убрать устаревшее превью, объяснить ограничение и дать вернуться.

**Код**  [RecentDocuments](../frontend/app/features/drive/RecentDocuments.vue) · [DriveAddMenu](../frontend/app/features/drive/DriveAddMenu.vue)

**Связанные работы**  [F3.3](../plan/crm-func/phases/phase-03-office/F3.3.md)

**Кадры**  [documents-home](../Bitrix24/screens/documents-home.webp) · [documents-new](../Bitrix24/screens/documents-new.webp) · [documents-tiles](../Bitrix24/screens/documents-tiles.webp) · [documents-grid](../Bitrix24/screens/documents-grid.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [work 62](../plan/crm-func/specs/coverage/actions-work.md#L62) | План | Недавние, выбор из папки и новый документ |

## UI-20

### Редактор в панели и отдельном окне

P1 · Документы · Сборка · В очереди

**Входы**  `/doc/[id]` · `/drive/files?document=`

**После**  [UI-19](wave-2.md#ui-19) · [UI-09](wave-1.md#ui-09)

Сделать режим, сохранение и текущую версию видимыми в обоих способах открытия.

- **Большой экран.** Общая полоса имени, доступа, состояния синхронизации и переключения режима. Контекстные инструменты над полотном. Вторичные операции печати, шаблонов и вставки поместить в меню согласно возможностям формата.
- **Телефон.** Оставить имя, статус и меню. В просмотре доступен масштаб, в редактировании инструменты не перекрывают курсор над клавиатурой.
- **Проверка.** Открыть один id двумя путями. У читателя нет записи. Потеря сети исключает ложное «Сохранено». Неподдерживаемый тип даёт безопасный выход к файлу.

**Код**  [DriveDocument](../frontend/app/features/drive/DriveDocument.vue) · [DriveDocumentTitle](../frontend/app/features/drive/DriveDocumentTitle.vue) · [StandaloneDocument](../frontend/app/features/drive/StandaloneDocument.vue) · [DocumentWorkspace](../frontend/app/features/drive/DocumentWorkspace.vue) · [DocumentToolbar](../frontend/app/features/drive/DocumentToolbar.vue)

**Связанные работы**  [F3.3](../plan/crm-func/phases/phase-03-office/F3.3.md)

**Кадры**  [documents-editor](../Bitrix24/screens/documents-editor.webp) · [documents-insert](../Bitrix24/screens/documents-insert.webp) · [documents-modes](../Bitrix24/screens/documents-modes.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [work 63](../plan/crm-func/specs/coverage/actions-work.md#L63) | План | Просмотр, редактирование, вставка текста, таблицы и ссылки |
| [work 64](../plan/crm-func/specs/coverage/actions-work.md#L64) | План частично | Изображения, фигуры, диаграммы, формулы, презентации и отдельные таблицы |
| [work 67](../plan/crm-func/specs/coverage/actions-work.md#L67) | План | Сформировать печатный документ из CRM/склада и повторно открыть экземпляр |
| [work 68](../plan/crm-func/specs/coverage/actions-work.md#L68) | План | Шаблон: область, активность, номер, товары/услуги, платежный текст |
| [work 69](../plan/crm-func/specs/coverage/actions-work.md#L69) | Отложить | Редакторы внешнего облака и сохранение на устройство |

## UI-21

### Совместная работа и рецензирование

P1 · Документы · Сборка · В очереди

**Входы**  `/doc/[id]` · `/drive/files?document=`

**После**  [UI-20](wave-2.md#ui-20)

Разделить обсуждение, авторские правки и предложение помощника.

- **Большой экран.** Привязанные к фрагментам ветки видны на полях листа. Общий обзор обсуждений открывается по запросу. Компоновку и группировку проверить по [спецификации редактора](UI-70.md). Предложение ИИ с предпросмотром изменений, явным применением и отменой только при доступной функции.
- **Телефон.** Открывать обсуждение нижним листом. Возврат прокручивает к якорю текста. При утрате выделения показать контекст цитаты.
- **Проверка.** Из двух сессий добавить и разрешить замечание. При смене ревизии запросить сверку. Закрытие предложения не меняет документ, недоступная функция не отправляет текст.

**Код**  [CommentPanel](../frontend/app/features/drive/CommentPanel.vue) · [AiPanel](../frontend/app/features/drive/AiPanel.vue) · [DocumentWorkspace](../frontend/app/features/drive/DocumentWorkspace.vue)

**Связанные работы**  [F3.3](../plan/crm-func/phases/phase-03-office/F3.3.md)

**Кадры**  [documents-collab](../Bitrix24/screens/documents-collab.webp) · [documents-modes](../Bitrix24/screens/documents-modes.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [work 65](../plan/crm-func/specs/coverage/actions-work.md#L65) | План | Одновременная работа и комментарий к выделению |
| [work 66](../plan/crm-func/specs/coverage/actions-work.md#L66) | Отложить | Рецензирование, принятие и отклонение исправлений, сравнение редакций |

## UI-70

### Редактор Vaulter по образцу Google Документов, комментарии на полях и Vaulter AI

P1 · Документы · Доработка · В очереди

**Входы**  `/doc/[id]` · `/drive/files?document=`

**После**  [UI-20](wave-2.md#ui-20) · [UI-21](wave-2.md#ui-21)

[Полная постановка и пять референсов](UI-70.md) · [Выбор решения и границы пакетов](UI-70.md#выбор-решения)

Сохранить расположение документа, пока пользователь выбирает обсуждение, пишет ответ или обращается к помощнику. Проверить Floating UI для одиночной формы, а распределение веток на полях поручить Vaulter Editor Pro. Публичные контракты собственных пакетов можно менять. В поставке оставить один проверенный путь для каждого действия.

- **Большой экран.** Слева структура, по центру лист, справа отдельные карточки на высоте цитат. При совпадениях раскрывать одну ветку из группы. Верхняя иконка Vaulter AI и разворачивающаяся по наведению нижняя строка используют общий диалог.
- **Телефон.** Значки у строк и нижний лист с цитатой. Ввод AI по касанию над клавиатурой, последняя строка доступна. Сохранять позицию при возврате.
- **Проверка.** Выбрать седьмую из десяти веток у одной строки, вставить абзац во второй сессии, сверить привязку. Продолжить запрос AI через верхнюю иконку, отклонить предложение и проверить неизменность документа.

**Готовы к реализации**  [V-HISTORY · История и сравнение](vaulter-history.md) → [V-AI · Личные диалоги](vaulter-ai.md) · [Запуск из FlexCRM](UI-70.md#запуск-двух-задач)

**Код**  [DriveDocument](../frontend/app/features/drive/DriveDocument.vue) · [DocumentHistory](../frontend/app/features/drive/DocumentHistory.vue) · [DocumentToolbar](../frontend/app/features/drive/DocumentToolbar.vue) · [CommentPanel](../frontend/app/features/drive/CommentPanel.vue) · [useDocumentComments](../frontend/app/features/drive/useDocumentComments.ts) · [AiPanel](../frontend/app/features/drive/AiPanel.vue) · [useDocumentAi](../frontend/app/features/drive/useDocumentAi.ts)

**Связанные работы**  [F3.3](../plan/crm-func/phases/phase-03-office/F3.3.md)

## UI-22

### Галерея досок и создание

P1 · Доски · Сборка · В очереди

**Входы**  `/drive/boards`

**После**  [UI-19](wave-2.md#ui-19)

Разделить недавние доски и шаблоны, явно обозначить локальный черновик до сохранения.

- **Большой экран.** Показать «Новая доска», пустой холст и превью шаблонов с назначением. Недавние вывести сеткой или списком с владельцем и датой. Перед созданием уточнить имя и папку.
- **Телефон.** Список с миниатюрами, полноэкранный просмотр шаблона и явная кнопка использования.
- **Проверка.** Создать две копии одного шаблона. Правка второй не меняет первую. После обновления показывается подтверждённая версия либо предупреждение о локальной работе.

**Код**  [CanvasEditor](../frontend/app/features/canvas/CanvasEditor.vue)

**Связанные работы**  [F5.5](../plan/crm-func/phases/phase-05-views/F5.5.md)

**Кадры**  [boards-home](../Bitrix24/screens/boards-home.webp) · [boards-list](../Bitrix24/screens/boards-list.webp) · [boards-start](../Bitrix24/screens/boards-start.webp) · [boards-templates](../Bitrix24/screens/boards-templates.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [work 77](../plan/crm-func/specs/coverage/actions-work.md#L77) | План | Создать пустую доску или по шаблону из реестра, папки, задачи |
| [flex 16](../plan/crm-func/specs/coverage/actions-flex.md#L16) | План | Канбан и свободный холст |

## UI-23

### Холст, связи и версии

P1 · Доски · Сборка · В очереди

**Входы**  `/drive/boards`

**После**  [UI-22](wave-2.md#ui-22) · [UI-09](wave-1.md#ui-09)

Оставить максимум пространства схеме и показывать свойства только для выделенного объекта.

- **Большой экран.** Слева инструменты, рядом с выделением команды, справа свойства, снизу масштаб и «Вместить». Развести режимы перемещения сцены и объекта. Связи с CRM открывать в панели с возвратом к узлу.
- **Телефон.** Крупные цели касания и режим руки. Инспектор показать снизу. Для сложной схемы дать список объектов и поиск узла.
- **Проверка.** Открыть ссылку с node, переместить группу, отменить и сверить связи. При параллельной правке показать конфликт версии. Не выдавать рисунок процесса за исполняемый процесс.

**Код**  [CanvasEditor](../frontend/app/features/canvas/CanvasEditor.vue)

**Связанные работы**  [F5.5](../plan/crm-func/phases/phase-05-views/F5.5.md) · [F5.6](../plan/crm-func/phases/phase-05-views/F5.6.md)

**Кадры**  [boards-canvas](../Bitrix24/screens/boards-canvas.webp) · [boards-object](../Bitrix24/screens/boards-object.webp) · [boards-selection](../Bitrix24/screens/boards-selection.webp) · [boards-shapes](../Bitrix24/screens/boards-shapes.webp) · [boards-bpmn](../Bitrix24/screens/boards-bpmn.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [work 78](../plan/crm-func/specs/coverage/actions-work.md#L78) | План | Стикер, текст, фигура, стрелка, фрейм и редактирование свойств |
| [work 79](../plan/crm-func/specs/coverage/actions-work.md#L79) | План | Выделить, группировать, переместить, изменить слой, заблокировать, дублировать, удалить |
| [work 80](../plan/crm-func/specs/coverage/actions-work.md#L80) | План | Карта, поиск, масштаб, рука, управление видом |
| [work 81](../plan/crm-func/specs/coverage/actions-work.md#L81) | План частично | Совместная работа, курсоры, следование ведущему и приглашение к области |
| [work 82](../plan/crm-func/specs/coverage/actions-work.md#L82) | План | Ссылка на доску и вложение в задачу/чат |
| [work 83](../plan/crm-func/specs/coverage/actions-work.md#L83) | Отложить | Импорт `.board`, постраничный просмотр вложений и экспорт изображения |
| [work 84](../plan/crm-func/specs/coverage/actions-work.md#L84) | План | Обрыв связи, одновременная правка и undo чужих изменений |
| [flex 55](../plan/crm-func/specs/coverage/actions-flex.md#L55) | План | Холст — отдельный документ с версиями и ссылками |

## UI-24

### Диалоги, поиск и непрочитанные

> **Блокер визуальной проверки (живой стенд, 22.12.2026):** на `http://buro-sever.flexcrm.localhost:8088/messenger/chats` падает ошибка валидации Valibot: `Invalid type: Expected string but received null`. Найти и исправить nullable-поле в схеме/ответе до визуальной проверки.

P1 · Общение · Доработка · В очереди

**Входы**  `/messenger/[...slug]` · `/messenger/chats` · `/messenger/tasks`

**После**  [UI-03](wave-0.md#ui-03) · [UI-05](wave-0.md#ui-05)

Ускорить переход от непрочитанного события к нужному сообщению, сохранив одинаковую беседу в проекте и задаче.

- **Большой экран.** Категории слева, список диалогов с временем и фрагментом, беседа по центру. Сведения справа при достаточной ширине. Поиск по беседе отделить от глобального, показать переход к найденному и к новым сообщениям.
- **Телефон.** Список, чат и сведения как последовательные экраны. При возврате сохранить позицию и текст поиска.
- **Проверка.** Найти сообщение выше истории, перейти к нему и вернуться к непрочитанным. Счётчик сбрасывается по факту просмотра. Недоступный канал скрывает кэш сообщения.

**Код**  [MessengerScreen](../frontend/app/features/messenger/MessengerScreen.vue) · [Conversation](../frontend/app/features/messenger/Conversation.vue) · [FxChatomChannel](../frontend/app/components/ui/FxChatomChannel.vue)

**Связанные работы**  [F2.1](../plan/crm-func/phases/phase-02-collaboration/F2.1.md)

**Кадры**  [messenger-home](../Bitrix24/screens/messenger-home.webp) · [messenger-chat](../Bitrix24/screens/messenger-chat.webp) · [messenger-panel](../Bitrix24/screens/messenger-panel.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [communication 11](../plan/crm-func/specs/coverage/actions-communication.md#L11) | План | Войти через общую навигацию либо из проекта/задачи, найти человека или название, закрепить частую беседу |
| [communication 12](../plan/crm-func/specs/coverage/actions-communication.md#L12) | Отложить | Системные и личные папки, скрытие и порядок папок |
| [communication 22](../plan/crm-func/specs/coverage/actions-communication.md#L22) | План | Поиск в истории, по дате, в медиа/ссылках и переход к исходной реплике |
| [communication 23](../plan/crm-func/specs/coverage/actions-communication.md#L23) | План | Счётчики, звук, упоминание, скрытие, отложить прочтение |
| [flex 13](../plan/crm-func/specs/coverage/actions-flex.md#L13) | План | Единая беседа, уведомления и лента |

## UI-25

### Сообщение, вложения и поручение

P1 · Общение · Сборка · В очереди

**Входы**  `/messenger/chats` · `/messenger/tasks`

**После**  [UI-24](wave-2.md#ui-24) · [UI-15](wave-1.md#ui-15)

Уравнять действия над сообщением в полной беседе и в карточке. Выделить преобразование сообщения в задачу.

- **Большой экран.** Закрепить ввод, цитату и очередь вложений. У сообщения показать время, состояние доставки и контекстное меню. При создании поручения открыть короткую форму со ссылкой на источник. Опрос и очистку проверить по матрице.
- **Телефон.** Долгое нажатие дублировать кнопкой меню. Над клавиатурой оставить отмену ответа, вложения и отправку.
- **Проверка.** Оборвать загрузку одного вложения и повторить. Текст остаётся в исходном чате. Повтор команды задачи не порождает дубль. Удалённое сообщение имеет понятное состояние.

**Код**  [Conversation](../frontend/app/features/messenger/Conversation.vue) · [FxChatomChannel](../frontend/app/components/ui/FxChatomChannel.vue) · [DrivePicker](../frontend/app/features/drive/DrivePicker.vue)

**Связанные работы**  [F2.3](../plan/crm-func/phases/phase-02-collaboration/F2.3.md) · [F2.5](../plan/crm-func/phases/phase-02-collaboration/F2.5.md) · [F3.4](../plan/crm-func/phases/phase-03-office/F3.4.md)

**Кадры**  [messenger-chat](../Bitrix24/screens/messenger-chat.webp) · [messenger-attach](../Bitrix24/screens/messenger-attach.webp) · [tasks-chat](../Bitrix24/screens/tasks-chat.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [communication 17](../plan/crm-func/specs/coverage/actions-communication.md#L17) | План | Черновик, упоминание, добавление файла, отмена набора и отправка |
| [communication 18](../plan/crm-func/specs/coverage/actions-communication.md#L18) | Отложить | Голосовой ввод и запись с предпрослушиванием |
| [communication 19](../plan/crm-func/specs/coverage/actions-communication.md#L19) | План | Доставка, прочтение, список читателей и реакций, сбой отправки |
| [communication 20](../plan/crm-func/specs/coverage/actions-communication.md#L20) | План | Ответ с цитатой, изменение, удаление, закрепление и избранное |
| [communication 21](../plan/crm-func/specs/coverage/actions-communication.md#L21) | План частично | Пересылка, массовый выбор, сохранение файлов, ссылка на сообщение |
| [communication 24](../plan/crm-func/specs/coverage/actions-communication.md#L24) | План | Из реплики создать задачу/встречу, открыть основание или снять связь |
| [communication 25](../plan/crm-func/specs/coverage/actions-communication.md#L25) | План частично | Опрос: варианты, множественный ответ, анонимность, изменение голоса и закрытие |
| [communication 26](../plan/crm-func/specs/coverage/actions-communication.md#L26) | Отложить | Личная очистка, общая очистка, автоудаление |

## UI-26

### Создание чата и управление участниками

P1 · Общение · Доработка · В очереди

**Входы**  `/messenger/chats`

**После**  [UI-24](wave-2.md#ui-24)

Различать личную беседу, группу и канал по правам публикации и видимости истории.

- **Большой экран.** Мастер с типом и составом. В сведениях объединить поиск участников, роли, файлы и уведомления. Отдельно показать последствия выхода и удаления.
- **Телефон.** Поиск людей на весь экран. Счётчик выбранных закрепить у подтверждения. Роль менять через меню конкретного участника.
- **Проверка.** Открыть существующую личную беседу повторно без создания копии. Проверить смену роли, исключение участника и защиту последнего администратора.

**Код**  [ChannelDetails](../frontend/app/features/messenger/ChannelDetails.vue) · [MessengerScreen](../frontend/app/features/messenger/MessengerScreen.vue)

**Связанные работы**  [F2.5](../plan/crm-func/phases/phase-02-collaboration/F2.5.md)

**Кадры**  [messenger-new](../Bitrix24/screens/messenger-new.webp) · [messenger-panel](../Bitrix24/screens/messenger-panel.webp) · [messenger-rights](../Bitrix24/screens/messenger-rights.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [communication 13](../plan/crm-func/specs/coverage/actions-communication.md#L13) | План | Создать личный, групповой чат, открытый/закрытый канал, название, описание, владельцы, участники и области |
| [communication 14](../plan/crm-func/specs/coverage/actions-communication.md#L14) | Рекомендация | Добавить отдел и обработать последующее изменение состава |
| [communication 15](../plan/crm-func/specs/coverage/actions-communication.md#L15) | Отложить | Пригласительная ссылка и её ротация |
| [communication 16](../plan/crm-func/specs/coverage/actions-communication.md#L16) | План | Канал: публикация, обсуждение под постом, уведомление об упоминании |

## UI-27

### Центр уведомлений

P1 · Общение · Сборка · В очереди

**Входы**  `?notifications=1`

**После**  [UI-05](wave-0.md#ui-05) · [UI-06](wave-0.md#ui-06)

Разделить информирование и события, требующие ответа. Вернуть пользователя к объекту, который вызвал событие.

- **Большой экран.** Панель с непрочитанными, фильтром источника и группировкой по дню. Показывать инициатора, время, краткое действие и допустимые быстрые ответы. Прочтение и выполнение визуально различить.
- **Телефон.** Полный экран со сворачиваемыми группами. При переходе в карточку сохранить исходную позицию уведомления.
- **Проверка.** Открыть задачу из уведомления, вернуться и сверить счётчик. Если права отозваны, нет названия и фрагмента закрытого объекта. Повтор ответа недоступен.

**Код**  [NotificationCenter](../frontend/app/features/notifications/NotificationCenter.vue)

**Связанные работы**  [F3.5](../plan/crm-func/phases/phase-03-office/F3.5.md)

**Кадры**  [notifications-home](../Bitrix24/screens/notifications-home.webp) · [notifications-actions](../Bitrix24/screens/notifications-actions.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [communication 34](../plan/crm-func/specs/coverage/actions-communication.md#L34) | План | Открыть центр, загрузить/найти запись по категории, событию, дате и тексту |
| [communication 35](../plan/crm-func/specs/coverage/actions-communication.md#L35) | План | Ручное/автоматическое прочтение, отметка всех, перейти к непрочитанному |
| [communication 36](../plan/crm-func/specs/coverage/actions-communication.md#L36) | План | Ответить на приглашение и открыть исходный объект |

## UI-28

### Каналы и режим тишины

P1 · Общение · Доработка · В очереди

**Входы**  `?notifications=1`

**После**  [UI-27](wave-2.md#ui-27)

Объяснить, куда и когда придёт каждое событие, как вернуть настройки по умолчанию.

- **Большой экран.** Матрица событий и каналов с общим правилом и переопределениями. Время тишины с зоной и предварительным пояснением для конкретного события. Сброс с перечнем затронутых параметров.
- **Телефон.** Показать группы событий аккордеоном с краткой строкой активных каналов. Сохранение доступно при раскрытой группе.
- **Проверка.** Изменить одну ячейку, задать ночной интервал через полночь, перезагрузить. При отказе вернуться к предыдущему значению. Сброс можно отменить до применения.

**Код**  [ChannelMatrix](../frontend/app/features/notifications/ChannelMatrix.vue) · [NotificationCenter](../frontend/app/features/notifications/NotificationCenter.vue)

**Связанные работы**  [F3.6](../plan/crm-func/phases/phase-03-office/F3.6.md)

**Кадры**  [notifications-matrix](../Bitrix24/screens/notifications-matrix.webp) · [notifications-settings](../Bitrix24/screens/notifications-settings.webp) · [notifications-reset](../Bitrix24/screens/notifications-reset.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [communication 37](../plan/crm-func/specs/coverage/actions-communication.md#L37) | План | Переключить простой/расширенный режим, категории и каналы |
| [communication 38](../plan/crm-func/specs/coverage/actions-communication.md#L38) | План | Тишина, временное отключение звука, доставка и ошибки каналов |
| [communication 39](../plan/crm-func/specs/coverage/actions-communication.md#L39) | План | Различить получение, прочтение, действие и подтверждение |
| [flex 56](../plan/crm-func/specs/coverage/actions-flex.md#L56) | План | Единое событие и персональные настройки уведомлений |

## UI-29

### Лента компании и групп

P1 · Лента · Сборка · В очереди

**Входы**  `/work/feed` · `/feed/all` · `/feed/groups`

**После**  [UI-06](wave-0.md#ui-06) · [UI-08](wave-1.md#ui-08)

Отделить поток чтения от создания поста и всегда показывать аудиторию перед публикацией.

- **Большой экран.** Центральная колонка с компактным редактором, переключателем групп, карточками автора, вложениями, реакциями и веткой ответов. Справа только полезные сводки. Явно показывать ограниченную аудиторию проекта.
- **Телефон.** Скрыть вспомогательную колонку. Редактор открывать целиком, получателей и статус загрузки держать рядом с публикацией.
- **Проверка.** Открыть group из проекта, опубликовать для группы и проверить видимость другим сотрудником. Ошибка сохраняет черновик. Возврат из комментария восстанавливает место.

**Код**  [FeedScreen](../frontend/app/features/feed/FeedScreen.vue) · [PostComposer](../frontend/app/features/feed/PostComposer.vue) · [PostCard](../frontend/app/features/feed/PostCard.vue)

**Связанные работы**  [F5.1](../plan/crm-func/phases/phase-05-views/F5.1.md)

**Кадры**  [feed-home](../Bitrix24/screens/feed-home.webp) · [feed-message](../Bitrix24/screens/feed-message.webp) · [feed-audience](../Bitrix24/screens/feed-audience.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [communication 47](../plan/crm-func/specs/coverage/actions-communication.md#L47) | План | Просмотреть поток, фильтр, сортировку и переход к источнику |
| [communication 48](../plan/crm-func/specs/coverage/actions-communication.md#L48) | План | Написать пост, задать аудиторию, текст и вложения |
| [communication 49](../plan/crm-func/specs/coverage/actions-communication.md#L49) | План | Ответ, реакция, подписка, сохранение и изменение публикации |

## UI-30

### Опрос, ознакомление и событие

P1 · Лента · Сборка · В очереди

**Входы**  `/feed/ack` · `/work/feed`

**После**  [UI-29](wave-2.md#ui-29) · [UI-32](wave-2.md#ui-32)

Развести голосование, подтверждение прочтения и ответ на приглашение, чтобы у каждого действия был однозначный результат.

- **Большой экран.** Тип поста определяет поля и основную кнопку. Для ознакомления показать срок и отчёт по получателям с фильтром «Ожидают». Для события дать переход в календарь.
- **Телефон.** Один ответ на экран, список получателей открывать отдельным листом. Итоги опроса подписывать числами.
- **Проверка.** Просмотр поста не подтверждает ознакомление. Повтор голоса обрабатывается согласно режиму опроса. Отчёт виден авторизованной роли, приглашение ведёт к одной встрече.

**Код**  [AckReport](../frontend/app/features/feed/AckReport.vue) · [PostComposer](../frontend/app/features/feed/PostComposer.vue) · [PostCard](../frontend/app/features/feed/PostCard.vue)

**Связанные работы**  [F5.2](../plan/crm-func/phases/phase-05-views/F5.2.md) · [F5.1](../plan/crm-func/phases/phase-05-views/F5.1.md)

**Кадры**  [feed-poll](../Bitrix24/screens/feed-poll.webp) · [feed-event](../Bitrix24/screens/feed-event.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [communication 50](../plan/crm-func/specs/coverage/actions-communication.md#L50) | План | Важное сообщение и обязательное ознакомление |
| [communication 51](../plan/crm-func/specs/coverage/actions-communication.md#L51) | План | Опрос: варианты, один/несколько ответов, анонимность, изменение и завершение |
| [communication 52](../plan/crm-func/specs/coverage/actions-communication.md#L52) | План | Создать календарное событие из редактора и вернуться |
| [communication 53](../plan/crm-func/specs/coverage/actions-communication.md#L53) | Отложить | Объявления, поздравления, видеовложения и теги |

## UI-31

### Единый календарь

P1 · Календарь · Доработка · В очереди

**Входы**  `/work/calendar`

**После**  [UI-14](wave-1.md#ui-14)

Совместить встречи, задачи и персональные события без потери различий между источниками.

- **Большой экран.** Вверху «Сегодня», период, навигация, день, неделя и месяц. Слева источники и мини-календарь. В сетке отмечать пересечения, зону и тип, в поповере дать переход к первоисточнику.
- **Телефон.** По умолчанию повестка со сменой дня. Фильтры открываются листом. Доступен текстовый список событий плотного дня.
- **Проверка.** Скрыть один источник и проверить остальные. Срок задачи ведёт к той же карточке. Событие на границе суток в другой зоне показывается в правильный день.

**Код**  [CalendarScreen](../frontend/app/features/calendar/CalendarScreen.vue)

**Связанные работы**  [F4.1](../plan/crm-func/phases/phase-04-calendar/F4.1.md)

**Кадры**  [calendar-home](../Bitrix24/screens/calendar-home.webp) · [calendar-sources](../Bitrix24/screens/calendar-sources.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [communication 61](../plan/crm-func/specs/coverage/actions-communication.md#L61) | План | День/неделя/месяц/повестка, перейти к дате, показать/скрыть слой |
| [communication 63](../plan/crm-func/specs/coverage/actions-communication.md#L63) | План частично | Создать/подключить календарь, отделить подписку от отображения |
| [flex 14](../plan/crm-func/specs/coverage/actions-flex.md#L14) | План | Общий календарь, встречи и сроки |
| [flex 52](../plan/crm-func/specs/coverage/actions-flex.md#L52) | План | Источник даты, связь с объектом, владелец, зона и разрешённые действия |

## UI-32

### Встреча, занятость и напоминания

P1 · Календарь · Сборка · В очереди

**Входы**  `/work/calendar`

**После**  [UI-31](wave-2.md#ui-31) · [UI-05](wave-0.md#ui-05)

Сократить создание личной записи и показать конфликты до приглашения коллег.

- **Большой экран.** Быстрая форма по выбору слота, расширенная с участниками, доступностью, зоной, повтором и напоминанием. В карточке события развести ответ участника, перенос и отмену организатором.
- **Телефон.** Последовательные поля даты и времени. Вместо широкой сетки занятости список ближайших свободных интервалов.
- **Проверка.** Развернуть форму без потери данных, изменить одно повторение и проверить соседние. При отмене не остаётся активного напоминания. Внешние приглашения зависят от допуска.

**Код**  [EventEditor](../frontend/app/features/calendar/EventEditor.vue) · [CalendarScreen](../frontend/app/features/calendar/CalendarScreen.vue)

**Связанные работы**  [F4.2](../plan/crm-func/phases/phase-04-calendar/F4.2.md)

**Кадры**  [calendar-quick](../Bitrix24/screens/calendar-quick.webp) · [calendar-full](../Bitrix24/screens/calendar-full.webp) · [calendar-card](../Bitrix24/screens/calendar-card.webp) · [calendar-saved](../Bitrix24/screens/calendar-saved.webp) · [calendar-removed](../Bitrix24/screens/calendar-removed.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [communication 62](../plan/crm-func/specs/coverage/actions-communication.md#L62) | План | Создать быстрым кликом и перейти в полную форму |
| [communication 64](../plan/crm-func/specs/coverage/actions-communication.md#L64) | Рекомендация | Занятость участников и переговорная |
| [communication 65](../plan/crm-func/specs/coverage/actions-communication.md#L65) | План | Пригласить и принять/отклонить, перенести, отменить встречу |
| [communication 66](../plan/crm-func/specs/coverage/actions-communication.md#L66) | План | Повторяющееся событие, исключение и зона через переход суток |
| [communication 67](../plan/crm-func/specs/coverage/actions-communication.md#L67) | План | Личное и относительное напоминание, задача и дело CRM |
| [communication 68](../plan/crm-func/specs/coverage/actions-communication.md#L68) | Отложить | Внешний участник и внешний календарь |
| [flex 53](../plan/crm-func/specs/coverage/actions-flex.md#L53) | План | Перепланирование, отложенные напоминания, отмена и повтор |

## UI-33

### Вход, восстановление и выбор пространства

P0 · Вход · Доработка · В очереди

**Входы**  `/` · `/login`

**После**  [UI-02](wave-0.md#ui-02) · [UI-06](wave-0.md#ui-06)

Убрать неопределённость между авторизацией, вторым фактором и выбором компании.

- **Большой экран.** Одна форма по центру с названием шага и компактной подсказкой. Сохранить путь назначения. Различать проверку кода, повтор, восстановление, отсутствие доступных компаний и выбор из нескольких.
- **Телефон.** Поля с автозаполнением, ввод кода целиком, видимая кнопка над клавиатурой. Длинные названия компаний переносятся.
- **Проверка.** Открыть закрытую ссылку без сессии, пройти вход и выбор компании, проверить возврат. Истёкший код допускает повтор. При отказе нет показа данных другой компании.

**Код**  [AuthScreen](../frontend/app/features/auth/screens/login/AuthScreen.vue) · [LoginForm](../frontend/app/features/auth/screens/login/LoginForm.vue) · [ForgotPasswordForm](../frontend/app/features/auth/screens/login/ForgotPasswordForm.vue) · [TwoFactorForm](../frontend/app/features/auth/screens/login/TwoFactorForm.vue) · [AccountSelector](../frontend/app/features/auth/screens/login/AccountSelector.vue)

**Связанные работы**  [F1.12](../plan/crm-func/phases/phase-01-foundation/F1.12.md)

## UI-34

### Регистрация и подтверждение почты

P0 · Вход · Доработка · В очереди

**Входы**  `/register` · `/verify-email`

**После**  [UI-33](wave-2.md#ui-33)

Довести нового пользователя до подтверждённого доступа без повторного заполнения данных.

- **Большой экран.** Согласовать две страницы с формой входа. На проверке показать адрес с маской, возможность исправить, таймер повтора и следующий шаг. Различать подтверждённый адрес, истёкшую ссылку и ошибку сети.
- **Телефон.** Ссылки на почту и повтор разместить раздельно. При увеличенном шрифте порядок полей и подсказок остаётся линейным.
- **Проверка.** Обновить страницу между шагами, повторить отправку в пределах разрешённого интервала и открыть использованную ссылку. Нет ложного создания второго аккаунта.

**Код**  [RegistrationForm](../frontend/app/features/auth/screens/registration/RegistrationForm.vue)

**Связанные работы**  [F1.2](../plan/crm-func/phases/phase-01-foundation/F1.2.md)

## UI-35

### Поиск, смена компании и страницы ошибок

P0 · Основа · Доработка · В очереди

**Входы**  Все страницы

**После**  [UI-33](wave-2.md#ui-33) · [UI-05](wave-0.md#ui-05)

Дать понятный выход из пустой выдачи, отказа, отсутствующей страницы и серверного сбоя.

- **Большой экран.** Сгруппировать результаты по типу с иконками, подсветкой и контекстом. Текущую компанию показывать в переключателе. В 403, 404 и 500 дать разные объяснения и доступные команды возврата, повтора либо смены компании.
- **Телефон.** Поиск отдельным экраном. После закрытия вернуть прокрутку. В ошибке оставить одну основную команду и короткую подсказку.
- **Проверка.** Поменять компанию во время поиска с открытым черновиком. Прежняя выдача и панели не всплывают. Повтор чтения после 500 не отправляет заново форму.

**Код**  [ShellGlobalSearch](../frontend/app/components/layout/ShellGlobalSearch.vue) · [ShellWorkspaceSwitcher](../frontend/app/components/layout/ShellWorkspaceSwitcher.vue) · [ShellUserMenu](../frontend/app/components/layout/ShellUserMenu.vue) · [error](../frontend/app/error.vue)

**Связанные работы**  [F1.12](../plan/crm-func/phases/phase-01-foundation/F1.12.md) · [F1.2](../plan/crm-func/phases/phase-01-foundation/F1.2.md)

## UI-36

### Структура компании и команды

P1 · Компания · Доработка · В очереди

**Входы**  `/admin/organization`

**После**  [UI-05](wave-0.md#ui-05) · [UI-06](wave-0.md#ui-06)

Дать найти человека и понять его место, подчинённость и дополнительные назначения.

- **Большой экран.** Слева дерево и поиск, в центре выбранное подразделение, руководитель и состав. Переключатель дерева и схемы. Команды показать отдельным представлением. Перед переносом раскрыть последствия для подчинённых.
- **Телефон.** Последовательные уровни с путём назад. Схема масштабируется внутри области, доступен линейный список.
- **Проверка.** Проверить несколько назначений, отдел без руководителя, перенос ветки и удаление непустого отдела. Нельзя создать цикл или потерять людей при отказе операции.

**Код**  [CompanyTree](../frontend/app/features/organization/CompanyTree.vue)

**Связанные работы**  [F1.3](../plan/crm-func/phases/phase-01-foundation/F1.3.md)

**Кадры**  [company-home](../Bitrix24/screens/company-home.webp) · [company-chart](../Bitrix24/screens/company-chart.webp) · [company-tree](../Bitrix24/screens/company-tree.webp) · [company-department](../Bitrix24/screens/company-department.webp) · [company-team](../Bitrix24/screens/company-team.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [signing 14](../plan/crm-func/specs/coverage/actions-signing.md#L14) | План | Создать отдел, назначить родителя, руководителя, заместителя и сотрудников |
| [signing 15](../plan/crm-func/specs/coverage/actions-signing.md#L15) | План | Перевод и совместительство |
| [signing 16](../plan/crm-func/specs/coverage/actions-signing.md#L16) | План | Удаление отдела и перемещение подчинённых |
| [signing 17](../plan/crm-func/specs/coverage/actions-signing.md#L17) | План | Создать команду, добавить людей из отделов, изменить состав |
| [signing 18](../plan/crm-func/specs/coverage/actions-signing.md#L18) | Рекомендация | Структура в отчётах и согласовании |
| [flex 42](../plan/crm-func/specs/coverage/actions-flex.md#L42) | План | Отделы, команды, назначения и активная роль раздельны |

## UI-37

### Сотрудники, приглашение и выход

P1 · Компания · Сборка · В очереди

**Входы**  `/admin/organization` · `/admin/access`

**После**  [UI-36](wave-2.md#ui-36)

Сделать жизненный цикл сотрудника видимым от приглашения до передачи дел.

- **Большой экран.** Реестр по состоянию, карточка назначений, способы приглашения, срок и повтор. Для выхода отдельно показать получателя дел, незакрытые обязательства и итог отключения доступа.
- **Телефон.** Профиль на весь экран. Приглашение и отключение вынести в разные формы, итоговое подтверждение содержит имя человека.
- **Проверка.** Отозванная ссылка не даёт доступ. Повтор приглашения не создаёт вторую строку. После передачи дел виден новый владелец, прежний сотрудник не видит данные.

**Код**  [MemberSheet](../frontend/app/features/organization/MemberSheet.vue) · [TeamAccess](../frontend/app/features/organization/TeamAccess.vue)

**Связанные работы**  [F1.10](../plan/crm-func/phases/phase-01-foundation/F1.10.md) · [F1.25](../plan/crm-func/phases/phase-01-foundation/F1.25.md)

**Кадры**  [company-add](../Bitrix24/screens/company-add.webp) · [company-menu](../Bitrix24/screens/company-menu.webp) · [company-exit](../Bitrix24/screens/company-exit.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [signing 11](../plan/crm-func/specs/coverage/actions-signing.md#L11) | План | Поиск сотрудников, фильтр состояния/отдела, мини- и полный профиль |
| [signing 12](../plan/crm-func/specs/coverage/actions-signing.md#L12) | План частично | Пригласить ссылкой, адресом, вручную, с подтверждением |
| [signing 13](../plan/crm-func/specs/coverage/actions-signing.md#L13) | План | Переслать приглашение, отменить, исправить ошибочный адрес |
| [signing 19](../plan/crm-func/specs/coverage/actions-signing.md#L19) | План | Уволить, передать дела, отключить интеграции, повторно принять |
| [signing 20](../plan/crm-func/specs/coverage/actions-signing.md#L20) | Отложить | Пользовательские поля профиля и личные заметки |
| [flex 44](../plan/crm-func/specs/coverage/actions-flex.md#L44) | План | Перевод, выход и последующая проверка доступа |

## UI-38

### Матрица прав и объяснение доступа

P1 · Компания · Доработка · В очереди

**Входы**  `/admin/access`

**После**  [UI-36](wave-2.md#ui-36)

Ответить на вопрос, почему конкретный человек может или не может выполнить действие.

- **Большой экран.** Люди и роли слева, матрица ресурсов и действий в центре. По нажатию показать цепочку источников права, исключение и итог. Перед сохранением сравнить «Было» и «Станет».
- **Телефон.** Заменить широкую матрицу деревом «Ресурс → действие → объяснение». Изменения сгруппировать в сводке.
- **Проверка.** Сравнить унаследованное право и личное исключение, снять исключение и повторно проверить итог. Читатель не видит команд управления.

**Код**  [TeamAccess](../frontend/app/features/organization/TeamAccess.vue) · [AccessInspector](../frontend/app/features/organization/AccessInspector.vue)

**Связанные работы**  [F1.4](../plan/crm-func/phases/phase-01-foundation/F1.4.md)

**Кадры**  [company-rights](../Bitrix24/screens/company-rights.webp) · [company-matrix](../Bitrix24/screens/company-matrix.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [flex 43](../plan/crm-func/specs/coverage/actions-flex.md#L43) | План | Посмотреть «почему можно», добавить/отозвать исключение |

## UI-39

### Сегодня

P1 · Мой день · Макет · В очереди

**Входы**  `/my-day/today`

**После**  [UI-14](wave-1.md#ui-14) · [UI-31](wave-2.md#ui-31) · [UI-27](wave-2.md#ui-27)

Собрать рабочее утро вокруг ближайшего действия с явным источником каждой записи.

- **Большой экран.** Наверху дата и ближайшая встреча. В основной колонке просроченные задачи и план дня, сбоку повестка и ожидающие решения. Счётчики ведут к той же выборке. Дубли событий объединять по объекту.
- **Телефон.** Единая хронология с переходом к текущему времени. Встреча и просрочка доступны с первого экрана.
- **Проверка.** На примере дня без событий, дня с пересечением и недоступного календаря отличить пустоту от сбоя. Возврат из задачи приводит к исходному времени.

**Код**  [SectionScreen](../frontend/app/features/workspace/SectionScreen.vue)

**Связанные работы**  [F4.1](../plan/crm-func/phases/phase-04-calendar/F4.1.md) · [F3.5](../plan/crm-func/phases/phase-03-office/F3.5.md)

**Кадры**  [tasks-home](../Bitrix24/screens/tasks-home.webp) · [calendar-home](../Bitrix24/screens/calendar-home.webp)

## UI-40

### Входящие и согласования

P1 · Мой день · Макет · В очереди

**Входы**  `/my-day/inbox` · `/my-day/approvals`

**После**  [UI-39](wave-2.md#ui-39)

Развести события для ознакомления и задания, требующие решения.

- **Большой экран.** Во входящих группировка по источнику и дате. В согласованиях вкладки ожидающих и завершённых, срок, инициатор и версия. Справа просмотр основания, действия «Согласовать» и «Вернуть» с комментарием.
- **Телефон.** Сначала очередь, затем полноэкранная карточка решения. Причина возврата видна перед подтверждением.
- **Проверка.** В прототипе открыть устаревшую версию и решение другого согласующего. Кнопки блокируются с объяснением. Отметка прочтения не означает согласие.

**Код**  [SectionScreen](../frontend/app/features/workspace/SectionScreen.vue)

**Связанные работы**  [F3.5](../plan/crm-func/phases/phase-03-office/F3.5.md) · [F5.2](../plan/crm-func/phases/phase-05-views/F5.2.md)

**Кадры**  [notifications-actions](../Bitrix24/screens/notifications-actions.webp) · [feed-home](../Bitrix24/screens/feed-home.webp)

## UI-41

### Тарифы FlexCRM и заказы компании

P1 · Тарифы · Доработка · В очереди

**Входы**  `/storefront` · `/admin/billing`

**После**  [UI-33](wave-2.md#ui-33) · [UI-04](wave-0.md#ui-04)

Разделить выбор тарифа для нового клиента и управление текущими заказами в кабинете.

- **Большой экран.** В каталоге показать состав и период, рядом расчёт по строкам и итог. Авторизованному пользователю дать историю, срок расчёта и состояние оплаты. Для /admin/billing подготовить вход к текущему плану компании.
- **Телефон.** Состав тарифа раскрывается, сумма и продолжение закрепляются снизу. История открывается списком.
- **Проверка.** Проверить гостя, участника без полномочий, истёкший расчёт и недоступную онлайн-оплату. После изменения количества устаревший итог нельзя подтвердить.

**Код**  [StorefrontScreen](../frontend/app/features/storefront/StorefrontScreen.vue)

**Связанные работы**  [F1.19](../plan/crm-func/phases/phase-01-foundation/F1.19.md) · [F1.20](../plan/crm-func/phases/phase-01-foundation/F1.20.md)
