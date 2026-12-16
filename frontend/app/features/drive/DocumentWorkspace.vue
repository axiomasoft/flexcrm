<script setup lang="ts">
import { computed, ref } from 'vue'
import { useHead } from '#imports'
import { NuxtLink } from '#components'
import { ArrowLeft, ChevronRight, FileText, Maximize2, Minimize2, Share2 } from 'lucide-vue-next'
import { useRouter } from 'vue-router'
import { useQuery } from '@tanstack/vue-query'
import * as v from 'valibot'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { FxIconBox, FxSpin, useMessage } from '~/components/ui/controls'
import { useDriveLink } from '~/composables/useDriveLink'
import { useWorkspace } from '~/composables/useWorkspace'
import { ApiError } from '~/core/contracts/problem.contracts'
import DriveDocument from './DriveDocument.vue'
import DriveDocumentTitle from './DriveDocumentTitle.vue'

const props = defineProps<{ id: string; standalone?: boolean }>()
const { api, scope, state, notify } = useWorkspace({ view: 'drive' })
const router = useRouter()
const driveLink = useDriveLink()
const message = useMessage()
const title = ref<InstanceType<typeof DriveDocumentTitle>>()
const manualLink = ref('')
const named = { id: v.string(), name: v.string() }
const schema = v.object({
  ...named,
  sequence: v.number(),
  parent: v.string(),
  path: v.array(v.object(named)),
})
const query = useQuery({
  queryKey: computed(() => [...scope.value, 'drive', 'document', props.id]),
  queryFn: async ({ signal }) =>
    v.parse(schema, await api('document-info', { id: props.id }, signal)),
  retry: false,
  gcTime: 0,
  refetchOnWindowFocus: true,
  refetchInterval: 30000,
})
// A transient metadata failure must not tear down the open Yjs session.
const info = computed<v.InferOutput<typeof schema> | undefined>((previous) => {
  const error = query.error.value
  if (!error) return query.data.value
  if (error instanceof ApiError && error.status < 500 && ![408, 429].includes(error.status))
    return undefined
  return previous
})
useHead(() => ({ title: info.value?.name ?? 'Документ' }))
const folder = computed(() => info.value?.path.at(-1)?.id)
const direct = computed(() => ({
  path: '/doc/' + encodeURIComponent(props.id),
  query: driveLink().query,
}))
async function share() {
  const url = new URL(router.resolve(direct.value).href, window.location.origin).href
  try {
    await navigator.clipboard.writeText(url)
    message.success('Ссылка скопирована. Открыть документ смогут сотрудники с доступом.')
  } catch {
    manualLink.value = url
  }
}
async function rename(name: string, sequence: number) {
  try {
    await api('document-rename', { id: props.id, name, sequence })
  } finally {
    notify('drive')
    await query.refetch()
  }
}
</script>

<template>
  <section class="office" :class="{ standalone }">
    <header class="office-head">
      <FxButton
        quaternary
        circle
        aria-label="Вернуться в папку"
        @click="router.push(driveLink(folder))"
      >
        <template #icon><FxIconBox :component="ArrowLeft" /></template>
      </FxButton>
      <nav aria-label="Путь на диске">
        <div class="folders">
          <NuxtLink :to="driveLink()">Общий диск</NuxtLink>
          <template v-for="part in info?.path" :key="part.id">
            <ChevronRight :size="14" />
            <NuxtLink :to="driveLink(part.id)">{{
              state?.projects.find((p) => p.drive_id === part.id)?.title ?? part.name
            }}</NuxtLink>
          </template>
        </div>
        <ChevronRight class="separator" :size="14" />
        <FileText class="doc-icon" :size="20" />
        <DriveDocumentTitle
          v-if="info && state?.disk_write"
          ref="title"
          :name="info.name"
          :sequence="info.sequence"
          :rename="rename"
        />
        <h1 v-else-if="info">{{ info.name }}</h1>
      </nav>
      <template v-if="info">
        <FxButton
          quaternary
          :aria-label="standalone ? 'Открыть на диске' : 'На весь экран'"
          :title="standalone ? 'Открыть на диске' : 'На весь экран'"
          @click="router.push(standalone ? driveLink(folder, id) : direct)"
        >
          <template #icon><FxIconBox :component="standalone ? Minimize2 : Maximize2" /></template>
        </FxButton>
        <FxButton type="primary" aria-label="Поделиться" @click="share">
          <template #icon><FxIconBox :component="Share2" /></template
          ><span class="share">Поделиться</span>
        </FxButton>
      </template>
    </header>
    <div v-if="manualLink" class="fallback">
      <input
        readonly
        :value="manualLink"
        aria-label="Ссылка на документ"
        @focus=";($event.target as HTMLInputElement).select()"
      />
      <FxButton size="small" @click="manualLink = ''">Закрыть</FxButton>
    </div>
    <FxAlert v-if="query.error.value" type="error" role="alert">
      {{ info ? 'Не удалось обновить сведения о документе.' : query.error.value.message }}
      <FxButton size="small" @click="query.refetch()">Повторить</FxButton>
    </FxAlert>
    <DriveDocument
      v-if="info"
      :id="id"
      :name="info.name"
      :parent="info.parent"
      @share="share"
      @rename="title?.focus()"
    />
    <FxSpin v-else-if="!query.error.value" />
  </section>
</template>
<style scoped lang="scss">
.office {
  height: 100%;
  display: flex;
  flex-direction: column;
  min-width: 0;
  color: var(--color-text);
  background: var(--color-bg-elevated);
  border: 1px solid var(--color-border);
  border-radius: 12px;
  overflow: hidden;
  font-size: 14px;
}
.office.standalone {
  border: none;
  border-radius: 0;
}
.office-head,
nav,
.folders,
.fallback {
  display: flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
}
.office-head,
.fallback {
  padding: 9px 14px;
  border-bottom: 1px solid var(--color-border);
}
nav,
input {
  flex: 1;
}
nav {
  color: var(--color-text-muted);
}
nav svg {
  flex: none;
}
.doc-icon {
  color: var(--color-action-primary);
}
.folders {
  max-width: 54%;
  overflow: auto;
  scrollbar-width: thin;
}
.folders a,
h1 {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: inherit;
  text-decoration: none;
  min-width: 5em;
}
.folders a:hover {
  color: var(--color-link);
  text-decoration: underline;
}
h1 {
  margin: 0;
  font-size: 16px;
  color: var(--color-text);
}
@media (max-width: 800px) {
  .office-head {
    padding: 6px;
    gap: 2px;
  }
  .share,
  .separator {
    display: none;
  }
  nav {
    flex-wrap: wrap;
    gap: 0;
  }
  .folders {
    max-width: 100%;
    width: 100%;
    font-size: 12px;
  }
  nav h1 {
    max-width: calc(100% - 22px);
  }
}
@media print {
  .office-head,
  .fallback {
    display: none;
  }
}
</style>
