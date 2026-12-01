# S05 (`specs/access/`). Права `Access`, 4-контурный FLS, модульные тарифы и калькулятор

> Маршрутный индекс: [`../S05-ACCESS-FLS-TARIFF-CATALOG-AND-CALCULATOR.md`](../S05-ACCESS-FLS-TARIFF-CATALOG-AND-CALCULATOR.md) · Общий индекс: [`../README.md`](../README.md)

Спецификация **S05** (`155 KB`) разбита на 4 целевых среза (`27–58 KB`). Читайте только файл вашей карточки `EX.Y`.

| Срез | Файл | Размер | Содержание | Карточки `EX.Y` |
|---|---|---:|---|---|
| **S05.1a** | [`01a-permission-catalog-and-role-presets.md`](./01a-permission-catalog-and-role-presets.md) | ~58 KB | Грамматика и полный словарь системных/модульных прав `Access` + пресеты ролей | `E6.1` |
| **S05.1b** | [`01b-azguard-spi-epochs-and-4contour-fls.md`](./01b-azguard-spi-epochs-and-4contour-fls.md) | ~29 KB | Привязка к SPI `AzGuard\*`, Redis-кэш 4 эпох и 4-контурный FLS (`Read`, `Write`, `Anti-Oracle`, `Export`) | `E6.2`, `E6.3`, `E6.6` |
| **S05.2** | [`02-tariff-catalog-and-app-seats-lifecycle.md`](./02-tariff-catalog-and-app-seats-lifecycle.md) | ~27 KB | `tariff-catalog.v2.json`, `EntitlementSnapshot v2`, `ADR-N39` (`pool_epoch`, `transferAppSeat`, 14д `read_only_excess`) | `E6.4`, `E6.6` |
| **S05.3** | [`03-price-calculator-formulas-and-golden-vectors.md`](./03-price-calculator-formulas-and-golden-vectors.md) | ~37 KB | Формулы `TariffPriceCalculator` на `brick/math` (НДС по Гамильтону, 0 `float`) и 6 золотых векторов | `E6.5` |
