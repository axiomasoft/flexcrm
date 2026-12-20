import { defineAsyncComponent, defineComponent, h, nextTick, ref, type PropType } from 'vue'
import FxButton from '~/components/ui/FxButton.vue'
import type { DiscussionExtension, DiscussionMessageRef, TaskExtension } from '~/core/contracts/extensions'
import type { Task } from '~/core/contracts/workspace'

export { default as CalendarScreen } from './CalendarScreen.vue'
export const loadEventEditor = () => import('./EventEditor.vue')
export const EventEditor = defineAsyncComponent(loadEventEditor)

const uuid = /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i

function validCalendarMessage(ref: DiscussionMessageRef): boolean {
  return uuid.test(ref.channelId) && uuid.test(ref.messageId) && uuid.test(ref.subject.id)
    && (ref.space === 'messenger'
      ? ref.subject.type === 'project' || (ref.subject.type === 'channel' && ref.subject.id === ref.channelId)
      : ref.space === 'entity_discussions' && ['task', 'tenant_company'].includes(ref.subject.type))
}

export function messageCalendarAction(
  canCreate: () => boolean,
  open: (ref: DiscussionMessageRef) => Promise<void>,
): DiscussionExtension['messageActions'][number] {
  const allows = (ref: DiscussionMessageRef) => canCreate() && validCalendarMessage(ref)
  return {
    id: 'calendar.event.create_from_message',
    label: 'Создать встречу',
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

export function taskCalendarAction(): TaskExtension {
  const EventEditorAsync = defineAsyncComponent(loadEventEditor)
  return {
    id: 'calendar-create-meeting',
    slot: 'action',
    permission: 'calendar.event.create',
    view: defineComponent({
      name: 'TaskCreateMeetingAction',
      props: {
        task: { type: Object as PropType<Readonly<Task>>, required: true },
      },
      setup(props) {
        const show = ref(false)
        let trigger: HTMLElement | null = null

        function openEditor(event: MouseEvent) {
          trigger = event.currentTarget instanceof HTMLElement ? event.currentTarget : null
          show.value = true
        }

        function close() {
          show.value = false
        }

        async function afterLeave() {
          await nextTick()
          if (trigger?.isConnected) trigger.focus({ preventScroll: true })
          trigger = null
        }

        return () => [
          h(FxButton, {
            size: 'small',
            secondary: true,
            'data-task-create-meeting': props.task.id,
            onClick: openEditor,
          }, () => 'Создать встречу'),
          h(EventEditorAsync, {
            show: show.value,
            mode: 'create',
            subjectRef: `tasks.task:${props.task.id}`,
            initialDraft: {
              title: props.task.title,
              subject_ref: `tasks.task:${props.task.id}`,
            },
            onClose: close,
            onAfterLeave: afterLeave,
          }),
        ]
      },
    }),
  }
}
