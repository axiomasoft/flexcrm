<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { FxFlex, FxText } from '~/components/ui/controls'
import {
  createSalesApi,
  getSalesErrorMessage,
  isSalesConflict,
  newSalesIdempotencyKey,
  type MergePreviewResult,
  type SalesApi,
} from './ClientPicker.vue'

const props = withDefaults(
  defineProps<{
    entityType: 'contact' | 'company'
    survivorId: string
    victimId: string
    api?: SalesApi
    open?: boolean
  }>(),
  {
    api: undefined,
    open: true,
  },
)

const emit = defineEmits<{
  close: []
  merged: [payload: { entityType: 'contact' | 'company'; survivorId: string; victimId: string }]
}>()

const resolvedApi = computed(() => props.api ?? createSalesApi())

const loading = ref(false)
const submitting = ref(false)
const error = ref<string | null>(null)
const conflictDetected = ref(false)
const preview = ref<MergePreviewResult | null>(null)
const selection = ref<Record<string, 'survivor' | 'victim'>>({})
const idempotencyKey = ref<string>(newSalesIdempotencyKey())

async function loadPreview(): Promise<void> {
  if (!props.open || !props.survivorId || !props.victimId) return
  loading.value = true
  error.value = null
  conflictDetected.value = false
  try {
    const data = await resolvedApi.value.mergePreview(props.entityType, props.survivorId, props.victimId)
    preview.value = data
    const nextSel: Record<string, 'survivor' | 'victim'> = {}
    for (const f of data.fields) {
      nextSel[f.field] = f.default_source
    }
    selection.value = nextSel
    idempotencyKey.value = newSalesIdempotencyKey()
  } catch (err) {
    error.value = getSalesErrorMessage(err, 'Не удалось подготовить предпросмотр слияния.')
  } finally {
    loading.value = false
  }
}

async function confirmMerge(): Promise<void> {
  if (!preview.value || submitting.value) return
  submitting.value = true
  error.value = null
  conflictDetected.value = false
  try {
    await resolvedApi.value.mergeEntities(
      props.entityType,
      {
        survivor_id: preview.value.survivor_id,
        victim_id: preview.value.victim_id,
        expected_versions: preview.value.expected_versions,
        selection: selection.value,
      },
      idempotencyKey.value,
    )
    emit('merged', {
      entityType: props.entityType,
      survivorId: preview.value.survivor_id,
      victimId: preview.value.victim_id,
    })
  } catch (err) {
    if (isSalesConflict(err)) {
      conflictDetected.value = true
      error.value = 'Одна из записей изменилась. Обновите предпросмотр перед повторным подтверждением.'
    } else {
      error.value = getSalesErrorMessage(err, 'Не удалось выполнить слияние.')
    }
  } finally {
    submitting.value = false
  }
}

function handleKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape' && props.open) {
    emit('close')
  }
}

watch(
  () => [props.entityType, props.survivorId, props.victimId, props.open] as const,
  ([, s, v, isOpen]) => {
    if (isOpen && s && v) void loadPreview()
  },
  { immediate: true },
)

onMounted(() => {
  if (typeof window !== 'undefined') window.addEventListener('keydown', handleKeydown)
})

onBeforeUnmount(() => {
  if (typeof window !== 'undefined') window.removeEventListener('keydown', handleKeydown)
})
</script>

<template>
  <section v-if="open" class="fx-merge-preview" role="dialog" aria-label="Подтверждение слияния дублей">
    <FxFlex justify="space-between" align="center">
      <FxText strong>Слияние дублей ({{ entityType === 'contact' ? 'Контакты' : 'Контрагенты' }})</FxText>
      <FxButton size="small" variant="ghost" @click="emit('close')">Отмена</FxButton>
    </FxFlex>

    <FxAlert v-if="error" type="error" :title="error" />

    <div v-if="preview" class="fx-merge-preview__body">
      <table class="fx-merge-preview__table">
        <thead>
          <tr>
            <th>Поле</th>
            <th>Основная запись</th>
            <th>Дубликат</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in preview.fields" :key="item.field">
            <td>{{ item.field }}</td>
            <td>
              <label>
                <input
                  v-model="selection[item.field]"
                  type="radio"
                  :name="`merge-field-${item.field}`"
                  value="survivor"
                />
                {{ item.survivor_value ?? '—' }}
              </label>
            </td>
            <td>
              <label>
                <input
                  v-model="selection[item.field]"
                  type="radio"
                  :name="`merge-field-${item.field}`"
                  value="victim"
                />
                {{ item.victim_value ?? '—' }}
              </label>
            </td>
          </tr>
        </tbody>
      </table>

      <div class="fx-merge-preview__links">
        <FxText depth="3">
          Переносимые связи: контакты/компании — {{ preview.transferable_links.contact_company_links ?? 0 }},
          сделки — {{ preview.transferable_links.deals ?? 0 }},
          реквизиты — {{ preview.transferable_links.requisites ?? 0 }}.
        </FxText>
      </div>

      <FxFlex gap="small" justify="flex-end">
        <FxButton v-if="conflictDetected" variant="secondary" @click="loadPreview">
          Обновить предпросмотр
        </FxButton>
        <FxButton :disabled="submitting || loading" @click="confirmMerge">
          Подтвердить слияние
        </FxButton>
      </FxFlex>
    </div>
  </section>
</template>
