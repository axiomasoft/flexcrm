import { defineNuxtPlugin } from '#app'
import { defineAsyncComponent } from 'vue'
import * as v from 'valibot'
import { ProjectSchema, unavailable } from '~/core/api/cellTransport'
import { getApiClient } from '~/core/api/clientSingleton'
import { workspaceExtensions, type PanelAccess } from '~/core/contracts/extensions'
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

export default defineNuxtPlugin({
  name: 'workspace-extensions',
  setup({ vueApp }) {
    vueApp.provide(workspaceExtensions, {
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
      discussions: { messageActions: [] },
      EmbeddedRail: defineAsyncComponent(() =>
        messenger().then((m) => m.MessengerScreen),
      ),
      Conversation: defineAsyncComponent(() =>
        messenger().then((m) => m.loadConversation()),
      ),
    })
  },
})
