<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { FxFlex, FxTag, FxText } from '~/components/ui/controls'
import {
  createSalesApi,
  getSalesErrorMessage,
  newSalesIdempotencyKey,
  type CompanyRequisite,
  type ContactCompanyLink,
  type CounterpartyCompany,
  type CounterpartyContact,
  type SalesApi,
} from './ClientPicker.vue'

const props = withDefaults(
  defineProps<{
    contactId: string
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
  'open-merge': [payload: { entityType: 'contact' | 'company'; survivorId: string }]
  linked: [link: ContactCompanyLink]
}>()

const resolvedApi = computed(() => props.api ?? createSalesApi())

const loading = ref(false)
const error = ref<string | null>(null)
const contact = ref<CounterpartyContact | null>(null)
const links = ref<ContactCompanyLink[]>([])
const companies = ref<CounterpartyCompany[]>([])
const primaryCompany = ref<CounterpartyCompany | null>(null)
const requisites = ref<CompanyRequisite[]>([])
const selectedCompanyId = ref<string>('')
const linking = ref(false)

async function loadPanel(): Promise<void> {
  if (!props.contactId || !props.open) return
  loading.value = true
  error.value = null
  try {
    const [ct, ctLinks, allCompanies] = await Promise.all([
      resolvedApi.value.getContact(props.contactId),
      resolvedApi.value.listContactCompanies(props.contactId),
      resolvedApi.value.listCompanies(),
    ])
    contact.value = ct
    links.value = ctLinks
    companies.value = allCompanies

    const primaryLink = ctLinks.find((l) => l.is_primary) ?? ctLinks[0] ?? null
    if (primaryLink) {
      const [co, reqs] = await Promise.all([
        resolvedApi.value.getCompany(primaryLink.crm_company_id),
        resolvedApi.value.listCompanyRequisites(primaryLink.crm_company_id),
      ])
      primaryCompany.value = co
      requisites.value = reqs
    } else {
      primaryCompany.value = null
      requisites.value = []
    }
  } catch (err) {
    error.value = getSalesErrorMessage(err, 'Не удалось загрузить карточку клиента.')
  } finally {
    loading.value = false
  }
}

async function attachCompany(): Promise<void> {
  if (!contact.value || !selectedCompanyId.value || linking.value) return
  linking.value = true
  error.value = null
  try {
    const created = await resolvedApi.value.createContactCompanyLink(
      contact.value.id,
      { crm_company_id: selectedCompanyId.value, is_primary: links.value.length === 0 },
      newSalesIdempotencyKey(),
    )
    emit('linked', created)
    selectedCompanyId.value = ''
    await loadPanel()
  } catch (err) {
    error.value = getSalesErrorMessage(err, 'Не удалось связать контакт с контрагентом.')
  } finally {
    linking.value = false
  }
}

function handleKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape' && props.open) {
    emit('close')
  }
}

watch(
  () => [props.contactId, props.open] as const,
  ([id, isOpen]) => {
    if (id && isOpen) void loadPanel()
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
  <section v-if="open" class="fx-client-panel" role="region" aria-label="Карточка клиента CRM">
    <FxFlex justify="space-between" align="center" class="fx-client-panel__header">
      <FxText strong>{{ contact?.full_name ?? 'Контакт' }}</FxText>
      <FxFlex gap="small">
        <FxButton
          v-if="contact"
          size="small"
          variant="secondary"
          @click="emit('open-merge', { entityType: 'contact', survivorId: contact.id })"
        >
          Слить дубли
        </FxButton>
        <FxButton size="small" variant="ghost" @click="emit('close')">Закрыть</FxButton>
      </FxFlex>
    </FxFlex>

    <FxAlert v-if="error" type="error" :title="error" />

    <div v-if="contact" class="fx-client-panel__body">
      <div class="fx-client-panel__section">
        <FxText depth="3">Основные каналы</FxText>
        <div>Телефон: {{ contact.primary_phone ?? '—' }}</div>
        <div>Email: {{ contact.primary_email ?? '—' }}</div>
      </div>

      <div class="fx-client-panel__section">
        <FxText depth="3">Компания-контрагент</FxText>
        <div v-if="primaryCompany">
          <FxText strong>{{ primaryCompany.name }}</FxText>
          <FxTag v-if="primaryCompany.inn" size="small">ИНН {{ primaryCompany.inn }}</FxTag>
          <div v-for="req in requisites" :key="req.id" class="fx-client-panel__requisite">
            {{ req.full_legal_name }} ({{ req.preset_type }})
          </div>
        </div>
        <div v-else>Связь с контрагентом не задана.</div>

        <FxFlex gap="small" class="fx-client-panel__link-form">
          <select v-model="selectedCompanyId" aria-label="Выбрать контрагента">
            <option value="">Выберите контрагента…</option>
            <option v-for="co in companies" :key="co.id" :value="co.id">{{ co.name }}</option>
          </select>
          <FxButton size="small" :disabled="!selectedCompanyId || linking" @click="attachCompany">
            Связать
          </FxButton>
        </FxFlex>
      </div>
    </div>
  </section>
</template>
