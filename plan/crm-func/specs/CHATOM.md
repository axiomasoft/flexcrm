# Chatom для всех чатов

[Доработка пакета](../phases/phase-01-foundation/F1.5.md) · [Интеграция](../phases/phase-02-collaboration/F2.1.md) · [Пример вызова](../examples/packages/ChatomConversation.vue) · [Фиксация выпуска](ECOSYSTEM.md#поставка)

Основание — pin `c44012aca009ff7dfcdedf52fa3424204dcfba71`, проверенный Git tree `7030ea7b8e592f2dafb6ca8b63fbefac2afe3d2d` и опубликованная `main` `569323ba78e75b9a2b89dfab624d830659fa6c5b`. В обеих ревизиях `ChannelView.vue` и `MessageInput.vue` имеют одинаковую поверхность. Сверка дерева и исходников описана в [матрице пакетов](packages/AUDIT.md).

## Подключение имеющегося API

| Потребность | Публичный API Chatom и его источник | Роль FlexCRM |
|---|---|---|
| Авторизованный клиент | Из `@axiomasoft/chatom` экспортируются `createChatomClient({ baseUrl, fetch, auth, … })`, `createChatomChat({ client, transport, userId, tenant, … })`. Vue `ChatProvider` получает prop `chat: ChatomChat` | Завести один клиент на подтверждённый контекст. Сбросить клиент, выдачу, курсоры, подписки и отложенные ответы при смене контекста |
| Чат на целой странице и в панели | `ChannelList`, `ChannelView` с `channelId`, `nameFor`, `avatarFor`, `resolveMention`. Слоты `header({ channel, title })`, `message({ message, own, grouped, retry })`, `typing({ channelId })`, `input({ channelId, onTyping })`. Штатный вид включает `MessageList`, `MessageItem`, `MessageInput` | Владелец предмета разрешает канал, Actions и навигацию. Для канала только для чтения передать пустой `input` и скрыть изменяющие команды в доступном переопределении ряда. Сервер повторно проверяет права |
| История и отправка | `useChannel`, `useMessages`, `useSendMessage`, `useReadReceipts`, `usePresence`, `useReactions`, `useMessageActions`. `ChannelHandle.send(input)` возвращает `{ clientMessageId, localId, result }`, `retry(localId)` повторяет исходный сериализованный запрос. `SendMessageInput.client_message_id` можно задать до вызова | Сохранить обязательность подтверждённого ключа операции и согласовать курсоры, отказ, потерю ответа и серверные события. Сохранять якорь на уровне маршрута |
| Вложение | `@axiomasoft/chatom-attachments/vue` экспортирует `attachments()`, `MessageAttachments`, `useAttachments`. `createChatom({ plugins })` или `registerNodeRenderer(slug, component, { replace: true })` позволяют подключить `chatom.attachments.input` и `chatom.attachments.files`. Стандартный composer row принимает `channelId`, отправляет `change({ attachments, uploading })` и открывает `clear()` | Своя строка выбора подставляет узлы Vaulter через реестр, пользуется его API загрузки и связывает подтверждённую неизменяемую ревизию с сообщением. Повторно проверять доступ на обеих границах. Не передавать приватный URL как постоянный идентификатор |
| Оформление | `@axiomasoft/chatom/vue/style.css`, `@axiomasoft/chatom/vue/theme.css`, слой `chatom.overrides`, набор `--chatom-*`, `data-chatom-theme="dark"` | В корне экземпляра `.chatom` сопоставить `--chatom-color-surface`, `--chatom-color-text`, `--chatom-color-text-muted`, `--chatom-color-primary`, `--chatom-color-focus-ring`, `--chatom-color-border` и `--chatom-bubble-own-bg/text` с семантическими токенами Themeply. Вложение CSS в компонент и темизация порталов проверяются в приложении |

Одно правило для личных переписок, общих и внешних линий, проектов, задач, встреч, записей ленты, сделок, файлов, холстов, каналов компаний и витрины. Привязанное к фрагменту замечание остаётся у Vaulter Editor Pro. Карточка ленты и публикация принадлежат Sockit. Когда пользователь открывает обсуждение, история и ввод приходят из Chatom.

## F1.5. Внешнее хранение текстового черновика

Сейчас `MessageInput` принимает `channelId`, `placeholder?` и `disableAttachments?`, сообщает `typing`, `typing-stop`, `sent`. Текст хранится в `ref('')` и очищается при отправке. При переключении идентификатора штатный input перемонтируется, внешний источник состояния отсутствует. [Текущий ввод FlexCRM](../../../frontend/app/features/messenger/Conversation.vue) восстанавливается через [useDraft](../../../frontend/app/composables/useDraft.ts). У него есть конфликт между окнами и переключение общего хранения.

В обоих компонентах добавить необязательные props `draftAdapter?: ComposerDraftAdapter` и `beforeSend?: ComposerBeforeSend`. `ChannelView` передаёт оба штатному composer и пробрасывает `draft-state`. Штатный SDK уже использует переданный `client_message_id` и хранит отделённую копию тела для retry. `send()` выстраивает оптимистический ряд и сразу вызывает REST. Инъекция `fetch` позволяет задержать сеть, но получает тело уже после создания ряда и без сохранённой ревизии вводимого черновика. Vue-событие не ждёт завершения асинхронного слушателя. Необязательный awaitable prop даёт одну точку записи до вызова SDK, включая вариант без `draftAdapter`. Дополнительный слот `draft-status({ state, resolveConflict })` в `MessageInput` проходит через `ChannelView` только при заданном переопределении. Слоты `input` и `typing` сохраняют параметры. Типы и composable экспортируются из `@axiomasoft/chatom/vue`.

```ts
import type { ChannelId, SendMessageInput } from '@axiomasoft/chatom'
import type { ComputedRef, DeepReadonly, MaybeRefOrGetter, Ref } from 'vue'

export interface ComposerDraft {
  readonly text: string
  readonly revision: string
}

export interface ComposerDraftSnapshot extends ComposerDraft {
  readonly channelId: ChannelId
}

export type ComposerDraftChange =
  | { kind: 'saved'; draft: ComposerDraft }
  | { kind: 'conflict'; current: ComposerDraft | null }

export interface ComposerDraftAdapter {
  readonly signal: AbortSignal
  load(channelId: ChannelId): Promise<ComposerDraft | null>
  save(channelId: ChannelId, text: string, expectedRevision: string | null): Promise<ComposerDraftChange>
  clear(
    channelId: ChannelId,
    expectedRevision: string,
  ): Promise<{ kind: 'cleared' } | { kind: 'conflict'; current: ComposerDraft | null }>
}

export type ComposerDraftState =
  | { kind: 'idle' | 'loading' | 'saving'; channelId: ChannelId }
  | { kind: 'conflict'; channelId: ChannelId; current: ComposerDraft | null }
  | { kind: 'error'; channelId: ChannelId; error: unknown }

export type ComposerDraftFlush =
  | { kind: 'saved'; snapshot: ComposerDraftSnapshot | null }
  | { kind: 'conflict' }
  | { kind: 'unavailable' | 'aborted' }

export interface ComposerSendAttempt {
  readonly channelId: ChannelId
  readonly input: DeepReadonly<SendMessageInput & { client_message_id: string }>
  readonly snapshot: ComposerDraftSnapshot | null
  readonly signal: AbortSignal
}

export type ComposerBeforeSend = (attempt: ComposerSendAttempt) => Promise<void>

export interface UseComposerDraft {
  text: Ref<string>
  state: ComputedRef<ComposerDraftState>
  flush(): Promise<ComposerDraftFlush>
  resolveConflict(choice: 'use-current' | 'keep-local'): Promise<void>
}

export declare function useComposerDraft(
  channelId: MaybeRefOrGetter<ChannelId>,
  adapter: MaybeRefOrGetter<ComposerDraftAdapter | undefined>,
): UseComposerDraft
```

- `null` в expectedRevision означает ожидаемое отсутствие записи. Версия непрозрачная. `save` оставляет запись при конфликте, а `clear` меняет только совпавшую версию. Ошибка хранилища отклоняет promise, конфликт возвращается типизированным результатом. Адаптер сериализует CAS между окнами. `localStorage` и текущий `useDraft` сами по себе атомарного CAS не дают. Адаптер FlexCRM использует транзакцию IndexedDB либо CAS хоста. Ключ включает actor, аккаунт, компанию, роль и канал.
- Отложенная запись идёт через 300 мс. По смене канала или обычному уходу очередь старого ключа сбрасывает таймер и пишет исходный снимок через захваченный адаптер. Поздний load проверяет поколение и версию ввода. Все операции для одного ключа идут последовательно. `draft-status` получает конфликт и показывает «Загрузить сохранённый» и «Оставить мой». Первая команда применяет показанную сохранённую версию, вторая повторяет CAS с ревизией конфликта. При повторном конфликте обновляется только подсказка. Штатный composer даёт эти команды и выводит состояние ошибки даже без слота. `resolveConflict` перехватывает ошибку адаптера, чтобы форма оставалась управляемой.
- Явная команда отправки захватывает текст, набор вложений и поколение поля. Тело формируется один раз из этого ввода и включает все поля `SendMessageInput`, включая вложения и исходный `client_message_id`. Использовать существующую фабрику идентификатора клиента либо `defaultClientMessageId`. Отделить JSON-копию без ссылок в UI и заморозить перед передачей hook. SDK получает эквивалентную копию тех же значений. Успешный `flush` определяет точный сохранённый снимок исходного текста. `conflict` ждёт осознанного выбора. При `unavailable` открытый ввод сохраняется, попытка может продолжиться с `snapshot: null`, если журнал отправки доступен. Текстовая ревизия не содержит файлы, их байты и временные URL.
- Composer, имеющий `beforeSend`, ждёт его успешного завершения до `send(input)` и создания оптимистического ряда. Он даёт hook `AbortSignal` на одну подготовку, связанный со сроком жизни исходного поля и авторизованного контекста. Вызов abort при смене канала, уничтожении поля или отзыве до передачи SDK отменяет подготовку. После await повторно сверить signal, канал и поколение сессии. Отказ хранилища или abort до передачи SDK оставляет текст и вложения, без запроса и без ряда Chatom. Ошибка подготовки видна через нейтральное сообщение штатного composer, без текста ошибки или payload. На время подготовки блокируется повторное подтверждение той же формы. Изменения текста и вложений, внесённые после захвата, остаются в поле. Хост пишет hook как операцию сохранения без отправки по сети.
- Трекер уже начатой отправки живёт на связке экземпляр `ChatomChat` × адаптер текущей сессии, выше срока жизни поля и отдельной панели. Он хранит исходный снимок по каналу/ключу и принимает серверный ACK только для того же пространства, канала и `client_message_id`. Подтверждение — авторизованный результат POST/retry, уже полученное realtime-сообщение без статуса оптимистического ряда или авторизованная сверка результата. Пустой 2xx, просто fulfilled promise, локальный ряд и транспортный reject не подтверждают операцию. REST и realtime могут прийти в любом порядке, throttle сети не дублирует подписку. При уходе из A в B либо закрытии панели после передачи SDK подтверждённый ACK очищает A через исходный адаптер. CAS делает это один раз только для совпавшей ревизии, через ту же последовательную очередь данного ключа, что и сохранение. Успешный clear переводит базовую ревизию этого ключа в `null`, если она ещё совпадает с исходной. Очистка видимого поля дополнительно требует совпадения поколения ввода. Если пользователь уже набрал новый текст и отложенное сохранение ждёт, оно пишет его с обновлённой базовой ревизией. При конфликте CAS более свежая запись и её версия сохраняются.
- По подтверждению, истечении интервала сверки или прерывании сигнала авторизованной сессии трекер снимает локальные подписки и освобождает записи. FlexCRM держит AbortController на actor/account/company/role + generation, прерывает его до замены клиента при logout, смене или отзыве роли. Адаптер отклоняет новые операции и ограждает уже начатый CAS тем же контекстом. После передачи SDK попытка зависит от сигнала авторизованной сессии, а не от срока жизни панели. Закрытие панели не прерывает сверку исхода.
- Повтор отправленного запроса использует исходный сериализованный запрос и ключ, сохранённые в оптимистической записи или в журнале F2.1. `beforeSend` запускается для нового явного submit. Обычный retry проходит по зарегистрированной попытке, с повторной проверкой доступа при транспортном вызове. Ранее неотправленная подготовка может быть отброшена. Повтор после перезагрузки сверяется у Messenger перед решением об отправке.
- Без обоих дополняющих props сохраняются прежние события, CSS, слот input и семантика текста. С `draftAdapter` выдаётся `draft-state`, `sent` остаётся без аргументов. Новых CSS variables, PHP, серверных маршрутов и миграций в Chatom для F1.5 не требуется.


У управляемого composer локальный текст и staged-вложения переживают размонтирование в памяти экземпляра клиента. Область включает поколение actor, пространство, адаптер авторизованной сессии и канал. При использовании только `beforeSend` область сессии задаёт экземпляр клиента. Штатный renderer восстанавливает превью при монтировании и освобождает временные URL при выходе. Поздний результат upload относится к исходному контексту. Отзыв или смена actor очищают запись и запрещают продолжение старых операций. После передачи SDK удаляются только захваченные элементы. Внешний черновик по-прежнему хранит текст и ревизию.

Файлы реализации, тестов и эталон клиентских экспортов перечислены в [границах F1.5](../phases/phase-01-foundation/F1.5.md).

## F2.1. Граница Messenger и Vaulter

Штатный SDK Chatom рассчитан на собственные пути, ресурсный формат, actor references, `meta.next_cursor`, ключи realtime и `client_message_id`. У текущего FlexCRM `/api/v1/comms/channels/{channel}/messages` принимает `body` и `client_message_id`, а [MessageResource](../../../modules/messenger/Messenger/src/Presentation/Http/Resources/MessageResource.php) отдаёт подмножество полей, например `sender_id`, `position`, отдельно `attachments`. Замены baseUrl недостаточно. В `frontend/app/features/messenger/chatomClient.ts` согласовать маршруты, двусторонние форматы, REST и realtime на одних контрактных фикстурах. Серверное расширение фасада Messenger потребуется там, где он ещё не возвращает подтверждённый исходный ключ, attachment refs или поля роли, либо не принимает штатные команды. Сохранить совместимость старых маршрутов. Сверить scope, ACL, отзыв, чтение состояния по своему ключу и отказ в доступе при чужом ключе. [Маршруты Messenger](../../../modules/messenger/Messenger/src/Presentation/Http/MessengerRoutes.php) · [OpenAPI](../../../contracts/messenger/openapi.yaml)

F2.1 выполняет `beforeSend` в контексте полученного `ChatomChat`. Журнал, отдельный от хранилища черновика, сохраняет actor/account/company/role + generation, пространство, канал, ключ, полный неизменяемый `input`, исходную ревизию и выбранные Vaulter refs. Транспорт, прежде чем передать первый живой запрос, проверяет соответствие подготовленной записи маршруту и каноническому телу после преобразования SDK → Messenger. Он фиксирует такой путь и тело с тем же ключом в durable состоянии dispatch. Даже при повторе или восстановлении авторизация и право на канал проверяются заново. Transport допускает только подготовленную попытку, которую composer передал SDK, фиксирует dispatch и ещё раз проверяет текущую авторизацию непосредственно перед I/O. Запись dispatch означает, что исход подлежит сверке, даже если сессия прервана до получения ответа. При подтверждённом dispatch и потере ответа браузер читает исход по ключу у Messenger. После перезагрузки записи открываются только после нового подтверждения account/company/role/actor, сверки текущей серверной эпохи и права на сообщение. Локальное поколение вкладки ограждает текущие операции, а допуск к ранее сохранённой записи решает новый авторизованный контекст. Подтверждённый исход позволит очистить только совпавшую `snapshot.revision`. Подготовленную, но не переданную попытку не отправлять автоматически. Ошибка журнала оставляет текст и подготовленные вложения, пока пользователь может исправить состояние. Заголовки авторизации, временные токены и байты файлов в журнал не включать.

Загрузить или выбрать файл через Vaulter. Удержать неизменяемую ревизию до публикации связи, завершить связь с тем же ключом, при повторе вернуть исход, при потере ответа сверить операцию. Для чтения вложения требуются право на канал и действующий доступ к ревизии. Сканирование и отзыв централизованы у Documents. Для штатного Chatom composer текущий `MessageAttachmentInput` требует `type: string`, `size_bytes: number` и `url: string`, поддерживает `name?` и `meta?`. Продуктовый адаптер строит абсолютный same-origin HTTP(S) URL из доверенного маршрута `/api/v1/comms/attachments/{id}` и origin приложения. Встроенный `MessageAttachments` принимает `files: readonly FileReference[]` и требует префикс `http:` или `https:`. Для пользовательского renderer разрешить только маршруты связи своего пространства и получать защищённый поток через авторизованный транспорт. Messenger подтверждает связь node/revision и не сохраняет временный подписанный URL как идентичность файла. Этот endpoint существует для обычных каналов. Для контекстного вложения F3.4 регистрирует `GET /api/v1/discussions/{subjectType}/{subjectId}/messages/{message}/attachments/{attachment}`. До подтверждения маршрута и квитанции связи composer показывает подготовленный узел, а опубликованный ряд не изобретает URL. В обоих случаях рендерер получает только разрешённую проекцию и сверяет право при выдаче потока. [Контракт вложений](api/F03.md) Если привязка требует уже созданного сообщения, слот хранит подготовленный файл, а публикация и привязка выполняются по сохранённым намерениям с разными стабильными ключами. До квалификации по F3.4 composer допускает только подтверждённый режим отправки с текстом. Для режима «Только файл» требуется подтверждённый сервером путь с настоящим locator и квитанцией связи. Владелец файла и его байтов — Vaulter, владелец сообщения, связи и аудитории — Messenger.

## Приёмка

Владельцу пакета выполнить `pnpm --dir packages/core typecheck`, `pnpm --dir packages/core test`, `pnpm --dir packages/core build`, `pnpm --dir packages/core lint:package` из checkout после установки его lockfile. Проверить старого Vue-потребителя без адаптера, слоты input и typing, два окна, медленный load A после переключения в B, новый ввод при позднем ACK, два одинаковых текста разных ревизий, успешный ACK A при открытом B и после закрытия панели, выбор обеих версий при конфликте, конфликт при clear, доступную отправку при сбое flush и logout до позднего ACK. Для hook проверить отложенное разрешение и отказ, отмену при смене канала, ноль сетевых запросов и рядов до resolve, совпадение полного тела с отправленным после resolve, неизменность вложений и сохранение ввода, сделанного во время await.

В FlexCRM проверить один канал из двух входов и единый realtime-поток, повтор после перехвата ACK и перезагрузки, два вложения из Vaulter, отзыв одного старого URL, документ темы и проверку доступа с телефона. До перехода подтвердить, что существующие команды сообщений, реакции, позиция в истории, права и связанные сущности проходят через Vue-компоненты Chatom. Порядок выпуска и проверки SHA — [F1.7](../phases/phase-01-foundation/F1.7.md).
