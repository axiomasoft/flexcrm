# FlexCRM

## Пакеты Axioma Soft

FlexCRM использует пакеты экосистемы Axioma Soft. Общая логика и тесты живут в репозитории пакета. В CRM остаются интеграция, права, данные и правила продукта.

1. Перед правкой найдите основной клон в `~/projects/packages/`, проверьте `origin`, ветку и локальные изменения. Если клона нет, создайте его из репозитория пакета. Синхронизируйте ветку без потери чужих правок.
2. Доработайте и проверьте пакет в этом клоне. Закоммитьте и отправьте изменения в его репозиторий. Сверьте опубликованный SHA с основной рабочей папкой этого компьютера. Для защищённой ветки используйте PR.
3. Обновите закреплённый коммит и дерево Git в [реестре зависимостей](architecture/manifests/private-packages.json). Коммит Themeply указан в [frontend/package.json](frontend/package.json). Обновите затронутые lock-файлы, проверьте чистую сборку и отправьте изменения FlexCRM. Каталоги `.private-vendor/`, `vendor/` и `frontend/local-packages/` генерируются локально.

## Установка на другом компьютере

Для фронтенда нужны Git, Node 26.13.1 и pnpm 9.15.0. Из корня репозитория выполните `pnpm --dir frontend bootstrap`. Команда собирает Vaulter и Themeply по точным SHA, сверяет архивы с `pnpm-lock.yaml` и устанавливает зависимости. Исходники берутся из `~/projects/packages/` или `.private-vendor/`, при отсутствии нужного коммита — с GitHub. Базовый путь меняется через `AXIOMA_PACKAGES_DIR`. Для Themeply поддерживается также локальное имя `themeon`.

Для полного локального стенда с PHP и Docker Compose из корня проекта выполните

```sh
tools/bin/fetch-private --allow-remote-fallback
tools/bin/fetch-private --check
docker compose -f compose.dev.yaml up -d --build
```

Для закрытых зависимостей нужен доступ к их репозиториям. Перед обновлением убедитесь, что в `.private-vendor/` нет ручных изменений. [Проверки фронтенда](frontend/docs/ARCHITECTURE.md) и [сценарии диска](frontend/docs/WORKSPACE.md) описаны отдельно.
