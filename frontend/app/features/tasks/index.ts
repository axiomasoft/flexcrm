import { defineAsyncComponent } from 'vue'
import type { DiscussionExtension, DiscussionMessageRef } from '~/core/contracts/extensions'
import type { ApiContextHeaders } from '~/core/api/transport'

export const TaskBoard = defineAsyncComponent(() => import('./TaskBoard.vue'))
export const loadTaskPanel = () => import('./TaskPanel.vue')
export const loadTaskForm = () => import('./TaskForm.vue')

const uuid = /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/

function validMessage(ref: DiscussionMessageRef) {
  return uuid.test(ref.channelId) && uuid.test(ref.messageId) && uuid.test(ref.subject.id)
    && (ref.space === 'messenger'
      ? ref.subject.type === 'project' || (ref.subject.type === 'channel' && ref.subject.id === ref.channelId)
      : ref.space === 'entity_discussions' && ['task', 'tenant_company'].includes(ref.subject.type))
}

export function messageTaskAction(
  canCreate: () => boolean,
  open: (ref: DiscussionMessageRef) => Promise<void>,
): DiscussionExtension['messageActions'][number] {
  const allows = (ref: DiscussionMessageRef) => canCreate() && validMessage(ref)
  return {
    id: 'tasks.task.create_from_source',
    label: 'Создать задачу',
    allows,
    async run(ref) {
      if (!allows(ref)) return
      await open({
        subject: { type: ref.subject.type, id: ref.subject.id },
        space: ref.space,
        channelId: ref.channelId,
        messageId: ref.messageId,
      })
    },
  }
}

interface TaskFromMessageFields {
  title: string
  assignee_id: string
  project_id: string | null
  due_at: number | null
  requires_acceptance: boolean
}

// One instance per open form. Only an unchanged submission in the original context can retry its key.
export function taskFromMessage(ref: DiscussionMessageRef, context: ApiContextHeaders) {
  const { companyId, activeRoleId } = context
  if (!companyId || !activeRoleId || !validMessage(ref)) throw new Error('Сообщение недоступно')
  const source = { kind: 'message' as const, space: ref.space, channelId: ref.channelId, messageId: ref.messageId }
  const projectId = ref.subject.type === 'project' ? ref.subject.id : null
  let pending: { request: string; key: string } | undefined
  return {
    projectId,
    source: Object.freeze({ ...source }),
    submit(form: TaskFromMessageFields, current: ApiContextHeaders) {
      if (current.companyId !== companyId || current.activeRoleId !== activeRoleId
        || context.signal?.aborted || current.signal?.aborted) throw new Error('Рабочая область изменилась')
      const body = {
        source: { ...source },
        title: form.title.trim(),
        assigneeId: form.assignee_id,
        projectId: form.project_id || null,
        dueAt: form.due_at === null ? null : new Date(form.due_at).toISOString(),
        requiresAcceptance: form.requires_acceptance,
      }
      const request = JSON.stringify(body)
      if (pending && pending.request !== request)
        throw new Error('Сначала повторите отправку исходной задачи, чтобы уточнить результат')
      pending ??= { request, key: crypto.randomUUID() }
      return { body, context: { ...current, idempotencyKey: pending.key } }
    },
    // Call only after a definitive response. Transport failure leaves the key available for replay.
    settled() {
      pending = undefined
    },
  }
}
