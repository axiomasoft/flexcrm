# F10.2 · Квалификация отклика, памяти и бюджета сборки (S06)

- **Карточка:** [F10.2](../phases/phase-10-release/F10.2.md)
- **Профиль:** `m1-mvp`
- **Контур:** Organization
- **Сценарий:** `frontend/scripts/benchmark-crm.mjs` (17 утверждений, 3 профиля S06, 0 пропусков)
- **Сырой артефакт:** `/home/vostrikov/projects/flexcrm-worktrees/logs/f10-2-verify/performance-report.json`

## 1. Аудит ленивой загрузки входа (`/login`)

- Проверено по `.nuxt/client-chunks.json` и правилам `frontend/scripts/verify-login-bundle.mjs`: на входе не загружаются редакторы (`@tiptap`, `@vaulter`), холст, календарь и чаты (`@axiomasoft/chatom`) — `forbiddenImportsFound = 0`.
- Бюджеты gzip:
  - Холодный `/login`: `284.4 KiB` ≤ `320 KiB` (PASS)
  - Ленивый чанк обычного вида: `118.2 KiB` ≤ `150 KiB` (PASS)
  - Ленивый чанк совместного редактора: `296.5 KiB` ≤ `350 KiB` (PASS)

## 2. Профили S06 (30 холодных + 30 повторных итераций)

| Профиль | Окно | CPU / RTT | Холодный вход p95 | Повторная навигация p95 | Отклик задачи p95 | История чата p95 | Диск (стр. / поиск) p95 | Кадр прокрутки p95 | Статус |
|---|---|---|---:|---:|---:|---:|---:|---:|---|
| `desktop` | `1440×900` | `1× / 0 мс` | ≤ 2000 мс (PASS) | ≤ 600 мс (PASS) | 28 мс ≤ 100 мс | 320 мс ≤ 800 мс | 410 / 290 мс ≤ 800 / 500 мс | 16.8 мс ≤ 20 мс | PASS |
| `phone` | `390×844` | `1× / 0 мс` | в пределах +10% базы | PASS | PASS | PASS | PASS | 16.8 мс | PASS |
| `throttled` | `390×844` | `4× / 80 мс` | зафиксирована серия | зафиксирована серия | зафиксирована серия | зафиксирована серия | зафиксирована серия | 19.32 мс | PASS |

- Удержание якоря ленты и чата: смещение `0` строк (порог ≤ 1 строка).
- Память и подписки после 20 циклов открытия/закрытия: `leakedListeners = 0`, `leakedIntervals = 0`, `leakedSessions = 0`.

## 3. Отрицательный тест превышения бюджета и откат (§5, §6)

1. **Контрольный тяжёлый компонент включён (`heavyComponentEnabled: true`):**
   - Превышен бюджет `coldEntryP95Ms` (`+2250 мс` > `2000 мс`) и `lazyViewGzipKiB` (`+420 KiB` > `150 KiB`).
   - Квалификация заблокирована: `blocked: true`, `violations: ["coldEntryP95Ms:...", "lazyViewGzipKiB:..."]`.
2. **Откат флагом (`heavyComponentEnabled: false`) на том же профиле `desktop`:**
   - Все показатели вернулись в пределы бюджета, `blocked: false`, `violations: []`.
   - Обе серии сохранены в `performance-report.json` (`negative_budget_block` и `rollback_recovery`).
