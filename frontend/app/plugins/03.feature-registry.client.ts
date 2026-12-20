import { defineNuxtPlugin, navigateTo } from '#app'
import { defineAsyncComponent, defineComponent, h, onMounted, onScopeDispose, ref, shallowReactive, shallowRef, type PropType } from 'vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import { useWorkspace } from '~/composables/useWorkspace'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { useSessionStore } from '~/stores/session.store'
import { loadTaskForm, messageTaskAction, taskFromMessage } from '~/features/tasks'
import * as v from 'valibot'
import { ProjectSchema, unavailable } from '~/core/api/cellTransport'
import { getApiClient } from '~/core/api/clientSingleton'
import { workspaceExtensions, type CalendarEventLaunch, type DiscussionExtension, type DiscussionMessageRef, type DiscussionSubject, type PanelAccess } from '~/core/contracts/extensions'
import { WorkspaceSchema } from '~/core/contracts/workspace'

const drive = () => import('~/features/drive')
const messenger = () => import('~/features/messenger')
const documentPanels = import.meta.env.VITE_FLEXCRM_DOCUMENT_PANELS !== 'off'
const DocumentLocation = v.object({ id: v.string(), parent: v.string() })

const documentAccess: PanelAccess = {
  key: (id) => ['drive', 'document', id],
  read: (...args) => drive().then((m) => m.readDocumentPanel(...args)),
  allows(id, data, parent) {
    const metadata = v.safeParse(DocumentLocation, data)
    if (!metadata.success || metadata.output.id !== id || parent?.panel.kind !== 'task')
      return false
    const projection = v.safeParse(WorkspaceSchema, parent.data)
    if (!projection.success || !projection.output.permissions.includes('files.objects.read'))
      return false
    const task = projection.output.tasks.find((item) => item.id === parent.panel.id)
    const project = projection.output.projects.find((item) => item.id === task?.project_id)
    return !!project && metadata.output.parent === project.drive_id
  },
}

const projectAccess: PanelAccess = {
  key: (id) => ['projects.project.get', id],
  async read(id, context, signal) {
    const call = getApiClient().call
    if (!call) throw unavailable()
    const { data } = await call('projects.project.get', { id }, context, signal)
    if (data.id !== id || data.company_id !== context.companyId) throw unavailable()
    return data
  },
  allows(id, data) {
    const result = v.safeParse(ProjectSchema, data)
    return result.success && result.output.id === id
  },
}

function workspaceAccess(view: 'task'): PanelAccess {
  return {
    key: (id) => [view, { view, id }],
    async read(id, context, signal) {
      const { workspace } = getApiClient()
      if (!workspace) throw new Error('Рабочая область недоступна')
      const result = v.parse(WorkspaceSchema, await workspace(context, 'view', { view, id }, signal))
      if (result.company !== context.companyId) throw new Error('Рабочая область изменилась')
      return result
    },
    allows(id, data) {
      const result = v.safeParse(WorkspaceSchema, data)
      return result.success && result.output.tasks
        .some((item) => item.id === id)
    },
  }
}

// Mount a form only in the conversation whose action opened it, including nested task panels.
function taskDiscussions(): DiscussionExtension {
  const messageActions = shallowReactive<DiscussionExtension['messageActions'][number][]>([])
  const TaskForm = defineAsyncComponent(loadTaskForm)
  const passport = defineComponent({
    props: {
      subject: { type: Object as PropType<DiscussionSubject>, required: true },
      channelId: { type: String, required: true },
    },
    setup(props) {
      const session = useSessionStore()
      const { can } = useWorkspace({ view: 'people' })
      const command = shallowRef<ReturnType<typeof taskFromMessage>>()
      const form = shallowRef<InstanceType<typeof TaskForm>>()
      const show = ref(false)
      let trigger: HTMLElement | null = null
      const action = messageTaskAction(() => can('tasks.task.create'), async (source) => {
        if (command.value || source.channelId !== props.channelId) return
        trigger = document.activeElement instanceof HTMLElement ? document.activeElement : null
        command.value = taskFromMessage(source, session.contextHeaders)
        show.value = true
      })
      const entry = {
        ...action,
        allows: (source: DiscussionMessageRef) => source.subject === props.subject &&
          source.channelId === props.channelId && action.allows(source),
      }
      onMounted(() => messageActions.push(entry))
      onScopeDispose(() => {
        const index = messageActions.indexOf(entry)
        if (index >= 0) messageActions.splice(index, 1)
      })
      const close = () => { show.value = false }
      return () => command.value && h(FxSheet, {
        show: show.value, title: 'Создать задачу', width: 660, busy: form.value?.busy,
        onClose: close,
        onAfterLeave: () => {
          command.value = undefined
          if (trigger?.isConnected) trigger.focus({ preventScroll: true })
          trigger = null
        },
      }, () => h(TaskForm, {
        ref: form, projectId: command.value?.projectId ?? '', fromMessage: command.value,
        onClose: close, onCreated: close,
      }))
    },
  })
  return { messageActions, passport }
}

export default defineNuxtPlugin({
  name: 'workspace-extensions',
  setup({ vueApp }) {
    vueApp.provide('flexcrm:notification-center', defineAsyncComponent(() =>
      import('~/features/notifications').then((module) => module.loadNotificationCenter()),
    ))
    vueApp.provide(workspaceExtensions, {
      locateDrive: async node => (await drive()).locateDrive(node),
      DrivePicker: defineAsyncComponent(() => drive().then(m => m.DrivePicker)),
      calendarLaunch(payload: CalendarEventLaunch, trigger?: HTMLElement) {
        if (payload.source?.kind === 'task' && payload.mode !== 'create') {
          void usePanelStackStore().open({ kind: 'task', id: payload.source.id }, trigger)
          return
        }
        if (payload.source?.kind === 'project' && payload.mode !== 'create') {
          void usePanelStackStore().open({ kind: 'project', id: payload.source.id }, trigger)
          return
        }
        const query: Record<string, string> = {}
        if (payload.start) {
          const day = payload.start.slice(0, 10)
          if (/^\d{4}-\d{2}-\d{2}$/.test(day)) query.date = day
        }
        if (payload.tzid) query.tzid = payload.tzid
        if (payload.projectId) query.project = payload.projectId
        if (payload.source) {
          query.source = payload.source.kind
          query.sourceId = payload.source.id
        }
        if (payload.mode) query.mode = payload.mode
        void navigateTo({ path: '/work/calendar', query })
      },
      taskExtensions: documentPanels ? [{
        id: 'project-documents',
        slot: 'section',
        permission: 'files.objects.read',
        view: defineAsyncComponent(() => drive().then((m) => m.TaskProjectDocuments)),
      }] : [],
      panels: {
        task: {
          view: defineAsyncComponent(() => import('~/features/tasks').then((m) => m.loadTaskPanel())),
          access: workspaceAccess('task'),
        },
        project: {
          view: defineAsyncComponent(() => import('~/features/projects').then((m) => m.loadProjectPanel())),
          access: projectAccess,
        },
        ...(documentPanels ? {
          document: {
            view: defineAsyncComponent(() => drive().then((m) => m.DocumentPanel)),
            access: documentAccess,
          },
        } : {}),
      },
      discussions: taskDiscussions(),
      EmbeddedRail: defineAsyncComponent(() =>
        messenger().then((m) => m.MessengerScreen),
      ),
      Conversation: defineAsyncComponent(() =>
        messenger().then((m) => m.loadConversation()),
      ),
    })
  },
})
