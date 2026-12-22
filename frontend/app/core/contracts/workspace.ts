import * as v from 'valibot'

// Mirrors the local-only OfficeRuntime action list in apps/crm/routes/api_org.php.
export const WorkspaceActionSchema = v.picklist([
  '', 'view', 'threads', 'thread', 'drive', 'download', 'document-session', 'document-info',
  'document-comments', 'send', 'folder', 'document', 'document-rename', 'document-comment',
  'document-reply', 'document-resolve', 'document-ai', 'upload', 'project', 'member', 'employee',
  'assignment', 'department', 'department-member', 'task', 'transition',
])

const str = v.string(),
  nullable = v.nullable(str)
const named = { id: str, name: str }
export const TaskSchema = v.object({
  id: str,
  title: str,
  description: v.optional(nullable, null),
  project_id: nullable,
  author_id: str,
  assignee_id: str,
  status: str,
  priority: v.number(),
  version: v.number(),
  requires_acceptance: v.boolean(),
  due_at: nullable,
  created_at: str,
  updated_at: nullable,
})
export type Task = v.InferOutput<typeof TaskSchema>
const rights = {
  all_projects: v.boolean(),
  chat_write: v.boolean(),
  disk_write: v.boolean(),
  task_submit: v.boolean(),
}
export type WorkspaceView =
  | { view: 'people' | 'drive' | 'team' | 'options' }
  | { view: 'task' | 'project'; id: string }
  | { view: 'projects'; page: number; q: string }
  | {
      view: 'tasks'
      page: number
      q: string
      project?: string
      status: string
      role: string
      sort?: string
    }

const count = v.pipe(v.number(), v.integer(), v.minValue(0))
export const WorkspaceSchema = v.object({
  total: v.optional(count),
  size: v.optional(v.pipe(count, v.minValue(1))),
  counts: v.optional(v.object({ open: count, all: count, late: count, done: count })),
  actor: str,
  company: str,
  ...rights,
  permissions: v.array(str),
  users: v.array(v.object(named)),
  projects: v.array(
    v.object({
      id: str,
      title: str,
      task_count: v.optional(count),
      member_count: v.optional(count),
      drive_id: nullable,
      owner_user_id: str,
      members: v.array(str),
    }),
  ),
  tasks: v.array(TaskSchema),
  departments: v.array(v.object({ ...named, parent_id: nullable, members: v.array(str) })),
  roles: v.array(v.object({ ...named, code: str })),
  assignments: v.array(
    v.object({
      ...named,
      code: str,
      user_id: str,
      role_id: str,
      is_default: v.boolean(),
      ...rights,
    }),
  ),
})
export type Workspace = v.InferOutput<typeof WorkspaceSchema>
export const ThreadsSchema = v.object({
  threads: v.array(
    v.object({
      id: str,
      kind: v.picklist(['company', 'project', 'task']),
      title: str,
      preview: nullable,
      at: nullable,
    }),
  ),
})
export type Thread = v.InferOutput<typeof ThreadsSchema>['threads'][number]
export const MessagesSchema = v.object({
  before: v.nullable(v.number()),
  messages: v.array(
    v.object({
      id: str,
      sender_id: str,
      sender_type: str,
      body: str,
      created_at: str,
      position: v.number(),
    }),
  ),
})
export const DriveSchema = v.object({
  id: str,
  path: v.array(v.object(named)),
  items: v.array(
    v.object({
      ...named,
      kind: v.picklist(['folder', 'file', 'document']),
      sequence: v.number(),
      at: str,
      size: v.number(),
      project: nullable,
    }),
  ),
})
export const FileSchema = v.object({ name: str, data: str })
export const CreatedSchema = v.object({ id: str })
