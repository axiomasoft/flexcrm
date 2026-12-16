import * as v from 'valibot'

export const BadgeToneSchema = v.picklist(['primary', 'alert', 'muted'])
export type BadgeTone = v.InferOutput<typeof BadgeToneSchema>

export const TopNavChildSchema = v.object({
  id: v.string(),
  title: v.string(),
  route: v.string(),
  icon: v.optional(v.string()),
})
export type TopNavChild = v.InferOutput<typeof TopNavChildSchema>

export const TopNavItemSchema = v.object({
  id: v.string(),
  title: v.string(),
  route: v.string(),
  icon: v.optional(v.string()),
  priority: v.optional(v.number()),
  badge_count: v.optional(v.number()),
  badge_tone: v.optional(BadgeToneSchema),
  children: v.optional(v.array(TopNavChildSchema)),
})
export type TopNavItem = v.InferOutput<typeof TopNavItemSchema>

export const WorkspaceRailTabSchema = v.object({
  id: v.string(),
  title: v.string(),
  icon: v.string(),
  route: v.string(),
  badge_count: v.optional(v.number()),
  badge_tone: v.optional(BadgeToneSchema),
  position: v.optional(v.picklist(['top', 'bottom'])),
})
export type WorkspaceRailTab = v.InferOutput<typeof WorkspaceRailTabSchema>

export const WorkspaceRailConfigSchema = v.object({
  mode: v.literal('embedded_vertical_tabs'),
  tabs: v.array(WorkspaceRailTabSchema),
})
export type WorkspaceRailConfig = v.InferOutput<typeof WorkspaceRailConfigSchema>

export const QuickCreateSchema = v.object({
  title: v.string(),
  action: v.string(),
})

export interface SidebarEntry {
  id: string
  type: 'item' | 'group'
  section_group?: 'primary' | 'secondary' | 'more'
  title: string
  icon?: string
  route?: string
  badge_count?: number
  badge_tone?: BadgeTone
  pinned?: boolean
  default_expanded?: boolean
  surface_mode?: 'standard' | 'embedded_rail' | 'iframe'
  quick_create?: { title: string; action: string }
  top_menu?: TopNavItem[]
  workspace_rail?: WorkspaceRailConfig
  children?: SidebarEntry[]
}

export const SidebarEntrySchema: v.GenericSchema<SidebarEntry> = v.lazy(() =>
  v.object({
    id: v.string(),
    type: v.picklist(['item', 'group']),
    section_group: v.optional(v.picklist(['primary', 'secondary', 'more'])),
    title: v.string(),
    icon: v.optional(v.string()),
    route: v.optional(v.string()),
    badge_count: v.optional(v.number()),
    badge_tone: v.optional(BadgeToneSchema),
    pinned: v.optional(v.boolean()),
    default_expanded: v.optional(v.boolean()),
    surface_mode: v.optional(v.picklist(['standard', 'embedded_rail', 'iframe'])),
    quick_create: v.optional(QuickCreateSchema),
    top_menu: v.optional(v.array(TopNavItemSchema)),
    workspace_rail: v.optional(WorkspaceRailConfigSchema),
    children: v.optional(v.array(SidebarEntrySchema)),
  }),
)

export const TenantThemePatchSchema = v.object({
  version: v.optional(v.number()),
  vars: v.record(v.string(), v.string()),
})
export type TenantThemePatchPayload = v.InferOutput<typeof TenantThemePatchSchema>

export const ShellBootstrapSchema = v.object({
  schema_version: v.string(),
  tenant: v.object({
    account_id: v.string(),
    slug: v.string(),
    display_name: v.string(),
    logo_text: v.optional(v.string()),
    subdomain_host: v.string(),
    theme_patch: v.nullish(TenantThemePatchSchema),
  }),
  context: v.object({
    company_id: v.string(),
    company_name: v.string(),
    companies: v.array(
      v.object({
        company_id: v.string(),
        name: v.string(),
      }),
    ),
    active_role_id: v.string(),
    active_role_name: v.string(),
    switchable_roles: v.array(
      v.object({
        role_id: v.string(),
        code: v.string(),
        name: v.string(),
      }),
    ),
    locale: v.optional(v.string()),
    timezone: v.optional(v.string()),
    ui_capabilities_hash: v.string(),
    role_epoch: v.number(),
  }),
  navigation: v.object({
    default_route: v.string(),
    sidebar: v.array(SidebarEntrySchema),
  }),
  topbar_actions: v.object({
    global_search_enabled: v.optional(v.boolean()),
    notifications_unread: v.optional(v.number()),
  }),
})

export type ShellBootstrap = v.InferOutput<typeof ShellBootstrapSchema>
