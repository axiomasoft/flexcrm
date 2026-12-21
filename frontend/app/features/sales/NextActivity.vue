<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxSurface from '~/components/ui/FxSurface.vue'
import { FxFlex, FxInput, FxSelect, FxText } from '~/components/ui/controls'
import { newSalesIdempotencyKey } from './ClientPicker.vue'

const props = defineProps<{
  dealId: string
  stageName?: string
  busy?: boolean
}>()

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

const activityType = ref<'call' | 'meeting' | 'email'>('call')
const subject = ref('')
const startsAt = ref('')
const endsAt = ref('')

const typeOptions = [
  { value: 'call', label: 'Звонок' },
  { value: 'meeting', label: 'Встреча' },
  { value: 'email', label: 'Письмо' },
]

function submit() {
  if (!subject.value.trim() || props.busy) return
  emit('create', {
    dealId: props.dealId,
    activityType: activityType.value,
    subject: subject.value.trim(),
    startsAt: startsAt.value.trim(),
    endsAt: endsAt.value.trim(),
    idempotencyKey: newSalesIdempotencyKey('deal-next-activity'),
  })
}

function onKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape') {
    emit('cancel')
  }
}

onMounted(() => window.addEventListener('keydown', onKeydown))
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown))
</script>

<template>
  <FxSurface class="next-activity" data-testid="next-activity-prompt" padding="sm">
    <FxFlex direction="column" gap="xs">
      <FxText size="sm" weight="semibold">
        Назначить следующее дело{{ stageName ? ` (${stageName})` : '' }}
      </FxText>
      <FxText size="xs" muted>Отмена сохраняет новую стадию сделки.</FxText>
      <FxFlex gap="xs">
        <FxSelect v-model:value="activityType" :options="typeOptions" data-testid="next-activity-type" />
        <FxInput v-model:value="subject" placeholder="Тема дела" data-testid="next-activity-subject" />
      </FxFlex>
      <FxFlex gap="xs">
        <FxInput v-model:value="startsAt" placeholder="Начало (ISO 8601)" data-testid="next-activity-starts-at" />
        <FxInput v-model:value="endsAt" placeholder="Срок (ISO 8601)" data-testid="next-activity-ends-at" />
      </FxFlex>
      <FxFlex gap="xs">
        <FxButton size="sm" :disabled="!subject.trim() || busy" data-testid="next-activity-submit" @click="submit">
          Создать дело
        </FxButton>
        <FxButton size="sm" variant="ghost" data-testid="next-activity-cancel" @click="emit('cancel')">
          Пропустить
        </FxButton>
      </FxFlex>
    </FxFlex>
  </FxSurface>
</template>

<style scoped>
.next-activity {
  border: 1px solid var(--fx-accent, #2563eb);
  border-radius: 8px;
}
</style>
