# Примеры вызова API пакетов

Фрагменты ниже показывают целевую интеграцию. Для запуска Vue-примеров нужны будущие сборки с F1.5 и F1.6. Точка входа Hub требует F1.8. [Автономный макет интерфейса](../ui/index.html)

| Пример | Что передаёт потребитель |
|---|---|
| [sockit-runner.json](sockit-runner.json) | [F5.7 и F5.8](../../specs/packages/SOCKIT.md) передают локальные чтения и транзакции через два callback. Ожидаемые глубины, исходы и отказы на подтверждённой версии |
| [ChatomConversation.vue](ChatomConversation.vue) | Готовый `ChatomChat`, неизменяемый адаптер разделённого контекста с `AbortSignal` и два renderer для Vaulter. `draft-status` даёт выбор стороны конфликта. Асинхронный `beforeSend` получает полный `input`, исходную версию черновика и сигнал отмены. Отправка ждёт подтверждения записи в журнал |
| [ChatomVaulterRenderers.vue](ChatomVaulterRenderers.vue) | Провайдер внутри `ChatProvider` регистрирует локальные `chatom.attachments.input` и `chatom.attachments.files`. Input принимает `channelId`, вызывает `change({ attachments, uploading })` и открывает `clear()`. Renderer списка получает `files: readonly FileReference[]`. Регистрация изолирована для каждого экземпляра |
| [VaulterSelection.vue](VaulterSelection.vue) | Разрешённые сервером узлы и управляемый `selectedIds`. Хост сбрасывает модель при смене папки или контекста, а перед подтверждением заново проверяет права и сканирование |
| [theme.css](theme.css) | `data-office-theme` на контейнере выбирает fallback, включая тёмную палитру. Переменные Themeply перекрывают fallback в той же теме. Переносимый portal получает экземпляр тех же токенов |
| [CanvasSession.vue](CanvasSession.vue) | Уже авторизованный Vaulter client и nodeId. Обёртка монтируется с ключом nodeId плюс поколение авторизованного контекста. Canvas подписывается на текущий Y.Doc, отписывается при его замене и блокирует локальные правки при `readonly` |
| [hub-main.mjs](hub-main.mjs) | Запуск `serve` и `compact --pending` с одним доверенным набором проекций. В PHP включается та же тройка типа/формата/версии |
| [canvas-projection.mjs](canvas-projection.mjs) | Контрольная JSON-форма прямоугольников. Проверка корня вызывает API Hub `readMapRoot`. Полная сцена, фигуры и вложенные ссылки определены в F5.5 |

Функция FlexCRM, передаваемая в `beforeSend`, использует журнал текущего авторизованного контекста. Успешное завершение `journal.prepare` означает durable запись. На отклонённом promise composer оставляет текст и вложения.

```ts
import type { ComposerBeforeSend } from '@axiomasoft/chatom/vue'

const beforeSend: ComposerBeforeSend = async ({ channelId, input, snapshot, signal }) => {
  signal.throwIfAborted()
  await journal.prepare({ channelId, input, snapshot }, { signal })
  signal.throwIfAborted()
}
```

[canvas-golden.json](canvas-golden.json) содержит принимаемые и отклоняемые снимки. Для JS проверить round trip через V1 update и V2 checkpoint и совпадение канонического JSON. Скрипт [canvas-golden.php](canvas-golden.php) из тех же данных проверяет демонстрационную PHP-проекцию и печатает digest канонических результатов. В F5.6 тот же набор запускается через фактический `DocumentCodec`. Сохранить различие между пустым объектом и массивом на границе PHP. [projection-context.mjs](projection-context.mjs) демонстрирует будущий helper Hub через публичный декодер Yjs. В отдельном тесте после бинарного replay добавить неизвестный корень или последовательность в корне с именем разрешённой карты, включая удалённые элементы. Обе структуры должны отклоняться до append. [Документ Collaboration](../../specs/packages/COLLABORATION.md)
