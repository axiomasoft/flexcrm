import { useQuery } from '@tanstack/vue-query'
import { computed, defineAsyncComponent, defineComponent, h, provide, shallowRef, watch, type PropType } from 'vue'
import * as v from 'valibot'
import FxButton from '~/components/ui/FxButton.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import { useWorkspace } from '~/composables/useWorkspace'
import { getApiClient } from '~/core/api/clientSingleton'
import type { PanelAccess } from '~/core/contracts/extensions'
import { documentCloseGuard, panelKey } from '~/core/contracts/panel'
import { DriveSchema, type Task } from '~/core/contracts/workspace'
import { usePanelStackStore } from '~/stores/panelStack.store'

export { default as RecentDocuments } from './RecentDocuments.vue'
export { default as CompanyDrive } from './CompanyDrive.vue'
export { default as DriveSelection } from './DriveSelection.vue'
export { default as StandaloneDocument } from './StandaloneDocument.vue'

const named = { id: v.string(), name: v.string() }
const documentInfo = v.object({
  ...named,
  sequence: v.number(),
  parent: v.string(),
  path: v.array(v.object(named)),
})

export const readDocumentPanel: PanelAccess['read'] = async (id, context, signal) => {
  const { workspace } = getApiClient()
  if (!workspace) throw new Error('Рабочая область недоступна')
  return v.parse(documentInfo, await workspace(context, 'document-info', { id }, signal))
}

const DocumentWorkspace = defineAsyncComponent(() => import('./DocumentWorkspace.vue'))

export const DocumentPanel = defineComponent({
  props: { id: { type: String, required: true }, show: { type: Boolean, required: true } },
  emits: ['close', 'afterLeave'],
  setup(props, { emit }) {
    const panels = usePanelStackStore()
    provide(documentCloseGuard, (guard) => panels.beforeClose({ kind: 'document', id: props.id }, guard))
    return () => h(FxSheet, {
      show: props.show,
      width: 1180,
      title: 'Документ',
      onClose: () => emit('close'),
      onAfterLeave: () => emit('afterLeave'),
    }, { default: () => h(DocumentWorkspace, { id: props.id }) })
  },
})

export const TaskProjectDocuments = defineComponent({
  props: { task: { type: Object as PropType<Readonly<Task>>, required: true } },
  setup(props) {
    const panels = usePanelStackStore()
    const { api, can, project, scope } = useWorkspace(() => ({ view: 'task', id: props.task.id }))
    const folder = computed(() => project(props.task.project_id)?.drive_id)
    const active = computed(() => panels.stack.some((panel) => panel.kind === 'task' && panel.id === props.task.id))
    const enabled = computed(() => active.value && !!folder.value && can('files.objects.read'))
    const listing = useQuery({
      enabled,
      queryKey: computed(() => [...scope.value, 'drive', folder.value]),
      queryFn: async ({ signal, queryKey }) =>
        v.parse(DriveSchema, await api('drive', { parent: queryKey.at(-1) }, signal)),
      staleTime: 0,
      refetchOnMount: 'always',
      refetchOnWindowFocus: true,
      refetchInterval: 30000,
      retry: false,
    })
    const checking = shallowRef(true)
    watch([enabled, folder], ([open, parent], _, onCleanup) => {
      checking.value = true
      if (!open || !parent) return
      let current = true
      onCleanup(() => { current = false })
      void listing.refetch({ cancelRefetch: false }).then(() => {
        if (current) checking.value = false
      })
    }, { immediate: true })
    const key = (id: string) => panelKey({ kind: 'document', id })
    watch(() => panels.denied, (next, previous) => {
      if (listing.data.value?.items.some((item) => next.has(key(item.id)) && !previous.has(key(item.id))))
        void listing.refetch()
    })
    return () => {
      const current = listing.data.value
      if (!enabled.value || checking.value || !listing.isSuccess.value || !current || current.id !== folder.value)
        return null
      const documents = current.items.filter((item) => item.kind === 'document' && !panels.denied.has(key(item.id)))
      if (!documents.length) return null
      return h('section', { class: 'stack', 'aria-label': 'Документы проекта' }, [
        h('h3', 'Документы проекта'),
        ...documents.map((item) => h(FxButton, {
          key: item.id,
          text: true,
          type: 'primary',
          'data-panel-trigger': key(item.id),
          onClick: (event: MouseEvent) => panels.open(
            { kind: 'document', id: item.id }, event.currentTarget as HTMLElement,
          ),
        }, { default: () => item.name })),
      ])
    }
  },
})

export { default as DrivePicker } from './DrivePicker.vue'
import { createDriveAdapter } from './driveAdapter'
export async function locateDrive(nodeId: string) {
  const adapter = createDriveAdapter()
  const node = await adapter.client.nodes.get(nodeId)
  adapter.assertCurrent()
  if (node.id !== nodeId || !node.abilities.view) throw new Error('Вложение недоступно')
  return node.drive_id
}
