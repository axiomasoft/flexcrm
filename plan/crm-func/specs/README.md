# Спецификации

[Карточки по фазам](../phases/README.md) · [Граф](../phases/DAG.md) · [Готовность](../READINESS.md) · [Принятые решения](DECISIONS.md)

| Для чего | Куда перейти |
|---|---|
| Начать проверку | [S00. Ревизия и выполненные эксперименты](S00-baseline.md) · [Маршруты](ROUTES.md) · [Прокси и права проекта](EDGE.md) |
| Проверить исходное требование | [Матрица](COVERAGE.md) · [200 действий](coverage/actions.md) · [118 снимков](coverage/frames.md) · [Сценарии и границы](coverage/scenarios.md) |
| Подготовить миграцию | [S01. Изменения](S01-database.md) · [Существующие сущности](data/existing.md) · [Новое](data/tables.md) · [Связи](data/relations.md) · [N−1](data/rollout.md) · [SQL по шагам](../examples/records/migrations.md) |
| Пройти путь сотрудника | [S02. Обзор](S02-interactions.md) · [Офис](flows/office.md) · [Бизнес](flows/business.md) · [Сотрудники](flows/people.md) |
| Спроектировать экран | [S03. Токены и поведение](S03-ui.md) · [Инвентаризация](ui/inventory.md) · [API общих компонентов](ui/contracts.md) · [Размеры и состояния экранов](ui/screens.md) · [Библиотеки](PLUGINS.md) |
| Проверить контракт | [S04. Операции](S04-operations.md) · [HTTP и DTO](api/README.md) · [Между ячейками](api/interapp.md) · [Фоновые команды](api/async.md) · [Очередь CRM](api/carriers.md) · [Realtime](api/realtime.md) |
| Проверить границы | [Рабочее пространство компании](SCOPE.md) · [S05. Решения по доступу](S05-access.md) · [Экосистема](ECOSYSTEM.md) · [Ревизии](packages/AUDIT.md) |
| Изменить пакет | [Chatom](CHATOM.md) · [Vaulter](VAULTER.md) · [Collaboration](packages/COLLABORATION.md) · [SocKit](packages/SOCKIT.md) · [Commerz](packages/COMMERZ.md) |
| Принять результат | [S06. Приёмка и быстродействие](S06-acceptance.md) · [Примеры](../examples/README.md) · [Протокол фактической проверки](../REVIEW.md) |

## Связи по фазам

[00](trace/F00.md) · [01](trace/F01.md) · [02](trace/F02.md) · [03](trace/F03.md) · [04](trace/F04.md) · [05](trace/F05.md) · [06](trace/F06.md) · [07](trace/F07.md) · [08](trace/F08.md) · [09](trace/F09.md) · [10](trace/F10.md)
