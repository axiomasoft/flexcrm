# Vaulter Collaboration. Совместное редактирование холста

[F1.8 — расширение пакета](../../phases/phase-01-foundation/F1.8.md) · [F5.5 — состояние и версии](../../phases/phase-05-views/F5.5.md) · [F5.6 — живая комната](../../phases/phase-05-views/F5.6.md) · [Пример вызова Vue](../../examples/packages/CanvasSession.vue) · [Пример запуска Hub](../../examples/packages/hub-main.mjs)

## Уже доступно в закреплённых пакетах

- Vaulter Documents экспортирует `DocumentType`, `DocumentCodec`, `DocumentContent`, `SupportsCollaboration` и `DocumentTypeRegistry`. Тип с ключом `flexcrm/canvas` можно зарегистрировать через тег контейнера `vaulter.document_types` до замораживания реестра. Дать ему `schemaVersion() === 1`, viewer `flexcrm/canvas` и собственный кодек JSON. Прикладная схема и правила объектов контура остаются в DocumentVault. Registry сохраняет открытие документов неизвестного типа через fallback для чтения. Фабрика `Documents::types()` и SPI описаны в `packages/documents/src/{Contracts,Types}`.
- `createVaulterClient().documents` поддерживает `create(driveId, payload)`, `content(nodeId)`, `update(nodeId, content, { etag })`, `revisions(nodeId, query)`, `snapshot(nodeId, options)`, `restoreRevision(nodeId, revisionId, { etag })` и `collaborationSession(nodeId, { schemaVersion })`. Состояние пишется с текущим ETag, восстановление добавляет новую ревизию и закрывает старую эпоху. Узел, документ, состояние синхронизации, ревизии и JSON-проекция используют существующие `files.v_nodes`, `files.v_documents`, `files.v_document_sync_states`, `files.v_document_revisions`, `files.v_document_payloads` и таблицы payload/sync ревизий. Головка, обновления и квитанции комнаты хранятся в `files.v_collaboration_heads`, `files.v_collaboration_updates` и `files.v_collaboration_receipts`. Вне live-режима применяется snapshot CAS. При выдаче write-сессии Vaulter переводит состояние в journal с проверкой поколения, позиции и отсутствия неслитых обновлений.
- `@vaulter/vue-collaboration` экспортирует `useCollaboration`, `createCollaborationAdapter`, `fetchCollaborationSession`, `openCollaborationTransport`, типы состояния/очереди. Существующий `useCollaboration(nodeId, opts)` предоставляет `doc`, `connect`, `readOnly`, `status`, `error` и `dispose`. Полная фасада на более новой ветке добавляет `evidence` и другие возможности. Во Vue нового публичного prop, события, слота, composable или CSS для Canvas не требуется. Наложения и графический редактор принадлежат хосту.

## Пробел пакета

На pin Collaboration `c84f8289033532b18d6d1d4146744971db5a702c` и опубликованной main `979c842b43953aa7e1d8e5839bb7fd24c3fda907` доступ к Yjs в `HocuspocusCollaborationDriver::supportsState` перечисляет встроенные типы. Hub собирает seed из TipTap и делает checkpoint-проекцию через `TiptapTransformer`. Неизвестный тип отклоняется в ветке встроенной схемы. Допуск `flexcrm/canvas` только в PHP не позволяет надёжно открыть, валидировать, компактировать и восстановить состояние комнаты. Одного `Y.Map` на клиенте также недостаточно.

## F1.8. API расширения Collaboration

Добавить проверяемый конфиг PHP с пустым значением по умолчанию:

```php
'host_yjs_documents' => [
    'flexcrm/canvas' => [
        'schema_versions' => [1],
        'state_formats' => ['yjs-update-v2'],
    ],
],
```

`CollaborationOptions::supportsHostYjsDocument(string $documentType, string $stateFormat, int $schemaVersion): bool` — чистая проверка allowlist, только для строгого профиля совместной работы. В конфиге валидировать формат ключа `vendor/name`, ненулевую версию, уникальность версий и допустимый формат. Запретить затенение типов `vaulter/*`. Прежние условия для встроенных типов сохраняются. `HocuspocusCollaborationDriver` проверяет таблицу совместимости при выдаче сессии, после полагается на штатные policy, room grant, lease и recheck. Для Canvas `SupportsCollaboration::collaborationProtocol()` возвращает `yjs`, `collaborationStateFormat()` — `yjs-update-v2`, `projectFromState()` — `null`, поскольку Hub присылает проверенную JSON-проекцию.

Hub при запуске получает неизменяемые регистрации. Реестр ищет точную тройку `documentType`, `schemaVersion`, `stateFormat` из авторитетного backend log или compaction lease. Для каждого узла этой тройки FlexCRM собирает PHP-кодек, Hub-проекцию и каноническую JSON-схему с общей контрактной фикстурой из одного продуктового SHA. При холодном старте владелец сверяет SHA схемы и digest двух образов с одной записанной поставкой. При несовпадении Files оставляет выдачу write grant этого типа закрытой, а CLI оставляет прежний совместимый образ для сведения уже принятого журнала. Номер схемы повышается при несовместимом изменении, пока данные старой схемы вновь не обработаны соответствующим хендлером. Пример публичной типизации добавляемого Hub entry:

```ts
import type { Doc } from 'yjs'

export type JsonValue =
  | null | boolean | number | string
  | readonly JsonValue[] | { readonly [key: string]: JsonValue }
export type JsonObject = { readonly [key: string]: JsonValue }

export interface HostProjectionContext {
  readMapRoot(name: string, allowedRoots: readonly string[]): ReadonlyMap<string, unknown>
}

export interface HostDocumentProjection {
  readonly documentType: string
  readonly schemaVersion: number
  readonly stateFormat: 'yjs-update-v2'
  seed(doc: Doc, snapshot: JsonObject): void
  project(doc: Doc, context: HostProjectionContext): JsonObject
}

export interface HubProjectionOptions {
  readonly documentProjections?: readonly HostDocumentProjection[]
}
```

`project` синхронно валидирует корни Yjs, тип вложенных объектов и границы структуры и возвращает точную нормализованную JSON-проекцию. Hub создаёт `HostProjectionContext` для того же документа. `readMapRoot` проверяет разрешённые корни и отсутствие последовательностных элементов под тем же именем через публичные `encodeStateAsUpdateV2` и `decodeUpdateV2` Yjs. В декодированном полном состоянии начальный элемент корневой последовательности имеет `parent === name` и `parentSub === null`, включая удалённые элементы. Декодирование кэшируется на один вызов проекции. После проверки helper возвращает снимок entries, а существующие `seed` и `project` не выполняют I/O. При seed создаётся временный Y.Doc с зарезервированным client ID. Пустая и загруженная сцены проходят проверку `project(seed(snapshot))` против нормализованного snapshot. Повторный запуск Hub с тем же log обязан выдавать те же JSON и семантику checkpoint. Дублированная тройка или ключ встроенной схемы ломают запуск. Если описание отсутствует, Hub отклоняет комнату, кандидата обновления или lease с типизированным отказом без принятия или публикации состояния.

Существующие `boot`, `buildServer`, `createHooks` получают необязательный `documentProjections`. CLI `main(argv, options)` принимает `HubProjectionOptions` вместе с уже поддерживаемыми `out` и `err` и передаёт один список в ветки `serve` и `compact --pending`. `createWorker` работает с тем же реестром в обоих вариантах. `@vaulter/collaboration-hub` остаётся приватным workspace-пакетом и поставляется Git и OCI. `package.json` сохраняет имя/root entry и bin, публикует типы корневого entry и объявляет `"./cli": { "types": "./src/cli.d.ts", "import": "./src/cli.js" }` для проектного launcher. Стандартный bin с пустым реестром ведёт себя как прежде.

### Применение в журнале и сборке

1. При открытии, seed и восстановлении строить проекцию из той же тройки. Формат binary live update, seed и journal tail остаётся V1. `room-sequencer.js` применяет их через `Y.applyUpdate` к копии, проверяет проекцию, затем вызывает существующий append/cursor CAS. V1→V2 в `decodeUpdateV2(convertUpdateFormatV1ToV2(bytes))` служит проверке структуры входного update. `state_format` относится к отдельным байтам checkpoint. Для `yjs-update-v2` использовать `Y.applyUpdateV2` и `encodeStateAsUpdateV2`, старый V1 checkpoint читает его штатная ветка `applyCheckpoint`. Повтор с наложившимися часами проверяет существующий receipt. После CAS race применяется одна штатная перепроверка на новом base. Текстовые команды TipTap/AI остаются у текстовых типов.
2. При компактации воспроизвести полный префикс через существующие `coveredTail` и `mergeLog`, затем вызвать ту же проекцию. Публиковать через стандартный `HubCheckpointController` с существующими `generation`, `covered_from`, `covered_through`, `expected_checkpoint_version` и подписанным lease. Ту же общую контрактную фикстуру прогнать через JS до append и PHP `DocumentCodec`. Сверять принятие и отклонение, JCS канон и SHA-256 результата для всех принятых случаев. На отказе PHP, утере lease, устаревшем поколении или расхождении позиций выдаётся отказ без очистки хвоста. Смена формата или неожиданный отказ PHP блокируют новые write grants до диагностики совместимости. Принятые ранее updates остаются доступными для восстановления прежним совместимым образом.
3. Ревизия, состояние и байты Yjs остаются у Vaulter. Удержание, доступ к узлам, типизация фигур, сцена и связь холста с Chatom принадлежат FlexCRM. REST/WS wire и Vue-поверхность прежние. Для F5.6 существующий [Dockerfile](../../../../docker/sidecars/vaulter-collab-hub.Dockerfile) копирует с проверенного Collaboration SHA его `package.json` в `/app/package.json` и `src/` в `/app/src/`, а продуктовый launcher и projection — в локальный `/app/flexcrm/`. Node разрешает `@vaulter/collaboration-hub/cli` внутри этого каталога через self-reference имени пакета и exports. ENTRYPOINT использует ровно один launcher с `serve` по умолчанию и аргументами `compact --pending` при восстановлении. Оба режима используют один OCI digest и ту же регистрацию. Smoke тест проверяет запуск с рабочим каталогом `/app`, импорт, команды прежнего образа, режимы нового образа от пользователя `node`, отсутствие открытой management-поверхности и отказ на несовместимой паре образов. Публикуемый в F1.8 пакет не содержит кодек Canvas. FlexCRM добавляет его при сборке.

### Точный write set в Collaboration

- PHP — `packages/collaboration/config/vaulter-collaboration.php`, `packages/collaboration/src/Configuration/CollaborationOptions.php`, `packages/collaboration/src/HocuspocusCollaborationDriver.php`, `packages/collaboration/tests/Collaboration/YjsProtocolContractTest.php`, `packages/collaboration/docs/reference/php-api.md`, `packages/collaboration/resources/contracts/php-api.json`.
- Hub — `packages/hub/package.json`, `packages/hub/src/index.js`, `packages/hub/src/cli.js`, `packages/hub/src/persistence.js`, `packages/hub/src/strict-rooms.js`, `packages/hub/src/room-sequencer.js`, `packages/hub/src/compaction.js`, `packages/hub/src/worker.js`. Новые `packages/hub/src/document-projections.js`, `packages/hub/src/index.d.ts`, `packages/hub/src/cli.d.ts`. Документация `packages/hub/README.md`.
- Тесты Hub — существующие `packages/hub/test/compaction.test.js`, `packages/hub/test/strict-rooms.test.js`, `packages/hub/test/compact-cli.test.js`. Новые тесты в `packages/hub/test/document-projections.test.js`, `packages/hub/test/e2e/host-projection.e2e.js`.

### Приёмка и совместимость

Из корня владельца запустить `composer test -- --filter YjsProtocolContractTest`, `composer test` и `composer test:pg`. Для Hub выполнить `npm --prefix packages/hub ci --ignore-scripts`, `npm --prefix packages/hub run check` и `npm --prefix packages/hub test`. Сквозной тест вызвать отдельно `node --test packages/hub/test/e2e/host-projection.e2e.js` с изолированным PostgreSQL, Redis, Hub и backend. Сначала проверить rich text V1/V2, прежний CLI и штатный markdown. На JSON fixture проверить round trip, загрузку после unclean shutdown, replay и потери ACK, две ноды Hub и один checkpoint CAS, несовместимую версию, потерю lease, восстановление ревизии и отказ старой эпохе, удаление доступного ранее Y.Map-поля и аппенд неподдерживаемого корня. На 2 000 объектах Fan-out профиля F5.6 отдельно замерить replay и валидацию одного update после взятия копии. Критерии для 2 000 прогретых операций на одном ядре тестового профиля, без I/O и сетевого RTT — p95 проекции ≤ 25 мс и p99 ≤ 50 мс. Показать p95/p99, размер checkpoint и отсутствие роста процесса после освобождения комнат. Сверх допустимого размера не принимать update. При превышении бюджета весь live-тип остаётся read-only до оптимизации. Media ACL и производительность пользовательской поверхности проверяются отдельно по S06. [Общая фикстура](../../examples/packages/canvas-golden.json)

В FlexCRM сначала включить F5.5 как обычный документ со snapshot CAS. Для F5.6 собрать Hub из проверенного Collaboration SHA, применить тот же allowlist в Files и Hub и включить live после прогона межверсионного Docker-маршрута и проверки типов Vue-потребителя. Для отключения live закрыть выдачу новых write grants, слить хвост штатной compaction командой, затем остановить живой вход. Откат представления не извлекает старый snapshot поверх нового журнала. [Порядок поставки](../ECOSYSTEM.md#поставка)
