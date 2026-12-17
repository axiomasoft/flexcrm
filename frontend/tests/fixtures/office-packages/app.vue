<script setup lang="ts">
import { defineComponent, h, markRaw, nextTick, onMounted, ref, shallowRef } from 'vue'
import type { Node, NodeId } from '@vaulter/vue'

const surfaceNames = ['page', 'panel'] as const
const theme = ref<'light' | 'dark'>('light')
const brand = ref<'north' | 'south' | 'fallback'>('north')
const login = import.meta.client && window.location.pathname === '/login'
const panel = ref<HTMLDialogElement>()
const panelTrigger = ref<HTMLButtonElement>()
const grid = ref(false)
const chat = shallowRef<ReturnType<typeof defineComponent>>()
const drive = shallowRef<typeof import('@vaulter/vue')['VaulterNodeList']>()
const failure = ref({ chat: false, drive: false })
const selection = ref<Record<typeof surfaceNames[number], readonly NodeId[]>>({ page: [], panel: [] })

const nodes: Node[] = ['Roadmap', 'Minutes'].map((name, index) => ({
  id: String(index + 1), drive_id: 'office', parent_id: null, kind: 'folder', name,
  mime: null, extension: null, size_bytes: 0, sequence: 0, etag: name,
  inherits_access: true, properties: {},
  created_at: '2026-12-18T00:00:00Z', created_by: null,
  updated_at: '2026-12-18T00:00:00Z', updated_by: null,
  content_modified_at: null, content_modified_by: null, trashed_at: null, trashed_by: null,
  sync_key: null, trash_root: false, presentation: null,
  abilities: { view: true, download: true, comment: false, edit: false, create: false,
    move: false, copy: false, trash: false, restore: false, share: false, manage: false, delete: false },
  viewer: { starred: false }, scan_status: 'not_required', file: null, document: null,
}))

async function loadChat() {
  failure.value.chat = false
  try {
    const [{ createChatomChat, createChatomClient }, { ChatProvider, MessageInput }] =
      await Promise.all([
        import('@axiomasoft/chatom'),
        import('@axiomasoft/chatom/vue'),
        import('@axiomasoft/chatom/vue/style.css'),
      ])
    chat.value = markRaw(defineComponent({
      setup() {
        const session = createChatomChat({
          client: createChatomClient({ baseUrl: '/fixture/chatom' }), userId: 'fixture-user',
        })
        return () => h(ChatProvider, { chat: session }, {
          default: () => h(MessageInput, {
            channelId: 'office', placeholder: 'Message', disableAttachments: true,
          }),
        })
      },
    }))
  } catch {
    failure.value.chat = true
  }
}

async function loadDrive() {
  failure.value.drive = false
  try {
    const [{ VaulterNodeList }] = await Promise.all([
      import('@vaulter/vue'), import('@vaulter/vue/theme.css'),
    ])
    drive.value = markRaw(VaulterNodeList)
  } catch {
    failure.value.drive = true
  }
}

function bindPanel(element: unknown) {
  if (element instanceof HTMLDialogElement) panel.value = element
}

async function openPanel() {
  await nextTick()
  panel.value?.showModal()
}

onMounted(() => {
  if (login) return
  void loadChat()
  void loadDrive()
  if (window.location.pathname === '/panel') void openPanel()
})
</script>

<template>
  <main v-if="login"><h1>Sign in</h1></main>
  <main v-else class="fixture">
    <h1>Office package fixture</h1>
    <button ref="panelTrigger" @click="openPanel">Open office panel</button>
    <button @click="theme = theme === 'light' ? 'dark' : 'light'">Switch theme</button>
    <button @click="brand = brand === 'north' ? 'south' : 'north'">Switch brand</button>
    <button @click="brand = 'fallback'">Use package fallbacks</button>
    <button @click="grid = !grid">Switch list layout</button>
    <component
      :is="surface === 'panel' ? 'dialog' : 'section'"
      v-for="surface in surfaceNames"
      :key="surface"
      :ref="bindPanel"
      class="fx-office"
      :data-office-theme="surface === 'page' ? theme : theme === 'light' ? 'dark' : 'light'"
      :data-fixture-brand="brand"
      data-vaulter-theme
      :data-testid="surface"
      :aria-label="surface === 'panel' ? 'Office panel' : 'Office page'"
      @close="panelTrigger?.focus()"
    >
      <div class="chatom">
        <component :is="chat" v-if="chat" />
        <p v-else-if="failure.chat" role="alert">Chat unavailable <button @click="loadChat">Try chat again</button></p>
      </div>
      <component
        :is="drive"
        v-if="drive"
        :nodes="nodes"
        :view-mode="grid ? 'grid' : 'list'"
        selection-mode="multiple"
        v-model:selected-ids="selection[surface]"
        :actions="['download']"
      />
      <p v-else-if="failure.drive" role="alert">Drive unavailable <button @click="loadDrive">Try drive again</button></p>
      <template v-if="surface === 'panel'">
        <button autofocus @click="panel?.close()">Close panel</button>
        <button @click="theme = theme === 'light' ? 'dark' : 'light'">Switch theme</button>
        <button @click="brand = brand === 'north' ? 'south' : 'north'">Switch brand</button>
        <button @click="brand = 'fallback'">Use package fallbacks</button>
        <button @click="grid = !grid">Switch list layout</button>
      </template>
    </component>
  </main>
</template>

<style>
.fixture { margin: 24px auto; max-width: 760px; padding: 0 16px; }
.fixture button { margin: 4px; }
.fixture .fx-office {
  margin-block: 16px;
  padding: 16px;
  border: 0;
  border-radius: 12px;
  background: var(--color-bg-elevated, var(--office-surface-fallback));
  color: var(--color-text, var(--office-text-fallback));
}
.fixture dialog.fx-office { margin: auto; width: min(660px, calc(100vw - 32px)); }
.fixture .chatom { margin-bottom: 12px; }
.fx-office[data-fixture-brand='north'] {
  --color-bg-subtle: #eff6ff;
  --color-bg-elevated: #f0f9ff;
  --color-text: #172554;
  --color-text-muted: #334155;
  --color-border: #bfdbfe;
  --color-action-primary: #1d4ed8;
  --color-text-on-accent: #fff;
}
.fx-office[data-fixture-brand='south'] {
  --color-bg-subtle: #fefce8;
  --color-bg-elevated: #fffbeb;
  --color-text: #451a03;
  --color-text-muted: #78350f;
  --color-border: #fde68a;
  --color-action-primary: #92400e;
  --color-text-on-accent: #fff;
}
.fx-office[data-fixture-brand='north'][data-office-theme='dark'] {
  --color-bg-subtle: #172554;
  --color-bg-elevated: #1e3a8a;
  --color-text: #eff6ff;
  --color-text-muted: #bfdbfe;
  --color-border: #60a5fa;
  --color-action-primary: #93c5fd;
  --color-text-on-accent: #172554;
}
.fx-office[data-fixture-brand='south'][data-office-theme='dark'] {
  --color-bg-subtle: #422006;
  --color-bg-elevated: #451a03;
  --color-text: #fef3c7;
  --color-text-muted: #fde68a;
  --color-border: #d97706;
  --color-action-primary: #fbbf24;
  --color-text-on-accent: #422006;
}
</style>
