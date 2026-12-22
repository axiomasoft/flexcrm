<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxSurface from '~/components/ui/FxSurface.vue'
import { FxFlex, FxInput, FxSelect, FxText } from '~/components/ui/controls'
import { useSessionStore } from '~/stores/session.store'
import { newSalesIdempotencyKey } from './ClientPicker.vue'

const props = withDefaults(
  defineProps<{
    dealId: string
    stageName?: string
    busy?: boolean
    error?: string | null
    forbidden?: boolean
    validationDetails?: string[]
    initialType?: 'call' | 'meeting' | 'email'
    successSeq?: number
  }>(),
  {
    stageName: undefined,
    busy: false,
    error: null,
    forbidden: false,
    validationDetails: () => [],
    initialType: 'call',
    successSeq: 0,
  },
)

const emit = defineEmits<{
  cancel: []
  create: [payload: {
    dealId: string
    activityType: 'call' | 'meeting' | 'email'
    subject: string
    startsAt: string
    endsAt: string
    idempotencyKey: string
  }]
}>()

const session = useSessionStore()

const activityType = ref<'call' | 'meeting' | 'email'>(props.initialType)
const subject = ref('')
const startsAt = ref('')
const endsAt = ref('')
const localValidationError = ref<string | null>(null)
const pendingIdempotencyKey = ref<string | null>(null)

const typeOptions = [
  { value: 'call', label: 'Звонок' },
  { value: 'meeting', label: 'Встреча' },
  { value: 'email', label: 'Письмо' },
]

function resetDraft(nextType: 'call' | 'meeting' | 'email' = props.initialType) {
  activityType.value = nextType
  subject.value = ''
  startsAt.value = ''
  endsAt.value = ''
  localValidationError.value = null
  pendingIdempotencyKey.value = null
}

function rotateKey() {
  pendingIdempotencyKey.value = null
  localValidationError.value = null
}

function onTypeUpdate(value: string | null) {
  if (value === 'call' || value === 'meeting' || value === 'email') {
    if (value !== activityType.value) rotateKey()
    activityType.value = value
  }
}

function onSubjectUpdate(value: string) {
  if (value !== subject.value) rotateKey()
  subject.value = value
}

function onStartsAtUpdate(value: string) {
  if (value !== startsAt.value) rotateKey()
  startsAt.value = value
}

function onEndsAtUpdate(value: string) {
  if (value !== endsAt.value) rotateKey()
  endsAt.value = value
}

function submit() {
  if (props.forbidden || props.busy) return
  const trimmedSubject = subject.value.trim()
  if (!trimmedSubject) {
    localValidationError.value = 'Укажите тему следующего дела.'
    return
  }
  const trimmedStart = startsAt.value.trim()
  const trimmedEnd = endsAt.value.trim()
  let startMs: number | null = null
  let endMs: number | null = null
  if (trimmedStart) {
    startMs = Date.parse(trimmedStart)
    if (Number.isNaN(startMs)) {
      localValidationError.value = 'Некорректная дата начала (ожидается ISO 8601).'
      return
    }
  }
  if (trimmedEnd) {
    endMs = Date.parse(trimmedEnd)
    if (Number.isNaN(endMs)) {
      localValidationError.value = 'Некорректная дата срока (ожидается ISO 8601).'
      return
    }
  }
  if (startMs !== null && endMs !== null && endMs < startMs) {
    localValidationError.value = 'Срок не может быть раньше начала.'
    return
  }
  localValidationError.value = null
  if (!pendingIdempotencyKey.value) {
    pendingIdempotencyKey.value = newSalesIdempotencyKey('deal-next-activity')
  }
  emit('create', {
    dealId: props.dealId,
    activityType: activityType.value,
    subject: trimmedSubject,
    startsAt: trimmedStart,
    endsAt: trimmedEnd,
    idempotencyKey: pendingIdempotencyKey.value,
  })
}

function onKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape') {
    emit('cancel')
  }
}

watch(
  () => props.initialType,
  (next) => {
    if (next !== activityType.value) {
      activityType.value = next
      pendingIdempotencyKey.value = null
    }
  },
)

watch(
  () => props.dealId,
  () => resetDraft(props.initialType),
)

watch(
  () => props.successSeq,
  (next, prev) => {
    if (next !== prev && next > 0) resetDraft(props.initialType)
  },
)

watch(
  () => JSON.stringify(session.queryScope),
  () => resetDraft(props.initialType),
)

onMounted(() => window.addEventListener('keydown', onKeydown))
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown))
</script>

<template>
  <FxSurface class="next-activity" data-testid="next-activity-prompt">
    <FxFlex direction="column" gap="xs">
      <FxText size="sm" weight="semibold">
        Назначить следующее дело{{ stageName ? ` (${stageName})` : '' }}
      </FxText>
      <FxText size="xs" muted>Отмена сохраняет новую стадию сделки.</FxText>

      <FxAlert
        v-if="forbidden"
        type="error"
        title="Недостаточно прав для создания дела по сделке (403)."
        data-testid="next-activity-forbidden"
      />

      <template v-else>
        <FxAlert
          v-if="localValidationError"
          type="warning"
          :title="localValidationError"
          data-testid="next-activity-validation-error"
        />
        <FxAlert
          v-if="error"
          type="error"
          :title="error"
          data-testid="next-activity-error"
        >
          <ul v-if="validationDetails.length > 0" class="next-activity__details">
            <li v-for="(detail, idx) in validationDetails" :key="idx">{{ detail }}</li>
          </ul>
        </FxAlert>

        <FxFlex gap="xs" wrap>
          <FxSelect
            :value="activityType"
            :options="typeOptions"
            :disabled="busy"
            data-testid="next-activity-type"
            @update:value="onTypeUpdate"
          />
          <FxInput
            :value="subject"
            placeholder="Тема дела"
            :disabled="busy"
            data-testid="next-activity-subject"
            @update:value="onSubjectUpdate"
          />
        </FxFlex>
        <FxFlex gap="xs" wrap>
          <FxInput
            :value="startsAt"
            placeholder="Начало (ISO 8601)"
            :disabled="busy"
            data-testid="next-activity-starts-at"
            @update:value="onStartsAtUpdate"
          />
          <FxInput
            :value="endsAt"
            placeholder="Срок (ISO 8601)"
            :disabled="busy"
            data-testid="next-activity-ends-at"
            @update:value="onEndsAtUpdate"
          />
        </FxFlex>
        <FxFlex gap="xs">
          <FxButton
            size="small"
            type="primary"
            :loading="busy"
            :disabled="!subject.trim() || busy"
            data-testid="next-activity-submit"
            @click="submit"
          >
            Создать дело
          </FxButton>
          <FxButton
            size="small"
            quaternary
            :disabled="busy"
            data-testid="next-activity-cancel"
            @click="emit('cancel')"
          >
            Пропустить
          </FxButton>
        </FxFlex>
      </template>
    </FxFlex>
  </FxSurface>
</template>

<style scoped>
.next-activity {
  border: 1px solid var(--fx-accent, var(--color-action-primary, #2563eb));
  border-radius: 8px;
  padding: var(--spacing-sm, 12px);
}
.next-activity__details {
  margin: 4px 0 0;
  padding-left: 18px;
  font-size: 12px;
}
</style>
