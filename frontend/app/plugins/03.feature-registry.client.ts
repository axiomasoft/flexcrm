import { defineNuxtPlugin, navigateTo } from '#app'
import { defineAsyncComponent, defineComponent, h, onMounted, onScopeDispose, ref, shallowReactive, shallowRef, type PropType } from 'vue'
import { useWorkspace } from '~/composables/useWorkspace'
import { useSessionStore } from '~/stores/session.store'
import * as v from 'valibot'
import { unavailable } from '~/core/api/apiHelpers'
import { ProjectSchema } from '~/core/contracts/project.schema'
import { getApiClient } from '~/core/api/clientSingleton'
import { workspaceExtensions, type CalendarEventLaunch, type DiscussionExtension, type DiscussionMessageRef, type DiscussionSubject, type PanelAccess } from '~/core/contracts/extensions'
import { WorkspaceSchema } from '~/core/contracts/workspace'

const drive = () => import('~/features/drive')
const messenger = () => import('~/features/messenger')
const inventory = () => import('~/features/inventory')
const commerce = () => import('~/features/commerce')
const tasks = () => import('~/features/tasks')
const calendar = () => import('~/features/calendar')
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
  const TaskForm = defineAsyncComponent(() => tasks().then((m) => m.loadTaskForm()))
  const EventEditor = defineAsyncComponent(() => calendar().then((m) => m.loadEventEditor()))
  const FxSheet = defineAsyncComponent(() => import('~/components/ui/FxSheet.vue'))
  const passport = defineComponent({
    props: {
      subject: { type: Object as PropType<DiscussionSubject>, required: true },
      channelId: { type: String, required: true },
    },
    setup(props) {
      const session = useSessionStore()
      const { can } = useWorkspace({ view: 'people' })
      const command = shallowRef<ReturnType<typeof import('~/features/tasks').taskFromMessage>>()
      const form = shallowRef<{ busy?: boolean }>()
      const show = ref(false)
      let trigger: HTMLElement | null = null

      const meetingSource = shallowRef<DiscussionMessageRef>()
      const showMeeting = ref(false)
      let meetingTrigger: HTMLElement | null = null
      let active = true
      const registered: DiscussionExtension['messageActions'][number][] = []

      onMounted(() => {
        void Promise.all([tasks(), calendar()]).then(([tasksMod, calendarMod]) => {
          if (!active) return
          const action = tasksMod.messageTaskAction(() => can('tasks.task.create'), async (source) => {
            if (command.value || source.channelId !== props.channelId) return
            trigger = document.activeElement instanceof HTMLElement ? document.activeElement : null
            command.value = tasksMod.taskFromMessage(source, session.contextHeaders)
            show.value = true
          })
          const entry = {
            ...action,
            allows: (source: DiscussionMessageRef) => source.subject === props.subject &&
              source.channelId === props.channelId && action.allows(source),
          }

          const meetingAction = calendarMod.messageCalendarAction(() => can('calendar.event.create'), async (source) => {
            if (meetingSource.value || source.channelId !== props.channelId) return
            meetingTrigger = document.activeElement instanceof HTMLElement ? document.activeElement : null
            meetingSource.value = source
            showMeeting.value = true
          })
          const meetingEntry = {
            ...meetingAction,
            allows: (source: DiscussionMessageRef) => source.subject === props.subject &&
              source.channelId === props.channelId && meetingAction.allows(source),
          }

          registered.push(entry, meetingEntry)
          messageActions.push(entry, meetingEntry)
        })
      })
      onScopeDispose(() => {
        active = false
        for (const item of registered) {
          const index = messageActions.indexOf(item)
          if (index >= 0) messageActions.splice(index, 1)
        }
      })
      const close = () => { show.value = false }
      const closeMeeting = () => { showMeeting.value = false }
      const subjectRefForMeeting = (src: DiscussionMessageRef) =>
        src.subject.type === 'task'
          ? `tasks.task:${src.subject.id}`
          : src.subject.type === 'project'
            ? `projects.project:${src.subject.id}`
            : `messenger.message:${src.messageId}`

      return () => [
        command.value && h(FxSheet, {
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
        })),
        meetingSource.value && h(EventEditor, {
          show: showMeeting.value,
          mode: 'create',
          subjectRef: subjectRefForMeeting(meetingSource.value),
          initialDraft: {
            subject_ref: subjectRefForMeeting(meetingSource.value),
          },
          onClose: closeMeeting,
          onAfterLeave: () => {
            meetingSource.value = undefined
            if (meetingTrigger?.isConnected) meetingTrigger.focus({ preventScroll: true })
            meetingTrigger = null
          },
        }),
      ]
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
    vueApp.provide('flexcrm:inventory', inventory)
    vueApp.provide('flexcrm:commerce', commerce)
    vueApp.provide(workspaceExtensions, {
      locateDrive: async node => (await drive()).locateDrive(node),
      DrivePicker: defineAsyncComponent(() => drive().then(m => m.DrivePicker)),
      calendarLaunch(payload: CalendarEventLaunch, trigger?: HTMLElement) {
        if (payload.source?.kind === 'task' && payload.mode !== 'create') {
          const id = payload.source.id
          void import('~/stores/panelStack.store').then(({ usePanelStackStore }) =>
            usePanelStackStore().open({ kind: 'task', id }, trigger),
          )
          return
        }
        if (payload.source?.kind === 'project' && payload.mode !== 'create') {
          const id = payload.source.id
          void import('~/stores/panelStack.store').then(({ usePanelStackStore }) =>
            usePanelStackStore().open({ kind: 'project', id }, trigger),
          )
          return
        }
        if (payload.source?.kind === 'deal' && payload.mode !== 'create') {
          const id = payload.source.id
          void import('~/stores/panelStack.store').then(({ usePanelStackStore }) =>
            usePanelStackStore().open({ kind: 'deal', id }, trigger),
          )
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
      openEventEditor(payload: CalendarEventLaunch) {
        const query: Record<string, string> = { mode: payload.mode ?? 'create' }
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
        if (payload.eventId) query.eventId = payload.eventId
        void navigateTo({ path: '/work/calendar', query })
      },
      taskExtensions: [
        ...(documentPanels ? [{
          id: 'project-documents',
          slot: 'section' as const,
          permission: 'files.objects.read',
          view: defineAsyncComponent(() => drive().then((m) => m.TaskProjectDocuments)),
        }] : []),
        {
          id: 'calendar-create-meeting',
          slot: 'action' as const,
          permission: 'calendar.event.create',
          view: defineAsyncComponent(() => calendar().then((m) => m.taskCalendarAction().view)),
        },
      ],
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
      BoardView: defineAsyncComponent(() =>
        import('~/features/boards').then((m) => m.loadBoardView()),
      ),
      EventEditor: defineAsyncComponent(() =>
        import('~/features/calendar').then((m) => m.loadEventEditor()),
      ),
      TaskForm: defineAsyncComponent(() =>
        import('~/features/tasks').then((m) => m.loadTaskForm()),
      ),
      TaskPanel: defineAsyncComponent(() =>
        import('~/features/tasks').then((m) => m.loadTaskPanel()),
      ),
      StoreSettings: defineAsyncComponent(() =>
        commerce().then((m) => m.StoreSettings),
      ),
    })
  },
})
