<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import PersonnelWizard from './PersonnelWizard.vue'
import ProviderSettings from './ProviderSettings.vue'

export interface PersonnelCaseItem {
  id: string
  employeeId: string
  batchRef: string | null
  state: 'draft' | 'prepared' | 'approval' | 'signing' | 'complete' | 'refused' | 'cancelled'
  version: number
}

const activeTab = ref<'own' | 'company'>('own')
const statusFilter = ref<string>('')
const items = ref<PersonnelCaseItem[]>([])
const loading = ref(false)
const errorMessage = ref<string | null>(null)
const wizardOpen = ref(false)
const wizardMode = ref<'company' | 'draft'>('company')
const providerSettingsOpen = ref(false)
const lastTriggerEl = ref<HTMLElement | null>(null)

const apiBase = '/api/v1/processes/signing/personnel-cases'

const filteredItems = computed(() =>
  statusFilter.value === ''
    ? items.value
    : items.value.filter((item) => item.state === statusFilter.value),
)

async function loadCases(): Promise<void> {
  loading.value = true
  errorMessage.value = null
  try {
    const scope = activeTab.value === 'own' ? 'own' : 'batch'
    const params = new URLSearchParams({ scope, limit: '25' })
    if (statusFilter.value !== '') {
      params.set('status', statusFilter.value)
    }
    const response = await fetch(`${apiBase}?${params.toString()}`, {
      credentials: 'include',
      headers: { Accept: 'application/json' },
    })
    if (!response.ok) {
      errorMessage.value = `Не удалось загрузить реестр (${response.status})`
      items.value = []
      return
    }
    const payload = (await response.json()) as { items?: PersonnelCaseItem[] }
    items.value = Array.isArray(payload.items) ? payload.items : []
  } catch {
    errorMessage.value = 'Ошибка сети при загрузке кадровых дел'
    items.value = []
  } finally {
    loading.value = false
  }
}

function openWizard(mode: 'company' | 'draft', event: Event): void {
  lastTriggerEl.value = event.currentTarget instanceof HTMLElement ? event.currentTarget : null
  wizardMode.value = mode
  wizardOpen.value = true
}

function closeWizard(): void {
  wizardOpen.value = false
  if (lastTriggerEl.value) {
    lastTriggerEl.value.focus()
  }
}

function openProviderSettings(event: Event): void {
  lastTriggerEl.value = event.currentTarget instanceof HTMLElement ? event.currentTarget : null
  providerSettingsOpen.value = true
}

function closeProviderSettings(): void {
  providerSettingsOpen.value = false
  if (lastTriggerEl.value) {
    lastTriggerEl.value.focus()
  }
}

onMounted(() => {
  void loadCases()
})
</script>

<template>
  <section data-personnel-inbox class="space-y-4 p-4">
    <header class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h1 class="text-xl font-semibold">Кадровые документы и группы</h1>
        <p class="text-sm opacity-75">
          Раздельный реестр личных дел сотрудника и пакетных отправок компании.
        </p>
      </div>
      <div class="flex gap-2">
        <button
          type="button"
          data-provider-settings-open
          class="rounded border px-3 py-1.5 text-sm"
          @click="openProviderSettings($event)"
        >
          Настройки провайдера
        </button>
        <button
          type="button"
          data-personnel-open="draft"
          class="rounded border px-3 py-1.5 text-sm"
          @click="openWizard('draft', $event)"
        >
          Личный черновик
        </button>
        <button
          type="button"
          data-personnel-open="company"
          class="rounded border px-3 py-1.5 text-sm font-medium"
          @click="openWizard('company', $event)"
        >
          Подготовить группу
        </button>
      </div>
    </header>

    <div class="flex flex-wrap items-center gap-3">
      <div role="tablist" class="flex gap-2">
        <button
          type="button"
          role="tab"
          :aria-selected="activeTab === 'own'"
          data-personnel-tab="own"
          class="rounded border px-3 py-1 text-sm"
          @click="activeTab = 'own'; void loadCases()"
        >
          Личный реестр
        </button>
        <button
          type="button"
          role="tab"
          :aria-selected="activeTab === 'company'"
          data-personnel-tab="company"
          class="rounded border px-3 py-1 text-sm"
          @click="activeTab = 'company'; void loadCases()"
        >
          Очередь компании
        </button>
      </div>

      <select
        v-model="statusFilter"
        data-personnel-status-filter
        class="rounded border px-2 py-1 text-sm"
        @change="void loadCases()"
      >
        <option value="">Все статусы</option>
        <option value="draft">Черновик</option>
        <option value="prepared">Подготовлено</option>
        <option value="approval">Согласование</option>
        <option value="signing">Подписание</option>
        <option value="complete">Завершено</option>
        <option value="refused">Отказ</option>
        <option value="cancelled">Отменено</option>
      </select>
    </div>

    <p v-if="errorMessage" role="alert" class="text-sm text-red-600">
      {{ errorMessage }}
    </p>
    <p v-else-if="loading" class="text-sm opacity-75">Загрузка...</p>
    <p v-else-if="filteredItems.length === 0" class="text-sm opacity-75">
      Записей по выбранному фильтру нет.
    </p>

    <ul v-else class="divide-y rounded border">
      <li
        v-for="item in filteredItems"
        :key="item.id"
        :data-personnel-case="item.id"
        class="flex items-center justify-between px-3 py-2 text-sm"
      >
        <span class="font-mono">{{ item.id }}</span>
        <span>{{ item.state }}</span>
      </li>
    </ul>

    <PersonnelWizard
      v-if="wizardOpen"
      :mode="wizardMode"
      @close="closeWizard"
      @submitted="closeWizard(); void loadCases()"
    />

    <ProviderSettings
      v-if="providerSettingsOpen"
      @close="closeProviderSettings"
    />
  </section>
</template>
