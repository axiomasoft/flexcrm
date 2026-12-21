<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'

export interface SigningProfileItem {
  profileRef: string
  legalEntityRef: string
  provider: 'simulator' | 'goskey_simulator'
  profileVersion: number
  state?: string
  validFrom?: string
}

const emit = defineEmits<{
  (e: 'close'): void
  (e: 'saved', profile: SigningProfileItem): void
}>()

const legalEntityRef = ref('')
const provider = ref<'simulator' | 'goskey_simulator'>('goskey_simulator')
const simulatorScenario = ref('goskey-synthetic-happy-path')
const representativeRef = ref('')
const expectedVersion = ref(0)
const profiles = ref<SigningProfileItem[]>([])
const loading = ref(false)
const saving = ref(false)
const errorMessage = ref<string | null>(null)
const noticeMessage = ref<string | null>(null)

const apiBase = '/api/v1/processes/signing/profiles'

async function loadProfiles(): Promise<void> {
  loading.value = true
  errorMessage.value = null
  try {
    const params = new URLSearchParams({ limit: '25' })
    if (legalEntityRef.value.trim() !== '') {
      params.set('legalEntityRef', legalEntityRef.value.trim())
    }
    const response = await fetch(`${apiBase}?${params.toString()}`, {
      credentials: 'include',
      headers: { Accept: 'application/json' },
    })
    if (!response.ok) {
      errorMessage.value = `Не удалось загрузить профили (${response.status})`
      profiles.value = []
      return
    }
    const payload = (await response.json()) as { items?: SigningProfileItem[] }
    profiles.value = Array.isArray(payload.items) ? payload.items : []
  } catch {
    errorMessage.value = 'Ошибка сети при загрузке профилей провайдера'
    profiles.value = []
  } finally {
    loading.value = false
  }
}

async function saveProfile(): Promise<void> {
  saving.value = true
  errorMessage.value = null
  noticeMessage.value = null
  try {
    const idempotencyKey =
      typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
        ? crypto.randomUUID()
        : `f94-${Date.now()}`

    const response = await fetch(apiBase, {
      method: 'POST',
      credentials: 'include',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'Idempotency-Key': idempotencyKey,
      },
      body: JSON.stringify({
        legalEntityRef: legalEntityRef.value.trim(),
        provider: provider.value,
        simulatorScenario: simulatorScenario.value.trim(),
        validFrom: new Date().toISOString(),
        expectedVersion: expectedVersion.value,
      }),
    })
    if (!response.ok) {
      errorMessage.value = `Сохранение профиля отклонено (${response.status})`
      return
    }
    const created = (await response.json()) as SigningProfileItem
    noticeMessage.value = `Создана неизменяемая версия профиля v${created.profileVersion}. Существующие отправки не переносятся.`
    emit('saved', created)
    await loadProfiles()
  } catch {
    errorMessage.value = 'Ошибка сети при сохранении профиля провайдера'
  } finally {
    saving.value = false
  }
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    event.preventDefault()
    emit('close')
  }
}

onMounted(() => {
  window.addEventListener('keydown', onKeydown)
  void loadProfiles()
})

onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKeydown)
})
</script>

<template>
  <div
    role="dialog"
    aria-modal="true"
    aria-labelledby="provider-settings-title"
    data-provider-settings
    class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
  >
    <div class="w-full max-w-xl space-y-4 rounded-lg border bg-white p-5 shadow-lg dark:bg-neutral-900">
      <header class="flex items-start justify-between gap-3">
        <div>
          <h2 id="provider-settings-title" class="text-lg font-semibold">
            Настройки провайдера подписи (имитатор Госключа)
          </h2>
          <p data-simulator-boundary-notice class="mt-1 text-xs text-amber-700 dark:text-amber-300">
            Только синтетический сценарий имитатора. Реальный Госключ не подключён; переключение профиля не переносит существующие отправки.
          </p>
        </div>
        <button
          type="button"
          data-provider-settings-close
          class="rounded border px-2 py-1 text-xs"
          @click="emit('close')"
        >
          Закрыть
        </button>
      </header>

      <form class="space-y-3" @submit.prevent="void saveProfile()">
        <label class="block text-sm">
          <span>Юридическое лицо (UUID)</span>
          <input
            v-model="legalEntityRef"
            data-provider-legal-entity
            type="text"
            required
            placeholder="00000000-0000-7000-8000-000000000057"
            class="mt-1 w-full rounded border px-2 py-1.5 text-sm font-mono"
          />
        </label>

        <div class="grid grid-cols-2 gap-3">
          <label class="block text-sm">
            <span>Провайдер (только имитатор)</span>
            <select
              v-model="provider"
              data-provider-select
              class="mt-1 w-full rounded border px-2 py-1.5 text-sm"
            >
              <option value="goskey_simulator">Госключ (имитатор)</option>
              <option value="simulator">Базовый имитатор</option>
            </select>
          </label>

          <label class="block text-sm">
            <span>Ожидаемая версия профиля</span>
            <input
              v-model.number="expectedVersion"
              data-provider-expected-version
              type="number"
              min="0"
              required
              class="mt-1 w-full rounded border px-2 py-1.5 text-sm"
            />
          </label>
        </div>

        <label class="block text-sm">
          <span>Представитель организации (UUID)</span>
          <input
            v-model="representativeRef"
            data-provider-representative
            type="text"
            placeholder="00000000-0000-7000-8000-000000000101"
            class="mt-1 w-full rounded border px-2 py-1.5 text-sm font-mono"
          />
        </label>

        <label class="block text-sm">
          <span>Синтетический сценарий</span>
          <input
            v-model="simulatorScenario"
            data-provider-scenario
            type="text"
            required
            class="mt-1 w-full rounded border px-2 py-1.5 text-sm"
          />
        </label>

        <div class="flex items-center justify-end gap-2 pt-2">
          <button
            type="button"
            class="rounded border px-3 py-1.5 text-sm"
            @click="emit('close')"
          >
            Отмена
          </button>
          <button
            type="submit"
            :disabled="saving"
            data-provider-save
            class="rounded border px-3 py-1.5 text-sm font-medium"
          >
            {{ saving ? 'Сохранение...' : 'Сохранить версию профиля' }}
          </button>
        </div>
      </form>

      <p v-if="errorMessage" role="alert" class="text-sm text-red-600">
        {{ errorMessage }}
      </p>
      <p v-if="noticeMessage" role="status" class="text-sm text-emerald-700 dark:text-emerald-300">
        {{ noticeMessage }}
      </p>

      <section class="space-y-2 border-t pt-3">
        <h3 class="text-sm font-medium">Зарегистрированные версии профилей</h3>
        <p v-if="loading" class="text-xs opacity-75">Загрузка профилей...</p>
        <p v-else-if="profiles.length === 0" class="text-xs opacity-75">
          Профили имитатора не найдены.
        </p>
        <ul v-else class="divide-y rounded border text-xs">
          <li
            v-for="item in profiles"
            :key="item.profileRef"
            :data-profile-item="item.profileRef"
            class="flex items-center justify-between px-2.5 py-1.5"
          >
            <span class="font-mono">{{ item.provider }} · v{{ item.profileVersion }}</span>
            <span class="opacity-75">{{ item.legalEntityRef }}</span>
          </li>
        </ul>
      </section>
    </div>
  </div>
</template>
