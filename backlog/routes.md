# Навигатор по страницам

[Порядок работ](README.md) · [Все задачи](#задачи)

Файлы страниц — 25 · адреса серверного меню — 22 · адреса тестового меню — 41. С учётом пересечений в реестре 59 путей и шаблонов. Ниже добавлены также отдельные состояния интерфейса.

«Меню» отражает исходный код конфигурации. Доступ конкретному сотруднику зависит от компании и прав. Прочерк в колонке страницы означает отсутствие отдельного файла для точного адреса. Такой адрес может обслуживать общий маршрут или вложенный экран.

| Путь или состояние | Страница Nuxt | Меню | Задачи |
|---|---|---|---|
| `/` | [index.vue](../frontend/app/pages/index.vue) | — | [UI-01](wave-0.md#ui-01) · [UI-33](wave-2.md#ui-33) |
| `/[...section]` | [[...section].vue](../frontend/app/pages/[...section].vue) | — | [UI-01](wave-0.md#ui-01) · [UI-06](wave-0.md#ui-06) |
| `/admin/access` | [access.vue](../frontend/app/pages/admin/access.vue) | Сервер + Тест | [UI-37](wave-2.md#ui-37) · [UI-38](wave-2.md#ui-38) |
| `/admin/audit` | — | Тест | [UI-63](wave-5.md#ui-63) |
| `/admin/billing` | — | Тест | [UI-41](wave-2.md#ui-41) |
| `/admin/integrations` | — | Тест | [UI-64](wave-5.md#ui-64) |
| `/admin/organization` | [organization.vue](../frontend/app/pages/admin/organization.vue) | Сервер + Тест | [UI-36](wave-2.md#ui-36) · [UI-37](wave-2.md#ui-37) |
| `/admin/settings` | — | Сервер + Тест | [UI-63](wave-5.md#ui-63) |
| `/apps/catalog` | — | Тест | [UI-64](wave-5.md#ui-64) |
| `/apps/connected` | — | Тест | [UI-64](wave-5.md#ui-64) |
| `/assistant/actions` | — | Тест | [UI-66](wave-5.md#ui-66) |
| `/assistant/dialogs` | — | Тест | [UI-66](wave-5.md#ui-66) |
| `/assistant/knowledge` | — | Тест | [UI-66](wave-5.md#ui-66) |
| `/bi/dashboards` | — | Сервер + Тест | [UI-65](wave-5.md#ui-65) |
| `/bi/datasets` | — | Сервер + Тест | [UI-65](wave-5.md#ui-65) |
| `/doc/[id]` | [[id].vue](../frontend/app/pages/doc/[id].vue) | — | [UI-20](wave-2.md#ui-20) · [UI-21](wave-2.md#ui-21) · [UI-70](wave-2.md#ui-70) |
| `/drive/boards` | [boards.vue](../frontend/app/pages/drive/boards.vue) | — | [UI-22](wave-2.md#ui-22) · [UI-23](wave-2.md#ui-23) |
| `/drive/documents` | [documents.vue](../frontend/app/pages/drive/documents.vue) | — | [UI-19](wave-2.md#ui-19) |
| `/drive/files` | [files.vue](../frontend/app/pages/drive/files.vue) | Сервер + Тест | [UI-07](wave-1.md#ui-07) · [UI-08](wave-1.md#ui-08) · [UI-09](wave-1.md#ui-09) |
| `/drive/files?document=` | — | — | [UI-20](wave-2.md#ui-20) · [UI-21](wave-2.md#ui-21) · [UI-70](wave-2.md#ui-70) |
| `/feed/ack` | — | Сервер + Тест | [UI-30](wave-2.md#ui-30) |
| `/feed/all` | — | Сервер + Тест | [UI-06](wave-0.md#ui-06) · [UI-29](wave-2.md#ui-29) |
| `/feed/groups` | — | Сервер + Тест | [UI-29](wave-2.md#ui-29) |
| `/login` | [login.vue](../frontend/app/pages/login.vue) | — | [UI-33](wave-2.md#ui-33) |
| `/marketing/campaigns` | — | Тест | [UI-52](wave-4.md#ui-52) · [UI-53](wave-4.md#ui-53) |
| `/marketing/segments` | — | Тест | [UI-51](wave-4.md#ui-51) |
| `/messenger/[...slug]` | [[...slug].vue](../frontend/app/pages/messenger/[...slug].vue) | — | [UI-24](wave-2.md#ui-24) |
| `/messenger/chats` | — | Сервер + Тест | [UI-24](wave-2.md#ui-24) · [UI-25](wave-2.md#ui-25) · [UI-26](wave-2.md#ui-26) |
| `/messenger/tasks` | — | Сервер + Тест | [UI-24](wave-2.md#ui-24) · [UI-25](wave-2.md#ui-25) |
| `/my-day/approvals` | — | Сервер + Тест | [UI-40](wave-2.md#ui-40) |
| `/my-day/inbox` | — | Сервер + Тест | [UI-40](wave-2.md#ui-40) |
| `/my-day/today` | — | Сервер + Тест | [UI-39](wave-2.md#ui-39) |
| `/register` | [register.vue](../frontend/app/pages/register.vue) | — | [UI-34](wave-2.md#ui-34) |
| `/sales` | [index.vue](../frontend/app/pages/sales/index.vue) | — | [UI-42](wave-3.md#ui-42) · [UI-43](wave-3.md#ui-43) · [UI-44](wave-3.md#ui-44) · [UI-45](wave-3.md#ui-45) · [UI-46](wave-3.md#ui-46) |
| `/sales/analytics` | — | Сервер + Тест | [UI-53](wave-4.md#ui-53) |
| `/sales/catalog` | [catalog.vue](../frontend/app/pages/sales/catalog.vue) | Тест | [UI-47](wave-3.md#ui-47) · [UI-48](wave-3.md#ui-48) |
| `/sales/clients` | — | Сервер + Тест | [UI-43](wave-3.md#ui-43) |
| `/sales/clients/companies` | — | Сервер + Тест | [UI-43](wave-3.md#ui-43) |
| `/sales/deals` | — | Сервер + Тест | [UI-06](wave-0.md#ui-06) · [UI-44](wave-3.md#ui-44) · [UI-45](wave-3.md#ui-45) · [UI-48](wave-3.md#ui-48) |
| `/sales/deals/list` | — | Сервер + Тест | [UI-06](wave-0.md#ui-06) · [UI-44](wave-3.md#ui-44) · [UI-45](wave-3.md#ui-45) |
| `/sales/inquiries` | — | Сервер + Тест | [UI-42](wave-3.md#ui-42) |
| `/sales/inventory` | [inventory.vue](../frontend/app/pages/sales/inventory.vue) | — | [UI-49](wave-3.md#ui-49) · [UI-50](wave-3.md#ui-50) |
| `/sales/marketing` | [marketing.vue](../frontend/app/pages/sales/marketing.vue) | — | [UI-51](wave-4.md#ui-51) · [UI-52](wave-4.md#ui-52) · [UI-53](wave-4.md#ui-53) |
| `/sales/orders` | — | Тест | [UI-50](wave-3.md#ui-50) · [UI-58](wave-4.md#ui-58) |
| `/sales/quotes` | — | Тест | [UI-48](wave-3.md#ui-48) |
| `/sales/settings` | — | Тест | [UI-46](wave-3.md#ui-46) |
| `/sales/signature` | [signature.vue](../frontend/app/pages/sales/signature.vue) | — | [UI-59](wave-4.md#ui-59) · [UI-60](wave-4.md#ui-60) |
| `/sales?tab=conversations` | — | — | [UI-42](wave-3.md#ui-42) |
| `/sales?tab=leads` | — | — | [UI-42](wave-3.md#ui-42) |
| `/sales?tab=requests` | — | — | [UI-42](wave-3.md#ui-42) |
| `/sites` | [index.vue](../frontend/app/pages/sites/index.vue) | — | [UI-54](wave-4.md#ui-54) · [UI-55](wave-4.md#ui-55) · [UI-56](wave-4.md#ui-56) · [UI-57](wave-4.md#ui-57) · [UI-58](wave-4.md#ui-58) |
| `/storefront` | [storefront.vue](../frontend/app/pages/storefront.vue) | — | [UI-41](wave-2.md#ui-41) |
| `/verify-email` | [verify-email.vue](../frontend/app/pages/verify-email.vue) | — | [UI-34](wave-2.md#ui-34) |
| `/work/automation` | — | Тест | [UI-68](wave-5.md#ui-68) |
| `/work/boards` | — | Тест | [UI-17](wave-2.md#ui-17) |
| `/work/calendar` | [calendar.vue](../frontend/app/pages/work/calendar.vue) | Тест | [UI-31](wave-2.md#ui-31) · [UI-32](wave-2.md#ui-32) |
| `/work/feed` | [feed.vue](../frontend/app/pages/work/feed.vue) | — | [UI-29](wave-2.md#ui-29) · [UI-30](wave-2.md#ui-30) |
| `/work/personnel` | [personnel.vue](../frontend/app/pages/work/personnel.vue) | — | [UI-61](wave-4.md#ui-61) · [UI-62](wave-4.md#ui-62) |
| `/work/processes` | — | Тест | [UI-68](wave-5.md#ui-68) |
| `/work/projects` | [projects.vue](../frontend/app/pages/work/projects.vue) | Сервер + Тест | [UI-10](wave-1.md#ui-10) · [UI-11](wave-1.md#ui-11) · [UI-12](wave-1.md#ui-12) · [UI-13](wave-1.md#ui-13) |
| `/work/tasks` | [tasks.vue](../frontend/app/pages/work/tasks.vue) | Сервер + Тест | [UI-14](wave-1.md#ui-14) · [UI-15](wave-1.md#ui-15) · [UI-16](wave-1.md#ui-16) · [UI-17](wave-2.md#ui-17) · [UI-18](wave-2.md#ui-18) |
| `/work/time` | — | Тест | [UI-67](wave-5.md#ui-67) |
| `/work/vault` | [vault.vue](../frontend/app/pages/work/vault.vue) | — | [UI-60](wave-4.md#ui-60) |
| `?notifications=1` | — | — | [UI-27](wave-2.md#ui-27) · [UI-28](wave-2.md#ui-28) |

## Задачи

| Код | Волна | Приоритет | Результат | После |
|---|---|---|---|---|
| [UI-01](wave-0.md#ui-01) | 0 | P0 | Карта входов и снимки до изменений | Старт |
| [UI-02](wave-0.md#ui-02) | 0 | P0 | Themeply и Naive UI во всех четырёх сочетаниях | [UI-01](wave-0.md#ui-01) |
| [UI-03](wave-0.md#ui-03) | 0 | P0 | Каркас, шапка и два уровня навигации | [UI-02](wave-0.md#ui-02) |
| [UI-04](wave-0.md#ui-04) | 0 | P0 | Единые списки, выбор и состояния | [UI-02](wave-0.md#ui-02) |
| [UI-05](wave-0.md#ui-05) | 0 | P0 | Карточки поверх списка и черновики | [UI-03](wave-0.md#ui-03) |
| [UI-06](wave-0.md#ui-06) | 0 | P0 | Адреса меню и незавершённые разделы | [UI-03](wave-0.md#ui-03) · [UI-04](wave-0.md#ui-04) |
| [UI-07](wave-1.md#ui-07) | 1 | P0 | Диск как эталон рабочего списка | [UI-04](wave-0.md#ui-04) · [UI-06](wave-0.md#ui-06) |
| [UI-08](wave-1.md#ui-08) | 1 | P0 | Создание, загрузка, перенос и выбор вложения | [UI-07](wave-1.md#ui-07) · [UI-05](wave-0.md#ui-05) |
| [UI-09](wave-1.md#ui-09) | 1 | P0 | Сведения, доступ и история файла | [UI-07](wave-1.md#ui-07) · [UI-05](wave-0.md#ui-05) |
| [UI-10](wave-1.md#ui-10) | 1 | P0 | Проекты. Реестр и быстрый вход | [UI-04](wave-0.md#ui-04) · [UI-06](wave-0.md#ui-06) |
| [UI-11](wave-1.md#ui-11) | 1 | P0 | Мастер нового проекта | [UI-10](wave-1.md#ui-10) · [UI-05](wave-0.md#ui-05) |
| [UI-12](wave-1.md#ui-12) | 1 | P0 | Обзор проекта и переходы | [UI-10](wave-1.md#ui-10) · [UI-05](wave-0.md#ui-05) · [UI-07](wave-1.md#ui-07) |
| [UI-13](wave-1.md#ui-13) | 1 | P0 | Участники, ограничения и восстановление проекта | [UI-11](wave-1.md#ui-11) · [UI-12](wave-1.md#ui-12) |
| [UI-14](wave-1.md#ui-14) | 1 | P0 | Мои задачи и задачи проекта | [UI-12](wave-1.md#ui-12) · [UI-04](wave-0.md#ui-04) |
| [UI-15](wave-1.md#ui-15) | 1 | P0 | Создание и карточка задачи | [UI-14](wave-1.md#ui-14) · [UI-08](wave-1.md#ui-08) |
| [UI-16](wave-1.md#ui-16) | 1 | P0 | Исполнение, результат и контроль | [UI-15](wave-1.md#ui-15) |
| [UI-17](wave-2.md#ui-17) | 2 | P1 | Сроки и канбан | [UI-14](wave-1.md#ui-14) |
| [UI-18](wave-2.md#ui-18) | 2 | P1 | Гант и последствия переноса | [UI-14](wave-1.md#ui-14) |
| [UI-19](wave-2.md#ui-19) | 2 | P1 | Недавние документы | [UI-07](wave-1.md#ui-07) |
| [UI-20](wave-2.md#ui-20) | 2 | P1 | Редактор в панели и отдельном окне | [UI-19](wave-2.md#ui-19) · [UI-09](wave-1.md#ui-09) |
| [UI-21](wave-2.md#ui-21) | 2 | P1 | Совместная работа и рецензирование | [UI-20](wave-2.md#ui-20) |
| [UI-70](wave-2.md#ui-70) | 2 | P1 | Редактор Vaulter по образцу Google Документов, комментарии на полях и Vaulter AI | [UI-20](wave-2.md#ui-20) · [UI-21](wave-2.md#ui-21) |
| [UI-22](wave-2.md#ui-22) | 2 | P1 | Галерея досок и создание | [UI-19](wave-2.md#ui-19) |
| [UI-23](wave-2.md#ui-23) | 2 | P1 | Холст, связи и версии | [UI-22](wave-2.md#ui-22) · [UI-09](wave-1.md#ui-09) |
| [UI-24](wave-2.md#ui-24) | 2 | P1 | Диалоги, поиск и непрочитанные | [UI-03](wave-0.md#ui-03) · [UI-05](wave-0.md#ui-05) |
| [UI-25](wave-2.md#ui-25) | 2 | P1 | Сообщение, вложения и поручение | [UI-24](wave-2.md#ui-24) · [UI-15](wave-1.md#ui-15) |
| [UI-26](wave-2.md#ui-26) | 2 | P1 | Создание чата и управление участниками | [UI-24](wave-2.md#ui-24) |
| [UI-27](wave-2.md#ui-27) | 2 | P1 | Центр уведомлений | [UI-05](wave-0.md#ui-05) · [UI-06](wave-0.md#ui-06) |
| [UI-28](wave-2.md#ui-28) | 2 | P1 | Каналы и режим тишины | [UI-27](wave-2.md#ui-27) |
| [UI-29](wave-2.md#ui-29) | 2 | P1 | Лента компании и групп | [UI-06](wave-0.md#ui-06) · [UI-08](wave-1.md#ui-08) |
| [UI-30](wave-2.md#ui-30) | 2 | P1 | Опрос, ознакомление и событие | [UI-29](wave-2.md#ui-29) · [UI-32](wave-2.md#ui-32) |
| [UI-31](wave-2.md#ui-31) | 2 | P1 | Единый календарь | [UI-14](wave-1.md#ui-14) |
| [UI-32](wave-2.md#ui-32) | 2 | P1 | Встреча, занятость и напоминания | [UI-31](wave-2.md#ui-31) · [UI-05](wave-0.md#ui-05) |
| [UI-33](wave-2.md#ui-33) | 2 | P0 | Вход, восстановление и выбор пространства | [UI-02](wave-0.md#ui-02) · [UI-06](wave-0.md#ui-06) |
| [UI-34](wave-2.md#ui-34) | 2 | P0 | Регистрация и подтверждение почты | [UI-33](wave-2.md#ui-33) |
| [UI-35](wave-2.md#ui-35) | 2 | P0 | Поиск, смена компании и страницы ошибок | [UI-33](wave-2.md#ui-33) · [UI-05](wave-0.md#ui-05) |
| [UI-36](wave-2.md#ui-36) | 2 | P1 | Структура компании и команды | [UI-05](wave-0.md#ui-05) · [UI-06](wave-0.md#ui-06) |
| [UI-37](wave-2.md#ui-37) | 2 | P1 | Сотрудники, приглашение и выход | [UI-36](wave-2.md#ui-36) |
| [UI-38](wave-2.md#ui-38) | 2 | P1 | Матрица прав и объяснение доступа | [UI-36](wave-2.md#ui-36) |
| [UI-39](wave-2.md#ui-39) | 2 | P1 | Сегодня | [UI-14](wave-1.md#ui-14) · [UI-31](wave-2.md#ui-31) · [UI-27](wave-2.md#ui-27) |
| [UI-40](wave-2.md#ui-40) | 2 | P1 | Входящие и согласования | [UI-39](wave-2.md#ui-39) |
| [UI-41](wave-2.md#ui-41) | 2 | P1 | Тарифы FlexCRM и заказы компании | [UI-33](wave-2.md#ui-33) · [UI-04](wave-0.md#ui-04) |
| [UI-42](wave-3.md#ui-42) | 3 | P1 | Обращения, диалоги и лиды | [UI-06](wave-0.md#ui-06) · [UI-24](wave-2.md#ui-24) |
| [UI-43](wave-3.md#ui-43) | 3 | P1 | Контакты, компании и дубли | [UI-42](wave-3.md#ui-42) |
| [UI-44](wave-3.md#ui-44) | 3 | P1 | Воронка и список сделок | [UI-17](wave-2.md#ui-17) · [UI-42](wave-3.md#ui-42) |
| [UI-45](wave-3.md#ui-45) | 3 | P1 | Карточка сделки и следующее дело | [UI-43](wave-3.md#ui-43) · [UI-44](wave-3.md#ui-44) · [UI-15](wave-1.md#ui-15) |
| [UI-46](wave-3.md#ui-46) | 3 | P1 | Настройка воронки и представлений | [UI-44](wave-3.md#ui-44) |
| [UI-47](wave-3.md#ui-47) | 3 | P1 | Каталог товаров, услуг и вариантов | [UI-04](wave-0.md#ui-04) · [UI-06](wave-0.md#ui-06) |
| [UI-48](wave-3.md#ui-48) | 3 | P1 | Предложения из сделки | [UI-45](wave-3.md#ui-45) · [UI-47](wave-3.md#ui-47) |
| [UI-49](wave-3.md#ui-49) | 3 | P1 | Складские документы и движения | [UI-47](wave-3.md#ui-47) |
| [UI-50](wave-3.md#ui-50) | 3 | P1 | Резервы, отгрузка и инвентаризация | [UI-49](wave-3.md#ui-49) · [UI-48](wave-3.md#ui-48) |
| [UI-51](wave-4.md#ui-51) | 4 | P1 | Сегменты и согласия | [UI-43](wave-3.md#ui-43) |
| [UI-52](wave-4.md#ui-52) | 4 | P1 | Кампания и редактор письма | [UI-51](wave-4.md#ui-51) |
| [UI-53](wave-4.md#ui-53) | 4 | P1 | Отчёт кампании и аналитика продаж | [UI-52](wave-4.md#ui-52) · [UI-45](wave-3.md#ui-45) |
| [UI-54](wave-4.md#ui-54) | 4 | P1 | Сайты, страницы и редактор блоков | [UI-04](wave-0.md#ui-04) · [UI-05](wave-0.md#ui-05) |
| [UI-55](wave-4.md#ui-55) | 4 | P1 | Формы, выпуск сайта и откат | [UI-54](wave-4.md#ui-54) · [UI-42](wave-3.md#ui-42) |
| [UI-56](wave-4.md#ui-56) | 4 | P1 | Настройка магазина и товарная витрина | [UI-54](wave-4.md#ui-54) · [UI-47](wave-3.md#ui-47) |
| [UI-57](wave-4.md#ui-57) | 4 | P1 | Корзина и оформление заказа | [UI-56](wave-4.md#ui-56) · [UI-50](wave-3.md#ui-50) |
| [UI-58](wave-4.md#ui-58) | 4 | P1 | Заказы, платежи и возврат | [UI-57](wave-4.md#ui-57) · [UI-48](wave-3.md#ui-48) |
| [UI-59](wave-4.md#ui-59) | 4 | P1 | Реестр договоров и очередь подписания | [UI-09](wave-1.md#ui-09) · [UI-43](wave-3.md#ui-43) |
| [UI-60](wave-4.md#ui-60) | 4 | P1 | Сейф, ревизии и настройки реестра | [UI-59](wave-4.md#ui-59) |
| [UI-61](wave-4.md#ui-61) | 4 | P1 | Кадровые процессы и личные документы | [UI-60](wave-4.md#ui-60) · [UI-37](wave-2.md#ui-37) |
| [UI-62](wave-4.md#ui-62) | 4 | P1 | Провайдер и Госключ на имитаторе | [UI-61](wave-4.md#ui-61) |
| [UI-63](wave-5.md#ui-63) | 5 | P2 | Настройки компании и журнал изменений | [UI-38](wave-2.md#ui-38) · [UI-35](wave-2.md#ui-35) |
| [UI-64](wave-5.md#ui-64) | 5 | P2 | Приложения и интеграции | [UI-63](wave-5.md#ui-63) |
| [UI-65](wave-5.md#ui-65) | 5 | P2 | Дашборды и наборы данных | [UI-53](wave-4.md#ui-53) · [UI-38](wave-2.md#ui-38) |
| [UI-66](wave-5.md#ui-66) | 5 | P2 | Диалоги помощника, знания и действия | [UI-21](wave-2.md#ui-21) · [UI-35](wave-2.md#ui-35) |
| [UI-67](wave-5.md#ui-67) | 5 | P2 | Учёт времени | [UI-16](wave-1.md#ui-16) · [UI-31](wave-2.md#ui-31) |
| [UI-68](wave-5.md#ui-68) | 5 | P2 | Процессы и автоматизация | [UI-40](wave-2.md#ui-40) · [UI-46](wave-3.md#ui-46) |
| [UI-69](wave-6.md#ui-69) | 6 | P0 | Сквозная приёмка и регрессия | [UI-70](wave-2.md#ui-70) · [UI-13](wave-1.md#ui-13) · [UI-16](wave-1.md#ui-16) · [UI-18](wave-2.md#ui-18) · [UI-23](wave-2.md#ui-23) · [UI-25](wave-2.md#ui-25) · [UI-26](wave-2.md#ui-26) · [UI-28](wave-2.md#ui-28) · [UI-30](wave-2.md#ui-30) · [UI-34](wave-2.md#ui-34) · [UI-41](wave-2.md#ui-41) · [UI-50](wave-3.md#ui-50) · [UI-55](wave-4.md#ui-55) · [UI-58](wave-4.md#ui-58) · [UI-62](wave-4.md#ui-62) · [UI-64](wave-5.md#ui-64) · [UI-65](wave-5.md#ui-65) · [UI-66](wave-5.md#ui-66) · [UI-67](wave-5.md#ui-67) · [UI-68](wave-5.md#ui-68) |
