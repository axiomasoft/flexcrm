<script setup lang="ts">
import { useState } from '#imports'
import { Plus, Trash2 } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { FxInputNumber, FxSelect } from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { getApiClient } from '~/core/api/clientSingleton'
import { newIdempotencyKey } from '~/core/api/httpClient'
import type {
  BillingCycle,
  StorefrontCart,
  StorefrontCatalog,
  StorefrontOrder,
  StorefrontQuote,
} from '~/core/contracts/storefront.contracts'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'
import StorefrontHistory from './StorefrontHistory.vue'
import {
  BILLING_PERIODS,
  MAX_CART_LINES,
  createDefaultCart,
  createScopeKey,
  describeStorefrontError,
  formatDateTime,
  formatMoney,
  getOrderPaymentState,
  getOrderStatusMeta,
  quoteMatchesCart,
  validateCart,
} from './storefrontHelpers'

const session = useSessionStore()
const shell = useShellStore()
const api = getApiClient().storefront

// Only the guest's choices survive the trip through /login.
const cart = useState<StorefrontCart>('storefront-cart', createDefaultCart)
const cartOwner = useState<string | null>('storefront-cart-owner', () => null)
const catalog = ref<StorefrontCatalog>()
const quote = ref<StorefrontQuote>()
const orders = ref<StorefrontOrder[]>([])
const saved = ref<StorefrontOrder>()
const loadingHistory = ref(false)
const quoting = ref(false)
const saving = ref(false)
const loggingOut = ref(false)

const historyError = ref('')
const historyNeedsAuth = ref(false)
const validationError = ref('')
const quoteError = ref('')
const quoteNeedsAuth = ref(false)
const saveError = ref('')
const saveNeedsAuth = ref(false)
const saveCanRetry = ref(false)
const saveSuggestRefresh = ref(false)
const logoutError = ref(false)

const retry = ref(0)
let requestKey: string | undefined
let scopeVersion = 0
let cartRevision = 0
let historyRequestVersion = -1
const contextKey = computed(() => createScopeKey(session))

const activeScopeLabel = computed(() => {
  const accountName = session.activeAccount?.display_name
  if (accountName && session.activeCompanyId) {
    return `${accountName} · компания ${session.activeCompanyId.slice(-8)}`
  }
  if (accountName) return accountName
  if (session.activeCompanyId) return `Компания ${session.activeCompanyId.slice(-8)}`
  return ''
})

const options = computed(() =>
  (Object.keys(BILLING_PERIODS) as BillingCycle[]).map((value) => {
    const discount = catalog.value?.cycle_discounts[value].discount_bps
    return {
      value,
      label: discount ? `${BILLING_PERIODS[value]}  −${discount / 100}%` : BILLING_PERIODS[value],
    }
  }),
)

const activeQuote = computed(() =>
  saved.value?.quote ?? (quoteMatchesCart(quote.value, cart.value, catalog.value) ? quote.value : undefined),
)
const tariffChanged = computed(() =>
  saved.value && saved.value.quote.manifest_sha256 !== catalog.value?.manifest_sha256,
)

const nowMs = ref(Date.now())
// Wake up at the next expiry, including a receipt still visible outside the history list.
watch([orders, saved], ([history, receipt], _, onCleanup) => {
  const deadlines = (receipt ? [...history, receipt] : history)
    .filter(order => order.status === 'quoted')
    .map(order => Date.parse(order.expires_at))
  let timer: ReturnType<typeof setTimeout>
  function updateTime() {
    const now = Date.now()
    nowMs.value = now
    const next = Math.min(...deadlines.filter(time => time > now))
    if (Number.isFinite(next)) timer = setTimeout(updateTime, Math.min(next - now, 2_147_483_647))
  }
  updateTime()
  onCleanup(() => clearTimeout(timer))
})

const savedMeta = computed(() => (saved.value ? getOrderStatusMeta(saved.value, nowMs.value) : null))
const savedPayment = computed(() => (saved.value ? getOrderPaymentState(saved.value, nowMs.value) : null))

const canSubmit = computed(
  () =>
    Boolean(api) &&
    session.isAuthenticated &&
    Boolean(activeQuote.value) &&
    !quoting.value &&
    !saving.value &&
    !saved.value &&
    !validationError.value &&
    !quoteError.value &&
    !loadingHistory.value &&
    !loggingOut.value,
)

function clearOwnedState(resetCart: boolean) {
  orders.value = []
  saved.value = undefined
  historyError.value = ''
  historyNeedsAuth.value = false
  saveError.value = ''
  saveNeedsAuth.value = false
  saveCanRetry.value = false
  saveSuggestRefresh.value = false
  loadingHistory.value = false
  historyRequestVersion = -1
  requestKey = undefined
  if (resetCart) {
    quote.value = undefined
    quoteError.value = ''
    quoteNeedsAuth.value = false
    validationError.value = ''
    cart.value = createDefaultCart()
  }
}

function invalidateQuoteState() {
  if (tariffChanged.value) catalog.value = undefined
  cartRevision++
  saved.value = undefined
  quote.value = undefined
  quoteError.value = ''
  quoteNeedsAuth.value = false
  saveError.value = ''
  saveNeedsAuth.value = false
  saveCanRetry.value = false
  saveSuggestRefresh.value = false
  requestKey = undefined
}

function setBillingCycle(value: BillingCycle) {
  if (saving.value || cart.value.billing_cycle === value) return
  invalidateQuoteState()
  cart.value.billing_cycle = value
}

function setLineSeats(index: number, value: number | null) {
  if (saving.value || !cart.value.lines[index]) return
  invalidateQuoteState()
  cart.value.lines[index]!.seats = value ?? 0
}

function addLine() {
  if (saving.value || !catalog.value || cart.value.lines.length >= MAX_CART_LINES) return
  const seats = catalog.value.min_qty
  invalidateQuoteState()
  cart.value.lines.push({ seats })
}

function removeLine(index: number) {
  if (saving.value || cart.value.lines.length <= 1) return
  invalidateQuoteState()
  cart.value.lines.splice(index, 1)
}

function refreshQuote() {
  if (quoting.value || saving.value) return
  invalidateQuoteState()
  retry.value++
}

watch(
  contextKey,
  (scope) => {
    const owner = session.isAuthenticated ? scope : null
    const resetCart = cartOwner.value !== null && cartOwner.value !== owner
    cartOwner.value = owner
    scopeVersion++
    clearOwnedState(resetCart)
    if (owner) {
      logoutError.value = false
      void loadHistory()
    }
  },
  { immediate: true },
)

watch(
  [cart, retry],
  (_, __, onCleanup) => {
    if (!api) return
    invalidateQuoteState()
    const currentRevision = cartRevision
    const errorMessage = validateCart(cart.value, catalog.value)
    validationError.value = errorMessage ?? ''
    if (errorMessage) {
      quoting.value = false
      return
    }

    quoting.value = true
    let stale = false
    const timer = setTimeout(
      async () => {
        try {
          const current = catalog.value ?? (await api.catalog())
          if (stale || currentRevision !== cartRevision) return
          catalog.value = current

          const catalogValidationError = validateCart(cart.value, current)
          validationError.value = catalogValidationError ?? ''
          if (catalogValidationError) {
            quoting.value = false
            return
          }

          const result = await api.preview(cart.value)
          if (stale || currentRevision !== cartRevision) return
          if (!quoteMatchesCart(result, cart.value, current)) {
            catalog.value = undefined
            quoteError.value = 'Условия расчёта изменились. Обновите тариф.'
            quoteNeedsAuth.value = false
            return
          }
          quote.value = result
        } catch (error) {
          if (stale || currentRevision !== cartRevision) return
          const desc = describeStorefrontError(error, 'Не удалось рассчитать стоимость.', 'quote')
          quoteError.value = desc.message
          quoteNeedsAuth.value = desc.needsAuth
        } finally {
          if (!stale && currentRevision === cartRevision) quoting.value = false
        }
      },
      catalog.value ? 250 : 0,
    )

    onCleanup(() => {
      stale = true
      clearTimeout(timer)
      if (currentRevision === cartRevision) quoting.value = false
    })
  },
  { immediate: true, deep: true },
)

async function loadHistory() {
  const owner = session.identity?.id
  if (!api || !session.isAuthenticated || !owner) return
  if (loadingHistory.value && historyRequestVersion === scopeVersion) return

  const scope = contextKey.value
  const version = scopeVersion
  loadingHistory.value = true
  historyRequestVersion = version
  historyError.value = ''
  historyNeedsAuth.value = false

  try {
    const result = await api.history()
    if (scope !== contextKey.value || version !== scopeVersion) return
    orders.value = result.orders
  } catch (error) {
    if (scope !== contextKey.value || version !== scopeVersion) return
    const desc = describeStorefrontError(error, 'Не удалось загрузить заказы.', 'history')
    historyError.value = desc.message
    historyNeedsAuth.value = desc.needsAuth
    if (desc.status === 401 || desc.status === 403) {
      orders.value = []
    }
  } finally {
    if (scope === contextKey.value && version === scopeVersion) {
      loadingHistory.value = false
      historyRequestVersion = -1
    }
  }
}

async function logout() {
  if (loggingOut.value || saving.value) return
  loggingOut.value = true
  logoutError.value = false
  scopeVersion++
  clearOwnedState(true)
  try {
    await session.logout()
  } catch {
    logoutError.value = true
  } finally {
    shell.resetShell()
    loggingOut.value = false
  }
}

async function save() {
  const owner = session.identity?.id
  if (!api || !session.isAuthenticated || !owner || saving.value || saved.value) return
  if (!activeQuote.value || quoting.value || validationError.value || quoteError.value) return

  const scope = contextKey.value
  const version = scopeVersion
  const revision = cartRevision
  saving.value = true
  saveError.value = ''
  saveNeedsAuth.value = false
  saveCanRetry.value = false
  saveSuggestRefresh.value = false
  requestKey ??= newIdempotencyKey()

  try {
    const order = await api.place(cart.value, requestKey)
    if (scope !== contextKey.value || version !== scopeVersion || revision !== cartRevision) return
    saved.value = order
    quote.value = undefined
    orders.value = [order, ...orders.value.filter((o) => o.order_id !== order.order_id)].slice(0, 50)
  } catch (error) {
    if (scope !== contextKey.value || version !== scopeVersion) return
    const desc = describeStorefrontError(
      error,
      'Сохранение не подтверждено. Повторите попытку.',
      'order',
    )
    saveError.value = desc.message
    saveNeedsAuth.value = desc.needsAuth
    saveCanRetry.value = desc.canRetrySameKey
    saveSuggestRefresh.value = desc.suggestRefreshQuote
    if (desc.status === 401) {
      orders.value = []
    }
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <section class="fx-storefront shop">
    <header class="sf-header">
      <h1>{{ catalog?.title_ru ?? 'Тарифы FlexCRM' }}</h1>
      <p class="sf-subtitle">
        {{
          session.isAuthenticated
            ? 'Подбор тарифа и управление заказами компании.'
            : 'Рассчитайте стоимость и войдите, чтобы сохранить заказ.'
        }}
      </p>
    </header>

    <FxAlert v-if="!api" type="info" data-test="offline-alert">
      Расчёт тарифов доступен при подключении к серверу FlexCRM.
    </FxAlert>

    <div v-else class="sf-layout">
      <div class="sf-catalog">
        <template v-if="catalog">
          <details class="sf-composition" data-test="tariff-composition">
            <summary>Состав тарифа · {{ catalog.edition }}</summary>
            <ul class="sf-composition__list">
              <li>Редакция: базовая платформа FlexCRM ({{ catalog.edition }})</li>
              <li>Мест на одну CRM: от {{ catalog.min_qty }}<template v-if="catalog.max_qty !== null"> до {{ catalog.max_qty }}</template></li>
              <li>Шаг изменения мест: {{ catalog.unit_step }}</li>
              <li>НДС: {{ catalog.vat_bps / 100 }}%</li>
              <li>
                Скидки за период:
                <template v-for="(value, idx) in (Object.keys(BILLING_PERIODS) as BillingCycle[])" :key="value">
                  <template v-if="idx > 0"> · </template>
                  {{ BILLING_PERIODS[value] }}
                  {{
                    catalog.cycle_discounts[value].discount_bps
                      ? `−${catalog.cycle_discounts[value].discount_bps / 100}%`
                      : 'без скидки'
                  }}
                </template>
              </li>
            </ul>
          </details>

          <div class="row">
            <span>Период</span>
            <FxSelect
              :value="cart.billing_cycle"
              aria-label="Период"
              class="period"
              :disabled="saving"
              :options="options"
              @update:value="(val) => setBillingCycle(val as BillingCycle)"
            />
          </div>

          <div class="lines">
            <div v-for="(line, index) in cart.lines" :key="index" class="row line" data-test="cart-line">
              <div class="line-label">
                <label :for="'crm-' + index">CRM {{ index + 1 }} · мест</label>
                <small v-if="activeQuote && activeQuote.lines[index]">
                  {{ formatMoney(activeQuote.lines[index]!.gross_minor) }}
                </small>
              </div>
              <FxInputNumber
                :value="line.seats"
                class="seats"
                :disabled="saving"
                :input-props="{ id: 'crm-' + index }"
                :min="catalog.min_qty"
                :max="catalog.max_qty ?? undefined"
                :step="catalog.unit_step"
                :precision="0"
                :clearable="false"
                :validator="(n) => n !== null && n >= catalog!.min_qty"
                @update:value="(val) => setLineSeats(index, val)"
              />
              <FxButton
                v-if="cart.lines.length > 1"
                quaternary
                circle
                :disabled="saving"
                :aria-label="'Удалить CRM ' + (index + 1)"
                @click="removeLine(index)"
              >
                <Trash2 :size="16" />
              </FxButton>
            </div>
          </div>

          <FxButton
            dashed
            block
            data-test="add-crm"
            :disabled="saving || cart.lines.length >= MAX_CART_LINES"
            @click="addLine"
          >
            <template #icon><Plus :size="16" /></template>
            Добавить CRM
          </FxButton>
        </template>
      </div>

      <aside class="sf-checkout" aria-label="Расчёт стоимости">
        <FxAlert v-if="validationError" type="warning" data-test="validation-error">
          {{ validationError }}
        </FxAlert>

        <FxAlert v-else-if="quoteError" type="error" data-test="quote-error">
          {{ quoteError }}
          <template #actions>
            <NuxtLink v-if="quoteNeedsAuth" to="/login?redirect=/storefront">Войти снова</NuxtLink>
            <FxButton
              size="small"
              secondary
              type="error"
              :disabled="quoting || saving"
              @click="refreshQuote"
            >
              Повторить
            </FxButton>
          </template>
        </FxAlert>

        <div v-else-if="activeQuote" aria-live="polite" class="summary" data-test="quote-summary">
          <div
            v-for="(line, index) in activeQuote.lines"
            :key="'sum-' + index"
            class="row summary-line"
          >
            <span>CRM {{ index + 1 }} · {{ line.seats }} мест</span>
            <span>{{ formatMoney(line.gross_minor) }}</span>
          </div>
          <div class="row summary-divider">
            <span>Без НДС</span>
            <span>{{ formatMoney(activeQuote.net_minor) }}</span>
          </div>
          <div class="row">
            <span>НДС {{ activeQuote.vat_bps / 100 }}%</span>
            <span>{{ formatMoney(activeQuote.vat_minor) }}</span>
          </div>
          <strong class="row summary-total">
            <span>Итого за {{ BILLING_PERIODS[activeQuote.billing_cycle].toLowerCase() }}</span>
            <span>{{ formatMoney(activeQuote.gross_minor) }}</span>
          </strong>
          <small v-if="!activeQuote.payment_enabled" data-test="payment-disabled">
            Онлайн-оплата пока недоступна.
          </small>
        </div>

        <small v-else role="status" data-test="quote-loading">Рассчитываем стоимость…</small>

        <template v-if="session.isAuthenticated">
          <FxAlert v-if="saveError" type="error" data-test="save-error">
            {{ saveError }}
            <template #actions>
              <NuxtLink v-if="saveNeedsAuth" to="/login?redirect=/storefront">Войти снова</NuxtLink>
              <FxButton
                v-if="saveCanRetry"
                size="small"
                secondary
                type="error"
                :loading="saving"
                :disabled="saving || quoting || !activeQuote"
                @click="save"
              >
                Повторить
              </FxButton>
              <FxButton
                v-if="saveSuggestRefresh"
                size="small"
                secondary
                :disabled="saving || quoting"
                @click="refreshQuote"
              >
                Обновить расчёт
              </FxButton>
            </template>
          </FxAlert>

          <template v-if="saved && savedMeta && savedPayment">
            <FxAlert :type="savedMeta.expired ? 'warning' : 'success'" data-test="saved-order">
              <div>Заказ № {{ saved.order_id.slice(-8) }} · {{ savedMeta.label }}</div>
              <small v-if="tariffChanged">Тариф изменился. Итог указан по сохранённому заказу.</small>
              <small v-if="savedMeta.expired">
                Срок действия расчёта истёк {{ formatDateTime(saved.expires_at) }}.
              </small>
              <small v-else>
                Расчёт действителен до {{ formatDateTime(saved.expires_at) }}.
              </small>
              <small>{{ savedPayment.label }}</small>
            </FxAlert>
            <FxButton block data-test="new-quote" :disabled="quoting" @click="refreshQuote">
              Новый расчёт
            </FxButton>
          </template>

          <div v-else class="sf-sticky-action">
            <div v-if="activeQuote" class="sf-sticky-action__total">
              <span>Итого</span>
              <strong>{{ formatMoney(activeQuote.gross_minor) }}</strong>
            </div>
            <FxButton
              block
              type="primary"
              data-test="save-order"
              :disabled="!canSubmit"
              :loading="saving"
              @click="save"
            >
              Сохранить заказ
            </FxButton>
          </div>
        </template>

        <div v-else class="sf-sticky-action sf-guest-actions">
          <div v-if="activeQuote" class="sf-sticky-action__total">
            <span>Итого</span>
            <strong>{{ formatMoney(activeQuote.gross_minor) }}</strong>
          </div>
          <div class="row sf-links">
            <NuxtLink to="/login?redirect=/storefront">Войти для заказа</NuxtLink>
            <NuxtLink to="/register">Регистрация</NuxtLink>
          </div>
        </div>
      </aside>
    </div>

    <StorefrontHistory
      v-if="api && session.isAuthenticated"
      :orders="orders"
      :now-ms="nowMs"
      :loading="loadingHistory"
      :error="historyError"
      :needs-auth="historyNeedsAuth"
      :has-active-account="Boolean(session.activeAccountId)"
      :active-scope-label="activeScopeLabel"
      @retry="loadHistory"
    />

    <footer v-if="session.isAuthenticated" class="row sf-footer">
      <div class="sf-footer__links">
        <NuxtLink v-if="session.activeAccountId" to="/">Вернуться в CRM</NuxtLink>
        <NuxtLink v-if="session.activeAccountId" to="/admin/billing">Управление подпиской</NuxtLink>
      </div>
      <FxButton text data-test="logout-button" :disabled="saving || loggingOut" @click="logout">
        Выйти
      </FxButton>
    </footer>

    <FxAlert v-if="logoutError" type="warning" data-test="logout-error">
      Сервер не подтвердил выход. Проверьте подключение.
    </FxAlert>
  </section>
</template>

<style scoped>
.shop {
  container-type: inline-size;
  display: grid;
  gap: 14px;
  color: var(--color-text);
  font-size: var(--text-sm);
}

.sf-header {
  display: grid;
  gap: 4px;
}

h1 {
  margin: 0;
  font-size: var(--text-xl);
}

.sf-subtitle {
  margin: 0;
  color: var(--color-text-muted);
  font-size: var(--text-xs);
}

.sf-layout {
  display: grid;
  gap: 16px;
}

.sf-catalog,
.sf-checkout {
  display: grid;
  gap: 12px;
  align-content: start;
}

@container (min-width: 680px) {
  .sf-layout {
    grid-template-columns: minmax(0, 1.25fr) minmax(260px, 1fr);
    align-items: start;
    gap: 24px;
  }

  .sf-checkout {
    position: sticky;
    top: 16px;
  }
}

.sf-composition {
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-page);
}

.sf-composition__list {
  margin: 0;
  padding: 0 14px 12px 28px;
  display: grid;
  gap: 4px;
  color: var(--color-text-muted);
  font-size: var(--text-xs);
}

.row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  flex-wrap: wrap;
}

.period {
  width: 60%;
  min-width: 170px;
}

.line-label {
  display: grid;
  gap: 2px;
}

.seats {
  width: 122px;
  margin-left: auto;
}

.line {
  padding: 10px 0;
  border-top: 1px solid var(--color-border);
}

.lines {
  max-height: 40dvh;
  overflow-y: auto;
}

.summary {
  display: grid;
  gap: 6px;
  padding: 14px;
  background: var(--color-bg-page);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  font-variant-numeric: tabular-nums;
}

.summary-line {
  color: var(--color-text-muted);
  font-size: var(--text-xs);
}

.summary-divider {
  padding-top: 6px;
  border-top: 1px solid var(--color-border);
}

.summary-total {
  padding-top: 4px;
}

strong {
  font-size: 16px;
}

small {
  display: block;
  color: var(--color-text-muted);
  font-size: var(--text-xs);
}

summary {
  cursor: pointer;
  padding: 8px 12px;
  font-weight: 500;
}

.sf-sticky-action {
  display: grid;
  gap: 8px;
}

.sf-sticky-action__total {
  display: none;
}

.sf-footer {
  padding-top: 10px;
  border-top: 1px solid var(--color-border);
}

.sf-footer__links {
  display: flex;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
}

@media (max-width: 767px) {
  .sf-sticky-action {
    position: sticky;
    bottom: 0;
    z-index: 5;
    padding: 10px 0 4px;
    background: var(--color-bg-elevated);
    border-top: 1px solid var(--color-border);
  }

  .sf-sticky-action__total {
    display: flex;
    align-items: center;
    justify-content: space-between;
    font-variant-numeric: tabular-nums;
  }

  .sf-sticky-action :deep(button) {
    min-height: var(--layout-touch-target, 44px);
  }
}
</style>
