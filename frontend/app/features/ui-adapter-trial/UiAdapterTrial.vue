<script setup lang="ts">
import { THEME_INJECTION_KEY } from '@themeply/vue'
import { computed, inject, nextTick, onBeforeUnmount, onMounted, ref, watch, type Ref } from 'vue'
import {
  createAxActionController,
  type AxActionContext,
  type AxActionResult,
} from '@axioma/ui-vue/action'
import AxZ3ActionForm from '@axioma/ui-vue/action-form'
import AxButton from '@axioma/ui-vue/button'
import AxField from '@axioma/ui-vue/field'
import { createAxThemeController } from '@axioma/ui-vue/theme'
import { FxInput, FxSelect, FxTag } from '~/components/ui/controls'
import FxSurface from '~/components/ui/FxSurface.vue'
import FxThemeSwitch from '~/components/layout/FxThemeSwitch.vue'
import type { FlexProviderRootMarker } from './index'

export interface UiAdapterTrialProps {
  orgId?: string
  roleId?: string
  canSubmit?: boolean
  objectId?: string | null
  initialOpen?: boolean
  initialDraft?: string
  submitHandler?: (ctx: AxActionContext) => Promise<AxActionResult>
}

const props = withDefaults(defineProps<UiAdapterTrialProps>(), {
  orgId: 'org-flex-a',
  roleId: 'manager',
  canSubmit: true,
  objectId: 'deal-42',
  initialOpen: false,
  initialDraft: 'Черновик адаптера',
  submitHandler: () =>
    Promise.resolve({
      ok: false,
      outcomeKnown: true,
      httpStatus: 501,
      code: 'NO_HANDLER',
      message: 'Обработчик действия не подключён хостом.',
    }),
})

const hostProvider = inject<FlexProviderRootMarker | null>('flexcrm:provider-root', null)
const providerMode = computed<'inherited-host' | 'standalone'>(() =>
  hostProvider && hostProvider.depth >= 1 ? 'inherited-host' : 'standalone',
)

const injectedTheme = inject<{ preference: Ref<string> } | null>(THEME_INJECTION_KEY, null)
const isDarkMode = computed(() => injectedTheme?.preference.value === 'dark')

// Real axioma-ui theme and action controllers live OUTSIDE the collapsible tab
// so pending/unknown_outcome/posted/403 state and drafts survive close & reopen.
const themeController = createAxThemeController({
  mode: isDarkMode.value ? 'dark' : 'light',
  profile: 'airesto',
  orgId: props.orgId,
})
const actionController = createAxActionController(
  { orgId: props.orgId, roleId: props.roleId, objectId: props.objectId },
  props.initialDraft,
)

watch(isDarkMode, (dark) => {
  themeController.setMode(dark ? 'dark' : 'light')
})

watch(
  () => [props.orgId, props.roleId, props.objectId] as const,
  ([orgId, roleId, objectId]) => {
    actionController.setActiveScope({ orgId, roleId, objectId }, '')
  },
  { flush: 'sync' },
)

const crmDraft = ref('Сделка: продление контракта')
const crmNote = ref('Соседняя панель CRM')
const crmEnterCount = ref(0)
const crmQuickNote = ref('')
const tabOpen = ref(props.initialOpen)
const selectOpen = ref(false)
const selectedTerminal = ref<string | null>('terminal-1')

const crmScrollRef = ref<HTMLElement | null>(null)
const openTriggerRef = ref<HTMLElement | null>(null)
const adapterScopeRef = ref<HTMLElement | null>(null)
const formRef = ref<InstanceType<typeof AxZ3ActionForm> | null>(null)
let savedScrollTop = 0
let savedTrigger: HTMLElement | null = null

const crmRows = Array.from({ length: 16 }, (_, idx) => ({
  id: `deal-row-${idx + 1}`,
  title: `Сделка CRM №${idx + 1}`,
  stage: idx % 2 === 0 ? 'Переговоры' : 'КП отправлено',
}))

const terminalOptions = [
  { label: 'Касса 1', value: 'terminal-1' },
  { label: 'Касса 2', value: 'terminal-2' },
  { label: 'Выдача', value: 'pass-1' },
]

const currentScopeKey = computed(() =>
  actionController.makeScopeKey({
    orgId: props.orgId,
    roleId: props.roleId,
    objectId: props.objectId,
  }),
)
const currentActionSnapshot = computed(() => actionController.getSnapshot(currentScopeKey.value))

async function openTrial() {
  if (tabOpen.value) return
  savedScrollTop = crmScrollRef.value?.scrollTop ?? 0
  const active = document.activeElement
  savedTrigger = active instanceof HTMLElement ? active : (openTriggerRef.value ?? null)
  tabOpen.value = true
  await nextTick()
  formRef.value?.focusField()
}

async function closeTrial() {
  if (!tabOpen.value) return
  selectOpen.value = false
  tabOpen.value = false
  await nextTick()
  const target = savedTrigger?.isConnected ? savedTrigger : openTriggerRef.value
  target?.focus?.({ preventScroll: true })
  if (crmScrollRef.value) {
    crmScrollRef.value.scrollTop = savedScrollTop
  }
}

function handleCrmEnter() {
  crmEnterCount.value += 1
}

function handleKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape' && tabOpen.value) {
    event.preventDefault()
    void closeTrial()
  }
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
  selectOpen,
  selectedTerminal,
  crmDraft,
  crmQuickNote,
  crmEnterCount,
  themeController,
  actionController,
  currentActionSnapshot,
  openTrial,
  closeTrial,
  reconcileOutcome: (outcome: { status: 'not_found' | 'posted'; receiptId?: string; intentKey?: string }) =>
    actionController.reconcileOutcome({ ...outcome, scopeKey: currentScopeKey.value }),
  confirmAccessUpdated: (allowed: boolean) =>
    actionController.confirmAccessUpdated(allowed, currentScopeKey.value),
})
</script>

<template>
  <div class="fx-ui-trial-page" data-fx-ui-trial-page>
    <FxSurface class="fx-ui-trial-crm-surface" :padding="12">
      <section
        ref="crmScrollRef"
        class="fx-ui-trial-crm"
        data-fx-neighbor-crm
        aria-label="Соседняя страница CRM"
      >
        <header class="fx-ui-trial-crm__header">
          <strong>{{ crmNote }}</strong>
          <FxTag
            size="small"
            :type="providerMode === 'inherited-host' ? 'success' : 'warning'"
            data-fx-provider-mode
          >
            {{ providerMode }}
          </FxTag>
          <FxThemeSwitch />
        </header>

        <div class="fx-ui-trial-crm__body">
          <label class="fx-ui-trial-label">
            Черновик CRM
            <FxInput
              v-model:value="crmDraft"
              :input-props="{ id: 'fx-crm-neighbor-draft' }"
              @keydown.enter="handleCrmEnter"
            />
          </label>

          <div class="fx-ui-trial-actions">
            <button
              ref="openTriggerRef"
              type="button"
              class="fx-ui-trial-trigger"
              data-fx-open-trial
              :aria-expanded="tabOpen"
              @click="tabOpen ? closeTrial() : openTrial()"
              @keydown.enter.prevent="tabOpen ? closeTrial() : openTrial()"
            >
              {{ tabOpen ? 'Закрыть вкладку адаптера' : 'Открыть вкладку адаптера' }}
            </button>
            <span class="fx-ui-trial-counter" data-fx-crm-enter-count>
              CRM Enter: {{ crmEnterCount }}
            </span>
          </div>

          <ul class="fx-ui-trial-crm__rows" data-fx-crm-rows>
            <li v-for="row in crmRows" :key="row.id" class="fx-ui-trial-crm__row">
              <span>{{ row.title }}</span>
              <span>{{ row.stage }}</span>
            </li>
          </ul>
        </div>
      </section>
    </FxSurface>

    <section
      v-if="tabOpen"
      ref="adapterScopeRef"
      class="fx-ui-trial-scope"
      data-fx-ui-trial-scope
      :data-fx-trial-status="currentActionSnapshot.status"
      :data-fx-trial-org="orgId"
      :data-fx-trial-role="roleId"
      aria-label="Пробная вкладка адаптера axioma-ui"
    >
      <header class="fx-ui-trial-scope__header">
        <span>Адаптер axioma-ui Y04a (объект: {{ objectId ?? 'отсутствует' }})</span>
        <AxButton size="small" priority="secondary" data-fx-close-trial @activate="closeTrial">
          Закрыть
        </AxButton>
      </header>

      <div class="fx-ui-trial-scope__controls">
        <AxField
          v-model="crmQuickNote"
          name="trial_note"
          label="Заметка вкладки (точечный импорт AxField)"
          placeholder="Пояснение к терминалу"
        />

        <FxSelect
          v-model:value="selectedTerminal"
          :show="selectOpen"
          :virtual-scroll="false"
          :options="terminalOptions"
          placeholder="Выберите терминал"
          @update:show="selectOpen = $event"
        />
      </div>

      <AxZ3ActionForm
        ref="formRef"
        :controller="themeController"
        :action-controller="actionController"
        :submit-handler="submitHandler"
        :org-id="orgId"
        :role-id="roleId"
        :can-submit="canSubmit"
        :object-id="objectId"
        :inherit-provider="providerMode === 'inherited-host'"
        scope-id="flexcrm-y04b-z4"
      />
    </section>
  </div>
</template>

<style scoped lang="scss">
.fx-ui-trial-page {
  display: grid;
  gap: 16px;
  padding: 16px;
}

.fx-ui-trial-crm-surface {
  display: block;
}

.fx-ui-trial-crm {
  max-height: 240px;
  overflow-y: auto;
  padding: 12px;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: 8px;
  display: grid;
  gap: 12px;
}

.fx-ui-trial-crm__header,
.fx-ui-trial-scope__header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  flex-wrap: wrap;
}

.fx-ui-trial-crm__body,
.fx-ui-trial-scope__controls {
  display: grid;
  gap: 10px;
}

.fx-ui-trial-crm__rows {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  gap: 6px;
}

.fx-ui-trial-crm__row {
  display: flex;
  justify-content: space-between;
  padding: 8px 10px;
  border: 1px solid var(--color-border, #e5e7eb);
  border-radius: 6px;
  font-size: 13px;
}

.fx-ui-trial-label {
  display: grid;
  gap: 4px;
  font-size: 13px;
}

.fx-ui-trial-actions {
  display: flex;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
}

.fx-ui-trial-trigger {
  padding: 6px 12px;
  border: 1px solid var(--color-border, #cbd5e1);
  border-radius: 6px;
  background: transparent;
  cursor: pointer;
}

.fx-ui-trial-counter {
  font-size: 12px;
  opacity: 0.78;
}

.fx-ui-trial-scope {
  display: grid;
  gap: 12px;
  padding: 12px;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: 8px;
}
</style>
