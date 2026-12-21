<script setup lang="ts">
import { computed, ref } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import { FxFlex, FxInput, FxTag, FxText } from '~/components/ui/controls'

export interface QuoteLineDraft {
  line_id: string
  variant_id: string
  name: string
  quantity: number
  unit: string
  unit_price_minor?: string | number
}

export interface DealQuoteState {
  id?: string
  kind?: 'quote_request' | 'staged_quote' | 'negotiated_quote'
  status?: string
  currency: string
  total_minor?: string | number
  valid_until?: string | null
  revision_token?: string | null
  converted_order_ref?: string | null
}

const props = withDefaults(defineProps<{
  show: boolean
  dealId: string
  dealVersion: number
  quote: DealQuoteState | null
  lines: QuoteLineDraft[]
  canApprove?: boolean
  canConvert?: boolean
  canViewPrice?: boolean
  busy?: boolean
  error?: string | null
}>(), {
  canApprove: false,
  canConvert: false,
  canViewPrice: true,
  busy: false,
  error: null,
})

const emit = defineEmits<{
  close: []
  createQuote: [payload: { dealId: string; dealVersion: number; lines: QuoteLineDraft[] }]
  stageQuote: [payload: { quoteId: string; validUntil?: string; revisionToken?: string }]
  approveQuote: [payload: { quoteId: string }]
  convertQuote: [payload: { quoteId: string; revisionToken?: string }]
  renegotiateQuote: [payload: { quoteId: string; comment: string }]
}>()

const validUntil = ref('')
const renegotiateComment = ref('')

const isExpired = computed(() => {
  if (!props.quote?.valid_until) return false
  return new Date(props.quote.valid_until).getTime() <= Date.now()
})

const statusLabel = computed(() => {
  if (!props.quote?.id) return 'Черновик'
  if (props.quote.converted_order_ref) return 'Заказ создан'
  if (props.quote.kind === 'negotiated_quote') return isExpired.value ? 'Истекло' : 'Согласовано'
  if (props.quote.kind === 'staged_quote') return 'На согласовании'
  return 'Запрошено'
})
</script>

<template>
  <FxSheet :show="show" title="Предложение и заказ по сделке" :width="680" :busy="busy" @close="emit('close')">
    <div class="commerce-quote-sheet" data-testid="commerce-quote-sheet">
      <FxFlex justify="space-between" align="center" gap="8px">
        <FxText weight="semibold">Сделка #{{ dealId.slice(0, 8) }} (v{{ dealVersion }})</FxText>
        <FxTag :tone="quote?.converted_order_ref ? 'success' : isExpired ? 'danger' : 'info'">
          {{ statusLabel }}
        </FxTag>
      </FxFlex>

      <FxAlert v-if="error" tone="danger">{{ error }}</FxAlert>
      <FxAlert v-if="isExpired && quote?.kind === 'negotiated_quote'" tone="warning">
        Срок действия согласованного предложения истёк. Перевыпустите предложение перед созданием заказа.
      </FxAlert>

      <div v-if="lines.length > 0" class="commerce-quote-sheet__lines">
        <div v-for="line in lines" :key="line.line_id" class="commerce-quote-sheet__line">
          <FxFlex justify="space-between" align="center">
            <FxText>{{ line.name }} × {{ line.quantity }} {{ line.unit }}</FxText>
            <FxText v-if="canViewPrice && line.unit_price_minor !== undefined" weight="medium">
              {{ line.unit_price_minor }} {{ quote?.currency ?? '' }}
            </FxText>
          </FxFlex>
        </div>
      </div>

      <FxFlex v-if="quote?.total_minor !== undefined && canViewPrice" justify="space-between" align="center">
        <FxText weight="semibold">Итого</FxText>
        <FxText weight="semibold">{{ quote.total_minor }} {{ quote.currency }}</FxText>
      </FxFlex>

      <FxFlex v-if="quote?.kind === 'quote_request'" gap="8px" align="center">
        <FxInput v-model="validUntil" placeholder="Действительно до (ISO-8601)" />
        <FxButton
          size="sm"
          :disabled="busy"
          @click="emit('stageQuote', { quoteId: quote.id!, validUntil: validUntil || undefined, revisionToken: quote.revision_token ?? quote.id })"
        >
          Подготовить версию
        </FxButton>
      </FxFlex>

      <FxFlex v-if="quote?.kind === 'negotiated_quote' && !quote.converted_order_ref" gap="8px" align="center">
        <FxInput v-model="renegotiateComment" placeholder="Причина перевыпуска" />
        <FxButton
          size="sm"
          variant="secondary"
          :disabled="busy || !renegotiateComment.trim()"
          @click="emit('renegotiateQuote', { quoteId: quote.id!, comment: renegotiateComment.trim() })"
        >
          Перевыпустить
        </FxButton>
      </FxFlex>

      <FxFlex justify="flex-end" gap="8px" class="commerce-quote-sheet__actions">
        <FxButton
          v-if="!quote?.id"
          :disabled="busy || lines.length === 0"
          @click="emit('createQuote', { dealId, dealVersion, lines })"
        >
          Сформировать предложение
        </FxButton>
        <FxButton
          v-if="quote?.kind === 'staged_quote' && canApprove"
          :disabled="busy"
          @click="emit('approveQuote', { quoteId: quote.id! })"
        >
          Согласовать предложение
        </FxButton>
        <FxButton
          v-if="quote?.kind === 'negotiated_quote' && !quote.converted_order_ref && canConvert"
          :disabled="busy || isExpired"
          @click="emit('convertQuote', { quoteId: quote.id!, revisionToken: quote.revision_token ?? quote.id })"
        >
          Создать заказ
        </FxButton>
      </FxFlex>
    </div>
  </FxSheet>
</template>
