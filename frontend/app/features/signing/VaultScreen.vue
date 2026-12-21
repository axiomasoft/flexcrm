<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxEmptyState from '~/components/ui/FxEmptyState.vue'
import FxInput from '~/components/ui/FxInput.vue'
import FxPageHeader from '~/components/ui/FxPageHeader.vue'
import FxSurface from '~/components/ui/FxSurface.vue'
import RevisionSheet, { type SigningArtifactDetail } from './RevisionSheet.vue'

interface SigningSafeItem {
  artifactId: string
  nodeId: string
  revisionKind: 'file' | 'document'
  revisionRef: string
  state: 'sealed' | 'held'
  hold: boolean
  issuedAt: string
}

const partyId = ref('')
const stateFilter = ref<'all' | 'sealed' | 'held'>('all')
const fromDate = ref('')
const untilDate = ref('')

const surfaceState = ref<'pending' | 'empty' | 'error' | 'ready'>('pending')
const errorMessage = ref('')
const items = ref<SigningSafeItem[]>([])
const nextCursor = ref<string | null>(null)

const sheetOpen = ref(false)
const sheetBusy = ref(false)
const sheetError = ref('')
const downloadNotice = ref('')
const selectedArtifact = ref<SigningArtifactDetail | null>(null)
let lastTrigger: HTMLElement | null = null

const queryParams = computed(() => {
  const params = new URLSearchParams()
  if (partyId.value.trim()) params.set('partyId', partyId.value.trim())
  if (stateFilter.value !== 'all') params.set('state', stateFilter.value)
  if (fromDate.value.trim()) params.set('from', fromDate.value.trim())
  if (untilDate.value.trim()) params.set('until', untilDate.value.trim())
  params.set('limit', '25')
  return params
})

async function loadSafe(cursor?: string | null) {
  surfaceState.value = 'pending'
  errorMessage.value = ''
  try {
    const params = new URLSearchParams(queryParams.value)
    if (cursor) params.set('cursor', cursor)
    const response = await fetch(`/api/v1/files/signing/safe?${params.toString()}`, {
      cache: 'no-store',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    })
    if (!response.ok) {
      errorMessage.value =
        response.status === 403
          ? 'Недостаточно прав для просмотра сейфа.'
          : 'Служба сейфа временно недоступна.'
      surfaceState.value = 'error'
      return
    }
    const payload = (await response.json()) as { items?: SigningSafeItem[]; nextCursor?: string | null }
    items.value = Array.isArray(payload.items) ? payload.items : []
    nextCursor.value = payload.nextCursor ?? null
    surfaceState.value = items.value.length > 0 ? 'ready' : 'empty'
  } catch {
    errorMessage.value = 'Не удалось загрузить список документов сейфа.'
    surfaceState.value = 'error'
  }
}

async function openArtifact(item: SigningSafeItem, event: MouseEvent) {
  lastTrigger = event.currentTarget instanceof HTMLElement ? event.currentTarget : null
  sheetBusy.value = true
  sheetError.value = ''
  downloadNotice.value = ''
  selectedArtifact.value = null
  sheetOpen.value = true
  try {
    const response = await fetch(`/api/v1/files/signing/safe/${encodeURIComponent(item.artifactId)}`, {
      cache: 'no-store',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    })
    if (!response.ok) {
      sheetError.value =
        response.status === 404
          ? 'Документ недоступен или доступ отозван.'
          : 'Не удалось проверить права доступа.'
      return
    }
    selectedArtifact.value = (await response.json()) as SigningArtifactDetail
  } catch {
    sheetError.value = 'Ошибка связи при открытии ревизии.'
  } finally {
    sheetBusy.value = false
  }
}

async function verifyArtifact(artifact: SigningArtifactDetail) {
  sheetBusy.value = true
  sheetError.value = ''
  downloadNotice.value = ''
  try {
    const response = await fetch(`/api/v1/files/signing/safe/${encodeURIComponent(artifact.artifactId)}`, {
      cache: 'no-store',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    })
    if (!response.ok) {
      sheetError.value = 'Не удалось подтвердить целостность ревизии.'
      return
    }
    selectedArtifact.value = (await response.json()) as SigningArtifactDetail
    downloadNotice.value = selectedArtifact.value.artifactDigest
      ? 'Контрольная сумма подтверждена владельцем Files.'
      : 'Проверка суммы недоступна для текущей роли.'
  } catch {
    sheetError.value = 'Ошибка сети при проверке целостности.'
  } finally {
    sheetBusy.value = false
  }
}

async function downloadArtifact(artifact: SigningArtifactDetail) {
  sheetBusy.value = true
  sheetError.value = ''
  downloadNotice.value = ''
  try {
    const response = await fetch(
      `/api/v1/files/signing/safe/${encodeURIComponent(artifact.artifactId)}/download-grant`,
      {
        method: 'POST',
        cache: 'no-store',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ revisionRef: artifact.revisionRef }),
      },
    )
    if (!response.ok) {
      sheetError.value =
        response.status === 403
          ? 'Нет права на скачивание этого экземпляра.'
          : 'Выдача ссылки на скачивание недоступна.'
      return
    }
    const grant = (await response.json()) as { downloadPath?: string; expiresIn?: number }
    if (typeof grant.downloadPath !== 'string' || !grant.downloadPath.startsWith('/api/v1/files/stream/')) {
      sheetError.value = 'Получен некорректный адрес загрузки.'
      return
    }
    downloadNotice.value = `Ссылка выдана на ${grant.expiresIn ?? 60} с.`
    window.open(grant.downloadPath, '_blank', 'noopener,noreferrer')
  } catch {
    sheetError.value = 'Неизвестный результат выдачи ссылки (uncertain). Повторите запрос.'
  } finally {
    sheetBusy.value = false
  }
}

function closeSheet() {
  sheetOpen.value = false
}

async function afterSheetLeave() {
  await nextTick()
  if (lastTrigger?.isConnected) {
    lastTrigger.focus({ preventScroll: true })
  }
  lastTrigger = null
}

onMounted(() => {
  void loadSafe()
})
</script>

<template>
  <main class="signing-vault" data-signing-vault>
    <FxPageHeader
      title="Сейф подписания"
      eyebrow="Документы и подпись"
      description="Закреплённые неизменяемые ревизии, удержания и раздельная проверка прав чтения, сверки и скачивания."
    >
      <template #actions>
        <FxButton secondary @click="loadSafe()">Обновить</FxButton>
      </template>
    </FxPageHeader>

    <form class="signing-vault__filters" @submit.prevent="loadSafe()">
      <FxInput v-model="partyId" placeholder="UUID стороны (partyId)" input-id="vault-party-filter" />
      <select v-model="stateFilter" aria-label="Состояние" class="signing-vault__select" data-vault-state-filter>
        <option value="all">Все состояния</option>
        <option value="sealed">Закреплено</option>
        <option value="held">На удержании</option>
      </select>
      <FxInput v-model="fromDate" placeholder="Период с (ISO-8601)" input-id="vault-from-filter" />
      <FxInput v-model="untilDate" placeholder="Период по (ISO-8601)" input-id="vault-until-filter" />
      <FxButton type="primary" attr-type="submit">Применить</FxButton>
    </form>

    <FxSurface :state="surfaceState" label="Документы сейфа" @retry="loadSafe()">
      <template #error="{ retry }">
        <FxAlert type="error">{{ errorMessage }}</FxAlert>
        <FxButton secondary @click="retry">Повторить</FxButton>
      </template>

      <template #empty>
        <FxEmptyState
          title="Документы не найдены"
          description="В сейфе нет закреплённых экземпляров, доступных текущей роли по заданным фильтрам."
        />
      </template>

      <div class="signing-vault__table-wrap">
        <table class="signing-vault__table">
          <thead>
            <tr>
              <th>Артефакт</th>
              <th>Тип и ревизия</th>
              <th>Состояние</th>
              <th>Удержание</th>
              <th>Дата фиксации</th>
              <th />
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in items" :key="item.artifactId" :data-vault-artifact="item.artifactId">
              <td class="signing-vault__mono">{{ item.artifactId }}</td>
              <td class="signing-vault__mono">{{ item.revisionKind }} · {{ item.revisionRef }}</td>
              <td>{{ item.state }}</td>
              <td>{{ item.hold ? 'Удерживается' : '—' }}</td>
              <td>{{ item.issuedAt }}</td>
              <td class="signing-vault__row-action">
                <FxButton
                  size="small"
                  secondary
                  :data-vault-open="item.artifactId"
                  @click="openArtifact(item, $event)"
                >
                  Открыть
                </FxButton>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-if="nextCursor" class="signing-vault__pager">
        <FxButton secondary @click="loadSafe(nextCursor)">Показать ещё</FxButton>
      </div>
    </FxSurface>

    <RevisionSheet
      :show="sheetOpen"
      :artifact="selectedArtifact"
      :busy="sheetBusy"
      :error="sheetError"
      :download-notice="downloadNotice"
      @close="closeSheet"
      @after-leave="afterSheetLeave"
      @verify="verifyArtifact"
      @download="downloadArtifact"
    />
  </main>
</template>

<style scoped>
.signing-vault {
  display: grid;
  gap: 16px;
}
.signing-vault__filters {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
  gap: 8px;
  align-items: center;
}
.signing-vault__select {
  min-height: 34px;
  padding: 0 10px;
  border-radius: var(--radius-md, 6px);
  border: 1px solid var(--color-border-strong);
  background: var(--color-bg-surface);
  color: inherit;
}
.signing-vault__table-wrap {
  overflow-x: auto;
}
.signing-vault__table {
  width: 100%;
  border-collapse: collapse;
}
.signing-vault__table th,
.signing-vault__table td {
  padding: 10px 12px;
  border-bottom: 1px solid var(--color-border-subtle);
  text-align: left;
  font-size: 13px;
}
.signing-vault__mono {
  font-family: var(--font-mono, monospace);
  word-break: break-all;
}
.signing-vault__row-action {
  text-align: right;
  white-space: nowrap;
}
.signing-vault__pager {
  margin-top: 12px;
  display: flex;
  justify-content: flex-end;
}
</style>
