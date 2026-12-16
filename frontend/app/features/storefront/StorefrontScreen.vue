<script setup lang="ts">
import { useState } from '#imports'
import { computed, ref, watch } from 'vue'
import { FxInputNumber, FxSelect } from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { Plus, Trash2 } from 'lucide-vue-next'
import { getApiClient } from '~/core/api/clientSingleton'
import { newIdempotencyKey } from '~/core/api/httpClient'
import { ApiError } from '~/core/contracts/problem.contracts'
import type {
  BillingCycle,
  StorefrontCart,
  StorefrontCatalog,
  StorefrontOrder,
  StorefrontQuote,
} from '~/core/contracts/storefront.contracts'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

const session = useSessionStore()
const shell = useShellStore()
const api = getApiClient().storefront
const periods = { monthly: 'Месяц', quarterly: 'Квартал', annual: 'Год' }
const statuses = { quoted: 'Сохранён', expired: 'Расчёт истёк', payment_pending: 'Ожидает оплаты' }
const rub = new Intl.NumberFormat('ru-RU', { style: 'currency', currency: 'RUB', minimumFractionDigits: 0 })
const money = (minor: number) => rub.format(minor / 100)
const date = (value: string) => new Date(value).toLocaleString('ru-RU', { dateStyle: 'short', timeStyle: 'short' })

// Only the guest's choices survive the trip through /login.
const cart = useState<StorefrontCart>('storefront-cart', () => ({
  billing_cycle: 'monthly',
  lines: [{ seats: 1 }],
}))
const catalog = ref<StorefrontCatalog>()
const quote = ref<StorefrontQuote>()
const orders = ref<StorefrontOrder[]>([])
const saved = ref<StorefrontOrder>()
const loadingHistory = ref(false)
const historyError = ref('')
const quoteError = ref('')
const saveError = ref('')
const logoutError = ref(false)
const saving = ref(false)
const retry = ref(0)
let requestKey: string | undefined

const options = computed(() => (Object.keys(periods) as BillingCycle[]).map(value => {
  const discount = catalog.value?.cycle_discounts[value].discount_bps
  return { value, label: discount ? `${periods[value]}  −${discount / 100}%` : periods[value] }
}))

function errorText(error: unknown, fallback: string) {
  if (error instanceof ApiError) {
    if (error.status === 403) return 'Подтвердите адрес почты для доступа к заказам.'
    if (error.status === 422) return 'Проверьте количество мест и период.'
    if (error.status === 429) return 'Слишком много запросов. Повторите через минуту.'
    if (error.status === 503) return 'Тариф временно недоступен. Повторите позже.'
  }
  return fallback
}

watch([cart, retry], (_, __, onCleanup) => {
  if (!api) return
  saved.value = undefined
  quote.value = undefined
  quoteError.value = saveError.value = ''
  requestKey = undefined
  let stale = false
  const timer = setTimeout(async () => {
    try {
      const current = catalog.value ?? await api.catalog()
      if (stale) return
      catalog.value = current
      const result = await api.preview(cart.value)
      if (stale) return
      if (result.billing_cycle !== cart.value.billing_cycle ||
          result.manifest_sha256 !== current.manifest_sha256 ||
          result.lines.length !== cart.value.lines.length ||
          result.lines.some((line, i) => line.seats !== cart.value.lines[i]?.seats)) {
        catalog.value = undefined
        quoteError.value = 'Условия расчёта изменились. Обновите тариф.'
        return
      }
      quote.value = result
    } catch (error) {
      if (!stale) quoteError.value = errorText(error, 'Не удалось рассчитать стоимость.')
    }
  }, catalog.value ? 250 : 0)
  onCleanup(() => { stale = true; clearTimeout(timer) })
}, { immediate: true, deep: true })

async function loadHistory() {
  const owner = session.identity?.id
  if (!api || !owner) return
  loadingHistory.value = true
  historyError.value = ''
  try {
    const result = await api.history()
    if (session.identity?.id === owner) orders.value = result.orders
  } catch (error) {
    if (session.identity?.id === owner) historyError.value = errorText(error, 'Не удалось загрузить заказы.')
  } finally {
    if (session.identity?.id === owner) loadingHistory.value = false
  }
}

watch(() => session.identity?.id, () => {
  if (saved.value) retry.value++
  saved.value = undefined
  orders.value = []
  void loadHistory()
}, { immediate: true })

async function logout() {
  try {
    await session.logout()
  } catch {
    logoutError.value = true
  } finally {
    shell.resetShell()
  }
}

async function save() {
  const owner = session.identity?.id
  if (!api || !owner || !quote.value || saving.value || saved.value) return
  saving.value = true
  saveError.value = ''
  requestKey ??= newIdempotencyKey()
  try {
    const order = await api.place(cart.value, requestKey)
    if (session.identity?.id !== owner) return
    saved.value = order
    quote.value = order.quote
    orders.value = [order, ...orders.value.filter(o => o.order_id !== order.order_id)].slice(0, 50)
  } catch (error) {
    saveError.value = errorText(error, 'Сохранение не подтверждено. Повторите попытку.')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <section class="shop">
    <h1>{{ catalog?.title_ru ?? 'Тарифы FlexCRM' }}</h1>
    <FxAlert v-if="!api" type="info">Расчёт тарифов доступен при подключении к серверу FlexCRM.</FxAlert>
    <template v-else>
      <template v-if="catalog">
        <div class="row">
          <span>Период</span>
          <FxSelect v-model:value="cart.billing_cycle" aria-label="Период" class="period"
            :disabled="saving" :options="options" />
        </div>
        <div class="lines">
          <div v-for="(line, index) in cart.lines" :key="index" class="row line">
            <div>
              <label :for="'crm-' + index">CRM {{ index + 1 }} · мест</label>
              <small v-if="quote">{{ money(quote.lines[index]!.gross_minor) }}</small>
            </div>
            <FxInputNumber v-model:value="line.seats" class="seats" :disabled="saving"
              :input-props="{ id: 'crm-' + index }" :min="catalog.min_qty" :max="catalog.max_qty ?? undefined"
              :step="catalog.unit_step" :precision="0" :clearable="false" :validator="n => n !== null" />
            <FxButton v-if="cart.lines.length > 1" quaternary circle :disabled="saving"
              :aria-label="'Удалить CRM ' + (index + 1)" @click="cart.lines.splice(index, 1)">
              <Trash2 :size="16" />
            </FxButton>
          </div>
        </div>
        <FxButton dashed block :disabled="saving || cart.lines.length >= 100"
          @click="cart.lines.push({ seats: catalog.min_qty })">
          <template #icon><Plus :size="16" /></template>
          Добавить CRM
        </FxButton>
      </template>

      <FxAlert v-if="quoteError" type="error">
        {{ quoteError }}
        <FxButton text type="primary" @click="retry++">Повторить</FxButton>
      </FxAlert>
      <div v-else-if="quote" aria-live="polite" class="summary">
        <div class="row"><span>Без НДС</span>{{ money(quote.net_minor) }}</div>
        <div class="row"><span>НДС {{ quote.vat_bps / 100 }}%</span>{{ money(quote.vat_minor) }}</div>
        <strong class="row"><span>Итого за {{ periods[quote.billing_cycle].toLowerCase() }}</span>{{ money(quote.gross_minor) }}</strong>
        <small v-if="!quote.payment_enabled">Онлайн-оплата пока недоступна.</small>
      </div>
      <small v-else role="status">Рассчитываем стоимость…</small>

      <template v-if="session.isAuthenticated">
        <FxAlert v-if="saveError" type="error">{{ saveError }}</FxAlert>
        <template v-if="saved">
          <FxAlert :type="saved.status === 'expired' ? 'warning' : 'success'">
            Заказ № {{ saved.order_id.slice(-8) }} · {{ statuses[saved.status] }}
            <small v-if="saved.status === 'quoted'">Расчёт действителен до {{ date(saved.expires_at) }}.</small>
          </FxAlert>
          <FxButton block @click="retry++">Новый расчёт</FxButton>
        </template>
        <FxButton v-else block type="primary" :disabled="!quote || loadingHistory" :loading="saving" @click="save">
          Сохранить заказ
        </FxButton>
        <details>
          <summary>История заказов ({{ orders.length }})</summary>
          <small v-if="loadingHistory">Загружаем заказы…</small>
          <div v-else-if="historyError">
            {{ historyError }}
            <FxButton text type="primary" @click="loadHistory">Повторить</FxButton>
          </div>
          <small v-else-if="!orders.length">У вас пока нет заказов.</small>
          <div v-for="order in orders" :key="order.order_id" class="line">
            <div class="row"><span>№ {{ order.order_id.slice(-8) }} · {{ statuses[order.status] }}</span><b>{{ money(order.quote.gross_minor) }}</b></div>
            <small>{{ periods[order.quote.billing_cycle] }} · CRM {{ order.quote.lines.length }} · до {{ date(order.expires_at) }}</small>
          </div>
        </details>
      </template>
    </template>
    <div v-if="!session.isAuthenticated" class="row">
      <NuxtLink to="/login?redirect=/storefront">Войти для заказа</NuxtLink>
      <NuxtLink to="/register">Регистрация</NuxtLink>
    </div>
    <div v-else class="row">
      <NuxtLink v-if="session.activeAccountId" to="/">Вернуться в CRM</NuxtLink>
      <FxButton text :disabled="saving" @click="logout">Выйти</FxButton>
    </div>
    <FxAlert v-if="logoutError" type="warning">Сервер не подтвердил выход. Проверьте подключение.</FxAlert>
  </section>
</template>

<style scoped>
.shop { display: grid; gap: 14px; color: var(--color-text); font-size: var(--text-sm); }
h1 { margin: 0; font-size: var(--text-xl); }
.row { display: flex; align-items: center; justify-content: space-between; gap: 6px; flex-wrap: wrap; }
.period { width: 60%; }
.seats { width: 122px; margin-left: auto; }
.line { padding: 10px 0; border-top: 1px solid var(--color-border); }
.lines, details { max-height: 36dvh; overflow-y: auto; }
.summary { display: grid; gap: 6px; padding: 14px; background: var(--color-bg-page); border-radius: var(--radius-md); font-variant-numeric: tabular-nums; }
strong { font-size: 16px; }
small { display: block; color: var(--color-text-muted); font-size: var(--text-xs); }
summary { cursor: pointer; padding: 6px 0; }
</style>
