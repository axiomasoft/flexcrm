import * as v from 'valibot'

const uuid = v.pipe(v.string(), v.regex(/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/))
const epoch = v.pipe(v.number(), v.safeInteger(), v.minValue(1))

export const projectVisibility = v.picklist(['private', 'internal_company', 'public_portal'])
export const projectState = v.picklist(['provisioning', 'degraded', 'ready'])
export const projectRole = v.picklist(['project_member', 'project_moderator', 'external_guest'])
export const projectSwitches = v.strictObject({
  tasks: v.boolean(), drive: v.boolean(), chat: v.boolean(), feed: v.boolean(), notifications: v.optional(v.boolean()),
})
export const projectDetails = {
  goal: v.nullish(v.string()), description: v.nullish(v.string()), tags: v.optional(v.array(v.string())),
  startsOn: v.nullish(v.string()), endsOn: v.nullish(v.string()), guestScope: v.optional(v.literal('assigned_or_followed_only')),
}
export const resourceId = v.pipe(v.string(), v.uuid())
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
