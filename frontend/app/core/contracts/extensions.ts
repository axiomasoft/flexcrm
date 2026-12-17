import type { Component, InjectionKey } from 'vue'
import type { ApiContextHeaders } from '~/core/api/transport'
import type { PanelDescriptor, PanelProps } from './panel'
import type { Task, Thread } from './workspace'

export interface ConversationProps {
  kind: Thread['kind']
  id: string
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

export interface WorkspaceExtensions {
  taskExtensions: TaskExtension[]
  EmbeddedRail: Component
  Conversation: Component<ConversationProps>
  panels: Partial<Record<PanelDescriptor['kind'], { view: Component<PanelProps>; access: PanelAccess }>>
}

export const workspaceExtensions: InjectionKey<WorkspaceExtensions> = Symbol('workspaceExtensions')
