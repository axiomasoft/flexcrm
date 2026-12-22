# Волна 3 · Продажи и склад

[Общий план](README.md) · [Найти по адресу](routes.md)

## UI-42

### Обращения, диалоги и лиды

P1 · Продажи · Сборка · В очереди

**Входы**  `/sales` · `/sales/inquiries` · `/sales?tab=requests` · `/sales?tab=conversations` · `/sales?tab=leads`

**После**  [UI-06](wave-0.md#ui-06) · [UI-24](wave-2.md#ui-24)

Ускорить разбор входящего запроса и сохранить первичную переписку при конвертации.

- **Большой экран.** Очередь с каналом, временем ожидания и ответственным. Справа карточка квалификации с историей, найденными клиентами, выбором исхода и предварительным списком создаваемых связей. Развести вкладки и сохранённый viewId.
- **Телефон.** Открывать обработку отдельным шагом с компактной шапкой источника. Предусмотреть возврат к неразобранным.
- **Проверка.** Открыть три tab по ссылкам, обновить и вернуться. Попытка повторной конвертации ведёт к существующему результату. Запрет чтения диалога не раскрывает фрагмент.

**Код**  [SalesScreen](../frontend/app/features/sales/SalesScreen.vue) · [QualificationSheet](../frontend/app/features/sales/QualificationSheet.vue)

**Связанные работы**  [F6.1](../plan/crm-func/phases/phase-06-sales/F6.1.md)

**Кадры**  [crm-home](../Bitrix24/screens/crm-home.webp) · [crm-quick](../Bitrix24/screens/crm-quick.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [commerce 11](../plan/crm-func/specs/coverage/actions-commerce.md#L11) | План | Входящее обращение в простом режиме и лид в классическом |
| [commerce 12](../plan/crm-func/specs/coverage/actions-commerce.md#L12) | План | Конвертировать лид в контакт, компанию и/или сделку |

## UI-43

### Контакты, компании и дубли

P1 · Продажи · Сборка · В очереди

**Входы**  `/sales/clients` · `/sales/clients/companies` · `/sales`

**После**  [UI-42](wave-3.md#ui-42)

Объединить поиск контрагента в формах и полноценный справочник без потери связей.

- **Большой экран.** Вкладки людей и организаций, быстрый поиск по разрешённым реквизитам. В карточке связи, договорённости и история. Для дублей сравнить поля бок о бок, показать итоговые значения и перенос связей.
- **Телефон.** Две версии поля одна под другой с явным выбором сохраняемой. Внизу предварительная сводка объединения.
- **Проверка.** Выбрать существующего клиента из сделки. При совпадении имени и разных реквизитах нет автоматического слияния. Отмена сохраняет обе записи и связь с исходной сделкой.

**Код**  [ClientPanel](../frontend/app/features/sales/ClientPanel.vue) · [ClientPicker](../frontend/app/features/sales/ClientPicker.vue) · [MergePreview](../frontend/app/features/sales/MergePreview.vue)

**Связанные работы**  [F6.4](../plan/crm-func/phases/phase-06-sales/F6.4.md)

**Кадры**  [crm-links](../Bitrix24/screens/crm-links.webp) · [crm-card](../Bitrix24/screens/crm-card.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [commerce 13](../plan/crm-func/specs/coverage/actions-commerce.md#L13) | План | Дубли по реквизитам, политика формы и ручное объединение |
| [commerce 14](../plan/crm-func/specs/coverage/actions-commerce.md#L14) | План | Создать/редактировать контакт и компанию, найти и связать с продажей |

## UI-44

### Воронка и список сделок

P1 · Продажи · Сборка · В очереди

**Входы**  `/sales` · `/sales/deals` · `/sales/deals/list`

**После**  [UI-17](wave-2.md#ui-17) · [UI-42](wave-3.md#ui-42)

Согласовать два входа в продажи и сделать движение денег по стадиям понятным.

- **Большой экран.** Селектор воронки, строка фильтров, переключатель вида и создание. В колонках сумма с валютой и число сделок. В карточке клиент, сумма, владелец и следующее дело. В таблице те же поля и сортировка. При переходе запросить обязательные значения.
- **Телефон.** Переключать стадию вкладками, переводить сделку через доступные направления в меню. Общий итог не перекрывает карточки.
- **Проверка.** Перенести сделку, проверить обе суммы, открыть список с тем же фильтром и обновить. При отказе восстановить исходную позицию. Разные валюты не складывать напрямую.

**Код**  [SalesScreen](../frontend/app/features/sales/SalesScreen.vue) · [BoardView](../frontend/app/features/boards/BoardView.vue)

**Связанные работы**  [F6.2](../plan/crm-func/phases/phase-06-sales/F6.2.md)

**Кадры**  [crm-home](../Bitrix24/screens/crm-home.webp) · [crm-list](../Bitrix24/screens/crm-list.webp) · [crm-stage](../Bitrix24/screens/crm-stage.webp) · [crm-moved](../Bitrix24/screens/crm-moved.webp) · [crm-quick](../Bitrix24/screens/crm-quick.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [commerce 15](../plan/crm-func/specs/coverage/actions-commerce.md#L15) | План | Переключить канбан, список, дела и календарь |
| [commerce 16](../plan/crm-func/specs/coverage/actions-commerce.md#L16) | План | Создать сделку, выбрать воронку, обязательные поля и стадию |
| [flex 17](../plan/crm-func/specs/coverage/actions-flex.md#L17) | План | Воронка и связанные контрагенты |

## UI-45

### Карточка сделки и следующее дело

P1 · Продажи · Сборка · В очереди

**Входы**  `/sales/deals` · `/sales/deals/list` · `/sales`

**После**  [UI-43](wave-3.md#ui-43) · [UI-44](wave-3.md#ui-44) · [UI-15](wave-1.md#ui-15)

Сделать очевидными текущее состояние, ответственного и ближайший шаг.

- **Большой экран.** В шапке сумма и лента стадий. Слева поля клиента и позиции, справа хронология с командами звонка, встречи и задачи. При закрытии запросить основание и показать незавершённые дела. Подключить панель к прямому входу.
- **Телефон.** Статус и сумма над вкладками «Данные», «История», «Товары». Кнопка следующего дела рядом со сроком.
- **Проверка.** Создать дело и задачу, открыть из истории и вернуться. Проверить выигрыш и проигрыш с незакрытой задачей. При конфликте обновить стадию без потери заметки.

**Код**  [DealPanel](../frontend/app/features/sales/DealPanel.vue) · [ActivityTimeline](../frontend/app/features/sales/ActivityTimeline.vue) · [NextActivity](../frontend/app/features/sales/NextActivity.vue)

**Связанные работы**  [F6.3](../plan/crm-func/phases/phase-06-sales/F6.3.md)

**Кадры**  [crm-deal](../Bitrix24/screens/crm-deal.webp) · [crm-activity](../Bitrix24/screens/crm-activity.webp) · [crm-history](../Bitrix24/screens/crm-history.webp) · [crm-next](../Bitrix24/screens/crm-next.webp) · [crm-links](../Bitrix24/screens/crm-links.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [commerce 18](../plan/crm-func/specs/coverage/actions-commerce.md#L18) | План | Сделать дело, задачу, встречу и связанный объект |
| [commerce 20](../plan/crm-func/specs/coverage/actions-commerce.md#L20) | План | Выиграть/проиграть, причина, незавершённое дело |

## UI-46

### Настройка воронки и представлений

P1 · Продажи · Сборка · В очереди

**Входы**  `/sales/settings` · `/sales`

**После**  [UI-44](wave-3.md#ui-44)

Отделить персональные колонки от общих правил продаж и показать влияние редактирования на команду.

- **Большой экран.** Для администратора список стадий с порядком и обязательными полями. Для менеджера персональная настройка видимых колонок и сохранённых фильтров. Перед удалением стадии показать количество сделок и целевое назначение.
- **Телефон.** Вместо перетаскивания дать команды перемещения вверх и вниз. Предпросмотр карточки в отдельной вкладке.
- **Проверка.** Личная настройка не меняет чужую выдачу. Непустую стадию нельзя удалить без решения по сделкам. Отложенные роботы не запускаются.

**Код**  [PipelineSettings](../frontend/app/features/sales/PipelineSettings.vue)

**Связанные работы**  [F6.2](../plan/crm-func/phases/phase-06-sales/F6.2.md)

**Кадры**  [crm-stage](../Bitrix24/screens/crm-stage.webp) · [crm-list](../Bitrix24/screens/crm-list.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [commerce 17](../plan/crm-func/specs/coverage/actions-commerce.md#L17) | Рекомендация частично | Настроить поля, разделы, вкладки и личное представление |
| [commerce 21](../plan/crm-func/specs/coverage/actions-commerce.md#L21) | Отложить | Автоматизация и роботы стадии |

## UI-47

### Каталог товаров, услуг и вариантов

P1 · Товары · Сборка · В очереди

**Входы**  `/sales/catalog`

**После**  [UI-04](wave-0.md#ui-04) · [UI-06](wave-0.md#ui-06)

Заменить неразличимые пустые массивы состояниями загрузки, отсутствия каталога и отсутствия совпадений.

- **Большой экран.** Дерево разделов, таблица с фото, артикулом, вариантом, единицей, ценой и доступностью. Карточка с базовыми полями, вариантами и связью со складом. Режимы учёта показывать в рамках допуска.
- **Телефон.** Категории в листе, варианты раскрываются под названием, цена и единица рядом. Длинный артикул можно скопировать.
- **Проверка.** Создать образец товара с двумя вариантами и услугу. Услуга не требует остатка. При неподключённом источнике не показывать нулевой склад или успешную запись.

**Код**  [CatalogScreen](../frontend/app/features/commerce/CatalogScreen.vue)

**Связанные работы**  [F7.1](../plan/crm-func/phases/phase-07-commerce/F7.1.md) · [F7.2](../plan/crm-func/phases/phase-07-commerce/F7.2.md)

**Кадры**  [inventory-catalog](../Bitrix24/screens/inventory-catalog.webp) · [inventory-product](../Bitrix24/screens/inventory-product.webp) · [inventory-menu](../Bitrix24/screens/inventory-menu.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [commerce 29](../plan/crm-func/specs/coverage/actions-commerce.md#L29) | Отложить | Выбрать режим учёта и метод списания |
| [commerce 30](../plan/crm-func/specs/coverage/actions-commerce.md#L30) | План | Создать товар, услугу, раздел, вариант, единицу и цену |

## UI-48

### Предложения из сделки

P1 · Товары · Сборка · В очереди

**Входы**  `/sales/quotes` · `/sales/catalog` · `/sales/deals`

**После**  [UI-45](wave-3.md#ui-45) · [UI-47](wave-3.md#ui-47)

Сохранить проверяемый состав и итог от выбора позиции до заказа и печатного документа.

- **Большой экран.** Реестр по клиенту, статусу и сроку. В редакторе строки товара, количество, единица, цена, скидка и итог. Показать редакцию, реквизиты и предварительный просмотр перед подтверждением.
- **Телефон.** Строка товара раскрывается для правки. Сумма и валюта закреплены снизу. Сравнение старой и новой цены рядом с позицией.
- **Проверка.** Изменить цену в каталоге после расчёта. Показать расхождение и потребовать пересчёт. Подтверждённая версия из истории остаётся воспроизводимой.

**Код**  [QuoteSheet](../frontend/app/features/commerce/QuoteSheet.vue) · [DealPanel](../frontend/app/features/sales/DealPanel.vue)

**Связанные работы**  [F7.1](../plan/crm-func/phases/phase-07-commerce/F7.1.md) · [F7.8](../plan/crm-func/phases/phase-07-commerce/F7.8.md)

**Кадры**  [crm-items](../Bitrix24/screens/crm-items.webp) · [crm-history](../Bitrix24/screens/crm-history.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [commerce 19](../plan/crm-func/specs/coverage/actions-commerce.md#L19) | План | Товары, итог, документ, счёт и история |

## UI-49

### Складские документы и движения

P1 · Склад · Сборка · В очереди

**Входы**  `/sales/inventory`

**После**  [UI-47](wave-3.md#ui-47)

Дать кладовщику видеть склад, тип операции, состояние проведения и последствия каждой строки.

- **Большой экран.** Выбор склада и канала по названию, реестр по типу и дате. В документе стороны движения, позиции, причина, сводка изменений и печатная версия. Разнести черновик, проведение и отмену.
- **Телефон.** Построчный ввод количества. Источник и назначение видны над списком, сводка перед проведением открывается на весь экран.
- **Проверка.** Провести приход и перемещение, отменить с причиной и сверить остатки. Одинаковые склады и недостаток количества блокируют проведение. Смена store_id не смешивает строки.

**Код**  [InventoryScreen](../frontend/app/features/inventory/InventoryScreen.vue) · [StockDocument](../frontend/app/features/inventory/StockDocument.vue)

**Связанные работы**  [F7.2](../plan/crm-func/phases/phase-07-commerce/F7.2.md)

**Кадры**  [inventory-home](../Bitrix24/screens/inventory-home.webp) · [inventory-add](../Bitrix24/screens/inventory-add.webp) · [inventory-incoming](../Bitrix24/screens/inventory-incoming.webp) · [inventory-types](../Bitrix24/screens/inventory-types.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [commerce 31](../plan/crm-func/specs/coverage/actions-commerce.md#L31) | План | Оприходование по пересчёту и приход от поставщика |
| [commerce 32](../plan/crm-func/specs/coverage/actions-commerce.md#L32) | План | Переместить между складами, списать с причиной |
| [commerce 33](../plan/crm-func/specs/coverage/actions-commerce.md#L33) | План | Провести реализацию товара и оказание услуги |
| [commerce 34](../plan/crm-func/specs/coverage/actions-commerce.md#L34) | План | Исправить документ: отменить проведение, изменить, провести снова |
| [commerce 35](../plan/crm-func/specs/coverage/actions-commerce.md#L35) | План | Печатный документ по актуальным реквизитам |

## UI-50

### Резервы, отгрузка и инвентаризация

P1 · Склад · Сборка · В очереди

**Входы**  `/sales/inventory` · `/sales/orders`

**После**  [UI-49](wave-3.md#ui-49) · [UI-48](wave-3.md#ui-48)

Развести физический остаток, резерв и доступное к продаже количество.

- **Большой экран.** В карточке позиции показать разложение остатка, сроки, заказы и остаток к отгрузке. Пересчёт вынести в отдельную ведомость с учётным количеством, фактом, отклонением и подтверждением.
- **Телефон.** Режим последовательного пересчёта по одной позиции. Различать незаполненный факт и введённый ноль.
- **Проверка.** Проверить частичную отгрузку и истекший резерв. При параллельном движении показать расхождение и запросить повторную сверку. Услуги не участвуют в пересчёте.

**Код**  [ReservationSheet](../frontend/app/features/inventory/ReservationSheet.vue) · [StockCount](../frontend/app/features/inventory/StockCount.vue) · [InventoryScreen](../frontend/app/features/inventory/InventoryScreen.vue)

**Связанные работы**  [F7.3](../plan/crm-func/phases/phase-07-commerce/F7.3.md) · [F7.6](../plan/crm-func/phases/phase-07-commerce/F7.6.md)

**Кадры**  [inventory-product](../Bitrix24/screens/inventory-product.webp) · [inventory-home](../Bitrix24/screens/inventory-home.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [commerce 36](../plan/crm-func/specs/coverage/actions-commerce.md#L36) | План | Резерв, частичная отгрузка, истечение, доступный остаток |
| [commerce 37](../plan/crm-func/specs/coverage/actions-commerce.md#L37) | План | Продажа без остатка и предоплата |
| [commerce 38](../plan/crm-func/specs/coverage/actions-commerce.md#L38) | План | Инвентаризация: факт, расхождение, утверждение |
