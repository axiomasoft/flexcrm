<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import { FxSelect } from '~/components/ui/controls'
import ClientPanel from './ClientPanel.vue'
import MergePreview from './MergePreview.vue'
import { getSalesErrorMessage, type SalesApi } from './ClientPicker.vue'

const props = defineProps<{ api: SalesApi; client: { entityType: 'contact' | 'company'; id: string } }>()
const emit = defineEmits<{
  close: []
  openClient: [client: { entityType: 'contact' | 'company'; id: string }]
  merged: []
}>()

const comparing = ref(false)
const options = ref<{ value: string; label: string }[]>([])
const victimId = ref<string | null>(null)
const error = ref('')
let controller: AbortController | undefined

function cancelComparison() {
  controller?.abort()
  comparing.value = false
  victimId.value = null
  options.value = []
  error.value = ''
}

async function compare() {
  comparing.value = true
  controller = new AbortController()
  const signal = controller.signal
  try {
    const clients = props.client.entityType === 'contact'
      ? (await props.api.listContacts(signal)).map(c => ({ value: c.id, label: c.full_name }))
      : (await props.api.listCompanies(signal)).map(c => ({ value: c.id, label: c.name }))
    if (!signal.aborted) options.value = clients.filter(c => c.value !== props.client.id)
  } catch (err) {
    if (!signal.aborted) error.value = getSalesErrorMessage(err, 'Не удалось загрузить клиентов.')
  }
}

onBeforeUnmount(() => controller?.abort())
</script>

<template>
  <FxSheet show title="Клиент" @close="comparing ? cancelComparison() : emit('close')">
    <ClientPanel
      v-if="!comparing"
      :api="api"
      :entity-type="client.entityType"
      :contact-id="client.entityType === 'contact' ? client.id : undefined"
      :company-id="client.entityType === 'company' ? client.id : undefined"
      @close="emit('close')"
      @open-client="emit('openClient', $event)"
      @open-merge="compare"
    />
    <template v-else>
      <FxAlert v-if="error" type="error">{{ error }}</FxAlert>
      <FxSelect
        v-model:value="victimId"
        :options="options"
        placeholder="Выберите вторую запись для сравнения"
        filterable
        data-merge-candidate
      />
      <MergePreview
        v-if="victimId"
        :api="api"
        :entity-type="client.entityType"
        :survivor-id="client.id"
        :victim-id="victimId"
        @close="cancelComparison"
        @merged="cancelComparison(); emit('merged')"
      />
      <FxButton v-else secondary @click="cancelComparison">Назад</FxButton>
    </template>
  </FxSheet>
</template>
