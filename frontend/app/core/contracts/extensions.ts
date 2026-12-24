import type { Component, InjectionKey } from 'vue'
import type { ApiContextHeaders } from '~/core/api/transport'
import type { PanelDescriptor, PanelProps } from './panel'
import type { Task, Thread } from './workspace'

export interface ConversationProps {
  kind: Thread['kind'] | 'channel'
  id: string
  embedded?: boolean
  title?: string
}

export type DiscussionSubject = Readonly<{ type: Exclude<ConversationProps['kind'], 'company'> | 'tenant_company'; id: string }>
export type DiscussionMessageRef = Readonly<{
  subject: DiscussionSubject
  space: 'entity_discussions' | 'messenger'
  channelId: string
  messageId: string
}>

export interface DiscussionExtension {
  messageActions: readonly {
    id: string
    label: string
    allows: (source: DiscussionMessageRef) => boolean
    run: (source: DiscussionMessageRef) => Promise<void>
  }[]
  passport?: Component<{ subject: DiscussionSubject; channelId: string }>
}

export interface TaskExtension {
  id: string
  slot: 'section' | 'action'
  permission: string
  view: Component<{ task: Readonly<Task> }>
}

export interface PanelAccess {
  key: (id: string) => readonly unknown[]
  read: (id: string, context: ApiContextHeaders, signal: AbortSignal) => Promise<unknown>
  allows: (id: string, data: unknown, parent?: { panel: PanelDescriptor; data: unknown }) => boolean
}

export type DriveChoice = { nodeId: string; revisionId: string; revisionKind: 'file' | 'document'; mode: 'live' | 'pin' }

export type CalendarLaunchSource =
  | { kind: 'calendar'; id: string; calendarId?: string | null; instanceKey?: string | null }
  | { kind: 'task'; id: string; projectId?: string | null }
  | { kind: 'project'; id: string }
  | { kind: 'deal'; id: string }
  | { kind: 'message'; id: string; channelId: string; space: DiscussionMessageRef['space']; subject?: DiscussionSubject }

export interface CalendarEventLaunch {
  start?: string
  end?: string
  tzid?: string
  allDay?: boolean
  projectId?: string | null
  title?: string
  source?: CalendarLaunchSource
  mode?: 'view' | 'create'
  eventId?: string | null
  defaultTab?: 'event' | 'reminder'
  expanded?: boolean
}

export interface WorkspaceExtensions {
  locateDrive: (node: string) => Promise<string>
  DrivePicker: Component<{ purpose: 'message_attachment' | 'task_result'; onSelect?: (choice: DriveChoice) => void; onClose?: () => void }>
  calendarLaunch?: (payload: CalendarEventLaunch, trigger?: HTMLElement) => void
  openEventEditor?: (payload: CalendarEventLaunch, trigger?: HTMLElement) => void
  EventEditor?: Component
  TaskForm?: Component
  TaskPanel?: Component
  StoreSettings?: Component
  taskExtensions: TaskExtension[]
  EmbeddedRail: Component
  Conversation: Component<ConversationProps>
  BoardView?: Component
  discussions: DiscussionExtension
  panels: Partial<Record<PanelDescriptor['kind'], { view: Component<PanelProps>; access: PanelAccess }>>
}

export const workspaceExtensions: InjectionKey<WorkspaceExtensions> = Symbol('workspaceExtensions')
