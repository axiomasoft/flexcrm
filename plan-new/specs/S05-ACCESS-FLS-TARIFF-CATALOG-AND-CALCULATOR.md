# S05. Права `Access`, 4-Контурный FLS, Модульные Тарифы и Калькулятор — Маршрутный индекс

> **Для экономии контекста агентов-исполнителей спецификация S05 (`155 KB`) разбита на 4 целевых среза (`27–58 KB`) в [`specs/access/`](./access/README.md).**

| Срез | Файл | Размер | Когда читать |
|---|---|---:|---|
| **S05.1a** | [`access/01a-permission-catalog-and-role-presets.md`](./access/01a-permission-catalog-and-role-presets.md) | ~58 KB | Грамматика и полный словарь системных/модульных прав `Access` + пресеты ролей (`E6.1`) |
| **S05.1b** | [`access/01b-azguard-spi-epochs-and-4contour-fls.md`](./access/01b-azguard-spi-epochs-and-4contour-fls.md) | ~29 KB | Привязка к SPI `AzGuard\*`, Redis-кэш 4 эпох и 4-контурный FLS (`Read`, `Write`, `Anti-Oracle`, `Export`) (`E6.2`, `E6.3`, `E6.6`) |
| **S05.2** | [`access/02-tariff-catalog-and-app-seats-lifecycle.md`](./access/02-tariff-catalog-and-app-seats-lifecycle.md) | ~27 KB | `tariff-catalog.v2.json`, `EntitlementSnapshot v2`, `ADR-N39` (`pool_epoch`, `transferAppSeat`, 14д `read_only_excess`) (`E6.4`, `E6.6`) |
| **S05.3** | [`access/03-price-calculator-formulas-and-golden-vectors.md`](./access/03-price-calculator-formulas-and-golden-vectors.md) | ~37 KB | Формулы `TariffPriceCalculator` на `brick/math` (НДС по Гамильтону, 0 `float`) и 6 золотых векторов (`E6.5`) |
