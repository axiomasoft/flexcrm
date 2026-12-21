<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import BlockEditor, { type SiteBlock } from './BlockEditor.vue'
import FormMapping from './FormMapping.vue'
import ReleasePanel from './ReleasePanel.vue'

const props = withDefaults(defineProps<{ siteId?: string; pageId?: string }>(), { siteId: '', pageId: '' })
const activeSiteId = ref(props.siteId)
const activePageId = ref(props.pageId)
watch(() => props.siteId, (value) => { activeSiteId.value = value })
watch(() => props.pageId, (value) => { activePageId.value = value })

const hasTarget = computed(() => activeSiteId.value.trim().length > 0 && activePageId.value.trim().length > 0)
const title = ref('Новая страница')
const schemaVersion = ref(1)
const blocks = ref<SiteBlock[]>([])
const expectedVersion = ref(1)
const saving = ref(false)
const error = ref('')
const saved = ref(false)

async function save() {
  error.value = ''
  saved.value = false
  const siteId = activeSiteId.value.trim()
  const pageId = activePageId.value.trim()
  if (!siteId || !pageId) {
    error.value = 'Сначала выберите сайт и страницу.'
    return
  }

  saving.value = true
  try {
    const response = await fetch(
      `/api/v1/sites/${encodeURIComponent(siteId)}/pages/${encodeURIComponent(pageId)}/revisions`,
      {
        method: 'POST',
        headers: { 'content-type': 'application/json', 'idempotency-key': crypto.randomUUID() },
        body: JSON.stringify({
          expectedVersion: expectedVersion.value,
          schemaVersion: schemaVersion.value,
          title: title.value,
          blocks: blocks.value,
        }),
      },
    )
    if (response.status === 409) throw new Error('Версия страницы уже изменена. Обновите редактор.')
    if (!response.ok) throw new Error('Не удалось сохранить страницу.')
    const result = await response.json() as { version?: number; revision?: { version?: number } }
    expectedVersion.value = result.revision?.version ?? result.version ?? expectedVersion.value + 1
    saved.value = true
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Не удалось сохранить страницу.'
  } finally {
    saving.value = false
  }
}
</script>
<template>
  <section class="site-studio" aria-label="Site Studio">
    <header>
      <h1>Site Studio</h1>
      <input v-model="activeSiteId" aria-label="ID сайта" placeholder="ID сайта" :disabled="saving" />
      <input v-model="activePageId" aria-label="ID страницы" placeholder="ID страницы" :disabled="saving" />
      <input v-model="title" aria-label="Заголовок страницы" :disabled="saving" />
      <button type="button" :disabled="saving || !hasTarget" @click="save">
        {{ saving ? 'Сохранение…' : 'Сохранить ревизию' }}
      </button>
    </header>
    <p v-if="!hasTarget" role="status">Укажите сайт и страницу для сохранения ревизии.</p>
    <p v-if="error" role="alert">{{ error }}</p>
    <p v-if="saved" role="status">Ревизия сохранена</p>
    <BlockEditor v-model="blocks" :readonly="saving" />
    <FormMapping
      :site-id="activeSiteId"
      :page-id="activePageId"
      :expected-version="expectedVersion"
      @saved="(payload) => { expectedVersion = payload.version }"
    />
    <ReleasePanel
      :site-id="activeSiteId"
      :site-version="expectedVersion"
      :pages="hasTarget ? [{ path: '/', pageId: activePageId, revisionNo: expectedVersion }] : []"
    />
  </section>
</template>
