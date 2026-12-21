<script setup lang="ts">
import { computed, ref } from 'vue'
import { useHead } from '#imports'
import { useRoute, useRouter } from 'vue-router'
import FxButton from '~/components/ui/FxButton.vue'
import { CanvasEditor, cloneTemplateWithFreshIds, type CanvasScene, type CanvasTemplateId } from '~/features/canvas'

useHead({ title: 'Доски' })

const route = useRoute()
const router = useRouter()

const activeNodeId = computed(() => (typeof route.query.node === 'string' ? route.query.node : null))
const activeScene = ref<CanvasScene>(cloneTemplateWithFreshIds('blank'))
const activeTitle = ref('Новая доска')
const activeEtag = ref('')

const templates: ReadonlyArray<{ id: CanvasTemplateId; label: string; description: string }> = [
  { id: 'blank', label: 'Пустой холст', description: 'Чистая сцена для произвольных схем' },
  { id: 'kanban-sketch', label: 'Канбан-эскиз', description: 'Две рамки и стартовый стикер' },
  { id: 'bpmn-flow', label: 'BPMN-процесс', description: 'Старт, обработка, финиш и соединители' },
  { id: 'retro-board', label: 'Ретроспектива', description: 'Две колонки для командного разбора' },
]

function openTemplate(id: CanvasTemplateId, label: string) {
  activeScene.value = cloneTemplateWithFreshIds(id)
  activeTitle.value = label
  activeEtag.value = ''
  void router.push({ path: '/drive/boards', query: { node: crypto.randomUUID() } })
}

function closeBoard() {
  void router.push({ path: '/drive/boards' })
}
</script>

<template>
  <main class="boards-page">
    <CanvasEditor
      v-if="activeNodeId"
      :node-id="activeNodeId"
      :title="activeTitle"
      :initial-scene="activeScene"
      :initial-etag="activeEtag"
      @close="closeBoard"
    />
    <section v-else class="boards-gallery" aria-label="Шаблоны свободного холста">
      <header class="boards-header">
        <h1>Свободные холсты</h1>
      </header>
      <div class="boards-grid">
        <article v-for="tpl in templates" :key="tpl.id" class="board-card">
          <h2>{{ tpl.label }}</h2>
          <p>{{ tpl.description }}</p>
          <FxButton type="primary" size="small" @click="openTemplate(tpl.id, tpl.label)">
            Создать
          </FxButton>
        </article>
      </div>
    </section>
  </main>
</template>

<style scoped>
.boards-page { height: 100%; display: flex; flex-direction: column; }
.boards-gallery { padding: 20px; display: flex; flex-direction: column; gap: 16px; }
.boards-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 12px; }
.board-card { border: 1px solid var(--fx-border, #e2e8f0); border-radius: 8px; padding: 14px; display: flex; flex-direction: column; gap: 8px; }
</style>
