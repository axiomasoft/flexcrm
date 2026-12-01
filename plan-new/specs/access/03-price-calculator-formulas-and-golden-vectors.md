# S05.3 — Математика `TariffPriceCalculator` (`brick/math`, НДС по Гамильтону) и 6 золотых тестовых векторов

> **Модульный срез спецификации:** [`../S05-ACCESS-FLS-TARIFF-CATALOG-AND-CALCULATOR.md`](../S05-ACCESS-FLS-TARIFF-CATALOG-AND-CALCULATOR.md) · **Верховная конституция:** [`../../DECISIONS.md`](../../DECISIONS.md)
> *Файл выделен для точечного чтения агентом-исполнителем без загрузки монолитной спецификации.*

---

## 5. Математика `TariffPriceCalculator` на `BigRational`, оркестрация `Tariffler` / `Commerz` / `Billium` и 6 золотых тестовых векторов PHPUnit

### 5.1. Полные формулы точной рациональной арифметики (`brick/math`, 0 `float`)

Все расчёты выполняются строго в `Brick\Math\BigRational` (промежуточные значения) и `Brick\Math\BigInteger` (финальные суммы в копейках / минорных единицах). Любое использование `float`/`double` в `modules/central/Billing` запрещено неигнорируемым правилом PHPStan.

#### Формула 1 — Месячная база компонента $M_i(q_i) \in \mathbb{Z}_{\ge 0}$ (копейки без НДС)
Для количества $q_i \in [q_{\min}, q_{\max}]$ (кратного `unit_step`), абонентской базы $F_i = \text{flat\_fee\_minor} \in \mathbb{Z}_{\ge 0}$ и упорядоченных непересекающихся ступеней `cp_price_bands` $[a_b, b_b]$ (GiST `EXCLUDE`) со ставкой $u_b \in \mathbb{Z}_{\ge 0}$:

$$M_i(q_i) = \begin{cases} F_i + \displaystyle\sum_{b:\, a_b \le q_i} \bigl(\min(q_i, b_b) - a_b + 1\bigr) \cdot u_b, & \text{tier\_mode} = \texttt{graduated} \\[8pt] F_i + q_i \cdot u_1, & \text{tier\_mode} = \texttt{flat\_unit} \\[6pt] F_i + q_i \cdot u_{b^*}, \quad q_i \in [a_{b^*}, b_{b^*}], & \text{tier\_mode} = \texttt{volume} \\[6pt] F_i, & \text{tier\_mode} = \texttt{none} \end{cases}$$

#### Формула 2 — Дисконтированная стоимость полного расчётного цикла $P_{\text{cycle}}(i) \in \mathbb{Q}$ (`BigRational`)
Пусть $m \in \{1, 3, 12\}$ (`monthly`, `quarterly`, `annual`), скидка цикла $d_{\text{cycle}} \in \{0, 500, 1500\}$ б.п., скидка бандла вертикалей $d_{\text{bundle}}(i) \in [0, 5000]$ б.п. (применяется только к компонентам, проходящим `eligible_slot_pattern = '^app:'`: `500` б.п. при $\ge 2$ различных `app:*`, `1000` б.п. при $\ge 3$):
- Для **`ratable_over_period`**:
  $$P_{\text{cycle}}(i) = M_i(q_i) \cdot m \cdot \frac{10000 - d_{\text{bundle}}(i)}{10000} \cdot \frac{10000 - d_{\text{cycle}}}{10000} \in \mathbb{Q}$$
- Для **`upon_consumption`** (`pack:ai_credits_*`):
  $$P_{\text{cycle}}(i) = M_i(q_i) \in \mathbb{Z}_{\ge 0} \quad \text{(без } m,\; d_{\text{bundle}},\; d_{\text{cycle}}\text{)}$$

#### Формула 3 — Co-Terming, посекундная прорация и правило оплаченного дебета
Все `ratable_over_period` компоненты аккаунта выравниваются на единый интервал цикла $[T_{\text{start}}, T_{\text{end}})$ в UTC (точный подсчёт секунд учитывает 28/29/30/31-дневные месяцы и високосные 366-дневные годы `31 622 400 s`). Для момента изменения $t_{\text{eff}} \in [T_{\text{start}}, T_{\text{end}})$:

$$f_{\text{rem}} = \frac{\operatorname{epoch}(T_{\text{end}}) - \operatorname{epoch}(t_{\text{eff}})}{\operatorname{epoch}(T_{\text{end}}) - \operatorname{epoch}(T_{\text{start}})} \in \mathbb{Q} \cap (0, 1]$$

Для каждого изменяемого компонента $i$:
1. **Если `revenue_recognition = 'ratable_over_period'`** (все прорационные строки помечаются `discountable = false` для `Commerz\Promotions`):
   - **Кредит неиспользованного времени (строго от фактически оплаченного/выставленного дебета $D_{\text{billed}, i}$):**
     - Если предыдущий счёт периода **оплачен** (`settled`) или гарантирован акцептованным `billium_b2b_net_terms`:
       $$x_i^{\text{credit}} = - D_{\text{billed}, i} \cdot f_{\text{rem}} \in \mathbb{Q}_{\le 0}$$
     - Если предыдущий счёт **не оплачен** (`unpaid` / `pending`): счёт аннулируется (`void`), **кредит не начисляется** ($x_i^{\text{credit}} = 0$, исключение фантомного кредита!).
   - **Новый дебет на остаток цикла:**
     $$x_i^{\text{debit}} = + P_{\text{cycle}}^{\text{new}}(i) \cdot f_{\text{rem}} \in \mathbb{Q}_{\ge 0}$$
2. **Если `revenue_recognition = 'upon_consumption'`:** прорация **не применяется**:
   $$x_i = + P_{\text{cycle}}^{\text{new}}(i)$$

#### Формула 4 — Коммерческое округление `round_half_up`, математический пол к $-\infty$ и метод наибольших остатков Гамильтона (с точным tie-break)

Для рационального вектора строк $\{(k_i, x_i)\}_{i=1}^m$, где $x_i = n_i / d_i \in \mathbb{Q}$ ($d_i > 0$, несократимая дробь `BigRational::simplified()`):

1. **Коммерческое округление (`ROUND_HALF_UP`, половина от нуля для знаковых сумм):**
   $$\operatorname{round\_half\_up}\!\left(\frac{N}{D}\right) = \begin{cases} \left\lfloor \dfrac{N}{D} \right\rfloor + \mathbb{I}\!\left[2 (N \bmod D) \ge D\right], & N \ge 0 \\[6pt] -\operatorname{round\_half\_up}\!\left(\dfrac{-N}{D}\right), & N < 0 \end{cases}$$
2. **Точный итог нетто:**
   $$T_{\text{net}} = \operatorname{round\_half\_up}\!\left(\sum_{i=1}^m x_i\right) \in \mathbb{Z}$$
3. **Математический пол к $-\infty$ поверх `BigInteger::quotientAndRemainder($n_i, $d_i)`** *(устраняет баг усечения к нулю у отрицательных кредитов!)*:
   $$[q_i, r_i] = \text{quotientAndRemainder}(n_i, d_i)$$
   $$\lfloor x_i \rfloor = \begin{cases} q_i - 1, & n_i < 0 \land r_i \neq 0 \\ q_i, & \text{иначе} \end{cases}, \qquad \rho_i = x_i - \lfloor x_i \rfloor = \begin{cases} \dfrac{r_i + d_i}{d_i}, & n_i < 0 \land r_i \neq 0 \\[6pt] \dfrac{r_i}{d_i}, & \text{иначе} \end{cases} \in [0, 1)$$
4. **Число распределяемых копеек дефицита:**
   $$K = T_{\text{net}} - \sum_{i=1}^m \lfloor x_i \rfloor \in \{0, 1, \dots, m\}$$
5. **Детерминированный компаратор сортировки и tie-break метода Гамильтона:**
   Строки сортируются по строгому полному порядку:
   $$\text{Key}(i) = \bigl(\underbrace{\rho_i}_{\text{DESC}},\; \underbrace{|x_i|}_{\text{DESC}},\; \underbrace{k_i\ \text{(ASCII byte order } \texttt{strcmp}\text{)}}_{\text{ASC}}\bigr)$$
   Первым $K$ строкам в этом порядке добавляется $+1$ копейка:
   $$\text{net}_i = \lfloor x_i \rfloor + \mathbb{I}[\operatorname{rank}(i) < K]$$
   > Поскольку $k_i$ (`lineKey`) уникален в пределах котировки, порядок **строго детерминирован** и не зависит от порядка ключей в входном массиве PHP.

#### Формула 5 — НДС 22% (425-ФЗ с 01.01.2026), Реестр ПО (149-2-26), УСН 5% / 7% и метод Гамильтона для налога

Пусть $S_{\text{tax}} \subseteq \{1 \dots m\}$ — множество строк, облагаемых НДС по ставке $R \in \{0, 5, 7, 22\}$ (`vat_exempt_149_2_26` / `vat_0` / `usn_no_vat` $\Rightarrow R = 0$; `usn_vat_5` $\Rightarrow R = 5$; `usn_vat_7` $\Rightarrow R = 7$; `vat_22` $\Rightarrow R = 22$):
1. Налоговая база: $T_{\text{net}}^{\text{taxable}} = \sum_{i \in S_{\text{tax}}} \text{net}_i$.
2. Точный итоговый налог:
   $$T_{\text{vat}} = \operatorname{round\_half\_up}\!\left(T_{\text{net}}^{\text{taxable}} \cdot \frac{R}{100}\right) \in \mathbb{Z}$$
3. Построчный налог $\text{vat}_i$ для $i \in S_{\text{tax}}$ вычисляется применением **того же алгоритма Гамильтона** (`allocateSignedRationals`) к вектору рациональных значений $v_i = \text{net}_i \cdot \frac{R}{100}$ (для $i \notin S_{\text{tax}}$: $\text{vat}_i = 0$).
4. Брутто по каждой строке и итог:
   $$\forall i:\ \text{gross}_i = \text{net}_i + \text{vat}_i, \qquad T_{\text{gross}} = T_{\text{net}} + T_{\text{vat}} = \sum_{i=1}^m \text{gross}_i$$

**Гарантируемые бухгалтерские инварианты (ФЛК XML УПД 5.03 / УКД 5.02 и ККТ 54-ФЗ):**
$$\sum_{i=1}^m \text{net}_i \equiv T_{\text{net}}, \qquad \sum_{i=1}^m \text{vat}_i \equiv T_{\text{vat}}, \qquad \sum_{i=1}^m \text{gross}_i \equiv T_{\text{gross}} \qquad (\mathbf{0}\text{ коп. дрейфа})$$

#### Формула 6 — Multi-Seller расщепление (`Commerz` `OrderGroup #2..N` для партнёров) и 15-минутный `quote_jcs_hash`
- Для `OrderGroup #1` (FlexCRM + 1st-party вертикали + `iFina` / `aifina`): `RevenueShareBps = 0` (единый счёт, без комиссии).
- Для `OrderGroup #2..N` (`verified_partner`):
  $$\text{PlatformFeeMinor}_i = \operatorname{round\_half\_up}\!\left(\text{net}_i \cdot \frac{\text{RevenueShareBps}}{10000}\right), \qquad \text{PartnerNetMinor}_i = \text{net}_i - \text{PlatformFeeMinor}_i$$
- **Фиксация котировки (`entitlements.cp_pricing_quotes`):** `quote_jcs_hash = sha256(RFC8785-JCS(canonicalQuotePayload))`, `expires_at = now() + 15 minutes`, `base_revision_id`. Атомарное потребление `consumeLockedQuote()` проверяет `status = 'locked' AND expires_at > now() AND quote_jcs_hash = $hash AND base_revision_id = $currentRev`, иначе → `409 billing.pricing_quote_expired_or_stale`.

---

### 5.2. Матрица реальных SPI `Tariffler` / `Commerz` / `Billium` / `ControLLM` (`.private-vendor/*`)

| Вендорный пакет | Реальные верифицированные SPI (`01-live-private-vendor-spi-catalog.md`) | Роль в `modules/central/Billing` и `Entitlements` |
|---|---|---|
| **`axiomasoft/tariffler`** + `tariffler-quotas` + `tariffler-sponsorship` | `Tariffler\Core\Contracts\AuthorityVerifier`, `CoverageContributor`, `FeatureEvaluator`; `Tariffler\Quotas\Contracts\BillableFeed`, `BillingRouteSupport`, `DeliveryEvidence`, `MeterDefinition` | Гранты (`trf_grants`), ревизии (`trf_assignment_revisions`), заморозки (`trf_grant_freezes`), 14-дневный триал (`trial_sponsored`), выпуск Ed25519 `EntitlementSnapshot v2`. Коннект строго `'control_plane'`. |
| **`axiomasoft/commerz`** + `catalog`, `pricing`, `promotions`, `sales`, `b2b` *(без `commerz-subscriptions`!)* | `Commerz\Catalog\Products\Contracts\Products`, `Variants`, `StorefrontProjection`; `Commerz\Ports\Prices\Contracts\PriceResolver`, `DigitalDeliveryPort`; `Commerz\B2b\Quotes\Contracts\B2bQuotes`, `OrderPlacementPort`, `CreditAccounts`, `CreditLimitValidator`; `Commerz\Outbox\Contracts\Outbox` | Витрина SKU, корзина апгрейда, промокоды (`discountable = true` only), B2B-согласования и Multi-Seller `OrderGroup #1 / #2..N`. |
| **`axiomasoft/billium-core`** + `ledger`, `rating`, `schedule`, `documents`, `execution`, `collection` | `Billium\Contracts\Contracts\MoneyMath`; `Billium\Core\Contracts\Runner\OperationRunner`; `Billium\Documents\Contracts\DocumentFinalizationService`, `DocumentCorrectionService`, `DocumentTaxArithmetic`, `DocumentTaxSnapshotPort`, `LegalDocumentIssuer`; `Billium\Collection\Contracts\DunningCaseService`, `DunningPolicyService`, `ConsentBindingService`; `Billium\Execution\Contracts\AuthorizationCommands`, `DispatchEgress`, `CallbackCustody` | AR-биллинг (`billium_ar`, `billium_b2b_net_terms`), dunning (при просрочке B2B-аддона откатывается только его ревизия), фискализация 54-ФЗ (Предоплата 100% → Полный расчёт тег 1215), УПД 5.03 и УКД 5.02, Outbox `SubledgerJournalReadyV1` → `iFina`. |
| **`axiomasoft/controllm`** + `controllm-tariffler` | `ControLLM\Contracts\Contracts\IssuerSignatureVerifier`, `QuotaDebitPort`, `RateCardRepository`, `ReceiptPolicy`, `UsageNormalizer`; `ControLLM\Tariffler\TarifflerScopeResolver` | Начисление и 2-фазное списание `pack:ai_credits_*` (`upon_consumption`), сверка неизрасходованного остатка перед возвратом. |

---

### 5.3. Шесть золотых тестовых векторов в копейках для PHPUnit (`TariffPriceCalculator`)

> Все 6 векторов верифицированы в точной рациональной арифметике (`0` `float`) и покрывают: (1) эталонный mid-cycle upgrade + НДС 22% + подавление дрейфа `+1` коп., (2) прогрессивные ступени + 10% бандл + 15% годовая скидка + смешанный налог 149-2-26/22%, (3) все 3 уровня tie-break Гамильтона, (4) знаковый отрицательный даунгрейд с `floor -> -∞` и УКД 5.02, (5) високосный 366-дневный год + УСН 5% + не-прорируемый `upon_consumption` пакет, (6) аннулирование неоплаченного счёта (0 кредита) + Multi-Seller расщепление.

#### Вектор 1 (`GV-01`): Эталонный Mid-Cycle Co-Terming апгрейд + НДС 22% ($f_{\text{rem}} = 3331/6480$, подавление дрейфа `+1` коп.)

- **Вход:** 30-дневный цикл (`2 592 000 s`), остаток `1 332 400 s` (`15d 10h 06m 40s`), $f_{\text{rem}} = \frac{1\,332\,400}{2\,592\,000} = \frac{3331}{6480}$, налоговый режим `vat_22` (22%).
- **Сравнение с наивным `ROUND_HALF_UP`:** наивная сумма = `1 855 697` коп. (**+1 коп. дрейфа** на строке `debit:app:accounting` `529 464.5062`).
- **Метод Гамильтона (Нетто):** $\sum \lfloor x_i \rfloor = 1\,855\,693$, точная сумма $\frac{150\,311\,375}{81} = 1\,855\,695\frac{80}{81} \Rightarrow T_{\text{net}} = \mathbf{1\,855\,696}$, $K = 3$. Топ-3 остатка: **`79/81`**, **`68/81`**, **`50/81`**.
- **Метод Гамильтона (НДС 22%):** $1\,855\,696 \times \frac{22}{100} = 408\,253{,}12 \Rightarrow T_{\text{vat}} = \mathbf{408\,253}$, $\sum \lfloor v_i \rfloor = 408\,251$, $K_{\text{vat}} = 2$ (топ-2 остатка: `21/25 = 42/50`, `31/50`).
- **Итог брутто:** **`2 263 949` коп.** (`22 639,49 ₽`).

| `lineKey` | База цикла (коп.) | Точное $x_i$ (`BigRational`) | $\lfloor x_i \rfloor$ | $\rho_i$ | Нетто `net_i` | Наивн. | Точный НДС $v_i$ | НДС `vat_i` | Брутто `gross_i` |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| `credit:plan:base` | `-2 953 600` | `-122 980 520 / 81` | `-1 518 279` | **`79/81`** (`+1`) | `-1 518 278` | `-1 518 278` | `-8 350 529 / 25` | `-334 021` (`+1`) | `-1 852 299` |
| `credit:app:construction` | `-475 600` | `-19 802 795 / 81` | `-244 479` | `4/81` | `-244 479` | `-244 479` | `-2 689 269 / 50` | `-53 785` (`+1`) | `-298 264` |
| `debit:plan:base` | `+4 810 000` | `200 276 375 / 81` | `2 472 547` | **`68/81`** (`+1`) | `2 472 548` | `2 472 548` | `13 599 014 / 25` | `543 960` | `3 016 508` |
| `debit:app:construction` | `+1 199 200` | `49 931 690 / 81` | `616 440` | **`50/81`** (`+1`) | `616 441` | `616 441` | `6 780 851 / 50` | `135 617` | `752 058` |
| `debit:app:accounting` | `+1 030 000` | `42 886 625 / 81` | `529 464` | `41/81` | `529 464` | `529 465` *(дрейф!)* | `2 912 052 / 25` | `116 482` | `645 946` |
| **ИТОГО** | **`3 610 000`** | **`150 311 375 / 81`** | **`1 855 693`** | **`K = 3`** | **`1 855 696`** | **`1 855 697`** | **`408 253,12`** | **`408 253`** | **`2 263 949`** |

---

#### Вектор 2 (`GV-02`): Годовая подписка (100 мест `graduated` + 4 приложения 10% бандл + 15% годовая скидка + смешанный налог 149-2-26 и 22%)

- **Вход:** `billing_cycle = annual` ($m = 12$, $d_{\text{cycle}} = 1500$ б.п.), 4 различных `app:*` ($\ge 3 \Rightarrow d_{\text{bundle}} = 1000$ б.п. строго на `app:*`).
  - `plan:base` (`graduated`, 100 мест): $10 \cdot 79\,000 + 40 \cdot 69\,000 + 50 \cdot 59\,000 = 6\,500\,000$ коп./мес.
  - `app:construction` (10 мест $\times 149\,000 = 1\,490\,000$ коп./мес.); `app:accounting` (`hybrid`: $490\,000 + 2 \cdot 199\,000 = 888\,000$ коп./мес.); `app:hospitality` (15 $\times 99\,000 = 1\,485\,000$ коп./мес.); `app:construction_external` (20 $\times 29\,000 = 580\,000$ коп./мес.); `addon:storage_10gb` (5 $\times 35\,000 = 175\,000$ коп./мес.).
  - `pack:ai_credits_1m` (`upon_consumption`, qty = 2 $\times 250\,000 = 500\,000$ коп., без множителя цикла и скидок, облагается НДС 22%; лицензии ПО — `vat_exempt_149_2_26`, 0% НДС).

| `lineKey` | Мес. база $M_i$ | Множ. / Скидки | Нетто `net_i` | Налоговый режим | НДС `vat_i` | Брутто `gross_i` |
|---|---:|---|---:|---|---:|---:|
| `cycle:plan:base` | `6 500 000` | $\times 12 \times 0{,}85$ | `66 300 000` | `vat_exempt_149_2_26` | `0` | `66 300 000` |
| `cycle:app:construction` | `1 490 000` | $\times 12 \times 0{,}90 \times 0{,}85$ | `13 678 200` | `vat_exempt_149_2_26` | `0` | `13 678 200` |
| `cycle:app:accounting` | `888 000` | $\times 12 \times 0{,}90 \times 0{,}85$ | `8 151 840` | `vat_exempt_149_2_26` | `0` | `8 151 840` |
| `cycle:app:hospitality` | `1 485 000` | $\times 12 \times 0{,}90 \times 0{,}85$ | `13 632 300` | `vat_exempt_149_2_26` | `0` | `13 632 300` |
| `cycle:app:construction_external` | `580 000` | $\times 12 \times 0{,}90 \times 0{,}85$ | `5 324 400` | `vat_exempt_149_2_26` | `0` | `5 324 400` |
| `cycle:addon:storage_10gb` | `175 000` | $\times 12 \times 0{,}85$ | `1 785 000` | `vat_exempt_149_2_26` | `0` | `1 785 000` |
| `pack:ai_credits_1m` | `500 000` | `upon_consumption` ($\times 1$) | `500 000` | `vat_22` (22%) | `110 000` | `610 000` |
| **ИТОГО** | — | — | **`109 371 740`** | **Смешанный** | **`110 000`** | **`109 481 740`** |

---

#### Вектор 3 (`GV-03`): Детерминированный 3-уровневый Tie-Break Гамильтона (`\rho_i DESC, |x_i| DESC, lineKey ASC`) + НДС 22%

- **Цель:** доказать порядок разрешения ничьей при одинаковом дробном остатке $\rho_i = 1/3$ у 3 строк (из них 2 имеют одинаковый $|x_i|$).
- **Нетто:** $\sum \lfloor x_i \rfloor = 200\,000$, точная сумма $200\,001\frac{2}{3} \Rightarrow T_{\text{net}} = \mathbf{200\,002}$, $K = 2$ (наивная сумма даёт `200 001` — дрейф **`-1` коп.**!).
  - 1-я копейка → `debit:plan:base` ($\rho = 2/3 > 1/3$).
  - 2-я копейка → среди `alpha`, `beta`, `gamma` (у всех $\rho = 1/3$): `gamma` отсеивается по $|x_i|$ (`30 001/3 < 150 001/3`); между `alpha` и `beta` (равны $\rho$ и $|x_i|$) по `lineKey ASC` выигрывает **`debit:app:alpha`**.
- **НДС 22%:** $200\,002 \times \frac{22}{100} = 44\,000{,}44 \Rightarrow T_{\text{vat}} = \mathbf{44\,000}$, $\sum \lfloor v_i \rfloor = 44\,000$, $K_{\text{vat}} = 0$.

| `lineKey` | Точное $x_i$ | $\lfloor x_i \rfloor$ | $\rho_i$ | Причина победы/проигрыша | Нетто `net_i` | НДС `vat_i` | Брутто `gross_i` |
|---|---:|---:|---:|---|---:|---:|---:|
| `debit:plan:base` | `270 002 / 3` | `90 000` | **`2/3`** | Уровень 1 ($\rho_i$ DESC) → `+1` | `90 001` | `19 800` | `109 801` |
| `debit:app:alpha` | `150 001 / 3` | `50 000` | **`1/3`** | Уровень 2 (`|x_i|`) + Уровень 3 (`alpha < beta`) → `+1` | `50 001` | `11 000` | `61 001` |
| `debit:app:beta` | `150 001 / 3` | `50 000` | `1/3` | Проигрывает `alpha` на уровне 3 | `50 000` | `11 000` | `61 000` |
| `debit:app:gamma` | `30 001 / 3` | `10 000` | `1/3` | Проигрывает по `|x_i|` на уровне 2 | `10 000` | `2 200` | `12 200` |
| **ИТОГО** | **`600 005 / 3`** | **`200 000`** | **`K = 2`** | — | **`200 002`** | **`44 000`** | **`244 002`** |

---

#### Вектор 4 (`GV-04`): Знаковый отрицательный Mid-Cycle даунгрейд (`floor -> -∞`, високосный февраль $f_{\text{rem}} = 19/29$, НДС 22%, УКД 5.02)

- **Вход:** високосный февраль (29 дней), даунгрейд на 10-й день ($f_{\text{rem}} = \frac{19}{29}$): `app:construction` 10 → 5 мест (кредит `-1 490 000`, новый дебет `+745 000`), отключение `app:hospitality` 15 → 0 мест (кредит `-1 485 000`), `vat_22`.
- **Ловушка PHP `quotientAndRemainder`:** для `-28 310 000 / 29 = -976 206 - 26/29` усечение к нулю дало бы `-976 206`, но математический пол к $-\infty$ даёт $\lfloor x \rfloor = \mathbf{-976\,207}$ и $\rho = \mathbf{3/29}$.
- **Нетто:** $\sum \lfloor x_i \rfloor = -1\,461\,036$, точная сумма $-\frac{42\,370\,000}{29} = -1\,461\,034\frac{14}{29} \Rightarrow T_{\text{net}} = \mathbf{-1\,461\,034}$, $K = 2$ (наивная сумма дала бы `-1 461 035` — дрейф **`-1` коп.**!).
- **НДС 22%:** $-1\,461\,034 \times \frac{22}{100} = -321\,427{,}48 \Rightarrow T_{\text{vat}} = \mathbf{-321\,427}$, $\sum \lfloor v_i \rfloor = -321\,429$, $K_{\text{vat}} = 2$. Отрицательный итог `-1 782 461` коп. зачисляется на внутренний баланс (УКД 5.02, чек ККТ 54-ФЗ не пробивается).

| `lineKey` | Точное $x_i$ | $\lfloor x_i \rfloor$ (к $-\infty$) | $\rho_i$ | Нетто `net_i` | Точный НДС $v_i$ | $\lfloor v_i \rfloor$ | НДС `vat_i` | Брутто `gross_i` |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| `credit:app:construction` | `-28 310 000 / 29` | `-976 207` | `3/29` | `-976 207` | `-10 738 277 / 50` | `-214 766` | `-214 765` (`+1`) | `-1 190 972` |
| `debit:app:construction` | `+14 155 000 / 29` | `488 103` | **`13/29`** (`+1`) | `488 104` | `+2 684 572 / 25` | `107 382` | `107 383` (`+1`) | `595 487` |
| `credit:app:hospitality` | `-28 215 000 / 29` | `-972 932` | **`28/29`** (`+1`) | `-972 931` | `-10 702 241 / 50` | `-214 045` | `-214 045` | `-1 186 976` |
| **ИТОГО** | **`-42 370 000 / 29`** | **`-1 461 036`** | **`K = 2`** | **`-1 461 034`** | **`-321 427,48`** | **`-321 429`** | **`-321 427`** | **`-1 782 461`** |

---

#### Вектор 5 (`GV-05`): Високосный 366-дневный год (`[2028-01-01, 2029-01-01)`) + `upon_consumption` пакет + УСН НДС 5%

- **Вход:** годовой период `31 622 400 s` (366 дней), подключение `2028-07-01T12:00:00Z` (осталось `183.5` дня = `15 854 400 s`, $f_{\text{rem}} = \frac{15\,854\,400}{31\,622\,400} = \frac{367}{732}$), режим `usn_vat_5` (5%).
  - `debit:app:accounting` (годовая база с 15% скидкой: $888\,000 \times 12 \times 0{,}85 = 9\,057\,600$ коп., прорируется).
  - `debit:addon:storage_10gb` (годовая база с 15% скидкой: $105\,000 \times 12 \times 0{,}85 = 1\,071\,000$ коп., прорируется).
  - `pack:ai_credits_1m` (`upon_consumption`: $250\,000$ коп., **НЕ прорируется**, $f = 1$).

| `lineKey` | Точное $x_i$ | $\lfloor x_i \rfloor$ | $\rho_i$ | Нетто `net_i` | Точный НДС 5% $v_i$ | НДС `vat_i` | Брутто `gross_i` |
|---|---:|---:|---:|---:|---:|---:|---:|
| `debit:app:accounting` | `277 011 600 / 61` | `4 541 173` | **`47/61`** (`+1`) | `4 541 174` | `2 270 587 / 10` | `227 059` (`+1`) | `4 768 233` |
| `debit:addon:storage_10gb` | `32 754 750 / 61` | `536 963` | `7/61` | `536 963` | `536 963 / 20` | `26 848` | `563 811` |
| `pack:ai_credits_1m` | `250 000` | `250 000` | `0` | `250 000` | `12 500` | `12 500` | `262 500` |
| **ИТОГО** | **`325 016 350 / 61`** | **`5 328 136`** | **`K = 1`** | **`5 328 137`** | **`266 406,85`** | **`266 407`** | **`5 594 544`** |

---

#### Вектор 6 (`GV-06`): Неоплаченный предыдущий счёт (`void`, 0 кредита) + Multi-Seller расщепление (`OrderGroup #2`, 20% комиссия) + НДС 22%

- **Вход:** 31-дневный месяц (`Январь`), осталось 14 дней ($f_{\text{rem}} = \frac{14}{31}$). Предыдущий счёт `plan:base` **не оплачен** (`unpaid` → аннулируется `void`, $D_{\text{billed}} = 0$, кредит = **`0`**!).
  - `OrderGroup #1` (FlexCRM): `debit:plan:base` (10 мест $\times 79\,000 = 790\,000$ коп.).
  - `OrderGroup #2` (`verified_partner`, `revenue_share_bps = 2000` = 20%): `debit:app:partner_telephony` (10 мест $\times 45\,000 = 450\,000$ коп.).
- **Расщепление партнёра (`OrderGroup #2`):** `LineNet = 203 226` коп. $\Rightarrow$ `PlatformFeeMinor = round_half_up(203 226 * 2000 / 10000) = round_half_up(40 645,2) = 40 645` коп., `PartnerNetMinor = 203 226 - 40 645 = 162 581` коп. (`40 645 + 162 581 === 203 226`).

| `lineKey` | `OrderGroup` | Точное $x_i$ | $\lfloor x_i \rfloor$ | $\rho_i$ | Нетто `net_i` | НДС 22% `vat_i` | Брутто `gross_i` |
|---|---|---:|---:|---:|---:|---:|---:|
| `credit:plan:base` *(unpaid → void)* | `#1` | `0` | `0` | `0` | `0` | `0` | `0` |
| `debit:plan:base` | `#1` | `11 060 000 / 31` | `356 774` | `6/31` | `356 774` | `78 490` | `435 264` |
| `debit:app:partner_telephony` | `#2` (20%) | `6 300 000 / 31` | `203 225` | **`25/31`** (`+1`) | `203 226` | `44 710` (`+1`) | `247 936` |
| **ИТОГО** | — | **`17 360 000 / 31`** | **`559 999`** | **`K = 1`** | **`560 000`** | **`123 200`** | **`683 200`** |

---

### 5.4. Эталонный каркас PHPUnit-теста (`TariffPriceCalculatorGoldenVectorsTest`)

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Tests\Unit;

use Brick\Math\BigRational;
use FlexCrm\Modules\Billing\Application\Contracts\MoneyAmount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TariffPriceCalculatorGoldenVectorsTest extends TestCase
{
    /**
     * @param array<string, BigRational> $rationalNetMinor
     * @param array<string, int>         $expectedNet
     * @param list<string>               $taxableKeys
     * @param array<string, int>         $expectedVat
     */
    #[DataProvider('goldenVectorsProvider')]
    public function testHamiltonSignedAllocationAndVatInvariants(
        array $rationalNetMinor,
        array $expectedNet,
        int $expectedTotalNet,
        int $vatRatePercent,
        array $taxableKeys,
        array $expectedVat,
        int $expectedTotalVat,
        int $expectedTotalGross,
    ): void {
        $allocatedNet = MoneyAmount::allocateSignedRationals($rationalNetMinor, 'RUB');

        $netSum = 0;
        foreach ($expectedNet as $key => $expectedMinor) {
            self::assertSame($expectedMinor, $allocatedNet[$key]->minor->toInt(), "Net mismatch for {$key}");
            $netSum += $allocatedNet[$key]->minor->toInt();
        }
        self::assertSame($expectedTotalNet, $netSum, 'Zero-drift invariant: sum(net_i) === T_net');

        $vatInputs = [];
        foreach ($taxableKeys as $key) {
            $vatInputs[$key] = BigRational::of($allocatedNet[$key]->minor)
                ->multipliedBy($vatRatePercent)
                ->dividedBy(100);
        }

        $allocatedVat = $vatRatePercent > 0 && $vatInputs !== []
            ? MoneyAmount::allocateSignedRationals($vatInputs, 'RUB')
            : [];

        $vatSum = 0;
        foreach ($expectedVat as $key => $expectedVatMinor) {
            $actualVat = isset($allocatedVat[$key]) ? $allocatedVat[$key]->minor->toInt() : 0;
            self::assertSame($expectedVatMinor, $actualVat, "VAT mismatch for {$key}");
            $vatSum += $actualVat;
        }
        self::assertSame($expectedTotalVat, $vatSum, 'Zero-drift invariant: sum(vat_i) === T_vat');
        self::assertSame($expectedTotalGross, $netSum + $vatSum, 'Zero-drift invariant: T_gross === T_net + T_vat');
    }

    /** @return iterable<string, array<string, mixed>> */
    public static function goldenVectorsProvider(): iterable
    {
        $f1 = BigRational::of('3331/6480');
        yield 'GV-01 mid-cycle upgrade + VAT 22% (zero drift vs naive +1 kop)' => [
            'rationalNetMinor' => [
                'credit:plan:base'        => BigRational::of(-2953600)->multipliedBy($f1),
                'credit:app:construction' => BigRational::of(-475600)->multipliedBy($f1),
                'debit:plan:base'         => BigRational::of(4810000)->multipliedBy($f1),
                'debit:app:construction'  => BigRational::of(1199200)->multipliedBy($f1),
                'debit:app:accounting'    => BigRational::of(1030000)->multipliedBy($f1),
            ],
            'expectedNet' => [
                'credit:plan:base'        => -1518278,
                'credit:app:construction' => -244479,
                'debit:plan:base'         => 2472548,
                'debit:app:construction'  => 616441,
                'debit:app:accounting'    => 529464,
            ],
            'expectedTotalNet'   => 1855696,
            'vatRatePercent'     => 22,
            'taxableKeys'        => ['credit:plan:base', 'credit:app:construction', 'debit:plan:base', 'debit:app:construction', 'debit:app:accounting'],
            'expectedVat'        => [
                'credit:plan:base'        => -334021,
                'credit:app:construction' => -53785,
                'debit:plan:base'         => 543960,
                'debit:app:construction'  => 135617,
                'debit:app:accounting'    => 116482,
            ],
            'expectedTotalVat'   => 408253,
            'expectedTotalGross' => 2263949,
        ];

        yield 'GV-02 annual 100-seat graduated + 4-app 10% bundle + 15% cycle + mixed 149-2-26 & 22%' => [
            'rationalNetMinor' => [
                'cycle:plan:base'                 => BigRational::of(66300000),
                'cycle:app:construction'          => BigRational::of(13678200),
                'cycle:app:accounting'            => BigRational::of(8151840),
                'cycle:app:hospitality'           => BigRational::of(13632300),
                'cycle:app:construction_external' => BigRational::of(5324400),
                'cycle:addon:storage_10gb'        => BigRational::of(1785000),
                'pack:ai_credits_1m'              => BigRational::of(500000),
            ],
            'expectedNet' => [
                'cycle:plan:base'                 => 66300000,
                'cycle:app:construction'          => 13678200,
                'cycle:app:accounting'            => 8151840,
                'cycle:app:hospitality'           => 13632300,
                'cycle:app:construction_external' => 5324400,
                'cycle:addon:storage_10gb'        => 1785000,
                'pack:ai_credits_1m'              => 500000,
            ],
            'expectedTotalNet'   => 109371740,
            'vatRatePercent'     => 22,
            'taxableKeys'        => ['pack:ai_credits_1m'],
            'expectedVat'        => ['pack:ai_credits_1m' => 110000],
            'expectedTotalVat'   => 110000,
            'expectedTotalGross' => 109481740,
        ];

        yield 'GV-03 Hamilton 3-level deterministic tie-break (rem DESC, |x| DESC, lineKey ASC)' => [
            'rationalNetMinor' => [
                'debit:app:gamma' => BigRational::of('30001/3'),
                'debit:app:beta'  => BigRational::of('150001/3'),
                'debit:app:alpha' => BigRational::of('150001/3'),
                'debit:plan:base' => BigRational::of('270002/3'),
            ],
            'expectedNet' => [
                'debit:app:alpha' => 50001,
                'debit:app:beta'  => 50000,
                'debit:app:gamma' => 10000,
                'debit:plan:base' => 90001,
            ],
            'expectedTotalNet'   => 200002,
            'vatRatePercent'     => 22,
            'taxableKeys'        => ['debit:app:alpha', 'debit:app:beta', 'debit:app:gamma', 'debit:plan:base'],
            'expectedVat'        => [
                'debit:app:alpha' => 11000,
                'debit:app:beta'  => 11000,
                'debit:app:gamma' => 2200,
                'debit:plan:base' => 19800,
            ],
            'expectedTotalVat'   => 44000,
            'expectedTotalGross' => 244002,
        ];

        $f4 = BigRational::of('19/29');
        yield 'GV-04 negative mid-cycle downgrade (floor -> -infinity, Feb leap 19/29, UKD 5.02)' => [
            'rationalNetMinor' => [
                'credit:app:construction' => BigRational::of(-1490000)->multipliedBy($f4),
                'debit:app:construction'  => BigRational::of(745000)->multipliedBy($f4),
                'credit:app:hospitality'  => BigRational::of(-1485000)->multipliedBy($f4),
            ],
            'expectedNet' => [
                'credit:app:construction' => -976207,
                'debit:app:construction'  => 488104,
                'credit:app:hospitality'  => -972931,
            ],
            'expectedTotalNet'   => -1461034,
            'vatRatePercent'     => 22,
            'taxableKeys'        => ['credit:app:construction', 'debit:app:construction', 'credit:app:hospitality'],
            'expectedVat'        => [
                'credit:app:construction' => -214765,
                'debit:app:construction'  => 107383,
                'credit:app:hospitality'  => -214045,
            ],
            'expectedTotalVat'   => -321427,
            'expectedTotalGross' => -1782461,
        ];

        $f5 = BigRational::of('367/732');
        yield 'GV-05 366-day leap year co-terming + upon_consumption non-prorated pack + USN 5%' => [
            'rationalNetMinor' => [
                'debit:app:accounting'     => BigRational::of(9057600)->multipliedBy($f5),
                'debit:addon:storage_10gb' => BigRational::of(1071000)->multipliedBy($f5),
                'pack:ai_credits_1m'       => BigRational::of(250000),
            ],
            'expectedNet' => [
                'debit:app:accounting'     => 4541174,
                'debit:addon:storage_10gb' => 536963,
                'pack:ai_credits_1m'       => 250000,
            ],
            'expectedTotalNet'   => 5328137,
            'vatRatePercent'     => 5,
            'taxableKeys'        => ['debit:app:accounting', 'debit:addon:storage_10gb', 'pack:ai_credits_1m'],
            'expectedVat'        => [
                'debit:app:accounting'     => 227059,
                'debit:addon:storage_10gb' => 26848,
                'pack:ai_credits_1m'       => 12500,
            ],
            'expectedTotalVat'   => 266407,
            'expectedTotalGross' => 5594544,
        ];

        $f6 = BigRational::of('14/31');
        yield 'GV-06 unpaid previous invoice void (0 credit) + partner multi-seller split + VAT 22%' => [
            'rationalNetMinor' => [
                'credit:plan:base'            => BigRational::zero(),
                'debit:plan:base'             => BigRational::of(790000)->multipliedBy($f6),
                'debit:app:partner_telephony' => BigRational::of(450000)->multipliedBy($f6),
            ],
            'expectedNet' => [
                'credit:plan:base'            => 0,
                'debit:plan:base'             => 356774,
                'debit:app:partner_telephony' => 203226,
            ],
            'expectedTotalNet'   => 560000,
            'vatRatePercent'     => 22,
            'taxableKeys'        => ['credit:plan:base', 'debit:plan:base', 'debit:app:partner_telephony'],
            'expectedVat'        => [
                'credit:plan:base'            => 0,
                'debit:plan:base'             => 78490,
                'debit:app:partner_telephony' => 44710,
            ],
            'expectedTotalVat'   => 123200,
            'expectedTotalGross' => 683200,
        ];
    }
}
```

---

### 5.5. Матрица обязательных проверок `tools/bin/gate` для спецификации S05

| Проверка | Инвариант | Критерий приёмки |
|---|---|---|
| `PermissionCatalogCompilationPassTest` | `ADR-N17`, `S13`, `S15` | 0 коллизий ключей, 0 ссылок ядра на вертикали/`aifina`, 0 `ai.*` в пользовательских ролях, 0 строковых литералов `'company_owner'`/`'company_admin'` и `SystemRoleCatalogDefinition` |
| `AzGuardSpiBindingContractTest` | `ADR-N16`, `ADR-N18`, `S21` | Контрактные тесты всех 8+ SPI против `.private-vendor/azguard`; `exemptsSuperAdmin() === false` для `TariffEntitlementRestriction` и `AppSeatEntitlementRestriction`; 0 загруженных вендорных миграций |
