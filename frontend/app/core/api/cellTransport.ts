import * as v from 'valibot'
import { SwitchRoleResponseSchema } from '~/core/contracts/auth.contracts'
import { ApiError } from '~/core/contracts/problem.contracts'
import { ShellBootstrapSchema } from '~/core/contracts/shell.contracts'
import type { ApiContextHeaders } from './transport'

const uuid = v.pipe(v.string(), v.regex(/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/))
const epoch = v.pipe(v.number(), v.safeInteger(), v.minValue(1))
const cursor = v.pipe(v.string(), v.regex(/^[A-Za-z0-9_-]{1,4096}$/))
const limit = v.pipe(v.number(), v.integer(), v.minValue(1), v.maxValue(100))
const search = v.pipe(v.string(), v.maxLength(200))
const etag = v.pipe(v.string(), v.regex(/^"v[0-9]+-[0-9a-f]{8}"$/))
const previewRef = v.pipe(v.string(), v.regex(/^[a-f0-9]{64}$/))
const departmentPermission = v.picklist(['org.department.edit', 'org.department.create', 'org.department.delete'])
const memberRole = v.picklist(['member', 'head', 'deputy'])
const department = {
  id: v.optional(uuid), company_id: v.optional(uuid), name: v.optional(v.string()), parent_id: v.optional(v.nullable(uuid)),
  path_ltree: v.optional(v.string()), code: v.optional(v.nullable(v.string())), head_user_id: v.optional(v.nullable(uuid)),
  sort_order: v.optional(v.number()), version: v.optional(epoch),
} as const
const departmentDetail = v.strictObject({ ...department, etag })
const departmentNode = v.strictObject({ ...department, hasChildren: v.optional(v.boolean()) })
const personName = { id: v.optional(uuid), full_name: v.optional(v.string()) }
const user = v.strictObject({
  ...personName, currentVersion: v.optional(epoch), status: v.optional(v.string()), member_role: v.optional(memberRole),
  is_primary: v.optional(v.boolean()),
})
const page = <S extends v.GenericSchema>(item: S) => v.strictObject({
  data: v.array(item),
  permissions: v.optional(v.array(departmentPermission)),
  meta: v.strictObject({
    next_cursor: v.nullable(cursor), prev_cursor: v.nullable(cursor), has_more: v.boolean(), limit,
  }),
})
const paging = { q: v.optional(search), cursor: v.optional(cursor), limit: v.optional(limit) }
const departmentPath = (id: string) => `/api/v1/org/departments/${id}` as const
const previewInput = v.variant('change', [
  v.strictObject({
    change: v.literal('move'), departmentId: uuid, parentId: v.optional(v.nullable(uuid)), expectedVersion: epoch,
    headId: v.optional(v.nullable(uuid)),
  }),
  v.strictObject({
    change: v.literal('close'), departmentId: uuid, expectedVersion: epoch, parentId: v.optional(v.nullable(uuid)),
    headId: v.optional(v.nullable(uuid)),
  }),
  v.strictObject({
    change: v.literal('reassign'), departmentId: uuid, expectedVersion: epoch, userId: uuid,
    targetDepartmentId: uuid, memberRole: v.optional(memberRole), isPrimary: v.optional(v.boolean()),
  }),
])
const natural = v.pipe(v.number(), v.safeInteger(), v.minValue(0))
const impact = v.strictObject({
  departmentCount: v.optional(natural), memberCount: v.optional(natural),
  affectedProjectCount: v.optional(natural), affectedProjectIds: v.optional(v.array(uuid)),
  unassignedTaskCount: v.optional(natural), lostPermissions: v.optional(v.array(v.literal('projects.project.view'))),
})
const previewResponse = v.strictObject({ previewRef, expectedOrgEpoch: epoch, impact })
const confirmation = { previewRef, expectedOrgEpoch: epoch }
const updateFields = {
  parent_id: v.optional(v.nullable(uuid)), head_user_id: v.optional(v.nullable(uuid)),
  name: v.optional(v.pipe(v.string(), v.nonEmpty(), v.maxLength(200))),
}
const memberResponse = v.strictObject({
  company_id: v.optional(uuid), department_id: v.optional(uuid), user_id: v.optional(uuid),
  member_role: v.optional(memberRole), is_primary: v.optional(v.boolean()),
})

const invitations = '/api/v1/org/invitations'
const invitationState = v.picklist(['pending', 'accepted', 'expired', 'revoked'])
const invitationReceipt = {
  id: v.optional(uuid), company_id: v.optional(uuid), status: v.optional(invitationState),
  expires_at: v.optional(v.string()), delivery_status: v.optional(v.picklist(['unconfirmed', 'failed', 'sent'])),
}
const invitation = v.strictObject({
  ...invitationReceipt, etag: v.optional(etag), delivery_email: v.optional(v.string()), target_role_id: v.optional(uuid),
  department_id: v.optional(v.nullable(uuid)), accepted_by_identity_id: v.optional(v.nullable(uuid)),
})
const assignmentTag = v.pipe(v.string(), v.regex(/^"assignment-[0-9a-f]{64}"$/))
const assignmentPath = '/api/v1/access/assignments'
const change = v.picklist(['grant', 'revoke'])
const permission = v.pipe(v.string(), v.regex(/^[a-z][a-z0-9_]*(\.[a-z0-9_]+){1,4}$/))
const readIds = { id: v.optional(uuid), company_id: v.optional(v.nullable(uuid)) }
const role = v.strictObject({
  ...readIds, code: v.optional(v.string()), name: v.optional(v.string()), description: v.optional(v.nullable(v.string())),
  is_system: v.optional(v.boolean()), is_archived: v.optional(v.boolean()), cloned_from_role_id: v.optional(v.nullable(uuid)),
  role_revision: v.optional(epoch), scope_ceiling: v.optional(v.string()), hierarchy_rank: v.optional(natural),
})
const assignment = v.strictObject({
  ...readIds, principal_type: v.optional(v.string()), principal_id: v.optional(uuid), role_id: v.optional(uuid),
  department_id: v.optional(v.nullable(uuid)), is_default: v.optional(v.boolean()), expires_at: v.optional(v.nullable(v.string())),
})
const reason = v.nullable(v.picklist(['tariff_feature_disabled', 'active_role_mismatch', 'rbac_denied', 'fls_denied', 'acl_denied', 'rls_denied']))
const decision = v.strictObject({
  allowed: v.boolean(), deny_reason: reason, scope: v.optional(v.string()), origin: v.optional(v.string()),
  granted_by_principal_id: v.optional(v.nullable(uuid)), expires_at: v.optional(v.nullable(v.string())),
  trace: v.array(v.strictObject({
    stage: v.picklist(['Tariff', 'ActiveRole', 'RBAC', 'FLS', 'ACL', 'RLS']),
    status: v.picklist(['passed', 'denied', 'skipped']), deny_reason: reason,
  })),
})

type Method = 'GET' | 'POST' | 'PATCH' | 'DELETE'
type OwnerPath = `/api/v1/${string}`
type RequestParameters = { path: OwnerPath; body?: unknown }
function query(path: OwnerPath, fields: Record<string, string | number | undefined>): OwnerPath {
  const values = new URLSearchParams()
  for (const [key, value] of Object.entries(fields)) {
    if (value !== undefined) values.set(key, String(value))
  }
  return values.size ? `${path}?${values}` : path
}

function operation<I extends v.GenericSchema, O extends v.GenericSchema, M extends Method, P extends 'ifMatch' | undefined = undefined>(
  method: M,
  input: I,
  response: O,
  prepare: (input: v.InferOutput<I>) => RequestParameters,
  options?: { precondition?: P; writeEtag?: true },
) {
  return { cell: 'crm', method, input, response, prepare, ...options } as const
}

const projectsPath = '/api/v1/tasks/projects'
const projectVisibility = v.picklist(['private', 'internal_company', 'public_portal'])
const projectState = v.picklist(['provisioning', 'degraded', 'ready'])
const projectRole = v.picklist(['project_member', 'project_moderator', 'external_guest'])
const projectMember = v.strictObject({ userId: uuid, role: projectRole })
const projectSwitches = v.strictObject({
  tasks: v.boolean(), drive: v.boolean(), chat: v.boolean(), feed: v.boolean(), notifications: v.optional(v.boolean()),
})
const projectDetails = {
  goal: v.nullish(v.string()), description: v.nullish(v.string()), tags: v.optional(v.array(v.string())),
  startsOn: v.nullish(v.string()), endsOn: v.nullish(v.string()), guestScope: v.optional(v.literal('assigned_or_followed_only')),
}
const resourceId = v.pipe(v.string(), v.uuid())
export const ProjectSchema = v.strictObject({
  id: uuid, company_id: uuid, code: v.optional(v.string()), name: v.optional(v.string()), ...projectDetails,
  department_id: v.nullish(uuid), group_id: v.nullish(uuid), default_task_type_id: v.nullish(uuid),
  auto_schedule_dag: v.optional(v.boolean()), owner_id: v.optional(uuid), switches: v.optional(projectSwitches),
  status: v.optional(v.picklist(['active', 'archived'])), visibility: v.optional(projectVisibility),
  version: v.optional(epoch), acl_epoch: v.optional(epoch), provisioning_state: v.optional(projectState),
  operation_id: v.nullish(uuid), fence_pending: v.optional(v.boolean()),
  resources: v.optional(v.strictObject({ drive: projectState, chat: projectState, feed: projectState })),
  capabilities: v.optional(v.array(v.picklist(['tasks', 'chat', 'files', 'feed', 'calendar', 'manage', 'members', 'join']))),
  drive_id: v.optional(resourceId), chat_space_id: v.optional(resourceId), feed_group_id: v.optional(uuid),
  memberRefs: v.optional(v.array(v.strictObject({ userId: uuid, role: v.union([projectRole, v.literal('project_owner')]) }))),
})
const projectCreate = v.strictObject({
  ...projectDetails, code: v.pipe(v.string(), v.regex(/^[A-Z0-9][A-Z0-9_-]{1,15}$/)),
  name: v.pipe(v.string(), v.nonEmpty(), v.maxLength(160)), visibility: projectVisibility,
  ownerId: v.optional(uuid), memberRefs: v.array(projectMember), switches: projectSwitches,
})
export type ProjectCreate = v.InferInput<typeof projectCreate>

const messageId = v.pipe(v.string(), v.uuid(), v.regex(/^[0-9a-f-]+$/))
const messageOrigin = {
  kind: v.literal('message'), space: v.picklist(['messenger', 'entity_discussions']),
  channelId: messageId, messageId,
}
// Messenger EntityReference::TYPES plus the tenant's general discussion.
const discussionSubjectType = v.picklist([
  'task', 'deal', 'request', 'lead', 'company', 'contact', 'document', 'post', 'ticket', 'vertical_record',
  'tenant_company',
])
const taskSource = v.variant('state', [
  v.strictObject({ state: v.literal('unavailable') }),
  v.strictObject({
    state: v.literal('available'),
    source: v.variant('space', [
      v.strictObject({ ...messageOrigin, space: v.literal('messenger') }),
      v.strictObject({
        ...messageOrigin, space: v.literal('entity_discussions'),
        subject: v.strictObject({ type: discussionSubjectType, id: messageId }),
      }),
    ]),
  }),
])
const taskFromSource = v.strictObject({
  source: v.strictObject(messageOrigin),
  title: v.pipe(v.string(), v.maxLength(255), v.regex(/\S/), v.regex(/^[^\x00-\x1f\x7f]+$/)),
  assigneeId: messageId, requiresAcceptance: v.boolean(),
  projectId: v.optional(v.nullable(messageId)), dueAt: v.optional(v.nullable(v.pipe(v.string(), v.isoTimestamp()))),
})
const createdFromSource = v.strictObject({
  id: messageId, version: epoch,
  origin: v.strictObject({ kind: messageOrigin.kind, space: messageOrigin.space }),
})

const taskAction = v.picklist(['start', 'pause', 'resume', 'submit', 'accept', 'reject', 'complete', 'cancel'])
type TaskAction = v.InferOutput<typeof taskAction>
const taskVersion = { id: messageId, version: epoch }
const attemptNo = v.pipe(epoch, v.maxValue(2147483647))
const reviewState = v.picklist(['pending', 'accepted', 'returned', 'cancelled'])
const nonBlank = (bytes: number) => v.pipe(v.string(), v.regex(/\S/u), v.check((s) =>
  !s.includes('\0') && new TextEncoder().encode(s).length <= bytes))
const resultUrl = v.pipe(nonBlank(2048), v.url(), v.check((value) => {
  if (!value.startsWith('https://') || /[\s\\\p{Cc}]/u.test(value)) return false
  const url = new URL(value)
  return !!url.hostname && !url.username && !url.password && url.port !== '0'
}))
export function isTaskResultUrl(value: string) {
  return v.is(resultUrl, value)
}
const pin = { nodeId: messageId, revisionId: messageId }
const fileSet = <S extends v.GenericSchema<{ nodeId: string; revisionId: string }>>(schema: S) =>
  v.pipe(v.array(schema), v.minLength(1), v.maxLength(10), v.check(items =>
    new Set(items.map(item => item.nodeId + '/' + item.revisionId)).size === items.length))
const submittedResult = v.union([
  v.strictObject({ files: fileSet(v.strictObject(pin)) }),
  v.strictObject({ text: nonBlank(16384) }),
  v.strictObject({ url: resultUrl }),
])
const resultCursor = v.pipe(v.string(), v.nonEmpty(), v.maxLength(2048))
const scheduleDependencyType = v.picklist(['FS', 'SS', 'FF', 'SF'])
const scheduleTaskRow = v.object({
  author_id: v.optional(v.nullable(messageId)),
  assignee_id: v.optional(v.nullable(messageId)),
  id: messageId,
  title: v.string(),
  status: v.string(),
  planned_start_at: v.nullable(v.string()),
  estimated_seconds: v.nullable(natural),
  due_at: v.nullable(v.string()),
  version: epoch,
  has_hidden_predecessor: v.optional(v.boolean(), false),
  recurrence_rule_id: v.optional(v.nullable(v.string())),
  occurrence_key: v.optional(v.nullable(v.string())),
  recurrence_detached: v.optional(v.boolean()),
})
const scheduleDependency = v.object({
  id: messageId,
  project_id: v.optional(v.nullable(v.string())),
  predecessor_task_id: messageId,
  successor_task_id: messageId,
  dependency_type: scheduleDependencyType,
  lag_minutes: v.pipe(v.number(), v.safeInteger()),
})
const scheduleImpact = v.object({
  task_id: messageId,
  previous_planned_start_at: v.optional(v.nullable(v.string())),
  planned_start_at: v.string(),
  planned_end_at: v.string(),
  previous_estimated_seconds: v.optional(v.nullable(natural)),
  estimated_seconds: natural,
  due_at: v.nullable(v.string()),
  version: epoch,
})
const scheduleWindowInput = v.strictObject({
  projectId: v.optional(v.nullable(messageId)),
  from: v.pipe(v.string(), v.nonEmpty()),
  until: v.pipe(v.string(), v.nonEmpty()),
  q: v.optional(search),
  status: v.optional(v.string()),
  cursor: v.optional(v.string()),
  limit: v.optional(v.pipe(v.number(), v.integer(), v.minValue(1), v.maxValue(50))),
})
const schedulePreviewInput = v.strictObject({
  taskId: messageId,
  change: v.strictObject({
    plannedStartAt: v.pipe(v.string(), v.nonEmpty()),
    estimatedSeconds: natural,
  }),
  zone: v.pipe(v.string(), v.nonEmpty(), v.maxLength(64)),
})
const scheduleApplyInput = v.strictObject({
  id: messageId,
  planToken: v.pipe(v.string(), v.nonEmpty()),
  expectedVersions: v.record(v.string(), epoch),
})
const historyPage = v.strictObject({
  items: v.array(v.strictObject({
    attemptNo, reviewState, version: epoch, submittedAt: v.optional(v.string()),
    decidedAt: v.optional(v.nullable(v.string())), reason: v.optional(v.nullable(v.string())),
    result: v.optional(v.union([submittedResult, v.strictObject({
      files: fileSet(v.strictObject({ ...pin, revisionKind: v.picklist(['file', 'document']) })),
    }), v.strictObject({})])),
  })),
  nextCursor: v.nullable(resultCursor),
})
// Read only the fields used by this panel. The remaining task fields depend on the caller's grants.
const taskDetail = v.object({
  ...taskVersion,
  actions: v.optional(v.array(v.union([taskAction, v.picklist(['timer_start', 'timer_stop'])])), []),
  resultFormats: v.optional(v.array(v.picklist(['text', 'url', 'files']))),
  attemptsSummary: v.optional(v.strictObject({ count: v.optional(natural) })),
  checklistCount: v.optional(natural), coassigneeCount: v.optional(natural),
  watcherCount: v.optional(natural), dependencyCount: v.optional(natural),
  activeTimer: v.optional(v.nullable(v.strictObject({ task_id: messageId, started_at: v.string() }))),
})
const targetStatus = {
  start: 'in_progress', pause: 'waiting', resume: 'in_progress', submit: 'review',
  accept: 'done', reject: 'in_progress', complete: 'done', cancel: 'cancelled',
} as const satisfies Record<TaskAction, string>
const decisionState: Partial<Record<TaskAction, v.InferOutput<typeof reviewState>>> = {
  submit: 'pending', accept: 'accepted', reject: 'returned', cancel: 'cancelled',
}
const transitionReceipt = v.strictObject({ data: v.strictObject({
  ...taskVersion, status: v.picklist(['in_progress', 'waiting', 'review', 'done', 'cancelled']),
  attemptNo: v.optional(attemptNo), reviewState: v.optional(reviewState),
}) })
const versionOnly = v.strictObject(taskVersion)
function taskCommand<S extends v.GenericSchema<{ id: string }>>(action: TaskAction, schema: S) {
  return operation('POST', schema, transitionReceipt, ({ id, ...body }) =>
    ({ path: `/api/v1/tasks/${id}/${action}`, body }))
}

// Only registered CRM owner operations can select a browser path or a request shape.
const operations = {
  'tasks.task.get': operation('GET', v.strictObject({ id: messageId }), v.strictObject({ data: taskDetail }),
    ({ id }) => ({ path: `/api/v1/tasks/tasks/${id}` })),
  'tasks.task.update': operation('PATCH', v.strictObject({
    ...taskVersion, due_at: v.nullable(v.pipe(v.string(), v.isoTimestamp())),
  }), v.strictObject({ data: v.object(taskVersion) }),
  ({ id, ...body }) => ({ path: `/api/v1/tasks/tasks/${id}`, body })),
  'tasks.task.result_attempts': operation('GET', v.strictObject({ id: messageId, cursor: v.optional(resultCursor) }),
    historyPage, ({ id, cursor }) => ({ path: query(`/api/v1/tasks/${id}/result-attempts`, { cursor }) })),
  'tasks.task.start': taskCommand('start', versionOnly),
  'tasks.task.pause': taskCommand('pause', versionOnly),
  'tasks.task.resume': taskCommand('resume', versionOnly),
  'tasks.task.complete': taskCommand('complete', versionOnly),
  'tasks.task.submit': taskCommand('submit', v.strictObject({ ...taskVersion, result: submittedResult })),
  'tasks.task.accept': taskCommand('accept', v.strictObject({ ...taskVersion, attemptNo: v.optional(attemptNo) })),
  'tasks.task.reject': taskCommand('reject', v.strictObject({
    ...taskVersion, attemptNo: v.optional(attemptNo), rejectReason: v.pipe(nonBlank(4096), v.maxLength(2000)),
  })),
  'tasks.task.cancel': taskCommand('cancel', v.union([
    versionOnly, v.strictObject({ ...taskVersion, attemptNo, confirmCancelPending: v.literal(true) }),
  ])),
  'tasks.timer.start': operation('POST', v.strictObject({ id: messageId }),
    v.strictObject({ data: v.strictObject({ id: messageId, task_id: messageId, started_at: v.string() }) }),
    ({ id }) => ({ path: `/api/v1/tasks/${id}/timers/start`, body: { autoStopPrevious: false } })),
  'tasks.timer.stop': operation('POST', v.strictObject({ id: messageId }),
    v.strictObject({ data: v.strictObject({ id: messageId, duration_seconds: natural, stopped_at: v.string() }) }),
    ({ id }) => ({ path: `/api/v1/tasks/${id}/timers/stop`, body: {} })),
  'tasks.task.create_from_source': operation('POST', taskFromSource, createdFromSource,
    (body) => ({ path: '/api/v1/tasks/tasks/from-source', body })),
  'tasks.task.read_source': operation('GET', v.strictObject({ id: messageId }), taskSource,
    ({ id }) => ({ path: `/api/v1/tasks/tasks/${id}/source` })),
  'tasks.schedule.read_window': operation('GET', scheduleWindowInput,
    v.strictObject({
      data: v.strictObject({
        items: v.array(scheduleTaskRow),
        dependencies: v.array(scheduleDependency),
        next_cursor: v.nullable(v.string()),
      }),
    }),
    (params) => ({
      path: query('/api/v1/tasks/schedule-window', {
        projectId: params.projectId ?? undefined,
        from: params.from,
        until: params.until,
        q: params.q,
        status: params.status,
        cursor: params.cursor,
        limit: params.limit,
      }),
    })),
  'tasks.schedule.preview': operation('POST', schedulePreviewInput,
    v.strictObject({
      data: v.strictObject({
        impacts: v.array(scheduleImpact),
        planToken: v.string(),
        versions: v.record(v.string(), epoch),
        zone: v.optional(v.string()),
      }),
    }),
    (body) => ({ path: '/api/v1/tasks/schedule/preview', body })),
  'tasks.schedule.apply': operation('POST', scheduleApplyInput,
    v.strictObject({
      data: v.strictObject({
        updated: v.array(scheduleImpact),
      }),
    }),
    ({ id, ...body }) => ({ path: `/api/v1/tasks/${id}/schedule/apply`, body })),
  'projects.project.list': operation('GET', v.strictObject({ after: v.optional(uuid) }),
    v.strictObject({ data: v.array(ProjectSchema) }), (params) => ({ path: query(projectsPath, params) })),
  'projects.project.get': operation('GET', v.strictObject({ id: uuid }), v.strictObject({ data: ProjectSchema }),
    ({ id }) => ({ path: (projectsPath + '/' + id) as OwnerPath })),
  'projects.project.create': operation('POST', projectCreate, v.strictObject({
    data: v.strictObject({ id: uuid, version: epoch, operation_id: uuid, provisioning_state: projectState }),
  }), (body) => ({ path: projectsPath, body })),
  'projects.project.update': operation('PATCH', v.strictObject({
    id: uuid, expectedVersion: epoch, status: v.optional(v.literal('archived')),
    visibility: v.optional(projectVisibility), retryOperationId: v.optional(uuid),
  }), v.strictObject({}), ({ id, ...body }) => ({ path: (projectsPath + '/' + id) as OwnerPath, body })),
  'projects.project.change_membership': operation('POST', v.strictObject({
    id: uuid, userId: uuid, role: projectRole, action: v.picklist(['join', 'add', 'remove', 'upsert']), expectedVersion: epoch,
  }), v.strictObject({ data: v.strictObject({
    user_id: uuid, role: projectRole, action: v.string(), version: epoch, acl_epoch: epoch,
  }) }), ({ id, ...body }) => ({ path: (projectsPath + '/' + id + '/members') as OwnerPath, body })),
  'org.ui.bootstrap': operation('GET', v.undefined(), ShellBootstrapSchema, () => ({ path: '/api/v1/ui/bootstrap' })),
  'access.switch_role': operation('POST', v.strictObject({
    company_id: v.pipe(v.string(), v.nonEmpty()),
    role_id: v.pipe(v.string(), v.nonEmpty()),
  }), SwitchRoleResponseSchema, (body) => ({ path: '/api/v1/auth/switch-role', body })),
  'access.effective_permissions': operation('GET', v.undefined(), v.strictObject({
    permissions: v.record(permission, v.strictObject({ data_scope: v.string(), field_policy: v.record(v.string(), v.unknown()) })),
    ui_capabilities_hash: previewRef,
  }), () => ({ path: '/api/v1/access/effective-permissions' })),
  'access.roles.index': operation('GET', v.undefined(), v.strictObject({ data: v.array(role) }),
    () => ({ path: '/api/v1/access/roles' })),
  'access.assignments.index': operation('GET', v.strictObject({ cursor: v.optional(uuid), limit: v.optional(limit) }),
    v.strictObject({ data: v.array(assignment), next_cursor: v.nullable(uuid) }),
    (params) => ({ path: query(assignmentPath, params) })),
  'access.explain': operation('GET', v.strictObject({
    capability: permission, resource_type: v.picklist(['org_user', 'org_department', 'org_company', 'crm_deal', 'tsk_task']),
    resource_id: uuid, subject_id: uuid, role_id: uuid,
    field: v.optional(v.pipe(v.string(), v.maxLength(255), v.regex(/^[a-zA-Z_][a-zA-Z0-9_]*(\.[a-zA-Z_][a-zA-Z0-9_]*)*$/))),
  }), decision, (params) => ({ path: query('/api/v1/access/explain', params) })),
  'access.assignments.preview': operation('POST', v.strictObject({
    userId: uuid, roleId: uuid, change, scope: v.union([v.literal('company'), uuid]),
    expectedVersion: v.optional(assignmentTag), isDefault: v.optional(v.boolean()),
  }), v.strictObject({
    change, ifMatch: assignmentTag, assignmentId: v.nullable(uuid), remaining: v.optional(v.array(v.picklist(['assignment', 'share']))),
  }), (body) => ({ path: `${assignmentPath}/preview`, body })),
  'access.assignments.store': operation('POST', v.strictObject({
    user_id: uuid, role_id: uuid, department_id: v.optional(uuid), is_default: v.optional(v.boolean()),
  }), v.strictObject({ company_id: uuid, user_id: uuid, role_id: uuid, assignment_id: uuid, access_epoch: epoch }),
  (body) => ({ path: assignmentPath, body }), { precondition: 'ifMatch' }),
  'access.assignments.destroy': operation('DELETE', v.strictObject({ assignment_id: uuid }),
    v.strictObject({}), (params) => ({ path: query(assignmentPath, params) }), { precondition: 'ifMatch' }),
  'org.departments.index': operation('GET', v.strictObject({ ...paging, parentId: v.optional(v.nullable(uuid)) }),
    page(departmentNode), (params) => ({
      path: query('/api/v1/org/departments', {
        parentId: params.parentId === null ? '' : params.parentId, q: params.q ?? (params.parentId === undefined ? '' : undefined), cursor: params.cursor, limit: params.limit,
      }),
    })),
  'org.departments.show': operation('GET', v.strictObject({ id: uuid }), departmentDetail,
    ({ id }) => ({ path: departmentPath(id) }), { writeEtag: true }),
  'org.departments.leadership': operation('GET', v.strictObject({ id: uuid, cursor: v.optional(cursor), limit: v.optional(limit) }),
    v.strictObject({ head: v.optional(v.nullable(v.strictObject(personName))), deputies: v.optional(page(v.strictObject(personName))) }),
    ({ id, cursor, limit }) => ({ path: query(`${departmentPath(id)}/leadership`, { cursor, limit }) })),
  'org.users.index': operation('GET', v.strictObject({ ...paging, departmentId: v.optional(uuid) }), page(user),
    ({ departmentId, q, cursor, limit }) => ({ path: query('/api/v1/org/users', { departmentId, q, cursor, limit }) })),
  'org.invitations.index': operation('GET', v.strictObject({
    cursor: v.optional(cursor), limit: v.optional(limit), status: v.optional(invitationState), department_id: v.optional(uuid),
  }), page(invitation), (params) => ({ path: query(invitations, params) })),
  'org.invitations.role_options': operation('GET', v.undefined(),
    v.strictObject({ data: v.array(v.strictObject({ id: uuid, label: v.string() })) }),
    () => ({ path: '/api/v1/org/invitations/role-options' })),
  'org.invitations.store': operation('POST', v.strictObject({
    delivery_email: v.pipe(v.string(), v.email(), v.maxLength(254)), target_role_id: uuid,
    department_id: v.optional(v.nullable(uuid)), expires_in_seconds: v.pipe(epoch, v.maxValue(604800)),
  }), v.strictObject({ ...invitationReceipt, operationId: v.optional(v.string()) }), (body) => ({ path: invitations, body })),
  'org.invitations.resend': operation('POST', v.strictObject({ id: uuid }),
    v.strictObject({ ...invitationReceipt, operationId: v.optional(v.string()) }),
    ({ id }) => ({ path: `/api/v1/org/invitations/${id}/resend`, body: {} }), { precondition: 'ifMatch' }),
  'org.invitations.revoke': operation('DELETE', v.strictObject({ id: uuid, reason: v.optional(search) }),
    v.strictObject({}), ({ id, ...body }) => ({ path: `/api/v1/org/invitations/${id}`, body }), { precondition: 'ifMatch' }),
  'org.members.removal_preview': operation('POST', v.strictObject({ userId: uuid, expectedVersion: epoch }),
    v.strictObject({
      previewRef, membershipETag: etag, currentVersion: epoch, companyId: uuid, canRemove: v.boolean(),
      reasons: v.array(v.picklist(['last_company_owner', 'self_removal', 'reassign_department_head'])),
      roles: v.optional(v.array(v.string())), impact: v.strictObject({
        departmentCount: v.optional(natural), roleCount: v.optional(natural), headCount: v.optional(natural),
      }),
    }), ({ userId, ...body }) => ({ path: `/api/v1/org/members/${userId}/removal-preview`, body })),
  'org.companies.members.remove': operation('DELETE', v.strictObject({ id: uuid, user_id: uuid, previewRef }),
    v.strictObject({}), ({ id, ...body }) => ({ path: `/api/v1/org/companies/${id}/members`, body }), { precondition: 'ifMatch' }),
  'org.departments.store': operation('POST', v.strictObject({
    name: v.pipe(v.string(), v.nonEmpty(), v.maxLength(200)),
    parent_id: v.nullable(uuid), head_user_id: v.optional(v.nullable(uuid)),
  }), departmentDetail, (body) => ({ path: '/api/v1/org/departments', body }), { writeEtag: true }),
  'org.departments.change_preview': operation('POST', previewInput, previewResponse,
    (body) => ({ path: '/api/v1/org/departments/change-preview', body })),
  'org.departments.update': operation('PATCH', v.strictObject({
    id: uuid, ...updateFields, status: v.optional(v.literal('closed')),
    previewRef: v.optional(previewRef), expectedOrgEpoch: v.optional(epoch),
  }), v.strictObject({
    ...department, etag, status: v.optional(v.literal('closed')),
    operationId: v.optional(uuid), orgEpoch: v.optional(epoch),
  }), ({ id, ...body }) => ({ path: departmentPath(id), body }), { precondition: 'ifMatch', writeEtag: true }),
  'org.departments.members.add': operation('POST', v.strictObject({
    id: uuid, user_id: uuid, member_role: memberRole, is_primary: v.literal(false),
  }), memberResponse, ({ id, ...body }) => ({ path: `${departmentPath(id)}/members`, body: { ...body, add_only: true } })),
  'org.departments.transfer_member': operation('POST', v.strictObject({
    id: uuid, userId: uuid, targetDepartmentId: uuid, memberRole, isPrimary: v.boolean(), ...confirmation,
  }), v.strictObject({ departmentId: v.optional(uuid), orgEpoch: epoch, operationId: uuid }),
  ({ id, ...body }) => ({ path: `${departmentPath(id)}/transfer-member`, body })),
} as const

type Registry = typeof operations
export type CellOperation = keyof Registry
export type CellResult<T extends CellOperation> = v.InferOutput<Registry[T]['response']>
type Operation = CellOperation
type Context<T extends Operation> = Registry[T]['method'] extends 'GET'
  ? ApiContextHeaders
  : ApiContextHeaders & { readonly idempotencyKey: string } &
    (Registry[T]['precondition'] extends 'ifMatch' | undefined
      ? 'ifMatch' extends Registry[T]['precondition'] ? { readonly ifMatch: string } : object
      : object)

export type CellCall = <T extends Operation>(
  operation: T,
  input: v.InferInput<Registry[T]['input']>,
  context: Context<T>,
  signal?: AbortSignal,
) => Promise<v.InferOutput<Registry[T]['response']>>

export function unavailable(): ApiError {
  return new ApiError({
    status: 404,
    type: 'about:blank',
    title: 'Действие недоступно в этой рабочей области.',
    error_code: 'operation_unavailable',
  })
}

function contextChanged(): ApiError {
  return new ApiError({ status: 409, type: 'about:blank', title: 'Рабочая область изменилась' })
}

type CellRequest = <S extends v.GenericSchema>(
  path: string,
  init: {
    method: Method
    schema: S
    body?: unknown
    context: ApiContextHeaders
    idempotent?: string
    ifMatch?: string
    writeEtag?: true
    signal?: AbortSignal
    requiresAssertion: true
  },
) => Promise<v.InferOutput<S>>

export function createCellCall(request: CellRequest): CellCall {
  return async function call<T extends Operation>(
    operation: T,
    input: v.InferInput<Registry[T]['input']>,
    context: Context<T>,
    signal?: AbortSignal,
  ) {
    if (typeof operation !== 'string' || !Object.hasOwn(operations, operation)) throw unavailable()
    const route = operations[operation]
    const parsed: unknown = v.parse(route.input, input)
    // Each callback is paired with its validator by operation() before entering the closed registry.
    const { path, body } = (route.prepare as (value: unknown) => RequestParameters)(parsed)
    if (operation !== 'org.ui.bootstrap' && operation !== 'access.switch_role' &&
        (!v.is(uuid, context.companyId) || !v.is(uuid, context.activeRoleId))) {
      throw contextChanged()
    }
    if (operation === 'org.companies.members.remove' && v.parse(operations['org.companies.members.remove'].input, parsed).id !== context.companyId) {
      throw contextChanged()
    }
    const roleSwitch = operation === 'access.switch_role' ? v.parse(operations['access.switch_role'].input, parsed) : null
    if (roleSwitch && (!context.activeRoleId || roleSwitch.company_id !== context.companyId)) {
      throw contextChanged()
    }
    if (route.method !== 'GET' &&
        (!context.idempotencyKey || !/^[!-~]{1,96}$/.test(context.idempotencyKey) || context.idempotencyKey.includes(','))) {
      throw new Error('Некорректный ключ команды.')
    }
    const ifMatch = route.precondition === 'ifMatch'
      ? v.parse(operation === 'access.assignments.store' || operation === 'access.assignments.destroy' ? assignmentTag : etag, 'ifMatch' in context ? context.ifMatch : undefined)
      : undefined
    const result = await request<Registry[T]['response']>(path, {
      method: route.method,
      schema: route.response,
      body,
      context,
      signal,
      ifMatch,
      writeEtag: route.writeEtag,
      idempotent: route.method === 'GET' ? undefined : context.idempotencyKey,
      requiresAssertion: true,
    })
    signal?.throwIfAborted()
    context.signal?.throwIfAborted()
    if (
      ('context' in result && (
        (context.companyId && result.context.company_id !== context.companyId) ||
        (context.activeRoleId && result.context.active_role_id !== context.activeRoleId)
      )) ||
      ('active_role_id' in result && (
        !roleSwitch || result.company_id !== roleSwitch.company_id || result.active_role_id !== roleSwitch.role_id ||
        !Number.isSafeInteger(result.session_epoch) || result.session_epoch < 1
      )) ||
      (!roleSwitch && 'company_id' in result && result.company_id !== undefined && result.company_id !== context.companyId)
    ) {
      throw contextChanged()
    }
    if (operation === 'access.assignments.store') {
      const expected = v.parse(operations['access.assignments.store'].input, parsed)
      if (!('assignment_id' in result) || result.user_id !== expected.user_id || result.role_id !== expected.role_id) throw contextChanged()
    }
    if (operation === 'access.assignments.preview') {
      const expected = v.parse(operations['access.assignments.preview'].input, parsed)
      if (!('change' in result) || expected.change !== result.change ||
        (result.assignmentId === null) !== (expected.change === 'grant')) throw contextChanged()
    }
    if ('companyId' in result && result.companyId !== context.companyId) throw contextChanged()
    if ((operation === 'org.invitations.index' || operation === 'org.departments.index' || operation === 'access.assignments.index' || operation === 'access.roles.index') && 'data' in result && Array.isArray(result.data) &&
        result.data.some((row) => 'company_id' in row && row.company_id !== undefined && !(operation === 'access.roles.index' && row.company_id === null) && row.company_id !== context.companyId)) {
      throw contextChanged()
    }
    if (operation === 'org.departments.transfer_member' && 'departmentId' in result && result.departmentId !== undefined &&
        result.departmentId !== v.parse(operations['org.departments.transfer_member'].input, parsed).targetDepartmentId) {
      throw contextChanged()
    }
    if (operation === 'tasks.task.get' &&
        v.parse(operations['tasks.task.get'].response, result).data.id !== v.parse(operations['tasks.task.get'].input, parsed).id) throw contextChanged()
    if (operation === 'tasks.task.update') {
      const expected = v.parse(operations['tasks.task.update'].input, parsed)
      const { data } = v.parse(operations['tasks.task.update'].response, result)
      if (data.id !== expected.id || data.version !== expected.version + 1) throw contextChanged()
    }
    if (operation === 'tasks.timer.start' &&
        v.parse(operations['tasks.timer.start'].response, result).data.task_id !== v.parse(operations['tasks.timer.start'].input, parsed).id) throw contextChanged()
    if (route.response === transitionReceipt) {
      const expected = v.parse(v.object({ ...taskVersion, attemptNo: v.optional(attemptNo) }), parsed)
      const { data } = v.parse(transitionReceipt, result)
      const action = v.parse(taskAction, operation.slice('tasks.task.'.length))
      const attempt = action === 'submit' ? data.attemptNo : expected.attemptNo
      if (data.id !== expected.id || data.version !== expected.version + 1 || data.status !== targetStatus[action] ||
          (action === 'submit' && !attempt) || data.attemptNo !== attempt ||
          data.reviewState !== (attempt ? decisionState[action] : undefined)) throw contextChanged()
    }
    if (operation === 'tasks.task.create_from_source' &&
        v.parse(createdFromSource, result).origin.space !== v.parse(taskFromSource, parsed).source.space) throw contextChanged()
    if (operation === 'projects.project.get') {
      const row = v.parse(operations['projects.project.get'].response, result).data
      if (row.id !== v.parse(operations['projects.project.get'].input, parsed).id || row.company_id !== context.companyId) throw contextChanged()
    }
    if (operation === 'projects.project.list' &&
        v.parse(operations['projects.project.list'].response, result).data.some((row) => row.company_id !== context.companyId)) throw contextChanged()
    if (operation === 'org.departments.members.add' && 'department_id' in result && result.department_id !== undefined &&
        result.department_id !== v.parse(operations['org.departments.members.add'].input, parsed).id) {
      throw contextChanged()
    }
    return result
  }
}
