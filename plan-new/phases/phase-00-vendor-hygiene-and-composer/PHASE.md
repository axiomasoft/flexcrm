# Phase 00 — Гигиена `.private-vendor/*`, нейтральные SPI-хуки, Composer `path`-репозитории и починка гейтов

> **Базовый коммит старта (`HEAD`):** `47ff495` (`main`)
> **Каталог в плане:** `plan-new/phases/phase-00-vendor-hygiene-and-composer/`
> **Следующая фаза (разблокируется после полного закрытия `E0.4`):** `Phase 01` (`E1.1` — `packages/kernel`)

---

## 1. Цель фазы и инварианты

Phase 00 переводит монорепозиторий и его 18 внешних зависимостей в `.private-vendor/*` из состояния на `HEAD = 47ff495` (detached `HEAD` у вендоров, несогласованные ограничения PHP 8.6, 237 вендорных миграций на борту, нетрекаемый `packages/kernel/vendor/`, ручные `spl_autoload_register` и `require_once` в `apps/*/bootstrap/providers.php`, сломанные/неизолированные `tools/*` гейты) в воспроизводимую основу для `Phase 01`:

- **`ADR-N05`**: Подключение всех `packages/*` и `modules/*` через нативные Composer `path`-репозитории, полный запрет ручных `spl_autoload_register` и удаление нетрекаемого `packages/kernel/vendor/`.
- **`ADR-N35`**: Рабочий baseline `tools/bin/gate` перед усилением в `Phase 02` (без пропуска шагов `S13` и с изоляцией `tools/` от `apps/*` / `packages/*`).
- **`ADR-N37`**: Жёсткий механический формат исполнения (`§0..§6`, закрытый пофайловый Write Set, быстрый локальный гейт `<2s` + интеграционный баш-гейт, кросс-семейственное ревью `executor != reviewer`).
- **`S00`**: Жёсткая блокировка области правок и непустые доказательства.
- **`S17`**: Абсолютная нейтральность шасси `packages/*` и всех `.private-vendor/*` SPI-хуков (0 упоминаний `flexcrm`, `company_id`, `vaulter` внутри `packages/*` и 0 продуктовых литералов внутри `.private-vendor/*`).
- **`S21`**: `Load zero vendor migrations` — ни одна из 237 миграций внутри `.private-vendor/*` не должна загружаться или выполняться клетками `apps/*`.

---

## 2. Карточки фазы и порядок исполнения (Execution DAG)

| Task ID | Файл карточки | Клетка / Слой | Зависимости | Executor (Primary) | Independent Reviewer (`executor != reviewer`) | Порядок интеграции |
|---|---|---|---|---|---|---|
| **`E0.1`** | [`E0.1-private-vendor-clean-worktrees-php86-and-s21-guards.md`](E0.1-private-vendor-clean-worktrees-php86-and-s21-guards.md) | `.private-vendor/*` (все 18 репозиториев) | `—` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | Параллельно с `E0.2` (ветки/worktree до `E0.3`; при пересечении на `{packman,vaulter*,azguard}` `E0.2` базируется на ветке `E0.1`) |
| **`E0.2`** | [`E0.2-upstream-neutral-spi-hooks-packman-vaulter-azguard.md`](E0.2-upstream-neutral-spi-hooks-packman-vaulter-azguard.md) | `.private-vendor/{packman,vaulter*,azguard}` (7 репозиториев) | `—` | `agy/gemini-4-carbon-high` | `codex/gpt-6.2-astra (high)` | Параллельно с `E0.1` (отдельные upstream-ветки, сборка перед `E0.3`) |
| **`E0.3`** | [`E0.3-composer-path-repositories-and-bootstrap-cleanup.md`](E0.3-composer-path-repositories-and-bootstrap-cleanup.md) | Root + 6 `apps/*` + 5 `packages/*` + 27 `modules/**` | `E0.1, E0.2` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | Строго последовательно (`parallel = 1`, `git merge --ff-only`) |
| **`E0.4`** | [`E0.4-tools-composer-isolation-and-head-broken-gates-fix.md`](E0.4-tools-composer-isolation-and-head-broken-gates-fix.md) | `tools/*`, `.gitignore` | `E0.3` | `agy/gemini-4-hydrogen-medium` | `codex/gpt-6.2-astra (high)` | Строго последовательно (`parallel = 1`, `git merge --ff-only`) |

---

## 3. Сводная матрица правил для исполнителей

1. **Запрет выхода за `§2 Locked Write Set`:** ни `E0.1`, ни `E0.2` не правят файлы в `/home/vostrikov/projects/flexcrm/{apps,modules,packages}`; `E0.3` не правит `.private-vendor/*` и `tools/*`; `E0.4` не правит `apps/*`, `modules/*`, `packages/*` и `.private-vendor/*`.
2. **Обязательное инспектирование на старте:** в файлах, которые на `HEAD = 47ff495` были усечены в сводном каталоге `plan-new/artifacts/03-head-47ff495-migrations-and-composers.md` (хвосты `apps/{central,crm,files,messenger}/bootstrap/providers.php`), а также в некаталогизированных в `03` файлах `tools/*` и `.gitignore`, исполнитель ОБЯЗАН сначала выполнить `read_file` / инспекцию перед правкой.
3. **Критерий выхода из Phase 00 (`Exit Gate`):**
   - Все 18 `.private-vendor/*` находятся на чистых именованных ветках (не detached `HEAD`), совместимы с PHP 8.6 и не загружают миграции по умолчанию (`S21`).
   - В `packman`, `vaulter`, `vaulter-ai`, `vaulter-collaboration`, `vaulter-editor-pro`, `vaulter-sheets`, `azguard` присутствуют все нейтральные SPI-точки расширения (`S17` 0 продуктовых литералов).
   - `packages/kernel/vendor/` удалён; во всех `apps/*/bootstrap/providers.php` 0 вызовов `spl_autoload_register` и 0 `require_once` модулей; все `apps/*` используют Composer `path`-репозитории для `packages/*` и `modules/*`.
   - `tools/` имеет изолированный Composer-контур, `.gitignore` блокирует коммит `vendor/` и кешей, `tools/bin/gate` проходит на чистом baseline после `E0.4`.
