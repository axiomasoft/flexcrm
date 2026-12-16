import type { Component, InjectionKey } from 'vue'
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

export interface WorkspaceExtensions {
  taskExtensions: TaskExtension[]
  EmbeddedRail: Component
  Conversation: Component<ConversationProps>
  panelViews: Record<PanelDescriptor['kind'], Component<PanelProps>>
}

export const workspaceExtensions: InjectionKey<WorkspaceExtensions> = Symbol('workspaceExtensions')
