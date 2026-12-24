<script setup lang="ts">
import { computed, inject, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { FxAlert } from '~/components/ui'
import { FxInput, FxSelect, FxTag } from '~/components/ui/controls'
import FxButton from '~/components/ui/FxButton.vue'
import FxThemeSwitch from '~/components/ui/FxThemeSwitch.vue'
import type { FlexProviderRootMarker } from './index'

export type TrialActionStatus = 'idle' | 'pending' | 'failed' | 'posted'

export interface UiAdapterTrialProps {
  orgId?: string
  roleId?: string
  canSubmit?: boolean
  objectId?: string | null
  initialOpen?: boolean
}

const props = withDefaults(defineProps<UiAdapterTrialProps>(), {
  orgId: 'org-flex-a',
  roleId: 'manager',
  canSubmit: true,
  objectId: 'deal-42',
  initialOpen: false,
})

const hostProvider = inject<FlexProviderRootMarker | null>('flexcrm:provider-root', null)
const providerMode = computed<'inherited-host' | 'standalone'>(() =>
  hostProvider && hostProvider.depth >= 1 ? 'inherited-host' : 'standalone',
)

const crmDraft = ref('Сделка: продление контракта')
const crmNote = ref('Соседняя панель CRM')
const tabOpen = ref(props.initialOpen)
const selectOpen = ref(false)
const selectedTerminal = ref<string | null>('terminal-1')
const status = ref<TrialActionStatus>('idle')
const errorMessage = ref('')
const postedReceipt = ref<string | null>(null)
const attemptCount = ref(0)
const scopeKey = computed(() => `${props.orgId}:${props.roleId}:${props.objectId ?? 'none'}`)
const draftsByScope = new Map<string, string>()
const trialDraft = ref('Черновик адаптера')

const crmScrollRef = ref<HTMLElement | null>(null)
const openTriggerRef = ref<HTMLElement | null>(null)
const trialInputRef = ref<HTMLElement | null>(null)
let savedScrollTop = 0
let savedTrigger: HTMLElement | null = null

const terminalOptions = [
  { label: 'Касса 1', value: 'terminal-1' },
  { label: 'Касса 2', value: 'terminal-2' },
  { label: 'Выдача', value: 'pass-1' },
]

watch(scopeKey, (nextKey, prevKey) => {
  if (prevKey) draftsByScope.set(prevKey, trialDraft.value)
  // Isolate draft and clear stale status on org/role/object change.
  trialDraft.value = draftsByScope.get(nextKey) ?? ''
  status.value = 'idle'
  errorMessage.value = ''
  postedReceipt.value = null
})

watch(trialDraft, (val) => {
  draftsByScope.set(scopeKey.value, val)
})

async function openTrial() {
  if (tabOpen.value) return
  savedScrollTop = crmScrollRef.value?.scrollTop ?? 0
  const active = document.activeElement
  savedTrigger = active instanceof HTMLElement ? active : (openTriggerRef.value ?? null)
  tabOpen.value = true
  await nextTick()
  const input = trialInputRef.value?.querySelector?.('input')
  input?.focus()
}

async function closeTrial() {
  if (!tabOpen.value) return
  selectOpen.value = false
  tabOpen.value = false
  await nextTick()
  if (crmScrollRef.value) {
    crmScrollRef.value.scrollTop = savedScrollTop
  }
  const target = savedTrigger?.isConnected ? savedTrigger : openTriggerRef.value
  target?.focus?.()
}

function handleKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape' && tabOpen.value) {
    event.preventDefault()
    void closeTrial()
  }
}

function simulateAction(mode: 'ok' | '403' | '503') {
  if (!props.canSubmit || mode === '403') {
    status.value = 'failed'
    errorMessage.value = '[!] Доступ запрещён (403). Черновик сохранён.'
    return
  }
  if (!props.objectId) {
    status.value = 'failed'
    errorMessage.value = '[!] Объект отсутствует (404). Автоподмена запрещена.'
    return
  }
  if (status.value === 'pending' || status.value === 'posted') return
  attemptCount.value += 1
  if (mode === '503') {
    status.value = 'failed'
    errorMessage.value = '[!] Сервис недоступен (503). Проверьте статус и повторите.'
    return
  }
  status.value = 'posted'
  errorMessage.value = ''
  postedReceipt.value = `FLEX-${props.orgId}-${attemptCount.value}`
}

function unlockAfterPosted() {
  if (status.value !== 'posted') return
  trialDraft.value = ''
  status.value = 'idle'
  postedReceipt.value = null
}

function handlePopState() {
  if (tabOpen.value) {
    void closeTrial()
  }
}

onMounted(() => {
  window.addEventListener('keydown', handleKeydown)
  window.addEventListener('popstate', handlePopState)
})

onBeforeUnmount(() => {
  window.removeEventListener('keydown', handleKeydown)
  window.removeEventListener('popstate', handlePopState)
})

defineExpose({
  providerMode,
  tabOpen,
  crmDraft,
  trialDraft,
  status,
  errorMessage,
  postedReceipt,
  attemptCount,
  openTrial,
  closeTrial,
  simulateAction,
  unlockAfterPosted,
})
</script>

<template>
  <div class="fx-ui-trial-page" data-fx-ui-trial-page>
    <section
      ref="crmScrollRef"
      class="fx-ui-trial-crm"
      data-fx-neighbor-crm
      aria-label="Соседняя страница CRM"
    >
      <header class="fx-ui-trial-crm__header">
        <strong>{{ crmNote }}</strong>
        <FxTag size="small" :type="providerMode === 'inherited-host' ? 'success' : 'warning'" data-fx-provider-mode>
          {{ providerMode }}
        </FxTag>
        <FxThemeSwitch />
      </header>

      <div class="fx-ui-trial-crm__body">
        <label class="fx-ui-trial-label">
          Черновик CRM
          <FxInput v-model:value="crmDraft" :input-props="{ id: 'fx-crm-neighbor-draft' }" />
        </label>

        <div class="fx-ui-trial-actions">
          <button
            ref="openTriggerRef"
            type="button"
            class="fx-ui-trial-trigger"
            data-fx-open-trial
            :aria-expanded="tabOpen"
            @click="tabOpen ? closeTrial() : openTrial()"
          >
            {{ tabOpen ? 'Закрыть вкладку адаптера' : 'Открыть вкладку адаптера' }}
          </button>
        </div>
      </div>
    </section>

    <section
      v-if="tabOpen"
      class="fx-ui-trial-scope"
      data-fx-ui-trial-scope
      :data-fx-trial-status="status"
      :data-fx-trial-org="orgId"
      :data-fx-trial-role="roleId"
      aria-label="Пробная вкладка адаптера UI"
    >
      <header class="fx-ui-trial-scope__header">
        <span>Адаптер UI (объект: {{ objectId ?? 'отсутствует' }})</span>
        <FxButton size="small" data-fx-close-trial @click="closeTrial">
          Закрыть
        </FxButton>
      </header>

      <FxAlert v-if="errorMessage" type="error" :title="errorMessage" data-fx-trial-error />

      <div ref="trialInputRef" class="fx-ui-trial-scope__controls">
        <label class="fx-ui-trial-label">
          Черновик вкладки адаптера
          <FxInput
            v-model:value="trialDraft"
            :input-props="{ id: 'fx-trial-draft' }"
            :disabled="status === 'posted'"
          />
        </label>

        <FxSelect
          v-model:value="selectedTerminal"
          :show="selectOpen"
          :virtual-scroll="false"
          :options="terminalOptions"
          placeholder="Выберите терминал"
          @update:show="selectOpen = $event"
        />
      </div>

      <div class="fx-ui-trial-actions">
        <FxButton
          type="primary"
          :disabled="!canSubmit || !objectId || status === 'posted'"
          data-fx-trial-submit
          @click="simulateAction('ok')"
        >
          Провести
        </FxButton>
        <FxButton size="small" data-fx-trial-err-403 @click="simulateAction('403')">
          Отказ 403
        </FxButton>
        <FxButton size="small" data-fx-trial-err-503 @click="simulateAction('503')">
          Сбой 503
        </FxButton>
        <FxButton
          v-if="status === 'posted'"
          size="small"
          data-fx-trial-unlock
          @click="unlockAfterPosted"
        >
          Новое действие
        </FxButton>
      </div>

      <p v-if="postedReceipt" role="status" data-fx-trial-receipt>
        Проведено: {{ postedReceipt }}
      </p>
    </section>
  </div>
</template>

<style scoped lang="scss">
.fx-ui-trial-page {
  display: grid;
  gap: var(--spacing-md, 16px);
}

.fx-ui-trial-crm,
.fx-ui-trial-scope {
  display: grid;
  gap: var(--spacing-sm, 12px);
  padding: var(--spacing-md, 16px);
  border: 1px solid var(--color-border, #dfe5ec);
  border-radius: var(--radius-md, 10px);
  background: var(--color-bg-elevated, #ffffff);
  color: var(--color-text, #1e293b);
}

.fx-ui-trial-crm {
  max-height: 280px;
  overflow: auto;
}

.fx-ui-trial-crm__header,
.fx-ui-trial-scope__header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-xs, 8px);
}

.fx-ui-trial-crm__body,
.fx-ui-trial-scope__controls {
  display: grid;
  gap: var(--spacing-sm, 12px);
}

.fx-ui-trial-label {
  display: grid;
  gap: 4px;
  font-size: 13px;
}

.fx-ui-trial-actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-xs, 8px);
}

.fx-ui-trial-trigger {
  min-height: var(--layout-control-medium, 34px);
  padding: 0 12px;
  border: 1px solid var(--color-border-strong, #c6d0dc);
  border-radius: var(--radius-md, 10px);
  background: var(--color-bg-subtle, #f5f7fa);
  color: var(--color-text, #1e293b);
  cursor: pointer;
}
</style>
