# Волна 4 · Маркетинг, сайты, магазин и документы

[Общий план](README.md) · [Найти по адресу](routes.md)

## UI-51

### Сегменты и согласия

P1 · Маркетинг · Сборка · В очереди

**Входы**  `/sales/marketing` · `/marketing/segments`

**После**  [UI-43](wave-3.md#ui-43)

Показать, кого и почему включили или исключили из рассылки. Привести заголовки и состояния к русскому интерфейсу.

- **Большой экран.** Слева условия и группы, справа количество совпадений, исключений и доступных контактов. Из строки перейти к истории согласия по каналу. Отдельно показать отсутствие расчёта.
- **Телефон.** Условия собирать по шагам, итог открывать листом с причинами исключения. Изменённые условия помечать до пересчёта.
- **Проверка.** Сравнить пересекающиеся сегменты и отозванное согласие. Итог исключает дубли. При отсутствии сервиса не показывать вымышленный охват или разрешение отправки.

**Код**  [SegmentBuilder](../frontend/app/features/marketing/SegmentBuilder.vue) · [ConsentHistory](../frontend/app/features/marketing/ConsentHistory.vue)

**Связанные работы**  [F7.4](../plan/crm-func/phases/phase-07-commerce/F7.4.md)

**Кадры**  [marketing-home](../Bitrix24/screens/marketing-home.webp) · [marketing-filter](../Bitrix24/screens/marketing-filter.webp) · [marketing-segments](../Bitrix24/screens/marketing-segments.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [commerce 46](../plan/crm-func/specs/coverage/actions-commerce.md#L46) | План | Выбрать клиентов/лиды, динамический фильтр либо загруженный статический список |
| [commerce 47](../plan/crm-func/specs/coverage/actions-commerce.md#L47) | План | Фильтры по сделке, товару, источнику, ответственному и датам |
| [commerce 48](../plan/crm-func/specs/coverage/actions-commerce.md#L48) | План | Пересечение/исключения, отсутствие канала, согласие и отзыв |
| [commerce 55](../plan/crm-func/specs/coverage/actions-commerce.md#L55) | План | Согласие на обработку и маркетинговую рассылку, запрос согласия |

## UI-52

### Кампания и редактор письма

P1 · Маркетинг · Сборка · В очереди

**Входы**  `/sales/marketing` · `/marketing/campaigns`

**После**  [UI-51](wave-4.md#ui-51)

Дать маркетологу проверить получателя, содержание и время до запуска.

- **Большой экран.** Шаги «Канал → Аудитория → Письмо → Расписание → Проверка». Предпросмотр с подстановкой переменных, отпиской, лимитом и часовым поясом. Развести тестовый адрес и реальную аудиторию. Отложенные каналы обозначить как недоступные.
- **Телефон.** Предпросмотр отдельным экраном, после возврата сохраняется позиция редактирования. В подтверждении видны число адресатов и время.
- **Проверка.** Незаполненная переменная, отозванное согласие или превышенная квота блокируют запуск. В макете все отправки отключены. Закрытие оставляет черновик.

**Код**  [CampaignWizard](../frontend/app/features/marketing/CampaignWizard.vue)

**Связанные работы**  [F7.5](../plan/crm-func/phases/phase-07-commerce/F7.5.md)

**Кадры**  [marketing-builder](../Bitrix24/screens/marketing-builder.webp) · [marketing-mail](../Bitrix24/screens/marketing-mail.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [commerce 49](../plan/crm-func/specs/coverage/actions-commerce.md#L49) | План | Подготовить шаблон, переменные и персональный предпросмотр |
| [commerce 50](../plan/crm-func/specs/coverage/actions-commerce.md#L50) | План | Черновик кампании, канал, время и подтверждение запуска |
| [commerce 51](../plan/crm-func/specs/coverage/actions-commerce.md#L51) | План | Ограничение частоты, тестирование и отписка |
| [commerce 56](../plan/crm-func/specs/coverage/actions-commerce.md#L56) | План | Сохранить письмо как шаблон, переменные и обязательная отписка |
| [commerce 57](../plan/crm-func/specs/coverage/actions-commerce.md#L57) | План | Начать сейчас, запланировать или запустить позже вручную |
| [commerce 59](../plan/crm-func/specs/coverage/actions-commerce.md#L59) | Отложить | SMS и разделение длинного текста |
| [commerce 60](../plan/crm-func/specs/coverage/actions-commerce.md#L60) | Отложить | Рекламные аудитории и генератор продаж |

## UI-53

### Отчёт кампании и аналитика продаж

P1 · Маркетинг · Сборка · В очереди

**Входы**  `/sales/marketing` · `/marketing/campaigns` · `/sales/analytics`

**После**  [UI-52](wave-4.md#ui-52) · [UI-45](wave-3.md#ui-45)

Проследить путь от очереди рассылки до заявки и сделки с явными границами данных.

- **Большой экран.** Общие период и источник, этапы отправки с причинами ошибок, раздельные клики и уникальные переходы, окно атрибуции. В продажах конверсия по стадиям и раскрытие до разрешённых сделок.
- **Телефон.** Вместо широкой воронки вертикальный список этапов. При переходе к деталям сохранить период и канал.
- **Проверка.** Сверить итог с раскрытыми строками. Повторный клик не увеличивает число уникальных людей. Неизвестный исход и отсутствие данных отличаются от нулевых продаж.

**Код**  [CampaignReport](../frontend/app/features/marketing/CampaignReport.vue) · [AttributionTable](../frontend/app/features/marketing/AttributionTable.vue)

**Связанные работы**  [F7.5](../plan/crm-func/phases/phase-07-commerce/F7.5.md) · [F7.7](../plan/crm-func/phases/phase-07-commerce/F7.7.md)

**Кадры**  [marketing-home](../Bitrix24/screens/marketing-home.webp) · [crm-list](../Bitrix24/screens/crm-list.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [commerce 52](../plan/crm-func/specs/coverage/actions-commerce.md#L52) | План | Очередь, доставка, ошибка, повтор и неопределённый исход |
| [commerce 53](../plan/crm-func/specs/coverage/actions-commerce.md#L53) | План частично | Отправка, доставка, подтверждённый переход, заявка и продажа |
| [commerce 54](../plan/crm-func/specs/coverage/actions-commerce.md#L54) | Рекомендация | Квоты, временное окно отправки и жалобы |
| [commerce 58](../plan/crm-func/specs/coverage/actions-commerce.md#L58) | План | Клики и уникальные перешедшие, окно атрибуции |

## UI-54

### Сайты, страницы и редактор блоков

P1 · Сайты · Сборка · В очереди

**Входы**  `/sites`

**После**  [UI-04](wave-0.md#ui-04) · [UI-05](wave-0.md#ui-05)

Заменить ручной ввод siteId и pageId выбором сайта и страницы с понятными названиями.

- **Большой экран.** Стартовый реестр с доменом, статусом и обложкой. В студии слева дерево страниц и библиотека, в центре предпросмотр, справа свойства выделения. Показать общие блоки, скрытие, отмену и повтор. ИИ оставить в границах матрицы.
- **Телефон.** Выделение блока открывает лист свойств. Порядок меняется командами. На малой ширине в приоритете просмотр, текст и навигация.
- **Проверка.** Создать копию страницы, поменять обложку, отменить и проверить оригинал. Для общего меню показать все затронутые страницы. Черновик визуально отличается от публикации.

**Код**  [SiteStudio](../frontend/app/features/sites/SiteStudio.vue) · [BlockEditor](../frontend/app/features/sites/BlockEditor.vue)

**Связанные работы**  [F8.1](../plan/crm-func/phases/phase-08-sites/F8.1.md)

**Кадры**  [sites-home](../Bitrix24/screens/sites-home.webp) · [sites-pages](../Bitrix24/screens/sites-pages.webp) · [sites-editor](../Bitrix24/screens/sites-editor.webp) · [sites-blocks](../Bitrix24/screens/sites-blocks.webp) · [sites-cover](../Bitrix24/screens/sites-cover.webp) · [sites-menu](../Bitrix24/screens/sites-menu.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [commerce 68](../plan/crm-func/specs/coverage/actions-commerce.md#L68) | План | Создать сайт, страницу, главную страницу и адрес |
| [commerce 69](../plan/crm-func/specs/coverage/actions-commerce.md#L69) | План | Добавить блок, изменить содержание, оформление, видимость и порядок |
| [commerce 70](../plan/crm-func/specs/coverage/actions-commerce.md#L70) | План | Копировать страницу/блок, общая область, скрыть и вернуть |
| [commerce 71](../plan/crm-func/specs/coverage/actions-commerce.md#L71) | Рекомендация | Undo/redo, шаблоны блоков и ограничения стороннего блока |
| [commerce 72](../plan/crm-func/specs/coverage/actions-commerce.md#L72) | План | Кнопка, ссылка, меню и действие посетителя |
| [commerce 76](../plan/crm-func/specs/coverage/actions-commerce.md#L76) | Отложить | Генерация сайта ИИ |

## UI-55

### Формы, выпуск сайта и откат

P1 · Сайты · Сборка · В очереди

**Входы**  `/sites`

**После**  [UI-54](wave-4.md#ui-54) · [UI-42](wave-3.md#ui-42)

Показать путь от поля формы до заявки, а также точный состав выпуска.

- **Большой экран.** Таблица полей с правилами видимости, обязательностью, назначением и обработкой дублей. Предпросмотр трёх размеров. Перед публикацией показать адрес, изменения, текущую и будущую версии. Отдельная история отката.
- **Телефон.** Проверить форму в реальной ширине, видеть ошибки без перекрытия клавиатурой. Подтверждение выпуска содержит домен.
- **Проверка.** Невалидная привязка подсвечивает поле. Повтор тестовой отправки не дублирует заявку. После отката видна прежняя версия, новый черновик сохранён.

**Код**  [FormMapping](../frontend/app/features/sites/FormMapping.vue) · [ReleasePanel](../frontend/app/features/sites/ReleasePanel.vue)

**Связанные работы**  [F8.2](../plan/crm-func/phases/phase-08-sites/F8.2.md) · [F8.5](../plan/crm-func/phases/phase-08-sites/F8.5.md)

**Кадры**  [sites-forms](../Bitrix24/screens/sites-forms.webp) · [sites-mobile](../Bitrix24/screens/sites-mobile.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [commerce 73](../plan/crm-func/specs/coverage/actions-commerce.md#L73) | План | Форма: поля, порядок, обязательность, условная видимость, согласие |
| [commerce 74](../plan/crm-func/specs/coverage/actions-commerce.md#L74) | План | Очередь ответственных и правила дублей |
| [commerce 75](../plan/crm-func/specs/coverage/actions-commerce.md#L75) | План | Предпросмотр, публикация, снятие, версия и откат |

## UI-56

### Настройка магазина и товарная витрина

P1 · Магазин · Сборка · В очереди

**Входы**  `/sites`

**После**  [UI-54](wave-4.md#ui-54) · [UI-47](wave-3.md#ui-47)

Выделить границу между интерфейсом администратора и страницами покупателя. Согласовать публичные адреса до подключения.

- **Большой экран.** В студии выбор каталога, категории, цены, видимости, способа доставки и оплаты. В предпросмотре посетителя каталог, фильтры, карточка товара с вариантами, наличием и фото без элементов CRM.
- **Телефон.** Фильтры выдвигаются, выбор варианта рядом с ценой, «В корзину» доступна в зоне большого пальца.
- **Проверка.** Скрытый товар отсутствует в публичной выборке и по прямой ссылке. Выбор варианта обновляет цену и наличие. Недоступные сочетания доставки и оплаты объяснены.

**Код**  [CatalogBlock](../frontend/app/features/sites/CatalogBlock.vue) · [StoreSettings](../frontend/app/features/commerce/StoreSettings.vue)

**Связанные работы**  [F8.3](../plan/crm-func/phases/phase-08-sites/F8.3.md)

**Кадры**  [stores-home](../Bitrix24/screens/stores-home.webp) · [stores-list](../Bitrix24/screens/stores-list.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [commerce 84](../plan/crm-func/specs/coverage/actions-commerce.md#L84) | План | Выбрать шаблон, страницы и режим ведения продаж |
| [commerce 85](../plan/crm-func/specs/coverage/actions-commerce.md#L85) | План | Выбрать каталог, категории, варианты, тип цены и видимость отсутствующего товара |
| [commerce 86](../plan/crm-func/specs/coverage/actions-commerce.md#L86) | План частично | Детальная страница, характеристики, сравнение товаров, SEO |
| [commerce 89](../plan/crm-func/specs/coverage/actions-commerce.md#L89) | План | Настроить ограничения доставки и платёжного способа |

## UI-57

### Корзина и оформление заказа

P1 · Магазин · Макет · В очереди

**Входы**  `/sites`

**После**  [UI-56](wave-4.md#ui-56) · [UI-50](wave-3.md#ui-50)

Спроектировать непрерывный путь покупателя от изменения количества до подтверждения условий.

- **Большой экран.** В корзине состав, варианты, количество и скидки. В оформлении контакты, получение, оплата и неизменно видимый итог с доставкой. Кабинет и повтор покупки учитывать как отложенные ветви.
- **Телефон.** Одна колонка с редактируемыми пройденными шагами, клавиатуры по типу данных и итог рядом с подтверждением.
- **Проверка.** В прототипе проверить недоступный вариант, истёкший купон, изменение стоимости и двойное касание. Новая сумма требует подтверждения. Нет внешней оплаты.

**Код**  [CartView](../frontend/app/features/sites/CartView.vue) · [StoreSettings](../frontend/app/features/commerce/StoreSettings.vue)

**Связанные работы**  [F8.3](../plan/crm-func/phases/phase-08-sites/F8.3.md)

**Кадры**  [stores-orders](../Bitrix24/screens/stores-orders.webp) · [stores-payments](../Bitrix24/screens/stores-payments.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [commerce 87](../plan/crm-func/specs/coverage/actions-commerce.md#L87) | План | Корзина: добавить, изменить количество, удалить, купон |
| [commerce 88](../plan/crm-func/specs/coverage/actions-commerce.md#L88) | План | Оформление: состав, плательщик, доставка/самовывоз, оплата, получатель и согласия |
| [commerce 92](../plan/crm-func/specs/coverage/actions-commerce.md#L92) | Отложить | Личный кабинет, история и повтор покупки |

## UI-58

### Заказы, платежи и возврат

P1 · Магазин · Сборка · В очереди

**Входы**  `/sales/orders` · `/sites`

**После**  [UI-57](wave-4.md#ui-57) · [UI-48](wave-3.md#ui-48)

Связать заказ со сделкой и различить состояние оплаты, резерва и исполнения.

- **Большой экран.** В реестре получатель, сумма, три статуса и дата. В деталях состав и лента платежей, сверка, доступная сумма возврата и связь со сделкой. Проверить устаревший переход /crm/deals/[id].
- **Телефон.** Вверху номер и итог, далее вкладки состава и операций. Частичный возврат подтверждается с указанием суммы и валюты.
- **Проверка.** Проверить частичную оплату, потерю ответа и возврат части суммы на имитаторе. Повтор сверки не создаёт вторую операцию. Из сделки можно вернуться к тому же заказу.

**Код**  [StoreOrders](../frontend/app/features/commerce/StoreOrders.vue) · [PaymentTimeline](../frontend/app/features/commerce/PaymentTimeline.vue)

**Связанные работы**  [F8.3](../plan/crm-func/phases/phase-08-sites/F8.3.md) · [F8.4](../plan/crm-func/phases/phase-08-sites/F8.4.md)

**Кадры**  [stores-orders](../Bitrix24/screens/stores-orders.webp) · [stores-payments](../Bitrix24/screens/stores-payments.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [commerce 90](../plan/crm-func/specs/coverage/actions-commerce.md#L90) | План | Подтверждение заказа, изменение цены и резерв |
| [commerce 91](../plan/crm-func/specs/coverage/actions-commerce.md#L91) | План | Оплатить, сверить результат, отгрузить, вернуть часть |
| [flex 18](../plan/crm-func/specs/coverage/actions-flex.md#L18) | План | Товары, остаток, кампании, публикация и заказ |

## UI-59

### Реестр договоров и очередь подписания

P1 · Подпись · Сборка · В очереди

**Входы**  `/sales/signature`

**После**  [UI-09](wave-1.md#ui-09) · [UI-43](wave-3.md#ui-43)

Развести демонстрационный конверт и реальные документы. Сделать видимыми ревизию, полномочия сторон и очередность.

- **Большой экран.** Реестр по стадии и сроку. Мастер выбора контрагента, файла, представителя и полей на документе. На проверке показать версию, порядок сторон и срок. В очереди выделить текущего участника и доступное действие.
- **Телефон.** Разнести чтение документа и подтверждение. Перед действием повторить имя стороны, файл и версию.
- **Проверка.** Тестовые участники явно помечены. Вторая сторона не может опередить первую. Проверить отказ, истечение, повтор доставки и смену файла. Изменённая версия требует новой проверки.

**Код**  [ContractWizard](../frontend/app/features/signing/ContractWizard.vue) · [SigningQueue](../frontend/app/features/signing/SigningQueue.vue)

**Связанные работы**  [F9.2](../plan/crm-func/phases/phase-09-signing/F9.2.md) · [F9.6](../plan/crm-func/phases/phase-09-signing/F9.6.md)

**Кадры**  [signature-home](../Bitrix24/screens/signature-home.webp) · [signature-start](../Bitrix24/screens/signature-start.webp) · [signature-new](../Bitrix24/screens/signature-new.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [signing 28](../plan/crm-func/specs/coverage/actions-signing.md#L28) | План | Реестр стадий, фильтры активных/закрытых, поиск и сохранённый вид |
| [signing 29](../plan/crm-func/specs/coverage/actions-signing.md#L29) | План | Настроить поля быстрого создания и карточки, перемещение между колонками |
| [signing 30](../plan/crm-func/specs/coverage/actions-signing.md#L30) | План | Контрагенты: создать, найти, изменить, выбрать из CRM |
| [signing 31](../plan/crm-func/specs/coverage/actions-signing.md#L31) | План | Выбрать файл, ревизию, представителей и юридическое лицо |
| [signing 32](../plan/crm-func/specs/coverage/actions-signing.md#L32) | Рекомендация | Поля документа, расположение подписей, текст, даты и номер |
| [signing 33](../plan/crm-func/specs/coverage/actions-signing.md#L33) | План | Сначала представитель компании, затем контрагент, код и подтверждение |
| [signing 34](../plan/crm-func/specs/coverage/actions-signing.md#L34) | План | Отказ, истечение, повторная доставка и новый экземпляр |

## UI-60

### Сейф, ревизии и настройки реестра

P1 · Подпись · Сборка · В очереди

**Входы**  `/work/vault` · `/sales/signature`

**После**  [UI-59](wave-4.md#ui-59)

Обеспечить проверяемый переход к итоговому экземпляру, включая ссылку /files/signing/safe.

- **Большой экран.** Фильтры по стороне, типу, сроку и статусу. В панели конкретной ревизии показать файл, подтверждающие материалы и историю. Отдельно вынести правила нумерации и видимости для администратора.
- **Телефон.** На первом экране имя и статус проверки. Сведения о ревизии и квитанции раскрываются по запросу.
- **Проверка.** Ссылка из очереди открывает нужный экземпляр в /work/vault. Без подтверждающих данных не показывать «Проверено». Сотрудник без прав не видит чужих записей и настроек.

**Код**  [VaultScreen](../frontend/app/features/signing/VaultScreen.vue) · [RevisionSheet](../frontend/app/features/signing/RevisionSheet.vue) · [RegisterSettings](../frontend/app/features/signing/RegisterSettings.vue)

**Связанные работы**  [F9.1](../plan/crm-func/phases/phase-09-signing/F9.1.md) · [F9.5](../plan/crm-func/phases/phase-09-signing/F9.5.md) · [F9.6](../plan/crm-func/phases/phase-09-signing/F9.6.md)

**Кадры**  [signature-safe](../Bitrix24/screens/signature-safe.webp) · [kedo-vault](../Bitrix24/screens/kedo-vault.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [signing 35](../plan/crm-func/specs/coverage/actions-signing.md#L35) | План | Итог, сертификат/квитанция и проверка целостности |
| [signing 36](../plan/crm-func/specs/coverage/actions-signing.md#L36) | План | Личный сейф и поиск результата |
| [signing 37](../plan/crm-func/specs/coverage/actions-signing.md#L37) | План частично | Ручная стадия и автоматизация |
| [signing 38](../plan/crm-func/specs/coverage/actions-signing.md#L38) | План | Ссылка при возврате документа в черновик |

## UI-61

### Кадровые процессы и личные документы

P1 · Кадры · Сборка · В очереди

**Входы**  `/work/personnel`

**После**  [UI-60](wave-4.md#ui-60) · [UI-37](wave-2.md#ui-37)

Развести работу кадровика с группой и личное действие сотрудника по конкретному экземпляру.

- **Большой экран.** Разделы «Мне», «Процессы», «Архив» по правам. В мастере организация, шаблон, роли, сотрудники, срок и сводка. В группе показать прогресс по людям. В личном режиме дать чтение, заявление, решение и доступ к результату.
- **Телефон.** Сначала личная очередь по сроку. Для каждой операции показать, относится ли она к одному экземпляру или группе.
- **Проверка.** Проверить частичное подписание, перенос срока, отмену оставшихся и историю завершённых. Сотрудник не видит соседние экземпляры. Отмена процесса не удаляет полученные результаты.

**Код**  [PersonnelInbox](../frontend/app/features/personnel/PersonnelInbox.vue) · [PersonnelWizard](../frontend/app/features/personnel/PersonnelWizard.vue)

**Связанные работы**  [F9.3](../plan/crm-func/phases/phase-09-signing/F9.3.md)

**Кадры**  [kedo-home](../Bitrix24/screens/kedo-home.webp) · [kedo-rights](../Bitrix24/screens/kedo-rights.webp) · [kedo-scopes](../Bitrix24/screens/kedo-scopes.webp) · [kedo-vault](../Bitrix24/screens/kedo-vault.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [signing 46](../plan/crm-func/specs/coverage/actions-signing.md#L46) | План | Подготовить процесс от компании: тип, шаблон, организация и получатели |
| [signing 47](../plan/crm-func/specs/coverage/actions-signing.md#L47) | План | Согласующие и заполняющий, порядок и пакетная обработка |
| [signing 48](../plan/crm-func/specs/coverage/actions-signing.md#L48) | План | Представитель выбирает часть сотрудников, подписывает и продолжает позже |
| [signing 49](../plan/crm-func/specs/coverage/actions-signing.md#L49) | План | Сотрудник проверяет личный экземпляр, подписывает или отказывает |
| [signing 50](../plan/crm-func/specs/coverage/actions-signing.md#L50) | План | Заявление от сотрудника: выбрать компанию, заполнить, просмотреть, отложить, отменить |
| [signing 51](../plan/crm-func/specs/coverage/actions-signing.md#L51) | План | Срок процесса, изменение дедлайна и истечение |
| [signing 52](../plan/crm-func/specs/coverage/actions-signing.md#L52) | План | Отмена вручную и остановка очереди |
| [signing 53](../plan/crm-func/specs/coverage/actions-signing.md#L53) | Рекомендация | Аннулирование после результата |
| [signing 54](../plan/crm-func/specs/coverage/actions-signing.md#L54) | Отложить | Обсуждение ожидающих, подписавших и отказавших |
| [signing 55](../plan/crm-func/specs/coverage/actions-signing.md#L55) | Отложить | Роботы, триггеры и интеграция 1С |
| [signing 56](../plan/crm-func/specs/coverage/actions-signing.md#L56) | План | Личный архив, сейф, фильтры, печать, архивная выгрузка |

## UI-62

### Провайдер и Госключ на имитаторе

P1 · Кадры · Макет · В очереди

**Входы**  `/work/personnel`

**После**  [UI-61](wave-4.md#ui-61)

Объяснить переход во внешнее приложение и неопределённое состояние ответа без реального подписания.

- **Большой экран.** В настройках показать организацию, провайдера и готовность. На шаге перехода явно обозначить имитатор, документ и отдельные сроки процесса и операции. После возврата предложить сверку и показать историю попыток.
- **Телефон.** Проверить переключение приложений, возврат после сворачивания, истечение окна и повтор входа в процесс.
- **Проверка.** Потерянный ответ остаётся ожидающим до сверки. Смена провайдера не переназначает старый экземпляр. Макет не запрашивает реальные подписи и не выдаёт юридический результат.

**Код**  [ProviderSettings](../frontend/app/features/personnel/ProviderSettings.vue)

**Связанные работы**  [F9.4](../plan/crm-func/phases/phase-09-signing/F9.4.md)

**Кадры**  [kedo-integration](../Bitrix24/screens/kedo-integration.webp) · [goskey-gate](../Bitrix24/screens/goskey-gate.webp)

| Сценарий | Объём | Что проверить |
|---|---|---|
| [signing 64](../plan/crm-func/specs/coverage/actions-signing.md#L64) | План | Выбрать организацию, провайдера, версию и представителя |
| [signing 65](../plan/crm-func/specs/coverage/actions-signing.md#L65) | План | Подготовить документ и персональные поля |
| [signing 66](../plan/crm-func/specs/coverage/actions-signing.md#L66) | План | Представитель: сертификат, доверенность и пакетный шаг |
| [signing 67](../plan/crm-func/specs/coverage/actions-signing.md#L67) | План | Сотрудник открывает приложение, читает, подписывает или отказывает |
| [signing 68](../plan/crm-func/specs/coverage/actions-signing.md#L68) | План | Срок процесса и независимое окно приложения |
| [signing 69](../plan/crm-func/specs/coverage/actions-signing.md#L69) | План | Старый провайдер и шаблон, уже начатый документ |
| [signing 70](../plan/crm-func/specs/coverage/actions-signing.md#L70) | План | Потеря ответа, повтор сверки, отмена и конфликт терминальных статусов |
| [flex 19](../plan/crm-func/specs/coverage/actions-flex.md#L19) | План | Сейф, контрагент, кадровый экземпляр, внешний провайдер |
